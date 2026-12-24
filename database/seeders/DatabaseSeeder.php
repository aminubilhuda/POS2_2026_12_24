<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PosDefaultsSeeder::class);

        $owner = User::firstOrCreate(
            ['username' => 'owner'],
            [
                'name' => 'Pemilik Toko',
                'email' => 'owner@tokoku.local',
                'password' => 'password',
                'is_active' => true,
            ]
        );
        $owner->syncRoles(['Owner']);
    }
}
