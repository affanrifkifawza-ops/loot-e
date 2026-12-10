# Panduan Alur Fitur Barter Dua Arah (Loot-E)

Dokumen ini menjelaskan cara kerja fitur **Barter (Tukar Tambah)** di Loot-E dengan bahasa yang sederhana sebagai acuan bersama tim (produk, desain, QA, dan developer).

---

## 1. Kenapa Alur Barter Ini Diperbarui?

Sebelumnya, fitur barter di Loot-E masih kaku di dua hal:
1. **Hanya mendukung satu arah tambahan uang:** Hanya pihak yang mengajukan barter (User A) yang boleh menambah uang. Padahal di pasar komponen PC dan elektronik bekas, sangat sering terjadi kasus **tukar turun spek (*downgrade* / cari kembalian)**, yaitu ketika barang milik User A lebih mahal daripada barang milik User B, sehingga User A meminta User B yang menambah dana.
2. **Hanya satu pihak yang melakukan Checkout:** Dalam tukar-tambah barang fisik, sebenarnya ada **dua paket yang saling dikirim** (User A kirim ke User B, dan User B kirim ke User A). Kedua pengiriman sama-sama membutuhkan alamat tujuan, ongkos kirim, biaya layanan, dan proteksi Rekber.

Dengan pembaruan ini, barter di Loot-E kini mendukung **penyesuaian dana dua arah**, **saling tawar balik secara fleksibel**, **halaman manajemen khusus penjual**, serta **pembayaran dua sisi (*Dual-Checkout*) yang aman lewat Rekber**.

---

## 2. Tiga Jenis Penawaran Barter yang Tersedia

Saat **User A (Pengaju)** mengincar barang milik **User B (Penjual)** dan memilih barang dari katalognya sendiri untuk ditukarkan, kini ada **3 pilihan penyesuaian nilai**:

| Pilihan Penawaran | Kapan Dipakai? | Contoh Kasus Nyata |
| :--- | :--- | :--- |
| **1. Hanya Tukar Barang (Setara 1:1)** | Nilai kedua barang dianggap seimbang tanpa tambahan uang. | Barang A Rp 2.000.000 ditukar Barang B Rp 2.000.000 (Rp 0). |
| **2. Saya Bersedia Menambahkan Uang (*Upgrade*)** | Barang pengaju lebih murah dari barang yang diincar. | Barang A Rp 2.000.000 mengincar Barang B Rp 3.500.000. User A menambah Rp 1.500.000. |
| **3. Minta Penjual Menambahkan Uang (*Downgrade*)** | Barang pengaju lebih mahal dari barang yang diincar. | Barang A Rp 3.500.000 mengincar Barang B Rp 2.000.000. User A meminta User B menambah Rp 1.500.000. |

Sistem akan **otomatis memberi label "Rekomendasi"** pada pilihan yang paling sesuai dengan selisih harga kedua barang, sekaligus menyediakan tombol saran selisih harga agar pengaju tidak perlu menghitung manual.

---

## 3. Alur Lengkap Barter dari Awal Sampai Selesai

```mermaid
flowchart TD
    S1["1. User A Ajukan Barter<br/>Pilih barang katalog + arah uang + catatan<br/>Timer respons: 30 menit"]
    S2{"2. User B Merespons<br/>di Menu Toko: Pengajuan Barter"}
    S3["Tawar Balik (Counter-Offer)<br/>Bisa ubah nominal / balik arah uang<br/>User A boleh ganti barang katalog<br/>Timer reset: 30 menit"]
    S4["Ditolak / Kedaluwarsa<br/>Boleh tampilkan alasan tolak<br/>Jeda 30 menit untuk ajuan ulang"]
    S5["3. Kesepakatan Tercapai (Deal)<br/>Stok Barang A &amp; Barang B langsung ditahan<br/>Batas bayar bersama: 1 Jam"]
    S6["4. Dual-Checkout ke Rekber<br/>User A bayar bagiannya &amp; User B bayar bagiannya"]
    S7{"Apakah kedua pihak<br/>sudah bayar <= 1 Jam?"}
    S8["5. Pengiriman Otomatis Jalan<br/>Kedua paket dikirim ke alamat masing-masing<br/>Tiba -> Konfirmasi Selesai -> Ulasan"]
    S9["Batal Otomatis (Timeout 1 Jam)<br/>Pesanan yang sudah terlanjur bayar dibatalkan (dana kembali)<br/>Stok Barang A &amp; Barang B kembali tersedia"]

    S1 --> S2
    S2 -->|Tolak / Lewat 30 menit| S4
    S2 -->|Tawar Balik| S3
    S3 -->|Saling balas sampai cocok| S2
    S3 -->|Tolak / Lewat 30 menit| S4
    S2 -->|Terima| S5
    S3 -->|User A Terima| S5
    S5 --> S6
    S6 --> S7
    S7 -->|Ya, 2 sisi lunas| S8
    S7 -->|Tidak, lewat 1 jam| S9
```

