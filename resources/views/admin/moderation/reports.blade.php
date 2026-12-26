@extends('admin.layout')
@section('title', __('Reports').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Reports') }}</h1>
@forelse($reports as $report)
    <div class="card" style="margin-bottom:.8rem">
        <div class="row-between">
            <div><strong>{{ $report->reason }}</strong><div class="small muted">{{ $report->reporter?->name }} · {{ $report->reportable_type }} #{{ $report->reportable_id }} · {{ locale_date($report->created_at, 'Y-m-d H:i') }}</div></div>
            <span class="badge {{ $report->status === 'open' ? 'badge-warn' : 'badge-ok' }}">{{ $report->status }}</span>
        </div>
        @if($report->details)<p style="margin:.5rem 0;white-space:pre-line">{{ $report->details }}</p>@endif
        <form method="POST" action="{{ route('admin.moderation.reports.update', $report) }}" class="btn-row">@csrf
            <select name="status" aria-label="{{ __('Status') }}">@foreach(['open', 'resolved', 'dismissed'] as $st)<option value="{{ $st }}" @selected($report->status === $st)>{{ $st }}</option>@endforeach</select>
            <button class="btn btn-sm" type="submit">{{ __('Save') }}</button>
        </form>
    </div>
@empty
    <div class="empty">{{ __('No items yet.') }}</div>
@endforelse
{{ $reports->links() }}
@endsection
