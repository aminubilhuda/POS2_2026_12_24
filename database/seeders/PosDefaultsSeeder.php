<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Models\Terminal;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PosDefaultsSeeder extends Seeder
{
    public const PERMISSIONS = [
        'sale.create',
        'sale.view',
        'sale.refund',
        'product.manage',
        'customer.manage',
        'supplier.manage',
        'stock.manage',
        'expense.manage',
        'report.view',
        'setting.manage',
    ];

    public const ROLE_MATRIX = [
        'Owner' => [
            'sale.create',
            'sale.view',
            'sale.refund',
            'product.manage',
            'customer.manage',
            'supplier.manage',
            'stock.manage',
            'expense.manage',
            'report.view',
            'setting.manage',
        ],
        'Admin' => [
            'sale.create',
            'sale.view',
            'sale.refund',
            'product.manage',
            'customer.manage',
            'supplier.manage',
            'stock.manage',
            'expense.manage',
        ],
        'Kasir' => [
            'sale.create',
            'sale.view',
            'customer.manage',
        ],
        'Gudang' => [
            'stock.manage',
        ],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        foreach (self::ROLE_MATRIX as $roleName => $permissions) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($permissions);
        }

        $defaultPaymentMethods = [
            ['name' => 'Tunai', 'type' => 'cash', 'detail' => ['open_drawer' => true], 'is_active' => true, 'sort' => 1],
            ['name' => 'QRIS Statis', 'type' => 'qris', 'detail' => ['manual_confirm' => true], 'is_active' => true, 'sort' => 2],
            ['name' => 'Transfer Bank', 'type' => 'transfer', 'detail' => ['manual_confirm' => true, 'bank_name' => '', 'account_number' => ''], 'is_active' => true, 'sort' => 3],
            ['name' => 'Debit / Kredit', 'type' => 'card', 'detail' => ['record_only' => true], 'is_active' => true, 'sort' => 4],
            ['name' => 'Piutang', 'type' => 'credit', 'detail' => ['require_customer' => true, 'default_due_days' => 14], 'is_active' => true, 'sort' => 5],
        ];

        foreach ($defaultPaymentMethods as $method) {
            PaymentMethod::firstOrCreate(
                ['type' => $method['type'], 'name' => $method['name']],
                $method
            );
        }

        $defaultSettings = [
            'store_name' => 'TokoKu',
            'store_address' => '',
            'store_phone' => '',
            'receipt_logo' => '',
            'receipt_footer' => 'Terima kasih atas kunjungan Anda',
            'printer_name' => '',
            'printer_paper_width' => '80',
            'printer_auto_cut' => '1',
            'printer_open_drawer' => '1',
            'tax_enabled' => '0',
            'tax_rate' => '11',
            'rounding_mode' => 'none', // none, nearest_100, nearest_500, nearest_1000
            'backup_path' => storage_path('app/backups'),
            'backup_last_at' => '',
            'auto_backup_on_close_shift' => '1',
            'setup_completed' => '0',
        ];

        foreach ($defaultSettings as $key => $value) {
            Setting::firstOrCreate(['key' => $key], ['value' => $value]);
        }

        Terminal::firstOrCreate(
            ['code' => 'K1'],
            ['name' => 'Kasir 1', 'is_active' => true]
        );
    }
}