### Tahap 1: Pengajuan Barter oleh User A
1. User A membuka halaman produk milik User B yang mengaktifkan fitur **Bisa Barter**, lalu klik **Ajukan Barter**.
2. User A memilih salah satu barang aktif miliknya dari **Katalog Saya**.
3. User A memilih salah satu dari 3 opsi penyesuaian nilai:
   - *Hanya Tukar Barang (Setara 1:1)*
   - *Saya Bersedia Menambahkan Uang*
   - *Minta Penjual Menambahkan Uang*
4. Jika ada tambahan uang, nominal wajib **kelipatan Rp 1.000** (tanpa angka receh seperti Rp 150.500; tersedia tombol 1-klik untuk membulatkan otomatis).
5. User A dapat menambahkan **Catatan untuk Penjual** (maksimal 300 karakter) untuk menjelaskan kondisi fisik, garansi, atau kelengkapan barangnya.
6. Setelah dikirim:
   - Status sesi menjadi **Menunggu Respon Penjual** dengan batas waktu **30 menit**.
   - **Stok barang belum dipotong** selama masih tawar-menawar, sehingga pembeli lain tetap bisa membeli langsung jika lebih cepat.

### Tahap 2: Saling Tawar Balik (*Counter-Offer*) & Ganti Barang
1. User B membuka menu **Toko Saya -> Pengajuan Barter**. Di sana User B dapat melihat perbandingan kedua barang berdampingan, mengklik **Cek Barang** untuk mengecek detail barang milik User A, membaca catatan User A, dan melihat label arah uang dengan jelas (misalnya: *"Kamu Tambah Rp 1.500.000"* atau *"Pembeli Tambah Rp 500.000"*).
2. User B memiliki 3 pilihan tindakan saat gilirannya:
   - **Terima:** Langsung menyepakati barter dan masuk ke tahap pembayaran.
   - **Tawar Balik:** Mengirim usulan nominal baru (disertai catatan opsional). Arah uang **boleh berbalik di tengah tawar-menawar**. Contoh: User A awalnya meminta User B tambah Rp 500.000, lalu User B membalas menjadi Tukar Setara (Rp 0) atau justru meminta User A tambah Rp 100.000.
   - **Tolak:** Menolak pengajuan dengan pilihan alasan cepat (atau menulis alasan sendiri).
3. Saat User B mengirim **Tawar Balik**, giliran berpindah ke User A dan **timer diulang kembali menjadi 30 menit**.
4. Di halaman **Status Barter**, User A bisa **Terima**, **Tolak**, atau mengirim **Tawar Balik** lagi:
   - **Jika barang tukaran tetap sama:** Tawaran harus bergerak mendekati titik temu (tidak boleh mundur menjadi lebih merugikan lawan dari tawaran sebelumnya).
   - **Jika User A mengganti barang tukaran (Opsi Fleksibel):** User A boleh memilih barang lain dari katalognya saat membalas tawar balik. Jika barang diganti, batas nominal tawar-menawar dihitung ulang dari awal untuk barang baru tersebut, sementara riwayat putaran sebelumnya tetap mencatat barang yang lama agar tidak membingungkan.

### Tahap 3: Kesepakatan Tercapai (*Deal*) & Penguncian Stok
1. Begitu salah satu pihak menekan **Terima** (User B menerima tawaran User A, atau User A menerima tawar balik User B):
   - Status barter berubah menjadi **Disetujui**.
   - **Stok kedua barang (Barang A dan Barang B) langsung ditahan** agar tidak diserobot pembeli lain di tengah proses pembayaran.
   - Tawaran nego atau barter lain pada kedua produk tersebut yang stoknya menjadi tidak mencukupi akan **ditutup otomatis**.
   - Sistem memulai **batas waktu pembayaran bersama selama 1 jam** (untuk kebutuhan demo).

### Tahap 4: Pembayaran Dua Sisi (*Dual-Checkout*) ke Rekber
Karena ada 2 barang yang saling dikirim, **kedua belah pihak sama-sama melakukan Checkout** untuk barang yang akan mereka terima:

**Contoh Simulasi:** Barang A (Rp 3.500.000) ditukar Barang B (Rp 2.000.000), sepakat **User B menambah dana Rp 1.500.000**.

