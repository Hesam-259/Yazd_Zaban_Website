@extends('layouts.app')
@section('title', __('Profile').' | '.site_name())
@section('content')
<section class="section container narrow">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Profile') }}</span><h1>{{ __('Profile') }}</h1></div></div>
    @include('student._nav')
    @if(session('status'))<div class="alert">{{ session('status') }}</div>@endif
    <form method="POST" action="{{ route('profile.update') }}" enctype="multipart/form-data" class="card form-grid">
        @csrf @method('PUT')
        <div class="field"><label for="name">{{ __('Name') }}</label><input id="name" name="name" value="{{ old('name', $user->name) }}" required></div>
        <div class="field"><label>{{ __('Phone') }}</label><input dir="ltr" value="{{ $user->phone }}" disabled><span class="small muted">{{ __('To change your phone number, use the verification form below.') }}</span></div>
        <div class="field"><label for="email">{{ __('Email') }}</label><input id="email" type="email" name="email" dir="ltr" value="{{ old('email', $user->email) }}"></div>
        <div class="field"><label for="cefr_level">{{ __('Level') }}</label><select id="cefr_level" name="cefr_level"><option value="">{{ __('Not set') }}</option>@foreach(config('yazd.levels') as $lv)<option value="{{ $lv }}" @selected(old('cefr_level', $user->cefr_level) === $lv)>{{ $lv }}</option>@endforeach</select></div>
        <div class="field"><label for="headline">{{ __('Headline') }}</label><input id="headline" name="headline" value="{{ old('headline', $user->headline) }}"></div>
        <div class="field"><label for="bio">{{ __('Bio') }}</label><textarea id="bio" name="bio">{{ old('bio', $user->bio) }}</textarea></div>
        <div class="field"><label for="locale">{{ __('Language') }}</label><select id="locale" name="locale">@foreach(config('yazd.locales') as $code => $label)<option value="{{ $code }}" @selected(old('locale', $user->locale ?: app()->getLocale()) === $code)>{{ $label }}</option>@endforeach</select></div>
        <div class="field"><label for="theme">{{ __('Theme') }}</label><select id="theme" name="theme">@foreach(config('yazd.themes') as $code => $label)<option value="{{ $code }}" @selected(old('theme', $user->theme ?: 'system') === $code)>{{ $label }}</option>@endforeach</select></div>
        <div class="field"><label for="avatar">{{ __('Profile photo') }}</label>@if($user->avatar_path)<img src="{{ asset('storage/'.ltrim($user->avatar_path, '/')) }}" alt="" style="width:72px;height:72px;border-radius:50%;object-fit:cover;margin-bottom:.4rem">@endif<input id="avatar" type="file" name="avatar" accept="image/jpeg,image/png,image/webp"></div>
        <label class="option"><input type="checkbox" name="notify_email" value="1" @checked(old('notify_email', $user->notification_preferences['email'] ?? false))> <span>{{ __('Email notifications') }}</span></label>
        <button class="btn" type="submit">{{ __('Save') }}</button>
    </form>
    <div class="card" style="margin-top:1rem">
        <h2>{{ __('Change phone number') }}</h2>
        <p class="small muted">{{ __('The new number is saved only after the one-time code is verified.') }}</p>
        @if($pendingPhone)
            <form method="POST" action="{{ route('profile.phone.verify') }}" class="form-grid">
                @csrf
                <div class="field"><label for="phone_code">{{ __('Code sent to :phone', ['phone' => $pendingPhone]) }}</label><input id="phone_code" name="code" inputmode="numeric" autocomplete="one-time-code" required></div>
                @error('phone_code')<span class="small" style="color:var(--danger)">{{ $message }}</span>@enderror
                <button class="btn" type="submit">{{ __('Verify and change number') }}</button>
            </form>
        @else
            <form method="POST" action="{{ route('profile.phone.request') }}" class="form-grid">
                @csrf
                <div class="field"><label for="new_phone">{{ __('New phone number') }}</label><input id="new_phone" name="phone" dir="ltr" placeholder="09xxxxxxxxx" required></div>
                @error('phone')<span class="small" style="color:var(--danger)">{{ $message }}</span>@enderror
                <button class="btn btn-outline" type="submit">{{ __('Send code to new number') }}</button>
            </form>
        @endif
    </div>
    <p class="small muted" style="margin-top:1rem">{{ __('Phone login uses a one-time code sent by SMS. In local development, the code is written to the log file.') }}</p>
</section>
@endsection
