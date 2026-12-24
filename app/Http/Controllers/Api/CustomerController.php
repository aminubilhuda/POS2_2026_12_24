<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\ReceivablePayment;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Services\ShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    public function __construct(private readonly ShiftService $shiftService) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));
        $query = Customer::query()->orderBy('name');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $customers = $query->paginate($perPage);
        $customers->getCollection()->transform(function (Customer $c) {
            $arr = $c->toArray();
            $arr['outstanding_debt'] = $c->outstandingDebt();

            return $arr;
        });

        return response()->json($customers);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'credit_limit' => ['nullable', 'integer', 'min:0'],
        ]);

        // Only Admin/Owner (users who can manage products or settings) can set non-zero credit_limit
        if (! $request->user()->can('product.manage') && ! $request->user()->can('setting.manage')) {
            $validated['credit_limit'] = 0;
        }

        $customer = Customer::create([
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'address' => $validated['address'] ?? null,
            'credit_limit' => $validated['credit_limit'] ?? 0,
        ]);

        return response()->json(['data' => $customer], 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'credit_limit' => ['nullable', 'integer', 'min:0'],
        ]);

        if (array_key_exists('credit_limit', $validated) && ! $request->user()->can('product.manage') && ! $request->user()->can('setting.manage')) {
            unset($validated['credit_limit']);
        }

        $customer->update($validated);

        return response()->json(['data' => $customer]);
    }

    public function destroy(Customer $customer): JsonResponse
    {
        if ($customer->outstandingDebt() > 0) {
            return response()->json([
                'message' => 'Pelanggan masih memiliki piutang belum lunas.',
            ], 422);
        }

        $customer->delete();

        return response()->json(['message' => 'Pelanggan dihapus.']);
    }

    public function receivables(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));

        $query = SalePayment::query()
            ->with(['sale.customer', 'paymentMethod', 'receivablePayments'])
            ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'credit'))
            ->whereHas('sale', fn ($q) => $q->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID]));

        if ($request->boolean('only_unpaid', true)) {
            $query->whereNull('settled_at');
        }

        if ($customerId = $request->query('customer_id')) {
            $query->whereHas('sale', fn ($q) => $q->where('customer_id', $customerId));
        }

        $rows = $query->orderBy('due_date')->paginate($perPage);
        $rows->getCollection()->transform(function (SalePayment $p) {
            $arr = $p->toArray();
            $arr['remaining_amount'] = max(0, $p->amount - $p->paid_amount);
            $arr['is_overdue'] = $p->settled_at === null && $p->due_date !== null && $p->due_date->isPast();

            return $arr;
        });

        return response()->json($rows);
    }

    public function payReceivable(Request $request, SalePayment $salePayment): JsonResponse
    {
        $validated = $request->validate([
            'payment_method_id' => ['required', 'exists:payment_methods,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $record = DB::transaction(function () use ($request, $salePayment, $validated) {
            $locked = SalePayment::query()
                ->with(['sale', 'paymentMethod'])
                ->whereKey($salePayment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->paymentMethod?->type !== 'credit') {
                throw ValidationException::withMessages([
                    'sale_payment' => ['Pembayaran ini bukan piutang.'],
                ]);
            }

            if (in_array($locked->sale?->status, [Sale::STATUS_VOID, Sale::STATUS_HELD], true)) {
                throw ValidationException::withMessages([
                    'sale_payment' => ['Piutang dari transaksi void atau ditahan tidak dapat dibayar.'],
                ]);
            }

            if ($locked->settled_at !== null) {
                throw ValidationException::withMessages([
                    'sale_payment' => ['Piutang ini sudah lunas.'],
                ]);
            }

            $remaining = max(0, $locked->amount - $locked->paid_amount);
            if ($validated['amount'] > $remaining) {
                throw ValidationException::withMessages([
                    'amount' => ["Nominal bayar melebihi sisa piutang ({$remaining})."],
                ]);
            }

            $method = PaymentMethod::query()->findOrFail($validated['payment_method_id']);
            if (! $method->is_active || $method->type === 'credit') {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Pilih metode pembayaran non-piutang yang aktif.'],
                ]);
            }

            $terminalId = $request->header('X-Terminal-Id') ? (int) $request->header('X-Terminal-Id') : null;
            $shift = $this->shiftService->currentShift($request->user(), $terminalId);

            $payment = ReceivablePayment::create([
                'sale_payment_id' => $locked->id,
                'customer_id' => $locked->sale->customer_id,
                'shift_id' => $shift?->id,
                'terminal_id' => $shift?->terminal_id ?? $terminalId,
                'user_id' => $request->user()->id,
                'payment_method_id' => $method->id,
                'amount' => $validated['amount'],
                'reference' => $validated['reference'] ?? null,
                'note' => $validated['note'] ?? null,
                'paid_at' => now(),
            ]);

            $locked->paid_amount += $validated['amount'];
            if ($locked->paid_amount >= $locked->amount) {
                $locked->settled_at = now();
            }
            $locked->save();

            return [
                'payment' => $payment->load('paymentMethod'),
                'receivable' => $locked->fresh(),
            ];
        });

        return response()->json($record, 201);
    }
}
