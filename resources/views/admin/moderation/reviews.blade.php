@extends('admin.layout')
@section('title', __('Reviews').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Reviews') }}</h1>
@forelse($reviews as $review)
    <div class="card" style="margin-bottom:.8rem">
        <div class="row-between">
            <div><strong>{{ $review->user?->name }} — {{ $review->course?->title }}</strong><div class="small muted">{{ display_number($review->rating) }}/5 · {{ locale_date($review->created_at, 'Y-m-d H:i') }}</div></div>
            <span class="badge {{ $review->status === 'approved' ? 'badge-ok' : ($review->status === 'rejected' ? 'badge-err' : 'badge-warn') }}">{{ $review->status }}</span>
        </div>
        <p style="margin:.6rem 0">{{ $review->comment }}</p>
        <form method="POST" action="{{ route('admin.moderation.reviews.update', $review) }}" class="btn-row">@csrf
            <select name="status" aria-label="{{ __('Status') }}">@foreach(['pending', 'approved', 'rejected'] as $st)<option value="{{ $st }}" @selected($review->status === $st)>{{ $st }}</option>@endforeach</select>
            <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
        </form>
    </div>
@empty
    <div class="empty">{{ __('No items yet.') }}</div>
@endforelse
{{ $reviews->links() }}
@endsection
