@extends('layouts.app')
@section('title', $course->title.' | '.__('Teacher panel'))
@section('content')
<section class="section container">
    <div class="dash-head"><div><nav class="small muted"><a href="{{ route('teacher.courses') }}">{{ __('My courses') }}</a></nav><h1 style="margin:.3rem 0">{{ $course->title }}</h1><p class="muted" style="margin:0">{{ $course->level }} · <span class="badge">{{ $course->status }}</span></p></div><a class="btn btn-outline" href="{{ route('courses.show', $course->slug) }}">{{ __('View course') }}</a></div>
    @include('teacher._nav')
    <div class="two-col">
        <div class="card">
            <h2>{{ __('Course content') }}</h2>
            @forelse($course->chapters as $chapter)
                <details class="curriculum" open>
                    <summary><span>{{ $chapter->title }}</span><span class="small muted">{{ display_number($chapter->lessons->count()) }}</span></summary>
                    @forelse($chapter->lessons as $lesson)
                        <div class="lesson-row"><div class="grow"><strong>{{ $lesson->title }}</strong><div class="small muted">{{ \App\Models\Lesson::TYPES[$lesson->type] ?? $lesson->type }} · {{ display_number($lesson->duration_minutes) }} {{ __('minutes') }}</div></div><a class="btn btn-sm btn-outline" href="{{ route('teacher.lesson.edit', [$course, $lesson]) }}">{{ __('Edit') }}</a></div>
                    @empty
                        <p class="small muted" style="padding:.5rem">{{ __('No items yet.') }}</p>
                    @endforelse
                </details>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
            @if($course->lessons->whereNull('chapter_id')->isNotEmpty())
                <h3>{{ __('Uncategorised lessons') }}</h3>
                @foreach($course->lessons->whereNull('chapter_id') as $lesson)
                    <div class="lesson-row"><div class="grow"><strong>{{ $lesson->title }}</strong></div><a class="btn btn-sm btn-outline" href="{{ route('teacher.lesson.edit', [$course, $lesson]) }}">{{ __('Edit') }}</a></div>
                @endforeach
            @endif
        </div>
        <aside class="stack">
            <div class="card">
                <h2>{{ __('Students') }}</h2>
                @forelse($enrollments as $enrollment)
                    <div class="list-item"><div><strong>{{ $enrollment->user->name }}</strong><div class="progress" style="margin-top:.3rem"><span style="width:{{ $enrollment->summary['percent'] }}%"></span></div></div><span class="small muted">{{ display_number($enrollment->summary['percent']) }}% · <span class="badge">{{ $enrollment->status }}</span></span></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
            </div>
            <div class="card">
                <h2>{{ __('Exercises') }}</h2>
                @forelse($exercises as $exercise)
                    <div class="list-item"><span>{{ $exercise->title }}</span><span class="small muted">{{ display_number($exercise->questions_count) }} Q</span></div>
                @empty
                    <p class="small muted">{{ __('No items yet.') }}</p>
                @endforelse
            </div>
        </aside>
    </div>
</section>
@endsection
