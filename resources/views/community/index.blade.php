@extends('layouts.app')
@section('title', __('Community').' | '.site_name())
@section('content')
<section class="section container">
    <div class="section-title">
        <div><span class="eyebrow">{{ __('Community') }}</span><h1>{{ __('Community discussions') }}</h1><p>{{ __('Ask questions about grammar, vocabulary, exams and speaking. Help other learners and get answers from teachers and peers.') }}</p></div>
    </div>
    <form method="GET" class="filters">
        <div class="field grow"><label for="q">{{ __('Search community') }}</label><input id="q" type="search" name="q" value="{{ request('q') }}"></div>
        <div class="field"><label for="category">{{ __('Category') }}</label><select id="category" name="category"><option value="">{{ __('All categories') }}</option>@foreach($categories as $category)<option value="{{ $category }}" @selected(request('category') === $category)>{{ $category }}</option>@endforeach</select></div>
        <div class="field"><label for="type">{{ __('Type') }}</label><select id="type" name="type"><option value="">{{ __('All types') }}</option><option value="question" @selected(request('type') === 'question')>{{ __('Question') }}</option><option value="discussion" @selected(request('type') === 'discussion')>{{ __('Discussion') }}</option></select></div>
        <div class="field"><label for="sort">{{ __('Sort') }}</label><select id="sort" name="sort"><option value="newest" @selected(request('sort') !== 'popular')>{{ __('Newest') }}</option><option value="popular" @selected(request('sort') === 'popular')>{{ __('Most popular') }}</option></select></div>
        <button class="btn" type="submit">{{ __('Search') }}</button>
    </form>
    @auth
        <details class="card" style="margin-bottom:1.5rem">
            <summary style="font-weight:700;cursor:pointer">{{ __('Ask a question') }}</summary>
            <form method="POST" action="{{ route('community.store') }}" class="form-grid two" style="margin-top:1rem">
                @csrf
                <div class="field"><label for="title">{{ __('Title') }}</label><input id="title" type="text" name="title" value="{{ old('title') }}" required maxlength="180"></div>
                <div class="field"><label for="post-category">{{ __('Category') }}</label><select id="post-category" name="category">@foreach($categories as $c)<option value="{{ $c }}" @selected(old('category') === $c)>{{ $c }}</option>@endforeach</select></div>
                <div class="field"><label for="post-type">{{ __('Type') }}</label><select id="post-type" name="type"><option value="question">{{ __('Question') }}</option><option value="discussion">{{ __('Discussion') }}</option></select></div>
                <div class="field" style="grid-column:1/-1"><label for="body">{{ __('Description') }}</label><textarea id="body" name="body" required maxlength="10000">{{ old('body') }}</textarea></div>
                <button class="btn" type="submit">{{ __('Send') }}</button>
            </form>
        </details>
    @else
        <p class="alert"><a href="{{ route('login') }}">{{ __('Sign in') }}</a> {{ __('to join the discussion.') }}</p>
    @endauth
    @if($posts->isEmpty())
        <div class="empty">{{ __('No discussions yet.') }}</div>
    @else
        <div class="stack">
            @foreach($posts as $post)
                <article class="card">
                    <div class="row-between">
                        <div class="btn-row"><span class="badge {{ $post->type === 'question' ? 'badge-accent' : 'badge-primary' }}">{{ $post->type === 'question' ? __('Question') : __('Discussion') }}</span><span class="chip">{{ $post->category }}</span></div>
                        <span class="small muted">{{ $post->user->name }} · {{ locale_date($post->created_at, 'Y-m-d') }}</span>
                    </div>
                    <h2 style="font-size:1.2rem;margin:.7rem 0 .3rem"><a href="{{ route('community.show', $post->slug) }}" style="color:var(--text)">{{ $post->title }}</a></h2>
                    <p class="muted small" style="margin:0">{{ \Illuminate\Support\Str::limit($post->body, 180) }}</p>
                    <div class="small muted" style="margin-top:.5rem">{{ display_number($post->replies_count) }} {{ __('replies') }}</div>
                </article>
            @endforeach
        </div>
        {{ $posts->links() }}
    @endif
</section>
@endsection
