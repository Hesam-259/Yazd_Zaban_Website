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
        <div class="field"><label for="phone">{{ __('Phone') }}</label><input id="phone" name="phone" dir="ltr" value="{{ old('phone', $user->phone) }}" placeholder="09xxxxxxxxx"></div>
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
    <p class="small muted" style="margin-top:1rem">{{ __('Phone login uses a one-time code sent by SMS. In local development, the code is written to the log file.') }}</p>
</section>
@endsection
