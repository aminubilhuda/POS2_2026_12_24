<?php

declare(strict_types=1);

/**
 * Vendor-only tool: Generate pasangan kunci Ed25519 (Private Key + Public Key).
 * JANGAN PERNAH menyertakan folder `license-tools/` atau `private.key` ke dalam installer pembeli!
 */

if (! extension_loaded('sodium')) {
    fwrite(STDERR, "Error: Ekstensi PHP 'sodium' tidak aktif.\n");
    exit(1);
}

$force = in_array('--force', $argv, true);
$dir = __DIR__;
$privPath = $dir.'/private.key';
$pubPath = $dir.'/public.key';

if (file_exists($privPath) && ! $force) {
    fwrite(STDERR, "private.key sudah ada di {$privPath}.\n");
    fwrite(STDERR, "Jalankan dengan --force jika benar-benar ingin membuat pasangan kunci baru (lisensi lama tidak akan cocok lagi).\n");
    exit(1);
}

$keypair = sodium_crypto_sign_keypair();
$secretKey = sodium_crypto_sign_secretkey($keypair);
$publicKey = sodium_crypto_sign_publickey($keypair);

$secretB64 = base64_encode($secretKey);
$publicB64 = base64_encode($publicKey);

file_put_contents($privPath, $secretB64."\n");
@chmod($privPath, 0600);

file_put_contents($pubPath, $publicB64."\n");

echo "=== Pasangan Kunci Ed25519 Berhasil Dibuat ===\n\n";
echo "Private Key (RAHASIA - simpan aman di komputer vendor):\n";
echo "  {$privPath}\n\n";
echo "Public Key (aman ditanam di aplikasi pembeli):\n";
echo "  {$pubPath}\n\n";
echo "Salin baris ini ke file .env aplikasi:\n";
echo "  POS_LICENSE_PUBLIC_KEY={$publicB64}\n";
