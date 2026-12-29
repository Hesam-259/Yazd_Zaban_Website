@extends('layouts.app')
@section('title', $exercise->title.' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('exercises.index') }}">{{ __('Exercises') }}</a> / {{ $exercise->title }}</nav>
    <div class="row-between" style="margin-top:.8rem">
        <h1 style="margin:0">{{ $exercise->title }}</h1>
        <div class="btn-row"><span class="badge badge-primary">{{ $exercise->level }}</span><span class="badge">{{ \App\Models\Exercise::TYPES[$exercise->type] ?? $exercise->type }}</span>@if($exercise->time_limit_minutes)<span class="badge badge-warn">{{ display_number($exercise->time_limit_minutes) }} {{ __('minutes') }}</span>@endif</div>
    </div>
    @if($exercise->instructions)<p class="muted">{{ $exercise->instructions }}</p>@endif
    @if($exercise->passage)<div class="card prose" style="margin-bottom:1rem;white-space:pre-line">{{ $exercise->passage }}</div>@endif
    @php($exerciseExternal = $exercise->media_url && preg_match('#^(https?:)?//#i', trim((string) $exercise->media_url)))
    @php($exercisePaid = $exercise->course && (int) $exercise->course->finalPrice() > 0)
    @if($exercise->media_url && (! $exerciseExternal || ! $exercisePaid))
        @php($exerciseMedia = $attempt ? $exercise->snapshot_media : null)
        <audio controls preload="none" style="width:100%;margin-bottom:1rem" src="{{ $attempt ? protected_attempt_media_url($attempt->id, 0, 'media_url', $exerciseMedia, $exercise->media_url) : protected_media_url('exercise', $exercise->id, 'media_url', $exercise->media_url) }}"></audio>
    @elseif($exerciseExternal && $exercisePaid)
        <div class="alert">{{ __('This paid exercise media is hosted externally and cannot be protected. Ask the administrator to upload it to private storage.') }}</div>
    @endif
    @if(in_array($exercise->type, ['writing', 'speaking', 'pronunciation'], true))
        <div class="card stack">
            <p class="muted" style="margin:0">{{ __('This is a productive task. Your answer is reviewed by an instructor. Automatic grading cannot judge writing or speaking reliably.') }}</p>
            <a class="btn" href="{{ route('submissions.create', ['exercise_id' => $exercise->id, 'type' => in_array($exercise->type, ['speaking', 'pronunciation'], true) ? 'speaking' : 'writing']) }}">{{ $exercise->type === 'writing' ? __('Submit writing') : __('Submit recording') }}</a>
        </div>
    @else
        @if($expired)
            <div class="alert">{{ __('The time limit for your attempt has ended. This attempt cannot be submitted.') }}
                <form method="POST" action="{{ route('exercises.start', $exercise->slug) }}" style="margin-top:.6rem">@csrf<button class="btn btn-sm" type="submit">{{ __('Start a new attempt') }}</button></form>
            </div>
        @elseif($needsStart)
            <div class="alert">{{ __('Start a new attempt to answer this exercise.') }}
                <form method="POST" action="{{ route('exercises.start', $exercise->slug) }}" style="margin-top:.6rem">@csrf<button class="btn btn-sm" type="submit">{{ __('Start a new attempt') }}</button></form>
            </div>
        @else
        <form method="POST" action="{{ route('exercises.submit', $exercise->slug) }}" class="stack">
            @csrf
            <input type="hidden" name="attempt_id" value="{{ $attempt->id }}">
            @if($questions->first()?->legacy_snapshot)
                <div class="alert">{{ __('This attempt was created before content snapshots existed. It shows the current exercise content.') }}</div>
            @endif
            @forelse($questions as $question)
                <div class="question-card">
                    <div class="q-head"><strong>{{ display_number($loop->iteration) }}. {{ $question->question }}</strong><span class="badge">{{ display_number($question->points) }} pt</span></div>
                    @php($qImageBlocked = $exercisePaid && $question->image_path && preg_match('#^(https?:)?//#i', trim((string) $question->image_path)))
                    @php($qAudioBlocked = $exercisePaid && $question->audio_url && preg_match('#^(https?:)?//#i', trim((string) $question->audio_url)))
                    @if($question->image_path && ! $qImageBlocked)<img src="{{ protected_attempt_media_url($attempt->id, $question->id, 'image_path', $question->snapshot_image_media, $question->image_path) }}" alt="" style="max-height:220px;margin-bottom:.6rem">@endif
                    @if($question->audio_url && ! $qAudioBlocked)<audio controls preload="none" src="{{ protected_attempt_media_url($attempt->id, $question->id, 'audio_url', $question->snapshot_audio_media, $question->audio_url) }}" style="width:100%;margin-bottom:.6rem"></audio>@endif
                    @if($qImageBlocked || $qAudioBlocked)<div class="alert">{{ __('This question uses external media that cannot be protected for a paid course.') }}</div>@endif
                    @if(in_array($question->type, ['multiple_choice', 'true_false'], true))
                        @foreach(($question->options ?? ($question->type === 'true_false' ? ['True', 'False'] : [])) as $option)
                            <label class="option"><input type="radio" name="answers[{{ $question->id }}]" value="{{ $option }}"> <span dir="ltr">{{ $option }}</span></label>
                        @endforeach
                    @elseif($question->type === 'fill_blank')
                        <input type="text" name="answers[{{ $question->id }}]" dir="ltr" placeholder="{{ __('Your answer') }}" aria-label="{{ __('Your answer') }}">
                    @else
                        <textarea name="answers[{{ $question->id }}]" placeholder="{{ __('Your answer') }}" aria-label="{{ __('Your answer') }}"></textarea>
                    @endif
                </div>
            @empty
                <div class="empty">{{ __('No questions yet.') }}</div>
            @endforelse
            @if($questions->isNotEmpty())<button class="btn btn-lg" type="submit">{{ __('Submit answers') }}</button>@endif
        </form>
        @endif
    @endif
    @if($attempts->isNotEmpty())
        <div class="card" style="margin-top:1.5rem">
            <h2>{{ __('Attempt history') }}</h2>
            @foreach($attempts as $attempt)
                <div class="list-item">
                    <span>{{ locale_date($attempt->submitted_at, 'Y-m-d H:i') }} — {{ $attempt->status === 'graded' ? __('Graded') : __('Pending review') }}</span>
                    <span>@if($attempt->score !== null)<strong>{{ display_number(rtrim(rtrim(number_format($attempt->score, 1), '0'), '.')) }}/{{ display_number(rtrim(rtrim(number_format($attempt->max_score, 1), '0'), '.')) }}</strong>@endif <a class="btn btn-sm btn-ghost" href="{{ route('exercises.result', $attempt) }}">{{ __('View') }}</a></span>
                </div>
            @endforeach
        </div>
    @endif
</section>
@endsection
