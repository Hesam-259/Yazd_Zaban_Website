@extends('layouts.app')
@section('title', __('Notifications').' | '.site_name())
@section('content')
<section class="section container narrow">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Notifications') }}</span><h1>{{ __('Notifications') }}</h1></div><form method="POST" action="{{ route('notifications.read-all') }}">@csrf<button class="btn btn-outline btn-sm" type="submit">{{ __('Mark all as read') }}</button></form></div>
    @include('student._nav')
    @forelse($notifications as $notification)
        <div class="card" style="margin-bottom:.8rem;{{ $notification->read_at ? '' : 'border-color:var(--primary)' }}">
            <div class="row-between">
                <div><strong>{{ $notification->data['title'] ?? '' }}</strong><div class="small muted">{{ $notification->data['body'] ?? '' }}</div><div class="small muted">{{ locale_date($notification->created_at, 'Y-m-d H:i') }}</div></div>
                <div class="btn-row">@if(! $notification->read_at)<span class="badge badge-accent">{{ __('Unread') }}</span>@endif<form method="POST" action="{{ route('notifications.read', $notification->id) }}">@csrf<button class="btn btn-sm btn-ghost" type="submit">{{ __('View') }}</button></form></div>
            </div>
        </div>
    @empty
        <div class="empty">{{ __('No notifications.') }}</div>
    @endforelse
    {{ $notifications->links() }}
</section>
@endsection
