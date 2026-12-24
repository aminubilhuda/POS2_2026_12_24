<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceBackupLicenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_and_scan_under_300ms_on_10000_products(): void
    {
        $this->seed(PosDefaultsSeeder::class);
        $owner = User::factory()->create(['username' => 'perf_owner']);
        $owner->syncRoles(['Owner']);
        Sanctum::actingAs($owner);

        $cat = Category::create(['name' => 'Massal']);
        $now = now()->toDateTimeString();

        // Bulk insert 10,000 products + units in chunks
        DB::transaction(function () use ($cat, $now) {
            for ($chunk = 0; $chunk < 20; $chunk++) {
                $products = [];
                for ($i = 1; $i <= 500; $i++) {
                    $num = ($chunk * 500) + $i;
                    $products[] = [
                        'category_id' => $cat->id,
                        'barcode' => '899000'.str_pad((string) $num, 7, '0', STR_PAD_LEFT),
                        'name' => "Produk Retail Nomor {$num}",
                        'cost_price' => 5000,
                        'stock' => 50,
                        'min_stock' => 5,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                DB::table('products')->insert($products);
            }
        });

        $this->assertSame(10000, Product::count());

        // Measure exact barcode scan
        $t0 = microtime(true);
        $scan = $this->getJson('/api/v1/products/scan/8990000009876')->assertOk();
        $scanMs = (microtime(true) - $t0) * 1000;
        $this->assertSame('Produk Retail Nomor 9876', $scan->json('data.name'));
        $this->assertLessThan(300, $scanMs, "Scan took {$scanMs}ms, expected < 300ms");

        // Measure paginated search (max 50 per page enforced even if client asks 200)
        $t1 = microtime(true);
        $search = $this->getJson('/api/v1/products?search=Nomor%2098&per_page=200')->assertOk();
        $searchMs = (microtime(true) - $t1) * 1000;
        $this->assertLessThanOrEqual(50, count($search->json('data')));
        $this->assertLessThan(300, $searchMs, "Search took {$searchMs}ms, expected < 300ms");
    }

    public function test_ed25519_offline_license_activation_expiry_and_transfer(): void
    {
        $this->seed(PosDefaultsSeeder::class);
        $owner = User::factory()->create(['username' => 'lic_owner']);
        $owner->syncRoles(['Owner']);
        Sanctum::actingAs($owner);

        // Generate real Ed25519 keypair (private stays outside app, only public key configured)
        $kp = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($kp);
        $publicKey = sodium_crypto_sign_publickey($kp);
        config(['pos.license_public_key' => base64_encode($publicKey)]);

        // Initially 14-day demo is active
        $status = $this->getJson('/api/v1/license/status')->assertOk();
        $this->assertSame('demo', $status->json('status'));
        $this->assertTrue($status->json('is_valid'));
        $deviceId = $status->json('device_id');

        // Simulate expired demo (15 days ago) -> core POS API returns 402
        Setting::setValue('license_first_seen_at', now()->subDays(15)->toIso8601String());
        $this->getJson('/api/v1/dashboard')->assertStatus(402);

        // Reject tampered/mismatched activation code
        $wrongPayload = json_encode(['device_id' => 'OTHERDEVICE12345', 'customer' => 'Toko Lain']);
        $wrongSig = sodium_crypto_sign_detached($wrongPayload, $secretKey);
        $wrongCode = $this->b64u($wrongPayload).'.'.$this->b64u($wrongSig);
        $this->postJson('/api/v1/license/activate', ['activation_code' => $wrongCode])->assertStatus(422);

        // Activate valid Ed25519 code bound to this device
        $payload = json_encode(['device_id' => $deviceId, 'customer' => 'TokoKu', 'edition' => 'v1']);
        $sig = sodium_crypto_sign_detached($payload, $secretKey);
        $validCode = $this->b64u($payload).'.'.$this->b64u($sig);

        $this->postJson('/api/v1/license/activate', ['activation_code' => $validCode])
            ->assertOk()
            ->assertJsonPath('license.status', 'active')
            ->assertJsonPath('license.is_valid', true);

        // Core POS API unlocked again!
        $this->getJson('/api/v1/dashboard')->assertOk();

        // Transfer / deactivate device produces transfer receipt
        $xfer = $this->postJson('/api/v1/license/transfer')->assertOk();
        $this->assertStringStartsWith('XFER-'.$deviceId, $xfer->json('transfer.transfer_receipt'));
    }

    private function b64u(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
