<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Services\NumberGenerator;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly NumberGenerator $numberGenerator,
    ) {}

    public function movements(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));

        $query = StockMovement::query()
            ->with(['product:id,barcode,name', 'user:id,name,username'])
            ->latest('created_at')
            ->latest('id');

        if ($productId = $request->query('product_id')) {
            $query->where('product_id', $productId);
        }

        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }

        return response()->json($query->paginate($perPage));
    }

    public function adjust(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'exists:products,id'],
            'qty' => ['required', 'integer', 'not_in:0'],
            'note' => ['required', 'string', 'max:255'],
        ]);

        $movement = DB::transaction(function () use ($request, $validated) {
            $product = Product::query()->findOrFail($validated['product_id']);

            return $this->stockService->adjustStock(
                $product,
                $validated['qty'],
                'adjustment',
                $request->user(),
                'ADJ-'.now()->format('YmdHis'),
                $validated['note']
            );
        });

        return response()->json([
            'message' => 'Penyesuaian stok berhasil disimpan.',
            'data' => $movement->load('product:id,barcode,name,stock'),
        ], 201);
    }

    public function opnames(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));

        $query = StockOpname::query()
            ->with(['category:id,name', 'user:id,name'])
            ->withCount('items')
            ->latest('completed_at');

        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }

        return response()->json($query->paginate($perPage));
    }

    public function storeOpname(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'exists:categories,id'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.actual_stock' => ['required', 'integer', 'min:0'],
        ]);

        $opname = DB::transaction(function () use ($request, $validated) {
            $number = $this->numberGenerator->next('stock_opnames', 'OPN');

            $opname = StockOpname::create([
                'number' => $number,
                'category_id' => $validated['category_id'] ?? null,
                'user_id' => $request->user()->id,
                'note' => $validated['note'] ?? null,
                'completed_at' => now(),
            ]);

            foreach ($validated['items'] as $line) {
                $product = Product::query()->whereKey($line['product_id'])->lockForUpdate()->firstOrFail();
                $systemStock = $product->stock;
                $actualStock = (int) $line['actual_stock'];
                $diff = $actualStock - $systemStock;

                StockOpnameItem::create([
                    'stock_opname_id' => $opname->id,
                    'product_id' => $product->id,
                    'system_stock' => $systemStock,
                    'actual_stock' => $actualStock,
                    'difference' => $diff,
                ]);

                if ($diff !== 0) {
                    $this->stockService->adjustStock(
                        $product,
                        $diff,
                        'opname',
                        $request->user(),
                        $opname->number,
                        "Stok opname {$opname->number} (sistem {$systemStock} -> fisik {$actualStock})"
                    );
                }
            }

            return $opname->load(['items.product:id,barcode,name,stock', 'category:id,name', 'user:id,name']);
        });

        return response()->json([
            'message' => 'Stok opname berhasil disimpan.',
            'data' => $opname,
        ], 201);
    }

    public function purchases(Request $request): JsonResponse
    {
        $perPage = min(max(1, (int) $request->query('per_page', 50)), (int) config('pos.max_per_page', 50));

        $query = Purchase::query()
            ->with(['supplier:id,name', 'user:id,name'])
            ->withCount('items')
            ->latest('purchased_at');

        if ($supplierId = $request->query('supplier_id')) {
            $query->where('supplier_id', $supplierId);
        }

        return response()->json($query->paginate($perPage));
    }

    public function showPurchase(Purchase $purchase): JsonResponse
    {
        return response()->json([
            'data' => $purchase->load(['supplier', 'user:id,name', 'items.product:id,barcode,name,stock']),
        ]);
    }

    public function storePurchase(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'invoice_number' => ['nullable', 'string', 'max:80'],
            'purchased_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
            'update_cost_price' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.unit_name' => ['nullable', 'string', 'max:40'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.qty_per_unit' => ['nullable', 'integer', 'min:1'],
            'items.*.cost' => ['required', 'integer', 'min:0'],
        ]);

        $purchase = DB::transaction(function () use ($request, $validated) {
            $number = $this->numberGenerator->next('purchases', 'PO');
            $updateCost = (bool) ($validated['update_cost_price'] ?? true);

            $purchase = Purchase::create([
                'number' => $number,
                'supplier_id' => $validated['supplier_id'],
                'user_id' => $request->user()->id,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'purchased_at' => $validated['purchased_at'] ?? now(),
                'total' => 0,
                'note' => $validated['note'] ?? null,
            ]);

            $grandTotal = 0;

            foreach ($validated['items'] as $line) {
                $product = Product::query()->whereKey($line['product_id'])->lockForUpdate()->firstOrFail();
                $qty = (int) $line['qty'];
                $qtyPerUnit = (int) ($line['qty_per_unit'] ?? 1);
                $cost = (int) $line['cost'];
                $subtotal = $qty * $cost;
                $grandTotal += $subtotal;

                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $product->id,
                    'unit_name' => $line['unit_name'] ?? 'pcs',
                    'qty' => $qty,
                    'qty_per_unit' => $qtyPerUnit,
                    'cost' => $cost,
                    'subtotal' => $subtotal,
                ]);

                if ($updateCost) {
                    $baseCost = (int) round($cost / max(1, $qtyPerUnit));
                    $product->cost_price = $baseCost;
                    $product->save();
                }

                $this->stockService->adjustStock(
                    $product,
                    $qty * $qtyPerUnit,
                    'purchase',
                    $request->user(),
                    $purchase->number,
                    "Pembelian {$purchase->number}"
                );
            }

            $purchase->total = $grandTotal;
            $purchase->save();

            return $purchase->load(['supplier', 'user:id,name', 'items.product:id,barcode,name,stock,cost_price']);
        });

        return response()->json([
            'message' => 'Pembelian berhasil disimpan dan stok ditambahkan.',
            'data' => $purchase,
        ], 201);
    }
}
