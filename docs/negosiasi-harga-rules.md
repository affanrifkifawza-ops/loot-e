# Aturan Perhitungan & Wheel Picker Negosiasi Harga (Loot-E)

Ringkasan spesifikasi perhitungan nominal penawaran, kelipatan (step), validasi pasca penolakan, dan peringatan tawaran potongan besar pada halaman detail produk.

- **Sumber Logika (Single Source of Truth):**
  - Fase 1 (Penawaran Awal): `hitungAturanNego(int $hargaProduk, int $lastRejectedOffer = 0)` di `config/helpers.php`
  - Fase 2 (Counter-Offer Sesi Aktif): `hitungAturanCounterNego(int $hargaAsli, int $lastBuyerOffer, int $lastSellerOffer = 0, string $role = 'pembeli')` di `config/helpers.php`
- **Implementasi UI & Guard Backend:**
  - Fase 1 (Wheel Picker): `detail_produk.php` (modal `#modal-nego` + POST `action=ajukan_nego`)
  - Fase 2 (Input Angka Dinamis): `status_negosiasi.php` (pembeli `action=ajukan_harga_baru`) & `pengajuan_nego.php` (penjual `action=tawar_balik`)
- **Komponen Dialog Peringatan:** `components/confirm_modal.php` (`window.looteConfirm`, varian `warning`)

---

## 1. Tujuan Aturan

1. **Mencegah permainan angka tipis (micro-increment gaming):** pembeli tidak dapat menawar nominal receh seperti `Rp 1.500.001` lalu naik menjadi `Rp 1.500.002` setelah ditolak.
2. **Menghilangkan input tidak valid dari UI:** daftar harga pada wheel picker hanya berisi nominal yang sudah lolos aturan batas bawah, batas atas, kelipatan, dan kenaikan pasca penolakan.
3. **Menjaga kualitas penawaran:** memberi peringatan sebelum pembeli mengirim tawaran dengan potongan terlalu besar (`> 25%`) agar tidak membuang kuota harian (maksimal 3x per hari).

---

## 2. Tabel Tier Kelipatan (`step`)

Kelipatan nominal ditentukan otomatis berdasarkan **harga asli produk (`harga`)**:

| Rentang Harga Produk | Kelipatan Wajib (`step`) | Contoh Opsi pada Roda |
|---|---:|---|
| `< Rp 20.000` (safety net) | `Rp 1.000` | Rp 10.000, Rp 11.000, Rp 12.000 |
| `Rp 20.000 - Rp 99.999` | `Rp 5.000` | Rp 45.000, Rp 50.000, Rp 55.000 |
| `Rp 100.000 - Rp 499.999` | `Rp 10.000` | Rp 160.000, Rp 170.000, Rp 180.000 |
| `Rp 500.000 - Rp 1.999.999` | `Rp 25.000` | Rp 1.500.000, Rp 1.525.000, Rp 1.550.000 |
| `Rp 2.000.000 - Rp 9.999.999` | `Rp 50.000` | Rp 3.450.000, Rp 3.500.000, Rp 3.550.000 |
| `>= Rp 10.000.000` | `Rp 100.000` | Rp 10.500.000, Rp 10.600.000, Rp 10.700.000 |

---

## 3. Rumus Pembentukan Daftar Harga Penawaran

Seluruh nominal dihitung dengan rumus berikut agar UI dan validasi server selalu identik:

### a. Batas Bawah Dasar (`base_min`)
Minimal **50% dari harga produk**, dibulatkan ke atas ke kelipatan `step` terdekat:

```text
base_min = ceil(max(step, harga * 0.5) / step) * step
```

### b. Batas Atas Valid (`max_valid`)
Harus **di bawah harga asli** (`< harga`) dan tetap berada pada kelipatan `step`:

```text
max_valid = floor((harga - 1) / step) * step
```

### c. Kenaikan Minimal Pasca Ditolak (`min_raise`)
Jika pembeli sebelumnya pernah ditolak (`status = 'ditolak'`) pada produk yang sama, tawaran baru harus naik minimal **2% dari harga asli** (dibulatkan ke atas ke kelipatan `step`, minimal `1 * step`):

```text
min_raise = max(step, ceil((harga * 0.02) / step) * step)
```

### d. Batas Bawah Efektif (`effective_min`)
- **Belum pernah ditolak:** `effective_min = base_min`
- **Pernah ditolak pada `last_rejected`:**
  ```text
  rejected_floor = ceil((last_rejected + min_raise) / step) * step
  effective_min  = max(base_min, rejected_floor)
  ```

