<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Services\BackupService;
use Database\Seeders\PosDefaultsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class BackupRestoreTest extends TestCase
{
    public function test_sqlite_backup_and_restore_roundtrip(): void
    {
        $tmpDir = storage_path('app/test_backup_'.uniqid());
        File::ensureDirectoryExists($tmpDir);
        $dbFile = $tmpDir.'/live.sqlite';
        touch($dbFile);

        $originalDb = config('database.connections.sqlite.database');

        try {
            config(['database.connections.sqlite.database' => $dbFile]);
            DB::purge('sqlite');
            DB::reconnect('sqlite');

            $this->artisan('migrate', ['--force' => true]);
            $this->seed(PosDefaultsSeeder::class);

            Category::create(['name' => 'Kategori Sebelum Backup']);

            $backupService = app(BackupService::class);
            $backup = $backupService->createBackup($tmpDir.'/backups', 'test');
            $this->assertFileExists($backup['path']);

            // Mutate database after backup
            Category::query()->forceDelete();
            $this->assertSame(0, Category::count());

            // Restore backup (explicitly scoped to the test backup directory)
            $backupService->restoreBackup($backup['path'], $tmpDir.'/backups');

            // Data from before mutation is restored!
            $this->assertDatabaseHas('categories', ['name' => 'Kategori Sebelum Backup']);
        } finally {
            DB::purge('sqlite');
            config(['database.connections.sqlite.database' => $originalDb]);
            DB::reconnect('sqlite');
            RefreshDatabaseState::$migrated = false;
            File::deleteDirectory($tmpDir);
        }
    }
}
