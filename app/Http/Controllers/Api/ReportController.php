<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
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

        return response()->json([
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'summary' => [
                'transactions_count' => $sales->count(),
                'gross_sales' => (int) $sales->sum('subtotal'),
                'total_discount' => (int) $sales->sum('discount'),
                'total_tax' => (int) $sales->sum('tax'),
                'net_sales' => (int) $sales->sum('total'),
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
            'by_category' => $byCategory,
            'data' => $rows,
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

        if ($type === 'sales') {
            $sales = Sale::query()
                ->with(['user:id,name', 'customer:id,name', 'terminal:id,code,name'])
                ->whereBetween('completed_at', [$from, $to])
                ->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID])
                ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
                ->orderBy('completed_at')
                ->get();

            $headers = ['No Nota', 'Terminal', 'Tanggal', 'Kasir', 'Pelanggan', 'Subtotal', 'Diskon', 'PPN', 'Pembulatan', 'Total', 'Status'];
            $rows = $sales->map(fn (Sale $s) => [
                $s->number,
                $s->terminal ? "{$s->terminal->code} - {$s->terminal->name}" : 'Utama',
                $s->completed_at?->format('Y-m-d H:i'),
                $s->user?->name ?? '-',
                $s->customer?->name ?? 'Umum',
                $s->subtotal,
                $s->discount,
                $s->tax,
                $s->rounding,
                $s->total,
                $s->status,
            ])->all();

            $path = $this->excelService->writeSpreadsheetToTempFile('Laporan Penjualan', $headers, $rows);

            return response()->download($path, "laporan_penjualan_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'profit-loss') {
            $pl = $this->computeProfitLoss($request);
            $headers = ['Komponen', 'Nominal (Rp)'];
            $rows = [
                ['Periode', "{$pl['period']['from']} s/d {$pl['period']['to']}"],
                ['Omzet Penjualan', $pl['revenue']],
                ['Potongan Retur', -$pl['returns_deduction']],
                ['Pendapatan Bersih', $pl['net_revenue']],
                ['HPP (Harga Pokok Penjualan)', -$pl['cogs']],
                ['Laba Kotor', $pl['gross_profit']],
                ['Pengeluaran Operasional', -$pl['expenses']],
                ['LABA BERSIH', $pl['net_profit']],
            ];

            $path = $this->excelService->writeSpreadsheetToTempFile('Laba Rugi', $headers, $rows);

            return response()->download($path, "laporan_laba_rugi_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'top-products') {
            $items = $this->computeTopProducts($request);
            $headers = ['Barcode', 'Nama Produk', 'Terjual (Satuan Dasar)', 'Omzet (Rp)', 'Laba Kotor (Rp)'];
            $rows = array_map(fn ($p) => [
                $p['barcode'],
                $p['name'],
                $p['base_qty_sold'],
                $p['revenue'],
                $p['profit'],
            ], $items);

            $path = $this->excelService->writeSpreadsheetToTempFile('Produk Terlaris', $headers, $rows);

            return response()->download($path, "laporan_produk_terlaris_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'stock') {
            $products = Product::query()->with('category:id,name')->where('is_active', true)->orderBy('name')->get();
            $headers = ['Barcode', 'Nama Produk', 'Kategori', 'Harga Beli', 'Stok', 'Stok Minimum', 'Nilai Stok'];
            $rows = $products->map(fn (Product $p) => [
                $p->barcode,
                $p->name,
                $p->category?->name ?? '-',
                $p->cost_price,
                $p->stock,
                $p->min_stock,
                max(0, $p->stock) * $p->cost_price,
            ])->all();

            $path = $this->excelService->writeSpreadsheetToTempFile('Laporan Stok', $headers, $rows);

            return response()->download($path, 'laporan_stok_'.now()->format('Ymd').'.xlsx')->deleteFileAfterSend(true);
        }

        if ($type === 'expenses') {
            $expenses = Expense::query()
                ->with(['user:id,name', 'shift.terminal:id,code,name'])
                ->whereBetween('spent_at', [$from, $to])
                ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
                ->orderBy('spent_at')
                ->get();

            $headers = ['Tanggal', 'Terminal', 'Kategori', 'Nominal', 'Dari Laci Kas', 'Catatan', 'User'];
            $rows = $expenses->map(fn (Expense $e) => [
                $e->spent_at?->format('Y-m-d H:i'),
                $e->shift?->terminal?->code ?? 'Utama',
                $e->category,
                $e->amount,
                $e->from_cash_drawer ? 'Ya' : 'Tidak',
                $e->note,
                $e->user?->name ?? '-',
            ])->all();

            $path = $this->excelService->writeSpreadsheetToTempFile('Laporan Pengeluaran', $headers, $rows);

            return response()->download($path, "laporan_pengeluaran_{$from->format('Ymd')}_{$to->format('Ymd')}.xlsx")->deleteFileAfterSend(true);
        }

        if ($type === 'receivables') {
            $rec = $this->computeReceivables();
            $headers = ['No Nota', 'Pelanggan', 'Total Piutang', 'Terbayar', 'Sisa', 'Jatuh Tempo', 'Status'];
            $rows = array_map(fn ($r) => [
                $r['sale_number'],
                $r['customer_name'],
                $r['amount'],
                $r['paid_amount'],
                $r['remaining'],
                $r['due_date'] ?? '-',
                $r['is_overdue'] ? 'Jatuh Tempo' : 'Aktif',
            ], $rec['data']);

            $path = $this->excelService->writeSpreadsheetToTempFile('Laporan Piutang', $headers, $rows);

            return response()->download($path, 'laporan_piutang_'.now()->format('Ymd').'.xlsx')->deleteFileAfterSend(true);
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

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'revenue' => $revenue,
            'returns_deduction' => $returnedRevenue,
            'net_revenue' => $netRevenue,
            'cogs' => $netCogs,
            'gross_profit' => $grossProfit,
            'expenses' => $expenses,
            'net_profit' => $netProfit,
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
