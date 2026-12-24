<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function __construct(private readonly ShiftService $shiftService) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));

        $query = Expense::query()
            ->with(['user:id,name,username', 'shift:id,opened_at'])
            ->latest('spent_at');

        if ($from = $request->query('from')) {
            $query->where('spent_at', '>=', $from.' 00:00:00');
        }
        if ($to = $request->query('to')) {
            $query->where('spent_at', '<=', $to.' 23:59:59');
        }
        if ($category = $request->query('category')) {
            $query->where('category', $category);
        }

        return response()->json($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'category' => ['nullable', 'string', 'max:80'],
            'note' => ['required', 'string', 'max:255'],
            'from_cash_drawer' => ['nullable', 'boolean'],
            'spent_at' => ['nullable', 'date'],
        ]);

        $terminalId = $request->header('X-Terminal-Id') ? (int) $request->header('X-Terminal-Id') : null;
        $shift = $this->shiftService->currentShift($request->user(), $terminalId);

        $expense = Expense::create([
            'user_id' => $request->user()->id,
            'shift_id' => $shift?->id,
            'terminal_id' => $shift?->terminal_id ?? $terminalId,
            'amount' => $validated['amount'],
            'category' => $validated['category'] ?? 'Operasional',
            'note' => $validated['note'],
            'from_cash_drawer' => $validated['from_cash_drawer'] ?? true,
            'spent_at' => $validated['spent_at'] ?? now(),
        ]);

        return response()->json([
            'message' => 'Pengeluaran berhasil dicatat.',
            'data' => $expense->load('user:id,name'),
        ], 201);
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $expense->delete();

        return response()->json(['message' => 'Pengeluaran dihapus.']);
    }
}
