<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class ExpireIdleSession
{
    private const IDLE_MS = 300_000;

    private const WARNING_MS = 10_000;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() === null) {
            return $next($request);
        }

        $session = $request->session();
        $now = now()->getTimestampMs();
        $initial = $session->get('idle.last_activity_at');

        if ($initial === null) {
            $initial = $now;
            $session->put('idle.last_activity_at', $initial);
        }

        // Un GET concurrente puede guardar una copia vieja de la sesión.
        // Guardar la actividad por separado evita perder una renovación.
        $key = 'session-activity:'.hash('sha256', $session->getId());
        $lastActivity = (int) Cache::get($key, $initial);
        $remaining = $lastActivity + self::IDLE_MS + self::WARNING_MS - $now;

        if ($remaining <= 0) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();
            Cache::forget($key);

            if ($request->header('X-Inertia')) {
                return Inertia::location(route('login'));
            }

            return $request->expectsJson()
                ? response()->json(['message' => 'La sesión expiró por inactividad.'], 401)
                : redirect()->route('login');
        }

        if ($request->routeIs('session.activity') && $request->isMethod('POST') && $request->user()->active) {
            $session->put('idle.last_activity_at', $now);
            Cache::put($key, $now, intdiv(self::IDLE_MS + self::WARNING_MS, 1000) + 60);
            $remaining = self::IDLE_MS + self::WARNING_MS;
        }

        $request->attributes->set('idleSession', [
            'remainingMs' => $remaining,
            'warningMs' => self::WARNING_MS,
        ]);

        return $next($request);
    }
}
