<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ExcelService
{
    /**
     * Impor produk dari berkas Excel/CSV dengan validasi per baris dan pemrosesan bertahap (chunked).
     *
     * Kolom yang didukung (header baris pertama):
     * barcode, name, category, cost_price, unit_name, qty_per_unit, sell_price, stock, min_stock
     *
     * @return array{imported: int, updated: int, failed_count: int, failed_rows: array<int, array<string, mixed>>}
     */
    public function importProducts(string $filePath, bool $updateExisting = false): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);

        if (count($rows) < 2) {
            return [
                'imported' => 0,
                'updated' => 0,
                'failed_count' => 1,
                'failed_rows' => [['row' => 1, 'barcode' => '', 'errors' => ['Berkas tidak memiliki baris data.']]],
            ];
        }

        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0]);
        $colMap = array_flip($header);

        $existingBarcodes = Product::withTrashed()->pluck('id', 'barcode')->all();
        $categoryCache = Category::query()->pluck('id', 'name')->all();

        $validBatch = [];
        $failedRows = [];
        $seenInFile = [];
        $imported = 0;
        $updated = 0;

        $flushBatch = function () use (&$validBatch, &$imported, &$updated, &$existingBarcodes, &$categoryCache, $updateExisting) {
            if (empty($validBatch)) {
                return;
            }

            DB::transaction(function () use ($validBatch, &$imported, &$updated, &$existingBarcodes, &$categoryCache, $updateExisting) {
                foreach ($validBatch as $item) {
                    $categoryId = null;
                    if ($item['category'] !== '') {
                        if (! isset($categoryCache[$item['category']])) {
                            $cat = Category::firstOrCreate(['name' => $item['category']]);
                            $categoryCache[$item['category']] = $cat->id;
                        }
                        $categoryId = $categoryCache[$item['category']];
                    }

                    if ($updateExisting && isset($existingBarcodes[$item['barcode']])) {
                        $product = Product::withTrashed()->find($existingBarcodes[$item['barcode']]);
                        if ($product) {
                            if ($product->trashed()) {
                                $product->restore();
                            }
                            $product->update([
                                'category_id' => $categoryId,
                                'name' => $item['name'],
                                'cost_price' => $item['cost_price'],
                                'stock' => $item['stock'],
                                'min_stock' => $item['min_stock'],
                            ]);
                            ProductUnit::updateOrCreate(
                                ['product_id' => $product->id, 'name' => $item['unit_name']],
                                [
                                    'qty_per_unit' => $item['qty_per_unit'],
                                    'sell_price' => $item['sell_price'],
                                    'is_default' => true,
                                ]
                            );
                            $updated++;
                        }
                    } else {
                        $product = Product::create([
                            'category_id' => $categoryId,
                            'barcode' => $item['barcode'],
                            'name' => $item['name'],
                            'cost_price' => $item['cost_price'],
                            'stock' => $item['stock'],
                            'min_stock' => $item['min_stock'],
                            'is_active' => true,
                        ]);

                        ProductUnit::create([
                            'product_id' => $product->id,
                            'name' => $item['unit_name'],
                            'qty_per_unit' => $item['qty_per_unit'],
                            'sell_price' => $item['sell_price'],
                            'is_default' => true,
                        ]);

                        $existingBarcodes[$item['barcode']] = $product->id;
                        $imported++;
                    }
                }
            });

            $validBatch = [];
        };

        $totalRows = count($rows);
        for ($i = 1; $i < $totalRows; $i++) {
            $raw = $rows[$i];
            $rowNumber = $i + 1;

            // Skip completely empty rows
            if (implode('', array_map(fn ($v) => trim((string) $v), $raw)) === '') {
                continue;
            }

            $get = fn (string $key, mixed $default = '') => isset($colMap[$key]) ? ($raw[$colMap[$key]] ?? $default) : $default;

            $barcode = trim((string) $get('barcode'));
            $name = trim((string) $get('name'));
            $category = trim((string) $get('category'));
            $costRaw = $get('cost_price', 0);
            $unitName = trim((string) $get('unit_name', 'pcs')) ?: 'pcs';
            $qtyPerUnitRaw = $get('qty_per_unit', 1);
            $sellPriceRaw = $get('sell_price', 0);
            $stockRaw = $get('stock', 0);
            $minStockRaw = $get('min_stock', 0);

            $errors = [];
            if ($barcode === '') {
                $errors[] = 'Barcode wajib diisi.';
            }
            if ($name === '') {
                $errors[] = 'Nama produk wajib diisi.';
            }
            if (! is_numeric($costRaw) || (int) $costRaw < 0) {
                $errors[] = 'Harga beli harus angka >= 0.';
            }
            if (! is_numeric($sellPriceRaw) || (int) $sellPriceRaw < 0) {
                $errors[] = 'Harga jual harus angka >= 0.';
            }
            if (! is_numeric($qtyPerUnitRaw) || (int) $qtyPerUnitRaw < 1) {
                $errors[] = 'Isi per satuan harus angka >= 1.';
            }
            if (! is_numeric($stockRaw)) {
                $errors[] = 'Stok harus berupa angka.';
            }
            if (! is_numeric($minStockRaw) || (int) $minStockRaw < 0) {
                $errors[] = 'Stok minimum harus angka >= 0.';
            }

            if ($barcode !== '' && isset($seenInFile[$barcode])) {
                $errors[] = "Barcode duplikat di dalam berkas (sudah ada di baris {$seenInFile[$barcode]}).";
            } elseif ($barcode !== '' && ! $updateExisting && isset($existingBarcodes[$barcode])) {
                $errors[] = 'Barcode sudah terdaftar di database.';
            }

            if (! empty($errors)) {
                $failedRows[] = [
                    'row' => $rowNumber,
                    'barcode' => $barcode,
                    'name' => $name,
                    'errors' => $errors,
                ];
                continue;
            }

            $seenInFile[$barcode] = $rowNumber;
            $validBatch[] = [
                'barcode' => $barcode,
                'name' => $name,
                'category' => $category,
                'cost_price' => (int) round((float) $costRaw),
                'unit_name' => $unitName,
                'qty_per_unit' => (int) $qtyPerUnitRaw,
                'sell_price' => (int) round((float) $sellPriceRaw),
                'stock' => (int) $stockRaw,
                'min_stock' => (int) $minStockRaw,
            ];

            if (count($validBatch) >= 500) {
                $flushBatch();
            }
        }

        $flushBatch();

        return [
            'imported' => $imported,
            'updated' => $updated,
            'failed_count' => count($failedRows),
            'failed_rows' => $failedRows,
        ];
    }

    public function writeSpreadsheetToTempFile(string $sheetTitle, array $headers, array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr(preg_replace('/[\\\\\/?*\[\]:]/', '', $sheetTitle) ?: 'Export', 0, 31));

        $sheet->fromArray($headers, null, 'A1');
        if (! empty($rows)) {
            $sheet->fromArray($rows, null, 'A2');
        }

        $tmpPath = storage_path('app/export_'.uniqid().'.xlsx');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpPath);

        return $tmpPath;
    }
}
