@extends('layouts.app')
@section('title', __('Login').' | '.site_name())
@section('content')
<section class="section container narrow">
    <div class="card">
        <span class="eyebrow">{{ __('One-time code') }}</span>
        <h1>{{ __('Login with your mobile number') }}</h1>
        <p class="muted">{{ __('We send a one-time code by SMS.') }}</p>
        <form method="POST" action="{{ route('auth.send') }}" class="form-grid">
            @csrf
            @if(request('ref'))<input type="hidden" name="ref" value="{{ request('ref') }}">@endif
            <div class="field">
                <label for="phone">{{ __('Phone number') }}</label>
                <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" placeholder="09121234567" dir="ltr" required autocomplete="tel" autofocus>
                @error('phone')<span class="error-text">{{ $message }}</span>@enderror
            </div>
            <button class="btn" type="submit">{{ __('Send login code') }}</button>
        </form>
        @if(app()->getLocale() === 'fa')<p class="small muted" style="margin-top:1rem">با ورود، قوانین و سیاست حریم خصوصی را می‌پذیرید.</p>@endif
        <p class="small muted">{{ __('New learners get an account automatically after the first login.') }}</p>
    </div>
</section>
@endsection
