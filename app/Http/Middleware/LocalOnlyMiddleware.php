<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class LocalOnlyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();

        if (! config('pos.allow_lan', false)) {
            if (! in_array($ip, ['127.0.0.1', '::1', 'localhost'], true)) {
                return response()->json([
                    'message' => 'Akses API hanya diizinkan dari PC lokal. Aktifkan POS_ALLOW_LAN=true untuk mode multi-kasir LAN.',
                ], 403);
            }

            return $next($request);
        }

        // In LAN multi-cashier mode, restrict strictly to configured private LAN CIDRs
        $allowedCidrs = (array) config('pos.allowed_cidrs', [
            '127.0.0.1/32',
            '::1/128',
            '10.0.0.0/8',
            '172.16.0.0/12',
            '192.168.0.0/16',
        ]);

        if ($ip !== 'localhost' && ! IpUtils::checkIp($ip, $allowedCidrs)) {
            return response()->json([
                'message' => "Akses dari IP {$ip} ditolak. Hanya subnet jaringan LAN toko yang diizinkan.",
            ], 403);
        }

        return $next($request);
    }
}
