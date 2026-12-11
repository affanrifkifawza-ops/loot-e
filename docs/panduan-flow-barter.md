# Panduan Alur Fitur Barter Dua Arah & Multi-Item Bundle (Loot-E)

Dokumen ini menjelaskan cara kerja fitur **Barter (Tukar Tambah) Dua Arah dan M-to-N Bundle** di Loot-E dengan bahasa yang sederhana sebagai acuan bersama tim (produk, desain, QA, dan developer).

---

## 1. Kenapa Alur Barter Ini Diperbarui?

Sebelumnya, fitur barter di Loot-E masih kaku di tiga hal:
1. **Hanya mendukung satu arah tambahan uang:** Hanya pihak yang mengajukan barter (User A) yang boleh menambah uang. Padahal di pasar komponen PC dan elektronik bekas, sangat sering terjadi kasus **tukar turun spek (*downgrade* / cari kembalian)**, yaitu ketika barang milik User A lebih mahal daripada barang milik User B, sehingga User A meminta User B yang menambah dana.
2. **Hanya mendukung tukar 1 barang lawan 1 barang (1-to-1):** Ketika User A mengincar barang bernilai tinggi milik User B, User A belum bisa menggabungkan 2 atau 3 barang dari katalognya (beserta kuantitas unitnya) ditambah uang tunai. Sebaliknya, ketika User B tidak memiliki budget tunai saat diminta menambah uang, User B belum bisa membalas (*counter-offer*) dengan menambahkan barang lain dari katalog tokonya sendiri.
3. **Hanya satu pihak yang melakukan Checkout:** Dalam tukar-tambah barang fisik, sebenarnya ada **dua paket yang saling dikirim** (User A kirim ke User B, dan User B kirim ke User A). Kedua pengiriman sama-sama membutuhkan alamat tujuan, ongkos kirim, biaya layanan, dan proteksi Rekber.

Dengan pembaruan ini, barter di Loot-E kini mendukung **penyesuaian dana dua arah**, **bundle multi-item M-to-N (maks. 3 produk berbeda per sisi + atur kuantitas)**, **saling tawar balik secara fleksibel**, **halaman manajemen khusus penjual**, serta **pembayaran dua sisi (*Dual-Checkout*) yang aman lewat Rekber**.

---

## 2. Tiga Jenis Penawaran Barter & Aturan Bundle M-to-N

Saat **User A (Pengaju)** mengincar barang milik **User B (Penjual)** dan memilih 1 sampai 3 produk berbeda dari katalognya sendiri untuk ditukarkan, tersedia **3 pilihan penyesuaian nilai**:

| Pilihan Penawaran | Kapan Dipakai? | Contoh Kasus Nyata |
| :--- | :--- | :--- |
| **1. Hanya Tukar Barang (Tanpa Tambah Uang)** | Total nilai bundle kedua sisi dianggap seimbang tanpa tambahan uang. | 2 barang User A (total Rp 3.200.000) ditukar 1 barang User B (Rp 3.200.000) dengan Rp 0. |
| **2. Saya Bersedia Menambahkan Uang (*Upgrade*)** | Total nilai bundle pengaju lebih murah dari barang yang diincar. | 2 barang User A (total Rp 4.800.000) mengincar Monitor User B (Rp 6.400.000). User A menambah Rp 1.600.000. |
| **3. Minta Penjual Menambahkan Uang (*Downgrade*)** | Total nilai bundle pengaju lebih mahal dari barang yang diincar. | Barang User A Rp 3.500.000 mengincar Barang User B Rp 2.000.000. User A meminta User B menambah Rp 1.500.000 (atau User B membalas dengan menambah barang katalognya sendiri). |

Sistem akan **otomatis memberi label "Rekomendasi"** pada pilihan yang paling sesuai dengan selisih total nilai bundle kedua sisi, sekaligus menyediakan tombol saran selisih harga agar pengaju tidak perlu menghitung manual.

