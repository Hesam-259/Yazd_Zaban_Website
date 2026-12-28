@extends('layouts.app')
@section('title', __('Unsubscribe from newsletter').' | '.site_name())
@section('content')
<section class="section container narrow center">
    <h1>{{ __('Unsubscribe from newsletter') }}</h1>
    <p class="muted">{{ __('Confirm that you want to stop receiving newsletter emails.') }}</p>
    <form method="POST" action="{{ route('newsletter.unsubscribe.confirm', $token) }}">
        @csrf
        <button class="btn" type="submit">{{ __('Unsubscribe') }}</button>
    </form>
</section>
@endsection
