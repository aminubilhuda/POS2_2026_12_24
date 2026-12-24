<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ReturnItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly NumberGenerator $numberGenerator,
        private readonly ShiftService $shiftService,
    ) {}

    public function applyRounding(int $amount, ?string $mode = null): array
    {
        $mode ??= Setting::getValue('rounding_mode', 'none');

        $step = match ($mode) {
            'nearest_100' => 100,
            'nearest_500' => 500,
            'nearest_1000' => 1000,
            default => 0,
        };

        if ($step <= 0) {
            return ['rounded' => $amount, 'rounding' => 0];
        }

        $rounded = (int) (round($amount / $step) * $step);

        return ['rounded' => $rounded, 'rounding' => $rounded - $amount];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function createSale(User $user, array $payload): Sale
    {
        return DB::transaction(function () use ($user, $payload) {
            $terminalId = ! empty($payload['terminal_id']) ? (int) $payload['terminal_id'] : null;
            $shift = $this->shiftService->currentShift($user, $terminalId);
            if (! $shift) {
                throw ValidationException::withMessages([
                    'shift' => ['Shift harus dibuka terlebih dahulu sebelum melakukan transaksi.'],
                ]);
            }

            $shift->loadMissing('terminal:id,code,name');
            if ($terminalId && $shift->terminal_id && $shift->terminal_id !== $terminalId) {
                $openTermName = $shift->terminal ? "{$shift->terminal->code} ({$shift->terminal->name})" : "#{$shift->terminal_id}";
                throw ValidationException::withMessages([
                    'terminal_id' => ["Shift aktif Anda tercatat di terminal {$openTermName}. Pilih terminal tersebut atau tutup shift terlebih dahulu."],
                ]);
            }
            $terminal = $shift->terminal ?? $this->shiftService->resolveTerminal($terminalId);
            $terminal?->update(['last_seen_at' => now()]);

            $prepared = $this->prepareItemsAndTotals($payload, validateStock: true);

            $customer = null;
            if (! empty($payload['customer_id'])) {
                $customer = Customer::query()->findOrFail($payload['customer_id']);
            }

            // Validate payments (supports split payment)
            $paymentsInput = $payload['payments'] ?? [];
            if (empty($paymentsInput)) {
                throw ValidationException::withMessages([
                    'payments' => ['Minimal satu metode pembayaran wajib dipilih.'],
                ]);
            }

            $totalPaid = 0;
            $creditTotal = 0;
            $nonCashTotal = 0;
            $resolvedPayments = [];

            foreach ($paymentsInput as $idx => $pInput) {
                $method = PaymentMethod::query()->find($pInput['payment_method_id'] ?? 0);
                if (! $method || ! $method->is_active) {
                    throw ValidationException::withMessages([
                        "payments.{$idx}.payment_method_id" => ['Metode pembayaran tidak valid atau sedang nonaktif.'],
                    ]);
                }

                $amount = (int) ($pInput['amount'] ?? 0);
                if ($amount <= 0) {
                    throw ValidationException::withMessages([
                        "payments.{$idx}.amount" => ['Nominal pembayaran harus lebih dari 0.'],
                    ]);
                }

                if ($method->type === 'credit') {
                    if (! $customer) {
                        throw ValidationException::withMessages([
                            'customer_id' => ['Pembayaran piutang wajib memilih pelanggan.'],
                        ]);
                    }
                    $creditTotal += $amount;
                }

                if ($method->type !== 'cash') {
                    $nonCashTotal += $amount;
                }

                $totalPaid += $amount;
                $resolvedPayments[] = [
                    'method' => $method,
                    'amount' => $amount,
                    'reference' => $pInput['reference'] ?? null,
                    'due_date' => $pInput['due_date'] ?? ($method->type === 'credit'
                        ? now()->addDays((int) ($method->detail['default_due_days'] ?? 14))->toDateString()
                        : null),
                ];
            }

            if ($totalPaid < $prepared['total']) {
                throw ValidationException::withMessages([
                    'payments' => ['Total pembayaran kurang dari total tagihan.'],
                ]);
            }

            if ($nonCashTotal > $prepared['total']) {
                throw ValidationException::withMessages([
                    'payments' => ['Total pembayaran non-tunai/piutang tidak boleh melebihi total tagihan.'],
                ]);
            }

            if ($creditTotal > 0 && $customer) {
                $currentDebt = $customer->outstandingDebt();
                if ($customer->credit_limit <= 0 || ($currentDebt + $creditTotal) > $customer->credit_limit) {
                    throw ValidationException::withMessages([
                        'payments' => ['Nominal piutang melebihi batas kredit pelanggan.'],
                    ]);
                }
            }

            $changeAmount = max(0, $totalPaid - $prepared['total']);

            // If resuming a held sale, remove the held draft cleanly inside the same transaction
            if (! empty($payload['held_sale_id'])) {
                $held = Sale::query()
                    ->where('id', $payload['held_sale_id'])
                    ->where('status', Sale::STATUS_HELD)
                    ->first();
                if ($held) {
                    $held->items()->delete();
                    $held->delete();
                }
            }

            $saleNumber = $this->numberGenerator->next('sales', 'TRX', 'number', $terminal?->code);

            $sale = Sale::create([
                'number' => $saleNumber,
                'shift_id' => $shift->id,
                'terminal_id' => $terminal?->id,
                'user_id' => $user->id,
                'customer_id' => $customer?->id,
                'subtotal' => $prepared['subtotal'],
                'discount' => $prepared['order_discount'],
                'tax' => $prepared['tax'],
                'tax_rate' => $prepared['tax_rate'],
                'rounding' => $prepared['rounding'],
                'total' => $prepared['total'],
                'paid_amount' => $totalPaid,
                'change_amount' => $changeAmount,
                'status' => Sale::STATUS_COMPLETED,
                'note' => $payload['note'] ?? null,
                'completed_at' => now(),
            ]);

            foreach ($prepared['items'] as $itemData) {
                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $itemData['product']->id,
                    'unit_name' => $itemData['unit_name'],
                    'qty' => $itemData['qty'],
                    'qty_per_unit' => $itemData['qty_per_unit'],
                    'price' => $itemData['price'],
                    'cost_price' => $itemData['cost_price'],
                    'discount' => $itemData['discount'],
                    'subtotal' => $itemData['subtotal'],
                ]);

                $baseQtyToDeduct = $itemData['qty'] * $itemData['qty_per_unit'];
                $this->stockService->adjustStock(
                    $itemData['product'],
                    -$baseQtyToDeduct,
                    'sale',
                    $user,
                    $sale->number,
                    "Penjualan {$sale->number} ({$itemData['qty']} {$itemData['unit_name']})"
                );
            }

            foreach ($resolvedPayments as $p) {
                $isCredit = $p['method']->type === 'credit';
                SalePayment::create([
                    'sale_id' => $sale->id,
                    'payment_method_id' => $p['method']->id,
                    'amount' => $p['amount'],
                    'paid_amount' => $isCredit ? 0 : $p['amount'],
                    'reference' => $p['reference'],
                    'due_date' => $p['due_date'],
                    'settled_at' => $isCredit ? null : now(),
                ]);
            }

            return $sale->load(['items.product', 'payments.paymentMethod', 'customer', 'user', 'terminal']);
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function holdSale(User $user, array $payload): Sale
    {
        return DB::transaction(function () use ($user, $payload) {
            $terminalId = ! empty($payload['terminal_id']) ? (int) $payload['terminal_id'] : null;
            $shift = $this->shiftService->currentShift($user, $terminalId);
            $terminal = $shift?->terminal ?? $this->shiftService->resolveTerminal($terminalId);
            $prepared = $this->prepareItemsAndTotals($payload, validateStock: false);

            $sale = Sale::create([
                'number' => $this->numberGenerator->next('sales', 'HLD', 'number', $terminal?->code),
                'shift_id' => $shift?->id,
                'terminal_id' => $terminal?->id,
                'user_id' => $user->id,
                'customer_id' => $payload['customer_id'] ?? null,
                'subtotal' => $prepared['subtotal'],
                'discount' => $prepared['order_discount'],
                'tax' => $prepared['tax'],
                'tax_rate' => $prepared['tax_rate'],
                'rounding' => $prepared['rounding'],
                'total' => $prepared['total'],
                'paid_amount' => 0,
                'change_amount' => 0,
                'status' => Sale::STATUS_HELD,
                'note' => $payload['note'] ?? null,
                'completed_at' => null,
            ]);

            foreach ($prepared['items'] as $itemData) {
                SaleItem::create([
                    'sale_id' => $sale->id,
                    'product_id' => $itemData['product']->id,
                    'unit_name' => $itemData['unit_name'],
                    'qty' => $itemData['qty'],
                    'qty_per_unit' => $itemData['qty_per_unit'],
                    'price' => $itemData['price'],
                    'cost_price' => $itemData['cost_price'],
                    'discount' => $itemData['discount'],
                    'subtotal' => $itemData['subtotal'],
                ]);
            }

            return $sale->load(['items.product', 'customer', 'user']);
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function voidSale(Sale $sale, User $actor, User $approver, array $payload): SaleReturn
    {
        return DB::transaction(function () use ($sale, $actor, $approver, $payload) {
            $sale->load(['items.product', 'payments.paymentMethod', 'returns.items']);

            if ($sale->status !== Sale::STATUS_COMPLETED) {
                throw ValidationException::withMessages([
                    'sale' => ['Hanya transaksi selesai yang belum diretur/void yang dapat di-void.'],
                ]);
            }

            $shift = $this->shiftService->currentShift($actor);
            $refundMethod = $payload['refund_method'] ?? 'cash';
            $restock = (bool) ($payload['restock'] ?? true);

            // Calculate refundable amount (exclude unsettled credit)
            $unsettledCredit = $sale->payments
                ->filter(fn (SalePayment $p) => $p->paymentMethod?->type === 'credit')
                ->sum(fn (SalePayment $p) => max(0, $p->amount - $p->paid_amount));

            $refundAmount = max(0, $sale->total - $unsettledCredit);

            $returnRecord = SaleReturn::create([
                'number' => $this->numberGenerator->next('returns', 'VOID'),
                'sale_id' => $sale->id,
                'shift_id' => $shift?->id ?? $sale->shift_id,
                'terminal_id' => $shift?->terminal_id ?? $sale->terminal_id,
                'user_id' => $actor->id,
                'approved_by' => $approver->id,
                'type' => 'void',
                'reason' => $payload['reason'],
                'refund_amount' => $refundAmount,
                'refund_method' => $refundMethod,
            ]);

            foreach ($sale->items as $saleItem) {
                ReturnItem::create([
                    'return_id' => $returnRecord->id,
                    'sale_item_id' => $saleItem->id,
                    'product_id' => $saleItem->product_id,
                    'qty' => $saleItem->qty,
                    'qty_per_unit' => $saleItem->qty_per_unit,
                    'refund_amount' => $saleItem->subtotal,
                    'restock' => $restock,
                ]);

                if ($restock && $saleItem->product) {
                    $this->stockService->adjustStock(
                        $saleItem->product,
                        $saleItem->qty * $saleItem->qty_per_unit,
                        'void',
                        $actor,
                        $returnRecord->number,
                        "Void transaksi {$sale->number}: {$payload['reason']}"
                    );
                }
            }

            // Mark credit payments as settled/cancelled when voided
            $sale->payments()
                ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'credit'))
                ->whereNull('settled_at')
                ->update(['settled_at' => now()]);

            $sale->status = Sale::STATUS_VOID;
            $sale->save();

            return $returnRecord->load(['items.product', 'sale', 'approver']);
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function returnItems(Sale $sale, User $actor, User $approver, array $payload): SaleReturn
    {
        return DB::transaction(function () use ($sale, $actor, $approver, $payload) {
            $sale->load(['items.product', 'items.returnItems', 'payments.paymentMethod', 'returns']);

            if (! in_array($sale->status, [Sale::STATUS_COMPLETED, Sale::STATUS_PARTIAL_RETURN], true)) {
                throw ValidationException::withMessages([
                    'sale' => ['Transaksi ini tidak dapat diretur.'],
                ]);
            }

            $shift = $this->shiftService->currentShift($actor);
            $refundMethod = $payload['refund_method'] ?? 'cash';
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw ValidationException::withMessages([
                    'items' => ['Minimal satu item retur wajib dipilih.'],
                ]);
            }

            // Proportional adjustment when original sale had order-level discount or tax
            $preRoundSaleTotal = max(0, $sale->total - $sale->rounding);
            $effectiveRatio = ($sale->subtotal > 0 && $preRoundSaleTotal !== $sale->subtotal)
                ? ($preRoundSaleTotal / $sale->subtotal)
                : 1.0;

            $returnNumber = $this->numberGenerator->next('returns', 'RET');
            $grossReturnValue = 0;
            $preparedLines = [];

            foreach ($itemsInput as $idx => $line) {
                $saleItem = $sale->items->firstWhere('id', (int) ($line['sale_item_id'] ?? 0));
                if (! $saleItem) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.sale_item_id" => ['Item penjualan tidak ditemukan pada transaksi ini.'],
                    ]);
                }

                $alreadyReturned = (int) $saleItem->returnItems->sum('qty');
                $remainingQty = $saleItem->qty - $alreadyReturned;
                $returnQty = (int) ($line['qty'] ?? 0);

                if ($returnQty <= 0 || $returnQty > $remainingQty) {
                    throw ValidationException::withMessages([
                        "items.{$idx}.qty" => ["Jumlah retur melebihi sisa item yang dapat diretur (maks {$remainingQty})."],
                    ]);
                }

                $lineRefund = (int) round(($saleItem->subtotal / max(1, $saleItem->qty)) * $returnQty * $effectiveRatio);
                $grossReturnValue += $lineRefund;

                $preparedLines[] = [
                    'sale_item' => $saleItem,
                    'qty' => $returnQty,
                    'refund_amount' => $lineRefund,
                    'restock' => (bool) ($line['restock'] ?? true),
                ];
            }

            // Deduct unsettled credit receivables first before issuing cash/non-cash refund
            $creditOffset = 0;
            $remainingToOffset = $grossReturnValue;
            foreach ($sale->payments as $sp) {
                if ($remainingToOffset <= 0) {
                    break;
                }
                if ($sp->paymentMethod?->type === 'credit' && $sp->settled_at === null) {
                    $unsettled = max(0, $sp->amount - $sp->paid_amount);
                    $deduct = min($unsettled, $remainingToOffset);
                    if ($deduct > 0) {
                        $sp->amount = max($sp->paid_amount, $sp->amount - $deduct);
                        if ($sp->paid_amount >= $sp->amount) {
                            $sp->settled_at = now();
                        }
                        $sp->save();
                        $creditOffset += $deduct;
                        $remainingToOffset -= $deduct;
                    }
                }
            }

            $totalRefund = max(0, $grossReturnValue - $creditOffset);

            $returnRecord = SaleReturn::create([
                'number' => $returnNumber,
                'sale_id' => $sale->id,
                'shift_id' => $shift?->id ?? $sale->shift_id,
                'terminal_id' => $shift?->terminal_id ?? $sale->terminal_id,
                'user_id' => $actor->id,
                'approved_by' => $approver->id,
                'type' => 'return',
                'reason' => $payload['reason'],
                'refund_amount' => $totalRefund,
                'refund_method' => $refundMethod,
            ]);

            foreach ($preparedLines as $pl) {
                /** @var SaleItem $saleItem */
                $saleItem = $pl['sale_item'];

                ReturnItem::create([
                    'return_id' => $returnRecord->id,
                    'sale_item_id' => $saleItem->id,
                    'product_id' => $saleItem->product_id,
                    'qty' => $pl['qty'],
                    'qty_per_unit' => $saleItem->qty_per_unit,
                    'refund_amount' => $pl['refund_amount'],
                    'restock' => $pl['restock'],
                ]);

                if ($pl['restock'] && $saleItem->product) {
                    $this->stockService->adjustStock(
                        $saleItem->product,
                        $pl['qty'] * $saleItem->qty_per_unit,
                        'return',
                        $actor,
                        $returnRecord->number,
                        "Retur {$sale->number}: {$payload['reason']}"
                    );
                }
            }

            // Check if all items are fully returned
            $sale->refresh()->load('items.returnItems');
            $allReturned = $sale->items->every(
                fn (SaleItem $si) => $si->returnItems->sum('qty') >= $si->qty
            );

            $sale->status = $allReturned ? Sale::STATUS_RETURNED : Sale::STATUS_PARTIAL_RETURN;
            $sale->save();

            return $returnRecord->load(['items.product', 'sale', 'approver']);
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function prepareItemsAndTotals(array $payload, bool $validateStock): array
    {
        $itemsInput = $payload['items'] ?? [];
        if (empty($itemsInput)) {
            throw ValidationException::withMessages([
                'items' => ['Minimal satu produk wajib dimasukkan ke transaksi.'],
            ]);
        }

        $preparedItems = [];
        $subtotal = 0;
        $requestedBaseByProduct = [];

        foreach ($itemsInput as $idx => $itemInput) {
            $productQuery = Product::query()->with('units')->whereKey($itemInput['product_id'] ?? 0);
            if ($validateStock) {
                $productQuery->lockForUpdate();
            }
            $product = $productQuery->first();

            if (! $product || ! $product->is_active) {
                throw ValidationException::withMessages([
                    "items.{$idx}.product_id" => ['Produk tidak ditemukan atau nonaktif.'],
                ]);
            }

            $qty = (int) ($itemInput['qty'] ?? 0);
            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.qty" => ['Jumlah item harus minimal 1.'],
                ]);
            }

            $unit = null;
            if (! empty($itemInput['product_unit_id'])) {
                $unit = $product->units->firstWhere('id', (int) $itemInput['product_unit_id']);
            } elseif (! empty($itemInput['unit_name'])) {
                $unit = $product->units->firstWhere('name', $itemInput['unit_name']);
            } else {
                $unit = $product->units->firstWhere('is_default', true) ?? $product->units->first();
            }

            if (! $unit instanceof ProductUnit) {
                throw ValidationException::withMessages([
                    "items.{$idx}.product_unit_id" => ["Satuan produk untuk {$product->name} tidak valid."],
                ]);
            }

            $baseQty = $qty * $unit->qty_per_unit;
            $requestedBaseByProduct[$product->id] = ($requestedBaseByProduct[$product->id] ?? 0) + $baseQty;

            if ($validateStock && $requestedBaseByProduct[$product->id] > $product->stock) {
                throw ValidationException::withMessages([
                    "items.{$idx}.qty" => ["Stok {$product->name} tidak mencukupi (tersedia {$product->stock})."],
                ]);
            }

            $grossLine = $unit->sell_price * $qty;
            $itemDiscount = min($grossLine, max(0, (int) ($itemInput['discount'] ?? 0)));
            $lineSubtotal = $grossLine - $itemDiscount;
            $subtotal += $lineSubtotal;

            $preparedItems[] = [
                'product' => $product,
                'unit_name' => $unit->name,
                'qty' => $qty,
                'qty_per_unit' => $unit->qty_per_unit,
                'price' => $unit->sell_price,
                'cost_price' => $product->cost_price,
                'discount' => $itemDiscount,
                'subtotal' => $lineSubtotal,
            ];
        }

        $orderDiscount = min($subtotal, max(0, (int) ($payload['discount'] ?? 0)));
        $afterDiscount = max(0, $subtotal - $orderDiscount);

        $defaultTaxEnabled = Setting::getValue('tax_enabled', '0') === '1';
        $taxEnabled = array_key_exists('tax_enabled', $payload)
            ? (bool) $payload['tax_enabled']
            : $defaultTaxEnabled;

        $taxRate = $taxEnabled
            ? (float) ($payload['tax_rate'] ?? Setting::getValue('tax_rate', '11'))
            : 0.0;

        $tax = $taxEnabled ? (int) round($afterDiscount * ($taxRate / 100)) : 0;
        $preRoundTotal = $afterDiscount + $tax;

        $roundingMode = $payload['rounding_mode'] ?? Setting::getValue('rounding_mode', 'none');
        ['rounded' => $total, 'rounding' => $rounding] = $this->applyRounding($preRoundTotal, $roundingMode);

        return [
            'items' => $preparedItems,
            'subtotal' => $subtotal,
            'order_discount' => $orderDiscount,
            'tax_rate' => $taxRate,
            'tax' => $tax,
            'rounding' => $rounding,
            'total' => $total,
        ];
    }
}
