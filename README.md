# Loot-E: Electronics & PC Hardware C2C Marketplace

**Loot-E** (*Find Better, Trade Smarter*) adalah platform marketplace *Customer-to-Customer* (C2C) untuk jual-beli dan tukar-tambah (*barter*) komponen PC serta perangkat elektronik baru maupun bekas, dilengkapi sistem Rekening Bersama (*Escrow*), negosiasi koridor harga, barter multi-item dua arah (*M-to-N Dual-Checkout*), chat real-time pembeli-penjual, dan *Smart Anti-Bottleneck PC Checker*.

## Tech Stack

- **Backend:** PHP 8.1+ Native (modular prosedural, PDO MySQL dengan prepared statements)
- **Database:** MySQL 8.0+ / MariaDB 10.4+ (`utf8mb4_unicode_ci`, 15 tabel)
- **Frontend:** HTML5, Tailwind CSS v3 (CDN), Phosphor Icons Web, Vanilla JavaScript
- **PDF Engine:** `dompdf/dompdf` (`^3.1`) via Composer untuk unduh Invoice PDF

## Struktur Direktori

```text
loot-e/
├── index.php               # Satu-satunya Front-Controller Router di root
├── admin/                  # Panel Admin (dashboard, pengguna, kategori, produk, transaksi/escrow, ulasan)
│   └── includes/           # Bootstrap auth/CSRF admin & layout template
├── api/                    # Endpoint JSON (chat_api.php)
├── assets/                 # Aset statis publik (logo, hero banner, QRIS, tooltip JS, font TTF invoice)
├── components/             # Komponen UI reusable (navbar, footer, product_card, sidebar akun, modal)
├── config/                 # Koneksi PDO (koneksi.php), template override lokal, & loader helper
├── db/                     # Skema SQL lengkap & data seeder (db_loote.sql)
├── docs/                   # Dokumentasi teknis inti untuk pengembangan & deployment
├── includes/               # Modul logika bisnis backend (auth, format, schema, nego, barter, upload, notif, chat, review)
├── pages/                  # Seluruh halaman aplikasi yang dikelompokkan rapi per domain fitur:
│   ├── public/             # home, landingpage, categories, search, detail_produk, profile_publik, help
│   ├── auth/               # login, register
│   ├── account/            # profile, edit_profile, alamat_user, keamanan_akun, verifikasi_akun, notifikasi_page
│   ├── buyer/              # cart, checkout, konfirmasi_order, pesanan, detail_pesanan, lacak_pesanan, aju_pengembalian
│   ├── seller/             # dashboard_seller, katalog, upload_produk, pengiriman_saya, kelola_return, detail_return
│   ├── nego/               # nego_buyer, pengajuan_nego, status_negosiasi
│   ├── barter/             # form_barter, barter_buyer, pengajuan_barter, status_barter
│   └── chat/               # chat
├── pc-checker/             # Modul Anti-Bottleneck & Compatibility Checker (assets, fixtures, lib, views, tests)
├── uploads/                # Direktori penyimpanan file unggahan user (gitignored, dilindungi .htaccess)
└── vendor/                 # Dependensi Composer (Dompdf)
```

## Instalasi Lokal (Laragon / XAMPP)

1. Letakkan repositori di dalam web root (contoh: `c:\laragon\www\loot-e`).
2. Pastikan layanan **Apache/Nginx** dan **MySQL/MariaDB** aktif.
3. Impor berkas `db/db_loote.sql` melalui phpMyAdmin atau CLI MySQL (`db_loote` otomatis dibuat).
4. *(Opsional)* Jika kredensial MySQL lokal berbeda dari `localhost` / `root` / password kosong, salin `config/config.local.example.php` menjadi `config/config.local.php` dan sesuaikan nilainya.
5. Buka `http://localhost/loot-e/landingpage.php` di browser.

## Akun Seeder (Khusus Pengembangan Lokal)

Seluruh akun seeder menggunakan kata sandi: `password`

| Peran | Email | Status Seller | Kegunaan Uji |
| :--- | :--- | :--- | :--- |
| **Admin** | `admin@loote.com` | N/A | Akses penuh ke `admin/index.php` (verifikasi seller, moderasi, pencairan Escrow) |
| **Verified Seller** | `toko.demo@loote.com` | `disetujui` (`is_verified = 1`) | Toko demo lengkap dengan 20 listing produk siap transaksi |
| **Verified Seller** | `seller@loote.com` | `disetujui` (`is_verified = 1`) | Toko resmi demo (8 produk komponen & gadget) |
| **Verified Seller** | `ujang@gmail.com` | `disetujui` (`is_verified = 1`) | Akun kedua untuk uji tawar-menawar & barter M-to-N dua arah |
| **Regular User** | `rizky@gmail.com` | `belum` (`is_verified = 0`) | Pengujian alur pembeli & pengajuan verifikasi seller |

> **Penting sebelum produksi:** Hapus atau ganti password seluruh akun seeder di atas sebelum membuka akses publik.

## Pengujian Cepat

```powershell
# Uji sintaks seluruh file PHP aplikasi
Get-ChildItem -Recurse -Filter *.php | Where-Object { $_.FullName -notmatch '\\vendor\\' } | ForEach-Object { php -l $_.FullName }

# Jalankan unit test modul Anti-Bottleneck PC Checker
php pc-checker/tests/evaluate.php
php pc-checker/tests/analysis.php
php pc-checker/tests/cart.php
php pc-checker/tests/market-specs.php
```

## Dokumentasi Lanjutan

- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md): Peta rute halaman, skema 15 tabel, kontrak data JSON, dan *Critical Business Rules* (`BR-01` s.d. `BR-05`).
- [`docs/BUSINESS_FLOWS.md`](docs/BUSINESS_FLOWS.md): Aturan teknis Negosiasi Harga, Barter Dua Arah M-to-N & Dual-Checkout, Escrow/Retur, Chat, dan PC Checker.
- [`docs/UI_GUIDELINES.md`](docs/UI_GUIDELINES.md): Panduan Design System, komponen UI reusable, dan konvensi kode frontend/backend.
- [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md): Panduan konfigurasi environment, keamanan `.htaccess`, dan checklist deploy produksi.