### Aturan Kepemilikan Bundle M-to-N
1. **Maksimal 3 produk berbeda per sisi:** Baik User A maupun User B dapat menyusun bundle hingga **3 jenis produk berbeda**, dan tiap produk dapat diatur **kuantitasnya (`1` sampai sisa stok)**.
2. **Masing-masing pihak hanya mengatur bundle miliknya sendiri:**
   - User A (pengaju) hanya bisa menambah, mengganti, menghapus, atau mengubah qty barang pada **sisi tawaran pembeli**.
   - User B (penjual) hanya bisa menambah, menghapus, atau mengubah qty barang pada **sisi produk penjual** (dengan **produk target awal tetap terpasang** sebagai item utama).
   - Jika salah satu pihak ingin meminta lawan menambah atau mengganti barangnya, komunikasi dilakukan lewat **catatan teks** pada putaran tawar balik.
3. **Boleh memasukkan produk `bisa_barter = 0` milik sendiri:** Produk target awal yang dibuka dari halaman detail wajib mengaktifkan `Bisa Barter`. Namun saat menyusun bundle milik sendiri (baik di form awal maupun saat tawar balik), pemilik barang bebas memilih produk aktif mana pun dari katalognya sendiri meskipun listing tersebut tidak mengaktifkan label `Bisa Barter`.

---

## 3. Alur Lengkap Barter dari Awal Sampai Selesai

