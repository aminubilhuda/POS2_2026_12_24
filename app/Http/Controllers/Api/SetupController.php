<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SetupController extends Controller
{
    public function status(): JsonResponse
    {
        $hasUsers = User::query()->exists();
        $completed = Setting::getValue('setup_completed', '0') === '1' || $hasUsers;

        return response()->json([
            'setup_completed' => $completed,
            'store_name' => Setting::getValue('store_name', 'TokoKu'),
            'printer_name' => Setting::getValue('printer_name', ''),
        ]);
    }

    public function initialize(Request $request): JsonResponse
    {
        if (Setting::getValue('setup_completed', '0') === '1' && User::query()->exists()) {
            return response()->json([
                'message' => 'Setup awal sudah selesai dilakukan.',
            ], 409);
        }

        $validated = $request->validate([
            'store_name' => ['required', 'string', 'max:120'],
            'store_address' => ['nullable', 'string', 'max:255'],
            'store_phone' => ['nullable', 'string', 'max:40'],
            'printer_name' => ['nullable', 'string', 'max:120'],
            'printer_paper_width' => ['nullable', 'in:58,80'],
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_username' => ['required', 'string', 'max:60', 'alpha_dash', 'unique:users,username'],
            'owner_password' => ['required', 'string', 'min:6'],
        ]);

        $owner = DB::transaction(function () use ($validated) {
            app(PosDefaultsSeeder::class)->run();

            Setting::setValue('store_name', $validated['store_name']);
            Setting::setValue('store_address', $validated['store_address'] ?? '');
            Setting::setValue('store_phone', $validated['store_phone'] ?? '');
            Setting::setValue('printer_name', $validated['printer_name'] ?? '');
            Setting::setValue('printer_paper_width', (string) ($validated['printer_paper_width'] ?? '80'));
            Setting::setValue('setup_completed', '1');

            $user = User::create([
                'name' => $validated['owner_name'],
                'username' => $validated['owner_username'],
                'password' => $validated['owner_password'],
                'is_active' => true,
            ]);
            $user->syncRoles(['Owner']);

            return $user;
        });

        $token = $owner->createToken('pos-desktop')->plainTextToken;

        return response()->json([
            'message' => 'Setup awal berhasil.',
            'token' => $token,
            'user' => [
                'id' => $owner->id,
                'name' => $owner->name,
                'username' => $owner->username,
                'roles' => $owner->getRoleNames()->values(),
                'permissions' => $owner->getAllPermissions()->pluck('name')->values(),
            ],
        ], 201);
    }
}
