<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecureTransportHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Content-Type-Options','nosniff');
        $response->headers->set('X-Frame-Options','SAMEORIGIN');
        $response->headers->set('Referrer-Policy','strict-origin-when-cross-origin');
        // Compatible con las vistas Blade imprimibles, Inertia y PrimeVue.
        $response->headers->set('Content-Security-Policy',"frame-ancestors 'self'; object-src 'none'; base-uri 'self'");
        $response->headers->set('Cache-Control','private, no-store');
        if (app()->environment('production') && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security','max-age=31536000');
        }
        return $response;
    }
}
