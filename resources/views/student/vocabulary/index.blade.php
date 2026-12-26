@extends('layouts.app')
@section('title', __('My vocabulary').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('My vocabulary') }}</span><h1>{{ __('My vocabulary') }}</h1><p class="muted" style="margin:0">{{ __('Add words from the collections and review them on a fixed spaced schedule.') }}</p></div><div class="btn-row"><a class="btn" href="{{ route('vocabulary.study') }}">{{ __('Review now') }} ({{ display_number($dueCount) }})</a><a class="btn btn-outline" href="{{ route('vocabulary.mine') }}">{{ __('My words') }}</a></div></div>
    @include('student._nav')
    <div class="stat-grid" style="margin-bottom:1.5rem">
        <div class="stat"><div class="num">{{ display_number($totalWords) }}</div><div class="lbl">{{ __('Words') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($dueCount) }}</div><div class="lbl">{{ __('Due now') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($knownCount) }}</div><div class="lbl">{{ __('Known') }}</div></div>
        <div class="stat"><div class="num">{{ display_number($difficultCount) }}</div><div class="lbl">{{ __('Difficult') }}</div></div>
    </div>
    <div class="grid grid-3">
        @forelse($decks as $deck)
            <article class="card stack" style="gap:.5rem">
                <div class="row-between"><span class="badge badge-primary">{{ $deck->level }}</span>@if($deck->category)<span class="chip">{{ $deck->category }}</span>@endif</div>
                <h2 style="font-size:1.12rem;margin:0"><a href="{{ route('vocabulary.deck', $deck->slug) }}" style="color:var(--text)">{{ $deck->title }}</a></h2>
                <p class="small muted" style="margin:0">{{ \Illuminate\Support\Str::limit($deck->description, 110) }}</p>
                <div class="row-between"><span class="small muted">{{ display_number($deck->words_count) }} {{ __('Words') }}</span><a class="btn btn-sm" href="{{ route('vocabulary.study', ['deck' => $deck->id]) }}">{{ __('Start reviewing') }}</a></div>
            </article>
        @empty
            <div class="empty">{{ __('No items yet.') }}</div>
        @endforelse
    </div>
</section>
@endsection
