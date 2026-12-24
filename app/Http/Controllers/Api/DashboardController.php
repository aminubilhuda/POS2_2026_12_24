<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Setting;
use App\Services\LicenseService;
use App\Services\ShiftService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly ShiftService $shiftService,
        private readonly LicenseService $licenseService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();

        $salesQuery = Sale::query()
            ->whereBetween('completed_at', [$todayStart, $todayEnd])
            ->whereNotIn('status', [Sale::STATUS_HELD, Sale::STATUS_VOID]);

        // Kasir only sees their own sales figures on dashboard
        if (! $user->can('report.view') && ! $user->can('sale.refund')) {
            $salesQuery->where('user_id', $user->id);
        }

        $todaySalesTotal = (int) (clone $salesQuery)->sum('total');
        $todaySalesCount = (int) (clone $salesQuery)->count();

        $lowStockCount = Product::query()
            ->where('is_active', true)
            ->whereColumn('stock', '<=', 'min_stock')
            ->count();

        $lowStockItems = Product::query()
            ->with(['category:id,name', 'units'])
            ->where('is_active', true)
            ->whereColumn('stock', '<=', 'min_stock')
            ->orderBy('stock')
            ->limit(10)
            ->get();

        $todayExpenses = (int) Expense::query()
            ->whereBetween('spent_at', [$todayStart, $todayEnd])
            ->sum('amount');

        $backupLastAt = Setting::getValue('backup_last_at', '');
        $backupWarning = true;
        if ($backupLastAt) {
            $backupWarning = Carbon::parse($backupLastAt)->lt(now()->subHours(24));
        }

        $currentShift = $this->shiftService->currentShift($user);

        return response()->json([
            'store' => [
                'name' => Setting::getValue('store_name', 'TokoKu'),
                'address' => Setting::getValue('store_address', ''),
                'phone' => Setting::getValue('store_phone', ''),
            ],
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'roles' => $user->getRoleNames()->values(),
                'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            ],
            'backup' => [
                'last_backup_at' => $backupLastAt ?: null,
                'warning' => $backupWarning,
                'message' => $backupWarning
                    ? 'Belum ada backup dalam 24 jam terakhir. Segera lakukan backup ke flashdisk atau drive lain.'
                    : 'Backup terbaru aman.',
            ],
            'license' => $this->licenseService->status(),
            'current_shift' => $currentShift,
            'today' => [
                'sales_total' => $todaySalesTotal,
                'transactions_count' => $todaySalesCount,
                'low_stock_count' => $lowStockCount,
                'expenses_total' => $todayExpenses,
            ],
            'low_stock_products' => $lowStockItems,
        ]);
    }
}
