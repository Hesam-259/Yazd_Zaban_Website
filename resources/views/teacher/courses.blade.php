@extends('layouts.app')
@section('title', __('My courses').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Teacher panel') }}</span><h1>{{ __('My courses') }}</h1></div></div>
    @include('teacher._nav')
    @if($courses->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($courses as $course)
                <article class="card stack" style="gap:.5rem">
                    <div class="row-between"><span class="badge badge-primary">{{ $course->level }}</span><span class="badge {{ $course->status === 'published' ? 'badge-ok' : 'badge-warn' }}">{{ $course->status }}</span></div>
                    <h2 style="font-size:1.12rem;margin:0"><a href="{{ route('teacher.course', $course) }}" style="color:var(--text)">{{ $course->title }}</a></h2>
                    <div class="small muted">{{ display_number($course->students_count) }} {{ __('Students') }} · {{ display_number($course->lessons_count ?? $course->lessons()->count()) }} {{ __('Lessons') }}</div>
                    <a class="btn btn-sm" href="{{ route('teacher.course', $course) }}">{{ __('Manage') }}</a>
                </article>
            @endforeach
        </div>
    @endif
</section>
@endsection
