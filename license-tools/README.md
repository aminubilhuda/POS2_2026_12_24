# Panduan Generator Lisensi (Khusus Vendor)

> **PENTING:** Jangan pernah menyertakan folder `license-tools/` atau berkas `private.key` ke dalam installer aplikasi yang dikirim ke pembeli. Aplikasi pembeli hanya membutuhkan **Public Key** (`POS_LICENSE_PUBLIC_KEY`).

## Cara Paling Mudah: Buka UI Web Lokal (Browser)
```sh
/Users/godboy/Library/FlyEnv/app/static-php-8.4.21/bin/php -S 127.0.0.1:9000 -t license-tools
```
Lalu buka **`http://127.0.0.1:9000`** di browser (hanya menerima akses lokal `127.0.0.1`).

## Alternatif via CLI (Terminal)

### 1. Buat Pasangan Kunci Ed25519 (Cukup Sekali)
```sh
php license-tools/generate-keypair.php
```
- Simpan `license-tools/private.key` di tempat aman + backup terenkripsi.
- Salin nilai `POS_LICENSE_PUBLIC_KEY=...` yang tampil ke `.env` aplikasi sebelum build installer.

## 2. Terbitkan Kode Aktivasi untuk Pembeli
Minta pembeli membuka **Pengaturan → Lisensi** (atau layar Aktivasi) lalu mengirim **ID Perangkat** (16 karakter).

**Lisensi seumur hidup (beli putus):**
```sh
php license-tools/issue-license.php --device=A1B2C3D4E5F60718 --customer="Toko Berkah"
```

**Lisensi berbatas waktu (tahunan):**
```sh
php license-tools/issue-license.php --device=A1B2C3D4E5F60718 --customer="Toko Berkah" --expires=2027-12-31
```

## 3. Verifikasi Kode Aktivasi (Opsional)
```sh
php license-tools/issue-license.php --verify="KODE_AKTIVASI"
```

## 4. Prosedur Pindah Perangkat
1. Minta pembeli klik **Lepas / Pindah Perangkat** di PC lama (**Pengaturan → Lisensi**).
2. Pembeli mengirim kode bukti lepas (`XFER-...`) dan **ID Perangkat** PC baru.
3. Terbitkan kode aktivasi baru untuk ID Perangkat PC baru dengan catatan `--note="Pindah dari XFER-..."`.
