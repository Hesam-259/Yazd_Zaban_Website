<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}" data-theme="light">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ __('Maintenance mode') }} | {{ site_name() }}</title><link rel="stylesheet" href="/css/app.css"></head>
<body><main class="container narrow section center"><h1>{{ site_name() }}</h1><p>{{ __('The website is temporarily under maintenance. Please come back soon.') }}</p></main></body>
</html>
