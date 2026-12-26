@extends('layouts.app')
@section('title', $deck->title.' | '.__('Vocabulary'))
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('vocabulary.index') }}">{{ __('My vocabulary') }}</a> / {{ $deck->title }}</nav>
    <div class="row-between" style="margin-top:.8rem"><div><h1 style="margin:0">{{ $deck->title }}</h1><p class="muted" style="margin:.3rem 0 0">{{ $deck->description }}</p></div><a class="btn btn-outline" href="{{ route('vocabulary.study', ['deck' => $deck->id]) }}">{{ __('Start reviewing') }}</a></div>
    <div class="stack" style="margin-top:1.2rem">
        @forelse($deck->words as $word)
            @php($entry = $entries[$word->id] ?? null)
            <div class="card">
                <div class="row-between">
                    <div>
                        <strong dir="ltr" style="font-size:1.1rem">{{ $word->word }}</strong> @if($word->phonetic)<span class="muted small ltr">/{{ $word->phonetic }}/</span>@endif
                        @if($word->meaning_fa)<div>{{ $word->meaning_fa }}</div>@endif
                        @if($word->definition_en)<div class="small muted ltr">{{ $word->definition_en }}</div>@endif
                        @if($word->example_en)<div class="small ltr">“{{ $word->example_en }}”</div>@endif
                        @if($word->synonyms || $word->antonyms)<div class="small muted">@if($word->synonyms)Synonyms: {{ $word->synonyms }}@endif @if($word->antonyms) · Antonyms: {{ $word->antonyms }}@endif</div>@endif
                    </div>
                    <div class="center">
                        @if($entry)
                            <span class="badge {{ $entry->status === 'known' ? 'badge-ok' : ($entry->status === 'difficult' ? 'badge-err' : 'badge-primary') }}">{{ __(ucfirst($entry->status)) }}</span>
                            <div class="small muted">{{ __('Due now') }}: {{ locale_date($entry->due_at, 'Y-m-d') }}</div>
                        @else
                            <form method="POST" action="{{ route('vocabulary.add-word', $word) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('Add to my words') }}</button></form>
                        @endif
                    </div>
                </div>
            </div>
        @empty
            <div class="empty">{{ __('No items yet.') }}</div>
        @endforelse
    </div>
</section>
@endsection