### e. Pembentukan Daftar Opsi (`options[]`)
- Jika `effective_min <= max_valid`, sistem membentuk daftar berurutan dari `effective_min` sampai `max_valid` dengan loncatan `step`:
  ```text
  options = [effective_min, effective_min + step, ..., max_valid]
  ```
- Jika `effective_min > max_valid` (artinya tawaran terakhir yang ditolak sudah terlalu dekat dengan harga asli sehingga kenaikan minimal menyamai atau melewati harga listing), maka `can_offer = false`. Pembeli diarahkan menggunakan tombol **Beli Sekarang**.

### f. Posisi Default Roda (`default_offer`)
Roda dibuka pada posisi sekitar **90% harga asli** (dibulatkan ke kelipatan `step`, lalu dibatasi dalam `[effective_min, max_valid]`):

```text
raw_default   = round((harga * 0.9) / step) * step
default_offer = min(max_valid, max(effective_min, raw_default))
```

### g. Tombol Pilih Cepat (Quick Chips)
Chip `-5%`, `-10%`, `-15%`, `-25%` dihitung dengan `round((harga * (1 - pct / 100)) / step) * step`. Chip hanya ditampilkan jika hasilnya masuk rentang `[effective_min, max_valid]` dan tidak duplikat.

---

## 4. Contoh Perhitungan Nyata

| Harga Produk | `step` | `base_min` (50%) | `max_valid` | `default_offer` (~90%) | Jumlah Opsi Awal | `min_raise` (2%) | Contoh Pasca Ditolak -> `effective_min` |
|---:|---:|---:|---:|---:|---:|---:|---|
| Rp 85.000 | Rp 5.000 | Rp 45.000 | Rp 80.000 | Rp 75.000 | 8 opsi | Rp 5.000 | Ditolak Rp 65.000 -> min Rp 70.000 |
| Rp 320.000 | Rp 10.000 | Rp 160.000 | Rp 310.000 | Rp 290.000 | 16 opsi | Rp 10.000 | Ditolak Rp 260.000 -> min Rp 270.000 |
| Rp 1.800.000 | Rp 25.000 | Rp 900.000 | Rp 1.775.000 | Rp 1.625.000 | 36 opsi | Rp 50.000 | Ditolak Rp 1.500.000 -> min Rp 1.550.000 |
| Rp 1.549.000 *(tidak bulat)* | Rp 25.000 | Rp 775.000 | Rp 1.525.000 | Rp 1.400.000 | 31 opsi | Rp 50.000 | Ditolak Rp 1.275.000 -> min Rp 1.325.000 |
| Rp 12.500.000 | Rp 100.000 | Rp 6.300.000 | Rp 12.400.000 | Rp 11.300.000 | 62 opsi | Rp 300.000 | Ditolak Rp 10.500.000 -> min Rp 10.800.000 |

---

## 5. Zona Potongan & Dialog Peringatan Tawaran Sadis

Persentase potongan dihitung dari harga asli:

```text
discount_pct = max(1, round(((harga - nominal) / harga) * 100))
```

| Zona | Rentang Potongan | Indikator UI | Perilaku Saat Klik "Kirim Tawaran" |
|---|---|---|---|
| **Dekat harga asli** | `1% - 12%` | Hijau (emerald) | Langsung kirim POST negosiasi |
| **Tawaran menengah** | `13% - 25%` | Kuning / amber | Langsung kirim POST negosiasi |
| **Potongan besar (Sadis)** | `> 25%` (`26% - 50%`) | Oranye | Munculkan dialog konfirmasi `window.looteConfirm` |

### Alur Dialog Peringatan (`discount_pct > 25`)
1. Pembeli menekan **Kirim Tawaran** di modal wheel picker.
2. Sistem menahan submit dan menampilkan dialog peringatan (`confirm_modal.php`, varian `warning`) yang berisi:
   - Informasi nominal dan persentase potongan yang terpaut jauh dari harga asli sehingga berpeluang besar ditolak penjual.
   - Pengingat batas **maksimal 3x pengajuan per hari** (beserta sisa kuota hari ini bila sudah terpakai), jeda **30 menit**, dan kewajiban menaikkan tawaran jika ditolak.
3. Pembeli memilih:
   - **Ubah Tawaran:** menutup dialog peringatan saja, kembali ke wheel picker pada posisi terakhir.
   - **Tetap Kirim Tawaran:** melanjutkan pengiriman form `POST action=ajukan_nego`.

---

## 6. Validasi Backend (`detail_produk.php`)

Meskipun wheel picker hanya menampilkan opsi valid, backend tetap memverifikasi ulang seluruh aturan untuk mencegah manipulasi request (DevTools / POST manual):

