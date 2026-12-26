@extends('layouts.app')
@section('title', __('Verify certificate').' | '.site_name())
@section('content')
<section class="section container narrow">
    <span class="eyebrow">{{ __('Certificates') }}</span>
    <h1>{{ __('Verify certificate') }}</h1>
    <form method="POST" action="{{ route('certificates.verify.submit') }}" class="filters">
        @csrf
        <div class="field grow"><label for="code">{{ __('Certificate code') }}</label><input id="code" type="text" name="code" value="{{ old('code', $code ?? '') }}" dir="ltr" placeholder="YZ-2026-XXXXXXXX" required></div>
        <button class="btn" type="submit">{{ __('Verify') }}</button>
    </form>
    @if(isset($certificate))
        @if($certificate)
            <div class="card center">
                <span class="badge badge-ok">{{ __('Valid certificate') }}</span>
                <h2 style="margin-top:.8rem">{{ $certificate->course->title }}</h2>
                <p>{{ __('Issued to') }} <strong>{{ $certificate->user->name }}</strong></p>
                <p class="small muted">{{ __('Issue date') }}: {{ locale_date($certificate->issued_at, 'Y-m-d') }} · {{ __('Certificate code') }}: <span class="cert-code" dir="ltr">{{ $certificate->code }}</span></p>
                <p class="small muted">{{ site_setting('certificate_disclaimer') }}</p>
                <a class="btn btn-outline" href="{{ route('blog.index') }}">{{ __('Back') }}</a>
            </div>
        @else
            <div class="alert alert-error">{{ __('Certificate not found or revoked.') }}</div>
        @endif
    @endif
</section>
@endsection
