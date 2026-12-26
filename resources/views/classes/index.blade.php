@extends('layouts.app')
@section('title', __('Classes').' | '.site_name())
@section('meta_description', __('Private lessons, group classes, online and in-person English classes at Yazd Zaban.'))
@section('content')
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Classes') }}</span><h1>{{ __('Private lessons and group classes') }}</h1><p>{{ __('Online and in-person classes at B1 to C2. Only real scheduled classes with an assigned instructor are listed.') }}</p></div>
    </div>
    <form method="GET" class="filters">
        <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type"><option value="">{{ __('All types') }}</option><option value="private" @selected(request('type') === 'private')>{{ __('Private') }}</option><option value="group" @selected(request('type') === 'group')>{{ __('Group') }}</option></select></div>
        <div class="field"><label for="format">{{ __('Format') }}</label><select id="format" name="format"><option value="">{{ __('All types') }}</option><option value="online" @selected(request('format') === 'online')>{{ __('Online') }}</option><option value="in_person" @selected(request('format') === 'in_person')>{{ __('In person') }}</option></select></div>
        <div class="field"><label for="level">{{ __('Level') }}</label><select id="level" name="level"><option value="">{{ __('All levels') }}</option>@foreach(config('yazd.levels') as $lv)<option value="{{ $lv }}" @selected(request('level') === $lv)>{{ $lv }}</option>@endforeach</select></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
        <a class="btn btn-ghost" href="{{ route('classes.index') }}">{{ __('Clear filters') }}</a>
    </form>
    @if($slots->isEmpty())
        <div class="empty">{{ __('No classes are scheduled yet.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($slots as $slot)
                @php($left = max(0, $slot->capacity - $slot->confirmed_count))
                <article class="card stack" style="gap:.55rem">
                    <div class="row-between">
                        <span class="badge badge-primary">{{ $slot->type === 'private' ? __('Private') : __('Group') }}</span>
                        <span class="badge">{{ $slot->format === 'online' ? __('Online') : __('In person') }}</span>
                    </div>
                    <h2 style="font-size:1.15rem;margin:0">{{ $slot->title }}</h2>
                    <div class="small muted">{{ $slot->level ? $slot->level.' · ' : '' }}{{ __('Instructor') }}: {{ $slot->teacher?->name ?? '—' }}</div>
                    <div class="small">{{ locale_date($slot->starts_at, 'Y-m-d H:i') }} — {{ locale_date($slot->ends_at, 'H:i') }}</div>
                    <div class="row-between">
                        <span class="small">{{ $left > 0 ? __('Seats left').': '.display_number($left) : __('Full') }}</span>
                        <span class="price">{{ $slot->isFree() ? __('Free') : money_format_toman($slot->price) }}</span>
                    </div>
                    @auth
                        @php($mine = $myBookings[$slot->id] ?? null)
                        @if($mine && in_array($mine, ['confirmed', 'pending_payment'], true))
                            <span class="badge badge-ok">{{ $mine === 'pending_payment' ? __('Pending payment') : __('Confirmed') }}</span>
                        @else
                            <form method="POST" action="{{ route('bookings.class.store', $slot) }}" class="stack" style="gap:.5rem">
                                @csrf
                                @unless($slot->isFree())
                                    <input type="text" name="coupon" placeholder="{{ __('Coupon code') }}" aria-label="{{ __('Coupon code') }}">
                                    @if(! $paymentConfigured)<div class="alert small" style="margin:0">{{ __('Payment pending configuration') }}</div>@endif
                                @endunless
                                <button class="btn btn-block" type="submit" @disabled($left <= 0)>{{ $left > 0 ? __('Reserve') : __('Full') }}</button>
                            </form>
                        @endif
                    @else
                        <a class="btn btn-block" href="{{ route('login') }}">{{ __('Login to book') }}</a>
                    @endauth
                </article>
            @endforeach
        </div>
        {{ $slots->links() }}
    @endif
</section>
@endsection
