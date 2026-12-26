@extends('layouts.app')
@section('title', __('Certificate').' | '.site_name())
@section('content')
<section class="section container narrow">
    <nav class="small muted"><a href="{{ route('certificates.mine') }}">{{ __('Certificates') }}</a></nav>
    <h1>{{ __('Certificate') }}</h1>
    @if($certificate->revoked_at)
        <div class="alert">{{ __('This certificate is revoked.') }} {{ $certificate->revocation_reason }}</div>
    @endif
    <div class="certificate" style="margin-top:1rem">
        <div class="small muted">{{ site_name() }}</div>
        <h2 style="margin:.6rem 0">{{ __('Certificate of completion') }}</h2>
        <p>{{ __('This certificate is awarded to') }}</p>
        <div class="cert-name">{{ $certificate->user->name }}</div>
        <p>{{ __('For completing the course') }}</p>
        <strong>{{ $certificate->course->title }} ({{ $certificate->course->level }})</strong>
        <div class="small muted" style="margin-top:1rem">{{ __('Issued at') }}: {{ locale_date($certificate->issued_at, 'Y-m-d') }} · {{ __('Certificate code') }}: <span class="ltr">{{ $certificate->code }}</span></div>
        <p class="small muted" style="margin-top:.6rem">{{ site_setting('certificate_disclaimer') }}</p>
    </div>
    <div class="btn-row" style="margin-top:1.2rem">
        <a class="btn" href="{{ route('certificates.print', $certificate->code) }}" target="_blank" rel="noopener">{{ __('Print / save as PDF') }}</a>
        <a class="btn btn-outline" href="{{ route('certificates.verify', ['code' => $certificate->code]) }}">{{ __('Verify certificate') }}</a>
    </div>
</section>
@endsection
