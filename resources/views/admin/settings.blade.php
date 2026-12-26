@extends('admin.layout')
@section('title', __('Settings').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Settings') }}</h1>
<p class="muted">{{ __('Public site settings and feature switches. Payment, SMS and mail credentials are set only in the .env file and are never stored in the database.') }}</p>
<div class="card" style="margin-bottom:1rem">
    <h2>{{ __('Integration status') }}</h2>
    <div class="list-item"><span>{{ __('Payment gateway') }} (<span class="ltr">{{ $integrations['payment_gateway'] }}</span>)</span><span class="badge {{ $integrations['payment_configured'] ? 'badge-ok' : 'badge-warn' }}">{{ $integrations['payment_configured'] ? __('Configured') : __('Not configured') }}</span></div>
    <div class="list-item"><span>{{ __('SMS driver') }} (<span class="ltr">{{ $integrations['sms_driver'] }}</span>)</span><span class="badge {{ $integrations['sms_configured'] ? 'badge-ok' : 'badge-warn' }}">{{ $integrations['sms_configured'] ? __('Configured') : __('Not configured') }}</span></div>
    <div class="list-item"><span>Mail (<span class="ltr">{{ $integrations['mail_mailer'] }}</span>)</span><span class="badge {{ in_array($integrations['mail_mailer'], ['smtp', 'log', 'array'], true) ? 'badge-ok' : 'badge-warn' }}">{{ $integrations['mail_mailer'] }}</span></div>
    <div class="list-item"><span>{{ __('OTP dev code') }}</span><span class="badge {{ $integrations['otp_dev_mode'] ? 'badge-warn' : 'badge-ok' }}">{{ $integrations['otp_dev_mode'] ? __('Active (non-production only)') : __('Off') }}</span></div>
</div>
<form method="POST" action="{{ route('admin.settings.update') }}" class="stack">
    @csrf @method('PUT')
    @foreach($groups as $group => $keys)
        <div class="card">
            <h2>{{ __(ucfirst($group)) }}</h2>
            <div class="form-grid">
                @foreach($keys as $key)
                    @php($value = $values[$key] ?? '')
                    @if(in_array($key, \App\Http\Controllers\Admin\SettingsController::BOOLEAN_KEYS, true))
                        <label class="option"><input type="checkbox" name="{{ $key }}" value="1" @checked($value)> <span>{{ $key }}</span></label>
                    @elseif(in_array($key, \App\Http\Controllers\Admin\SettingsController::COLOR_KEYS, true))
                        <div class="field"><label for="{{ $key }}">{{ $key }}</label><input id="{{ $key }}" type="text" name="{{ $key }}" value="{{ $value }}" pattern="#[0-9a-fA-F]{6}" required><span class="small muted">#RRGGBB</span></div>
                    @elseif($key === 'default_locale')
                        <div class="field"><label for="{{ $key }}">{{ $key }}</label><select id="{{ $key }}" name="{{ $key }}"><option value="fa" @selected($value === 'fa')>فارسی</option><option value="en" @selected($value === 'en')>English</option></select></div>
                    @elseif(in_array($key, ['site_description', 'footer_note', 'address', 'seo_description', 'certificate_disclaimer', 'payment_note', 'referral_reward_note', 'placement_boundaries'], true))
                        <div class="field"><label for="{{ $key }}">{{ $key }}</label><textarea id="{{ $key }}" name="{{ $key }}" rows="{{ $key === 'placement_boundaries' ? 3 : 2 }}">{{ $value }}</textarea></div>
                    @else
                        <div class="field"><label for="{{ $key }}">{{ $key }}</label><input id="{{ $key }}" type="text" name="{{ $key }}" value="{{ $value }}"></div>
                    @endif
                @endforeach
            </div>
        </div>
    @endforeach
    <div><button class="btn btn-lg" type="submit">{{ __('Save') }}</button></div>
</form>
@endsection
