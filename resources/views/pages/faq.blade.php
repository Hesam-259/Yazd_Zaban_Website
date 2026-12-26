@extends('layouts.app')
@section('title', __('FAQ').' | '.site_name())
@section('content')
<section class="section container narrow">
    <span class="eyebrow">{{ __('FAQ') }}</span>
    <h1>{{ __('Frequently asked questions') }}</h1>
    <div class="curriculum">
        @forelse($faqs as $category => $items)
            @if($category)<h3 style="margin-top:1.5rem">{{ $category }}</h3>@endif
            @foreach($items as $faq)
                <details><summary>{{ $faq->question }}</summary><div class="details-body muted">{{ $faq->answer }}</div></details>
            @endforeach
        @empty
            <div class="empty">{{ __('No questions yet.') }}</div>
        @endforelse
    </div>
</section>
@endsection
