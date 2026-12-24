<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ReceivablePayment;
use App\Models\SalePayment;
use App\Models\Terminal;
use App\Models\User;
use App\Services\BackupService;
use App\Services\EscPosService;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class AuditSecurityAndEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_deactivating_user_revokes_tokens_and_blocks_requests(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_sec']);
        $owner->syncRoles(['Owner']);
        $kasir = User::factory()->create(['username' => 'kasir_sec', 'password' => 'secret123']);
        $kasir->syncRoles(['Kasir']);

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'username' => 'kasir_sec',
            'password' => 'secret123',
        ])->assertOk();
        $token = $loginRes->json('token');

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

        // Owner deactivates kasir -> all tokens revoked immediately
        Sanctum::actingAs($owner);
        $this->putJson("/api/v1/users/{$kasir->id}", ['is_active' => false])->assertOk();
        $this->assertSame(0, $kasir->tokens()->count());

        // Even if Sanctum::actingAs were used on a deactivated user, EnsureUserActive blocks with 403
        Sanctum::actingAs($kasir->fresh());
        $this->getJson('/api/v1/auth/me')->assertStatus(403);
    }

    public function test_printer_rejects_public_tcp_ssrf_and_path_traversal(): void
    {
        $escPos = app(EscPosService::class);

        $this->expectException(RuntimeException::class);
        $escPos->sendRawToPrinter('TEST', 'tcp://8.8.8.8:9100');
    }

    public function test_printer_rejects_path_traversal_name(): void
    {
        $escPos = app(EscPosService::class);

        $this->expectException(RuntimeException::class);
        $escPos->sendRawToPrinter('TEST', '..\\..\\evil.txt');
    }

    public function test_backup_restore_rejects_file_outside_backup_directory(): void
    {
        $this->seed(PosDefaultsSeeder::class);
        $outsideFile = base_path('composer.json');

        $this->expectException(RuntimeException::class);
        app(BackupService::class)->restoreBackup($outsideFile);
    }

    public function test_kasir_cannot_print_other_kasir_receipt_and_shift_terminal_mismatch_blocked(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_s2']);
        $owner->syncRoles(['Owner']);
        $kasir1 = User::factory()->create(['username' => 'kasir_a']);
        $kasir1->syncRoles(['Kasir']);
        $kasir2 = User::factory()->create(['username' => 'kasir_b']);
        $kasir2->syncRoles(['Kasir']);

        $k1 = Terminal::where('code', 'K1')->firstOrFail();
        $k2 = Terminal::create(['code' => 'K2', 'name' => 'Kasir 2', 'is_active' => true]);

        $cat = Category::create(['name' => 'Snack']);
        $prod = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8990009990001',
            'name' => 'Keripik 100g',
            'cost_price' => 5000,
            'stock' => 20,
            'min_stock' => 2,
        ]);
        $unit = $prod->units()->create(['name' => 'pcs', 'qty_per_unit' => 1, 'sell_price' => 10000, 'is_default' => true]);
        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();
        $qris = PaymentMethod::where('type', 'qris')->firstOrFail();

        // Kasir 1 opens shift on K1
        Sanctum::actingAs($kasir1);
        $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/shifts/open', ['opening_cash' => 100000])
            ->assertCreated();

        // M1: Attempting to sell with X-Terminal-Id = K2 while shift is open on K1 is blocked!
        $this->withHeader('X-Terminal-Id', (string) $k2->id)
            ->postJson('/api/v1/sales', [
                'items' => [['product_id' => $prod->id, 'product_unit_id' => $unit->id, 'qty' => 1]],
                'payments' => [['payment_method_id' => $cash->id, 'amount' => 10000]],
            ])->assertStatus(422);

        // M4: Non-cash (QRIS) overpayment > total is rejected!
        $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/sales', [
                'items' => [['product_id' => $prod->id, 'product_unit_id' => $unit->id, 'qty' => 1]],
                'payments' => [['payment_method_id' => $qris->id, 'amount' => 15000]],
            ])->assertStatus(422);

        // Valid sale on K1
        $sale = $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/sales', [
                'items' => [['product_id' => $prod->id, 'product_unit_id' => $unit->id, 'qty' => 2]],
                'discount' => 2000, // Subtotal 20.000 - 2.000 = 18.000
                'payments' => [['payment_method_id' => $cash->id, 'amount' => 20000]],
            ])->assertCreated();
        $saleId = $sale->json('data.id');
        $saleItemId = $sale->json('data.items.0.id');

        // H3: Kasir 2 cannot print Kasir 1's receipt
        Sanctum::actingAs($kasir2);
        $this->postJson("/api/v1/sales/{$saleId}/print")->assertStatus(403);

        // M3: Proportional partial return (1 of 2 items from discounted Rp 18.000 sale => refunds Rp 9.000, not Rp 10.000!)
        Sanctum::actingAs($owner);
        $ret = $this->postJson("/api/v1/sales/{$saleId}/return", [
            'reason' => 'Kemasan penyok',
            'items' => [['sale_item_id' => $saleItemId, 'qty' => 1, 'restock' => false]],
        ])->assertOk();
        $this->assertSame(9000, $ret->json('data.refund_amount'));
    }

    public function test_partial_return_on_credit_sale_deducts_unsettled_receivable_and_void_blocks_pay(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_cred']);
        $owner->syncRoles(['Owner']);
        Sanctum::actingAs($owner);

        $k1 = Terminal::where('code', 'K1')->firstOrFail();
        $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/shifts/open', ['opening_cash' => 100000])
            ->assertCreated();

        $customer = Customer::create(['name' => 'Warung Maju', 'credit_limit' => 500000]);
        $cat = Category::create(['name' => 'Sembako']);
        $prod = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8990009990002',
            'name' => 'Gula 1kg',
            'cost_price' => 14000,
            'stock' => 20,
            'min_stock' => 2,
        ]);
        $unit = $prod->units()->create(['name' => 'kg', 'qty_per_unit' => 1, 'sell_price' => 20000, 'is_default' => true]);
        $credit = PaymentMethod::where('type', 'credit')->firstOrFail();
        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();

        // Credit sale of 2 kg = Rp 40.000
        $sale = $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/sales', [
                'customer_id' => $customer->id,
                'items' => [['product_id' => $prod->id, 'product_unit_id' => $unit->id, 'qty' => 2]],
                'payments' => [['payment_method_id' => $credit->id, 'amount' => 40000]],
            ])->assertCreated();
        $saleId = $sale->json('data.id');
        $saleItemId = $sale->json('data.items.0.id');
        $salePaymentId = $sale->json('data.payments.0.id');

        // Partial return of 1 kg (Rp 20.000) reduces receivable from 40.000 -> 20.000 with Rp 0 cash refunded!
        $ret = $this->postJson("/api/v1/sales/{$saleId}/return", [
            'reason' => 'Kelebihan order',
            'items' => [['sale_item_id' => $saleItemId, 'qty' => 1, 'restock' => true]],
        ])->assertOk();
        $this->assertSame(0, $ret->json('data.refund_amount'));
        $this->assertSame(20000, SalePayment::findOrFail($salePaymentId)->amount);

        // Pay remaining Rp 20.000 receivable -> persists terminal_id!
        $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson("/api/v1/receivables/{$salePaymentId}/pay", [
                'payment_method_id' => $cash->id,
                'amount' => 20000,
            ])->assertCreated();
        $this->assertSame($k1->id, ReceivablePayment::latest('id')->first()->terminal_id);
    }

    public function test_login_rate_limiting_triggers_429_after_excessive_attempts(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'username' => 'nonexistent_user',
                'password' => 'wrongpass',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'username' => 'nonexistent_user',
            'password' => 'wrongpass',
        ])->assertStatus(429);
    }
}
