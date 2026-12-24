<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SinglePcPolishTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_config_sync_quick_users_excel_template_logo_bitmap_and_z_report(): void
    {
        $this->seed(PosDefaultsSeeder::class);

        $owner = User::factory()->create(['username' => 'owner_s1', 'password' => 'secret123']);
        $owner->syncRoles(['Owner']);
        $kasir = User::factory()->create(['username' => 'kasir_s1', 'password' => 'secret123']);
        $kasir->syncRoles(['Kasir']);

        // 1. Owner updates tax & rounding settings, uploads PNG logo, checks printer list, downloads Excel template
        Sanctum::actingAs($owner);
        $this->putJson('/api/v1/settings', [
            'tax_enabled' => '1',
            'tax_rate' => '11',
            'rounding_mode' => 'nearest_100',
            'auto_backup_on_close_shift' => '1',
        ])->assertOk();

        // Create tiny valid 16x16 PNG in temp file using GD
        $img = imagecreatetruecolor(16, 16);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, 15, 15, $black);
        $tmpPng = tempnam(sys_get_temp_dir(), 'logo_').'.png';
        imagepng($img, $tmpPng);
        imagedestroy($img);

        $upload = new UploadedFile($tmpPng, 'logo.png', 'image/png', null, true);
        $logoRes = $this->post('/api/v1/settings/logo', ['logo' => $upload])->assertOk();
        $this->assertStringStartsWith('data:image/png;base64,', $logoRes->json('receipt_logo'));
        @unlink($tmpPng);

        $this->getJson('/api/v1/printer/list')->assertOk()->assertJsonStructure(['data']);
        $this->get('/api/v1/products/import-template')->assertOk();

        // 2. Kasir (without setting.manage) can still read /pos/config and /auth/users-quick
        Sanctum::actingAs($kasir);
        $this->getJson('/api/v1/pos/config')
            ->assertOk()
            ->assertJsonPath('data.tax_enabled', true)
            ->assertJsonPath('data.tax_rate', 11)
            ->assertJsonPath('data.rounding_mode', 'nearest_100');

        $this->getJson('/api/v1/auth/users-quick')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        // 3. Open shift, sell with item discount, verify logo raster bytes (GS v 0) in receipt & Z-Report on close
        $cat = Category::create(['name' => 'Minuman']);
        $product = Product::create([
            'category_id' => $cat->id,
            'barcode' => '8991112223334',
            'name' => 'Es Teh Manis',
            'cost_price' => 3000,
            'stock' => 20,
            'min_stock' => 5,
        ]);
        $unit = $product->units()->create(['name' => 'pcs', 'qty_per_unit' => 1, 'sell_price' => 10000, 'is_default' => true]);
        $cash = PaymentMethod::where('type', 'cash')->firstOrFail();

        $this->postJson('/api/v1/shifts/open', ['opening_cash' => 100000])->assertCreated();

        $sale = $this->postJson('/api/v1/sales', [
            'tax_enabled' => false,
            'rounding_mode' => 'none',
            'items' => [[
                'product_id' => $product->id,
                'product_unit_id' => $unit->id,
                'qty' => 2,
                'discount' => 2000, // item discount! 20.000 - 2.000 = 18.000
            ]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 20000]],
        ])->assertCreated();

        $this->assertSame(18000, $sale->json('data.total'));
        $this->assertSame(2000, $sale->json('data.change_amount'));
        $rawEscPos = base64_decode($sale->json('receipt.escpos_base64'));
        $this->assertStringContainsString("\x1Dv0\x00", $rawEscPos, 'ESC/POS receipt must contain GS v 0 bitmap logo');
        $this->assertStringContainsString('Diskon item', $sale->json('receipt.text'));

        // Close shift returns Z-Report text & ESC/POS payload
        $close = $this->postJson('/api/v1/shifts/close', [
            'closing_cash' => 118000,
            'note' => 'Shift selesai',
        ])->assertOk();

        $this->assertSame(0, $close->json('shift.cash_difference'));
        $this->assertStringContainsString('LAPORAN TUTUP SHIFT (Z-REPORT)', $close->json('z_report.text'));
        $this->assertNotEmpty($close->json('z_report.escpos_base64'));
        $this->assertTrue($close->json('auto_backup.triggered'));
    }
}
