@extends('admin.layout')
@section('title', __('Audit log').' | '.__('Admin panel'))
@section('admin_content')
<h1>{{ __('Audit log') }}</h1>
<form method="GET" class="filters">
    <div class="field"><label for="q">{{ __('Search') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}" placeholder="action"></div>
    <button class="btn" type="submit">{{ __('Search') }}</button>
</form>
@if($logs->isEmpty())
    <div class="empty">{{ __('No results found.') }}</div>
@else
    <div class="table-wrap">
        <table>
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('User') }}</th><th>Action</th><th>Target</th><th>IP</th><th>Metadata</th></tr></thead>
            <tbody>
            @foreach($logs as $log)
                <tr>
                    <td>{{ locale_date($log->created_at, 'Y-m-d H:i:s') }}</td>
                    <td>{{ $log->user_id ? '#'.display_number($log->user_id) : '—' }}</td>
                    <td class="ltr">{{ $log->action }}</td>
                    <td class="ltr small">{{ $log->target_type ? class_basename($log->target_type).' #'.$log->target_id : '—' }}</td>
                    <td class="ltr small">{{ $log->ip_address ?? '—' }}</td>
                    <td class="ltr small">{{ $log->metadata ? \Illuminate\Support\Str::limit(json_encode($log->metadata, JSON_UNESCAPED_UNICODE), 120) : '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    {{ $logs->links() }}
@endif
@endsection
