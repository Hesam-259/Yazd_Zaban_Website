<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditService;
use App\Services\Payment\PaymentManager;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public const BOOLEAN_KEYS = [
        'feature_courses', 'feature_resources', 'feature_blog', 'feature_discussion', 'feature_classes',
        'feature_placement', 'feature_community', 'feature_vocabulary', 'feature_messaging',
        'feature_certificates', 'feature_newsletter', 'feature_referrals', 'booking_waitlist_enabled',
        'registration_open', 'maintenance_mode', 'community_require_approval',
    ];

    public const NUMERIC_KEYS = ['booking_cancellation_hours', 'order_payment_ttl_minutes', 'waitlist_payment_deadline_minutes'];

    public const COLOR_KEYS = ['brand_primary', 'brand_accent', 'brand_surface', 'brand_ink'];

    public function edit()
    {
        $defaults = config('yazd.public_defaults');
        $values = [];
        foreach (array_keys($defaults) as $key) {
            $values[$key] = site_setting($key, $defaults[$key]);
        }
        $values['placement_boundaries'] = Setting::get('placement_boundaries', json_encode(config('yazd.placement.boundaries')));

        return view('admin.settings', [
            'values' => $values,
            'groups' => [
                'general' => ['site_name_fa', 'site_name_en', 'site_description', 'contact_email', 'contact_phone', 'address', 'footer_note', 'default_locale', 'timezone', 'seo_title', 'seo_description'],
                'social' => ['social_instagram', 'social_telegram', 'social_youtube', 'social_linkedin'],
                'brand' => ['brand_primary', 'brand_accent', 'brand_surface', 'brand_ink'],
                'features' => self::BOOLEAN_KEYS,
                'policies' => ['booking_cancellation_hours', 'order_payment_ttl_minutes', 'waitlist_payment_deadline_minutes', 'certificate_disclaimer', 'payment_note', 'referral_reward_note'],
                'placement' => ['placement_boundaries'],
            ],
            'integrations' => [
                'payment_gateway' => config('yazd.payment.gateway'),
                'payment_configured' => app(PaymentManager::class)->isConfigured() && config('yazd.payment.gateway') !== 'test',
                'sms_driver' => config('yazd.sms.driver'),
                'sms_configured' => config('yazd.sms.driver') === 'kavenegar' && filled(config('yazd.sms.kavenegar.api_key')),
                'mail_mailer' => config('mail.default'),
                'otp_dev_mode' => ! app()->isProduction() && filled(config('yazd.otp.dev_code')),
            ],
        ]);
    }

    public function update(Request $request)
    {
        $defaults = config('yazd.public_defaults');
        $rules = [];
        foreach (array_keys($defaults) as $key) {
            if (in_array($key, self::BOOLEAN_KEYS, true)) {
                $rules[$key] = ['nullable', 'boolean'];
            } elseif (in_array($key, self::COLOR_KEYS, true)) {
                $rules[$key] = ['required', 'regex:/^#[0-9a-fA-F]{6}$/'];
            } elseif (in_array($key, ['default_locale'], true)) {
                $rules[$key] = ['required', 'in:fa,en'];
            } elseif ($key === 'timezone') {
                $rules[$key] = ['required', 'timezone:all'];
            } elseif (in_array($key, self::NUMERIC_KEYS, true)) {
                $rules[$key] = ['required', 'integer', 'min:1', 'max:10080'];
            } else {
                $rules[$key] = ['nullable', 'string', 'max:2000'];
            }
        }
        $rules['placement_boundaries'] = ['nullable', 'json'];
        $request->validate($rules);

        foreach (array_keys($defaults) as $key) {
            if (in_array($key, self::BOOLEAN_KEYS, true)) {
                Setting::put($key, $request->boolean($key), 'feature');
            } else {
                Setting::put($key, (string) $request->input($key, ''), 'general');
            }
        }
        if ($request->filled('placement_boundaries')) {
            $decoded = json_decode((string) $request->input('placement_boundaries'), true);
            if (! is_array($decoded) || array_filter($decoded, fn ($v) => ! is_numeric($v)) !== []) {
                return back()->withInput()->withErrors(['placement_boundaries' => 'Must be a JSON object of level => minimum percent.']);
            }
            Setting::put('placement_boundaries', json_encode($decoded), 'placement');
        }
        AuditService::log('admin.settings.update');
        // Timestamps are stored in UTC. The site timezone setting is used by local_to_utc()/utc_to_local_input()
        // and locale_date(); do not mutate app.timezone at runtime (it does not persist between requests).

        return back()->with('status', __('Saved.'));
    }
}
