<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public const SUPPORTED = ['fa', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale');
        if (! in_array($locale, self::SUPPORTED, true)) {
            $locale = auth()->check() && in_array(auth()->user()->locale, self::SUPPORTED, true)
                ? auth()->user()->locale
                : (string) site_setting('default_locale', 'fa');
        }
        if (! in_array($locale, self::SUPPORTED, true)) {
            $locale = 'fa';
        }
        App::setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }
}
