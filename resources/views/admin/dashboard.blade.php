@extends('admin.layout')
@section('title', __('Admin panel').' | '.site_name())
@section('admin_content')
<h1>{{ __('Admin panel') }}</h1>
<p class="muted">{{ __('Every number on this page comes from real database records. No sample statistics are shown.') }}</p>
<div class="stat-grid" style="margin:1rem 0 1.5rem">
    <div class="stat"><div class="num">{{ display_number($stats['students']) }}</div><div class="lbl">{{ __('Students') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['teachers']) }}</div><div class="lbl">{{ __('Teachers') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['active_enrollments'] ?? $stats['enrollments']) }}</div><div class="lbl">{{ __('Active enrollments') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['courses']) }}</div><div class="lbl">{{ __('Courses') }} ({{ display_number($stats['published_courses']) }} {{ __('published') }})</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['upcoming_sessions']) }}</div><div class="lbl">{{ __('Upcoming sessions') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['pending_reviews']) }}</div><div class="lbl">{{ __('Pending reviews') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['pending_comments']) }}</div><div class="lbl">{{ __('Pending comments') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['pending_submissions']) }}</div><div class="lbl">{{ __('Pending review') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['open_reports']) }}</div><div class="lbl">{{ __('Open reports') }}</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['paid_orders']) }}</div><div class="lbl">{{ __('Paid orders') }}</div></div>
    <div class="stat"><div class="num">{{ display_number(number_format($stats['paid_revenue'])) }}</div><div class="lbl">{{ __('Paid revenue') }} ({{ __('Toman') }})</div></div>
    <div class="stat"><div class="num">{{ display_number($stats['certificates']) }}</div><div class="lbl">{{ __('Certificates') }}</div></div>
</div>
@if(($stats['inactive_users'] ?? 0) > 0)<p class="small muted">{{ __('Inactive users') }}: {{ display_number($stats['inactive_users']) }}</p>@endif

<div class="two-col">
    <div class="stack">
        <div class="card">
            <h2>{{ __('Pending review') }}</h2>
            @forelse($pendingSubmissions as $submission)
                <div class="list-item"><span>{{ $submission->user?->name }} — {{ $submission->exercise?->title ?? __('Submission') }}</span><a class="btn btn-sm btn-outline" href="{{ route('teacher.submission', $submission) }}">{{ __('Review') }}</a></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
        </div>
        <div class="card">
            <h2>{{ __('Upcoming sessions') }}</h2>
            @forelse($upcomingSessions as $session)
                <div class="list-item"><span>{{ $session->title }} <span class="small muted">· {{ locale_date($session->starts_at) }}</span></span><span class="badge">{{ $session->level }}</span></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
        </div>
        <div class="card">
            <h2>{{ __('Recent orders') }}</h2>
            @forelse($recentOrders as $order)
                <div class="list-item"><span>{{ $order->user?->name }} — {{ $order->description }}</span><a class="btn btn-sm btn-ghost" href="{{ route('admin.orders.show', $order) }}">{{ display_number(number_format($order->total_amount)) }} · {{ $order->status }}</a></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
        </div>
    </div>
    <div class="stack">
        <div class="card">
            <h2>{{ __('System status') }}</h2>
            <div class="list-item"><span>PHP</span><span class="ltr">{{ $system['php'] }}</span></div>
            <div class="list-item"><span>Laravel</span><span class="ltr">{{ $system['laravel'] }}</span></div>
            <div class="list-item"><span>{{ __('Timezone') }}</span><span class="ltr">{{ $system['timezone'] }}</span></div>
            <div class="list-item"><span>{{ __('Payment gateway') }}</span><span><span class="ltr">{{ $system['payment_gateway'] }}</span> <span class="badge {{ $system['payment_configured'] ? 'badge-ok' : 'badge-warn' }}">{{ $system['payment_configured'] ? __('Configured') : __('Not configured') }}</span></span></div>
            <div class="list-item"><span>{{ __('SMS driver') }}</span><span class="ltr">{{ $system['sms_driver'] }}</span></div>
            <div class="list-item"><span>Mail</span><span class="ltr">{{ $system['mail_mailer'] }}</span></div>
            <div class="list-item"><span>{{ __('Queue') }}</span><span class="ltr">{{ $system['queue'] }}</span></div>
            <div class="list-item"><span>Debug</span><span class="badge {{ $system['debug'] ? 'badge-warn' : 'badge-ok' }}">{{ $system['debug'] ? 'ON' : 'OFF' }}</span></div>
        </div>
        <div class="card">
            <h2>{{ __('Recent users') }}</h2>
            @forelse($recentUsers as $user)
                <div class="list-item"><span>{{ $user->name }} <span class="small muted ltr">{{ $user->phone }}</span></span><span class="badge">{{ $user->role }}</span></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
        </div>
        <div class="card">
            <div class="row-between"><h2 style="margin:0">{{ __('Audit log') }}</h2><a class="btn btn-sm btn-ghost" href="{{ route('admin.logs.index') }}">{{ __('View all') }}</a></div>
            @forelse($recentLogs as $log)
                <div class="list-item"><span class="small">{{ $log->action }}</span><span class="small muted">{{ locale_date($log->created_at, 'Y-m-d H:i') }}</span></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
        </div>
    </div>
</div>
@endsection
