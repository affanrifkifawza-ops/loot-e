# Verifikasi integrasi, 2 Desember 2026
URL http://localhost/loot-e/pc-checker.php. PHP Laragon, Edge headless melalui Playwright, DB marketplace lokal dan satu akun uji. Browser dijalankan dengan variabel LOOTE_QA_EMAIL, LOOTE_QA_PASSWORD, EDGE_BIN dan PLAYWRIGHT_PATH. Jangan simpan nilainya di Git.

| Status | Pengujian dan hasil |
|---|---|
| PASS | PHP CLI tests/evaluate.php (16), analysis.php (38), cart.php (8), market-specs.php (11), dalam pc-checker/. Aturan dan skenario campuran memakai fixture uji. |
| PASS | Lint 24 file PHP host/modul/test, pemeriksaan sintaks JavaScript, git diff --check. |
| PASS | node pc-checker/tests/marketplace.cjs: hero dan ikon menuju entry yang sama, judul tab, tanpa favicon khusus, salam profil, dropdown notifikasi dan profil, fokus/hover/Escape tooltip, reduced motion dan tap emulasi mobile. |
| PASS | Fresh dan refresh 0/8 Rp0 tanpa highlight. Delapan pemilih menyamai hasil cart aktual. Rakitan owned, konflik DDR, autofill, daya/gaming, return cart, persistensi lima komponen, hapus dan reset. Snapshot cart identik sebelum dan sesudah. Tidak ada galat JS atau request gagal dalam pemantauan suite. |
| PASS | API tamu/logout 401, scope sesi berbeda 409, operasi tulis ditolak 422. |
| PASS | SHA-256 master chassis 4ad2c4cf701e92c55aa12d41356bc3ed1b8a65b0abca53f7ced5be88bdbeb17c sama dengan baseline ilustrasi. |
| BLOCKED | Run pertama mengharuskan RAM aktual. Adapter akun ini mengembalikan nol listing hardware yang layak. Suite disesuaikan untuk menguji kondisi tersebut dengan RAM milik sendiri. Impor produk aktual, harga produk nonnol dan campuran cart/owned pada DB ini perlu diuji dengan keranjang berisi hardware. |
| NOT TESTED | Pergantian antara dua akun nyata, pengiriman notifikasi baru, transaksi checkout, perangkat fisik, browser selain Edge dan regresi penuh seluruh halaman marketplace. |


## Refinement navbar dan pemilih komponen — 2 Desember 2026

Edge + Playwright (pc-checker/tests/marketplace.cjs), akun aktual dengan GPU, CPU dan RAM. PASS: empat tooltip dan posisi kontrol stabil, Escape, fokus keyboard chip, reduced motion, dropdown profil/notifikasi, tap mobile, 8 pemilih; 5 kategori kosong tanpa pencarian, satu tautan yang merespons HTTP 200; untuk 3 kategori berisi produk, pencarian tanpa hasil dan pemulihan daftar setelah pencarian dihapus. Impor RAM aktual, rakitan campuran, analisis, kembali ke cart, refresh dan reset lulus. Snapshot cart sama; tidak ada galat JS atau jaringan dalam suite. Pemeriksaan PHP dan JS lulus. Penambahan produk baru melalui marketplace lalu kembali tidak diuji pada cart nyata. Screenshot ada di docs/anti-bottleneck-qa/.

## 2 Desember 2026 — pemilih kategori kosong

Apache menyajikan JS dengan cabang empty state baru, tetapi URL aset sebelumnya identik dengan implementasi lama. Cache browser asal screenshot tidak dapat diperiksa. pc-checker/index.php kini memberi URL CSS/JS pemilih versi hash isi. checker.js memakai ikon cart, memuat snapshot terbaru sebelum pilih/ganti/rekomendasi, serta memisahkan status loading, gagal, kosong dan hasil filter. Navigasi dan penyimpanan rakitan tetap menggunakan alur sebelumnya.

Edge/Playwright membuka semua delapan kategori dengan akun tanpa hardware tersedia. Tiap modal mempunyai satu CTA yang tepat ke search.php (HTTP 200), tanpa input, jumlah, petunjuk kuantitas atau tautan kembali ke cart. Delapan screenshot aktual tersimpan di docs/anti-bottleneck-qa/empty-selectors/. Restore, owned, kembali ke cart dan reset lulus. Impor produk nyata serta simulasi kegagalan jaringan tidak diuji pada run ini.
