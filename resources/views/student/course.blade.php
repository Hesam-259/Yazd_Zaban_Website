@extends('layouts.app')
@section('title', $course->title.' | '.__('Dashboard'))
@section('content')
<section class="section container">
    <div class="dash-head">
        <div>
            <nav class="small muted"><a href="{{ route('courses.show', $course->slug) }}">{{ $course->title }}</a></nav>
            <h1 style="margin:.3rem 0">{{ $course->title }}</h1>
            <p class="muted" style="margin:0">{{ __('Level') }} {{ $course->level }} · {{ display_number($summary['completed']) }}/{{ display_number($summary['total']) }} {{ __('Lessons') }}</p>
        </div>
        @if($firstLesson)<a class="btn" href="{{ route('learn.lesson', [$course->slug, $firstLesson->id]) }}">{{ __('Start learning') }}</a>@endif
    </div>
    <div class="card" style="margin-bottom:1.5rem">
        <div class="row-between"><span>{{ __('Progress') }}</span><strong><span data-course-progress-text>{{ display_number($summary['percent']) }}</span>%</strong></div>
        <div class="progress"><span data-course-progress style="width:{{ $summary['percent'] }}%"></span></div>
        @if($enrollment?->completed_at)<p class="small" style="margin:.6rem 0 0">✓ {{ __('Course completed') }} — {{ locale_date($enrollment->completed_at, 'Y-m-d') }}</p>@endif
    </div>
    <div class="detail-grid">
        <div class="card">
            <h2>{{ __('Course content') }}</h2>
            @forelse($course->chapters as $chapter)
                <details class="curriculum" open>
                    <summary><span>{{ $chapter->title }}</span><span class="small muted">{{ display_number($chapter->lessons->count()) }}</span></summary>
                    @foreach($chapter->lessons as $lesson)
                        @php($p = $progressMap[$lesson->id] ?? null)
                        <div class="lesson-row">
                            <span class="idx">{{ display_number($loop->iteration) }}</span>
                            <div class="grow"><a href="{{ route('learn.lesson', [$course->slug, $lesson->id]) }}" style="color:var(--text)">{{ $lesson->title }}</a>
                                <div class="small muted">{{ __('Duration') }}: {{ display_number($lesson->duration_minutes) }} {{ __('minutes') }}</div>
                            </div>
                            <span class="small muted">{{ display_number($lesson->duration_minutes) }}′</span>
                            @if($p && $p->completed_at)<span class="check-dot done" aria-label="{{ __('Completed') }}"></span>@elseif($p)<span class="check-dot" aria-label="{{ __('In progress') }}"></span>@endif
                        </div>
                    @endforeach
                </details>
            @empty
                @foreach($course->lessons as $lesson)
                    <div class="lesson-row"><div class="grow"><a href="{{ route('learn.lesson', [$course->slug, $lesson->id]) }}">{{ $lesson->title }}</a></div>@if(isset($progressMap[$lesson->id]) && $progressMap[$lesson->id]->completed_at)<span class="check-dot done"></span>@endif</div>
                @endforeach
            @endforelse
        </div>
        <aside class="card stack">
            <h3>{{ __('Exercises for this course') }}</h3>
            @forelse($exercises as $exercise)
                <a href="{{ route('exercises.show', $exercise->slug) }}">{{ $exercise->title }} <span class="small muted">({{ \App\Models\Exercise::TYPES[$exercise->type] ?? $exercise->type }})</span></a>
            @empty
                <p class="small muted">{{ __('No items yet.') }}</p>
            @endforelse
            <div class="divider"></div>
            <h3>{{ __('Completion rules') }}</h3>
            <ul class="list-tight small muted">
                <li>{{ __('Video and audio lessons complete after') }} {{ display_number($course->completion_min_watch_percent) }}% {{ __('watched time.') }}</li>
                <li>{{ __('Text lessons complete with the complete action.') }}</li>
                @if($course->completion_require_exercises)<li>{{ __('Required exercises must be passed.') }}</li>@endif
                @if($course->certificate_enabled)<li>{{ __('Certificate') }}: {{ site_setting('certificate_disclaimer') }}</li>@endif
            </ul>
        </aside>
    </div>
</section>
@endsection
