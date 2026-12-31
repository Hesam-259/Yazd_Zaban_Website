@extends('layouts.app')
@section('title', __('Exercise grading').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Teacher panel') }}</span><h1>{{ __('Exercise grading') }}</h1></div></div>
    @include('teacher._nav')
    @if($errors->any())<div class="alert alert-error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @if($attempts->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="stack">
            @foreach($attempts as $attempt)
                <div class="card stack">
                    <div class="row-between">
                        <div><strong>{{ $attempt->exercise?->title }}</strong><div class="small muted">{{ $attempt->user?->name }} · {{ locale_date($attempt->submitted_at, 'Y-m-d H:i') }}</div></div>
                        <span class="badge badge-warn">{{ __('Pending review') }} · {{ display_number(rtrim(rtrim(number_format((float) $attempt->max_score, 1), '0'), '.')) }} pt</span>
                    </div>
                    @if($attempt->exercise)
                        @php($snapshotQuestions = app(\App\Services\ExerciseService::class)->questionsForAttempt($attempt))
                        @if($snapshotQuestions->first()?->legacy_snapshot)
                            <div class="alert">{{ __('Legacy attempt: it has no saved question snapshot. Current questions are shown.') }}</div>
                        @endif
                        @foreach($snapshotQuestions as $question)
                            @php($detail = $attempt->answers[$question->id] ?? [])
                            <div class="small"><strong>{{ $question->question }}</strong><div dir="ltr">{{ $detail['given'] ?? '—' }}</div></div>
                        @endforeach
                    @endif
                    <form method="POST" action="{{ route('teacher.exercise-attempts.grade', $attempt) }}" class="form-grid two">
                        @csrf
                        <div class="field"><label for="score-{{ $attempt->id }}">{{ __('Score') }} (0–{{ rtrim(rtrim(number_format((float) $attempt->max_score, 1), '0'), '.') }})</label><input id="score-{{ $attempt->id }}" type="number" name="score" min="0" max="{{ (float) $attempt->max_score }}" step="0.01" required></div>
                        <div class="field" style="grid-column:1/-1"><label for="feedback-{{ $attempt->id }}">{{ __('Feedback') }}</label><textarea id="feedback-{{ $attempt->id }}" name="feedback" rows="3">{{ old('feedback') }}</textarea></div>
                        <button class="btn" type="submit">{{ __('Save') }}</button>
                    </form>
                </div>
            @endforeach
        </div>
        {{ $attempts->links() }}
    @endif
</section>
@endsection
