<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DatabaseSeeder::class);

        Setting::setValue('setup_completed', '1');
        Setting::setValue('store_name', 'TokoKu Mart');
        Setting::setValue('store_address', 'Jl. Merdeka No. 45, Bandung');
        Setting::setValue('store_phone', '022-7201234');

        $kasir = User::firstOrCreate(
            ['username' => 'kasir'],
            ['name' => 'Rina Sari', 'email' => 'kasir@tokoku.local', 'password' => 'password', 'is_active' => true]
        );
        $kasir->syncRoles(['Kasir']);

        $catMinuman = Category::firstOrCreate(['name' => 'Minuman']);
        $catMakanan = Category::firstOrCreate(['name' => 'Makanan Ringan']);
        $catSembako = Category::firstOrCreate(['name' => 'Sembako']);
        $catKebersihan = Category::firstOrCreate(['name' => 'Kebersihan']);
        $catSusu = Category::firstOrCreate(['name' => 'Susu & Kopi']);

        $catalog = [
            ['cat' => $catMinuman->id, 'barcode' => '8992761131012', 'name' => 'Teh Botol Sosro 450ml', 'cost' => 4200, 'stock' => 48, 'min' => 10, 'units' => [['pcs', 1, 6000, null], ['dus (24)', 24, 135000, '8992761131099']]],
            ['cat' => $catMakanan->id, 'barcode' => '8998866200578', 'name' => 'Indomie Goreng Original', 'cost' => 2700, 'stock' => 96, 'min' => 20, 'units' => [['pcs', 1, 3500, null], ['dus (40)', 40, 132000, null]]],
            ['cat' => $catMinuman->id, 'barcode' => '8996001300121', 'name' => 'Aqua Botol 600ml', 'cost' => 2900, 'stock' => 6, 'min' => 12, 'units' => [['pcs', 1, 4000, null], ['dus (24)', 24, 88000, null]]],
            ['cat' => $catSembako->id, 'barcode' => '8991002101124', 'name' => 'Beras Ramos Setra 5 kg', 'cost' => 68000, 'stock' => 14, 'min' => 5, 'units' => [['sak', 1, 76000, null]]],
            ['cat' => $catSembako->id, 'barcode' => '8992753102011', 'name' => 'Minyak Goreng Bimoli 1L', 'cost' => 16500, 'stock' => 4, 'min' => 8, 'units' => [['pouch', 1, 19500, null], ['dus (12)', 12, 228000, null]]],
            ['cat' => $catKebersihan->id, 'barcode' => '8999999036454', 'name' => 'Sabun Cair Lifebuoy 400ml', 'cost' => 19000, 'stock' => 18, 'min' => 6, 'units' => [['pouch', 1, 24500, null]]],
            ['cat' => $catSusu->id, 'barcode' => '8992745110220', 'name' => 'Kopi Kapal Api Special 165g', 'cost' => 13500, 'stock' => 22, 'min' => 8, 'units' => [['pack', 1, 16500, null]]],
            ['cat' => $catSusu->id, 'barcode' => '8992696401112', 'name' => 'Susu Ultra Milk Coklat 250ml', 'cost' => 5200, 'stock' => 3, 'min' => 10, 'units' => [['pcs', 1, 7000, null], ['dus (24)', 24, 160000, null]]],
            ['cat' => $catMakanan->id, 'barcode' => '8991102221109', 'name' => 'Chitato Sapi Panggang 68g', 'cost' => 9200, 'stock' => 25, 'min' => 8, 'units' => [['pcs', 1, 12000, null]]],
            ['cat' => $catSembako->id, 'barcode' => '8993175534218', 'name' => 'Gula Pasir Gulaku 1 kg', 'cost' => 15800, 'stock' => 0, 'min' => 6, 'units' => [['pack', 1, 18500, null]]],
        ];

        foreach ($catalog as $item) {
            $product = Product::firstOrCreate(
                ['barcode' => $item['barcode']],
                [
                    'category_id' => $item['cat'],
                    'name' => $item['name'],
                    'cost_price' => $item['cost'],
                    'stock' => $item['stock'],
                    'min_stock' => $item['min'],
                    'is_active' => true,
                ]
            );
            if ($product->units()->count() === 0) {
                foreach ($item['units'] as $i => [$uName, $qtyPerUnit, $sellPrice, $uBarcode]) {
                    $product->units()->create([
                        'name' => $uName,
                        'qty_per_unit' => $qtyPerUnit,
                        'sell_price' => $sellPrice,
                        'barcode' => $uBarcode,
                        'is_default' => $i === 0,
                    ]);
                }
            }
        }

        Customer::firstOrCreate(['name' => 'Warung Bu Siti'], ['phone' => '0812-3456-7890', 'credit_limit' => 2000000]);
        Customer::firstOrCreate(['name' => 'Kantin Pak Budi'], ['phone' => '0856-9988-1122', 'credit_limit' => 1500000]);

        Supplier::firstOrCreate(['name' => 'PT Sumber Makmur'], ['phone' => '021-5551234', 'address' => 'Bandung']);
        Supplier::firstOrCreate(['name' => 'CV Berkah Grosir'], ['phone' => '022-4449876', 'address' => 'Cimahi']);
    }
}
