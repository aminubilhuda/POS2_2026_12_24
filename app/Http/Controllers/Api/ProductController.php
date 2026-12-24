<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Services\ExcelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductController extends Controller
{
    public function __construct(private readonly ExcelService $excelService) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', 50), (int) config('pos.max_per_page', 50));
        $perPage = max(1, $perPage);

        $query = Product::query()
            ->with(['category:id,name', 'units']);

        if ($request->boolean('only_active', false)) {
            $query->where('is_active', true);
        }

        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }

        if ($request->boolean('low_stock', false)) {
            $query->whereColumn('stock', '<=', 'min_stock');
        }

        if ($search = trim((string) $request->query('search', ''))) {
            // Fast index-friendly prefix match on barcode first, then name contains
            $query->where(function ($q) use ($search) {
                $q->where('barcode', '=', $search)
                    ->orWhere('barcode', 'like', "{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $products = $query->orderBy('name')->paginate($perPage);

        return response()->json($products);
    }

    public function scan(string $barcode): JsonResponse
    {
        $barcode = trim($barcode);

        // Check primary product barcode first (indexed unique)
        $product = Product::query()
            ->with(['category:id,name', 'units'])
            ->where('barcode', $barcode)
            ->where('is_active', true)
            ->first();

        $matchedUnitId = null;

        if (! $product) {
            $unit = ProductUnit::query()
                ->with(['product.category:id,name', 'product.units'])
                ->where('barcode', $barcode)
                ->first();

            if ($unit && $unit->product && $unit->product->is_active) {
                $product = $unit->product;
                $matchedUnitId = $unit->id;
            }
        }

        if (! $product) {
            return response()->json([
                'message' => "Barcode \"{$barcode}\" tidak ditemukan.",
            ], 404);
        }

        return response()->json([
            'data' => $product,
            'matched_unit_id' => $matchedUnitId ?? $product->units->firstWhere('is_default', true)?->id ?? $product->units->first()?->id,
        ]);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json([
            'data' => $product->load(['category:id,name', 'units']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'exists:categories,id'],
            'barcode' => ['required', 'string', 'max:64', 'unique:products,barcode'],
            'name' => ['required', 'string', 'max:180'],
            'cost_price' => ['required', 'integer', 'min:0'],
            'stock' => ['nullable', 'integer'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'units' => ['required', 'array', 'min:1'],
            'units.*.name' => ['required', 'string', 'max:40'],
            'units.*.barcode' => ['nullable', 'string', 'max:64', 'distinct', 'unique:product_units,barcode'],
            'units.*.qty_per_unit' => ['required', 'integer', 'min:1'],
            'units.*.sell_price' => ['required', 'integer', 'min:0'],
            'units.*.is_default' => ['nullable', 'boolean'],
        ]);

        $product = DB::transaction(function () use ($validated) {
            $product = Product::create([
                'category_id' => $validated['category_id'] ?? null,
                'barcode' => $validated['barcode'],
                'name' => $validated['name'],
                'cost_price' => $validated['cost_price'],
                'stock' => $validated['stock'] ?? 0,
                'min_stock' => $validated['min_stock'] ?? 0,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            foreach ($validated['units'] as $i => $unit) {
                $product->units()->create([
                    'name' => $unit['name'],
                    'barcode' => $unit['barcode'] ?? null,
                    'qty_per_unit' => $unit['qty_per_unit'],
                    'sell_price' => $unit['sell_price'],
                    'is_default' => $unit['is_default'] ?? ($i === 0),
                ]);
            }

            return $product->load(['category:id,name', 'units']);
        });

        return response()->json(['data' => $product], 201);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'exists:categories,id'],
            'barcode' => ['sometimes', 'required', 'string', 'max:64', Rule::unique('products', 'barcode')->ignore($product->id)],
            'name' => ['sometimes', 'required', 'string', 'max:180'],
            'cost_price' => ['sometimes', 'required', 'integer', 'min:0'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'units' => ['sometimes', 'array', 'min:1'],
            'units.*.id' => ['nullable', 'integer'],
            'units.*.name' => ['required_with:units', 'string', 'max:40'],
            'units.*.barcode' => ['nullable', 'string', 'max:64'],
            'units.*.qty_per_unit' => ['required_with:units', 'integer', 'min:1'],
            'units.*.sell_price' => ['required_with:units', 'integer', 'min:0'],
            'units.*.is_default' => ['nullable', 'boolean'],
        ]);

        $updated = DB::transaction(function () use ($product, $validated) {
            $product->update(collect($validated)->except('units')->all());

            if (isset($validated['units'])) {
                $product->units()->delete();
                foreach ($validated['units'] as $i => $unit) {
                    $product->units()->create([
                        'name' => $unit['name'],
                        'barcode' => $unit['barcode'] ?? null,
                        'qty_per_unit' => $unit['qty_per_unit'],
                        'sell_price' => $unit['sell_price'],
                        'is_default' => $unit['is_default'] ?? ($i === 0),
                    ]);
                }
            }

            return $product->fresh(['category:id,name', 'units']);
        });

        return response()->json(['data' => $updated]);
    }

    public function destroy(Product $product): JsonResponse
    {
        $product->delete();

        return response()->json(['message' => 'Produk dihapus.']);
    }

    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:20480'],
            'update_existing' => ['nullable', 'boolean'],
        ]);

        $file = $request->file('file');
        $result = $this->excelService->importProducts(
            $file->getRealPath(),
            $request->boolean('update_existing', false)
        );

        return response()->json([
            'message' => 'Impor selesai diproses.',
            'result' => $result,
        ]);
    }

    public function export(): BinaryFileResponse
    {
        $headers = ['barcode', 'name', 'category', 'cost_price', 'unit_name', 'qty_per_unit', 'sell_price', 'stock', 'min_stock'];
        $rows = [];

        Product::query()
            ->with(['category:id,name', 'units'])
            ->orderBy('name')
            ->chunk(500, function ($chunk) use (&$rows) {
                foreach ($chunk as $p) {
                    $defaultUnit = $p->units->firstWhere('is_default', true) ?? $p->units->first();
                    $rows[] = [
                        $p->barcode,
                        $p->name,
                        $p->category?->name ?? '',
                        $p->cost_price,
                        $defaultUnit?->name ?? 'pcs',
                        $defaultUnit?->qty_per_unit ?? 1,
                        $defaultUnit?->sell_price ?? 0,
                        $p->stock,
                        $p->min_stock,
                    ];
                }
            });

        $types = ['barcode', 'text', 'text', 'int', 'center', 'int', 'int', 'int', 'int'];
        $path = $this->excelService->writeSpreadsheetToTempFile('Produk', $headers, $rows, $types);

        return response()->download($path, 'produk_'.now()->format('Ymd_His').'.xlsx')->deleteFileAfterSend(true);
    }

    public function importTemplate(): BinaryFileResponse
    {
        $headers = ['barcode', 'name', 'category', 'cost_price', 'unit_name', 'qty_per_unit', 'sell_price', 'stock', 'min_stock'];
        $sampleRows = [
            ['8990001000001', 'Contoh Teh Botol 450ml', 'Minuman', 4200, 'pcs', 1, 6000, 50, 10],
            ['8990001000002', 'Contoh Beras 5 kg', 'Sembako', 68000, 'sak', 1, 76000, 15, 5],
        ];
        $types = ['barcode', 'text', 'text', 'int', 'center', 'int', 'int', 'int', 'int'];

        $path = $this->excelService->writeSpreadsheetToTempFile('Template Impor Produk', $headers, $sampleRows, $types);

        return response()->download($path, 'template_impor_produk.xlsx')->deleteFileAfterSend(true);
    }
}
