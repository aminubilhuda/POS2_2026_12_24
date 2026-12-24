# TokoKu POS — Windows Desktop Installer

Folder terpisah ini mengelola seluruh konfigurasi build installer desktop **Windows 64-bit** (`.exe` Inno Setup + paket Portable `.zip`) untuk **TokoKu POS**.

## Arsitektur (Opsi 1 — Portable PHP 8.4 + System Tray + Edge/Chrome App Mode)
- **Ukuran ringan (~45–65 MB)** dan hemat RAM di komputer kasir Windows 10/11 (RAM 4 GB tetap cepat).
- **Port khusus `18780` (auto-fallback `18780–18799`)** — tidak bentrok dengan Laragon/XAMPP/Docker/port `8000`.
- **Tanpa instalasi XAMPP / PHP / Node.js / Composer** di komputer pelanggan.
- **Tampilan aplikasi desktop bersih** tanpa *address bar* (mode `--app` otomatis via Microsoft Edge / Chrome bawaan Windows).
- **Windows System Tray** (ikon hijau di pojok kanan bawah taskbar):
  - Klik 2× untuk membuka jendela **TokoKu POS**.
  - Klik kanan untuk: **Info Alamat Multi-Kasir LAN**, **Aktifkan/Matikan Mode Server LAN**, **Buka Folder Data & Backup**, **Restart Server**, dan **Keluar**.
- **Data aman terpisah dari `Program Files`:**
  - Database SQLite, `.env`, dan folder `storage/app/backups` otomatis disimpan di `%LOCALAPPDATA%\TokoKuPOS`.
  - Saat upgrade versi atau uninstall, **data penjualan, produk, dan lisensi tetap aman**.
- **Aman untuk distribusi:** Folder `license-tools/`, `private.key`, `.env` dev, database dev, dan `tests/` otomatis tidak diikutkan.

---

## Cara 1 — Download `.exe` Otomatis via GitHub Actions (Paling Praktis dari Mac)
1. Push repository ke GitHub.
2. (Opsional) Tambahkan secret **`POS_LICENSE_PUBLIC_KEY`** di *Settings → Secrets and variables → Actions* jika ingin menanam Public Key lisensi resmi Anda.
3. Buka tab **Actions** → pilih workflow **Build Windows Installer (.exe)** → klik **Run workflow**.
4. Setelah selesai (~2–3 menit), unduh artifact **`TokoKu-POS-Windows-Installer`** berisi:
   - `TokoKu-POS-Setup-v1.0.0-win64.exe` (Installer Windows resmi Next → Next → Finish)
   - `TokoKu-POS-Portable-v1.0.0-win64.zip` (Versi portable tanpa install)

---

## Cara 2 — Build Langsung di Komputer Windows
Prasyarat di PC build (bukan PC kasir): **Node.js 20+** dan **[Inno Setup 6](https://jrsoftware.org/isinfo.php)**.

```powershell
cd installer-windows
powershell -ExecutionPolicy Bypass -File .\build-windows.ps1 -Version 1.0.0 -CreatePortableZip
```

Hasil build tersimpan di `installer-windows\dist\`:
- `TokoKu-POS-Setup-v1.0.0-win64.exe`
- `TokoKu-POS-Portable-v1.0.0-win64.zip`

---

## Cara 3 — Build Paket Portable Windows Langsung dari Mac (Untuk Tes Cepat)
Jika ingin langsung menguji di PC Windows hari ini tanpa menunggu GitHub Actions:

```bash
chmod +x installer-windows/build-portable-from-mac.sh
./installer-windows/build-portable-from-mac.sh 1.0.0
```

Salin `installer-windows/dist/TokoKu-POS-Portable-v1.0.0-win64.zip` ke PC Windows → ekstrak → klik 2× **`TokoKu-POS.vbs`** (atau jalankan **`Buat-Shortcut-Desktop.bat`** untuk membuat ikon di Desktop).
- Untuk mode **Multi-Kasir LAN (2–5 PC)** di versi Portable: jalankan **`Buka-Firewall-LAN.bat`** di PC Server Utama, lalu di PC Kasir 2–5 jalankan **`Hubungkan-Kasir-Client.bat`** dan masukkan IP PC Server.

> **Catatan Windows:** PHP 8.4 Windows memerlukan **Microsoft Visual C++ 2015–2022 Redistributable (x64)** — sudah terpasang otomatis di hampir semua Windows 10/11 modern. Jika muncul pesan `VCRUNTIME140.dll was not found`, install `vc_redist.x64.exe` resmi dari Microsoft.
