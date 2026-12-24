<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Shift;
use App\Services\BackupService;
use App\Services\EscPosService;
use App\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    public function __construct(
        private readonly ShiftService $shiftService,
        private readonly EscPosService $escPosService,
        private readonly BackupService $backupService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));
        $query = Shift::query()->with(['user:id,name,username', 'terminal:id,code,name'])->latest('opened_at');

        if (! $request->user()->can('report.view') && ! $request->user()->can('sale.refund')) {
            $query->where('user_id', $request->user()->id);
        }

        if ($terminalId = $request->query('terminal_id')) {
            $query->where('terminal_id', $terminalId);
        }

        return response()->json($query->paginate($perPage));
    }

    public function current(Request $request): JsonResponse
    {
        $terminalId = $this->resolveTerminalId($request);
        $shift = $this->shiftService->currentShift($request->user(), $terminalId);

        if (! $shift) {
            return response()->json([
                'shift' => null,
                'summary' => null,
            ]);
        }

        return response()->json([
            'shift' => $shift->load(['user:id,name,username', 'terminal:id,code,name']),
            'summary' => $this->shiftService->summarizeShift($shift),
        ]);
    }

    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'opening_cash' => ['required', 'integer', 'min:0'],
            'terminal_id' => ['nullable', 'integer', 'exists:terminals,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $terminalId = $validated['terminal_id'] ?? $this->resolveTerminalId($request);

        $shift = $this->shiftService->openShift(
            $request->user(),
            $validated['opening_cash'],
            $validated['note'] ?? null,
            $terminalId
        );

        return response()->json([
            'message' => 'Shift berhasil dibuka.',
            'shift' => $shift->load(['user:id,name,username', 'terminal:id,code,name']),
            'summary' => $this->shiftService->summarizeShift($shift),
        ], 201);
    }

    public function close(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'closing_cash' => ['required', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $terminalId = $this->resolveTerminalId($request);
        $shift = $this->shiftService->currentShift($request->user(), $terminalId);
        if (! $shift) {
            return response()->json([
                'message' => 'Tidak ada shift aktif untuk ditutup.',
            ], 422);
        }

        $result = $this->shiftService->closeShift(
            $shift,
            $validated['closing_cash'],
            $validated['note'] ?? null
        );

        $zReport = $this->escPosService->buildShiftReportData($result['shift'], $result['summary']);

        $autoBackup = ['triggered' => false, 'success' => false, 'message' => null];
        if (Setting::getValue('auto_backup_on_close_shift', '1') === '1') {
            $autoBackup['triggered'] = true;
            try {
                $bkp = $this->backupService->createBackup(null, 'shift_close');
                $autoBackup['success'] = true;
                $autoBackup['filename'] = $bkp['filename'];
                $autoBackup['message'] = 'Backup otomatis tersimpan: '.$bkp['filename'];
            } catch (\Throwable $e) {
                $autoBackup['message'] = $e->getMessage();
            }
        }

        return response()->json([
            'message' => 'Shift berhasil ditutup.',
            ...$result,
            'z_report' => $zReport,
            'auto_backup' => $autoBackup,
        ]);
    }

    public function printReport(Request $request, Shift $shift): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('report.view') && ! $user->can('sale.refund') && $shift->user_id !== $user->id) {
            return response()->json(['message' => 'Anda tidak berhak mencetak laporan shift ini.'], 403);
        }

        $summary = $this->shiftService->summarizeShift($shift);
        $report = $this->escPosService->buildShiftReportData($shift, $summary);

        $printerOverride = $request->input('printer_name') ?: null;

        try {
            $this->escPosService->sendRawToPrinter(base64_decode($report['escpos_base64']), $printerOverride);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'z_report' => $report,
            ], 503);
        }

        return response()->json([
            'message' => 'Laporan tutup shift dikirim ke printer.',
            'z_report' => $report,
        ]);
    }

    private function resolveTerminalId(Request $request): ?int
    {
        $val = $request->header('X-Terminal-Id') ?: $request->query('terminal_id');

        return $val ? (int) $val : null;
    }
}
