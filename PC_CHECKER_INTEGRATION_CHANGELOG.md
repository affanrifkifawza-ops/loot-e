# Integrasi Anti-Bottleneck
2 Desember 2026. Branch `feature/anti-bottleneck` dibuat dari develop bersih pada `3dbc777940cddcfab3216012e0a553b32858b521`. Referensi runtime berasal dari direktori saudara loot-e-integration; loot-e-develop adalah baseline historis ZIP. Tidak ada migrasi SQL.

| File host | Perubahan |
|---|---|
| index.php | CTA hero dan kartu menuju pc-checker.php. Toast demo dan listener lamanya dilepas. |
| components/navbar.php | Satu ikon chip, nama aksesibel Anti-Bottleneck, tooltip fixed di luar pill. Profil, salam, dropdown, notifikasi dan pencarian memakai implementasi branch ini. |
| login.php | Tambahan tujuan internal pc-checker.php pada allowlist setelah login. |

Entry root memuat workspace modul dengan navbar/footer host. Judul tab Loot-E Anti-Bottleneck, tanpa deklarasi favicon khusus. Script tooltip dimuat oleh navbar. Tidak ada perubahan pada checkout, auth.php, cart.php, footer, konfigurasi koneksi atau skema.

Adapter lib/market-data.php memakai getDbConnection() dan SELECT berparameter dengan id pembeli dari sesi. Join keranjang, produk, kategori, pengguna dan foto produk membatasi listing ke cart pengguna. Ketidaklengkapan atribut tetap unknown. cart-action.php hanya menerima read. check.php memvalidasi rakitan terhadap snapshot server. Hardware sendiri bebas listing dan bernilai nol. Referensi hardware, normalisasi manual, analisis daya dan bukti gaming dipindahkan bersama engine.

Draft v4 dipisah menurut akun, sesi dan deployment. Akar masalah RAM dahulu adalah kategori aktif hardcoded saat inisialisasi dan reset. Versi yang ditransfer memakai active=null, mengosongkan preview setelah reset sukses dan memulihkan isi draft tanpa membuka RAM. Tidak ada impor otomatis. Geometri chassis disalin identik.

Lihat [manifest](PC_CHECKER_CHANGE_MANIFEST.md) dan [hasil pengujian](PC_CHECKER_FINAL_TEST_REPORT.md).


## Refinement navbar dan pemilih komponen — 2 Desember 2026

components/navbar.php memakai satu tooltip assets/nav-tooltip.js yang sudah ada untuk Notifikasi, Anti-Bottleneck, Keranjang dan Profil Saya. Salam dipindahkan dari tampilan trigger; nama akun tetap ada dalam dropdown. Lebar maksimum pencarian desktop 490px. Warna hover dan area klik mengikuti gaya pill. pc-checker/assets/checker.js dan checker.css membagi selector bersama menjadi keadaan kosong, daftar produk, dan hasil filter kosong. CTA kosong tunggal memakai search.php?kategori=1/2/3 untuk GPU/CPU/RAM atau search.php?q=nama kategori lainnya. Tombol kembali ke cart pada hasil analisis tetap tersedia.

## 2 Desember 2026 — pemilih kategori kosong

Apache menyajikan JS dengan cabang empty state baru, tetapi URL aset sebelumnya identik dengan implementasi lama. Cache browser asal screenshot tidak dapat diperiksa. pc-checker/index.php kini memberi URL CSS/JS pemilih versi hash isi. checker.js memakai ikon cart, memuat snapshot terbaru sebelum pilih/ganti/rekomendasi, serta memisahkan status loading, gagal, kosong dan hasil filter. Navigasi dan penyimpanan rakitan tetap menggunakan alur sebelumnya.

Edge/Playwright membuka semua delapan kategori dengan akun tanpa hardware tersedia. Tiap modal mempunyai satu CTA yang tepat ke search.php (HTTP 200), tanpa input, jumlah, petunjuk kuantitas atau tautan kembali ke cart. Delapan screenshot aktual tersimpan di docs/anti-bottleneck-qa/empty-selectors/. Restore, owned, kembali ke cart dan reset lulus. Impor produk nyata serta simulasi kegagalan jaringan tidak diuji pada run ini.
