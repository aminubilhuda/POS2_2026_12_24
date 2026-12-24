<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Terminal;
use App\Services\LicenseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TerminalController extends Controller
{
    public function __construct(private readonly LicenseService $licenseService) {}

    public function index(Request $request): JsonResponse
    {
        $query = Terminal::query()->orderBy('code');
        if ($request->boolean('only_active', false)) {
            $query->where('is_active', true);
        }

        $openShifts = Shift::query()
            ->with('user:id,name,username')
            ->whereNull('closed_at')
            ->get()
            ->keyBy('terminal_id');

        $terminals = $query->get()->map(function (Terminal $t) use ($openShifts) {
            $shift = $openShifts->get($t->id);

            return [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'device_id' => $t->device_id,
                'is_active' => $t->is_active,
                'last_seen_at' => $t->last_seen_at?->toIso8601String(),
                'is_online' => $t->last_seen_at !== null && $t->last_seen_at->gt(now()->subMinutes(2)),
                'active_shift' => $shift ? [
                    'id' => $shift->id,
                    'user_id' => $shift->user_id,
                    'cashier_name' => $shift->user?->name,
                    'opened_at' => $shift->opened_at?->toIso8601String(),
                ] : null,
            ];
        });

        $activeCount = Terminal::query()->where('is_active', true)->count();
        $maxTerminals = $this->licenseService->maxTerminals();

        return response()->json([
            'data' => $terminals,
            'quota' => [
                'active_count' => $activeCount,
                'max_terminals' => $maxTerminals,
                'remaining' => max(0, $maxTerminals - $activeCount),
            ],
            'network' => [
                'allow_lan' => (bool) config('pos.allow_lan', false),
                'db_driver' => (string) config('database.default'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16', 'alpha_num', 'unique:terminals,code'],
            'name' => ['required', 'string', 'max:80'],
            'device_id' => ['nullable', 'string', 'max:64', 'unique:terminals,device_id'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $isActive = (bool) ($validated['is_active'] ?? true);
        if ($isActive) {
            $activeCount = Terminal::query()->where('is_active', true)->count();
            $max = $this->licenseService->maxTerminals();
            if ($activeCount >= $max) {
                return response()->json([
                    'message' => "Batas lisensi tercapai: maksimal {$max} terminal kasir aktif. Upgrade lisensi untuk menambah kasir.",
                ], 422);
            }
        }

        $terminal = Terminal::create([
            'code' => strtoupper($validated['code']),
            'name' => $validated['name'],
            'device_id' => $validated['device_id'] ?? null,
            'is_active' => $isActive,
        ]);

        return response()->json([
            'message' => 'Terminal kasir berhasil ditambahkan.',
            'data' => $terminal,
        ], 201);
    }

    public function update(Request $request, Terminal $terminal): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:16', 'alpha_num', Rule::unique('terminals', 'code')->ignore($terminal->id)],
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'device_id' => ['nullable', 'string', 'max:64', Rule::unique('terminals', 'device_id')->ignore($terminal->id)],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (isset($validated['is_active']) && $validated['is_active'] && ! $terminal->is_active) {
            $activeCount = Terminal::query()->where('is_active', true)->count();
            $max = $this->licenseService->maxTerminals();
            if ($activeCount >= $max) {
                return response()->json([
                    'message' => "Batas lisensi tercapai: maksimal {$max} terminal kasir aktif.",
                ], 422);
            }
        }

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper($validated['code']);
        }

        $terminal->update($validated);

        return response()->json([
            'message' => 'Terminal kasir diperbarui.',
            'data' => $terminal,
        ]);
    }

    public function destroy(Terminal $terminal): JsonResponse
    {
        $hasOpenShift = Shift::query()
            ->where('terminal_id', $terminal->id)
            ->whereNull('closed_at')
            ->exists();

        if ($hasOpenShift) {
            return response()->json([
                'message' => 'Terminal sedang memiliki shift aktif. Tutup shift terlebih dahulu.',
            ], 422);
        }

        $terminal->delete();

        return response()->json(['message' => 'Terminal kasir dihapus.']);
    }

    /**
     * Lightweight polling sync for Multi-Kasir LAN screens:
     * updates terminal heartbeat and returns fresh stock values & held count.
     */
    public function sync(Request $request): JsonResponse
    {
        $terminalId = (int) ($request->header('X-Terminal-Id') ?: $request->query('terminal_id', 0));
        if ($terminalId > 0) {
            Terminal::query()->whereKey($terminalId)->update(['last_seen_at' => now()]);
        }

        $stocks = [];
        $idsRaw = (string) $request->query('product_ids', '');
        if ($idsRaw !== '') {
            $ids = array_slice(array_filter(array_map('intval', explode(',', $idsRaw))), 0, 100);
            if (! empty($ids)) {
                $stocks = Product::query()
                    ->whereIn('id', $ids)
                    ->pluck('stock', 'id')
                    ->all();
            }
        }

        $heldCount = Sale::query()
            ->where('status', Sale::STATUS_HELD)
            ->when($terminalId > 0 && ! $request->boolean('all_terminals', true), fn ($q) => $q->where('terminal_id', $terminalId))
            ->count();

        $onlineTerminals = Terminal::query()
            ->where('is_active', true)
            ->where('last_seen_at', '>=', now()->subMinutes(2))
            ->count();

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'stocks' => $stocks,
            'held_count' => $heldCount,
            'online_terminals' => $onlineTerminals,
        ]);
    }
}
