@extends('layouts.app')
@section('title', __('Dashboard').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head">
        <div><span class="eyebrow">{{ __('Dashboard') }}</span><h1>{{ __('Welcome back') }}، {{ auth()->user()->name }}</h1><p class="muted" style="margin:0">{{ __('Your learning dashboard') }} · {{ __('Calculated only from recorded activity.') }}</p></div>
        @if(feature_enabled('placement'))<a class="btn btn-outline" href="{{ route('placement.index') }}">{{ __('Placement Test') }}</a>@endif
    </div>
    @include('student._nav')

    <div class="stat-grid" style="margin-bottom:1.5rem">
        <div class="stat"><div class="num">{{ display_number($enrollments->count()) }}</div><div class="lbl">{{ __('My courses') }}</div></div>
        <div class="stat"><div class="num">{{ display_number(intdiv($studySeconds, 60)) }}</div><div class="lbl">{{ __('Study time') }} ({{ __('minutes') }})</div></div>
        <div class="stat"><div class="num">{{ display_number($streak) }}</div><div class="lbl">{{ __('Daily streak') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($dueVocabulary) }}</div><div class="lbl">{{ __('Vocabulary review') }} — {{ __('Due now') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($certificates->count()) }}</div><div class="lbl">{{ __('Certificates') }}</div></div>
    </div>

    <div class="two-col">
        <div class="stack">
            <div class="card">
                <div class="row-between"><h2 style="margin:0">{{ __('Continue learning') }}</h2><a class="btn btn-sm btn-outline" href="{{ route('courses.index') }}">{{ __('Browse courses') }}</a></div>
                @forelse($enrollments as $enrollment)
                    <div class="list-item">
                        <div style="flex:1;min-width:200px">
                            <strong><a href="{{ route('learn.course', $enrollment->course->slug) }}" style="color:var(--text)">{{ $enrollment->course->title }}</a></strong>
                            <div class="small muted">{{ $enrollment->course->level }} · {{ __('Instructor') }}: {{ $enrollment->course->teacher?->name ?? '—' }}</div>
                            <div class="progress" style="margin-top:.4rem"><span style="width:{{ $enrollment->summary['percent'] }}%"></span></div>
                        </div>
                        <div class="center"><strong>{{ display_number($enrollment->summary['percent']) }}%</strong><br><a class="btn btn-sm" href="{{ route('learn.course', $enrollment->course->slug) }}">{{ __('Continue learning') }}</a></div>
                    </div>
                @empty
                    <p class="muted">{{ __('You are not enrolled in any course yet.') }}</p>
                @endforelse
            </div>

            <div class="card">
                <h2>{{ __('Upcoming') }}</h2>
                <h3>{{ __('Free Discussion') }}</h3>
                @forelse($upcomingSessions as $reg)
                    <div class="list-item"><span>{{ $reg->session->title }} <span class="small muted">· {{ locale_date($reg->session->starts_at) }}</span></span><span class="badge">{{ $reg->status }}</span></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }} <a href="{{ route('discussion.index') }}">{{ __('Free Discussion') }}</a></p>
                @endforelse
                <h3 style="margin-top:1rem">{{ __('Classes') }}</h3>
                @forelse($upcomingClasses as $booking)
                    <div class="list-item"><span>{{ $booking->slot->title }} <span class="small muted">· {{ locale_date($booking->slot->starts_at) }}</span></span><span class="badge">{{ $booking->status }}</span></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }} <a href="{{ route('classes.index') }}">{{ __('Classes') }}</a></p>
                @endforelse
            </div>

            <div class="card">
                <div class="row-between"><h2 style="margin:0">{{ __('Recent activity') }}</h2><a class="btn btn-sm btn-ghost" href="{{ route('exercises.index') }}">{{ __('Exercises') }}</a></div>
                @forelse($attempts as $attempt)
                    <div class="list-item">
                        <span>{{ $attempt->exercise?->title }}
                            @if($attempt->needs_manual_grading && $attempt->status === 'submitted')<span class="badge badge-warn">{{ __('Pending review') }}</span>@endif
                        </span>
                        <span class="small muted">{{ locale_date($attempt->submitted_at, 'Y-m-d') }} @if($attempt->score !== null) · {{ display_number(rtrim(rtrim(number_format($attempt->score, 1), '0'), '.')) }}/{{ display_number(rtrim(rtrim(number_format($attempt->max_score, 1), '0'), '.')) }}@endif</span>
                    </div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
            </div>
        </div>

        <div class="stack">
            <div class="card">
                <div class="row-between"><h2 style="margin:0">{{ __('Vocabulary review') }}</h2>@if($dueVocabulary > 0)<span class="badge badge-accent">{{ display_number($dueVocabulary) }} {{ __('Due now') }}</span>@endif</div>
                <p class="small muted">{{ __('Words are scheduled with a fixed spaced repetition algorithm (1, 3, 7, 14, 30 days).') }}</p>
                <a class="btn" href="{{ route('vocabulary.study') }}">{{ __('Review now') }}</a>
            </div>

            <div class="card">
                <h2>{{ __('Strengths and weaknesses') }}</h2>
                @forelse($strengths as $type => $percent)
                    <div class="list-item"><span>{{ \App\Models\Exercise::TYPES[$type] ?? $type }}</span><span><strong>{{ display_number(rtrim(rtrim(number_format($percent, 1), '0'), '.')) }}%</strong><div class="progress" style="width:120px"><span style="width:{{ $percent }}%"></span></div></span></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
                <p class="small muted" style="margin-top:.6rem">{{ __('Calculated only from recorded activity.') }}</p>
            </div>

            <div class="card">
                <h2>{{ __('Teacher feedback') }}</h2>
                @forelse($feedbacks as $feedback)
                    <div class="list-item" style="align-items:flex-start">
                        <div><strong>{{ $feedback->session->title }}</strong><div class="small muted" style="white-space:pre-line">{{ $feedback->public_feedback }}</div>@if($feedback->common_mistakes)<div class="small"><strong>{{ __('Common mistakes') }}:</strong> {{ $feedback->common_mistakes }}</div>@endif</div>
                        <span class="small muted">{{ locale_date($feedback->updated_at, 'Y-m-d') }}</span>
                    </div>
                @empty
                    <p class="small muted">{{ __('No teacher feedback yet.') }}</p>
                @endforelse
            </div>

            @if(feature_enabled('certificates'))
            <div class="card">
                <h2>{{ __('Certificates') }}</h2>
                @forelse($certificates as $certificate)
                    <div class="list-item"><span>{{ $certificate->course->title }}</span><a class="btn btn-sm btn-outline" href="{{ route('certificates.mine.show', $certificate) }}">{{ __('View certificate') }}</a></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
            </div>
            @endif

            <div class="card">
                <div class="row-between"><h2 style="margin:0">{{ __('Notifications') }}</h2><a class="btn btn-sm btn-ghost" href="{{ route('notifications.index') }}">{{ __('View all') }}</a></div>
                @forelse($notifications as $notification)
                    <div class="list-item" style="align-items:flex-start"><div><strong>{{ $notification->data['title'] ?? '' }}</strong><div class="small muted">{{ $notification->data['body'] ?? '' }}</div></div>@if(! $notification->read_at)<span class="badge badge-accent">{{ __('Unread') }}</span>@endif</div>
                @empty
                    <p class="small muted">{{ __('No notifications.') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</section>
@endsection