```mermaid
flowchart TD
    S1["1. User A Ajukan Barter<br/>Pilih 1-3 produk + qty dari katalog sendiri<br/>+ arah uang + catatan (Timer: 30 menit)"]
    S2{"2. User B Merespons<br/>di Menu Toko: Pengajuan Barter"}
    S3["Tawar Balik (Counter-Offer) M-to-N<br/>Tiap pihak bisa ubah bundle miliknya (maks 3 produk + qty)<br/>+ ubah nominal / balik arah uang + catatan<br/>Timer reset: 30 menit"]
    S4["Ditolak / Kedaluwarsa<br/>Boleh tampilkan alasan tolak<br/>Jeda 30 menit per toko untuk ajuan ulang"]
    S5["3. Kesepakatan Tercapai (Deal)<br/>Stok seluruh produk di kedua bundle langsung ditahan<br/>Batas bayar bersama: 1 Jam"]
    S6["4. Dual-Checkout ke Rekber<br/>1 pesanan / 1 resi per sisi memuat seluruh item bundle"]
    S7{"Apakah kedua pihak<br/>sudah bayar <= 1 Jam?"}
    S8["5. Pengiriman Otomatis Jalan<br/>Kedua paket bundle dikirim ke alamat masing-masing<br/>Tiba -> Konfirmasi Selesai -> Ulasan"]
    S9["Batal Otomatis (Timeout 1 Jam)<br/>Pesanan yang sudah terlanjur bayar dibatalkan (dana kembali)<br/>Stok seluruh item di kedua bundle kembali tersedia"]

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
2. Secara default sistem memilih 1 barang pertama dari **Katalog Saya**, namun User A bisa langsung **menambah hingga 3 produk berbeda** serta mengatur **jumlah unit (qty)** sesuai stok masing-masing produk.
3. Total nilai bundle dihitung otomatis dan User A memilih salah satu dari 3 opsi penyesuaian nilai:
   - *Hanya Tukar Barang (Tanpa Tambah Uang)*
   - *Saya Bersedia Menambahkan Uang*
   - *Minta Penjual Menambahkan Uang*
4. Jika ada tambahan uang, nominal wajib **kelipatan Rp 1.000** (tanpa angka receh seperti Rp 150.500; tersedia tombol 1-klik untuk membulatkan otomatis).
5. User A dapat menambahkan **Catatan untuk Penjual** (maksimal 300 karakter) untuk menjelaskan kondisi fisik, garansi, atau usulan kombinasi barang.
6. Setelah dikirim:
   - Status sesi menjadi **Menunggu Respon Penjual** dengan batas waktu **30 menit**.
   - **Stok barang belum dipotong** selama masih tawar-menawar, sehingga pembeli lain tetap bisa membeli langsung jika lebih cepat.

### Tahap 2: Saling Tawar Balik (*Counter-Offer*) & Penyesuaian Bundle M-to-N
1. User B membuka menu **Toko Saya -> Pengajuan Barter**, lalu klik **Lihat Detail** (masuk ke halaman **Status Barter** mode penjual) untuk meninjau daftar lengkap barang dalam bundle User A, mengecek detail tiap produk, membaca catatan User A, dan melihat label arah uang dengan jelas.
2. User B memiliki 3 pilihan tindakan saat gilirannya:
   - **Terima:** Langsung menyepakati barter dan masuk ke tahap pembayaran.
   - **Tawar Balik / Atur Bundle:** Mengirim usulan nominal baru (arah uang boleh berbalik) disertai catatan teks. Jika User B tidak memiliki budget tunai untuk menambah uang, User B bisa langsung **menambahkan produk lain dari katalog tokonya sendiri** (maks. 3 produk berbeda + atur qty, boleh dari produk `bisa_barter = 0`, sementara produk target awal tetap terpasang).
   - **Tolak:** Menolak pengajuan dengan pilihan alasan cepat (atau menulis alasan sendiri).
3. Saat User B mengirim **Tawar Balik**, giliran berpindah ke User A dan **timer diulang kembali menjadi 30 menit**.
4. Di halaman **Status Barter**, User A bisa **Terima**, **Tolak**, atau menekan **Tawar Balik / Atur Bundle**:
   - **Jika komposisi bundle kedua sisi tetap sama:** Tawaran nominal uang harus bergerak mendekati titik temu (koridor mengerucut kelipatan Rp 1.000).
   - **Jika salah satu pihak mengubah bundle miliknya (tambah/hapus/ganti produk atau ubah qty):** Koridor nominal di-reset penuh untuk komposisi bundle yang baru, sementara setiap putaran di **Riwayat Barter** menyimpan snapshot kedua sisi bundle agar perubahan tiap putaran selalu transparan.

### Tahap 3: Kesepakatan Tercapai (*Deal*) & Penguncian Stok Multi-Produk
1. Begitu salah satu pihak menekan **Terima** (User B menerima tawaran User A, atau User A menerima tawar balik User B):
   - Status barter berubah menjadi **Disetujui**.
   - **Stok seluruh produk pada kedua sisi bundle (diincar maupun ditawarkan) langsung dikunci dan ditahan** secara atomik sesuai kuantitas masing-masing agar tidak diserobot pembeli lain di tengah proses pembayaran.
   - Tawaran nego atau barter aktif lain yang menggunakan salah satu produk terdampak (dan sisa stoknya menjadi tidak mencukupi) akan **ditutup otomatis (BR-03)**.
   - Sistem memulai **batas waktu pembayaran bersama selama 1 jam** (untuk kebutuhan demo).

### Tahap 4: Pembayaran Dua Sisi (*Dual-Checkout*) ke Rekber
Karena ada 2 paket bundle yang saling dikirim, **kedua belah pihak sama-sama melakukan Checkout** untuk seluruh barang yang akan mereka terima (1 pesanan / 1 nomor resi per sisi):

**Contoh Simulasi:** Bundle User A (2 barang, total Rp 4.800.000) ditukar Monitor User B (Rp 6.400.000), sepakat **User A menambah dana Rp 1.600.000**.

| Rincian Pembayaran | Checkout User A *(Menerima Bundle User B)* | Checkout User B *(Menerima 2 Barang User A dalam 1 Paket)* |
| :--- | :--- | :--- |
| **Tambahan Dana Barter** | **Rp 1.600.000** *(ditahan aman di Rekber)* | Rp 0 *(karena B penerima dana)* |
| **Ongkos Kirim** | Sesuai kurir pilihan User A (misal Rp 15.000) | Sesuai kurir pilihan User B (misal Rp 18.000) |
| **Biaya Layanan Rekber** | Rp 5.000 | Rp 5.000 |
| **Asuransi & Proteksi** | Rp 2.000 | Rp 2.000 |
| **Total Dibayar di Checkout** | **Rp 1.622.000** | **Rp 25.000** |

*Catatan: Untuk barter tanpa tambahan uang (Rp 0), baik User A maupun User B sama-sama hanya membayar ongkir, biaya layanan Rp 5.000, dan proteksi Rp 2.000. Seluruh item dalam satu bundle masuk ke 1 transaksi `pesanan` (dengan banyak baris `detail_pesanan`) sehingga pengiriman, konfirmasi selesai, ulasan, dan pengembalian berlaku sebagai satu kesatuan paket utuh.*

### Tahap 5: Kunci Pengiriman Bersama & Pengaman Jika Ada yang Mangkir
- **Baru 1 Pihak yang Membayar:**
  Pesanan pihak yang sudah membayar tetap tercatat aman di **Pesanan Saya**, tetapi pengiriman **ditahan terlebih dahulu** dengan status **"Menunggu Lawan Barter Checkout"**. Barang belum akan diproses kirim agar tidak ada pihak yang dirugikan.
- **Kedua Pihak Sudah Lunas dalam 1 Jam:**
  Kunci otomatis terbuka! Kedua pesanan (di akun User A maupun akun User B) langsung masuk ke alur pengiriman otomatis sampai paket tiba, dikonfirmasi selesai, dan dapat diberi ulasan.
- **Salah Satu Pihak Tidak Membayar Lewat 1 Jam:**
  Sesi barter otomatis berubah menjadi **Kedaluwarsa**. Pesanan pihak yang sudah terlanjur membayar akan **otomatis dibatalkan** (dana Rekber dikembalikan penuh), dan **stok seluruh item pada kedua bundle otomatis pulih** sesuai kuantitas masing-masing kembali ke etalase.

---

## 4. Ringkasan Aturan Pengaman & Anti-Spam

Aturan berikut berlaku otomatis di seluruh alur barter untuk menjaga transaksi tetap adil dan bebas penyalahgunaan:

1. **Dilarang Barter dengan Barang Sendiri (BR-01):** Pengguna tidak dapat mengajukan barter pada produk miliknya sendiri.
2. **Batas Bundle per Sisi:** Maksimal **3 produk berbeda** di sisi pembeli dan **3 produk berbeda** di sisi penjual, dengan qty tiap produk minimal 1 dan tidak melebihi stok aktif.
3. **Wajib Kelipatan Rp 1.000:** Seluruh nominal tambahan uang wajib kelipatan Rp 1.000 (tidak menerima angka perak), tanpa pembatasan plafon maksimal pada tawaran awal agar penjual bebas menilai dan menolak sendiri.
4. **Batas Penawaran Ulang (Diikat Per Toko Penjual):**
   - Maksimal **1 sesi barter aktif** (`pending` / `counter_offer`) per pasangan pembeli dan toko penjual agar tidak terjadi tumpang tindih antar bundle.
   - Maksimal **3 kali pengajuan per hari** per pasangan pembeli dan toko penjual (sesi yang gagal karena stok habis tidak memotong kuota harian).
   - Jika ditolak, ada **masa jeda 30 menit** di toko tersebut sebelum bisa mengajukan lagi, dan ajuan ulang dengan **komposisi bundle yang sama persis** wajib lebih menguntungkan bagi penjual (minimal naik Rp 1.000) atau mengubah bundle barang tukaran.
5. **Penyeragaman Timer Demo:**
   - Batas respons ajuan awal: **30 menit**.
   - Batas respons tiap tawar balik: **30 menit** (diulang setiap ada balasan).
   - Batas pembayaran *Dual-Checkout* setelah sepakat: **1 jam**.
6. **Perlindungan Produk di Katalog:** Penjual maupun pembeli tidak dapat menonaktifkan atau menghapus produk mana pun yang sedang terikat di dalam `barter_item` pada sesi aktif atau dalam masa tunggu *Dual-Checkout* 1 jam.

---

## 5. Apa Saja Hasil yang Sudah Dibuat?

Berikut daftar fitur nyata yang sudah selesai dibangun dan siap digunakan/diuji oleh tim:

1. **Form Pengajuan Barter Dua Arah & Multi-Item Bundle ([form_barter.php](file:///c:/laragon/www/loot-e/form_barter.php))**
   - Mendukung pemilihan **1 hingga 3 produk berbeda** dari *Katalog Saya* (termasuk produk `bisa_barter = 0`) lengkap dengan **pengatur qty (`-` / `+`)** sesuai stok, kalkulator total nilai bundle real-time, rekomendasi arah dana otomatis, serta saran selisih harga.
   - Pembulatan 1-klik ke kelipatan Rp 1.000, penyimpanan catatan & snapshot bundle ke riwayat barter, timer 30 menit, serta aturan sesi aktif, kuota harian, dan jeda 30 menit pasca penolakan **per toko penjual**.
2. **Halaman Pengajuan Barter Sisi Penjual ([pengajuan_barter.php](file:///c:/laragon/www/loot-e/pengajuan_barter.php))**
   - Aktif di menu sidebar **Toko Saya -> Pengajuan Barter** ([account_sidebar.php](file:///c:/laragon/www/loot-e/components/account_sidebar.php)).
   - Menampilkan ringkasan bundle M-to-N kedua sisi (lencana `+N lainnya` / `xQty`, total unit, dan label arah uang yang jelas), validasi stok untuk seluruh item dalam bundle, tombol **Terima**, modal **Tolak** dengan pilihan alasan cepat, serta tautan **Lihat Detail** untuk tawar balik bundle.
3. **Pembaruan Status Barter & Daftar Barter Pembeli ([status_barter.php](file:///c:/laragon/www/loot-e/status_barter.php) & [barter_buyer.php](file:///c:/laragon/www/loot-e/barter_buyer.php))**
   - Kartu perbandingan menampilkan seluruh item pada **Bundle Barang Pembeli** maupun **Bundle Produk Penjual** lengkap dengan qty, kondisi, dan total estimasi masing-masing sisi.
   - Modal **Tawar Balik / Atur Bundle** kini aktif untuk **pembeli maupun penjual**: masing-masing pihak dapat menambah/mengubah hingga 3 produk berbeda + qty dari katalog miliknya sendiri (produk target utama tetap terpasang di sisi penjual), menyesuaikan arah/nominal dana, dan menulis catatan teks.
   - Riwayat putaran menampilkan snapshot bundle kedua sisi pada tiap putaran beserta catatan asli masing-masing pihak.
   - Panel **Status Pembayaran Dual-Checkout** menampilkan status lunas dari sisi pembeli maupun penjual lengkap dengan hitung mundur 1 jam.
4. **Dukungan Dual-Checkout Multi-Item & Kunci Pengiriman ([checkout.php](file:///c:/laragon/www/loot-e/checkout.php), [pesanan.php](file:///c:/laragon/www/loot-e/pesanan.php), [detail_pesanan.php](file:///c:/laragon/www/loot-e/detail_pesanan.php))**
   - Kedua pihak menerima seluruh item bundle lawan dalam 1 transaksi `pesanan` (banyak baris di `detail_pesanan`) tanpa menggandakan tagihan tambahan dana.
   - Pengiriman demo di **Pesanan Saya** dan **Detail Pesanan** otomatis tertahan pada status **"Menunggu Lawan Barter Checkout"** hingga kedua belah pihak melunasi tagihannya.
5. **Skema `barter_item`, Notifikasi, & Guard Katalog ([db_loote.sql](file:///c:/laragon/www/loot-e/db/db_loote.sql), [helpers.php](file:///c:/laragon/www/loot-e/config/helpers.php), [katalog.php](file:///c:/laragon/www/loot-e/katalog.php), [notifikasi_page.php](file:///c:/laragon/www/loot-e/notifikasi_page.php))**
   - Tabel baru `barter_item` (`sisi`: `diincar` / `ditawarkan`, `kuantitas`) dan kolom `riwayat_barter.snapshot_items` dibuat serta di-backfill otomatis oleh `ensureBarterSchemaColumns()` tanpa perlu re-import database manual.
   - Penguncian stok atomik (`ORDER BY id ASC FOR UPDATE`), BR-03 penutupan otomatis penawaran kompetitor, pemulihan stok saat timeout 1 jam, notifikasi barter, serta guard nonaktifkan/hapus produk di katalog seluruhnya mencakup semua item dalam `barter_item`.

---

## 6. Panduan Singkat Mencoba Demo Bersama Tim

Untuk mendemokan alur baru ini dari awal sampai akhir, gunakan **2 akun Verified Seller** yang masing-masing punya minimal 2 produk aktif:

### Skenario A: Pembeli Mengajukan Multi-Item Bundle + Tambah Uang
1. **Akun A (Pengaju):** Buka produk mahal milik Akun B yang berlabel *Bisa Barter* (misal Rp 6.400.000) -> klik **Ajukan Barter** -> klik **Tambah / Atur Barang** dan pilih 2 produk dari katalog Akun A (boleh naikkan qty jika stok > 1) -> lihat total nilai bundle terhitung otomatis dan sisa selisih masuk ke saran **Saya Bersedia Menambahkan Uang** -> tulis catatan -> kirim.
2. **Akun B (Penjual):** Buka **Toko Saya -> Pengajuan Barter** -> lihat kartu pengajuan menampilkan `2 Barang Pembeli` dengan badge `+1 lainnya` -> klik **Lihat Detail** -> tinjau daftar lengkap bundle Akun A -> klik **Terima & Checkout**.

### Skenario B: Penjual Counter-Offer dengan Tambah Barang Milik Sendiri (M-to-N)
1. **Akun A (Pengaju):** Ajukan barter barang mahal milik Akun A (misal Rp 3.500.000) ke barang Akun B (Rp 2.000.000) dengan opsi **Minta Penjual Menambahkan Uang Rp 1.500.000**.
2. **Akun B (Penjual):** Masuk ke **Toko Saya -> Pengajuan Barter -> Lihat Detail** -> klik **Tawar Balik / Atur Bundle** -> tambahkan 1 produk lain dari katalog Akun B (misal senilai Rp 1.450.000, walau `bisa_barter = 0`) ke bundle penjual, ubah penyesuaian dana menjadi **Tukar Setara (Rp 0)**, dan tulis catatan (*"Budget tunai terbatas, saya tambah Logitech Superlight saja biar setara"*) -> kirim.
3. **Akun A (Pengaju):** Buka **Barter Saya -> Lihat Detail** -> lihat bundle penjual kini berisi 2 produk dengan total Rp 3.450.000 -> klik **Terima & Checkout** -> selesaikan Checkout bagian Akun A (menerima 2 produk Akun B dalam 1 paket).
4. **Cek Kunci Pengiriman:** Buka **Pesanan Saya** di Akun A -> pastikan status tertahan di **"Menunggu Lawan Barter Checkout"**.
5. **Akun B (Penjual):** Buka **Pengajuan Barter -> Lihat Detail** -> selesaikan Checkout bagian Akun B -> cek **Pesanan Saya** di kedua akun, keduanya otomatis lanjut ke tahap pengiriman sampai selesai.
