<?php

use App\Services\BackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('pos:backup {--path= : Direktori tujuan backup} {--prefix=auto : Prefix nama file}', function (BackupService $backupService) {
    $result = $backupService->createBackup($this->option('path') ?: null, (string) $this->option('prefix'));
    $this->info('Backup berhasil: '.$result['path'].' ('.$result['size_bytes'].' bytes)');
})->purpose('Buat backup database SQLite aplikasi POS');

Artisan::command('pos:safe-migrate', function (BackupService $backupService) {
    try {
        $backup = $backupService->createBackup(null, 'pre_migration');
        $this->info('Backup sebelum migrasi tersimpan di: '.$backup['path']);
    } catch (\Throwable $e) {
        $this->warn('Backup dilewati: '.$e->getMessage());
    }

    $this->call('migrate', ['--force' => true]);
})->purpose('Buat backup otomatis sebelum menjalankan migration saat update');

// Jadwal backup harian otomatis (PRD §6.8)
Schedule::command('pos:backup --prefix=daily')->dailyAt('21:00');
