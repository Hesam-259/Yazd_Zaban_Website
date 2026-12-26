@extends('layouts.app')
@section('title', __('Contact').' | '.site_name())
@section('content')
<section class="section container">
    <div class="detail-grid">
        <div class="card">
            <span class="eyebrow">{{ __('Contact us') }}</span>
            <h1>{{ __('Send us a message') }}</h1>
            <form method="POST" action="{{ route('contact.store') }}" class="form-grid two">
                @csrf
                <input type="text" name="website" class="hide" tabindex="-1" autocomplete="off" aria-hidden="true">
                <div class="field"><label for="name">{{ __('Name') }}</label><input id="name" type="text" name="name" value="{{ old('name') }}" required></div>
                <div class="field"><label for="email">{{ __('Email address') }}</label><input id="email" type="email" name="email" value="{{ old('email') }}" dir="ltr"></div>
                <div class="field"><label for="phone">{{ __('Phone number') }}</label><input id="phone" type="tel" name="phone" value="{{ old('phone') }}" dir="ltr"></div>
                <div class="field"><label for="subject">{{ __('Subject') }}</label><input id="subject" type="text" name="subject" value="{{ old('subject') }}" required></div>
                <div class="field" style="grid-column:1/-1"><label for="message">{{ __('Message') }}</label><textarea id="message" name="message" required maxlength="5000">{{ old('message') }}</textarea></div>
                <button class="btn" type="submit">{{ __('Send') }}</button>
            </form>
        </div>
        <aside class="card stack">
            <h3>{{ __('Contact') }}</h3>
            <div><span class="muted small">{{ __('Email') }}</span><br><span dir="ltr">{{ site_setting('contact_email') }}</span></div>
            <div><span class="muted small">{{ __('Phone number') }}</span><br><span dir="ltr">{{ site_setting('contact_phone') }}</span></div>
            <div><span class="muted small">{{ __('Address') }}</span><br>{{ site_setting('address') }}</div>
            <p class="small muted">{{ __('All demonstration content is marked and editable by administrators.') }}</p>
        </aside>
    </div>
</section>
@endsection
