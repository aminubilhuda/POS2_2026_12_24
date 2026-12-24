<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\LicenseController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\TerminalController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Public (Local-only via api middleware group)
    Route::get('setup/status', [SetupController::class, 'status']);
    Route::post('setup/initialize', [SetupController::class, 'initialize']);

    Route::get('license/status', [LicenseController::class, 'status']);
    Route::post('license/activate', [LicenseController::class, 'activate']);

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    // Authenticated routes (enforce active account on every request)
    Route::middleware(['auth:sanctum', 'user.active'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/users-quick', [AuthController::class, 'quickUsers']);

        // License transfer requires setting.manage even if license expired
        Route::post('license/transfer', [LicenseController::class, 'transfer'])
            ->middleware('permission:setting.manage');

        // Core POS routes require active demo or valid Ed25519 license
        Route::middleware('license.active')->group(function () {
            Route::get('dashboard', [DashboardController::class, 'index']);

            // Shared read endpoints needed by POS screen
            Route::get('pos/config', [SettingController::class, 'posConfig']);
            Route::get('pos/sync', [TerminalController::class, 'sync']);
            Route::get('terminals', [TerminalController::class, 'index']);
            Route::get('categories', [CategoryController::class, 'index']);
            Route::get('products', [ProductController::class, 'index']);
            Route::get('products/scan/{barcode}', [ProductController::class, 'scan']);
            Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product');
            Route::get('payment-methods', [PaymentMethodController::class, 'index']);

            // Product & Category management (product.manage)
            Route::middleware('permission:product.manage')->group(function () {
                Route::post('categories', [CategoryController::class, 'store']);
                Route::put('categories/{category}', [CategoryController::class, 'update']);
                Route::delete('categories/{category}', [CategoryController::class, 'destroy']);

                Route::post('products', [ProductController::class, 'store']);
                Route::put('products/{product}', [ProductController::class, 'update']);
                Route::delete('products/{product}', [ProductController::class, 'destroy']);
                Route::post('products/import', [ProductController::class, 'import']);
                Route::get('products/import-template', [ProductController::class, 'importTemplate']);
                Route::get('products/export', [ProductController::class, 'export']);
            });

            // Customers & Receivables (customer.manage)
            Route::middleware('permission:customer.manage')->group(function () {
                Route::get('customers', [CustomerController::class, 'index']);
                Route::post('customers', [CustomerController::class, 'store']);
                Route::put('customers/{customer}', [CustomerController::class, 'update']);
                Route::delete('customers/{customer}', [CustomerController::class, 'destroy']);
                Route::get('receivables', [CustomerController::class, 'receivables']);
                Route::post('receivables/{salePayment}/pay', [CustomerController::class, 'payReceivable']);
            });

            // Suppliers (supplier.manage)
            Route::middleware('permission:supplier.manage')->group(function () {
                Route::get('suppliers', [SupplierController::class, 'index']);
                Route::post('suppliers', [SupplierController::class, 'store']);
                Route::put('suppliers/{supplier}', [SupplierController::class, 'update']);
                Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy']);
            });

            // Shifts & POS Transactions (sale.create)
            Route::middleware('permission:sale.create')->group(function () {
                Route::get('shifts', [ShiftController::class, 'index']);
                Route::get('shifts/current', [ShiftController::class, 'current']);
                Route::post('shifts/open', [ShiftController::class, 'open']);
                Route::post('shifts/close', [ShiftController::class, 'close']);
                Route::post('shifts/{shift}/print', [ShiftController::class, 'printReport']);

                Route::post('sales', [SaleController::class, 'store']);
                Route::post('sales/hold', [SaleController::class, 'hold']);
                Route::get('sales/held', [SaleController::class, 'heldList']);
                Route::delete('sales/{sale}/held', [SaleController::class, 'deleteHeld']);

                Route::post('printer/open-drawer', [SaleController::class, 'openDrawer']);
            });

            // Sales history & Receipt (sale.view - Kasir scoped to own sales in controller)
            Route::middleware('permission:sale.view')->group(function () {
                Route::get('sales', [SaleController::class, 'index']);
                Route::get('sales/{sale}', [SaleController::class, 'show'])->whereNumber('sale');
                Route::get('sales/{sale}/receipt', [SaleController::class, 'receipt']);
                Route::post('sales/{sale}/print', [SaleController::class, 'printReceipt']);

                // Void/Return checks `sale.refund` OR supervisor Owner/Admin approval inside controller
                Route::post('sales/{sale}/void', [SaleController::class, 'void']);
                Route::post('sales/{sale}/return', [SaleController::class, 'returnItems']);
            });

            // Inventory: Stock, Opname, Purchases (stock.manage)
            Route::middleware('permission:stock.manage')->group(function () {
                Route::get('stock/movements', [InventoryController::class, 'movements']);
                Route::post('stock/adjust', [InventoryController::class, 'adjust']);
                Route::get('stock/opnames', [InventoryController::class, 'opnames']);
                Route::post('stock/opnames', [InventoryController::class, 'storeOpname']);
                Route::get('purchases', [InventoryController::class, 'purchases']);
                Route::get('purchases/{purchase}', [InventoryController::class, 'showPurchase']);
                Route::post('purchases', [InventoryController::class, 'storePurchase']);
            });

            // Expenses (expense.manage)
            Route::middleware('permission:expense.manage')->group(function () {
                Route::get('expenses', [ExpenseController::class, 'index']);
                Route::post('expenses', [ExpenseController::class, 'store']);
                Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy']);
            });

            // Reports (report.view)
            Route::middleware('permission:report.view')->group(function () {
                Route::get('reports/sales', [ReportController::class, 'sales']);
                Route::get('reports/profit-loss', [ReportController::class, 'profitLoss']);
                Route::get('reports/top-products', [ReportController::class, 'topProducts']);
                Route::get('reports/stock', [ReportController::class, 'stock']);
                Route::get('reports/expenses', [ReportController::class, 'expenses']);
                Route::get('reports/receivables', [ReportController::class, 'receivables']);
                Route::get('reports/shifts', [ReportController::class, 'shifts']);
                Route::get('reports/export/{type}', [ReportController::class, 'export']);
            });

            // Users, Settings, Payment Methods, Backups (setting.manage)
            Route::middleware('permission:setting.manage')->group(function () {
                Route::get('users', [UserController::class, 'index']);
                Route::post('users', [UserController::class, 'store']);
                Route::put('users/{user}', [UserController::class, 'update']);

                Route::post('terminals', [TerminalController::class, 'store']);
                Route::put('terminals/{terminal}', [TerminalController::class, 'update']);
                Route::delete('terminals/{terminal}', [TerminalController::class, 'destroy']);

                Route::post('payment-methods', [PaymentMethodController::class, 'store']);
                Route::put('payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update']);

                Route::get('settings', [SettingController::class, 'index']);
                Route::put('settings', [SettingController::class, 'update']);
                Route::post('settings/logo', [SettingController::class, 'uploadLogo']);
                Route::get('printer/list', [SettingController::class, 'printers']);

                Route::get('backups', [SettingController::class, 'backups']);
                Route::post('backups', [SettingController::class, 'createBackup']);
                Route::post('backups/restore', [SettingController::class, 'restoreBackup']);
            });
        });
    });
});
