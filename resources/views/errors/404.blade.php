@extends('layouts.app')
@section('title', '404 | '.site_name())
@section('content')
<section class="section container narrow center">
    <span class="eyebrow">404</span>
    <h1>{{ __('Page not found') }}</h1>
    <p class="muted">{{ __('The page you asked for does not exist or was moved.') }}</p>
    <a class="btn" href="{{ route('home') }}">{{ __('Home page') }}</a>
</section>
@endsection
