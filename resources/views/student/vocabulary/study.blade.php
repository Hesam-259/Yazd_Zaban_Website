@extends('layouts.app')
@section('title', __('Vocabulary review').' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('vocabulary.index') }}">{{ __('My vocabulary') }}</a> / {{ __('Review now') }}</nav>
    <h1>{{ __('Vocabulary review') }}</h1>
    <p class="muted">{{ __('Show the answer, then mark whether you remembered it. Correct answers move to the next box; wrong answers return to box 1. Intervals: 1, 3, 7, 14, 30 days.') }}</p>
    @if($entries->isEmpty())
        <div class="empty">{{ __('No cards due now.') }} <a href="{{ route('vocabulary.index') }}">{{ __('Browse decks') }}</a></div>
    @else
        @php($entry = $entries->first())
        <div class="card flashcard">
            <div class="small muted">{{ $entry->word->deck?->title }} · {{ count($entries) }} {{ __('Due now') }}</div>
            <div class="word" dir="ltr">{{ $entry->word->word }}</div>
            @if($entry->word->phonetic)<div class="phonetic ltr">/{{ $entry->word->phonetic }}/</div>@endif
            <details style="margin-top:1rem">
                <summary class="btn btn-outline" style="display:inline-flex">{{ __('Show answer') }}</summary>
                <div style="margin-top:1rem">
                    @if($entry->word->meaning_fa)<div style="font-size:1.15rem">{{ $entry->word->meaning_fa }}</div>@endif
                    @if($entry->word->definition_en)<div class="muted ltr">{{ $entry->word->definition_en }}</div>@endif
                    @if($entry->word->example_en)<div class="small ltr" style="margin-top:.4rem">“{{ $entry->word->example_en }}”</div>@endif
                </div>
            </details>
            <div class="btn-row" style="justify-content:center;margin-top:1.4rem">
                <form method="POST" action="{{ route('vocabulary.review') }}">@csrf<input type="hidden" name="entry_id" value="{{ $entry->id }}"><input type="hidden" name="result" value="wrong"><button class="btn btn-ghost" type="submit">{{ __('I forgot') }}</button></form>
                <form method="POST" action="{{ route('vocabulary.review') }}">@csrf<input type="hidden" name="entry_id" value="{{ $entry->id }}"><input type="hidden" name="result" value="correct"><button class="btn" type="submit">{{ __('I knew it') }}</button></form>
            </div>
        </div>
        <p class="small muted center" style="margin-top:1rem">{{ __('Card') }} 1 / {{ display_number(count($entries)) }}</p>
    @endif
</section>
@endsection
