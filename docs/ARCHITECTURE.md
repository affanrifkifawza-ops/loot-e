# Arsitektur, Kontrak Data, & Aturan Bisnis (Loot-E)

Dokumen ini merangkum arsitektur aplikasi, peta halaman, skema 15 tabel database, kontrak kolom JSON, serta aturan bisnis inti (*Non-Negotiable Business Rules*) Loot-E.

---

## 1. Model Peran Pengguna (Single User Role C2C)

Loot-E menggunakan satu peran akun publik (`peran = 'user'`) sehingga setiap pengguna dapat bertindak sebagai pembeli sekaligus penjual setelah lolos verifikasi:

| Peran & Status | Kapabilitas |
| :--- | :--- |
| **`user` (`is_verified = 0`)** | Browsing katalog, pencarian, simulasi *Anti-Bottleneck*, keranjang, *Buy Now*, mengajukan *Nego*, melacak pesanan, retur, chat, dan memberi ulasan. Belum dapat mengunggah produk atau mengajukan barter. |
| **`user` (`is_verified = 1`)** | Seluruh hak pembeli ditambah manajemen katalog toko (`upload_produk.php`, `katalog.php`, `dashboard_seller.php`), pengajuan/respons *Barter*, respons *Nego*, kelola pengiriman (`pengiriman_saya.php`), dan tinjauan retur (`kelola_return.php`). |
| **`admin` (`peran = 'admin'`)** | Terisolasi dari transaksi C2C (`blockAdminAccess()`). Mengelola pengguna & persetujuan verifikasi seller, kategori, moderasi/takedown produk, pemantauan pesanan & pencairan dana *Escrow*, serta moderasi ulasan di `admin/`. |

---

## 2. Peta Modul & Arsitektur Front-Controller

Loot-E menggunakan **Front-Controller Router ringan (`index.php` + `.htaccess`)**: di root hanya terdapat satu file `index.php` yang memetakan URL bersih (mis. `/checkout.php`, `/detail_produk.php?id=1`) secara transparan ke berkas halaman yang dikelompokkan rapi di dalam `pages/` dan `api/`:

- **Publik & Eksplorasi (`pages/public/`):** `home.php` (rute `/index.php`), `landingpage.php`, `categories.php`, `search.php`, `detail_produk.php`, `profile_publik.php`, `help.php`, serta rute `/pc-checker.php` -> `pc-checker/index.php`.
- **Autentikasi (`pages/auth/` & `includes/`):** `login.php`, `register.php`, dan rute `/auth.php?action=logout` -> `includes/auth.php`.
- **Akun & Profil (`pages/account/`):** `profile.php`, `edit_profile.php`, `alamat_user.php`, `keamanan_akun.php`, `verifikasi_akun.php`, `notifikasi_page.php`.
- **Keranjang, Checkout & Pesanan Pembeli (`pages/buyer/`):** `cart.php`, `checkout.php`, `konfirmasi_order.php`, `pesanan.php`, `detail_pesanan.php`, `lacak_pesanan.php`, `aju_pengembalian.php`.
- **Manajemen Toko Seller (`pages/seller/`):** `dashboard_seller.php`, `katalog.php`, `upload_produk.php`, `pengiriman_saya.php`, `kelola_return.php`, `detail_return.php`.
- **Negosiasi (`pages/nego/`):** `nego_buyer.php`, `pengajuan_nego.php`, `status_negosiasi.php`.
- **Barter M-to-N (`pages/barter/`):** `form_barter.php`, `barter_buyer.php`, `pengajuan_barter.php`, `status_barter.php`.
- **Komunikasi Real-Time (`pages/chat/` & `api/`):** `pages/chat/chat.php` dan `api/chat_api.php`.
- **Panel Admin (`admin/`):** `index.php`, `pengguna.php`, `kategori.php`, `produk.php`, `transaksi.php`, `ulasan.php`.

### Modul Backend (`includes/` & `config/`)

