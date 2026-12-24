<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\Terminal;
use App\Services\ExcelService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function __construct(private readonly ExcelService $excelService) {}

    public function sales(Request $request): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $terminalId = $request->query('terminal_id');

        $query = Sale::query()
            ->with(['payments.paymentMethod', 'terminal:id,code,name'])
            ->whereBetween('completed_at', [$from, $to])
            ->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID]);

        if ($terminalId) {
            $query->where('terminal_id', $terminalId);
        }

        $sales = $query->get();

        $daily = [];
        $byMethod = [];
        $byTerminal = [];

        foreach ($sales as $sale) {
            $day = $sale->completed_at?->toDateString() ?? $sale->created_at->toDateString();
            if (! isset($daily[$day])) {
                $daily[$day] = ['date' => $day, 'transactions' => 0, 'subtotal' => 0, 'discount' => 0, 'tax' => 0, 'total' => 0];
            }
            $daily[$day]['transactions']++;
            $daily[$day]['subtotal'] += $sale->subtotal;
            $daily[$day]['discount'] += $sale->discount;
            $daily[$day]['tax'] += $sale->tax;
            $daily[$day]['total'] += $sale->total;

            $tKey = $sale->terminal ? "{$sale->terminal->code} · {$sale->terminal->name}" : 'Utama';
            if (! isset($byTerminal[$tKey])) {
                $byTerminal[$tKey] = ['terminal' => $tKey, 'transactions' => 0, 'total' => 0];
            }
            $byTerminal[$tKey]['transactions']++;
            $byTerminal[$tKey]['total'] += $sale->total;

            $changeRem = $sale->change_amount;
            foreach ($sale->payments as $p) {
                $name = $p->paymentMethod?->name ?? 'Lainnya';
                $type = $p->paymentMethod?->type ?? 'other';
                $net = $p->amount;
                if ($type === 'cash' && $changeRem > 0) {
                    $deduct = min($net, $changeRem);
                    $net -= $deduct;
                    $changeRem -= $deduct;
                }
                if (! isset($byMethod[$name])) {
                    $byMethod[$name] = ['name' => $name, 'type' => $type, 'total' => 0, 'count' => 0];
                }
                $byMethod[$name]['total'] += $net;
                $byMethod[$name]['count']++;
            }
        }

        ksort($daily);

        $netSales = (int) $sales->sum('total');
        $txCount = $sales->count();

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'summary' => [
                'transactions_count' => $txCount,
                'gross_sales' => (int) $sales->sum('subtotal'),
                'total_discount' => (int) $sales->sum('discount'),
                'total_tax' => (int) $sales->sum('tax'),
                'net_sales' => $netSales,
                'avg_transaction' => $txCount > 0 ? (int) round($netSales / $txCount) : 0,
            ],
            'by_payment_method' => array_values($byMethod),
            'by_terminal' => array_values($byTerminal),
            'daily' => array_values($daily),
        ]);
    }

    public function profitLoss(Request $request): JsonResponse
    {
        return response()->json($this->computeProfitLoss($request));
    }

    public function topProducts(Request $request): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $limit = min(max(1, (int) $request->query('limit', 20)), 50);

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'data' => array_slice($this->computeTopProducts($request), 0, $limit),
        ]);
    }

    public function stock(Request $request): JsonResponse
    {
        $query = Product::query()->with(['category:id,name', 'units'])->where('is_active', true);

        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }
        if ($request->boolean('low_stock', false)) {
            $query->whereColumn('stock', '<=', 'min_stock');
        }

        $products = $query->orderBy('name')->get();
        $totalValuation = $products->sum(fn (Product $p) => max(0, $p->stock) * $p->cost_price);
        $lowStockCount = $products->filter(fn (Product $p) => $p->stock <= $p->min_stock)->count();

        return response()->json([
            'summary' => [
                'total_products' => $products->count(),
                'low_stock_count' => $lowStockCount,
                'total_stock_units' => (int) $products->sum('stock'),
                'inventory_valuation' => (int) $totalValuation,
            ],
            'data' => $products->take(50)->values(),
        ]);
    }

    public function expenses(Request $request): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $terminalId = $request->query('terminal_id');

        $query = Expense::query()
            ->with(['user:id,name', 'shift.terminal:id,code,name'])
            ->whereBetween('spent_at', [$from, $to])
            ->latest('spent_at');

        if ($terminalId) {
            $query->where('terminal_id', $terminalId);
        }

        $rows = $query->get();

        $byCategory = $rows->groupBy('category')->map(fn ($group, $cat) => [
            'category' => $cat,
            'count' => $group->count(),
            'total' => (int) $group->sum('amount'),
        ])->values();

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'total' => (int) $rows->sum('amount'),
            'from_cash_drawer_total' => (int) $rows->where('from_cash_drawer', true)->sum('amount'),
            'non_drawer_total' => (int) $rows->where('from_cash_drawer', false)->sum('amount'),
            'count' => $rows->count(),
            'by_category' => $byCategory,
            'data' => $rows,
        ]);
    }

    public function shifts(Request $request): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $terminalId = $request->query('terminal_id');

        $shifts = Shift::query()
            ->with(['user:id,name,username', 'terminal:id,code,name'])
            ->whereBetween('opened_at', [$from, $to])
            ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
            ->latest('opened_at')
            ->get();

        $closedShifts = $shifts->whereNotNull('closed_at');

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'summary' => [
                'total_shifts' => $shifts->count(),
                'open_shifts' => $shifts->whereNull('closed_at')->count(),
                'closed_shifts' => $closedShifts->count(),
                'total_difference' => (int) $closedShifts->sum('cash_difference'),
                'mismatched_count' => $closedShifts->filter(fn (Shift $s) => (int) $s->cash_difference !== 0)->count(),
            ],
            'data' => $shifts->map(fn (Shift $s) => [
                'id' => $s->id,
                'terminal' => $s->terminal ? "{$s->terminal->code} · {$s->terminal->name}" : 'Utama',
                'cashier' => $s->user?->name ?? '-',
                'opened_at' => $s->opened_at?->toIso8601String(),
                'closed_at' => $s->closed_at?->toIso8601String(),
                'opening_cash' => $s->opening_cash,
                'expected_cash' => $s->expected_cash,
                'closing_cash' => $s->closing_cash,
                'cash_difference' => $s->cash_difference,
                'note' => $s->note,
                'status' => $s->closed_at ? 'Selesai' : 'Aktif',
            ])->values(),
        ]);
    }

    public function receivables(Request $request): JsonResponse
    {
        return response()->json($this->computeReceivables());
    }

    public function export(Request $request, string $type): BinaryFileResponse|JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $terminalId = $request->query('terminal_id');
        $storeName = strtoupper((string) Setting::getValue('store_name', 'TokoKu'));
        $terminalLabel = 'Semua Terminal';
        if ($terminalId) {
            $t = Terminal::find($terminalId);
            if ($t) {
                $terminalLabel = "{$t->code} - {$t->name}";
            }
        }
        $subtitle = "Periode: {$from->format('d/m/Y')} s/d {$to->format('d/m/Y')}  ·  Terminal: {$terminalLabel}  ·  Dicetak: ".now()->format('d/m/Y H:i');

        if ($type === 'sales') {
            $sales = Sale::query()
                ->with(['user:id,name', 'customer:id,name', 'terminal:id,code,name', 'payments.paymentMethod'])
                ->whereBetween('completed_at', [$from, $to])
                ->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID])
                ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
                ->orderBy('completed_at')
                ->get();

            $txRows = $sales->map(fn (Sale $s) => [
                $s->number,
                $s->terminal ? "{$s->terminal->code} · {$s->terminal->name}" : 'Utama',
                $s->completed_at?->format('d/m/Y H:i') ?? '-',
                $s->user?->name ?? '-',
                $s->customer?->name ?? 'Umum',
                $s->payments->map(fn ($p) => $p->paymentMethod?->name)->filter()->implode(' + '),
                $s->subtotal,
                $s->discount,
                $s->tax,
                $s->rounding,
                $s->total,
                $s->status === 'completed' ? 'Selesai' : ucfirst(str_replace('_', ' ', $s->status)),
            ])->all();

            // Sheet 2: Summary per Terminal & Sheet 3: Summary per Payment Method
            $byTerm = [];
            $byPay = [];
            foreach ($sales as $s) {
                $k = $s->terminal ? "{$s->terminal->code} · {$s->terminal->name}" : 'Utama';
                if (! isset($byTerm[$k])) {
                    $byTerm[$k] = [$k, 0, 0, 0, 0];
                }
                $byTerm[$k][1] += 1;
                $byTerm[$k][2] += $s->subtotal;
                $byTerm[$k][3] += $s->discount;
                $byTerm[$k][4] += $s->total;

                foreach ($s->payments as $p) {
                    $pmName = $p->paymentMethod?->name ?? 'Lainnya';
                    if (! isset($byPay[$pmName])) {
                        $byPay[$pmName] = [$pmName, 0, 0];
                    }
                    $byPay[$pmName][1] += 1;
                    $byPay[$pmName][2] += max(0, $p->amount - $p->change_amount);
                }
            }

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Rincian Penjualan',
                    'title' => "{$storeName} — LAPORAN PENJUALAN",
                    'subtitle' => $subtitle,
                    'headers' => ['No Nota', 'Terminal', 'Tanggal', 'Kasir', 'Pelanggan', 'Metode Bayar', 'Subtotal', 'Diskon', 'PPN', 'Pembulatan', 'Total Bersih', 'Status'],
                    'types' => ['barcode', 'center', 'center', 'text', 'text', 'text', 'currency', 'currency', 'currency', 'currency', 'currency', 'status'],
                    'rows' => $txRows,
                    'sum_columns' => [6, 7, 8, 9, 10],
                    'total_label' => 'TOTAL PENJUALAN',
                ],
                [
                    'name' => 'Ringkasan Terminal',
                    'title' => "{$storeName} — RINGKASAN PENJUALAN PER TERMINAL",
                    'subtitle' => $subtitle,
                    'headers' => ['Terminal / Kasir', 'Jumlah Nota', 'Penjualan Kotor', 'Total Diskon', 'Penjualan Bersih'],
                    'types' => ['text', 'int', 'currency', 'currency', 'currency'],
                    'rows' => array_values($byTerm),
                    'sum_columns' => [1, 2, 3, 4],
                    'total_label' => 'TOTAL SEMUA TERMINAL',
                ],
                [
                    'name' => 'Per Metode Bayar',
                    'title' => "{$storeName} — RINGKASAN PER METODE PEMBAYARAN",
                    'subtitle' => $subtitle,
                    'headers' => ['Metode Pembayaran', 'Jumlah Transaksi', 'Total Diterima'],
                    'types' => ['text', 'int', 'currency'],
                    'rows' => array_values($byPay),
                    'sum_columns' => [1, 2],
                    'total_label' => 'TOTAL PEMBAYARAN',
                ],
            ]);

            return response()->download($path, "laporan_penjualan_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'profit-loss') {
            $pl = $this->computeProfitLoss($request);
            $rev = max(1, $pl['net_revenue']);

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Laba Rugi',
                    'title' => "{$storeName} — LAPORAN LABA RUGI",
                    'subtitle' => $subtitle,
                    'headers' => ['Komponen Laporan', 'Nominal (Rp)', 'Persentase Omzet'],
                    'types' => ['text', 'currency', 'percent'],
                    'rows' => [
                        ['Omzet Penjualan Kotor', $pl['revenue'], round(($pl['revenue'] / $rev) * 100, 1)],
                        ['Potongan Retur Barang', -$pl['returns_deduction'], round((-$pl['returns_deduction'] / $rev) * 100, 1)],
                        ['Pendapatan Bersih', $pl['net_revenue'], 100.0],
                        ['Harga Pokok Penjualan (HPP)', -$pl['cogs'], round((-$pl['cogs'] / $rev) * 100, 1)],
                        ['Laba Kotor (Gross Profit)', $pl['gross_profit'], $pl['gross_margin_pct']],
                        ['Beban Pengeluaran Operasional', -$pl['expenses'], round((-$pl['expenses'] / $rev) * 100, 1)],
                        ['LABA BERSIH (NET PROFIT)', $pl['net_profit'], $pl['net_margin_pct']],
                    ],
                    'highlight_rows' => [
                        2 => 'subtotal',
                        4 => 'subtotal',
                        6 => 'grand_total',
                    ],
                ],
            ]);

            return response()->download($path, "laporan_laba_rugi_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'top-products') {
            $items = $this->computeTopProducts($request);
            $rows = [];
            foreach ($items as $i => $p) {
                $margin = $p['revenue'] > 0 ? round(($p['profit'] / $p['revenue']) * 100, 1) : 0.0;
                $rows[] = [
                    $i + 1,
                    $p['barcode'],
                    $p['name'],
                    $p['base_qty_sold'],
                    $p['revenue'],
                    $p['profit'],
                    $margin,
                ];
            }

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Produk Terlaris',
                    'title' => "{$storeName} — LAPORAN PRODUK TERLARIS",
                    'subtitle' => $subtitle,
                    'headers' => ['Peringkat', 'Barcode', 'Nama Produk', 'Terjual (Dasar)', 'Omzet', 'Laba Kotor', 'Margin (%)'],
                    'types' => ['int', 'barcode', 'text', 'int', 'currency', 'currency', 'percent'],
                    'rows' => $rows,
                    'sum_columns' => [3, 4, 5],
                    'total_label' => 'TOTAL',
                ],
            ]);

            return response()->download($path, "laporan_produk_terlaris_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'stock') {
            $products = Product::query()->with('category:id,name')->where('is_active', true)->orderBy('name')->get();
            $rows = $products->map(function (Product $p) {
                $status = $p->stock <= 0 ? 'Stok Habis' : ($p->stock <= $p->min_stock ? 'Stok Menipis' : 'Aman');

                return [
                    $p->barcode,
                    $p->name,
                    $p->category?->name ?? '-',
                    $p->cost_price,
                    $p->stock,
                    $p->min_stock,
                    max(0, $p->stock) * $p->cost_price,
                    $status,
                ];
            })->all();

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Laporan Stok',
                    'title' => "{$storeName} — LAPORAN STOK & VALUASI INVENTORI",
                    'subtitle' => 'Dicetak: '.now()->format('d/m/Y H:i').'  ·  Total Produk Aktif: '.$products->count(),
                    'headers' => ['Barcode', 'Nama Produk', 'Kategori', 'HPP (Harga Beli)', 'Stok', 'Stok Minimum', 'Nilai Stok (HPP)', 'Status'],
                    'types' => ['barcode', 'text', 'text', 'currency', 'int', 'int', 'currency', 'status'],
                    'rows' => $rows,
                    'sum_columns' => [4, 6],
                    'total_label' => 'TOTAL INVENTORI',
                ],
            ]);

            return response()->download($path, 'laporan_stok_'.now()->format('Ymd').'.xlsx')->deleteFileAfterSend(true);
        }

        if ($type === 'expenses') {
            $expenses = Expense::query()
                ->with(['user:id,name', 'shift.terminal:id,code,name'])
                ->whereBetween('spent_at', [$from, $to])
                ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
                ->orderBy('spent_at')
                ->get();

            $rows = $expenses->map(fn (Expense $e) => [
                $e->spent_at?->format('d/m/Y H:i') ?? '-',
                $e->shift?->terminal?->code ?? 'Utama',
                $e->category,
                $e->note,
                $e->from_cash_drawer ? 'Ya' : 'Tidak',
                $e->amount,
                $e->user?->name ?? '-',
            ])->all();

            $catRows = $expenses->groupBy('category')->map(fn ($grp, $cat) => [
                $cat,
                $grp->count(),
                (int) $grp->sum('amount'),
            ])->values()->all();

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Rincian Pengeluaran',
                    'title' => "{$storeName} — LAPORAN PENGELUARAN OPERASIONAL",
                    'subtitle' => $subtitle,
                    'headers' => ['Tanggal', 'Terminal', 'Kategori', 'Catatan', 'Dari Laci Kas', 'Nominal', 'User'],
                    'types' => ['center', 'center', 'text', 'text', 'center', 'currency', 'text'],
                    'rows' => $rows,
                    'sum_columns' => [5],
                    'total_label' => 'TOTAL PENGELUARAN',
                ],
                [
                    'name' => 'Per Kategori',
                    'title' => "{$storeName} — PENGELUARAN PER KATEGORI",
                    'subtitle' => $subtitle,
                    'headers' => ['Kategori', 'Jumlah Transaksi', 'Total Nominal'],
                    'types' => ['text', 'int', 'currency'],
                    'rows' => $catRows,
                    'sum_columns' => [1, 2],
                    'total_label' => 'TOTAL',
                ],
            ]);

            return response()->download($path, "laporan_pengeluaran_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'receivables') {
            $rec = $this->computeReceivables();
            $rows = array_map(fn ($r) => [
                $r['sale_number'],
                $r['customer_name'],
                $r['amount'],
                $r['paid_amount'],
                $r['remaining'],
                $r['due_date'] ?? '-',
                $r['is_overdue'] ? 'Jatuh Tempo' : 'Aktif',
            ], $rec['data']);

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Piutang Pelanggan',
                    'title' => "{$storeName} — LAPORAN PIUTANG BELUM LUNAS",
                    'subtitle' => 'Dicetak: '.now()->format('d/m/Y H:i').'  ·  Total Nota: '.$rec['summary']['unpaid_count'],
                    'headers' => ['No Nota', 'Pelanggan', 'Total Piutang', 'Sudah Dibayar', 'Sisa Piutang', 'Jatuh Tempo', 'Status'],
                    'types' => ['barcode', 'text', 'currency', 'currency', 'currency', 'center', 'status'],
                    'rows' => $rows,
                    'sum_columns' => [2, 3, 4],
                    'total_label' => 'TOTAL PIUTANG',
                ],
            ]);

            return response()->download($path, 'laporan_piutang_'.now()->format('Ymd').'.xlsx')->deleteFileAfterSend(true);
        }

        if ($type === 'shifts') {
            $shifts = Shift::query()
                ->with(['user:id,name', 'terminal:id,code,name'])
                ->whereBetween('opened_at', [$from, $to])
                ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
                ->orderBy('opened_at')
                ->get();

            $rows = $shifts->map(function (Shift $s) {
                $status = ! $s->closed_at
                    ? 'Aktif'
                    : ((int) $s->cash_difference === 0 ? 'Cocok' : 'Selisih');

                return [
                    $s->id,
                    $s->terminal ? "{$s->terminal->code} · {$s->terminal->name}" : 'Utama',
                    $s->user?->name ?? '-',
                    $s->opened_at?->format('d/m/Y H:i') ?? '-',
                    $s->closed_at?->format('d/m/Y H:i') ?? 'Aktif',
                    $s->opening_cash,
                    $s->expected_cash ?? 0,
                    $s->closing_cash ?? 0,
                    $s->cash_difference ?? 0,
                    $status,
                    $s->note ?? '-',
                ];
            })->all();

            $path = $this->excelService->writeStyledWorkbook([
                [
                    'name' => 'Rekap Shift',
                    'title' => "{$storeName} — REKAP & AUDIT SHIFT KASIR",
                    'subtitle' => $subtitle,
                    'headers' => ['ID', 'Terminal', 'Kasir', 'Waktu Buka', 'Waktu Tutup', 'Modal Awal', 'Ekspektasi Kas', 'Fisik Laci', 'Selisih Kas', 'Status', 'Catatan'],
                    'types' => ['int', 'center', 'text', 'center', 'center', 'currency', 'currency', 'currency', 'currency', 'status', 'text'],
                    'rows' => $rows,
                    'sum_columns' => [5, 6, 7, 8],
                    'total_label' => 'TOTAL',
                ],
            ]);

            return response()->download($path, "laporan_shift_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        return response()->json(['message' => 'Tipe ekspor laporan tidak didukung.'], 422);
    }

    /**
     * @return array<string, mixed>
     */
    private function computeProfitLoss(Request $request): array
    {
        [$from, $to] = $this->dateRange($request);
        $terminalId = $request->query('terminal_id');

        $sales = Sale::query()
            ->with(['items.returnItems'])
            ->whereBetween('completed_at', [$from, $to])
            ->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID])
            ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
            ->get();

        $revenue = 0;
        $cogs = 0;
        $returnedRevenue = 0;
        $returnedCogs = 0;

        foreach ($sales as $sale) {
            $revenue += $sale->total;
            foreach ($sale->items as $item) {
                $cogs += $item->cost_price * ($item->qty * $item->qty_per_unit);
                foreach ($item->returnItems as $ri) {
                    $returnedRevenue += $ri->refund_amount;
                    if ($ri->restock) {
                        $returnedCogs += $item->cost_price * ($ri->qty * $ri->qty_per_unit);
                    }
                }
            }
        }

        $expenses = (int) Expense::query()
            ->whereBetween('spent_at', [$from, $to])
            ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
            ->sum('amount');

        $netRevenue = $revenue - $returnedRevenue;
        $netCogs = $cogs - $returnedCogs;
        $grossProfit = $netRevenue - $netCogs;
        $netProfit = $grossProfit - $expenses;

        $grossMarginPct = $netRevenue > 0 ? round(($grossProfit / $netRevenue) * 100, 1) : 0.0;
        $netMarginPct = $netRevenue > 0 ? round(($netProfit / $netRevenue) * 100, 1) : 0.0;

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'revenue' => $revenue,
            'returns_deduction' => $returnedRevenue,
            'net_revenue' => $netRevenue,
            'cogs' => $netCogs,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $grossMarginPct,
            'expenses' => $expenses,
            'net_profit' => $netProfit,
            'net_margin_pct' => $netMarginPct,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function computeTopProducts(Request $request): array
    {
        [$from, $to] = $this->dateRange($request);
        $terminalId = $request->query('terminal_id');

        $items = SaleItem::query()
            ->with('product:id,barcode,name')
            ->whereHas('sale', function ($q) use ($from, $to, $terminalId) {
                $q->whereBetween('completed_at', [$from, $to])
                    ->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID]);
                if ($terminalId) {
                    $q->where('terminal_id', $terminalId);
                }
            })
            ->get();

        $grouped = [];
        foreach ($items as $item) {
            $pid = $item->product_id;
            if (! isset($grouped[$pid])) {
                $grouped[$pid] = [
                    'product_id' => $pid,
                    'barcode' => $item->product?->barcode ?? '-',
                    'name' => $item->product?->name ?? 'Produk',
                    'base_qty_sold' => 0,
                    'revenue' => 0,
                    'profit' => 0,
                ];
            }
            $baseQty = $item->qty * $item->qty_per_unit;
            $itemCost = $item->cost_price * $baseQty;
            $grouped[$pid]['base_qty_sold'] += $baseQty;
            $grouped[$pid]['revenue'] += $item->subtotal;
            $grouped[$pid]['profit'] += ($item->subtotal - $itemCost);
        }

        usort($grouped, fn ($a, $b) => $b['base_qty_sold'] <=> $a['base_qty_sold']);

        return array_values($grouped);
    }

    /**
     * @return array<string, mixed>
     */
    private function computeReceivables(): array
    {
        $payments = SalePayment::query()
            ->with(['sale.customer', 'paymentMethod'])
            ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'credit'))
            ->whereHas('sale', fn ($q) => $q->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID]))
            ->whereNull('settled_at')
            ->orderBy('due_date')
            ->get();

        $totalOutstanding = 0;
        $overdueTotal = 0;

        $list = $payments->map(function (SalePayment $p) use (&$totalOutstanding, &$overdueTotal) {
            $remaining = max(0, $p->amount - $p->paid_amount);
            $overdue = $p->due_date !== null && $p->due_date->isPast();
            $totalOutstanding += $remaining;
            if ($overdue) {
                $overdueTotal += $remaining;
            }

            return [
                'sale_payment_id' => $p->id,
                'sale_number' => $p->sale?->number,
                'customer_id' => $p->sale?->customer_id,
                'customer_name' => $p->sale?->customer?->name ?? '-',
                'amount' => $p->amount,
                'paid_amount' => $p->paid_amount,
                'remaining' => $remaining,
                'due_date' => $p->due_date?->toDateString(),
                'is_overdue' => $overdue,
            ];
        })->values()->all();

        return [
            'summary' => [
                'unpaid_count' => count($list),
                'total_outstanding' => $totalOutstanding,
                'overdue_total' => $overdueTotal,
            ],
            'data' => $list,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function dateRange(Request $request): array
    {
        $from = $request->query('from')
            ? Carbon::parse((string) $request->query('from'))->startOfDay()
            : now()->startOfMonth();

        $to = $request->query('to')
            ? Carbon::parse((string) $request->query('to'))->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }
}
