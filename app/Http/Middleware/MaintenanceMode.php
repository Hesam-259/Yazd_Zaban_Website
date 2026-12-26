<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MaintenanceMode
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $enabled = filter_var(site_setting('maintenance_mode', '0'), FILTER_VALIDATE_BOOL);
        } catch (\Throwable) {
            $enabled = false;
        }
        if (! $enabled) {
            return $next($request);
        }
        $user = $request->user();
        if (($user && $user->isAdmin()) || $request->is('admin*') || $request->routeIs('login', 'auth.*', 'payments.*')) {
            return $next($request);
        }

        return response()->view('errors.maintenance', [], 503);
    }
}
