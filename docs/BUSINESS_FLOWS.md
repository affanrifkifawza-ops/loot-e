# Panduan Teknis Alur Bisnis (Loot-E)

Dokumen ini menjadi referensi tunggal aturan perhitungan dan state machine pada fitur transaksi utama Loot-E agar pengembangan ke depan tidak merusak invariansi backend maupun UI.

---

## 1. Negosiasi Harga (`includes/nego_helper.php`)

### Fase 1: Penawaran Awal (Wheel Picker di `detail_produk.php`)
Sumber logika: `hitungAturanNego(int $hargaProduk, int $lastRejectedOffer = 0)`.

1. **Tier Kelipatan (`step`) Berdasarkan Harga Produk:**
   - `< Rp 20.000` -> `Rp 1.000`
   - `Rp 20.000 - Rp 99.999` -> `Rp 5.000`
   - `Rp 100.000 - Rp 499.999` -> `Rp 10.000`
   - `Rp 500.000 - Rp 1.999.999` -> `Rp 25.000`
   - `Rp 2.000.000 - Rp 9.999.999` -> `Rp 50.000`
   - `>= Rp 10.000.000` -> `Rp 100.000`
2. **Rentang Valid & Kenaikan Pasca Ditolak:**
   - `base_min = ceil(max(step, harga * 0.5) / step) * step` (minimal 50% harga asli).
   - `max_valid = floor((harga - 1) / step) * step` (wajib di bawah harga listing).
   - Jika sebelumnya pernah `ditolak`, tawaran ulang harus naik minimal `min_raise = max(step, ceil((harga * 0.02) / step) * step)` (minimal +2% dari harga asli).
   - Peringatan dialog konfirmasi (`window.looteConfirm`) muncul di UI apabila potongan melebihi **25%**.
3. **Anti-Spam & Timer:**
   - Maksimal **1 sesi aktif** (`pending` / `counter_offer`) dan **3 pengajuan per hari** per pembeli per produk (`status <> 'gagal'`).
   - Cooldown **30 menit** pasca penolakan terakhir.
   - Timer respons **30 menit** per putaran (otomatis `expired` bila habis).

### Fase 2: Counter-Offer Koridor Mengerucut (`status_negosiasi.php` & `pengajuan_nego.php`)
Sumber logika: `hitungAturanCounterNego(int $hargaAsli, int $lastBuyerOffer, int $lastSellerOffer, string $role)`.

- Wajib **kelipatan `Rp 1.000`** (anti permainan angka perak).
- **Koridor Pembeli:** Harus naik di atas tawaran terakhirnya sendiri (`>= last_buyer + 1000`) dan di bawah tawaran balik penjual (`<= last_seller - 1000`).
- **Koridor Penjual:** Harus di atas tawaran terakhir pembeli (`>= last_buyer + 1000`) dan turun di bawah tawaran balik penjual sebelumnya (`<= last_seller - 1000`, atau `<= harga_asli` pada tawar balik pertama).

---

## 2. Barter Dua Arah & Multi-Item Bundle (`includes/barter_helper.php`)

### a. Aturan Bundle M-to-N & Arah Dana
1. **Komposisi Bundle (`barter_item`):**
   - Maksimal **3 produk berbeda per sisi** (`sisi = 'diincar'` milik penjual, `sisi = 'ditawarkan'` milik pembeli) dengan kuantitas `1` s.d. stok tersedia.
   - Masing-masing pihak hanya dapat mengubah bundle miliknya sendiri; pada sisi penjual, produk target awal wajib tetap terpasang.
   - Produk target awal wajib memiliki `bisa_barter = 1`, namun item pendamping di dalam bundle milik sendiri boleh diambil dari produk aktif katalog sendiri meskipun `bisa_barter = 0`.
2. **Penyesuaian Dana Dua Arah (`NetCash`):**
   - `tidak_ada` (`Rp 0`): Tukar setara tanpa tambahan uang tunai.
   - `pembeli` (`+nominal`): Pembeli menambah uang tunai (*upgrade*).
   - `penjual` (`-nominal`): Penjual menambah uang tunai (*downgrade*).
   - Seluruh nominal tambahan wajib **kelipatan `Rp 1.000`**.
3. **Koridor Counter & Snapshot Epoch (`riwayat_barter.snapshot_items`):**
   - Selama fingerprint bundle kedua sisi (`IN:...|OUT:...`) tidak berubah, nominal `NetCash` wajib mengerucut mendekati titik temu.
   - Bila salah satu pihak mengubah susunan produk atau kuantitas bundlenya, koridor nominal di-reset penuh untuk epoch bundle baru tersebut.
