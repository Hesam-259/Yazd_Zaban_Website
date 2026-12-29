@extends('layouts.app')
@section('title', ($article->meta_title ?: $article->title).' | '.site_name())
@section('meta_description', $article->meta_description ?: \Illuminate\Support\Str::limit(strip_tags($article->excerpt ?? $article->body), 155))
@section('og_type', 'article')
@push('meta')
<meta property="article:published_time" content="{{ optional($article->published_at)->toIso8601String() }}">
<script type="application/ld+json" nonce="{{ csp_nonce() }}">{!! json_encode(['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => $article->title, 'datePublished' => optional($article->published_at)->toIso8601String(), 'author' => ['@type' => 'Person', 'name' => $article->author?->name ?? 'Yazd Zaban']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
@endpush
@section('content')
<section class="section container">
    <div class="detail-grid">
        <article class="card">
            <nav class="small muted" aria-label="Breadcrumb"><a href="{{ route('home') }}">{{ __('Home') }}</a> / <a href="{{ route('blog.index') }}">{{ __('Blog') }}</a> / {{ $article->title }}</nav>
            <div class="row-between" style="margin-top:.8rem"><span class="badge badge-primary">{{ $article->category?->name() ?? __('Blog') }}</span><span class="small muted">{{ display_number($article->reading_minutes) }} {{ __('minutes read') }}</span></div>
            <h1>{{ $article->title }}</h1>
            <p class="small muted">{{ __('Author') }}: {{ $article->author?->name ?? site_name() }} · {{ locale_date($article->published_at, 'Y-m-d') }}</p>
            @if($article->excerpt)<p class="muted" style="font-size:1.05rem">{{ $article->excerpt }}</p>@endif
            <div class="prose prose-flow">{!! nl2br(e($article->body)) !!}</div>
            @if($article->tags)
                <div class="btn-row" style="margin-top:1.2rem">@foreach(explode(',', $article->tags) as $tag)<a class="chip" href="{{ route('blog.index', ['tag' => trim($tag)]) }}">#{{ trim($tag) }}</a>@endforeach</div>
            @endif
            <div class="divider"></div>
            <div class="row-between small">
                <span>{{ __('Share') }}</span>
                @php($shareUrl = urlencode(url()->current()))
                <div class="btn-row">
                    <a class="chip" href="https://t.me/share/url?url={{ $shareUrl }}&text={{ urlencode($article->title) }}" target="_blank" rel="noopener">Telegram</a>
                    <a class="chip" href="https://wa.me/?text={{ urlencode($article->title.' '.url()->current()) }}" target="_blank" rel="noopener">WhatsApp</a>
                    <a class="chip" href="https://x.com/intent/tweet?url={{ $shareUrl }}&text={{ urlencode($article->title) }}" target="_blank" rel="noopener">X</a>
                </div>
            </div>

            <div class="divider"></div>
            <h2 id="comments">{{ __('Comments') }}</h2>
            @forelse($comments as $comment)
                <div class="list-item" style="align-items:flex-start">
                    <div><strong>{{ $comment->user->name }}</strong><div class="muted small" style="white-space:pre-line">{{ $comment->body }}</div></div>
                    <span class="small muted">{{ locale_date($comment->created_at, 'Y-m-d') }}</span>
                </div>
            @empty
                <p class="muted small">{{ __('No comments yet.') }}</p>
            @endforelse
            @auth
                <form method="POST" action="{{ route('blog.comment', $article->slug) }}" class="form-grid" style="margin-top:1rem">
                    @csrf
                    <div class="field"><label for="body">{{ __('Leave a comment') }}</label><textarea id="body" name="body" maxlength="3000" required></textarea></div>
                    <button class="btn" type="submit">{{ __('Send') }}</button>
                    <p class="small muted">{{ __('Comments appear after moderation.') }}</p>
                </form>
            @else
                <p class="small"><a href="{{ route('login') }}">{{ __('Sign in') }}</a> {{ __('to join the discussion.') }}</p>
            @endauth
        </article>
        <aside class="card stack">
            <h3>{{ __('Related articles') }}</h3>
            @forelse($related as $item)
                <div><a href="{{ route('blog.show', $item->slug) }}">{{ $item->title }}</a><div class="small muted">{{ locale_date($item->published_at, 'Y-m-d') }}</div></div>
            @empty
                <p class="muted small">{{ __('No results found.') }}</p>
            @endforelse
        </aside>
    </div>
</section>
@endsection
