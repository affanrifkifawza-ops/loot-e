# Panduan UI, Design System, & Konvensi Kode (Loot-E)

Dokumen ini adalah acuan ringkas untuk menjaga konsistensi tampilan dan kualitas kode saat menambah atau memodifikasi halaman di Loot-E.

---

## 1. Identitas Visual & Palet Warna

Loot-E mengusung gaya **Modern Industrial-Tech Marketplace** dengan kontras tegas antara kuning aksen brand dan hitam arang di atas permukaan kartu putih bersih.

| Token Tailwind | Nilai HEX | Penggunaan Utama |
| :--- | :--- | :--- |
| `brand-yellow` / `ye` | `#FFC914` | CTA primer, aksen huruf "E" pada `Loot-E`, indikator tab aktif, focus ring, highlight utama |
| `brand-dark` / `ch` | `#272727` | Navbar floating/sticky, footer, tombol aksi gelap ("Beli Sekarang"), teks utama kontras tinggi |
| Page Background | `#F4F5F7` / `#F8F9FA` | Latar halaman aplikasi di bawah kartu putih (`#FFFFFF`) |
| Warm Amber Badge | `bg-[#FFF8E1]` `text-[#92400E]` | Badge kondisi bekas, indikator Bisa Nego / Bisa Barter, status menunggu tindakan |
| Emerald Badge | `bg-emerald-50` `text-emerald-700` | Badge kondisi `Baru`, status terverifikasi, transaksi lunas/selesai |
| Red / Rose Alert | `bg-red-50` `text-red-700` | Pesan galat validasi, penolakan, pembatalan, atau status suspend |

- **Kontras Aksesibilitas:** Seluruh teks wajib memenuhi standar WCAG AA (`>= 4.5:1` untuk teks normal). Jangan menaruh teks putih di atas latar `#FFC914`; gunakan selalu teks `#272727` / `text-gray-900` di atas tombol kuning.

---

## 2. Tipografi & Sistem Ikon

- **Font Utama:** `Plus Jakarta Sans` (`400`, `500`, `600`, `700`, `800`) dari Google Fonts.
- **Library Ikon Resmi:** **Phosphor Icons Web** (`https://unpkg.com/@phosphor-icons/web`).
  - Ikon outline: `<i class="ph ph-shopping-cart"></i>`
  - Ikon filled: `<i class="ph-fill ph-star text-amber-400"></i>`
  - Ikon kategori produk **wajib** memakai helper `kategoriIcon($namaKategori)` dari `includes/format_helper.php`.
  - Jangan mencampur library ikon lain (FontAwesome/Lucide) atau memakai emoji untuk kontrol UI.

---

## 3. Komponen UI Reusable (`components/`)

Gunakan komponen berikut agar perilaku navigasi, kartu, dan dialog tetap seragam:

- `components/navbar.php`: Navbar utama setelah login (floating pill di desktop + pop-up notifikasi terpadu + tooltip `assets/nav-tooltip.js`).
- `components/navbar_landing.php`: Navbar publik untuk pengunjung belum login (`landingpage.php`, `help.php`).
- `components/footer.php`: Footer aplikasi + Floating Action Button (FAB) Pusat Bantuan / Chat.
- `components/account_sidebar.php`: Sidebar navigasi halaman profil, pesanan pembeli, dan manajemen Toko Saya.
- `components/product_card.php`: Kartu produk standar etalase dengan fallback ikon kategori otomatis bila foto kosong.
- `components/confirm_modal.php`: Dialog konfirmasi global (`window.looteConfirm`).
- `components/modal_invoice.php`: Modal pratinjau invoice transaksi + pemicu unduh PDF.
- `components/modal_ulasan.php`: Modal penilaian bintang dan unggah foto ulasan produk.

---

## 4. Konvensi Kode & Keamanan Wajib

1. **Inisialisasi Halaman (`pages/<domain>/*.php`):**
   - Muat `require_once dirname(__DIR__, 2) . "/includes/auth.php";` di baris paling atas sebelum output HTML, lalu daftarkan rute halaman baru di tabel `$routes` pada `index.php`.
   - Panggil `blockAdminAccess();` pada seluruh halaman akun/transaksi C2C pengguna biasa, dan gunakan `admin/includes/admin_bootstrap.php` untuk seluruh halaman `admin/`.
   - Gunakan `sanitizeInternalRedirect()` dari `includes/auth.php` saat memproses parameter `?redirect=...`, serta gunakan konstanta `LOOTE_ROOT` untuk operasi path filesystem (`uploads/`, `vendor/`, dll.).
2. **Keamanan Database & Output:**
   - Seluruh query yang menerima input user **wajib** memakai PDO prepared statements (`$db->prepare(...)` + `$stmt->execute([...])`).
   - Seluruh output dinamis ke HTML **wajib** di-escape menggunakan `htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8')`.
   - Seluruh endpoint `POST` perubahan data **wajib** memvalidasi token CSRF berbasis `hash_equals()`.
3. **Unggah Berkas (`uploads/`):**
   - Validasi ukuran berkas, periksa `is_uploaded_file()`, deteksi MIME asli menggunakan `finfo_file()` / `getimagesize()`, batasi ekstensi via whitelist, dan simpan menggunakan nama acak (`random_bytes()`).
4. **Aksesibilitas & Interaksi:**
   - Pastikan kontrol interaktif menggunakan elemen semantik (`<button>`, `<a href>`), memiliki `:focus-visible` yang jelas (`outline: 2px solid #FFC914`), mendukung penutupan modal dengan tombol `Escape`, serta menghormati `prefers-reduced-motion: reduce`.
