<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LocalOnlyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('pos.allow_lan', false)) {
            return $next($request);
        }

        $ip = $request->ip();
        $allowed = ['127.0.0.1', '::1', 'localhost'];

        if (! in_array($ip, $allowed, true)) {
            return response()->json([
                'message' => 'Akses API hanya diizinkan dari PC lokal.',
            ], 403);
        }

        return $next($request);
    }
}
