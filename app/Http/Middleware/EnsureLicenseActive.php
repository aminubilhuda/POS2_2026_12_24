<?php

namespace App\Http\Middleware;

use App\Services\LicenseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLicenseActive
{
    public function __construct(private readonly LicenseService $licenseService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $status = $this->licenseService->status();

        if (! $status['is_valid']) {
            return response()->json([
                'message' => 'Masa demo berakhir atau lisensi belum aktif. Silakan masukkan kode aktivasi.',
                'license' => $status,
            ], 402);
        }

        return $next($request);
    }
}
