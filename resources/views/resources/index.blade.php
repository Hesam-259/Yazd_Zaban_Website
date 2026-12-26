@extends('layouts.app')
@section('title', __('Resources').' | '.site_name())
@section('meta_description', __('Free English learning resources: grammar, vocabulary, listening, reading, writing and speaking prompts for B1 to C2.'))
@section('content')
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Resource center') }}</span><h1>{{ __('Free resources for every level') }}</h1><p>{{ __('Articles, vocabulary collections, grammar explanations, listening and reading resources, speaking prompts, writing exercises and worksheets.') }}</p></div>
    </div>
    <form method="GET" class="filters" role="search">
        <div class="field grow"><label for="q">{{ __('Search resources') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
        <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type"><option value="">{{ __('All types') }}</option>@foreach($types as $key => $label)<option value="{{ $key }}" @selected(request('type') === $key)>{{ $label }}</option>@endforeach</select></div>
        <div class="field"><label for="level">{{ __('Level') }}</label><select id="level" name="level"><option value="">{{ __('All levels') }}</option>@foreach(config('yazd.levels') as $lv)<option value="{{ $lv }}" @selected(request('level') === $lv)>{{ $lv }}</option>@endforeach</select></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
        <a class="btn btn-ghost" href="{{ route('resources.index') }}">{{ __('Clear filters') }}</a>
    </form>
    @if($resources->isEmpty())
        <div class="empty">{{ __('No results found.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($resources as $resource)
                <article class="card stack" style="gap:.5rem">
                    <div class="row-between"><span class="badge badge-primary">{{ $resource->level ?? '—' }}</span><span class="chip">{{ $types[$resource->type] ?? $resource->type }}</span></div>
                    <h2 style="font-size:1.15rem;margin:0"><a href="{{ route('resources.show', $resource->slug) }}" style="color:var(--text)">{{ $resource->title }}</a></h2>
                    <p class="small muted" style="margin:0">{{ \Illuminate\Support\Str::limit($resource->summary, 130) }}</p>
                    <div class="row-between"><span class="badge {{ $resource->is_free ? 'badge-ok' : '' }}">{{ $resource->is_free ? __('Free') : __('Paid') }}</span><a class="btn btn-sm btn-outline" href="{{ route('resources.show', $resource->slug) }}">{{ __('Open resource') }}</a></div>
                </article>
            @endforeach
        </div>
        {{ $resources->links() }}
    @endif
</section>
@endsection
