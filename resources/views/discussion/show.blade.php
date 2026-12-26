@extends('layouts.app')
@section('title', $session->title.' | '.__('Free Discussion').' | '.site_name())
@section('meta_description', \Illuminate\Support\Str::limit(strip_tags($session->description), 155))
@section('content')
<section class="section container">
    <nav class="small muted" aria-label="Breadcrumb"><a href="{{ route('home') }}">{{ __('Home') }}</a> / <a href="{{ route('discussion.index') }}">{{ __('Free Discussion') }}</a> / {{ $session->title }}</nav>
    <div class="detail-grid" style="margin-top:1rem">
        <article class="card">
            <div class="row-between"><span class="badge badge-primary">{{ $session->level }}</span><span class="badge">{{ $session->format === 'online' ? __('Online') : __('In person') }}</span></div>
            <h1 style="margin-top:.8rem">{{ $session->title }}</h1>
            <div class="prose prose-flow">{!! nl2br(e($session->description)) !!}</div>
            <div class="stack">
                <div class="list-item"><span class="muted">{{ __('Topic') }}</span><strong>{{ $session->topic ?: __('Learner chosen') }}</strong></div>
                <div class="list-item"><span class="muted">{{ __('Instructor') }}</span><strong>{{ $session->teacher?->name ?? '—' }}</strong></div>
                <div class="list-item"><span class="muted">{{ __('Date') }}</span><strong>{{ locale_date($session->starts_at, 'Y-m-d H:i') }} — {{ locale_date($session->ends_at, 'H:i') }}</strong></div>
                <div class="list-item"><span class="muted">{{ __('Format') }}</span><strong>{{ $session->format === 'online' ? __('Online') : __('In person') }}</strong></div>
                <div class="list-item"><span class="muted">{{ __('Duration') }}</span><strong>{{ display_number($session->starts_at->diffInMinutes($session->ends_at)) }} {{ __('minutes') }}</strong></div>
                @if($session->registration_deadline)<div class="list-item"><span class="muted">{{ __('Registration deadline') }}</span><strong>{{ locale_date($session->registration_deadline) }}</strong></div>@endif
            </div>
            <div class="divider"></div>
            <h3>{{ __('Cancellation policy') }}</h3>
            <p class="muted small">{{ __('Cancellation is free up to :hours hours before the session.', ['hours' => display_number(site_setting('booking_cancellation_hours', $session->cancellation_hours))]) }}</p>
        </article>
        <aside class="card sticky-card stack">
            <div class="stat">
                <div class="num">{{ $session->isFree() ? __('Free') : money_format_toman($session->finalPrice()) }}</div>
                <div class="lbl">{{ __('Available seats') }}: {{ display_number($session->seatsLeft()) }} / {{ display_number($session->capacity) }}</div>
            </div>
            @if($registration)
                <div class="alert {{ in_array($registration->status, ['confirmed','pending_payment','waitlisted'], true) ? 'alert-success' : '' }}" style="margin:0">
                    {{ __('Status') }}: <strong>{{ $registration->status === 'pending_payment' ? __('Pending payment') : ($registration->status === 'waitlisted' ? __('Waitlisted') : ($registration->status === 'cancelled' ? __('Cancelled') : __('Confirmed'))) }}</strong>
                </div>
                @if($registration->status === 'pending_payment')
                    @php($pendingOrder = \App\Models\Order::where('user_id', auth()->id())->where('orderable_type', \App\Models\DiscussionSession::class)->where('orderable_id', $session->id)->where('status', 'pending')->latest('id')->first())
                    @if($pendingOrder)<a class="btn btn-block" href="{{ route('orders.show', $pendingOrder) }}">{{ __('Complete payment') }}</a>@endif
                @endif
                @if(in_array($registration->status, ['confirmed', 'pending_payment'], true))
                    @if($session->format === 'online' && $session->meeting_url && $registration->status === 'confirmed')
                        <a class="btn btn-outline btn-block" href="{{ $session->meeting_url }}" target="_blank" rel="noopener nofollow">{{ __('Join meeting link') }}</a>
                    @elseif($session->format === 'in_person' && $session->location && $registration->status === 'confirmed')
                        <p class="small muted" style="margin:0">{{ __('Location') }}: {{ $session->location }}</p>
                    @endif
                @endif
                @if(in_array($registration->status, ['confirmed', 'pending_payment', 'waitlisted'], true))
                    <form method="POST" action="{{ route('bookings.discussion.cancel', $registration) }}" data-confirm="{{ __('Cancel this booking?') }}">
                        @csrf
                        <button class="btn btn-ghost btn-block" type="submit">{{ __('Cancel booking') }}</button>
                    </form>
                @endif
            @else
                @auth
                    <form method="POST" action="{{ route('bookings.discussion.store', $session->slug) }}" class="stack" style="gap:.6rem">
                        @csrf
                        @unless($session->isFree())
                            <div class="field"><label for="coupon">{{ __('Coupon code') }}</label><input id="coupon" type="text" name="coupon"></div>
                            @if(! $paymentConfigured)<div class="alert"><strong>{{ __('Payment pending configuration') }}</strong><br><span class="small">{{ site_setting('payment_note') }}</span></div>@endif
                        @endunless
                        <button class="btn btn-block" type="submit" @disabled(! $session->isOpenForRegistration())>{{ $session->isOpenForRegistration() ? __('Book now') : __('Registration closed') }}</button>
                    </form>
                @else
                    <a class="btn btn-block" href="{{ route('login') }}">{{ __('Login to book') }}</a>
                @endauth
            @endif
            <ul class="list-tight small muted">
                <li>{{ __('This session is online.') }} {{ __('Meeting link is shown after registration.') }}</li>
                <li>{{ __('This session is in person.') }}</li>
                <li>{{ __('Private teacher notes are never visible to learners.') }}</li>
            </ul>
        </aside>
    </div>
    @if($related->isNotEmpty())
        <div class="section-title" style="margin-top:2.5rem"><div><span class="eyebrow">{{ __('Upcoming') }}</span><h2>{{ __('Upcoming sessions') }}</h2></div></div>
        <div class="grid grid-3">@foreach($related as $item) @include('layouts.partials.session-card', ['session' => $item]) @endforeach</div>
    @endif
</section>
@endsection
