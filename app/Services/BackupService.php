<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;

class BackupService
{
    public function getBackupDirectory(?string $override = null): string
    {
        $dir = $override ?: Setting::getValue('backup_path', storage_path('app/backups'));
        if (! $dir) {
            $dir = storage_path('app/backups');
        }
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    /**
     * @return array<string, mixed>
     */
    public function createBackup(?string $targetDir = null, string $prefix = 'backup'): array
    {
        $connection = config('database.default');
        if ($connection !== 'sqlite') {
            throw new RuntimeException('Backup file langsung saat ini hanya mendukung database SQLite.');
        }

        $dbPath = config('database.connections.sqlite.database');
        if (! $dbPath || $dbPath === ':memory:' || ! File::exists($dbPath)) {
            throw new RuntimeException('Berkas database SQLite tidak ditemukan pada disk.');
        }

        $dir = $this->getBackupDirectory($targetDir);
        $filename = sprintf('%s_%s.sqlite', $prefix, now()->format('Ymd_His'));
        $destPath = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;

        // Safe consistent snapshot via SQLite VACUUM INTO (or fallback copy)
        $escaped = str_replace("'", "''", $destPath);
        try {
            DB::statement("VACUUM INTO '{$escaped}'");
        } catch (\Throwable) {
            if (! @copy($dbPath, $destPath)) {
                throw new RuntimeException("Gagal menyalin berkas backup ke {$destPath}.");
            }
        }

        Setting::setValue('backup_last_at', now()->toIso8601String());

        return [
            'filename' => $filename,
            'path' => $destPath,
            'size_bytes' => File::size($destPath),
            'created_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listBackups(?string $targetDir = null): array
    {
        $dir = $this->getBackupDirectory($targetDir);
        $files = File::files($dir);
        $list = [];

        foreach ($files as $file) {
            if (! in_array($file->getExtension(), ['sqlite', 'db'], true)) {
                continue;
            }
            $list[] = [
                'filename' => $file->getFilename(),
                'path' => $file->getPathname(),
                'size_bytes' => $file->getSize(),
                'modified_at' => date(DATE_ATOM, $file->getMTime()),
            ];
        }

        usort($list, fn ($a, $b) => strcmp($b['modified_at'], $a['modified_at']));

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    public function restoreBackup(string $backupPath): array
    {
        if (! File::exists($backupPath)) {
            throw new RuntimeException('Berkas backup tidak ditemukan.');
        }

        // Validate SQLite file header & integrity before overwriting live DB
        $header = file_get_contents($backupPath, false, null, 0, 16);
        if ($header !== "SQLite format 3\0") {
            throw new RuntimeException('Berkas bukan database SQLite yang valid.');
        }

        $pdo = new PDO('sqlite:'.$backupPath);
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
        $pdo = null;
        if ($integrity !== 'ok') {
            throw new RuntimeException('Pemeriksaan integritas backup gagal: '.(string) $integrity);
        }

        $dbPath = config('database.connections.sqlite.database');
        if (! $dbPath || $dbPath === ':memory:') {
            throw new RuntimeException('Restore tidak dapat dijalankan pada database in-memory.');
        }

        // Create safety backup before restoring
        $safetyBackup = $this->createBackup(null, 'pre_restore');

        DB::disconnect('sqlite');

        // Remove stale WAL/SHM files so restored DB opens cleanly
        foreach ([$dbPath.'-wal', $dbPath.'-shm'] as $sidecar) {
            if (File::exists($sidecar)) {
                @unlink($sidecar);
            }
        }

        if (! @copy($backupPath, $dbPath)) {
            throw new RuntimeException('Gagal menimpa database dengan berkas backup.');
        }

        DB::reconnect('sqlite');

        return [
            'restored_from' => $backupPath,
            'safety_backup' => $safetyBackup['path'],
            'restored_at' => now()->toIso8601String(),
        ];
    }
}
