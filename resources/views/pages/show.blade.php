@extends('layouts.app')
@section('title', ($page->meta_title ?: $page->title).' | '.site_name())
@section('meta_description', $page->meta_description ?: \Illuminate\Support\Str::limit(strip_tags($page->body), 155))
@section('content')
<section class="section container narrow">
    <article class="card">
        <span class="eyebrow">{{ __('About') }}</span>
        <h1>{{ $page->title }}</h1>
        <div class="prose prose-flow">{!! nl2br(e($page->body)) !!}</div>
    </article>
</section>
@endsection
