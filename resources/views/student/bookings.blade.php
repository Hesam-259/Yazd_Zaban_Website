@extends('layouts.app')
@section('title', __('Bookings').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Bookings') }}</span><h1>{{ __('Bookings') }}</h1><p class="muted" style="margin:0">{{ __('Your Free Discussion registrations and class bookings.') }}</p></div><div class="btn-row"><a class="btn btn-outline" href="{{ route('discussion.index') }}">{{ __('Free Discussion') }}</a><a class="btn btn-outline" href="{{ route('classes.index') }}">{{ __('Classes') }}</a></div></div>
    @include('student._nav')
    @if(session('status'))<div class="alert">{{ session('status') }}</div>@endif
    <div class="card">
        <h2>{{ __('Free Discussion') }}</h2>
        @forelse($registrations as $registration)
            <div class="list-item">
                <div>
                    <strong>{{ $registration->session->title }}</strong>
                    <div class="small muted">{{ locale_date($registration->session->starts_at) }} · {{ __('Instructor') }}: {{ $registration->session->teacher?->name ?? '—' }} · {{ __('Status') }}: <span class="badge {{ $registration->status === 'confirmed' ? 'badge-ok' : 'badge-warn' }}">{{ $registration->status }}</span></div>
                </div>
                @if(in_array($registration->status, ['confirmed', 'pending_payment', 'waitlisted'], true))
                    <form method="POST" action="{{ route('bookings.discussion.cancel', $registration) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">{{ __('Cancel reservation') }}</button></form>
                @endif
            </div>
        @empty
            <p class="small muted">{{ __('No items yet.') }}</p>
        @endforelse
        {{ $registrations->links() }}
    </div>
    <div class="card" style="margin-top:1.2rem">
        <h2>{{ __('Classes') }}</h2>
        @forelse($classBookings as $booking)
            <div class="list-item">
                <div>
                    <strong>{{ $booking->slot->title }}</strong>
                    <div class="small muted">{{ locale_date($booking->slot->starts_at) }} · {{ __('Instructor') }}: {{ $booking->slot->teacher?->name ?? '—' }} · {{ __('Status') }}: <span class="badge {{ $booking->status === 'confirmed' ? 'badge-ok' : 'badge-warn' }}">{{ $booking->status }}</span></div>
                </div>
                @if(in_array($booking->status, ['confirmed', 'pending_payment'], true))
                    <form method="POST" action="{{ route('bookings.class.cancel', $booking) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">{{ __('Cancel reservation') }}</button></form>
                @endif
            </div>
        @empty
            <p class="small muted">{{ __('No items yet.') }}</p>
        @endforelse
        {{ $classBookings->links() }}
    </div>
</section>
@endsection
