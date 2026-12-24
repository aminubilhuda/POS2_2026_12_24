# PRD: Aplikasi Kasir (POS) Desktop

Nama produk: belum ditentukan ("TokoKu" hanya nama sementara di mockup).
Versi dokumen: 1.0, 23 Desember 2026.

## 1. Tujuan
Aplikasi kasir Windows untuk toko retail, warung, dan minimarket. Bekerja offline, mudah dipasang pembeli, dan akan dijual.

## 2. Target dan asumsi
- Pengguna: Owner, Admin, Kasir, Gudang.
- Versi 1: satu toko, satu PC. **(Asumsi, perlu diputuskan.)**
- Kapasitas: minimal 10.000 produk.
- Bahasa antarmuka: Indonesia. Mata uang: Rupiah.

## 3. Teknologi
| Bagian | Pilihan |
|---|---|
| Backend | Laravel 13 (REST API), Sanctum |
| Frontend | Vue 3, Vite, Pinia, Vue Router |
| Database | SQLite |
| Kemasan | NativePHP Desktop (installer Windows) |
| Role | spatie/laravel-permission |
| Struk | ESC/POS, kertas 58/80 mm |

Jika nanti perlu banyak kasir lewat LAN, pindah ke MariaDB dengan installer server sendiri. Karena itu hindari query khusus SQLite.

Uji build installer dan cetak struk pada minggu pertama.

## 4. Cakupan
**Versi 1:** login dan RBAC, produk, kategori, satuan, impor/ekspor Excel, kasir, pembayaran, tahan transaksi, diskon, PPN, pembulatan, retur dan void, stok dan opname, pembelian, supplier, pelanggan dan piutang, shift, pengeluaran, riwayat, laporan, struk dan printer, backup, lisensi.

**Versi berikutnya:** bahan baku, konsinyasi, reservasi, poin member, harga grosir bertingkat, batch dan kedaluwarsa, cetak label barcode, log aktivitas lengkap, layar pelanggan, QRIS dinamis, multi kasir, multi cabang, cloud.

## 5. Hak akses
| Fitur | Permission | Owner | Admin | Kasir | Gudang |
|---|---|:-:|:-:|:-:|:-:|
| Transaksi | sale.create | ✓ | ✓ | ✓ | |
| Riwayat | sale.view | ✓ | ✓ | miliknya | |
| Retur/void | sale.refund | ✓ | ✓ | | |
| Produk dan kategori | product.manage | ✓ | ✓ | | |
| Pelanggan | customer.manage | ✓ | ✓ | ✓ | |
| Supplier | supplier.manage | ✓ | ✓ | | |
| Stok, opname, pembelian | stock.manage | ✓ | ✓ | | ✓ |
| Pengeluaran | expense.manage | ✓ | ✓ | | |
| Laporan | report.view | ✓ | | | |
| User, pengaturan, backup | setting.manage | ✓ | | | |

Hak akses dicek di server berdasarkan permission, bukan nama role.

## 6. Kebutuhan fungsional
### 6.1 Dashboard
Identitas toko dan user, peringatan backup, tombol buka shift, ringkasan hari ini (penjualan, jumlah transaksi, stok menipis, pengeluaran).

### 6.2 Produk
- Barcode unik, nama, kategori, harga beli, harga jual per satuan (pcs, dus) beserta isinya, stok, stok minimum.
- Impor Excel: validasi per baris, tampilkan baris yang gagal, diproses bertahap.

### 6.3 Kasir
- Shift harus dibuka dengan modal awal sebelum transaksi.
- Scan barcode (Enter) atau cari nama. Ubah jumlah dan satuan.
- Diskon per item atau per nota. PPN bisa diaktifkan (default mati), tarif bisa diubah. Pembulatan bisa diatur.
- Tahan dan lanjutkan transaksi.
- Shortcut: F2 cari, F4 tahan, F9 bayar, Esc tutup dialog.

