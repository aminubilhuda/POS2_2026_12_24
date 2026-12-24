<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    private const ALLOWED_KEYS = [
        'store_name',
        'store_address',
        'store_phone',
        'receipt_logo',
        'receipt_footer',
        'printer_name',
        'printer_paper_width',
        'printer_auto_cut',
        'printer_open_drawer',
        'tax_enabled',
        'tax_rate',
        'rounding_mode',
        'backup_path',
        'auto_backup_on_close_shift',
    ];

    public function __construct(
        private readonly BackupService $backupService,
        private readonly \App\Services\EscPosService $escPosService,
    ) {}

    public function posConfig(): JsonResponse
    {
        $map = Setting::allMap();

        return response()->json([
            'data' => [
                'store_name' => $map['store_name'] ?? 'TokoKu',
                'tax_enabled' => ($map['tax_enabled'] ?? '0') === '1',
                'tax_rate' => (float) ($map['tax_rate'] ?? '11'),
                'rounding_mode' => $map['rounding_mode'] ?? 'none',
                'receipt_logo' => $map['receipt_logo'] ?? '',
                'auto_backup_on_close_shift' => ($map['auto_backup_on_close_shift'] ?? '1') === '1',
            ],
        ]);
    }

    public function printers(): JsonResponse
    {
        return response()->json([
            'data' => $this->escPosService->listAvailablePrinters(),
        ]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
        ]);

        $file = $request->file('logo');
        $mime = $file->getMimeType() ?: 'image/png';
        $dataUri = 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file->getRealPath()));

        Setting::setValue('receipt_logo', $dataUri);

        return response()->json([
            'message' => 'Logo struk berhasil diunggah.',
            'receipt_logo' => $dataUri,
        ]);
    }

    public function index(): JsonResponse
    {
        $map = Setting::allMap();

        // Hide internal license metadata from generic settings endpoint
        $defaults = [
            'auto_backup_on_close_shift' => '1',
            'tax_enabled' => '0',
            'tax_rate' => '11',
            'rounding_mode' => 'none',
            'printer_paper_width' => '80',
            'printer_auto_cut' => '1',
            'printer_open_drawer' => '1',
        ];
        $filtered = array_merge(
            $defaults,
            collect($map)->only([...self::ALLOWED_KEYS, 'backup_last_at', 'setup_completed'])->all()
        );

        return response()->json(['data' => $filtered]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_name' => ['sometimes', 'string', 'max:120'],
            'store_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'store_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'receipt_logo' => ['sometimes', 'nullable', 'string'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:500'],
            'printer_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'printer_paper_width' => ['sometimes', 'in:58,80'],
            'printer_auto_cut' => ['sometimes', 'in:0,1'],
            'printer_open_drawer' => ['sometimes', 'in:0,1'],
            'tax_enabled' => ['sometimes', 'in:0,1'],
            'tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'rounding_mode' => ['sometimes', 'in:none,nearest_100,nearest_500,nearest_1000'],
            'backup_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'auto_backup_on_close_shift' => ['sometimes', 'in:0,1'],
        ]);

        foreach ($validated as $key => $value) {
            if (in_array($key, self::ALLOWED_KEYS, true)) {
                Setting::setValue($key, (string) ($value ?? ''));
            }
        }

        return response()->json([
            'message' => 'Pengaturan berhasil disimpan.',
            'data' => collect(Setting::allMap())->only([...self::ALLOWED_KEYS, 'backup_last_at'])->all(),
        ]);
    }

    public function backups(Request $request): JsonResponse
    {
        $dir = $request->query('path') ? (string) $request->query('path') : null;

        return response()->json([
            'backup_path' => $this->backupService->getBackupDirectory($dir),
            'last_backup_at' => Setting::getValue('backup_last_at') ?: null,
            'data' => $this->backupService->listBackups($dir),
        ]);
    }

    public function createBackup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $this->backupService->createBackup($validated['path'] ?? null, 'manual');
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Backup database berhasil dibuat.',
            'data' => $result,
        ], 201);
    }

    public function restoreBackup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'path' => ['required', 'string', 'max:500'],
        ]);

        try {
            $result = $this->backupService->restoreBackup($validated['path']);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Database berhasil dipulihkan dari backup.',
            'data' => $result,
        ]);
    }
}
