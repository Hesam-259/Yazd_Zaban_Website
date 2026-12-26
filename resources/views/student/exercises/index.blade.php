@extends('layouts.app')
@section('title', __('Exercises').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Exercises') }}</span><h1>{{ __('Exercises') }}</h1><p class="muted" style="margin:0">{{ __('Practice grammar, vocabulary, reading, listening, writing and speaking at your level.') }}</p></div></div>
    @include('student._nav')
    <form method="GET" class="filters">
        <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type"><option value="">{{ __('All types') }}</option>@foreach($types as $key => $label)<option value="{{ $key }}" @selected(request('type') === $key)>{{ $label }}</option>@endforeach</select></div>
        <div class="field"><label for="level">{{ __('Level') }}</label><select id="level" name="level"><option value="">{{ __('All levels') }}</option>@foreach(config('yazd.levels') as $lv)<option value="{{ $lv }}" @selected(request('level') === $lv)>{{ $lv }}</option>@endforeach</select></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
        <a class="btn btn-ghost" href="{{ route('exercises.index') }}">{{ __('Clear filters') }}</a>
    </form>
    @if($exercises->isEmpty())
        <div class="empty">{{ __('No results found.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($exercises as $exercise)
                <article class="card stack" style="gap:.5rem">
                    <div class="row-between"><span class="badge badge-primary">{{ $exercise->level }}</span><span class="chip">{{ $types[$exercise->type] ?? $exercise->type }}</span></div>
                    <h2 style="font-size:1.12rem;margin:0"><a href="{{ route('exercises.show', $exercise->slug) }}" style="color:var(--text)">{{ $exercise->title }}</a></h2>
                    <p class="small muted" style="margin:0">{{ \Illuminate\Support\Str::limit($exercise->instructions, 110) }}</p>
                    <div class="row-between"><span class="small muted">{{ $exercise->course?->title }}</span><a class="btn btn-sm" href="{{ route('exercises.show', $exercise->slug) }}">{{ __('Start') }}</a></div>
                </article>
            @endforeach
        </div>
        {{ $exercises->links() }}
    @endif
</section>
@endsection
