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
     * Supports both SQLite (VACUUM INTO) and MariaDB/MySQL (SQL dump) for multi-cashier deployments.
     *
     * @return array<string, mixed>
     */
    public function createBackup(?string $targetDir = null, string $prefix = 'backup'): array
    {
        $connection = (string) config('database.default');
        $dir = $this->getBackupDirectory($targetDir);

        if ($connection === 'sqlite') {
            $dbPath = config('database.connections.sqlite.database');
            if (! $dbPath || $dbPath === ':memory:' || ! File::exists($dbPath)) {
                throw new RuntimeException('Berkas database SQLite tidak ditemukan pada disk.');
            }

            $filename = sprintf('%s_%s.sqlite', $prefix, now()->format('Ymd_His'));
            $destPath = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;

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
                'driver' => 'sqlite',
                'filename' => $filename,
                'path' => $destPath,
                'size_bytes' => File::size($destPath),
                'created_at' => now()->toIso8601String(),
            ];
        }

        if (in_array($connection, ['mysql', 'mariadb'], true)) {
            $filename = sprintf('%s_%s.sql', $prefix, now()->format('Ymd_His'));
            $destPath = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;
            $this->dumpMySqlDatabase($connection, $destPath);

            Setting::setValue('backup_last_at', now()->toIso8601String());

            return [
                'driver' => $connection,
                'filename' => $filename,
                'path' => $destPath,
                'size_bytes' => File::size($destPath),
                'created_at' => now()->toIso8601String(),
            ];
        }

        throw new RuntimeException("Driver database '{$connection}' belum didukung untuk backup otomatis.");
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
            if (! in_array($file->getExtension(), ['sqlite', 'db', 'sql'], true)) {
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
    public function restoreBackup(string $backupPath, ?string $allowedDir = null): array
    {
        if (! File::exists($backupPath)) {
            throw new RuntimeException('Berkas backup tidak ditemukan.');
        }

        $baseDir = realpath($allowedDir ?: $this->getBackupDirectory());
        $resolvedFile = realpath($backupPath);
        if (! $baseDir || ! $resolvedFile || ! str_starts_with($resolvedFile, rtrim($baseDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Berkas backup harus berada di dalam folder backup yang dikonfigurasi.');
        }
        $backupPath = $resolvedFile;

        $connection = (string) config('database.default');

        if ($connection === 'sqlite') {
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

            $safetyBackup = $this->createBackup(null, 'pre_restore');
            DB::disconnect('sqlite');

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

        if (in_array($connection, ['mysql', 'mariadb'], true)) {
            if (! str_ends_with(strtolower($backupPath), '.sql')) {
                throw new RuntimeException('Berkas restore untuk MariaDB/MySQL harus berekstensi .sql.');
            }

            $safetyBackup = $this->createBackup(null, 'pre_restore');
            $sql = (string) File::get($backupPath);
            if (trim($sql) === '') {
                throw new RuntimeException('Berkas SQL kosong.');
            }

            DB::unprepared("SET FOREIGN_KEY_CHECKS=0;\n".$sql."\nSET FOREIGN_KEY_CHECKS=1;");

            return [
                'restored_from' => $backupPath,
                'safety_backup' => $safetyBackup['path'],
                'restored_at' => now()->toIso8601String(),
            ];
        }

        throw new RuntimeException("Restore belum didukung untuk driver '{$connection}'.");
    }

    private function dumpMySqlDatabase(string $connection, string $destPath): void
    {
        $pdo = DB::connection($connection)->getPdo();
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        $handle = @fopen($destPath, 'wb');
        if (! $handle) {
            throw new RuntimeException("Gagal membuat berkas backup di {$destPath}.");
        }

        fwrite($handle, "-- TokoKu POS SQL Backup\n-- Generated at ".now()->toIso8601String()."\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            $tableName = (string) $table;
            $createRow = $pdo->query("SHOW CREATE TABLE `{$tableName}`")->fetch(PDO::FETCH_NUM);
            fwrite($handle, "DROP TABLE IF EXISTS `{$tableName}`;\n".($createRow[1] ?? '').";\n\n");

            $stmt = $pdo->query("SELECT * FROM `{$tableName}`");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols = array_map(fn ($c) => "`{$c}`", array_keys($row));
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                fwrite($handle, "INSERT INTO `{$tableName}` (".implode(',', $cols).') VALUES ('.implode(',', $vals).");\n");
            }
            fwrite($handle, "\n");
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle);
    }
}