### 6.4 Pembayaran
- Tunai, QRIS statis, transfer bank, debit/kredit (dicatat saja), piutang.
- Split payment. Metode bisa diaktifkan atau dimatikan.
- QRIS dan transfer dikonfirmasi manual oleh kasir.
- Piutang wajib memilih pelanggan, dengan batas dan jatuh tempo.

### 6.5 Retur dan void
Wajib ada alasan dan persetujuan Owner/Admin. Data transaksi tidak dihapus; stok dan laporan disesuaikan.

### 6.6 Stok dan pembelian
Semua perubahan stok dicatat di riwayat. Pembelian menambah stok. Opname bisa per kategori.

### 6.7 Shift dan laporan
- Tutup shift: total per metode, hanya tunai yang dicocokkan dengan uang laci.
- Laporan: penjualan, laba rugi, produk terlaris, stok, pengeluaran, piutang. Ekspor Excel.

### 6.8 Struk, printer, backup
- Logo, catatan kaki, cetak ulang, buka laci uang.
- Backup otomatis harian ke flashdisk atau drive lain. Restore harus teruji. Backup sebelum migration saat update.

### 6.9 Lisensi dan setup
- Setup awal: nama toko, akun Owner, printer.
- Kode aktivasi ditandatangani Ed25519, terikat ID perangkat. Aplikasi hanya menyimpan public key.
- Demo 14 hari. Ada prosedur pindah perangkat.

## 7. Struktur database
| Tabel | Kolom utama |
|---|---|
| users | name, username, password, is_active |
| categories | name |
| products | category_id, barcode (unique), name, cost_price, stock, min_stock |
| product_units | product_id, name, qty_per_unit, sell_price |
| customers | name, phone, credit_limit |
| suppliers | name, phone, address |
| purchases, purchase_items | supplier_id, product_id, qty, cost |
| shifts | user_id, opening_cash, closing_cash, opened_at, closed_at |
| sales | number, shift_id, user_id, customer_id, subtotal, discount, tax, rounding, total, status |
| sale_items | sale_id, product_id, unit_name, qty, qty_per_unit, price, cost_price, discount |
| payment_methods | name, type, detail (JSON), is_active, sort |
| sale_payments | sale_id, payment_method_id, amount, reference, due_date |
| returns, return_items | sale_id, approved_by, reason, qty |
| stock_movements | product_id, type, qty, reference, user_id |
| expenses | user_id, shift_id, amount, note |
| settings | key, value |

Tabel role dan permission dibuat oleh Spatie.

Aturan: uang disimpan sebagai integer Rupiah. Harga jual dan beli disalin ke sale_items. Penjualan, pembayaran, dan stok disimpan dalam satu database transaction.

## 8. Kebutuhan non-fungsional (target)
- Cari/scan produk di bawah 300 ms pada 10.000 produk.
- Maksimal 50 hasil per halaman; index pada barcode dan name.
- Semua fitur versi 1 jalan tanpa internet.
- Password di-hash; API hanya menerima akses dari PC itu sendiri.
- Data tidak rusak atau dobel bila aplikasi mati saat menyimpan.

## 9. Urutan pengerjaan
1. Proyek, uji installer dan printer.
2. Login, RBAC, kategori, produk, impor Excel.
3. Shift, kasir, pembayaran, struk.
4. Stok, pembelian, retur/void.
5. Pelanggan, piutang, pengeluaran, laporan.
6. Backup, lisensi, setup awal, uji di toko.

## 10. Kriteria selesai versi 1
- Installer jalan di PC Windows bersih.
- Impor 10.000 produk berhasil.
- Buka shift, jual, bayar split, cetak, retur, tutup shift: angka kas dan stok cocok.
- Restore backup berhasil.
- Kasir tidak bisa mengakses fitur terlarang lewat API.

## 11. Belum diputuskan
- Satu PC atau multi kasir.
- Nama dan logo produk.
- Versi Windows minimal.
- Model harga lisensi.
