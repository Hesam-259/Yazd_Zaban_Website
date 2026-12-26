@extends('layouts.app')
@section('title', __('Certificates').' | '.site_name())
@section('content')
<section class="section container">
    <div class="dash-head"><div><span class="eyebrow">{{ __('Certificates') }}</span><h1>{{ __('Certificates') }}</h1><p class="muted" style="margin:0">{{ site_setting('certificate_disclaimer') }}</p></div></div>
    @include('student._nav')
    @if($certificates->isEmpty())
        <div class="empty">{{ __('No items yet.') }}</div>
    @else
        <div class="grid grid-3">
            @foreach($certificates as $certificate)
                <article class="card stack" style="gap:.5rem">
                    <span class="badge badge-primary">{{ $certificate->course->level }}</span>
                    <h2 style="font-size:1.12rem;margin:0">{{ $certificate->course->title }}</h2>
                    <div class="small muted">{{ locale_date($certificate->issued_at, 'Y-m-d') }} · <span class="ltr">{{ $certificate->code }}</span></div>
                    @if($certificate->revoked_at)<span class="badge badge-err">{{ __('Revoked') }}</span>@endif
                    <a class="btn btn-sm" href="{{ route('certificates.mine.show', $certificate) }}">{{ __('View certificate') }}</a>
                </article>
            @endforeach
        </div>
    @endif
</section>
@endsection
