@extends('layouts.app')
@section('title', __('Teacher panel').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Teacher panel') }}</span><h1>{{ __('Welcome back') }}، {{ auth()->user()->name }}</h1></div>@if(auth()->user()->isAdmin())<a class="btn btn-outline" href="{{ route('admin.dashboard') }}">{{ __('Admin panel') }}</a>@endif</div>
    @include('teacher._nav')
    <div class="stat-grid" style="margin-bottom:1.5rem">
        <div class="stat"><div class="num">{{ display_number($courses->sum('students_count')) }}</div><div class="lbl">{{ __('Students') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($sessionCount) }}</div><div class="lbl">{{ __('Free Discussion registrations') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($pendingSubmissions) }}</div><div class="lbl">{{ __('Pending review') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($upcomingSessions->count()) }}</div><div class="lbl">{{ __('Upcoming sessions') }}</div></div>
    </div>
    <div class="two-col">
        <div class="card">
            <div class="row-between"><h2 style="margin:0">{{ __('My courses') }}</h2><a class="btn btn-sm btn-outline" href="{{ route('teacher.courses') }}">{{ __('View all') }}</a></div>
            @forelse($courses as $course)
                <div class="list-item"><div><a href="{{ route('teacher.course', $course) }}" style="color:var(--text)"><strong>{{ $course->title }}</strong></a><div class="small muted">{{ $course->level }} · <span class="badge">{{ $course->status }}</span></div></div><span class="small muted">{{ display_number($course->students_count) }} {{ __('Students') }}</span></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
        </div>
        <div class="card">
            <div class="row-between"><h2 style="margin:0">{{ __('Upcoming items') }}</h2><a class="btn btn-sm btn-outline" href="{{ route('teacher.schedule') }}">{{ __('Schedule') }}</a></div>
            @forelse($upcomingSessions as $session)
                <div class="list-item"><div><a href="{{ route('teacher.session', $session) }}" style="color:var(--text)"><strong>{{ $session->title }}</strong></a><div class="small muted">{{ locale_date($session->starts_at) }}</div></div><span class="badge">{{ $session->level }}</span></div>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
            <a class="btn btn-outline btn-sm" style="margin-top:.6rem" href="{{ route('teacher.submissions') }}">{{ __('Pending review') }}: {{ display_number($pendingSubmissions) }}</a>
            <a class="btn btn-outline btn-sm" style="margin-top:.6rem" href="{{ route('teacher.exercise-attempts.index') }}">{{ __('Exercise grading') }}</a>
        </div>
    </div>
</section>
@endsection
