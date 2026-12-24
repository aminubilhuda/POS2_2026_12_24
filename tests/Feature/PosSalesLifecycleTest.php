<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosSalesLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_shift_sell_split_payment_receipt_return_void_and_close_shift_reconciliation(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_app', 'password' => 'ownerpass']);
        $owner->syncRoles(['Owner']);

        $kasir = User::factory()->create(['username' => 'kasir_pos', 'password' => 'kasirpass']);
        $kasir->syncRoles(['Kasir']);

        $cat = Category::create(['name' => 'Minuman']);
        $product = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8992761131012',
            'name' => 'Teh Botol 450ml',
            'cost_price' => 4000,
            'stock' => 100,
            'min_stock' => 10,
        ]);
        $pcs = $product->units()->create(['name' => 'pcs', 'qty_per_unit' => 1, 'sell_price' => 6000, 'is_default' => true]);
        $dus = $product->units()->create(['name' => 'dus', 'barcode' => '8992761131099', 'qty_per_unit' => 24, 'sell_price' => 130000, 'is_default' => false]);

        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();
        $qris = PaymentMethod::where('type', 'qris')->firstOrFail();

        Sanctum::actingAs($kasir);

        // Scan by unit barcode works
        $this->getJson('/api/v1/products/scan/8992761131099')
            ->assertOk()
            ->assertJsonPath('matched_unit_id', $dus->id);

        // Cannot sell before opening shift
        $this->postJson('/api/v1/sales', [
            'items' => [['product_id' => $product->id, 'product_unit_id' => $pcs->id, 'qty' => 2]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 12000]],
        ])->assertStatus(422);

        // 1. Open shift with Rp 500.000
        $this->postJson('/api/v1/shifts/open', ['opening_cash' => 500000])->assertCreated();

        // 2. Hold transaction (must NOT deduct stock)
        $held = $this->postJson('/api/v1/sales/hold', [
            'items' => [['product_id' => $product->id, 'product_unit_id' => $pcs->id, 'qty' => 5]],
            'note' => 'Tunggu pelanggan',
        ])->assertCreated();
        $this->assertSame(100, $product->fresh()->stock);

        // 3. Complete sale (resume held sale): 1 dus (24 pcs = 130.000) + 2 pcs (12.000) = 142.000, discount 2.000 -> total 140.000
        // Split payment: QRIS 100.000 + Tunai 50.000 (kembalian 10.000, net cash masuk = 40.000)
        $saleRes = $this->postJson('/api/v1/sales', [
            'held_sale_id' => $held->json('data.id'),
            'discount' => 2000,
            'tax_enabled' => false,
            'items' => [
                ['product_id' => $product->id, 'product_unit_id' => $dus->id, 'qty' => 1],
                ['product_id' => $product->id, 'product_unit_id' => $pcs->id, 'qty' => 2],
            ],
            'payments' => [
                ['payment_method_id' => $qris->id, 'amount' => 100000, 'reference' => 'QRIS-001'],
                ['payment_method_id' => $cash->id, 'amount' => 50000],
            ],
        ])->assertCreated();

        $saleId = $saleRes->json('data.id');
        $this->assertSame(140000, $saleRes->json('data.total'));
        $this->assertSame(10000, $saleRes->json('data.change_amount'));
        $this->assertNotEmpty($saleRes->json('receipt.escpos_base64'));
        $this->assertStringContainsString('Teh Botol 450ml', $saleRes->json('receipt.text'));

        // Stock deducted: 100 - 24 - 2 = 74
        $this->assertSame(74, $product->fresh()->stock);
        // Held sale cleaned up
        $this->assertDatabaseMissing('sales', ['id' => $held->json('data.id')]);

        // 4. Partial return: Kasir without approval gets 403
        $pcsSaleItemId = collect($saleRes->json('data.items'))->firstWhere('unit_name', 'pcs')['id'];
        $this->postJson("/api/v1/sales/{$saleId}/return", [
            'reason' => 'Kemasan penyok',
            'items' => [['sale_item_id' => $pcsSaleItemId, 'qty' => 1, 'restock' => true]],
        ])->assertStatus(403);

        // Partial return with Owner supervisor approval succeeds!
        // Proportional refund after Rp 2.000 order discount (6000 * 140000 / 142000 = Rp 5.915)
        $retRes = $this->postJson("/api/v1/sales/{$saleId}/return", [
            'reason' => 'Salah ambil varian',
            'refund_method' => 'cash',
            'approver_username' => 'owner_app',
            'approver_password' => 'ownerpass',
            'items' => [['sale_item_id' => $pcsSaleItemId, 'qty' => 1, 'restock' => true]],
        ])->assertOk();

        $this->assertSame(5915, $retRes->json('data.refund_amount'));
        // Stock restored: 74 + 1 = 75
        $this->assertSame(75, $product->fresh()->stock);
        // Original sale not deleted, status updated to partial_return
        $this->assertSame(Sale::STATUS_PARTIAL_RETURN, Sale::find($saleId)->status);

        // 5. Make another cash sale of Rp 12.000 (2 pcs) then VOID it with Owner approval
        $sale2 = $this->postJson('/api/v1/sales', [
            'items' => [['product_id' => $product->id, 'product_unit_id' => $pcs->id, 'qty' => 2]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 20000]],
        ])->assertCreated();
        $this->assertSame(73, $product->fresh()->stock);

        $this->postJson('/api/v1/sales/'.$sale2->json('data.id').'/void', [
            'reason' => 'Pembeli batal',
            'refund_method' => 'cash',
            'restock' => true,
            'approver_username' => 'owner_app',
            'approver_password' => 'ownerpass',
        ])->assertOk();
        // Stock back to 75
        $this->assertSame(75, $product->fresh()->stock);
        $this->assertSame(Sale::STATUS_VOID, Sale::find($sale2->json('data.id'))->status);

        // 6. Close shift & verify cash drawer reconciliation:
        // Opening: 500.000
        // Sale 1 net cash: +40.000
        // Sale 1 partial cash return (proportional): -5.915
        // Sale 2 net cash (+12.000) & Sale 2 void cash refund (-12.000): net 0
        // Expected cash = 500.000 + 40.000 - 5.915 = 534.085
        $closeRes = $this->postJson('/api/v1/shifts/close', [
            'closing_cash' => 534085,
            'note' => 'Tutup shift sore',
        ])->assertOk();

        $this->assertSame(534085, $closeRes->json('summary.expected_cash'));
        $this->assertSame(0, $closeRes->json('shift.cash_difference'));
    }
}