4. **Anti-Spam Barter (Per Pasangan Pembeli & Toko Penjual):**
   - Maksimal **1 sesi barter aktif** dan **3 pengajuan per hari** per toko penjual, dengan cooldown **30 menit** pasca penolakan.
   - Produk yang sedang terikat pada sesi barter aktif atau masa tunggu *Dual-Checkout* dikunci dari aksi nonaktifkan/hapus di `katalog.php`.

### b. Kesepakatan Atomik & Dual-Checkout 1 Jam
1. Saat salah satu pihak menekan **Terima** (`terimaKesepakatanBarterAtomik()`):
   - Seluruh baris produk kedua sisi dikunci dengan urutan `ORDER BY id ASC FOR UPDATE` (bebas *deadlock*), stok dipotong (`stok_ditahan = 1`), penawaran kompetitor yang tidak cukup stok digugurkan (`BR-03`), dan `batas_waktu` disetel **1 jam**.
2. **Dual-Checkout ke Rekber (`checkout.php`):**
   - Kedua pihak masing-masing membuat **1 pesanan** (`pesanan.id_barter = barter.id`) untuk paket bundle lawan yang akan diterimanya.
   - Pihak penanggung dana membayar: `tambah_dana_deal + ongkir + biaya_layanan (Rp 5.000) + biaya_proteksi (Rp 2.000)`.
   - Pihak penerima dana (atau tukar setara) hanya membayar: `ongkir + biaya_layanan (Rp 5.000) + biaya_proteksi (Rp 2.000)`.
3. **Kunci Pengiriman Bersama (`apakahPengirimanBarterTerkunci()`):**
   - Selama baru 1 pihak yang melunasi checkout, pengiriman ditahan pada status *"Menunggu Lawan Barter Checkout"*.
   - Jika lewat 1 jam belum kedua sisi lunas (`sinkronkanKadaluarsaBarter()`), sesi barter berubah menjadi `expired`, pesanan sepihak otomatis `dibatalkan`, dan stok seluruh produk kedua bundle dipulihkan utuh.

---

## 3. Checkout Multi-Penjual, Escrow, Ulasan, & Pengembalian

- **Multi-Seller Split (`checkout.php`):** Checkout keranjang yang memuat barang dari beberapa toko otomatis dipecah secara atomik menjadi **1 baris `pesanan` per toko** agar ongkir, resi, pencairan Escrow, dan retur berdiri independen per penjual.
- **Siklus Escrow (`pesanan.status_escrow`):**
  - `ditahan` selama pesanan berjalan (`menunggu_pembayaran`, `dibayar`, `dikirim`).
  - Berubah ke `siap_dicairkan` saat pesanan dikonfirmasi `selesai`, lalu dicairkan admin di `admin/transaksi.php` menjadi `dicairkan` (dana bersih penjual = `total_harga - biaya_layanan - biaya_proteksi`).
  - Berubah ke `dikembalikan` jika pesanan `dibatalkan` atau klaim retur disetujui selesai.
- **Pengembalian / Retur (`aju_pengembalian.php`, `kelola_return.php`, `detail_return.php`):**
  - Pembeli dapat mengajukan retur dalam jendela pemeriksaan (`INSPECTION_WINDOW_SECONDS = 3600` detik untuk demo) disertai alasan baku dan unggahan maks. 5 bukti (`JPG`, `PNG`, `MP4` hingga 10 MB/berkas).
  - Penjual meninjau bukti dan menyetujui (otomatis menyelesaikan pengembalian dana) atau menolak beserta `alasan_tolak`.
- **Invoice PDF (`detail_pesanan.php?id=X&download_invoice=1`):**
  - Merender bukti transaksi resmi A4 menggunakan Dompdf dengan font lokal `Plus Jakarta Sans` dan cache runtime di direktori sementara sistem (`sys_get_temp_dir()/loote_dompdf_fonts`).

---

## 4. Real-Time Chat & Anti-Bottleneck PC Checker

- **Chat Pembeli-Penjual (`chat.php`, `chat_api.php`, `includes/chat_helper.php`):**
  - Satu ruang `percakapan` per pasangan `(id_pembeli, id_penjual)` dengan konteks produk terakhir, indikator kehadiran online (`<= 60` detik), lampiran gambar/dokumen tervalidasi MIME, perlindungan CSRF (`csrf_chat`), dan balasan cepat/asisten bot toko (`is_bot = 1`).
- **Anti-Bottleneck PC Checker (`pc-checker.php`, `pc-checker/`):**
  - Membaca isi keranjang aktif pengguna secara *read-only* (`pc-checker/cart-action.php`), mencocokkan spesifikasi komponen terhadap kamus referensi (`pc-checker/fixtures/hardware.json` & `performance.json`) maupun input komponen milik sendiri (*owned hardware*), lalu mengevaluasi kompatibilitas soket/DDR/dimensi fisik, estimasi PSU, dan potensi *bottleneck* (`pc-checker/check.php`).
