<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Terminal;
use App\Models\User;
use App\Services\ExcelService;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class MultiCashierLanTest extends TestCase
{
    use RefreshDatabase;

    public function test_lan_cidr_firewall_allows_private_lan_and_blocks_public_ip(): void
    {
        config(['pos.allow_lan' => true]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.25'])
            ->getJson('/api/v1/setup/status')
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.15'])
            ->getJson('/api/v1/setup/status')
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->getJson('/api/v1/setup/status')
            ->assertStatus(403);
    }

    public function test_multi_terminal_quota_concurrent_shifts_terminal_numbers_sync_and_reports(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_mc']);
        $owner->syncRoles(['Owner']);
        $kasir1 = User::factory()->create(['username' => 'kasir_k1']);
        $kasir1->syncRoles(['Kasir']);
        $kasir2 = User::factory()->create(['username' => 'kasir_k2']);
        $kasir2->syncRoles(['Kasir']);

        // 1. Demo allows 3 terminals (K1 exists from seeder). Add K2 & K3; K4 rejected by quota.
        Sanctum::actingAs($owner);
        $k1 = Terminal::where('code', 'K1')->firstOrFail();

        $k2Res = $this->postJson('/api/v1/terminals', ['code' => 'K2', 'name' => 'Kasir 2'])->assertCreated();
        $k2Id = $k2Res->json('data.id');

        $this->postJson('/api/v1/terminals', ['code' => 'K3', 'name' => 'Kasir 3'])->assertCreated();
        $this->postJson('/api/v1/terminals', ['code' => 'K4', 'name' => 'Kasir 4'])->assertStatus(422);

        // Upgrade license with Ed25519 max_terminals=5 -> K4 unlocked!
        $kp = sodium_crypto_sign_keypair();
        config(['pos.license_public_key' => base64_encode(sodium_crypto_sign_publickey($kp))]);
        $deviceId = $this->getJson('/api/v1/license/status')->json('device_id');
        $payload = json_encode(['device_id' => $deviceId, 'customer' => 'Minimarket Multi', 'edition' => 'v1-lan', 'max_terminals' => 5]);
        $sig = sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey($kp));
        $code = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

        $this->postJson('/api/v1/license/activate', ['activation_code' => $code])
            ->assertOk()
            ->assertJsonPath('license.max_terminals', 5);

        $this->postJson('/api/v1/terminals', ['code' => 'K4', 'name' => 'Kasir 4'])->assertCreated();

        // 2. Setup shared product with stock = 10
        $cat = Category::create(['name' => 'Minuman']);
        $product = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8997778889990',
            'name' => 'Air Mineral 600ml',
            'cost_price' => 2500,
            'stock' => 10,
            'min_stock' => 3,
        ]);
        $unit = $product->units()->create(['name' => 'pcs', 'qty_per_unit' => 1, 'sell_price' => 4000, 'is_default' => true]);
        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();

        // 3. Kasir 1 opens shift on K1; Kasir 2 blocked from opening shift on K1, succeeds on K2!
        Sanctum::actingAs($kasir1);
        $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/shifts/open', ['opening_cash' => 300000])
            ->assertCreated()
            ->assertJsonPath('shift.terminal.code', 'K1');

        Sanctum::actingAs($kasir2);
        $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/shifts/open', ['opening_cash' => 200000])
            ->assertStatus(422);

        $this->withHeader('X-Terminal-Id', (string) $k2Id)
            ->postJson('/api/v1/shifts/open', ['opening_cash' => 200000])
            ->assertCreated()
            ->assertJsonPath('shift.terminal.code', 'K2');

        // 4. Simultaneous independent sales on K1 and K2
        Sanctum::actingAs($kasir1);
        $saleK1 = $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/sales', [
                'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'qty' => 2]],
                'payments' => [['payment_method_id' => $cash->id, 'amount' => 10000]],
            ])->assertCreated();
        $this->assertStringStartsWith('TRX-K1-', $saleK1->json('data.number'));
        $this->assertStringContainsString('Terminal: Kasir 1', $saleK1->json('receipt.text'));

        Sanctum::actingAs($kasir2);
        $saleK2 = $this->withHeader('X-Terminal-Id', (string) $k2Id)
            ->postJson('/api/v1/sales', [
                'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'qty' => 3]],
                'payments' => [['payment_method_id' => $cash->id, 'amount' => 15000]],
            ])->assertCreated();
        $this->assertStringStartsWith('TRX-K2-', $saleK2->json('data.number'));
        $this->assertStringContainsString('Terminal: Kasir 2', $saleK2->json('receipt.text'));

        // Stock accurately deducted 10 - 2 - 3 = 5; attempting to sell 6 fails
        $this->assertSame(5, $product->fresh()->stock);
        $this->withHeader('X-Terminal-Id', (string) $k2Id)
            ->postJson('/api/v1/sales', [
                'items' => [['product_id' => $product->id, 'product_unit_id' => $unit->id, 'qty' => 6]],
                'payments' => [['payment_method_id' => $cash->id, 'amount' => 30000]],
            ])->assertStatus(422);

        // 5. Real-time LAN sync returns live stock 5 & marks terminal online
        $sync = $this->withHeader('X-Terminal-Id', (string) $k2Id)
            ->getJson("/api/v1/pos/sync?product_ids={$product->id}")
            ->assertOk();
        $this->assertSame(5, $sync->json("stocks.{$product->id}"));
        $this->assertGreaterThanOrEqual(2, $sync->json('online_terminals'));

        // 6. Close both shifts independently -> exact per-terminal cash drawer reconciliation
        $closeK2 = $this->withHeader('X-Terminal-Id', (string) $k2Id)
            ->postJson('/api/v1/shifts/close', ['closing_cash' => 212000])
            ->assertOk();
        $this->assertSame(212000, $closeK2->json('summary.expected_cash'));
        $this->assertSame(0, $closeK2->json('shift.cash_difference'));

        Sanctum::actingAs($kasir1);
        $closeK1 = $this->withHeader('X-Terminal-Id', (string) $k1->id)
            ->postJson('/api/v1/shifts/close', ['closing_cash' => 308000])
            ->assertOk();
        $this->assertSame(308000, $closeK1->json('summary.expected_cash'));
        $this->assertSame(0, $closeK1->json('shift.cash_difference'));

        // 7. Owner sales report shows per-terminal breakdown & terminal_id filter
        Sanctum::actingAs($owner);
        $reportAll = $this->getJson('/api/v1/reports/sales')->assertOk();
        $this->assertSame(20000, $reportAll->json('summary.net_sales'));
        $this->assertCount(2, $reportAll->json('by_terminal'));

        $reportK2 = $this->getJson("/api/v1/reports/sales?terminal_id={$k2Id}")->assertOk();
        $this->assertSame(12000, $reportK2->json('summary.net_sales'));

        $plK2 = $this->getJson("/api/v1/reports/profit-loss?terminal_id={$k2Id}")->assertOk();
        $this->assertSame(12000, $plK2->json('net_revenue'));
        $this->assertSame(7500, $plK2->json('cogs'));
        $this->assertSame(4500, $plK2->json('net_profit'));

        $this->getJson("/api/v1/reports/top-products?terminal_id={$k2Id}")
            ->assertOk()
            ->assertJsonPath('data.0.base_qty_sold', 3);

        $this->getJson("/api/v1/reports/shifts?terminal_id={$k2Id}")
            ->assertOk()
            ->assertJsonPath('summary.closed_shifts', 1);

        // All 7 report Excel exports succeed & verify styled workbook structure
        foreach (['sales', 'profit-loss', 'top-products', 'stock', 'expenses', 'receivables', 'shifts'] as $type) {
            $res = $this->get("/api/v1/reports/export/{$type}?terminal_id={$k2Id}")->assertOk();
            $filePath = $res->baseResponse->getFile()->getPathname();
            $wb = IOFactory::load($filePath);

            $sheet0 = $wb->getSheet(0);
            $this->assertNotEmpty($sheet0->getCell('A1')->getValue());
            $this->assertTrue($sheet0->getPageSetup()->getFitToPage());

            if ($type === 'sales') {
                $this->assertSame(['Rincian Penjualan', 'Ringkasan Terminal', 'Per Metode Bayar'], $wb->getSheetNames());
                $this->assertStringContainsString('LAPORAN PENJUALAN', (string) $sheet0->getCell('A1')->getValue());
                // Row 5 = single K2 sale, Row 6 = dynamic =SUM() footer
                $this->assertSame('=SUM(K5:K5)', $sheet0->getCell('K6')->getValue());
                $this->assertSame(12000, (int) $sheet0->getCell('K6')->getCalculatedValue());
                $this->assertSame(ExcelService::FMT_RUPIAH, $sheet0->getStyle('K5')->getNumberFormat()->getFormatCode());
            } elseif ($type === 'expenses') {
                $this->assertSame(['Rincian Pengeluaran', 'Per Kategori'], $wb->getSheetNames());
            } elseif ($type === 'shifts') {
                $this->assertSame('Cocok', $sheet0->getCell('J5')->getValue());
            }

            @unlink($filePath);
        }

        // Verify Product Export keeps 13-digit barcodes as explicit strings AND re-imports cleanly
        $prodExport = $this->get('/api/v1/products/export')->assertOk();
        $prodFile = $prodExport->baseResponse->getFile()->getPathname();
        $prodWb = IOFactory::load($prodFile);
        $prodSheet = $prodWb->getActiveSheet();
        $this->assertSame(DataType::TYPE_STRING, $prodSheet->getCell('A2')->getDataType());
        $this->assertSame('8997778889990', $prodSheet->getCell('A2')->getValue());

        $reimport = app(ExcelService::class)->importProducts($prodFile, true);
        $this->assertSame(0, $reimport['failed_count']);
        $this->assertSame(1, $reimport['updated']);
        @unlink($prodFile);
    }
}
