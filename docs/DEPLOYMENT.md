# Panduan Merge ke `main` & Deployment Produksi (Loot-E)

Dokumen ini memuat daftar periksa teknis sebelum menggabungkan branch `develop` ke `main` dan men-deploy Loot-E ke server produksi (VPS Linux, cPanel/Shared Hosting, atau Cloud).

---

## 1. Prasyarat Server Produksi

- **PHP:** Versi `8.1`, `8.2`, atau `8.3` dengan ekstensi aktif:
  - `pdo_mysql`, `mbstring`, `json`, `fileinfo`, `gd`, `dom`, `xml` (dibutuhkan oleh upload gambar & Dompdf).
- **Database:** MySQL `8.0+` atau MariaDB `10.4+` (skema telah kompatibel menggunakan `utf8mb4_unicode_ci`).
- **Web Server:**
  - **Apache** dengan `mod_rewrite` dan `AllowOverride All` agar proteksi `.htaccess` aktif penuh, **atau**
  - **Nginx** + PHP-FPM dengan blok lokasi setara (lihat bagian 4).
- **Composer:** Digunakan saat build/deploy apabila folder `vendor/` diinstal ulang (`composer install --no-dev --optimize-autoloader`).

---

## 2. Langkah Deployment

### Langkah 1: Siapkan Database
1. Buat database baru dan user MySQL khusus aplikasi (cukup hak akses `SELECT, INSERT, UPDATE, DELETE`; hak DDL `ALTER/CREATE` tidak wajib di produksi karena seluruh 15 tabel sudah lengkap di `db/db_loote.sql`).
2. Impor `db/db_loote.sql` (sesuaikan nama database pada baris `CREATE DATABASE` / `USE` bila hosting menetapkan prefix nama DB).
3. **Keamanan Data Awal:** Segera hapus akun demo seeder (`seller@loote.com`, `rizky@gmail.com`, `ujang@gmail.com`, `toko.demo@loote.com`) dan **ganti email serta password `admin@loote.com`** dengan password kuat sebelum produksi dibuka ke publik!

### Langkah 2: Konfigurasi Koneksi Produksi (`config/config.local.php`)
Jangan mengedit kredensial produksi langsung di `config/koneksi.php` agar tidak ter-commit ke Git. Salin `config/config.local.example.php` menjadi `config/config.local.php` (otomatis diabaikan oleh `.gitignore`):

```php
<?php
return [
    'app_env' => 'production', // Mematikan display_errors di layar publik
    'db_host' => '127.0.0.1',
    'db_port' => 3306,
    'db_name' => 'nama_db_produksi',
    'db_user' => 'user_db_produksi',
    'db_pass' => 'password_kuat_produksi',
];
```
*(Alternatif Container/PaaS: setel variabel environment `LOOTE_APP_ENV`, `LOOTE_DB_HOST`, `LOOTE_DB_PORT`, `LOOTE_DB_NAME`, `LOOTE_DB_USER`, `LOOTE_DB_PASS`).*

### Langkah 3: Izin Direktori `uploads/` & Cache PDF
1. Pastikan folder `uploads/` beserta subfoldernya (`produk/`, `profil/`, `ulasan/`, `pengembalian/`, `chat/`) dapat ditulis oleh user PHP/Web Server (`chmod 755` atau `775`, kepemilikan `www-data`).
2. Pastikan `uploads/.htaccess` tetap berada di dalam `uploads/` agar berkas yang diunggah tidak pernah dapat dieksekusi sebagai script PHP.
3. Cache metrik font Dompdf otomatis ditulis ke direktori sementara OS (`sys_get_temp_dir()/loote_dompdf_fonts`), sehingga folder kode sumber aplikasi (`assets/fonts/`) aman dibiarkan *read-only*.

---

## 3. Verifikasi Keamanan Pasca-Deploy

Setelah aplikasi mengudara lewat HTTPS, uji URL berikut di browser dan pastikan **semuanya ditolak (`403 Forbidden`)**:

- `https://domain-anda.com/db/db_loote.sql`
- `https://domain-anda.com/config/koneksi.php`
- `https://domain-anda.com/includes/barter_helper.php`
- `https://domain-anda.com/pages/buyer/checkout.php`
- `https://domain-anda.com/api/chat_api.php`
- `https://domain-anda.com/composer.json`
- `https://domain-anda.com/README.md`
- `https://domain-anda.com/pc-checker/fixtures/hardware.json`

Pastikan juga URL publik berikut berjalan normal (`200 OK`):
- `https://domain-anda.com/landingpage.php`
- `https://domain-anda.com/login.php`
- `https://domain-anda.com/help.php`

---

## 4. Catatan Tambahan untuk Nginx

Jika men-deploy di **Nginx** (yang tidak membaca `.htaccess`), tambahkan aturan berikut di dalam blok `server {}` Nginx Anda:

```nginx
location ~ ^/(config|db|includes|docs|vendor|pages|api|admin/includes|pc-checker/(lib|tests|fixtures))/ {
    deny all;
    return 403;
}

location ~* (\.(sql|md|lock|ufm)|composer\.json|^\.) {
    deny all;
    return 403;
}

location ~* ^/uploads/.*\.(php|phtml|phar|pl|py|cgi|sh)$ {
    deny all;
    return 403;
}

# Front-Controller Router untuk seluruh URL halaman top-level (*.php)
location ~ ^/[A-Za-z0-9_-]+\.php$ {
    try_files $uri /index.php?$query_string;
}
```