| Rincian Pembayaran | Checkout User A *(Akan Menerima Barang B)* | Checkout User B *(Akan Menerima Barang A)* |
| :--- | :--- | :--- |
| **Tambahan Dana Barter** | Rp 0 *(karena A penerima dana)* | **Rp 1.500.000** *(ditahan aman di Rekber)* |
| **Ongkos Kirim** | Sesuai kurir pilihan User A (misal Rp 20.000) | Sesuai kurir pilihan User B (misal Rp 25.000) |
| **Biaya Layanan Rekber** | Rp 5.000 | Rp 5.000 |
| **Asuransi & Proteksi** | Rp 2.000 | Rp 2.000 |
| **Total Dibayar di Checkout** | **Rp 27.000** | **Rp 1.532.000** |

*Catatan: Untuk barter setara (Rp 0), baik User A maupun User B sama-sama hanya membayar ongkir, biaya layanan Rp 5.000, dan proteksi Rp 2.000.*

### Tahap 5: Kunci Pengiriman Bersama & Pengaman Jika Ada yang Mangkir
- **Baru 1 Pihak yang Membayar:**
  Misalnya User A sudah melunasi Rp 27.000, tetapi User B belum membayar Rp 1.532.000. Pesanan User A tetap tercatat aman di **Pesanan Saya**, tetapi pengiriman **ditahan terlebih dahulu** dengan status **"Menunggu Lawan Barter Checkout"**. Barang belum akan diproses kirim agar tidak ada pihak yang dirugikan.
- **Kedua Pihak Sudah Lunas dalam 1 Jam:**
  Kunci otomatis terbuka! Kedua pesanan (di akun User A maupun akun User B) langsung masuk ke alur pengiriman otomatis sampai paket tiba, dikonfirmasi selesai, dan dapat diberi ulasan.
- **Salah Satu Pihak Tidak Membayar Lewat 1 Jam:**
  Sesi barter otomatis berubah menjadi **Kedaluwarsa**. Pesanan pihak yang sudah terlanjur membayar akan **otomatis dibatalkan** (dana Rekber dikembalikan penuh), dan **stok kedua barang otomatis pulih** kembali ke etalase.

---

## 4. Ringkasan Aturan Pengaman & Anti-Spam

Aturan berikut berlaku otomatis di seluruh alur barter untuk menjaga transaksi tetap adil dan bebas penyalahgunaan:

1. **Dilarang Barter dengan Barang Sendiri:** Pengguna tidak dapat mengajukan barter pada produk miliknya sendiri.
2. **Wajib Kelipatan Rp 1.000:** Seluruh nominal tambahan uang wajib kelipatan Rp 1.000 (tidak menerima angka perak), tanpa pembatasan plafon maksimal pada tawaran awal agar penjual bebas menilai dan menolak sendiri.
3. **Batas Penawaran Ulang:**
   - Maksimal **1 sesi barter aktif** per pembeli pada produk yang sama.
   - Maksimal **3 kali pengajuan per hari** per pembeli pada produk yang sama (sesi yang gagal karena stok habis tidak memotong kuota harian).
   - Jika ditolak, ada **masa jeda 30 menit** sebelum bisa mengajukan lagi, dan ajuan ulang dengan barang yang sama wajib lebih menguntungkan bagi penjual (atau mengganti dengan barang katalog lain).
4. **Penyeragaman Timer Demo:**
   - Batas respons ajuan awal: **30 menit**.
   - Batas respons tiap tawar balik: **30 menit** (diulang setiap ada balasan).
   - Batas pembayaran *Dual-Checkout* setelah sepakat: **1 jam**.
5. **Perlindungan Produk di Katalog:** Penjual tidak dapat menonaktifkan produk yang stoknya sedang ditahan dalam masa tunggu *Dual-Checkout* 1 jam agar tidak memutus transaksi yang sedang berjalan.

---

## 5. Apa Saja Hasil yang Sudah Dibuat?

Berikut daftar fitur nyata yang sudah selesai dibangun dan siap digunakan/diuji oleh tim:

