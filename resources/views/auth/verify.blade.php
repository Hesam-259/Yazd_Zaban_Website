@extends('layouts.app')
@section('title', __('Verification code').' | '.site_name())
@section('content')
<section class="section container narrow">
    <div class="card">
        <span class="eyebrow">{{ __('One-time code') }}</span>
        <h1>{{ __('Verification code') }}</h1>
        <p class="muted">{{ __('Enter the code sent to') }} <strong dir="ltr">{{ $phoneMasked }}</strong></p>
        @if($devMode)
            <div class="alert">{{ __('Development mode: use the test code set by OTP_DEV_CODE.') }}</div>
        @endif
        <form method="POST" action="{{ route('auth.verify.submit') }}" class="form-grid">
            @csrf
            <div class="field">
                <label for="code">{{ __('Verification code') }}</label>
                <input id="code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" dir="ltr" required autofocus>
                @error('code')<span class="error-text">{{ $message }}</span>@enderror
            </div>
            <button class="btn" type="submit">{{ __('Verify and login') }}</button>
        </form>
        <form method="POST" action="{{ route('auth.send') }}" class="inline-form" style="margin-top:1rem">
            @csrf
            <input type="hidden" name="phone" value="{{ $phone }}">
            <button class="btn-link" type="submit">{{ __('Resend code') }}</button>
        </form>
        <a href="{{ route('login') }}" class="small" style="margin-inline-start:1rem">{{ __('Change number') }}</a>
    </div>
</section>
@endsection