- `includes/auth.php`: Inisialisasi `LOOTE_ROOT`, session cookie aman, sinkronisasi status akun/suspend, guard `requireAuth()` / `blockAdminAccess()`, dan `sanitizeInternalRedirect()`.
- `config/koneksi.php`: Koneksi PDO MySQL dengan dukungan override `config/config.local.php` & variabel environment `LOOTE_DB_*`.
- `config/helpers.php`: Facade pemuat seluruh helper domain di `includes/`.
- `includes/format_helper.php`: Format Rupiah, ikon kategori, badge kondisi, serta parser JSON `produk.deskripsi`, `pengguna.alamat`, dan `pengguna.info_rekening`.
- `includes/schema_helper.php`: Guard migrasi skema idempoten lintas versi database lokal.
- `includes/nego_helper.php`: Mesin perhitungan tier kelipatan dan koridor *counter-offer* negosiasi.
- `includes/barter_helper.php`: Logika bundle M-to-N, koridor *NetCash*, kunci stok atomik, *Dual-Checkout*, dan sinkronisasi kedaluwarsa barter.
- `includes/upload_helper.php`: Validasi MIME asli (`finfo` + `getimagesize`), penyimpanan foto profil, dan pembersihan berkas.
- `includes/notification_helper.php`: Agregator notifikasi terpadu (negosiasi, barter, pesanan/pengiriman, sistem/verifikasi).
- `includes/chat_helper.php`: Backend ruang percakapan, lampiran chat, indikator online, dan bot asisten toko.
- `includes/review_handler.php`: Penyimpanan ulasan per produk beserta unggah foto ulasan.

---

## 3. Ringkasan Skema Database (15 Tabel di `db/db_loote.sql`)

1. **`pengguna`**: Akun user/admin, kredensial bcrypt, profil toko, alamat JSON, NIK 16 digit, rekening JSON, `status_verifikasi` (`belum`, `menunggu`, `disetujui`, `ditolak`), dan `status_akun` (`aktif`, `nonaktif`).
2. **`kategori`**: Master kategori produk elektronik & hardware PC.
3. **`produk`**: Listing barang (`harga`, `stok`, `kondisi`, `deskripsi` JSON, `bisa_nego`, `bisa_barter`, `status_produk`: `tersedia`/`draft`/`nonaktif`/`habis`, serta flag moderasi `dinonaktifkan_admin`).
4. **`produk_foto`**: Galeri multi-foto produk terurut (`id_produk`, `path_foto`, `urutan`).
5. **`keranjang`**: Item keranjang belanja pembeli (`UNIQUE (id_pembeli, id_produk)`).
6. **`negosiasi`**: Sesi tawar harga paralel (`pending`, `counter_offer`, `diterima`, `ditolak`, `expired`, `gagal`) dengan `batas_waktu` 30 menit.
7. **`riwayat_negosiasi`**: Log putaran tawaran harga pembeli dan penjual.
8. **`barter`**: Header sesi tukar-tambah dua arah (`penanggung_dana_deal`: `tidak_ada`/`pembeli`/`penjual`, `tambah_dana_deal`, `stok_ditahan`, `batas_waktu`).
9. **`barter_item`**: Rincian item bundle M-to-N per sisi (`sisi`: `diincar` milik penjual / `ditawarkan` milik pembeli, maks. 3 produk berbeda per sisi + `kuantitas`).
10. **`riwayat_barter`**: Log putaran tawar balik barter beserta `snapshot_items` JSON.
11. **`pesanan`**: Transaksi pesanan (`beli_langsung`, `hasil_nego`, `hasil_barter`), rincian ongkir/biaya layanan/proteksi, `status_pesanan` (`menunggu_pembayaran`, `dibayar`, `dikirim`, `selesai`, `dibatalkan`), dan `status_escrow` (`ditahan`, `siap_dicairkan`, `dicairkan`, `dikembalikan`).
12. **`detail_pesanan`**: Item produk dan harga satuan di dalam satu pesanan.
13. **`ulasan`**: Rating (1-5), komentar, dan JSON foto ulasan (`UNIQUE (id_pesanan, id_produk)`).
14. **`pengembalian`** & **`pengembalian_bukti`**: Pengajuan retur pesanan beserta bukti foto/video unboxing (`status`: `menunggu_tinjauan`, `disetujui`, `ditolak`, `selesai`, dan `alasan_tolak`).
15. **`percakapan`** & **`pesan`**: Ruang chat per pasangan pembeli-penjual beserta pesan teks, lampiran, status baca, dan penanda `is_bot`.

---

