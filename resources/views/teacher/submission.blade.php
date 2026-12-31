@extends('layouts.app')
@section('title', __('Submission').' | '.__('Teacher panel'))
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('teacher.submissions') }}">{{ __('Submissions') }}</a></nav>
    <div class="row-between" style="margin-top:.8rem"><h1 style="margin:0">{{ __('Submission') }}</h1><span class="badge {{ $submission->status === 'graded' ? 'badge-ok' : 'badge-warn' }}">{{ $submission->status === 'graded' ? __('Graded') : __('Pending review') }}</span></div>
    <div class="card stack" style="margin-top:1rem">
        <div class="small muted">{{ __('Student') }}: {{ $submission->user->name }} · {{ $submission->type === 'writing' ? __('Writing practice') : __('Speaking practice') }} @if($submission->course) · {{ $submission->course->title }}@endif · {{ locale_date($submission->created_at) }}</div>
        @if($submission->prompt)<div><strong>{{ __('Prompt') }}:</strong> <div class="prose" style="white-space:pre-line">{{ $submission->prompt }}</div></div>@endif
        @if($submission->prompt_media_url)
            @php($pmExternal = preg_match('#^(https?:)?//#i', trim((string) $submission->prompt_media_url)))
            @if(! $pmExternal)
                <div><audio controls preload="none" style="width:100%" src="{{ protected_media_url('exercise', $submission->exercise_id, 'media_url', $submission->prompt_media_url) }}"></audio></div>
            @endif
        @endif
        @if($submission->text_content)<div class="prose" dir="ltr" style="white-space:pre-line">{{ $submission->text_content }}</div>@endif
        @if($submission->audio_path)<audio controls preload="none" style="width:100%" src="{{ route('submissions.audio', $submission) }}"></audio>@endif
    </div>
    <form method="POST" action="{{ route('teacher.submission.grade', $submission) }}" class="card form-grid" style="margin-top:1rem">
        @csrf
        <h2 style="margin:0">{{ __('Feedback') }}</h2>
        <div class="field"><label for="score">{{ __('Score') }} (0–100)</label><input id="score" type="number" name="score" min="0" max="100" step="0.5" value="{{ old('score', $submission->score) }}" required></div>
        @foreach(\App\Models\Submission::RUBRIC as $key => $label)
            <div class="field"><label for="rubric_{{ $key }}">{{ $label }} (0–9)</label><input id="rubric_{{ $key }}" type="number" name="rubric[{{ $key }}]" min="0" max="9" step="0.5" value="{{ old('rubric.'.$key, $submission->rubric[$key] ?? '') }}"></div>
        @endforeach
        <div class="field"><label for="feedback">{{ __('Feedback') }}</label><textarea id="feedback" name="feedback" rows="6" required>{{ old('feedback', $submission->feedback) }}</textarea></div>
        <p class="small muted" style="margin:0">{{ __('Grading is done by a human instructor. Automated AI scoring is not used.') }}</p>
        <button class="btn" type="submit">{{ __('Save') }}</button>
    </form>
</section>
@endsection
