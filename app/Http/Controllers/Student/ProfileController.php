<?php

namespace App\Http\Controllers\Student;

use App\Exceptions\OtpException;
use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\AuditService;
use App\Services\MediaService;
use App\Services\OtpService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        return view('student.profile', [
            'user' => $request->user(),
            'pendingPhone' => $request->session()->get('profile_phone_new'),
        ]);
    }

    public function update(Request $request, MediaService $media)
    {
        $user = $request->user();
        // Phone number changes go through the OTP flow below, never through this form.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'locale' => ['required', 'in:fa,en'],
            'theme' => ['required', 'in:light,dark,brand,system'],
            'cefr_level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'headline' => ['nullable', 'string', 'max:150'],
            'bio' => ['nullable', 'string', 'max:1500'],
            'notify_email' => ['nullable', 'boolean'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        unset($data['avatar']);
        $data['notification_preferences'] = ['email' => (bool) ($request->input('notify_email') ?? false)];
        $oldAvatar = $user->avatar_path;
        $newAsset = null;
        if ($request->hasFile('avatar')) {
            try {
                $newAsset = $media->store($request->file('avatar'), $user, ['image'], 'public', $user->name);
                $data['avatar_path'] = $newAsset->path;
            } catch (RuntimeException $e) {
                return back()->withErrors(['avatar' => $e->getMessage()]);
            }
        }
        try {
            $user->update($data);
        } catch (Throwable $e) {
            // The database update failed: remove the new orphan file and keep the old avatar valid.
            if ($newAsset) {
                try {
                    $media->delete($newAsset);
                } catch (Throwable) {
                }
            }

            return back()->withInput()->withErrors(['profile' => __('Could not save the profile.')]);
        }
        // Delete the replaced avatar only after the update succeeded and no record still uses it.
        if ($newAsset && $oldAvatar && $oldAvatar !== $newAsset->path) {
            $oldAsset = MediaAsset::query()->where('path', $oldAvatar)->first();
            if ($oldAsset) {
                try {
                    $media->delete($oldAsset);
                } catch (Throwable) {
                    // Shared or referenced files stay in place.
                }
            } elseif (! User::query()->where('id', '!=', $user->id)->where('avatar_path', $oldAvatar)->exists()) {
                Storage::disk('public')->delete($oldAvatar);
            }
        }
        $request->session()->put('locale', $data['locale']);
        $request->session()->put('theme', $data['theme']);

        return back()->with('status', __('Saved.'));
    }

    /** Step 1 of phone change: validate the new number and send an OTP to it. */
    public function requestPhoneChange(Request $request, OtpService $otp)
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
        ]);
        $phone = $otp->normalizePhone($data['phone']);
        if (! $otp->isValidPhone($phone)) {
            return back()->withErrors(['phone' => __('auth.invalid_phone')]);
        }
        if (User::query()->where('phone', $phone)->where('id', '!=', $request->user()->id)->exists()) {
            return back()->withErrors(['phone' => __('This phone number is already registered.')]);
        }
        try {
            $otp->send($phone, 'change_phone', $request->ip());
        } catch (OtpException $e) {
            return back()->withErrors(['phone' => $e->getMessage()]);
        } catch (Throwable) {
            $persisted = OtpCode::query()->where('phone', $phone)->where('purpose', 'change_phone')->latest('id')->first();
            if ($persisted && ! $persisted->consumed_at && ! $persisted->expires_at->isPast()
                && in_array($persisted->delivery_status, ['pending', 'failed', 'sending'], true)) {
                $request->session()->put('profile_phone_new', $phone);

                return back()->with('status', __('One-time code requested. SMS delivery is pending and will be retried.'));
            }

            return back()->withErrors(['phone' => __('auth.sms_failed')]);
        }
        $request->session()->put('profile_phone_new', $phone);

        return back()->with('status', __('One-time code sent to the new number.'));
    }

    /** Step 2 of phone change: verify the OTP and only then update the phone number. */
    public function verifyPhoneChange(Request $request, OtpService $otp)
    {
        $newPhone = $request->session()->get('profile_phone_new');
        if (! $newPhone) {
            return back()->withErrors(['phone_code' => __('Request a code for the new number first.')]);
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $user = $request->user();

        // Re-check uniqueness at verification time to avoid a race between two accounts.
        if (User::query()->where('phone', $newPhone)->where('id', '!=', $user->id)->exists()) {
            $request->session()->forget('profile_phone_new');

            return back()->withErrors(['phone_code' => __('This phone number is already registered.')]);
        }

        try {
            $code = strtr(trim($data['code']), [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);
            $otp->verify($newPhone, $code, 'change_phone', $request->ip());
        } catch (OtpException $e) {
            return back()->withErrors(['phone_code' => $e->getMessage()]);
        }

        $old = $user->phone;
        try {
            DB::transaction(function () use ($user, $newPhone) {
                $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                if (User::query()->where('phone', $newPhone)->where('id', '!=', $locked->id)->exists()) {
                    throw new RuntimeException('This phone number is already registered.');
                }
                $locked->update(['phone' => $newPhone]);
            });
        } catch (QueryException|RuntimeException) {
            // A concurrent change won the unique phone constraint. Never leak database errors.
            $request->session()->forget('profile_phone_new');

            return back()->withErrors(['phone_code' => __('This phone number is already registered.')]);
        }
        $user->refresh();
        $request->session()->forget('profile_phone_new');
        $request->session()->regenerate();
        AuditService::log('profile.phone.change', $user, [
            'old_phone' => $old ? substr($old, 0, 4).'****'.substr($old, -3) : null,
            'new_phone' => substr($newPhone, 0, 4).'****'.substr($newPhone, -3),
        ]);

        return back()->with('status', __('Phone number changed.'));
    }
}
