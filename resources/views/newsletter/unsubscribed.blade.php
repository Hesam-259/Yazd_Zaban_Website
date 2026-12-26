@extends('layouts.app')
@section('title', __('Unsubscribe from newsletter').' | '.site_name())
@section('content')
<section class="section container narrow center">
    <h1>{{ __('Unsubscribe from newsletter') }}</h1>
    <p class="muted">{{ __('You have been removed from the newsletter list.') }}</p>
    <a class="btn" href="{{ route('home') }}">{{ __('Home page') }}</a>
</section>
@endsection
