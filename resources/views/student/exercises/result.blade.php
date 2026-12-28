@extends('layouts.app')
@section('title', $attempt->exercise->title.' | '.__('Result'))
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('exercises.index') }}">{{ __('Exercises') }}</a> / <a href="{{ route('exercises.show', $attempt->exercise->slug) }}">{{ $attempt->exercise->title }}</a> / {{ __('Result') }}</nav>
    <h1>{{ __('Result') }}</h1>
    <div class="card row-between">
        <div><strong>{{ $attempt->exercise->title }}</strong><div class="small muted">{{ locale_date($attempt->submitted_at) }}</div></div>
        <div class="center">
            @if($attempt->needs_manual_grading)
                <span class="badge badge-warn">{{ __('Pending review') }}</span>
            @else
                <div class="num" style="font-size:1.6rem;font-weight:700">{{ display_number(rtrim(rtrim(number_format($attempt->score, 1), '0'), '.')) }} / {{ display_number(rtrim(rtrim(number_format($attempt->max_score, 1), '0'), '.')) }}</div>
                <div class="small muted">{{ __('Score') }}</div>
            @endif
        </div>
    </div>
    @if($attempt->feedback)<div class="alert" style="margin-top:1rem"><strong>{{ __('Feedback') }}:</strong> {{ $attempt->feedback }}</div>@endif
    @foreach($questions as $question)
        @php($detail = $attempt->answers[$question->id] ?? [])
        <div class="question-card">
            <div class="q-head"><strong>{{ display_number($loop->iteration) }}. {{ $question->question }}</strong>
                @if(($detail['correct'] ?? null) === true)<span class="badge badge-ok">{{ __('Correct') }}</span>@elseif(($detail['correct'] ?? null) === false)<span class="badge badge-err">{{ __('Incorrect') }}</span>@else<span class="badge badge-warn">{{ __('Pending review') }}</span>@endif
            </div>
            <div class="small">{{ __('Your answer') }}: <span dir="ltr">{{ $detail['given'] ?? '—' }}</span></div>
            @if($revealAnswers && ($detail['correct'] ?? null) !== true)
                <div class="small">{{ __('Correct answer') }}: <span dir="ltr">{{ $question->correct_answer }}</span></div>
            @endif
            @if($revealAnswers && $question->explanation)<div class="small muted" style="margin-top:.3rem">{{ __('Explanation') }}: {{ $question->explanation }}</div>@endif
            @if(! $revealAnswers && $attempt->needs_manual_grading)
                <div class="small muted" style="margin-top:.3rem">{{ __('Correct answers and explanations are hidden until review is complete.') }}</div>
            @endif
        </div>
    @endforeach
    <a class="btn btn-outline" href="{{ route('exercises.show', $attempt->exercise->slug) }}">{{ __('Retake test') }}</a>
</section>
@endsection
