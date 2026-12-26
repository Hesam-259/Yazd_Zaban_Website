<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetTheme
{
    public function handle(Request $request, Closure $next): Response
    {
        $theme = $request->session()->get('theme');
        if (! in_array($theme, ['light', 'dark', 'brand', 'system'], true)) {
            $theme = auth()->check() && in_array(auth()->user()->theme, ['light', 'dark', 'brand', 'system'], true)
                ? auth()->user()->theme
                : 'system';
        }
        view()->share('currentTheme', $theme);
        view()->share('currentLocale', app()->getLocale());
        view()->share('textDirection', app()->getLocale() === 'fa' ? 'rtl' : 'ltr');

        return $next($request);
    }
}