1. **Form Pengajuan Barter Dua Arah ([form_barter.php](file:///c:/laragon/www/loot-e/form_barter.php))**
   - Menambahkan opsi ke-3 **"Minta Penjual Menambahkan Uang"** beserta rekomendasi otomatis dan saran selisih harga.
   - Pembulatan 1-klik ke kelipatan Rp 1.000, penyimpanan catatan ke riwayat barter, timer 30 menit, serta aturan kuota harian dan jeda pasca penolakan.
2. **Halaman Baru: Pengajuan Barter Sisi Penjual ([pengajuan_barter.php](file:///c:/laragon/www/loot-e/pengajuan_barter.php))**
   - Kini aktif di menu sidebar **Toko Saya -> Pengajuan Barter** ([account_sidebar.php](file:///c:/laragon/www/loot-e/components/account_sidebar.php)).
   - Mengikuti gaya visual **Pengajuan Nego**, dilengkapi tab filter status (*Menunggu Respon Kamu*, *Perlu Dual-Checkout*, *Menunggu Pembeli*, *Selesai Checkout*, *Ditolak / Berakhir*).
   - Menampilkan perbandingan 2 barang berdampingan, tautan **Cek Barang** pembeli, label arah uang yang jelas, catatan dinamis, tombol **Terima**, modal **Tawar Balik** 3 arah, modal **Tolak** dengan pilihan alasan cepat, modal **Riwayat Putaran**, serta tombol **Checkout Bagian Toko**.
3. **Pembaruan Status Barter & Daftar Barter Pembeli ([status_barter.php](file:///c:/laragon/www/loot-e/status_barter.php) & [barter_buyer.php](file:///c:/laragon/www/loot-e/barter_buyer.php))**
   - Menampilkan label arah dana yang eksplisit tanpa ambigu (*"Kamu Tambah..."*, *"Penjual Tambah..."*, *"Tukar Setara"*).
   - Riwayat putaran kini menampilkan barang yang ditawarkan pada setiap putaran beserta catatan asli masing-masing pihak.
   - Modal tawar balik pembeli mendukung 3 arah dana, ganti barang katalog, dan catatan.
   - Panel **Status Pembayaran Dual-Checkout** menampilkan status lunas dari sisi pembeli maupun penjual lengkap dengan hitung mundur 1 jam.
4. **Dukungan Dual-Checkout & Kunci Pengiriman ([checkout.php](file:///c:/laragon/www/loot-e/checkout.php), [pesanan.php](file:///c:/laragon/www/loot-e/pesanan.php), [detail_pesanan.php](file:///c:/laragon/www/loot-e/detail_pesanan.php))**
   - Kedua pihak (pengaju maupun penjual) dapat masuk ke Checkout untuk membayar bagian masing-masing.
   - Tagihan tambahan dana otomatis hanya dibebankan kepada pihak yang disepakati sebagai penambah dana.
   - Pengiriman demo di **Pesanan Saya** dan **Detail Pesanan** otomatis tertahan pada status **"Menunggu Lawan Barter Checkout"** hingga kedua belah pihak melunasi tagihannya.
5. **Pembaruan Notifikasi, Katalog, & Penyesuaian Database ([notifikasi_page.php](file:///c:/laragon/www/loot-e/notifikasi_page.php), [katalog.php](file:///c:/laragon/www/loot-e/katalog.php), [db_loote.sql](file:///c:/laragon/www/loot-e/db/db_loote.sql), [helpers.php](file:///c:/laragon/www/loot-e/config/helpers.php))**
   - Notifikasi barter kini mengikuti giliran aksi dan langsung mengarahkan penjual ke halaman **Pengajuan Barter** serta pembeli ke **Status Barter**.
   - Penyesuaian struktur database berjalan otomatis saat halaman dibuka sehingga anggota tim tidak perlu mengimpor ulang database secara manual untuk langsung mencoba.

---

## 6. Panduan Singkat Mencoba Demo Bersama Tim

Untuk mendemokan alur baru ini dari awal sampai akhir, gunakan **2 akun Verified Seller** yang masing-masing punya minimal 1 produk aktif:

1. **Akun A (Pengaju):** Buka produk milik Akun B yang berlabel *Bisa Barter* (misal Rp 2.000.000) -> klik **Ajukan Barter** -> pilih produk milik Akun A yang lebih mahal (misal Rp 3.500.000) -> pilih **Minta Penjual Menambahkan Uang** sebesar Rp 1.500.000 -> tulis catatan -> kirim.
2. **Akun B (Penjual):** Buka **Toko Saya -> Pengajuan Barter** -> lihat pengajuan masuk dengan badge **"Kamu Tambah Rp 1.500.000"** -> coba klik **Tawar Balik** (misal ubah jadi *"Kamu Tambah Rp 1.000.000"* + catatan) lalu kirim.
3. **Akun A (Pengaju):** Buka **Barter Saya -> Lihat Detail** -> lihat tawar balik masuk -> klik **Terima & Checkout** -> selesaikan Checkout bagian Akun A (hanya membayar ongkir + layanan + proteksi).
4. **Cek Kunci Pengiriman:** Buka **Pesanan Saya** di Akun A -> pastikan status tertahan di **"Menunggu Lawan Barter Checkout"** dan belum berubah menjadi dikirim.
5. **Akun B (Penjual):** Kembali ke **Toko Saya -> Pengajuan Barter** -> klik **Checkout & Bayar Tambah Dana (Rp 1.000.000 + Ongkir)** -> selesaikan pembayaran.
6. **Selesai:** Buka **Pesanan Saya** di Akun A maupun Akun B -> kedua pesanan otomatis lanjut ke tahap pengiriman sampai tiba dan selesai.
