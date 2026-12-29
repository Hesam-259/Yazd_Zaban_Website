<?php

namespace App\Services;

use App\Exceptions\OtpException;
use App\Models\OtpCode;
use App\Services\Sms\SmsDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OtpService
{
    public function __construct(private SmsDriver $sms) {}

    public function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', strtr($phone, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]));
        if (str_starts_with($digits, '0098')) {
            $digits = '0'.substr($digits, 4);
        } elseif (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        } elseif (str_starts_with($digits, '9') && strlen($digits) === 10) {
            $digits = '0'.$digits;
        }

        return $digits;
    }

    public function isValidPhone(string $phone): bool
    {
        return (bool) preg_match('/^09\d{9}$/', $phone);
    }

    public function devModeEnabled(): bool
    {
        return ! app()->isProduction() && filled(config('yazd.otp.dev_code'));
    }

    public function send(string $rawPhone, string $purpose = 'login', ?string $ip = null): void
    {
        $phone = $this->normalizePhone($rawPhone);
        if (! $this->isValidPhone($phone)) {
            throw new OtpException(__('auth.invalid_phone'));
        }

        $sendKey = 'otp-send:'.$phone;
        $ipKey = $ip ? 'otp-send-ip:'.$ip : null;
        $perHour = (int) config('yazd.otp.sends_per_hour', 5);
        $perIp = (int) config('yazd.otp.send_ip_per_hour', 20);
        $lockSeconds = max(45, (int) config('yazd.otp.lock_seconds', 60));

        $send = function () use ($phone, $purpose, $ip, $sendKey, $ipKey, $perHour, $perIp) {
            // Recheck limits inside the lock. Concurrent requests cannot all pass the earlier check.
            if (RateLimiter::tooManyAttempts($sendKey, $perHour)) {
                throw new OtpException(__('auth.too_many_requests'), 429);
            }
            if ($ipKey && RateLimiter::tooManyAttempts($ipKey, $perIp)) {
                throw new OtpException(__('auth.too_many_requests'), 429);
            }

            $latest = OtpCode::query()->where('phone', $phone)->where('purpose', $purpose)->latest('id')->first();
            $cooldown = (int) config('yazd.otp.resend_cooldown_seconds', 60);
            if ($latest && ! $latest->consumed_at && $latest->created_at->gt(now()->subSeconds($cooldown))) {
                throw new OtpException(__('auth.otp_cooldown', ['seconds' => $cooldown]), 429);
            }

            $length = (int) config('yazd.otp.length', 6);
            $dev = $this->devModeEnabled();
            $code = $dev ? (string) config('yazd.otp.dev_code') : str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
            $message = __('auth.otp_sms', ['code' => $code, 'minutes' => (int) ceil(config('yazd.otp.ttl_seconds') / 60)]);

            // Persist the verifiable OTP and its encrypted delivery payload BEFORE sending the SMS.
            // If the database write fails, the user never receives a code that cannot be verified.
            $otp = DB::transaction(function () use ($phone, $purpose, $code, $ip, $message) {
                OtpCode::query()->where('phone', $phone)->whereNull('consumed_at')->lockForUpdate()->get();
                OtpCode::query()->where('phone', $phone)->whereNull('consumed_at')->update(['consumed_at' => now()]);
                $payload = Crypt::encryptString(json_encode(['code' => $code, 'message' => $message]));

                return OtpCode::create([
                    'phone' => $phone,
                    'purpose' => $purpose,
                    'code_hash' => Hash::make($code),
                    'expires_at' => now()->addSeconds((int) config('yazd.otp.ttl_seconds', 120)),
                    'max_attempts' => (int) config('yazd.otp.max_attempts', 5),
                    'ip_address' => $ip,
                    'delivery_status' => 'pending',
                    'delivery_payload' => $payload,
                    'delivery_attempts' => 0,
                    'next_delivery_at' => now(),
                ]);
            });

            RateLimiter::hit($sendKey, 3600);
            if ($ipKey) {
                RateLimiter::hit($ipKey, 3600);
            }

            $this->deliver($otp);
        };

        // Fixed lock order: shared IP lock first, then the phone lock. TTL exceeds SMS timeout.
        if ($ipKey) {
            Cache::lock('otp-send-lock-ip:'.$ip, $lockSeconds)->block(5, function () use ($phone, $send, $lockSeconds) {
                Cache::lock('otp-send-lock:'.$phone, $lockSeconds)->block(5, $send);
            });
        } else {
            Cache::lock('otp-send-lock:'.$phone, $lockSeconds)->block(5, $send);
        }
    }

    /** Atomically claim one OTP row for delivery. A stale worker loses the claim token. */
    private function claimForDelivery(OtpCode $otp, ?string $expectedToken = null): ?OtpCode
    {
        return DB::transaction(function () use ($otp, $expectedToken) {
            $locked = OtpCode::query()->lockForUpdate()->find($otp->id);
            if (! $locked) {
                return null;
            }
            if ($locked->consumed_at || $locked->expires_at->isPast()) {
                $locked->update(['delivery_status' => 'expired', 'delivery_claim_token' => null, 'delivery_claimed_at' => null, 'next_delivery_at' => null]);

                return null;
            }
            if ($expectedToken !== null) {
                if ($locked->delivery_claim_token !== $expectedToken || $locked->delivery_status !== 'sending') {
                    return null;
                }

                return $locked;
            }
            $max = max(1, (int) config('yazd.otp.delivery_max_attempts', 3));
            if ((int) $locked->delivery_attempts >= $max || ($locked->next_delivery_at && $locked->next_delivery_at->isFuture())) {
                return null;
            }
            if ($locked->delivery_status === 'sending' && $locked->delivery_claimed_at && $locked->delivery_claimed_at->gt(now()->subSeconds(180))) {
                return null;
            }
            $token = Str::random(40);
            $locked->update([
                'delivery_status' => 'sending',
                'delivery_claim_token' => $token,
                'delivery_claimed_at' => now(),
                'delivery_attempts' => (int) $locked->delivery_attempts + 1,
            ]);

            return $locked->refresh();
        });
    }

    /** Send one claimed OTP. Success/failure is stored without ever logging the code. */
    public function deliver(OtpCode $otp, ?string $claimToken = null): void
    {
        $claimed = $claimToken
            ? $this->claimForDelivery($otp, $claimToken)
            : $this->claimForDelivery($otp);
        if (! $claimed) {
            return;
        }
        $token = (string) $claimed->delivery_claim_token;
        $attempts = (int) $claimed->delivery_attempts;
        $finish = function (array $data) use ($claimed, $token) {
            $affected = OtpCode::query()->whereKey($claimed->id)->where('delivery_claim_token', $token)->update($data + [
                'delivery_claim_token' => null,
                'delivery_claimed_at' => null,
            ]);

            return $affected > 0;
        };
        if ($this->devModeEnabled()) {
            $finish([
                'delivery_status' => 'sent', 'delivered_at' => now(),
                'next_delivery_at' => null, 'last_delivery_error' => null,
            ]);

            return;
        }

        try {
            if (! $claimed->delivery_payload) {
                throw new RuntimeException('OTP delivery payload is missing.');
            }
            $payload = json_decode(Crypt::decryptString($claimed->delivery_payload), true);
            $code = (string) ($payload['code'] ?? '');
            $message = (string) ($payload['message'] ?? '');
            if ($code === '' || $message === '') {
                throw new RuntimeException('OTP delivery payload is invalid.');
            }
            $this->sms->send($claimed->phone, $message);
            $finish([
                'delivery_status' => 'sent', 'delivered_at' => now(),
                'next_delivery_at' => null, 'last_delivery_error' => null,
            ]);
        } catch (Throwable $e) {
            $delay = max(5, (int) config('yazd.otp.delivery_retry_delay_seconds', 30));
            $finish([
                'delivery_status' => 'failed',
                'next_delivery_at' => now()->addSeconds($delay),
                'last_delivery_error' => $this->sanitizeProviderError($e),
            ]);
            Log::warning('otp.delivery_failed', ['otp_id' => $claimed->id, 'attempts' => $attempts]);
            throw new RuntimeException('SMS delivery failed.');
        }
    }

    /** Remove URLs, keys and credentials from provider errors before storage or logging. */
    public function sanitizeProviderError(Throwable $e): string
    {
        $message = $e->getMessage();
        $message = preg_replace('#https?://\S+#i', '[url]', $message) ?? '';
        $message = preg_replace('#(api[_-]?key|token|secret|password|authorization)\s*[=:]\s*\S+#i', '$1=[redacted]', $message) ?? '';
        $message = preg_replace('#/[A-Za-z0-9._-]{16,}/#', '/[redacted]/', $message) ?? '';
        $message = preg_replace('#\b[A-Za-z0-9_-]{24,}\b#', '[redacted]', $message) ?? '';

        return mb_substr(trim($message), 0, 500);
    }

    /** Retry pending/failed deliveries until expiry and maximum attempts. Returns processed count. */
    public function retryDeliveries(int $limit = 50): int
    {
        $max = max(1, (int) config('yazd.otp.delivery_max_attempts', 3));
        $rows = OtpCode::query()
            ->where(function ($q) {
                $q->whereIn('delivery_status', ['pending', 'failed'])
                    ->orWhere(function ($stale) {
                        $stale->where('delivery_status', 'sending')
                            ->where(fn ($s) => $s->whereNull('delivery_claimed_at')->orWhere('delivery_claimed_at', '<=', now()->subSeconds(180)));
                    });
            })
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->where('delivery_attempts', '<', $max)
            ->where(function ($q) {
                $q->whereNull('next_delivery_at')->orWhere('next_delivery_at', '<=', now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $processed = 0;
        foreach ($rows as $otp) {
            $claimed = $this->claimForDelivery($otp);
            if (! $claimed) {
                continue;
            }
            try {
                $this->deliver($claimed, (string) $claimed->delivery_claim_token);
            } catch (Throwable) {
                // Failure is recorded on the row; the next run uses bounded backoff.
            }
            $processed++;
        }

        return $processed;
    }

    /** Verify and consume an OTP atomically. Verification limits are never cleared on success. */
    public function verify(string $rawPhone, string $code, string $purpose = 'login', ?string $ip = null): OtpCode
    {
        $phone = $this->normalizePhone($rawPhone);
        $verifyKey = 'otp-verify:'.$phone;
        $ipKey = $ip ? 'otp-verify-ip:'.$ip : null;
        $perMinute = (int) config('yazd.otp.verify_attempts_per_minute', 10);

        if (RateLimiter::tooManyAttempts($verifyKey, $perMinute)) {
            throw new OtpException(__('auth.too_many_requests'), 429);
        }
        if ($ipKey && RateLimiter::tooManyAttempts($ipKey, (int) config('yazd.otp.verify_attempts_ip_per_minute', 30))) {
            throw new OtpException(__('auth.too_many_requests'), 429);
        }
        RateLimiter::hit($verifyKey, 60);
        if ($ipKey) {
            RateLimiter::hit($ipKey, 60);
        }

        $outcome = DB::transaction(function () use ($phone, $purpose, $code) {
            $otp = OtpCode::query()
                ->where('phone', $phone)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $otp || $otp->expires_at->isPast()) {
                return ['error' => 'expired'];
            }
            if ($otp->attempts >= $otp->max_attempts) {
                $otp->update(['consumed_at' => now()]);

                return ['error' => 'too_many'];
            }

            $otp->increment('attempts');
            $otp->refresh();

            if (! Hash::check($code, $otp->code_hash)) {
                return ['error' => 'invalid'];
            }

            $otp->update(['consumed_at' => now()]);

            return ['otp' => $otp];
        });

        if (($outcome['error'] ?? null) === 'expired') {
            throw new OtpException(__('auth.otp_expired'));
        }
        if (($outcome['error'] ?? null) === 'too_many') {
            throw new OtpException(__('auth.otp_too_many_attempts'), 429);
        }
        if (($outcome['error'] ?? null) === 'invalid') {
            throw new OtpException(__('auth.otp_invalid'));
        }

        return $outcome['otp'];
    }
}
