<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\User;
use App\Services\EscPosService;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly EscPosService $escPosService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));

        $query = Sale::query()
            ->with(['user:id,name,username', 'terminal:id,code,name', 'customer:id,name,phone', 'payments.paymentMethod'])
            ->where('status', '!=', Sale::STATUS_HELD)
            ->latest('created_at');

        // PRD §5: Kasir only sees their own transactions
        if (! $user->can('sale.refund') && ! $user->can('report.view')) {
            $query->where('user_id', $user->id);
        }

        if ($terminalId = $request->query('terminal_id')) {
            $query->where('terminal_id', $terminalId);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('number', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"));
            });
        }

        if ($from = $request->query('from')) {
            $query->where('completed_at', '>=', $from.' 00:00:00');
        }
        if ($to = $request->query('to')) {
            $query->where('completed_at', '<=', $to.' 23:59:59');
        }

        return response()->json($query->paginate($perPage));
    }

    public function show(Request $request, Sale $sale): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('sale.refund') && ! $user->can('report.view') && $sale->user_id !== $user->id) {
            return response()->json(['message' => 'Anda tidak berhak melihat transaksi ini.'], 403);
        }

        return response()->json([
            'data' => $sale->load(['items.product', 'items.returnItems', 'payments.paymentMethod', 'returns.items', 'returns.approver:id,name', 'customer', 'user:id,name,username']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'terminal_id' => ['nullable', 'integer', 'exists:terminals,id'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'held_sale_id' => ['nullable', 'integer', 'exists:sales,id'],
            'paper_width' => ['nullable', 'in:58,80'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'tax_enabled' => ['nullable', 'boolean'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rounding_mode' => ['nullable', 'in:none,nearest_100,nearest_500,nearest_1000'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_unit_id' => ['nullable', 'integer'],
            'items.*.unit_name' => ['nullable', 'string'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'payments.*.due_date' => ['nullable', 'date'],
        ]);

        if (empty($validated['terminal_id']) && $request->header('X-Terminal-Id')) {
            $validated['terminal_id'] = (int) $request->header('X-Terminal-Id');
        }

        $sale = $this->saleService->createSale($request->user(), $validated);
        $paperWidth = isset($validated['paper_width']) ? (int) $validated['paper_width'] : null;

        return response()->json([
            'message' => 'Transaksi berhasil disimpan.',
            'data' => $sale,
            'receipt' => $this->escPosService->buildReceiptData($sale, $paperWidth),
        ], 201);
    }

    public function hold(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'terminal_id' => ['nullable', 'integer', 'exists:terminals,id'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'tax_enabled' => ['nullable', 'boolean'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_unit_id' => ['nullable', 'integer'],
            'items.*.unit_name' => ['nullable', 'string'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.discount' => ['nullable', 'integer', 'min:0'],
        ]);

        if (empty($validated['terminal_id']) && $request->header('X-Terminal-Id')) {
            $validated['terminal_id'] = (int) $request->header('X-Terminal-Id');
        }

        $sale = $this->saleService->holdSale($request->user(), $validated);

        return response()->json([
            'message' => 'Transaksi berhasil ditahan.',
            'data' => $sale,
        ], 201);
    }

    public function heldList(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Sale::query()
            ->with(['items.product.units', 'customer:id,name', 'user:id,name', 'terminal:id,code,name'])
            ->where('status', Sale::STATUS_HELD)
            ->latest();

        if (! $request->boolean('all_terminals', true)) {
            $terminalId = (int) ($request->header('X-Terminal-Id') ?: $request->query('terminal_id', 0));
            if ($terminalId > 0) {
                $query->where('terminal_id', $terminalId);
            }
        }

        if (! $user->can('sale.refund') && ! $user->can('report.view') && ! $request->boolean('all_terminals', true)) {
            $query->where('user_id', $user->id);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function deleteHeld(Request $request, Sale $sale): JsonResponse
    {
        if ($sale->status !== Sale::STATUS_HELD) {
            return response()->json(['message' => 'Hanya transaksi ditahan yang dapat dihapus.'], 422);
        }

        $user = $request->user();
        if (! $user->can('sale.refund') && $sale->user_id !== $user->id) {
            return response()->json(['message' => 'Anda tidak berhak menghapus transaksi ditahan ini.'], 403);
        }

        $sale->items()->delete();
        $sale->delete();

        return response()->json(['message' => 'Transaksi ditahan dihapus.']);
    }

    public function void(Request $request, Sale $sale): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'refund_method' => ['nullable', 'in:cash,non_cash'],
            'restock' => ['nullable', 'boolean'],
            'approver_username' => ['nullable', 'string'],
            'approver_password' => ['nullable', 'string'],
        ]);

        $approver = $this->resolveApprover($request, $validated);
        if (! $approver) {
            return response()->json([
                'message' => 'Void membutuhkan hak akses sale.refund atau persetujuan Owner/Admin yang valid.',
            ], 403);
        }

        $result = $this->saleService->voidSale($sale, $request->user(), $approver, $validated);

        return response()->json([
            'message' => 'Transaksi berhasil di-void.',
            'data' => $result,
        ]);
    }

    public function returnItems(Request $request, Sale $sale): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'refund_method' => ['nullable', 'in:cash,non_cash'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.restock' => ['nullable', 'boolean'],
            'approver_username' => ['nullable', 'string'],
            'approver_password' => ['nullable', 'string'],
        ]);

        $approver = $this->resolveApprover($request, $validated);
        if (! $approver) {
            return response()->json([
                'message' => 'Retur membutuhkan hak akses sale.refund atau persetujuan Owner/Admin yang valid.',
            ], 403);
        }

        $result = $this->saleService->returnItems($sale, $request->user(), $approver, $validated);

        return response()->json([
            'message' => 'Retur berhasil diproses.',
            'data' => $result,
        ]);
    }

    public function receipt(Request $request, Sale $sale): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('sale.refund') && ! $user->can('report.view') && $sale->user_id !== $user->id) {
            return response()->json(['message' => 'Anda tidak berhak mencetak transaksi ini.'], 403);
        }

        $paperWidth = $request->query('paper_width') ? (int) $request->query('paper_width') : null;
        if ($paperWidth !== null && ! in_array($paperWidth, [58, 80], true)) {
            $paperWidth = null;
        }

        return response()->json([
            'data' => $this->escPosService->buildReceiptData($sale, $paperWidth),
        ]);
    }

    public function printReceipt(Request $request, Sale $sale): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('sale.refund') && ! $user->can('report.view') && $sale->user_id !== $user->id) {
            return response()->json(['message' => 'Anda tidak berhak mencetak transaksi ini.'], 403);
        }

        $paperWidth = $request->input('paper_width') ? (int) $request->input('paper_width') : null;
        $printerOverride = $request->input('printer_name') ?: null;
        $data = $this->escPosService->buildReceiptData($sale, $paperWidth);

        try {
            $this->escPosService->sendRawToPrinter(base64_decode($data['escpos_base64']), $printerOverride);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'receipt' => $data,
            ], 503);
        }

        return response()->json([
            'message' => 'Struk dikirim ke printer.',
            'receipt' => $data,
        ]);
    }

    public function openDrawer(Request $request): JsonResponse
    {
        $bytes = $this->escPosService->buildOpenDrawerEscPosBytes();
        $printerOverride = $request->input('printer_name') ?: null;

        try {
            $this->escPosService->sendRawToPrinter($bytes, $printerOverride);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'escpos_base64' => base64_encode($bytes),
            ], 503);
        }

        return response()->json(['message' => 'Perintah buka laci uang dikirim.']);
    }

    /**
     * Allow either an authenticated user with `sale.refund` permission,
     * or supervisor override credentials (Owner/Admin) provided in the request.
     *
     * @param array<string, mixed> $validated
     */
    private function resolveApprover(Request $request, array $validated): ?User
    {
        $actor = $request->user();
        if ($actor->can('sale.refund')) {
            return $actor;
        }

        if (! empty($validated['approver_username']) && ! empty($validated['approver_password'])) {
            $throttleKey = 'supervisor-override:'.$request->ip().'|'.strtolower((string) $validated['approver_username']);
            if (RateLimiter::tooManyAttempts($throttleKey, 10)) {
                throw ValidationException::withMessages([
                    'approver_password' => ['Terlalu banyak percobaan persetujuan gagal. Coba lagi dalam 1 menit.'],
                ]);
            }

            $approver = User::query()
                ->where('username', $validated['approver_username'])
                ->where('is_active', true)
                ->first();

            if ($approver && Hash::check($validated['approver_password'], $approver->password) && $approver->can('sale.refund')) {
                RateLimiter::clear($throttleKey);

                return $approver;
            }

            RateLimiter::hit($throttleKey, 60);
        }

        return null;
    }
}
