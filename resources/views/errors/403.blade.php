@extends('layouts.app')
@section('title', '403 | '.site_name())
@section('content')
<section class="section container narrow center">
    <span class="eyebrow">403</span>
    <h1>{{ __('Access denied') }}</h1>
    <p class="muted">{{ $exception->getMessage() ?: __('You do not have permission to open this page.') }}</p>
    <a class="btn" href="{{ route('home') }}">{{ __('Home page') }}</a>
</section>
@endsection
