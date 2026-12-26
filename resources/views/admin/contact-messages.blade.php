@extends('admin.layout')
@section('title', __('Contact messages').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Contact messages') }}</h1>
@forelse($messages as $message)
    <div class="card" style="margin-bottom:.8rem">
        <div class="row-between">
            <div><strong>{{ $message->subject }}</strong><div class="small muted">{{ $message->name }} · @if($message->email)<span class="ltr">{{ $message->email }}</span>@endif @if($message->phone) · <span class="ltr">{{ $message->phone }}</span>@endif · {{ locale_date($message->created_at, 'Y-m-d H:i') }}</div></div>
            <span class="badge {{ $message->is_read ? 'badge-ok' : 'badge-warn' }}">{{ $message->is_read ? __('Read') : __('Unread') }}</span>
        </div>
        <p style="margin:.6rem 0;white-space:pre-line">{{ $message->message }}</p>
        @if(! $message->is_read)
            <form method="POST" action="{{ route('admin.contact-messages.read', $message) }}">@csrf<button class="btn btn-sm btn-outline" type="submit">{{ __('Mark as read') }}</button></form>
        @endif
    </div>
@empty
    <div class="empty">{{ __('No items yet.') }}</div>
@endforelse
{{ $messages->links() }}
@endsection
