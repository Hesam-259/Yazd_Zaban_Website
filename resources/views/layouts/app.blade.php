<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $textDirection ?? 'rtl' }}" data-theme="light" data-theme-pref="{{ $currentTheme ?? 'system' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', site_setting('seo_title'))</title>
    <meta name="description" content="@yield('meta_description', site_setting('seo_description'))">
    <link rel="canonical" href="{{ url()->current() }}">
    <meta name="theme-color" content="{{ site_setting('brand_primary', '#0f5c5c') }}">
    @stack('meta')
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:title" content="@yield('title', site_setting('seo_title'))">
    <meta property="og:description" content="@yield('meta_description', site_setting('seo_description'))">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:site_name" content="{{ site_name() }}">
    <meta name="twitter:card" content="summary">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" href="/icons/icon-192.png">
    <link rel="preload" href="/fonts/Vazirmatn-Regular.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/css/app.css">
    <style>
        :root{--brand-primary:{{ site_setting('brand_primary', '#0f5c5c') }};--brand-accent:{{ site_setting('brand_accent', '#c05a2e') }};--brand-surface:{{ site_setting('brand_surface', '#f6efe3') }};--brand-ink:{{ site_setting('brand_ink', '#22303a') }};}
    </style>
    <script nonce="{{ csp_nonce() }}">
        (function(){try{var p=localStorage.getItem('yz-theme')||'system';var d=document.documentElement;if(p==='system'&&window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches){d.setAttribute('data-theme','dark');}else{d.setAttribute('data-theme',p);}d.setAttribute('data-theme-pref',p);}catch(e){}})();
    </script>
    @stack('head')
</head>
<body>
<a class="skip-link" href="#main">{{ __('Skip to content') }}</a>
<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="{{ route('home') }}" aria-label="{{ site_name() }}">
            <span class="brand-mark" aria-hidden="true">YZ</span>
            <span class="brand-text">
                <span class="brand-name">{{ site_name() }}</span>
                <span class="brand-latin">Yazd Zaban</span>
            </span>
        </a>
        <nav id="main-nav" class="main-nav" aria-label="{{ __('Menu') }}">
            @if(feature_enabled('courses'))<a href="{{ route('courses.index') }}" class="{{ request()->routeIs('courses.*') ? 'active' : '' }}">{{ __('Courses') }}</a>@endif
            @if(feature_enabled('discussion'))<a href="{{ route('discussion.index') }}" class="{{ request()->routeIs('discussion.*') ? 'active' : '' }}">{{ __('Free Discussion') }}</a>@endif
            @if(feature_enabled('classes'))<a href="{{ route('classes.index') }}" class="{{ request()->routeIs('classes.*') ? 'active' : '' }}">{{ __('Classes') }}</a>@endif
            @if(feature_enabled('resources'))<a href="{{ route('resources.index') }}" class="{{ request()->routeIs('resources.*') ? 'active' : '' }}">{{ __('Resources') }}</a>@endif
            @if(feature_enabled('blog'))<a href="{{ route('blog.index') }}" class="{{ request()->routeIs('blog.*') ? 'active' : '' }}">{{ __('Blog') }}</a>@endif
            @if(feature_enabled('placement'))<a href="{{ route('placement.index') }}" class="{{ request()->routeIs('placement.*') ? 'active' : '' }}">{{ __('Placement Test') }}</a>@endif
            @if(feature_enabled('community'))<a href="{{ route('community.index') }}" class="{{ request()->routeIs('community.*') ? 'active' : '' }}">{{ __('Community') }}</a>@endif
        </nav>
        <div class="header-actions">
            <div class="theme-switcher" role="group" aria-label="{{ __('Theme') }}">
                <button type="button" data-theme-set="light" aria-pressed="false">{{ __('Light') }}</button>
                <button type="button" data-theme-set="dark" aria-pressed="false">{{ __('Dark') }}</button>
                <button type="button" data-theme-set="brand" aria-pressed="false">{{ __('Brand') }}</button>
            </div>
            <a class="icon-btn" href="{{ route('locale.update', app()->getLocale() === 'fa' ? 'en' : 'fa') }}" title="{{ __('Language') }}">{{ app()->getLocale() === 'fa' ? 'EN' : 'فا' }}</a>
            @auth
                <div class="user-menu">
                    @if(auth()->user()->isAdmin())<a class="icon-btn" href="{{ route('admin.dashboard') }}">{{ __('Admin Panel') }}</a>@endif
                    @if(auth()->user()->isTeacher())<a class="icon-btn" href="{{ route('teacher.dashboard') }}">{{ __('Teacher Panel') }}</a>@endif
                    <a class="icon-btn" href="{{ route('dashboard') }}">{{ __('Dashboard') }}</a>
                    <form method="POST" action="{{ route('logout') }}" class="inline-form" data-logout-form>
                        @csrf
                        <button class="icon-btn" type="submit">{{ __('Logout') }}</button>
                    </form>
                </div>
            @else
                <a class="btn btn-sm" href="{{ route('login') }}">{{ __('Login') }}</a>
            @endauth
            <button class="nav-toggle" type="button" data-nav-toggle aria-expanded="false" aria-controls="main-nav">☰ {{ __('Menu') }}</button>
        </div>
    </div>
</header>

<main id="main" tabindex="-1">
    <div class="container" style="padding-top:1rem">
        @if(session('status'))
            <div class="alert alert-success" role="status" data-autohide>{{ session('status') }}</div>
        @endif
        @if(session('error'))
            <div class="alert alert-error" role="alert">{{ session('error') }}</div>
        @endif
        @if($errors->any())
            <div class="alert alert-error" role="alert">
                <strong>{{ __('Please fix the errors below.') }}</strong>
                <ul>
                    @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif
    </div>
    @yield('content')
</main>

<footer class="site-footer">
    <div class="container">
        <div class="footer-grid">
            <div>
                <a class="brand" href="{{ route('home') }}">
                    <span class="brand-mark" aria-hidden="true">YZ</span>
                    <span class="brand-text"><span class="brand-name">{{ site_name() }}</span><span class="brand-latin">Yazd Zaban</span></span>
                </a>
                <p class="muted small" style="margin-top:.8rem">{{ site_setting('site_description') }}</p>
                <p class="small"><span class="badge badge-warn">{{ __('Demonstration content') }}</span></p>
            </div>
            <div>
                <h4>{{ __('Quick links') }}</h4>
                <ul class="footer-links">
                    @if(feature_enabled('courses'))<li><a href="{{ route('courses.index') }}">{{ __('Courses') }}</a></li>@endif
                    @if(feature_enabled('discussion'))<li><a href="{{ route('discussion.index') }}">{{ __('Free Discussion') }}</a></li>@endif
                    @if(feature_enabled('classes'))<li><a href="{{ route('classes.index') }}">{{ __('Classes') }}</a></li>@endif
                    @if(feature_enabled('placement'))<li><a href="{{ route('placement.index') }}">{{ __('Placement Test') }}</a></li>@endif
                    @if(feature_enabled('community'))<li><a href="{{ route('community.index') }}">{{ __('Community') }}</a></li>@endif
                </ul>
            </div>
            <div>
                <h4>{{ __('About') }}</h4>
                <ul class="footer-links">
                    <li><a href="{{ route('about') }}">{{ __('About') }}</a></li>
                    <li><a href="{{ route('contact') }}">{{ __('Contact') }}</a></li>
                    <li><a href="{{ route('faq') }}">{{ __('FAQ') }}</a></li>
                    <li><a href="{{ route('certificates.verify') }}">{{ __('Verify certificate') }}</a></li>
                    @foreach($footerPages ?? [] as $page)
                        <li><a href="{{ route('pages.show', $page->slug) }}">{{ $page->title }}</a></li>
                    @endforeach
                </ul>
            </div>
            <div>
                <h4>{{ __('Contact') }}</h4>
                <ul class="footer-links">
                    <li>{{ site_setting('address') }}</li>
                    <li><span dir="ltr">{{ site_setting('contact_email') }}</span></li>
                    <li><span dir="ltr">{{ site_setting('contact_phone') }}</span></li>
                </ul>
                <div class="social-row">
                    @foreach(['social_instagram' => 'Instagram', 'social_telegram' => 'Telegram', 'social_youtube' => 'YouTube', 'social_linkedin' => 'LinkedIn'] as $key => $label)
                        @if(site_setting($key))<a class="chip" href="{{ site_setting($key) }}" rel="noopener nofollow" target="_blank">{{ $label }}</a>@endif
                    @endforeach
                </div>
                @if(feature_enabled('newsletter'))
                    <form method="POST" action="{{ route('newsletter.subscribe') }}" class="newsletter-form" style="margin-top:1rem">
                        @csrf
                        <label class="small" for="nl-email">{{ __('Newsletter') }}</label>
                        <input id="nl-email" type="email" name="email" placeholder="{{ __('Email address') }}" required>
                        <label class="check small"><input type="checkbox" name="consent" value="1" required> {{ __('I agree to receive the newsletter.') }}</label>
                        <button class="btn btn-sm" type="submit">{{ __('Subscribe') }}</button>
                    </form>
                @endif
            </div>
        </div>
        <p class="muted small">{{ site_setting('footer_note') }}</p>
        <div class="footer-bottom">
            <span>© {{ date('Y') }} {{ site_name() }} — {{ __('All rights reserved.') }}</span>
            <span>Yazd Zaban | یزد زبان</span>
        </div>
    </div>
</footer>
<script src="/js/app.js" defer></script>
@stack('scripts')
</body>
</html>
