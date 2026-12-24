<?php

declare(strict_types=1);

/**
 * Vendor-only tool: Terbitkan & verifikasi kode aktivasi lisensi Ed25519.
 *
 * Contoh pakai:
 *   php license-tools/issue-license.php --device=A1B2C3D4E5F60718 --customer="Toko Berkah"
 *   php license-tools/issue-license.php --device=A1B2C3D4E5F60718 --customer="Toko Berkah" --expires=2027-12-31
 *   php license-tools/issue-license.php --verify="KODE_AKTIVASI"
 */

if (! extension_loaded('sodium')) {
    fwrite(STDERR, "Error: Ekstensi PHP 'sodium' tidak aktif.\n");
    exit(1);
}

function base64UrlEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function base64UrlDecode(string $input): string|false
{
    $rem = strlen($input) % 4;
    if ($rem) {
        $input .= str_repeat('=', 4 - $rem);
    }

    return base64_decode(strtr($input, '-_', '+/'), true);
}

$opts = getopt('', ['device:', 'customer:', 'edition::', 'terminals::', 'expires::', 'note::', 'verify::']);
$dir = __DIR__;
$privPath = $dir.'/private.key';
$pubPath = $dir.'/public.key';

// Mode verifikasi kode
if (isset($opts['verify'])) {
    if (! file_exists($pubPath)) {
        fwrite(STDERR, "Error: public.key tidak ditemukan. Jalankan generate-keypair.php terlebih dahulu.\n");
        exit(1);
    }
    $publicKey = base64_decode(trim((string) file_get_contents($pubPath)), true);
    $parts = explode('.', trim((string) $opts['verify']));
    if (count($parts) !== 2) {
        fwrite(STDERR, "INVALID: Format kode aktivasi salah.\n");
        exit(1);
    }
    $payloadBytes = base64UrlDecode($parts[0]);
    $sig = base64UrlDecode($parts[1]);
    if ($payloadBytes === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
        fwrite(STDERR, "INVALID: Encoding atau panjang signature rusak.\n");
        exit(1);
    }
    $ok = sodium_crypto_sign_verify_detached($sig, $payloadBytes, $publicKey);
    if (! $ok) {
        fwrite(STDERR, "INVALID: Tanda tangan Ed25519 tidak cocok.\n");
        exit(1);
    }
    echo "VALID: Tanda tangan Ed25519 terverifikasi.\n";
    echo "Payload:\n".json_encode(json_decode($payloadBytes, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
    exit(0);
}

if (empty($opts['device']) || empty($opts['customer'])) {
    echo "Penggunaan:\n";
    echo "  php license-tools/issue-license.php --device=ID_PERANGKAT --customer=\"Nama Toko\" [--edition=v1] [--expires=YYYY-MM-DD] [--note=\"Catatan\"]\n";
    echo "  php license-tools/issue-license.php --verify=\"KODE_AKTIVASI\"\n";
    exit(1);
}

if (! file_exists($privPath)) {
    fwrite(STDERR, "Error: private.key tidak ditemukan. Jalankan generate-keypair.php terlebih dahulu.\n");
    exit(1);
}

$secretKey = base64_decode(trim((string) file_get_contents($privPath)), true);
if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    fwrite(STDERR, "Error: Format private.key tidak valid.\n");
    exit(1);
}

$deviceId = strtoupper(trim((string) $opts['device']));
$customer = trim((string) $opts['customer']);
$edition = trim((string) ($opts['edition'] ?? 'v1'));
$maxTerminals = max(1, (int) ($opts['terminals'] ?? 1));
$expires = isset($opts['expires']) && trim((string) $opts['expires']) !== '' ? trim((string) $opts['expires']) : null;
$note = isset($opts['note']) ? trim((string) $opts['note']) : null;

if ($expires !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires)) {
    fwrite(STDERR, "Error: Format --expires harus YYYY-MM-DD (contoh: 2027-12-31).\n");
    exit(1);
}

$payload = [
    'device_id' => $deviceId,
    'customer' => $customer,
    'edition' => $edition,
    'max_terminals' => $maxTerminals,
    'issued_at' => date('Y-m-d'),
    'expires_at' => $expires,
];

$payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$signature = sodium_crypto_sign_detached($payloadJson, $secretKey);
$activationCode = base64UrlEncode($payloadJson).'.'.base64UrlEncode($signature);

// Catat log penerbitan lisensi sisi vendor
$logEntry = json_encode([
    'timestamp' => date(DATE_ATOM),
    'device_id' => $deviceId,
    'customer' => $customer,
    'edition' => $edition,
    'expires_at' => $expires,
    'note' => $note,
], JSON_UNESCAPED_UNICODE);
file_put_contents($dir.'/issued-licenses.log', $logEntry."\n", FILE_APPEND);

echo "=== Kode Aktivasi Lisensi Berhasil Dibuat ===\n";
echo "Pelanggan  : {$customer}\n";
echo "Device ID  : {$deviceId}\n";
echo "Edisi      : {$edition}\n";
echo "Berlaku    : ".($expires ?: 'Seumur hidup (Beli Putus)')."\n\n";
echo "KODE AKTIVASI (kirim ke pembeli):\n";
echo "{$activationCode}\n";
