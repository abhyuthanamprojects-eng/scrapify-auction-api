<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attach baseline HTTP security headers, suppress PHP version disclosure,
 * and apply safe public Cache-Control headers ONLY on unauthenticated read-only endpoints.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (function_exists('header_remove')) {
            @header_remove('X-Powered-By');
        }

        $response = $next($request);

        $response->headers->remove('X-Powered-By');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000');

        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', 'upgrade-insecure-requests');
        }

        $response->headers->set('Vary', 'Origin, Authorization');

        $isAnonymousRead = $request->isMethod('GET')
            && ! $request->bearerToken()
            && ! $request->user()
            && $response->getStatusCode() === 200;

        $path = trim($request->path(), '/');

        if ($isAnonymousRead && $path === 'api/v1/categories') {
            $response->headers->set('Cache-Control', 'public, max-age=300, s-maxage=600, stale-while-revalidate=120');
        } elseif ($isAnonymousRead && $path === 'api/v1/platform-config') {
            $response->headers->set('Cache-Control', 'public, max-age=60, s-maxage=300, stale-while-revalidate=60');
        } elseif ($isAnonymousRead && ($path === 'api/v1/auctions' || preg_match('#^api/v1/auctions/[^/]+$#', $path) === 1)) {
            $response->headers->set('Cache-Control', 'public, max-age=10, s-maxage=30, stale-while-revalidate=60');
        } elseif (! $response->headers->has('Cache-Control') || str_contains((string) $response->headers->get('Cache-Control'), 'no-cache')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
