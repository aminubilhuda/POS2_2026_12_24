<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LicenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LicenseController extends Controller
{
    public function __construct(private readonly LicenseService $licenseService) {}

    public function status(): JsonResponse
    {
        return response()->json($this->licenseService->status());
    }

    public function activate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'activation_code' => ['required', 'string'],
        ]);

        $status = $this->licenseService->activate($validated['activation_code']);

        return response()->json([
            'message' => 'Lisensi berhasil diaktifkan.',
            'license' => $status,
        ]);
    }

    public function transfer(): JsonResponse
    {
        $receipt = $this->licenseService->deactivateForTransfer();

        return response()->json([
            'message' => 'Lisensi dinonaktifkan untuk pindah perangkat.',
            'transfer' => $receipt,
        ]);
    }
}
