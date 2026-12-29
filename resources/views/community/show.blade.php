@extends('layouts.app')
@section('title', $post->title.' | '.site_name())
@section('meta_description', \Illuminate\Support\Str::limit(strip_tags($post->body), 155))
@section('content')
<section class="section container narrow">
    <nav class="small muted" aria-label="Breadcrumb"><a href="{{ route('home') }}">{{ __('Home') }}</a> / <a href="{{ route('community.index') }}">{{ __('Community') }}</a> / {{ $post->title }}</nav>
    <article class="card" style="margin-top:1rem">
        <div class="row-between">
            <div class="btn-row"><span class="badge badge-primary">{{ $post->type === 'question' ? __('Question') : __('Discussion') }}</span><span class="chip">{{ $post->category }}</span></div>
            <span class="small muted">{{ $post->user->name }} · {{ locale_date($post->created_at, 'Y-m-d H:i') }}</span>
        </div>
        <h1 style="margin-top:.8rem">{{ $post->title }}</h1>
        <div class="prose" style="white-space:pre-line">{{ $post->body }}</div>
        @auth
            <details class="small">
                <summary>{{ __('Report') }}</summary>
                <form method="POST" action="{{ route('report.store') }}" class="form-grid two" style="margin-top:.5rem">
                    @csrf
                    <input type="hidden" name="reportable_type" value="post"><input type="hidden" name="reportable_id" value="{{ $post->id }}">
                    <div class="field"><label for="p-reason">Reason</label><input id="p-reason" type="text" name="reason" required maxlength="120"></div>
                    <div class="field"><label for="p-details">Details</label><input id="p-details" type="text" name="details" maxlength="1000"></div>
                    <button class="btn btn-sm btn-ghost" type="submit">{{ __('Report') }}</button>
                </form>
            </details>
        @endauth
    </article>

    <h2 style="margin-top:2rem">{{ __('Replies') }} ({{ display_number($replies->total()) }})</h2>
    @forelse($replies as $reply)
        <article class="card" style="margin-bottom:.8rem" id="reply-{{ $reply->id }}">
            <div class="row-between">
                <strong>{{ $reply->user->name }} @if($reply->is_answer)<span class="badge badge-ok">{{ __('Best answer') }}</span>@endif</strong>
                <span class="small muted">{{ locale_date($reply->created_at, 'Y-m-d H:i') }}</span>
            </div>
            <div style="white-space:pre-line;margin-top:.4rem">{{ $reply->body }}</div>
            @auth
                @if(($post->user_id === auth()->id() || auth()->user()->hasRole('teacher', 'admin')) && ! $reply->is_answer)
                    <form method="POST" action="{{ route('community.answer', [$post->slug, $reply]) }}" class="inline-form">
                        @csrf
                        <button class="btn-link small" type="submit">{{ __('Mark as answer') }}</button>
                    </form>
                @endif
            @endauth
        </article>
    @empty
        <p class="muted">{{ __('No replies yet.') }}</p>
    @endforelse
    {{ $replies->links() }}

    @auth
        <form method="POST" action="{{ route('community.reply', $post->slug) }}" class="card form-grid" style="margin-top:1rem">
            @csrf
            <div class="field"><label for="reply-body">{{ __('Reply') }}</label><textarea id="reply-body" name="body" required maxlength="5000"></textarea></div>
            <button class="btn" type="submit">{{ __('Post reply') }}</button>
        </form>
    @else
        <p class="alert" style="margin-top:1rem"><a href="{{ route('login') }}">{{ __('Sign in') }}</a> {{ __('to join the discussion.') }}</p>
    @endauth
</section>
@endsection