1. **CSRF & Kepemilikan:** token valid, produk tersedia dengan stok cukup, fitur `bisa_nego = 1`, dan pembeli bukan pemilik produk (BR-01).
2. **Rentang Valid:** `$nominal >= $baseMin && $nominal <= $maxValid && $nominal < $hargaAsliProd`.
3. **Validasi Kelipatan:** `$nominal % $step === 0`.
4. **Sesi Aktif:** maksimal 1 sesi aktif (`pending` / `counter_offer`) per pembeli per produk.
5. **Kuota Harian:** maksimal **3x pengajuan per hari** per produk (`DATE(created_at) = CURDATE() AND status <> 'gagal'`).
6. **Cooldown & Kenaikan Pasca Ditolak:**
   - Jeda minimal **30 menit** sejak penolakan terakhir (dihitung di MySQL via `TIMESTAMPDIFF`).
   - Harus memenuhi `$nominal >= $afterRejectRules['effective_min']` (naik minimal `min_raise` sebesar 2% dibulatkan ke kelipatan `step`).
   - Ditolak dengan pesan jelas jika `can_offer === false` (tawaran sebelumnya sudah mentok mendekati harga asli).

---

## 7. Fase 2: Counter-Offer Dinamis pada Sesi Negosiasi Aktif

Berbeda dari penawaran awal di `detail_produk.php` yang memakai Wheel Picker ketat, setelah sesi masuk ke tahap tawar-menawar aktif (`status_negosiasi.php` untuk pembeli dan `pengajuan_nego.php` untuk penjual), modal counter memakai **input angka dinamis** (terformat titik ribuan) agar kedua pihak lebih leluasa mencari titik temu, namun tetap dikunci oleh 2 aturan utama:

### a. Anti Permainan Angka Perak
- Seluruh nominal counter pembeli maupun penjual wajib **kelipatan `Rp 1.000`** (`$nominal % 1000 === 0`).
- Tiga digit belakang selalu `000` (tidak menerima nominal receh seperti `Rp 1.600.001` atau `Rp 1.600.500`).
- Jika user mengetik nominal dengan angka perak di UI, muncul peringatan inline beserta tombol 1-klik **Bulatkan ke Rp X.XXX.000**.

### b. Aturan Koridor Mengerucut (Tidak Boleh Mundur / Makin Sadis)

| Pihak & Halaman | Batas Bawah (`min_allowed`) | Batas Atas (`max_allowed`) | Aturan Inti |
|---|---|---|---|
| **Pembeli** (`status_negosiasi.php`) | `max(50% harga, ceil((tawaran_pembeli_terakhir + 1) / 1000) * 1000)` | `floor((tawaran_penjual_terakhir - 1) / 1000) * 1000` | Tidak boleh mundur/lebih sadis dari tawaran awalnya sendiri, dan harus di bawah tawaran balik penjual (jika setuju, klik **Terima & Checkout**). |
| **Penjual** (`pengajuan_nego.php`) | `ceil((tawaran_pembeli_terakhir + 1) / 1000) * 1000` | Jika belum pernah tawar balik: `floor(harga_asli / 1000) * 1000`. Jika sudah pernah tawar balik: `floor((tawaran_penjual_terakhir - 1) / 1000) * 1000`. | Harus di atas tawaran pembeli (jika setuju, klik **Terima Penawaran**), dan tawar balik lanjutan harus mengerucut turun di bawah tawar balik penjual sebelumnya. |

### c. Contoh Koridor Counter
Misal harga produk **Rp 1.800.000**:
1. **Penawaran awal pembeli (Fase 1 - Wheel Picker):** `Rp 1.500.000`
2. **Tawar balik penjual (Fase 2 - Input Dinamis):** rentang valid `Rp 1.501.000` s/d `Rp 1.800.000` -> penjual kirim `Rp 1.700.000`.
3. **Counter pembeli (Fase 2 - Input Dinamis):** rentang valid otomatis menyempit menjadi `Rp 1.501.000` s/d `Rp 1.699.000` (kelipatan `Rp 1.000`).
   - Input `Rp 1.450.000` -> **ditolak** (di bawah tawaran awal `Rp 1.500.000`).
   - Input `Rp 1.615.500` -> **ditolak** (angka perak, ditawarkan bulatkan ke `Rp 1.616.000`).
   - Input `Rp 1.615.000` -> **valid** dan langsung terkirim.
4. **Tawar balik penjual putaran ke-2:** rentang valid otomatis menyempit menjadi `Rp 1.616.000` s/d `Rp 1.699.000` (kelipatan `Rp 1.000`).
5. Jika `min_allowed > max_allowed` (selisih sudah `<= Rp 1.000`), tombol kirim counter dinonaktifkan dan user diarahkan langsung **Terima** atau **Tolak**.
