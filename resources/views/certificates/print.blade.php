<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}" data-theme="light">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('Certificate') }} {{ $certificate->code }}</title>
    <link rel="stylesheet" href="/css/app.css">
</head>
<body>
<main class="container section">
    <div class="certificate">
        <div class="cert-brand">Yazd Zaban · یزد زبان</div>
        <h2>{{ __('Certificate of completion') }}</h2>
        <p>{{ __('This certifies that') }}</p>
        <div class="cert-name">{{ $certificate->user->name }}</div>
        <p>{{ __('has completed the course') }}</p>
        <h3>{{ $certificate->course->title }} ({{ $certificate->course->level }})</h3>
        <p class="small muted" style="margin-top:1.5rem">{{ __('Issue date') }}: {{ locale_date($certificate->issued_at, 'Y-m-d') }}</p>
        <p class="small">{{ __('Certificate code') }}: <span class="cert-code" dir="ltr">{{ $certificate->code }}</span></p>
        <p class="small muted">{{ site_setting('certificate_disclaimer') }}</p>
    </div>
    <div class="btn-row no-print" style="justify-content:center;margin-top:1.5rem">
        <button class="btn" type="button" onclick="window.print()">{{ __('Print / Save PDF') }}</button>
        <a class="btn btn-ghost" href="{{ route('certificates.mine') }}">{{ __('Back') }}</a>
    </div>
</main>
</body>
</html>