## 4. Kontrak Data JSON

### a. `produk.deskripsi` (3 Tab Detail Produk)
Disimpan melalui `json_encode($payload, JSON_UNESCAPED_UNICODE)` dan dibaca dengan `parseDeskripsiProduk()` (memiliki fallback aman untuk teks biasa):
```json
{
  "ringkasan": "Narasi kondisi umum produk",
  "spesifikasi": [
    { "label": "Socket", "nilai": "AM4" },
    { "label": "TDP", "nilai": "65 W" }
  ],
  "riwayat": {
    "fisik": "Mulus 95%",
    "fungsi": "Normal 100%",
    "lama_pakai": "1 tahun",
    "servis": "Belum pernah servis",
    "minus": "Tidak ada",
    "kelengkapan": "Fullset Box Original"
  }
}
```
*Catatan:* Pencarian kata kunci di `search.php` hanya mencocokkan `produk.nama_produk` dan `kategori.nama_kategori` agar hasil tidak tercemar isi JSON deskripsi. Filter kondisi memakai opsi baku (`Baru`, `Bekas - Seperti Baru`, `Bekas - Mulus`, `Bekas - Ada Minus`).

### b. `pengguna.alamat` & `pesanan.alamat_kirim`
Dibaca menggunakan `parseAlamatPengguna()` dan `formatAlamatRingkas()`:
```json
{
  "nama_penerima": "Nama Penerima",
  "telepon": "081234567890",
  "provinsi": "Jawa Barat",
  "kota": "Kota Bandung",
  "kecamatan": "Coblong",
  "kelurahan": "Dago",
  "kode_pos": "40135",
  "alamat_lengkap": "Jl. Ir. H. Juanda No. 10",
  "detail_tambahan": "Patokan dekat kampus"
}
```

### c. `pengguna.info_rekening`
Dibaca menggunakan `parseRekeningPengguna()` dan `formatRekeningRingkas()`:
```json
{
  "nama_bank": "BCA",
  "nama_pemilik": "Nama Sesuai Rekening",
  "nomor_rekening": "1234567890"
}
```

---

## 5. Critical Business Rules (Non-Negotiable)

1. **BR-01 (Anti Self-Transaction):** Pengguna dilarang membeli, menawar harga, atau mengajukan barter pada produk miliknya sendiri (`produk.id_penjual === $_SESSION['user_id']`).
2. **BR-02 (Atomic Stock Reservation & Auto-Habis):**
   - Selama sesi *Nego* atau *Barter* masih berstatus `pending` / `counter_offer`, stok **tidak dikunci** (penawaran paralel terbuka).
   - Pemotongan stok terjadi secara atomik (`SELECT ... FOR UPDATE`) saat pesanan *Buy Now* / *Hasil Nego* dibuat, atau tepat saat kesepakatan *Barter* diterima (`stok_ditahan = 1` pada seluruh produk di kedua sisi `barter_item`).
   - Produk tetap `tersedia` selama sisa `stok > 0`, dan otomatis berubah ke `habis` saat `stok == 0`. Pembatalan pesanan atau kedaluwarsa *Dual-Checkout* 1 jam memulihkan stok dan mengembalikan status `habis` ke `tersedia`.
3. **BR-03 (Auto-Fail Competing Offers):** Setiap kali stok produk berkurang atau produk dinonaktifkan (oleh seller maupun takedown admin), seluruh sesi `negosiasi` dan `barter` aktif lain yang membutuhkan kuantitas melebihi sisa stok otomatis ditutup ke status `gagal` (tanpa memotong kuota pengajuan harian pembeli).
4. **BR-04 (Verified Seller & Admin Moderation Gate):** Seluruh aksi seller wajib memvalidasi `is_verified === 1` di sisi backend PHP (`syncAuthSessionStatus()` otomatis menyinkronkan pencabutan verifikasi atau suspend akun oleh admin). Produk dengan `dinonaktifkan_admin = 1` tidak dapat diaktifkan ulang secara sepihak oleh seller.
5. **BR-05 (Review Integrity):** Ulasan hanya dapat dikirim oleh pembeli pemilik pesanan jika `status_pesanan === 'selesai'` dan dibatasi maksimal 1 ulasan per produk per pesanan (`uq_ulasan_pesanan_produk`).
