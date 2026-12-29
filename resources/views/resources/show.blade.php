@extends('layouts.app')
@section('title', ($resource->meta_title ?: $resource->title).' | '.site_name())
@section('meta_description', $resource->meta_description ?: \Illuminate\Support\Str::limit(strip_tags($resource->summary ?? ''), 155))
@section('content')
<section class="section container">
    <div class="detail-grid">
        <article class="card">
            <nav class="small muted" aria-label="Breadcrumb"><a href="{{ route('home') }}">{{ __('Home') }}</a> / <a href="{{ route('resources.index') }}">{{ __('Resources') }}</a> / {{ $resource->title }}</nav>
            <div class="row-between" style="margin-top:.8rem"><span class="badge badge-primary">{{ $resource->level ?? '—' }}</span><span class="chip">{{ \App\Models\LearningResource::TYPES[$resource->type] ?? $resource->type }}</span></div>
            <h1>{{ $resource->title }}</h1>
            @if($resource->summary)<p class="muted" style="font-size:1.05rem">{{ $resource->summary }}</p>@endif
            @if($canDownload)
                @php($resourceMediaExternal = $resource->media_url && preg_match('#^(https?:)?//#i', trim((string) $resource->media_url)))
                @if($resource->media_url && (! $resourceMediaExternal || $resource->is_free))
                    <p><a class="btn btn-outline" href="{{ protected_media_url('resource', $resource->id, 'media_url', $resource->media_url) }}" rel="noopener noreferrer" target="_blank">{{ __('View media') }}</a></p>
                @endif
                @if($resource->body)
                    <div class="prose prose-flow">{!! nl2br(e($resource->body)) !!}</div>
                @endif
                @if($resource->file_path)
                    <p style="margin-top:1.2rem"><a class="btn" href="{{ route('resources.download', $resource->slug) }}">{{ __('Download') }}</a> <span class="small muted">{{ display_number($resource->downloads) }} {{ __('Downloads') }}</span></p>
                @endif
            @else
                <div class="alert">
                    {{ __('This is a paid resource. Full content and files are available only to enrolled learners.') }}
                    @if($resource->course)
                        <a href="{{ route('courses.show', $resource->course->slug) }}">{{ __('View course') }}</a>
                    @elseif(! auth()->check())
                        <a href="{{ route('login') }}">{{ __('Login') }}</a>
                    @endif
                </div>
            @endif
        </article>
        <aside class="card stack">
            <h3>{{ __('Related') }}</h3>
            @forelse($related as $item)
                <a href="{{ route('resources.show', $item->slug) }}">{{ $item->title }}</a>
            @empty
                <p class="muted small">{{ __('No results found.') }}</p>
            @endforelse
        </aside>
    </div>
</section>
@endsection
