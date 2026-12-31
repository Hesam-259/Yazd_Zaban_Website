@extends('layouts.app')
@section('title', $lesson->title.' | '.$course->title)
@section('content')
<section class="section container">
    <div class="player-grid">
        <div>
            <nav class="small muted"><a href="{{ route('learn.course', $course->slug) }}">{{ $course->title }}</a> / {{ $lesson->title }}</nav>
            <div class="row-between" style="margin:.6rem 0 1rem">
                <h1 style="margin:0;font-size:1.7rem">{{ $lesson->title }}</h1>
                <div class="btn-row">
                    <span class="small muted">{{ __('Progress') }}: <span data-course-progress-text>{{ display_number($summary['percent'] ?? 0) }}</span>%</span>
                    <span class="check-dot {{ $progress?->completed_at ? 'done' : '' }}" data-lesson-complete-state aria-label="{{ __('Completed') }}"></span>
                </div>
            </div>
            @if(! $hasAccess)
                <div class="alert">{{ __('This is a free preview lesson. Enroll in the course to access all lessons.') }} <a href="{{ route('courses.show', $course->slug) }}">{{ __('Enroll now') }}</a></div>
            @endif
            @if($lesson->objectives)<p class="muted">{{ $lesson->objectives }}</p>@endif
            @php($progressUrl = route('learn.progress', [$course->slug, $lesson->id]))
            @php($durationSeconds = $lesson->duration_minutes * 60)
            @php($lessonMediaExternal = $lesson->media_url && preg_match('#^(https?:)?//#i', trim((string) $lesson->media_url)))
            @php($allowExternalLessonMedia = $lesson->is_free_preview || (int) $course->finalPrice() <= 0)
            @php($lessonMediaUrl = $lessonMediaExternal ? ($allowExternalLessonMedia ? $lesson->media_url : null) : protected_media_url('lesson', $lesson->id, 'media_url', $lesson->media_url))
            <div data-progress-url="{{ $progressUrl }}" data-lesson-seconds="{{ $durationSeconds }}" data-watched-seconds="{{ (int) ($progress?->watched_seconds ?? 0) }}" data-last-position="{{ (int) ($progress?->last_position_seconds ?? 0) }}">
                @if($lesson->type === 'video')
                    @if($lessonMediaUrl)
                        <video class="media-frame" controls preload="metadata" playsinline data-start-position="{{ $progress?->last_position_seconds ?? 0 }}" src="{{ $lessonMediaUrl }}">
                            {{ __('Your browser does not support video playback.') }}
                        </video>
                    @else
                        <div class="empty">{{ __('No video is attached to this lesson yet.') }}</div>
                    @endif
                @elseif($lesson->type === 'audio')
                    <div class="card" style="margin-bottom:1rem">
                        @if($lessonMediaUrl)
                            <audio controls preload="metadata" style="width:100%" data-start-position="{{ $progress?->last_position_seconds ?? 0 }}" src="{{ $lessonMediaUrl }}"></audio>
                        @else
                            <div class="empty">{{ __('No audio is attached to this lesson yet.') }}</div>
                        @endif
                    </div>
                @elseif($lesson->type === 'pdf')
                    @if($lessonMediaUrl)
                        @if($allowExternalLessonMedia && safe_embed_url($lesson->media_url))
                            <iframe class="media-frame" sandbox="allow-scripts allow-same-origin allow-presentation" referrerpolicy="no-referrer" loading="lazy" style="aspect-ratio:4/3;background:var(--surface-2)" src="{{ safe_embed_url($lesson->media_url) }}" title="{{ $lesson->title }}"></iframe>
                        @else
                            <div class="alert"><a class="btn btn-outline" href="{{ $lessonMediaUrl }}" target="_blank" rel="noopener noreferrer nofollow">{{ __('Open media') }}</a></div>
                        @endif
                    @endif
                @endif
                @if($lesson->content)
                    <div class="card prose">{!! nl2br(e($lesson->content)) !!}</div>
                @endif
                <div class="btn-row" style="margin-top:1rem">
                    @if($lesson->type === 'text' || $lesson->type === 'pdf')
                        @if($hasAccess && ! $progress?->completed_at)
                            <button class="btn" type="button" data-complete-lesson>{{ __('Mark as complete') }}</button>
                        @elseif($progress?->completed_at)
                            <span class="badge badge-ok">{{ __('Completed') }}</span>
                        @endif
                    @else
                        <span class="small muted">{{ __('Video and audio lessons complete after') }} {{ display_number($course->completion_min_watch_percent) }}% {{ __('watched time.') }}</span>
                    @endif
                    @if($lesson->attachment_path && $lesson->downloadable && $hasAccess)
                        <a class="btn btn-outline" href="{{ route('learn.attachment', [$course->slug, $lesson->id]) }}">{{ __('Download attachment') }}</a>
                    @endif
                </div>
            </div>

            @if($lesson->exercises && $lesson->exercises->isNotEmpty())
                <div class="card" style="margin-top:1.2rem">
                    <h2>{{ __('Exercises') }}</h2>
                    @foreach($lesson->exercises as $exercise)
                        <div class="list-item"><a href="{{ route('exercises.show', $exercise->slug) }}">{{ $exercise->title }}</a><span class="badge">{{ \App\Models\Exercise::TYPES[$exercise->type] ?? $exercise->type }}</span></div>
                    @endforeach
                </div>
            @endif

            <div class="btn-row" style="margin-top:1.4rem;justify-content:space-between">
                @if($prevLesson)<a class="btn btn-ghost" href="{{ route('learn.lesson', [$course->slug, $prevLesson->id]) }}">→ {{ __('Previous') }}</a>@else<span></span>@endif
                @if($nextLesson)<a class="btn" href="{{ route('learn.lesson', [$course->slug, $nextLesson->id]) }}">{{ __('Next') }} ←</a>@endif
            </div>
        </div>
        <aside class="card lesson-sidebar">
            <h3>{{ __('Course content') }}</h3>
            <div class="curriculum" style="padding:0 .8rem .8rem">
                @foreach($chapters as $chapter)
                    <details open>
                        <summary style="padding:.5rem .3rem;font-size:.88rem">{{ $chapter->title }}</summary>
                        @foreach($chapter->lessons as $item)
                            <div class="lesson-row" style="padding:.45rem .3rem;border-top:0;gap:.45rem">
                                <span class="check-dot {{ in_array($item->id, $completedIds, true) ? 'done' : '' }}" style="width:16px;height:16px"></span>
                                <div class="grow" style="font-size:.86rem">
                                    @if($hasAccess || $item->is_free_preview)
                                        <a href="{{ route('learn.lesson', [$course->slug, $item->id]) }}" style="color:{{ $item->id === $lesson->id ? 'var(--primary)' : 'var(--text)' }};font-weight:{{ $item->id === $lesson->id ? '700' : '400' }}">{{ $item->title }}</a>
                                    @else
                                        <span class="muted">{{ $item->title }}</span>
                                    @endif
                                </div>
                                <span class="small muted">{{ display_number($item->duration_minutes) }}′</span>
                            </div>
                        @endforeach
                    </details>
                @endforeach
            </div>
        </aside>
    </div>
</section>
@endsection
