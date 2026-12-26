@extends('admin.layout')
@section('title', __('Comments').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Comments') }}</h1>
@forelse($comments as $comment)
    <div class="card" style="margin-bottom:.8rem">
        <div class="row-between">
            <div><strong>{{ $comment->user?->name ?? $comment->author_name }}</strong> · <span class="small muted">{{ $comment->article?->title }} · {{ locale_date($comment->created_at, 'Y-m-d H:i') }}</span></div>
            <span class="badge {{ $comment->status === 'approved' ? 'badge-ok' : ($comment->status === 'rejected' ? 'badge-err' : 'badge-warn') }}">{{ $comment->status }}</span>
        </div>
        <p style="margin:.6rem 0;white-space:pre-line">{{ $comment->body }}</p>
        <form method="POST" action="{{ route('admin.moderation.comments.update', $comment) }}" class="btn-row">@csrf
            <select name="status" aria-label="{{ __('Status') }}" class="w-auto">@foreach(['pending', 'approved', 'rejected'] as $st)<option value="{{ $st }}" @selected($comment->status === $st)>{{ $st }}</option>@endforeach</select>
            <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
        </form>
    </div>
@empty
    <div class="empty">{{ __('No items yet.') }}</div>
@endforelse
{{ $comments->links() }}
@endsection
