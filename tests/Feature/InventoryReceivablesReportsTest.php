<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ExcelService;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryReceivablesReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_opname_receivables_expenses_reports_and_excel_import(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_rep']);
        $owner->syncRoles(['Owner']);
        Sanctum::actingAs($owner);

        $cat = Category::create(['name' => 'Sembako']);
        $supplier = Supplier::create(['name' => 'PT Sumber Makmur', 'phone' => '021-5551234']);
        $customer = Customer::create(['name' => 'Warung Bu Siti', 'phone' => '08123456', 'credit_limit' => 200000]);

        $product = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8991002101124',
            'name' => 'Minyak Goreng 1L',
            'cost_price' => 15000,
            'stock' => 10,
            'min_stock' => 5,
        ]);
        $unit = $product->units()->create(['name' => 'pouch', 'qty_per_unit' => 1, 'sell_price' => 20000, 'is_default' => true]);

        // 1. Purchase 2 dus (isi 12 = 24 pouch) @ 192.000/dus -> unit cost = 16.000, stock 10 + 24 = 34
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'invoice_number' => 'INV-99',
            'items' => [[
                'product_id' => $product->id,
                'unit_name' => 'dus',
                'qty' => 2,
                'qty_per_unit' => 12,
                'cost' => 192000,
            ]],
        ])->assertCreated()->assertJsonPath('data.total', 384000);

        $product->refresh();
        $this->assertSame(34, $product->stock);
        $this->assertSame(16000, $product->cost_price);

        // 2. Stock opname per category (actual stock 30 -> diff -4)
        $this->postJson('/api/v1/stock/opnames', [
            'category_id' => $cat->id,
            'note' => 'Opname bulanan',
            'items' => [['product_id' => $product->id, 'actual_stock' => 30]],
        ])->assertCreated();
        $this->assertSame(30, $product->fresh()->stock);

        // 3. Credit sale (Piutang) & credit limit enforcement
        $credit = PaymentMethod::where('type', 'credit')->firstOrFail();
        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();

        $this->postJson('/api/v1/shifts/open', ['opening_cash' => 100000])->assertCreated();

        // Exceeds credit limit (15 * 20.000 = 300.000 > 200.000) -> rejected
        $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'qty' => 15]],
            'payments' => [['payment_method_id' => $credit->id, 'amount' => 300000]],
        ])->assertStatus(422);

        // Within credit limit (5 * 20.000 = 100.000 <= 200.000) -> succeeds
        $creditSale = $this->postJson('/api/v1/sales', [
            'customer_id' => $customer->id,
            'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'qty' => 5]],
            'payments' => [['payment_method_id' => $credit->id, 'amount' => 100000, 'due_date' => now()->addDays(7)->toDateString()]],
        ])->assertCreated();

        $salePaymentId = $creditSale->json('data.payments.0.id');
        $this->assertSame(100000, $customer->outstandingDebt());

        // Settle receivable in full
        $this->postJson("/api/v1/receivables/{$salePaymentId}/pay", [
            'payment_method_id' => $cash->id,
            'amount' => 100000,
            'note' => 'Pelunasan tunai',
        ])->assertCreated();
        $this->assertSame(0, $customer->outstandingDebt());

        // 4. Record expense Rp 15.000
        $this->postJson('/api/v1/expenses', [
            'amount' => 15000,
            'category' => 'Listrik',
            'note' => 'Token listrik',
        ])->assertCreated();

        // 5. Verify Profit & Loss report:
        // Revenue: 100.000, COGS: 5 * 16.000 = 80.000, Gross Profit: 20.000, Expense: 15.000, Net Profit: 5.000
        $pl = $this->getJson('/api/v1/reports/profit-loss')->assertOk();
        $this->assertSame(100000, $pl->json('net_revenue'));
        $this->assertSame(80000, $pl->json('cogs'));
        $this->assertSame(20000, $pl->json('gross_profit'));
        $this->assertSame(15000, $pl->json('expenses'));
        $this->assertSame(5000, $pl->json('net_profit'));

        $this->getJson('/api/v1/reports/top-products')->assertOk()->assertJsonPath('data.0.base_qty_sold', 5);
        $this->getJson('/api/v1/reports/stock')->assertOk()->assertJsonPath('summary.total_products', 1);
        $this->getJson('/api/v1/reports/sales')->assertOk()->assertJsonPath('summary.net_sales', 100000);
        $this->getJson('/api/v1/reports/export/sales')->assertOk();

        // 6. Excel import with mixed valid and invalid rows
        $excelPath = app(ExcelService::class)->writeSpreadsheetToTempFile(
            'Import',
            ['barcode', 'name', 'category', 'cost_price', 'unit_name', 'qty_per_unit', 'sell_price', 'stock', 'min_stock'],
            [
                ['899555000001', 'Beras 5kg', 'Sembako', 65000, 'sak', 1, 75000, 12, 3],
                ['8991002101124', 'Duplikat Minyak', 'Sembako', 15000, 'pcs', 1, 20000, 5, 1], // duplicate in DB
                ['', 'Tanpa Barcode', 'Sembako', 1000, 'pcs', 1, 2000, 1, 1], // missing barcode
            ]
        );

        $upload = new UploadedFile($excelPath, 'import.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $imp = $this->post('/api/v1/products/import', ['file' => $upload])->assertOk();
        $this->assertSame(1, $imp->json('result.imported'));
        $this->assertSame(2, $imp->json('result.failed_count'));
        @unlink($excelPath);
    }
}
