# Design: Aplikasi Kasir Desktop

Acuan: mockup "Desain layar kasir POS" (putih-hijau, sidebar, kategori, grid produk, panel pesanan).

## 1. Prinsip
Cepat dipakai dengan keyboard dan scanner, total mudah terbaca, tampilan bersih.

## 2. Warna
| Token | Nilai | Pakai |
|---|---|---|
| --primary | #22C55E | tombol utama, kategori, garis menu aktif (teks #052E16) |
| --primary-text | #15803D | logo dan teks hijau di latar putih |
| --pink | #FF4D9D | tombol Cetak, kategori (teks #2A0014) |
| --primary-soft | #DCFCE7 | latar menu/kategori aktif |
| --tile | #86EFAC, #FF99C8, #FFB366 | placeholder gambar produk |
| --accent | #FF8A1F | tombol Tahan, kategori (teks #2A1300) |
| --danger | #B3261E | void, hapus |
| --bg | #FFFFFF | latar |
| --border | #E0E8E3 | garis dan kartu |
| --text | #17211B | teks utama |
| --muted | #56655C | teks tambahan |

## 3. Tipografi
Plus Jakarta Sans (font disertakan di aplikasi agar tampil offline), cadangan sans-serif.
Ukuran: 12 keterangan, 14 isi, 20 judul dan total. Berat 400, 600, 800.

## 4. Layout (acuan 1440×900, minimal 1366×768)
| Area | Lebar | Isi |
|---|---|---|
| Sidebar | 220 px | logo, menu sesuai permission |
| Utama | fleksibel | pencarian, user/shift, kategori, grid produk |
| Panel pesanan | 340 px | item, subtotal, diskon, PPN, total, aksi |

Daftar item dan grid produk bergulir sendiri; total dan tombol Bayar selalu terlihat.

## 5. Komponen
- **Menu aktif:** latar primary-soft, teks #166534, garis kanan 4 px.
- **Pencarian:** tinggi 48 px, radius 10, fokus otomatis.
- **Kategori:** tinggi 84 px, radius 14, warna bergantian hijau, pink, oranye.
- **Kartu produk:** radius 22, gambar atau inisial, nama, harga, stok, tombol Tambah.
- **Tombol:** tinggi 44–54 px, bentuk pil.
- **Item pesanan:** nama, jumlah × harga, total; bisa ubah jumlah dan hapus.
- **Tabel** (produk, stok, riwayat): pencarian, filter, 50 baris per halaman.
- **Dialog bayar:** pilih metode, nominal cepat, sisa tagihan, kembalian besar.

## 6. Menu
Dashboard; Transaksi (Kasir, Riwayat); Master (Produk, Kategori, Pelanggan, Supplier); Inventori (Stok, Pembelian); Keuangan (Pengeluaran, Laporan); Pengaturan (Toko, User, Pembayaran, Struk/Printer, Backup, Lisensi).

## 7. Keadaan dan aksesibilitas
- Sediakan tampilan kosong, memuat, dan gagal (mis. printer tidak tersambung).
- Barcode tidak ditemukan: notifikasi jelas, fokus kembali ke pencarian.
- Stok menipis diberi teks, bukan warna saja.
- Semua aksi kasir bisa lewat keyboard, fokus terlihat.
- Shortcut: F2 cari, F4 tahan, F9 bayar, Esc tutup.

## 8. Identitas
Pakai nama, logo, dan ikon sendiri.
