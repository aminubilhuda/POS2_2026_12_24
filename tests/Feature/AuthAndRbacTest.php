<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthAndRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_setup_creates_owner_and_defaults(): void
    {
        $status = $this->getJson('/api/v1/setup/status');
        $status->assertOk()->assertJson(['setup_completed' => false]);

        $res = $this->postJson('/api/v1/setup/initialize', [
            'store_name' => 'Minimarket Jaya',
            'store_address' => 'Jl. Sudirman No. 1',
            'store_phone' => '08123456789',
            'printer_name' => 'EPSON-TM82',
            'printer_paper_width' => '80',
            'owner_name' => 'Budi Santoso',
            'owner_username' => 'budi_owner',
            'owner_password' => 'secret123',
        ]);

        $res->assertCreated()
            ->assertJsonPath('user.username', 'budi_owner')
            ->assertJsonPath('user.roles.0', 'Owner');

        $this->assertNotEmpty($res->json('token'));
        $this->assertDatabaseHas('settings', ['key' => 'store_name', 'value' => 'Minimarket Jaya']);
        $this->assertDatabaseHas('payment_methods', ['type' => 'cash']);
    }

    public function test_login_and_inactive_user_blocked(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $kasir = User::factory()->create([
            'username' => 'kasir1',
            'password' => 'rahasia123',
            'is_active' => true,
        ]);
        $kasir->syncRoles(['Kasir']);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'kasir1',
            'password' => 'rahasia123',
        ])->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'username', 'roles', 'permissions']]);

        $kasir->update(['is_active' => false]);

        $this->postJson('/api/v1/auth/login', [
            'username' => 'kasir1',
            'password' => 'rahasia123',
        ])->assertStatus(403);
    }

    public function test_local_only_middleware_blocks_remote_ip(): void
    {
        config(['pos.allow_lan' => false]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.55'])
            ->getJson('/api/v1/setup/status')
            ->assertStatus(403);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/api/v1/setup/status')
            ->assertOk();
    }

    public function test_kasir_cannot_access_forbidden_api_endpoints_and_only_sees_own_sales(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner1']);
        $owner->syncRoles(['Owner']);

        $kasir = User::factory()->create(['username' => 'kasir1']);
        $kasir->syncRoles(['Kasir']);

        $gudang = User::factory()->create(['username' => 'gudang1']);
        $gudang->syncRoles(['Gudang']);

        // Kasir forbidden endpoints
        Sanctum::actingAs($kasir);
        $this->getJson('/api/v1/reports/sales')->assertStatus(403);
        $this->getJson('/api/v1/reports/profit-loss')->assertStatus(403);
        $this->getJson('/api/v1/settings')->assertStatus(403);
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->getJson('/api/v1/backups')->assertStatus(403);
        $this->postJson('/api/v1/categories', ['name' => 'Blocked'])->assertStatus(403);
        $this->getJson('/api/v1/expenses')->assertStatus(403);
        $this->getJson('/api/v1/stock/movements')->assertStatus(403);

        // Kasir allowed endpoints
        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/customers')->assertOk();

        // Kasir cannot set non-zero credit_limit on customer
        $custRes = $this->postJson('/api/v1/customers', [
            'name' => 'Pelanggan Baru',
            'credit_limit' => 5000000,
        ])->assertCreated();
        $this->assertSame(0, $custRes->json('data.credit_limit'));

        // Gudang can access stock, forbidden on POS & reports
        Sanctum::actingAs($gudang);
        $this->getJson('/api/v1/stock/movements')->assertOk();
        $this->postJson('/api/v1/shifts/open', ['opening_cash' => 100000])->assertStatus(403);
        $this->getJson('/api/v1/reports/sales')->assertStatus(403);

        // Create a sale as Owner, ensure Kasir cannot see it in list or show
        $cat = Category::create(['name' => 'Umum']);
        $product = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8990001112223',
            'name' => 'Produk Uji',
            'cost_price' => 3000,
            'stock' => 20,
            'min_stock' => 5,
        ]);
        $unit = $product->units()->create(['name' => 'pcs', 'qty_per_unit' => 1, 'sell_price' => 5000, 'is_default' => true]);
        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();

        Sanctum::actingAs($owner);
        $this->postJson('/api/v1/shifts/open', ['opening_cash' => 200000])->assertCreated();
        $ownerSale = $this->postJson('/api/v1/sales', [
            'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'qty' => 1]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 5000]],
        ])->assertCreated();
        $ownerSaleId = $ownerSale->json('data.id');

        Sanctum::actingAs($kasir);
        $this->getJson('/api/v1/sales')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/sales/{$ownerSaleId}")->assertStatus(403);
    }
}
