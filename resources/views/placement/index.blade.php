@extends('layouts.app')
@section('title', __('Placement test').' | '.site_name())
@section('meta_description', __('A short English placement test that suggests a starting CEFR level between B1 and C2. It is an initial estimate, not an official certificate.'))
@section('content')
<section class="section container narrow">
    <span class="eyebrow">{{ __('Placement test') }}</span>
    <h1>{{ __('Find your English level') }}</h1>
    <p class="muted">{{ __('Answer the questions below. The test looks at grammar and vocabulary and suggests a starting CEFR level. This result is an initial estimate, not an official certificate.') }}</p>
    @if($questions->isEmpty())
        <div class="empty">{{ __('No placement questions are active yet.') }}</div>
    @else
        <form method="POST" action="{{ route('placement.submit') }}" class="stack">
            @csrf
            @foreach($questions as $question)
                <div class="question-card">
                    <div class="q-head"><strong>{{ display_number($loop->iteration) }}. {{ $question->question }}</strong><span class="badge">{{ $question->level }}</span></div>
                    @if($question->type === 'fill_blank')
                        <div class="field"><label for="ans-{{ $question->id }}">{{ __('Your answer') }}</label><input id="ans-{{ $question->id }}" type="text" name="answers[{{ $question->id }}]" dir="ltr" autocomplete="off"></div>
                    @else
                        @foreach(($question->options ?? []) as $i => $option)
                            <label class="option"><input type="radio" name="answers[{{ $question->id }}]" value="{{ $option }}"> <span dir="ltr">{{ $option }}</span></label>
                        @endforeach
                    @endif
                </div>
            @endforeach
            <button class="btn btn-lg" type="submit">{{ __('Get started') }}</button>
        </form>
    @endif
</section>
@endsection
