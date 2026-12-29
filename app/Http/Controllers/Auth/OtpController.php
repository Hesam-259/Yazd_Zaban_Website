<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\OtpException;
use App\Http\Controllers\Controller;
use App\Models\OtpCode;
use App\Models\Referral;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OtpController extends Controller
{
    public function __construct(private OtpService $otp) {}

    public function showLogin(Request $request)
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }
        if ($request->filled('ref')) {
            $request->session()->put('ref_code', Str::upper((string) $request->query('ref')));
        }

        return view('auth.login');
    }

    public function send(Request $request)
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20']]);
        try {
            $this->otp->send($data['phone'], 'login', $request->ip());
            $request->session()->put('otp_phone', $this->otp->normalizePhone($data['phone']));
            if ($request->filled('ref')) {
                $request->session()->put('ref_code', Str::upper((string) $request->input('ref')));
            }

            return redirect()->route('auth.verify')->with('status', __('One-time code sent.'));
        } catch (OtpException $e) {
            return back()->withInput()->withErrors(['phone' => $e->getMessage()]);
        } catch (\Throwable) {
            $phone = $this->otp->normalizePhone($data['phone']);
            $persisted = OtpCode::query()->where('phone', $phone)->where('purpose', 'login')->latest('id')->first();
            if ($persisted && ! $persisted->consumed_at && ! $persisted->expires_at->isPast()
                && in_array($persisted->delivery_status, ['pending', 'failed', 'sending'], true)) {
                // The OTP is safely stored. Keep the verification session and let otp:deliver retry.
                $request->session()->put('otp_phone', $phone);
                if ($request->filled('ref')) {
                    $request->session()->put('ref_code', Str::upper((string) $request->input('ref')));
                }

                return redirect()->route('auth.verify')->with('status', __('One-time code requested. SMS delivery is pending and will be retried.'));
            }

            return back()->withInput()->withErrors(['phone' => __('auth.sms_failed')]);
        }
    }

    public function showVerify(Request $request)
    {
        if (! $request->session()->has('otp_phone')) {
            return redirect()->route('login');
        }

        return view('auth.verify', [
            'phone' => $request->session()->get('otp_phone'),
            'phoneMasked' => substr($request->session()->get('otp_phone'), 0, 4).'****'.substr($request->session()->get('otp_phone'), -3),
            'devMode' => $this->otp->devModeEnabled(),
        ]);
    }

    public function verify(Request $request)
    {
        $phone = $request->session()->get('otp_phone');
        if (! $phone) {
            return redirect()->route('login');
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $code = strtr(trim($data['code']), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $existing = User::query()->where('phone', $phone)->first();
        $registrationOpen = filter_var(site_setting('registration_open', '1'), FILTER_VALIDATE_BOOL);
        // Check before consuming the code so a closed registration or disabled account does not
        // force an unnecessary new OTP request.
        if (! $existing && ! $registrationOpen) {
            return back()->withErrors(['code' => __('Registration is currently closed for new accounts.')]);
        }
        if ($existing && ! $existing->is_active) {
            return back()->withErrors(['code' => __('auth.account_disabled')]);
        }

        try {
            $this->otp->verify($phone, $code, 'login', $request->ip());
        } catch (OtpException $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        }

        try {
            $user = $existing ?: DB::transaction(function () use ($phone) {
                return User::query()->firstOrCreate(
                    ['phone' => $phone],
                    [
                        'name' => (app()->getLocale() === 'fa' ? 'زبان‌آموز ' : 'Learner ').substr($phone, -4),
                        'role' => 'student',
                        'locale' => app()->getLocale(),
                        'is_active' => true,
                        'referral_code' => Str::upper(Str::random(8)),
                    ],
                );
            });
        } catch (QueryException) {
            // Concurrent first registration: use the row created by the other request.
            $user = User::query()->where('phone', $phone)->first();
            if (! $user) {
                return back()->withErrors(['code' => __('auth.sms_failed')]);
            }
        }
        if ($user->referral_code === null) {
            $user->update(['referral_code' => Str::upper(Str::random(8))]);
        }
        if (! $user->is_active) {
            return back()->withErrors(['code' => __('auth.account_disabled')]);
        }

        // Record a referral only for brand-new users and when the feature is enabled.
        $refCode = $request->session()->pull('ref_code');
        if ($refCode && $user->wasRecentlyCreated && filter_var(site_setting('feature_referrals', '0'), FILTER_VALIDATE_BOOL)) {
            $referrer = User::query()->where('referral_code', Str::upper($refCode))->where('id', '!=', $user->id)->first();
            if ($referrer) {
                Referral::query()->firstOrCreate(['referred_id' => $user->id], ['referrer_id' => $referrer->id, 'code' => Str::upper($refCode), 'status' => 'pending']);
            }
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->forget('otp_phone');
        $user->update(['last_login_at' => now()]);

        return redirect()->intended(route('dashboard'))->with('status', __('Welcome back'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
