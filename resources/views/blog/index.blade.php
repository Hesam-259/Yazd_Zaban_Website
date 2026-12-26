@extends('layouts.app')
@section('title', __('Blog').' | '.site_name())
@section('meta_description', __('English learning articles for Persian-speaking learners: grammar, vocabulary, speaking, writing and exam tips.'))
@section('content')
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Blog') }}</span><h1>{{ __('Educational blog') }}</h1><p>{{ __('Practical articles about learning English at B1–C2, exam preparation and everyday usage.') }}</p></div>
    </div>
    <form method="GET" class="filters" role="search">
        <div class="field grow"><label for="q">{{ __('Search articles') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
        <div class="field"><label for="category">{{ __('Category') }}</label><select id="category" name="category"><option value="">{{ __('All categories') }}</option>@foreach($categories as $category)<option value="{{ $category->slug }}" @selected(request('category') === $category->slug)>{{ $category->name() }}</option>@endforeach</select></div>
        <div class="field"><label for="tag">{{ __('Tags') }}</label><input id="tag" type="text" name="tag" value="{{ request('tag') }}"></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
        <a class="btn btn-ghost" href="{{ route('blog.index') }}">{{ __('Clear filters') }}</a>
    </form>
    @if($articles->isEmpty())
        <div class="empty">{{ __('No results found.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($articles as $article)
                <article class="card stack" style="gap:.5rem">
                    <div class="row-between"><span class="chip">{{ $article->category?->name() ?? __('Blog') }}</span><span class="small muted">{{ display_number($article->reading_minutes) }} {{ __('minutes read') }}</span></div>
                    <h2 style="font-size:1.2rem;margin:0"><a href="{{ route('blog.show', $article->slug) }}" style="color:var(--text)">{{ $article->title }}</a></h2>
                    <p class="small muted" style="margin:0">{{ \Illuminate\Support\Str::limit($article->excerpt, 130) }}</p>
                    <div class="small muted">{{ __('Author') }}: {{ $article->author?->name ?? site_name() }} · {{ locale_date($article->published_at, 'Y-m-d') }}</div>
                </article>
            @endforeach
        </div>
        {{ $articles->links() }}
    @endif
</section>
@endsection
