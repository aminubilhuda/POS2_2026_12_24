<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ExcelService
{
    public const FMT_RUPIAH = '"Rp "#,##0;-"Rp "#,##0;"Rp "0';
    public const FMT_INT = '#,##0';
    public const FMT_PCT = '0.0"%"';

    /**
     * Impor produk dari berkas Excel/CSV dengan validasi per baris dan pemrosesan bertahap (chunked).
     *
     * @return array{imported: int, updated: int, failed_count: int, failed_rows: array<int, array<string, mixed>>}
     */
    public function importProducts(string $filePath, bool $updateExisting = false): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);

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

    /**
     * Write a clean, import-compatible spreadsheet (row 1 = headers, barcodes explicitly stored as text, styled header & widths).
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     * @param array<int, string> $types Column types by 0-based index: text|currency|int|center
     */
    public function writeSpreadsheetToTempFile(string $sheetTitle, array $headers, array $rows, array $types = []): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($this->safeSheetTitle($sheetTitle));

        $colCount = max(1, count($headers));
        $lastCol = Coordinate::stringFromColumnIndex($colCount);

        foreach ($headers as $cIdx => $label) {
            $col = Coordinate::stringFromColumnIndex($cIdx + 1);
            $sheet->setCellValueExplicit("{$col}1", (string) $label, DataType::TYPE_STRING);
        }

        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '15803D']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $rowNum = 2;
        foreach ($rows as $rIdx => $row) {
            $this->writeTypedRow($sheet, $rowNum, $row, $types, $rIdx % 2 === 1);
            $rowNum++;
        }

        if ($rowNum > 2) {
            $sheet->getStyle("A1:{$lastCol}".($rowNum - 1))->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('E0E8E3');
        }

        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastCol}1");
        $this->autoFitColumns($sheet, $colCount);
        $this->configurePrintLandscape($sheet);

        return $this->saveTemp($spreadsheet);
    }

    /**
     * Build a rich, executive multi-sheet report workbook with branded header, Rupiah formatting,
     * dynamic Excel =SUM() totals, status highlighting, freeze panes, auto-filters, and print setup.
     *
     * Each sheet spec in $sheets:
     * - name: string (sheet tab name)
     * - title: string (banner title)
     * - subtitle: string (period / terminal / printed timestamp)
     * - headers: array<int, string>
     * - types: array<int, string> (text|barcode|currency|int|percent|center|status)
     * - rows: array<int, array<int, mixed>>
     * - sum_columns?: array<int, int> (0-based column indices to total with =SUM formula)
     * - total_label?: string
     * - highlight_rows?: array<int, string> (0-based data row index => 'subtotal'|'grand_total')
     *
     * @param array<int, array<string, mixed>> $sheets
     */
    public function writeStyledWorkbook(array $sheets): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $spreadsheet->getProperties()
            ->setCreator('TokoKu POS')
            ->setTitle((string) ($sheets[0]['title'] ?? 'Laporan POS'));

        foreach ($sheets as $idx => $spec) {
            $sheet = $idx === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($this->safeSheetTitle((string) ($spec['name'] ?? 'Laporan')));

            $headers = $spec['headers'] ?? [];
            $rows = $spec['rows'] ?? [];
            $types = $spec['types'] ?? [];
            $sumCols = $spec['sum_columns'] ?? [];
            $highlightRows = $spec['highlight_rows'] ?? [];

            $colCount = max(1, count($headers));
            $lastCol = Coordinate::stringFromColumnIndex($colCount);

            // Row 1: Branded Title Banner
            $sheet->mergeCells("A1:{$lastCol}1");
            $sheet->setCellValue('A1', (string) ($spec['title'] ?? 'LAPORAN'));
            $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
                'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '15803D']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1],
            ]);
            $sheet->getRowDimension(1)->setRowHeight(30);

            // Row 2: Subtitle / Period / Metadata
            $sheet->mergeCells("A2:{$lastCol}2");
            $sheet->setCellValue('A2', (string) ($spec['subtitle'] ?? ''));
            $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '166534']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCFCE7']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1],
            ]);
            $sheet->getRowDimension(2)->setRowHeight(22);

            // Row 3: Thin spacer
            $sheet->getRowDimension(3)->setRowHeight(8);

            // Row 4: Table Headers
            $headerRow = 4;
            foreach ($headers as $cIdx => $label) {
                $col = Coordinate::stringFromColumnIndex($cIdx + 1);
                $sheet->setCellValueExplicit("{$col}{$headerRow}", (string) $label, DataType::TYPE_STRING);
            }
            $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '052E16']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'BBF7D0']],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_CENTER],
                'borders' => [
                    'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '22C55E']],
                    'bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '22C55E']],
                ],
            ]);
            $sheet->getRowDimension($headerRow)->setRowHeight(24);

            // Data Rows
            $dataStart = $headerRow + 1;
            $curRow = $dataStart;

            if (empty($rows)) {
                $sheet->mergeCells("A{$curRow}:{$lastCol}{$curRow}");
                $sheet->setCellValue("A{$curRow}", 'Tidak ada data pada periode yang dipilih.');
                $sheet->getStyle("A{$curRow}:{$lastCol}{$curRow}")->applyFromArray([
                    'font' => ['italic' => true, 'color' => ['rgb' => '56655C']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getRowDimension($curRow)->setRowHeight(24);
                $curRow++;
            } else {
                foreach ($rows as $rIdx => $row) {
                    $highlight = $highlightRows[$rIdx] ?? null;
                    $this->writeTypedRow($sheet, $curRow, $row, $types, $rIdx % 2 === 1 && $highlight === null);

                    if ($highlight === 'subtotal') {
                        $sheet->getStyle("A{$curRow}:{$lastCol}{$curRow}")->applyFromArray([
                            'font' => ['bold' => true, 'color' => ['rgb' => '17211B']],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F2']],
                            'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']]],
                        ]);
                    } elseif ($highlight === 'grand_total') {
                        $sheet->getStyle("A{$curRow}:{$lastCol}{$curRow}")->applyFromArray([
                            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '052E16']],
                            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCFCE7']],
                            'borders' => [
                                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '22C55E']],
                                'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '15803D']],
                            ],
                        ]);
                        $sheet->getRowDimension($curRow)->setRowHeight(26);
                    }

                    $curRow++;
                }
            }

            $dataEnd = $curRow - 1;

            // Dynamic Excel =SUM() Footer Row
            if (! empty($rows) && ! empty($sumCols)) {
                $totalRow = $curRow;
                $sheet->setCellValue("A{$totalRow}", (string) ($spec['total_label'] ?? 'TOTAL'));

                foreach ($sumCols as $cIdx) {
                    $col = Coordinate::stringFromColumnIndex($cIdx + 1);
                    $sheet->setCellValue("{$col}{$totalRow}", "=SUM({$col}{$dataStart}:{$col}{$dataEnd})");
                    $type = $types[$cIdx] ?? 'currency';
                    $fmt = $type === 'int' ? self::FMT_INT : self::FMT_RUPIAH;
                    $sheet->getStyle("{$col}{$totalRow}")->getNumberFormat()->setFormatCode($fmt);
                    $sheet->getStyle("{$col}{$totalRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                }

                $sheet->getStyle("A{$totalRow}:{$lastCol}{$totalRow}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => '052E16']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DCFCE7']],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => [
                        'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '22C55E']],
                        'bottom' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '15803D']],
                    ],
                ]);
                $sheet->getRowDimension($totalRow)->setRowHeight(25);
                $dataEnd = $totalRow;
            }

            // Crisp table borders across the entire data grid
            $hasTotalRow = ! empty($rows) && ! empty($sumCols);
            $sheet->getStyle("A{$headerRow}:{$lastCol}{$dataEnd}")->getBorders()->getVertical()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('E0E8E3');
            $sheet->getStyle("A{$dataStart}:{$lastCol}".max($dataStart, $dataEnd - ($hasTotalRow ? 1 : 0)))->getBorders()->getHorizontal()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('E0E8E3');

            $sheet->freezePane('A'.($headerRow + 1));
            if (empty($highlightRows)) {
                $sheet->setAutoFilter("A{$headerRow}:{$lastCol}{$headerRow}");
            }
            $this->autoFitColumns($sheet, $colCount);
            $this->configurePrintLandscape($sheet);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $this->saveTemp($spreadsheet);
    }

    /**
     * @param array<int, mixed> $row
     * @param array<int, string> $types
     */
    private function writeTypedRow(Worksheet $sheet, int $rowNum, array $row, array $types, bool $isZebra): void
    {
        $colCount = count($row);
        $lastCol = Coordinate::stringFromColumnIndex(max(1, $colCount));

        if ($isZebra) {
            $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")
                ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F7FAF8');
        }

        foreach ($row as $cIdx => $val) {
            $col = Coordinate::stringFromColumnIndex($cIdx + 1);
            $cell = "{$col}{$rowNum}";
            $type = $types[$cIdx] ?? 'text';

            if ($type === 'barcode' || $type === 'text') {
                $sheet->setCellValueExplicit($cell, (string) ($val ?? ''), DataType::TYPE_STRING);
                $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            } elseif ($type === 'currency' && is_numeric($val)) {
                $sheet->setCellValue($cell, (float) $val);
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::FMT_RUPIAH);
                $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                if ((float) $val < 0) {
                    $sheet->getStyle($cell)->getFont()->getColor()->setRGB('B3261E');
                }
            } elseif ($type === 'int' && is_numeric($val)) {
                $sheet->setCellValue($cell, (int) $val);
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::FMT_INT);
                $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            } elseif ($type === 'percent' && is_numeric($val)) {
                $sheet->setCellValue($cell, (float) $val);
                $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::FMT_PCT);
                $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            } elseif ($type === 'center') {
                $sheet->setCellValueExplicit($cell, (string) ($val ?? ''), DataType::TYPE_STRING);
                $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            } elseif ($type === 'status') {
                $strVal = (string) ($val ?? '');
                $sheet->setCellValueExplicit($cell, $strVal, DataType::TYPE_STRING);
                $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle($cell)->getFont()->setBold(true);
                $low = strtolower($strVal);
                if (str_contains($low, 'habis') || str_contains($low, 'jatuh tempo') || str_contains($low, 'void') || str_contains($low, 'selisih')) {
                    $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEE2E2');
                    $sheet->getStyle($cell)->getFont()->getColor()->setRGB('B3261E');
                } elseif (str_contains($low, 'menipis') || str_contains($low, 'retur') || str_contains($low, 'aktif')) {
                    $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFEDD5');
                    $sheet->getStyle($cell)->getFont()->getColor()->setRGB('9A3412');
                } else {
                    $sheet->getStyle($cell)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('DCFCE7');
                    $sheet->getStyle($cell)->getFont()->getColor()->setRGB('166534');
                }
            } else {
                $sheet->setCellValue($cell, $val);
            }

            $sheet->getStyle($cell)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        }

        $sheet->getRowDimension($rowNum)->setRowHeight(20);
    }

    private function autoFitColumns(Worksheet $sheet, int $colCount): void
    {
        $startRow = $sheet->getMergeCells() === [] ? 1 : 4;
        $highestRow = $sheet->getHighestRow();

        for ($c = 1; $c <= $colCount; $c++) {
            $col = Coordinate::stringFromColumnIndex($c);
            $maxLen = 10;
            for ($r = $startRow; $r <= min($highestRow, 300); $r++) {
                $val = (string) $sheet->getCell("{$col}{$r}")->getFormattedValue();
                $len = mb_strlen($val);
                if ($len > $maxLen) {
                    $maxLen = $len;
                }
            }
            $sheet->getColumnDimension($col)->setWidth(min(44, max(12, $maxLen + 4)));
        }
    }

    private function configurePrintLandscape(Worksheet $sheet): void
    {
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->setShowGridlines(true);
    }

    private function safeSheetTitle(string $title): string
    {
        $clean = preg_replace('/[\\\\\/?*\[\]:]/', '', $title) ?: 'Export';

        return mb_substr($clean, 0, 31);
    }

    private function saveTemp(Spreadsheet $spreadsheet): string
    {
        $tmpPath = storage_path('app/export_'.uniqid().'.xlsx');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpPath);

        return $tmpPath;
    }
}
