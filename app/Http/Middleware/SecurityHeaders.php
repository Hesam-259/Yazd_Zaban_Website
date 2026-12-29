<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Production HTTP security headers + explicit cache policy.
 * Only anonymous public HTML responses get X-Public-Cache: 1.
 * Every authenticated or personalized response is marked private and no-store.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(self), geolocation=(), payment=()',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];

        if (app()->isProduction() && ! $response->headers->has('Content-Security-Policy')) {
            $nonce = csp_nonce();
            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                // Scripts are external files or inline scripts carrying the per-response nonce.
                "script-src 'self' 'nonce-{$nonce}'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: https:",
                "media-src 'self' https:",
                "font-src 'self' data:",
                "frame-src 'self' https:",
                "connect-src 'self'",
                "object-src 'none'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
                'upgrade-insecure-requests',
            ]));
        }

        if ($request->isSecure() || app()->isProduction()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        $isHtml = str_contains((string) $response->headers->get('Content-Type', ''), 'text/html');
        $privatePath = $request->is(
            'admin/*', 'teacher/*', 'dashboard', 'learn/*', 'exercises*', 'submissions*', 'vocabulary*',
            'bookings*', 'orders*', 'profile*', 'notifications*', 'messages*', 'my/*', 'payments/*',
            'auth/*', 'logout', 'report', 'newsletter/*', 'certificates/*', 'media/protected/*', 'media/attempt/*', 'placement/result'
        );
        $hasSensitiveHeaders = $response->headers->has('Content-Disposition')
            || $response->headers->has('Set-Cookie')
            || $request->user() !== null
            || $privatePath
            || $request->isMethod('POST') || $request->isMethod('PUT') || $request->isMethod('PATCH') || $request->isMethod('DELETE');

        if ($hasSensitiveHeaders) {
            if (! $response->headers->has('Cache-Control') || ! str_contains((string) $response->headers->get('Cache-Control'), 'no-store')) {
                $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            }
            $response->headers->set('X-Private-Response', '1');
            $response->headers->remove('X-Public-Cache');
        } elseif ($request->isMethod('GET') && $response->isSuccessful() && $isHtml) {
            $response->headers->set('X-Public-Cache', '1');
        }

        return $response;
    }
}
