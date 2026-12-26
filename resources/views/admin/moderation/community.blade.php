@extends('admin.layout')
@section('title', __('Community').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Community') }}</h1>
<h2>{{ __('Posts') }}</h2>
@forelse($posts as $post)
    <div class="card" style="margin-bottom:.8rem">
        <div class="row-between">
            <div><strong><a href="{{ route('community.show', $post->slug) }}" style="color:var(--text)">{{ $post->title }}</a></strong><div class="small muted">{{ $post->user?->name }} · {{ locale_date($post->created_at, 'Y-m-d H:i') }}</div></div>
            <span class="badge {{ $post->status === 'published' ? 'badge-ok' : 'badge-warn' }}">{{ $post->status }}</span>
        </div>
        <form method="POST" action="{{ route('admin.moderation.posts.update', $post) }}" class="btn-row" style="margin-top:.5rem">@csrf
            <select name="status" aria-label="{{ __('Status') }}">@foreach(['published', 'hidden'] as $st)<option value="{{ $st }}" @selected($post->status === $st)>{{ $st }}</option>@endforeach</select>
            <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
        </form>
    </div>
@empty
    <div class="empty">{{ __('No items yet.') }}</div>
@endforelse
{{ $posts->links() }}
<h2>{{ __('Replies') }}</h2>
@forelse($replies as $reply)
    <div class="card" style="margin-bottom:.8rem">
        <div class="row-between">
            <div><strong>{{ $reply->user?->name }}</strong> <span class="small muted">{{ __('on') }} {{ $reply->post?->title }} · {{ locale_date($reply->created_at, 'Y-m-d H:i') }}</span></div>
            <span class="badge {{ $reply->status === 'published' ? 'badge-ok' : 'badge-warn' }}">{{ $reply->status }}</span>
        </div>
        <p style="margin:.5rem 0;white-space:pre-line">{{ $reply->body }}</p>
        <form method="POST" action="{{ route('admin.moderation.replies.update', $reply) }}" class="btn-row">@csrf
            <select name="status" aria-label="{{ __('Status') }}">@foreach(['published', 'hidden'] as $st)<option value="{{ $st }}" @selected($reply->status === $st)>{{ $st }}</option>@endforeach</select>
            <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
        </form>
    </div>
@empty
    <div class="empty">{{ __('No items yet.') }}</div>
@endforelse
{{ $replies->links() }}
@endsection
