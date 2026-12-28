<?php

namespace App\Services;

use App\Exceptions\OtpException;
use App\Models\OtpCode;
use App\Services\Sms\SmsDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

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

            if (! $dev) {
                // Send first so a provider failure does not create a usable code or consume quota.
                $this->sms->send($phone, __('auth.otp_sms', ['code' => $code, 'minutes' => (int) ceil(config('yazd.otp.ttl_seconds') / 60)]));
            }

            DB::transaction(function () use ($phone, $purpose, $code, $ip) {
                // Lock the phone row range so two purposes cannot race into two active codes.
                OtpCode::query()->where('phone', $phone)->whereNull('consumed_at')->lockForUpdate()->get();
                OtpCode::query()->where('phone', $phone)->whereNull('consumed_at')->update(['consumed_at' => now()]);
                OtpCode::create([
                    'phone' => $phone,
                    'purpose' => $purpose,
                    'code_hash' => Hash::make($code),
                    'expires_at' => now()->addSeconds((int) config('yazd.otp.ttl_seconds', 120)),
                    'max_attempts' => (int) config('yazd.otp.max_attempts', 5),
                    'ip_address' => $ip,
                ]);
            });

            RateLimiter::hit($sendKey, 3600);
            if ($ipKey) {
                RateLimiter::hit($ipKey, 3600);
            }
        };

        // Fixed lock order: shared IP lock first, then the phone lock.
        if ($ipKey) {
            Cache::lock('otp-send-lock-ip:'.$ip, 15)->block(5, function () use ($phone, $send) {
                Cache::lock('otp-send-lock:'.$phone, 15)->block(5, $send);
            });
        } else {
            Cache::lock('otp-send-lock:'.$phone, 15)->block(5, $send);
        }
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
