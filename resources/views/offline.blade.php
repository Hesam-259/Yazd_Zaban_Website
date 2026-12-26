@extends('layouts.app')
@section('title', 'Offline | '.site_name())
@section('content')
<section class="section container narrow center">
    <span class="eyebrow">Offline</span>
    <h1>{{ __('You are offline') }}</h1>
    <p class="muted">{{ __('This page is not available without a connection. Public pages you opened before may still work. Private pages, messages, payments and protected media are never cached.') }}</p>
    <div class="btn-row" style="justify-content:center"><a class="btn" href="{{ route('home') }}">{{ __('Home page') }}</a></div>
</section>
@endsection
