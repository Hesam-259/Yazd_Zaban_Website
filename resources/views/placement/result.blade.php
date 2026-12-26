@extends('layouts.app')
@section('title', __('Your recommended level').' | '.site_name())
@section('content')
<section class="section container narrow center">
    <span class="eyebrow">{{ __('Placement test') }}</span>
    <h1>{{ __('Your recommended level') }}</h1>
    <div class="card">
        <div class="stat" style="border:0;box-shadow:none">
            <div class="num" style="font-size:3rem">{{ $result['level'] }}</div>
            <div class="lbl">{{ __('Score') }}: {{ display_number(rtrim(rtrim(number_format($result['percent'], 1), '0'), '.')) }}%</div>
        </div>
        <p class="muted">{{ __('This result is an initial estimate, not an official certificate.') }} {{ __('It checks grammar and vocabulary only; the instructor will confirm your level in class.') }}</p>
        @auth
            <p class="small muted">{{ __('Your profile level was updated.') }}</p>
        @endauth
        <div class="btn-row" style="justify-content:center">
            <a class="btn" href="{{ route('courses.index', ['level' => $result['level']]) }}">{{ __('View courses at this level') }}</a>
            <a class="btn btn-outline" href="{{ route('placement.index') }}">{{ __('Retake test') }}</a>
        </div>
    </div>
</section>
@endsection
