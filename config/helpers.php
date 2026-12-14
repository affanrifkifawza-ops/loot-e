<?php
// helpers.php - Fungsi bantu tampilan yang dipakai lebih dari satu halaman

/**
 * Ikon Phosphor per nama kategori. Kategori baru yang belum terdaftar memakai ikon umum.
 */
function kategoriIcon(string $nama): string
{
    static $map = [
        'gpu'          => 'ph-graphics-card',
        'cpu'          => 'ph-cpu',
        'ram'          => 'ph-memory',
        'motherboard'  => 'ph-circuit-board',
        'storage'      => 'ph-hard-drives',
        'power supply' => 'ph-lightning',
        'pc case'      => 'ph-desktop-tower',
        'cpu cooler'   => 'ph-fan',
        'laptop'       => 'ph-laptop',
        'phone'        => 'ph-device-mobile',
        'smartphone'   => 'ph-device-mobile',
        'monitor'      => 'ph-monitor',
        'headphones'   => 'ph-headphones',
        'headset'      => 'ph-headphones',
        'keyboard'     => 'ph-keyboard',
        'mouse'        => 'ph-mouse',
        'tablet'       => 'ph-device-tablet',
        'aksesoris'    => 'ph-bag-simple',
    ];
    return $map[strtolower(trim($nama))] ?? 'ph-tag';
}

function formatRupiah(int $angka): string
{
    return 'Rp ' . number_format($angka, 0, ',', '.');
}

/**
 * Mem-parsing kolom `produk.deskripsi` (JSON terstruktur) menjadi 3 bagian untuk tab detail produk:
 * ringkasan, spesifikasi (array label-nilai dinamis), dan riwayat kondisi.
 * Tetap aman jika data lama masih berupa teks biasa (fallback ke ringkasan).
 */
function parseDeskripsiProduk(?string $rawDeskripsi): array
{
    $raw = trim((string)$rawDeskripsi);
    $default = [
        'is_structured' => false,
        'ringkasan'     => $raw,
        'spesifikasi'   => [],
        'riwayat'       => [],
    ];

    if ($raw === '') {
        return $default;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
        return $default;
    }

    $spesifikasi = [];
    if (!empty($decoded['spesifikasi']) && is_array($decoded['spesifikasi'])) {
        foreach ($decoded['spesifikasi'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = trim((string)($item['label'] ?? ''));
            $nilai = trim((string)($item['nilai'] ?? ''));
            if ($label !== '' && $nilai !== '') {
                $spesifikasi[] = ['label' => $label, 'nilai' => $nilai];
            }
        }
    }

    $riwayat = [];
    if (!empty($decoded['riwayat']) && is_array($decoded['riwayat'])) {
        foreach ($decoded['riwayat'] as $key => $val) {
            $valStr = trim((string)$val);
            if ($valStr !== '') {
                $riwayat[(string)$key] = $valStr;
            }
        }
    }

    return [
        'is_structured' => true,
        'ringkasan'     => trim((string)($decoded['ringkasan'] ?? '')),
        'spesifikasi'   => $spesifikasi,
        'riwayat'       => $riwayat,
    ];
}

/**
 * Mem-parsing kolom `pengguna.alamat` (JSON terstruktur dari alamat_user.php atau teks biasa lama).
 * Mengembalikan null jika alamat kosong.
 */
function parseAlamatPengguna(?string $rawAlamat, array $fallbackUser = []): ?array
{
    $raw = trim((string)$rawAlamat);
    if ($raw === '') {
        return null;
    }

    $decoded = json_decode($raw, true);
    if (is_array($decoded) && json_last_error() === JSON_ERROR_NONE) {
        $fallbackNoHp = trim((string)($fallbackUser['no_hp'] ?? ''));
        $parsedTelepon = $fallbackNoHp !== '' ? $fallbackNoHp : trim((string)($decoded['telepon'] ?? ''));

        $parsed = [
            'is_structured'   => true,
            'nama_penerima'   => trim((string)($decoded['nama_penerima'] ?? '')),
            'telepon'         => $parsedTelepon,
            'provinsi'        => trim((string)($decoded['provinsi'] ?? '')),
            'kota'            => trim((string)($decoded['kota'] ?? '')),
            'kecamatan'       => trim((string)($decoded['kecamatan'] ?? '')),
            'kelurahan'       => trim((string)($decoded['kelurahan'] ?? '')),
            'kode_pos'        => trim((string)($decoded['kode_pos'] ?? '')),
            'alamat_lengkap'  => trim((string)($decoded['alamat_lengkap'] ?? '')),
            'detail_tambahan' => trim((string)($decoded['detail_tambahan'] ?? '')),
        ];

        if (
            $parsed['alamat_lengkap'] === '' &&
            $parsed['nama_penerima'] === '' &&
            $parsed['kota'] === '' &&
            $parsed['provinsi'] === ''
        ) {
            return null;
        }

        return $parsed;
    }

    return [
        'is_structured'   => false,
        'nama_penerima'   => trim((string)($fallbackUser['nama'] ?? '')),
        'telepon'         => trim((string)($fallbackUser['no_hp'] ?? '')),
        'provinsi'        => '',
        'kota'            => '',
        'kecamatan'       => '',
        'kelurahan'       => '',
        'kode_pos'        => '',
        'alamat_lengkap'  => $raw,
        'detail_tambahan' => '',
    ];
}

/**
 * Mengubah kolom `pengguna.alamat` (JSON maupun teks biasa) menjadi string lokasi yang rapi untuk ditampilkan.
 */
function formatAlamatRingkas(?string $rawAlamat, bool $kotaOnly = false): string
{
    $parsed = parseAlamatPengguna($rawAlamat);
    if ($parsed === null) {
        return '';
    }

    if ($parsed['is_structured']) {
        if ($kotaOnly) {
            return $parsed['kota'] !== ''
                ? $parsed['kota']
                : ($parsed['provinsi'] !== '' ? $parsed['provinsi'] : $parsed['alamat_lengkap']);
        }

        $parts = array_values(array_filter([
            $parsed['alamat_lengkap'],
            $parsed['kota'],
            $parsed['provinsi'],
        ], static fn($v) => $v !== ''));

        return implode(', ', $parts);
    }

    $raw = $parsed['alamat_lengkap'];
    if ($kotaOnly) {
        $parts = array_values(array_filter(array_map('trim', explode(',', $raw))));
        return !empty($parts) ? end($parts) : $raw;
    }

    return $raw;
}

/**
 * Mem-parsing kolom `pengguna.info_rekening` (JSON terstruktur atau teks biasa lama seperti "BCA - 1234567890").
 * Mengembalikan null jika data rekening kosong.
 */
function parseRekeningPengguna(?string $rawRekening): ?array
{
    $raw = trim((string)$rawRekening);
    if ($raw === '') {
        return null;
    }

    $decoded = json_decode($raw, true);
    if (is_array($decoded) && json_last_error() === JSON_ERROR_NONE) {
        $parsed = [
            'is_structured'  => true,
            'nama_bank'      => trim((string)($decoded['nama_bank'] ?? '')),
            'nama_pemilik'   => trim((string)($decoded['nama_pemilik'] ?? '')),
            'nomor_rekening' => trim((string)($decoded['nomor_rekening'] ?? '')),
        ];

        if (
            $parsed['nama_bank'] === '' &&
            $parsed['nama_pemilik'] === '' &&
            $parsed['nomor_rekening'] === ''
        ) {
            return null;
        }

        return $parsed;
    }

    $namaBank = '';
    $nomorRekening = $raw;
    if (str_contains($raw, ' - ')) {
        [$bankPart, $rekPart] = explode(' - ', $raw, 2);
        $namaBank = trim($bankPart);
        $nomorRekening = trim($rekPart);
    }

    return [
        'is_structured'  => false,
        'nama_bank'      => $namaBank,
        'nama_pemilik'   => '',
        'nomor_rekening' => $nomorRekening,
    ];
}

/**
 * Mengubah kolom `pengguna.info_rekening` menjadi string satu baris yang rapi untuk tampilan UI.
 */
function formatRekeningRingkas(?string $rawRekening): string
{
    $parsed = parseRekeningPengguna($rawRekening);
    if ($parsed === null) {
        return '';
    }

    $mainParts = array_values(array_filter([
        $parsed['nama_bank'],
        $parsed['nomor_rekening'],
    ], static fn($v) => $v !== ''));

    $summary = implode(' - ', $mainParts);
    if ($parsed['nama_pemilik'] !== '') {
        $summary .= ($summary !== '' ? ' ' : '') . '(a.n. ' . $parsed['nama_pemilik'] . ')';
    }

    return $summary;
}

/**
 * Kelas warna & border tag kondisi produk (selaras di kartu produk dan detail produk).
 * Memenuhi kontras WCAG AA (>= 4.5:1).
 */
function kondisiBadgeClasses(string $kondisi): string
{
    $isBaru = strtolower(trim($kondisi)) === 'baru';
    return $isBaru
        ? 'bg-emerald-50 text-emerald-700 border border-emerald-200/70'
        : 'bg-[#FFF8E1] text-[#92400E] border border-amber-200/70';
}

/**
 * Menghitung kelipatan (step), rentang nominal valid, kenaikan minimal pasca-ditolak,
 * dan daftar opsi penawaran untuk fitur negosiasi (Single Source of Truth frontend & backend).
 */
function hitungAturanNego(int $hargaProduk, int $lastRejectedOffer = 0): array
{
    $harga = max(1000, $hargaProduk);

    if ($harga < 20000) {
        $step = 1000;
    } elseif ($harga < 100000) {
        $step = 5000;
    } elseif ($harga < 500000) {
        $step = 10000;
    } elseif ($harga < 2000000) {
        $step = 25000;
    } elseif ($harga < 10000000) {
        $step = 50000;
    } else {
        $step = 100000;
    }

    $baseMin  = (int)(ceil(max($step, $harga * 0.5) / $step) * $step);
    $maxValid = (int)(floor(($harga - 1) / $step) * $step);

    if ($maxValid < $step) {
        $maxValid = max(1000, $harga - 1);
    }
    if ($baseMin > $maxValid) {
        $baseMin = $maxValid;
    }

    $minRaise = max($step, (int)(ceil(($harga * 0.02) / $step) * $step));

    $rejectedFloor = 0;
    $effectiveMin  = $baseMin;
    if ($lastRejectedOffer > 0) {
        $rejectedFloor = (int)(ceil(($lastRejectedOffer + $minRaise) / $step) * $step);
        $effectiveMin  = max($baseMin, $rejectedFloor);
    }

    $canOffer = $effectiveMin <= $maxValid;
    $options  = [];
    if ($canOffer) {
        for ($v = $effectiveMin; $v <= $maxValid; $v += $step) {
            $options[] = $v;
        }
    }

    $rawDefault   = (int)(round(($harga * 0.9) / $step) * $step);
    $defaultOffer = $canOffer
        ? min($maxValid, max($effectiveMin, $rawDefault))
        : $maxValid;

    return [
        'harga_asli'         => $harga,
        'step'               => $step,
        'base_min'           => $baseMin,
        'max_valid'          => $maxValid,
        'min_raise'          => $minRaise,
        'last_rejected'      => max(0, $lastRejectedOffer),
        'rejected_floor'     => $rejectedFloor,
        'effective_min'      => $effectiveMin,
        'can_offer'          => $canOffer,
        'default_offer'      => $defaultOffer,
        'severe_discount_gt' => 25,
        'options'            => $options,
    ];
}

/**
 * Menghitung aturan counter-offer dinamis pada sesi negosiasi aktif (status_negosiasi.php & pengajuan_nego.php).
 * Input bebas berbasis angka, namun wajib kelipatan Rp 1.000 (anti permainan angka perak)
 * dan selalu mengerucut di antara tawaran terakhir pembeli dan penjual.
 */
function hitungAturanCounterNego(
    int $hargaAsli,
    int $lastBuyerOffer,
    int $lastSellerOffer = 0,
    string $role = 'pembeli'
): array {
    $step       = 1000;
    $harga      = max($step, $hargaAsli);
    $minWajar50 = (int)(ceil(max($step, $harga * 0.5) / $step) * $step);

    if ($role === 'penjual') {
        $minAllowed = (int)(ceil(($lastBuyerOffer + 1) / $step) * $step);
        if ($lastSellerOffer > 0 && $lastSellerOffer < $harga) {
            $maxAllowed = (int)(floor(($lastSellerOffer - 1) / $step) * $step);
        } else {
            $maxAllowed = (int)(floor($harga / $step) * $step);
            if ($maxAllowed < $step) {
                $maxAllowed = $harga;
            }
        }
    } else {
        $floorFromSelf = $lastBuyerOffer > 0
            ? (int)(ceil(($lastBuyerOffer + 1) / $step) * $step)
            : $minWajar50;
        $minAllowed = max($minWajar50, $floorFromSelf);

        $upperCeiling = ($lastSellerOffer > 0 && $lastSellerOffer < $harga)
            ? $lastSellerOffer
            : $harga;
        $maxAllowed = (int)(floor(($upperCeiling - 1) / $step) * $step);
    }

    $canCounter = $minAllowed <= $maxAllowed;
    $suggested  = $canCounter
        ? (int)(round((($minAllowed + $maxAllowed) / 2) / $step) * $step)
        : $minAllowed;
    if ($canCounter) {
        $suggested = min($maxAllowed, max($minAllowed, $suggested));
    }

    return [
        'role'              => $role,
        'step'              => $step,
        'harga_asli'        => $harga,
        'last_buyer_offer'  => max(0, $lastBuyerOffer),
        'last_seller_offer' => max(0, $lastSellerOffer),
        'min_allowed'       => $minAllowed,
        'max_allowed'       => $maxAllowed,
        'can_counter'       => $canCounter,
        'suggested'         => $suggested,
    ];
}

/**
 * Migrasi idempoten skema Barter Dua Arah & Dual-Checkout agar database lokal tim
 * langsung kompatibel meskipun belum mengimpor ulang db_loote.sql.
 */
function ensureBarterSchemaColumns(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $barterCols = array_flip($db->query("SHOW COLUMNS FROM barter")->fetchAll(PDO::FETCH_COLUMN));
        $barterAlters = [
            'penanggung_dana_deal' => "ALTER TABLE barter ADD COLUMN penanggung_dana_deal ENUM('tidak_ada', 'pembeli', 'penjual') NOT NULL DEFAULT 'tidak_ada' AFTER tambah_dana_deal",
            'stok_ditahan'         => "ALTER TABLE barter ADD COLUMN stok_ditahan TINYINT(1) NOT NULL DEFAULT 0 AFTER penanggung_dana_deal",
            'ditolak_oleh'         => "ALTER TABLE barter ADD COLUMN ditolak_oleh ENUM('pembeli', 'penjual') DEFAULT NULL AFTER status",
            'alasan_tolak'         => "ALTER TABLE barter ADD COLUMN alasan_tolak VARCHAR(255) DEFAULT NULL AFTER ditolak_oleh",
        ];
        $barterMigrated = false;
        foreach ($barterAlters as $col => $sql) {
            if (!isset($barterCols[$col])) {
                $db->exec($sql);
                $barterMigrated = true;
            }
        }
        if ($barterMigrated) {
            $db->exec("UPDATE barter SET penanggung_dana_deal = 'pembeli' WHERE tambah_dana_deal > 0 AND penanggung_dana_deal = 'tidak_ada'");
        }

        $riwayatCols = array_flip($db->query("SHOW COLUMNS FROM riwayat_barter")->fetchAll(PDO::FETCH_COLUMN));
        $riwayatAlters = [
            'id_produk_ditawarkan' => "ALTER TABLE riwayat_barter ADD COLUMN id_produk_ditawarkan INT DEFAULT NULL AFTER id_barter",
            'penanggung_dana'      => "ALTER TABLE riwayat_barter ADD COLUMN penanggung_dana ENUM('tidak_ada', 'pembeli', 'penjual') NOT NULL DEFAULT 'tidak_ada' AFTER pengirim_tawaran",
            'catatan'              => "ALTER TABLE riwayat_barter ADD COLUMN catatan VARCHAR(300) DEFAULT NULL AFTER tambah_dana",
        ];
        $riwayatMigrated = false;
        foreach ($riwayatAlters as $col => $sql) {
            if (!isset($riwayatCols[$col])) {
                $db->exec($sql);
                $riwayatMigrated = true;
            }
        }
        if ($riwayatMigrated) {
            $db->exec("UPDATE riwayat_barter SET penanggung_dana = 'pembeli' WHERE tambah_dana > 0 AND penanggung_dana = 'tidak_ada'");
            $db->exec("UPDATE riwayat_barter rb INNER JOIN barter b ON b.id = rb.id_barter SET rb.id_produk_ditawarkan = b.id_produk_ditawarkan WHERE rb.id_produk_ditawarkan IS NULL");
        }

        $pesananCols = array_flip($db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN));
        if (!isset($pesananCols['id_barter'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN id_barter INT DEFAULT NULL AFTER id_pembeli");
            $db->exec("ALTER TABLE pesanan ADD INDEX idx_pesanan_barter (id_barter)");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Konversi pasangan (penanggung_dana, tambah_dana) ke garis angka NetCash dari sudut pandang Penjual:
 * +nominal = pembeli tambah uang, 0 = tukar setara, -nominal = penjual tambah uang.
 */
function barterToNetCash(string $penanggung, int $nominal): int
{
    $cleanNominal = max(0, $nominal);
    if ($cleanNominal === 0 || $penanggung === 'tidak_ada') {
        return 0;
    }
    if ($penanggung === 'pembeli') {
        return $cleanNominal;
    }
    if ($penanggung === 'penjual') {
        return -$cleanNominal;
    }
    return 0;
}

/**
 * Konversi nilai NetCash kembali menjadi pasangan ['penanggung_dana' => ..., 'tambah_dana' => ...].
 */
function netCashToBarter(int $netCash): array
{
    if ($netCash > 0) {
        return ['penanggung_dana' => 'pembeli', 'tambah_dana' => $netCash];
    }
    if ($netCash < 0) {
        return ['penanggung_dana' => 'penjual', 'tambah_dana' => abs($netCash)];
    }
    return ['penanggung_dana' => 'tidak_ada', 'tambah_dana' => 0];
}

/**
 * Validasi input penyesuaian nilai barter (wajib kelipatan Rp 1.000 bila ada tambahan uang).
 */
function validasiInputPenyesuaianBarter(string $penanggung, int $nominal): array
{
    $step = 1000;
    $maxCap = 2000000000;
    if (!in_array($penanggung, ['tidak_ada', 'pembeli', 'penjual'], true)) {
        return [
            'ok'      => false,
            'message' => 'Opsi penyesuaian nilai barter tidak valid.',
        ];
    }

    if ($penanggung === 'tidak_ada') {
        return [
            'ok'              => true,
            'penanggung_dana' => 'tidak_ada',
            'tambah_dana'     => 0,
            'net_cash'        => 0,
        ];
    }

    if ($nominal < $step || $nominal > $maxCap) {
        return [
            'ok'      => false,
            'message' => 'Nominal tambahan uang minimal Rp 1.000. Jika tanpa tambahan uang, pilih Tukar Setara.',
        ];
    }

    if ($nominal % $step !== 0) {
        $rounded = max($step, (int)(round($nominal / $step) * $step));
        return [
            'ok'        => false,
            'suggested' => $rounded,
            'message'   => 'Nominal tambahan uang wajib kelipatan Rp 1.000 (tanpa angka perak), misalnya ' . formatRupiah($rounded) . '.',
        ];
    }

    return [
        'ok'              => true,
        'penanggung_dana' => $penanggung,
        'tambah_dana'     => $nominal,
        'net_cash'        => barterToNetCash($penanggung, $nominal),
    ];
}

/**
 * Menghasilkan teks badge subjek penyesuaian barter yang eksplisit sesuai peran pembaca ('pembeli', 'penjual', 'publik').
 */
function formatBadgePenyesuaianBarter(string $penanggung, int $nominal, string $viewerRole = 'pembeli'): array
{
    $cleanNominal = max(0, $nominal);
    if ($cleanNominal === 0 || $penanggung === 'tidak_ada') {
        return [
            'penanggung_dana' => 'tidak_ada',
            'tambah_dana'     => 0,
            'net_cash'        => 0,
            'label'           => 'Tukar Setara (Rp 0)',
            'short_label'     => 'Tukar Setara',
            'detail'          => 'Tukar barang 1:1 tanpa tambahan dana tunai',
            'badge_class'     => 'bg-gray-100 text-gray-800 border border-gray-300',
            'icon'            => 'ph-scales',
        ];
    }

    $rp = formatRupiah($cleanNominal);
    if ($penanggung === 'pembeli') {
        if ($viewerRole === 'pembeli') {
            return [
                'penanggung_dana' => 'pembeli',
                'tambah_dana'     => $cleanNominal,
                'net_cash'        => $cleanNominal,
                'label'           => 'Kamu Tambah ' . $rp,
                'short_label'     => 'Kamu +' . $rp,
                'detail'          => 'Kamu menambah dana tunai ke penjual melalui Rekber',
                'badge_class'     => 'bg-[#FFF8E1] text-[#92400E] border border-amber-300',
                'icon'            => 'ph-arrow-up-right',
            ];
        }
        if ($viewerRole === 'penjual') {
            return [
                'penanggung_dana' => 'pembeli',
                'tambah_dana'     => $cleanNominal,
                'net_cash'        => $cleanNominal,
                'label'           => 'Pembeli Tambah ' . $rp,
                'short_label'     => 'Pembeli +' . $rp,
                'detail'          => 'Pembeli menawarkan tambahan dana tunai untukmu',
                'badge_class'     => 'bg-emerald-50 text-emerald-800 border border-emerald-300',
                'icon'            => 'ph-hand-coins',
            ];
        }
        return [
            'penanggung_dana' => 'pembeli',
            'tambah_dana'     => $cleanNominal,
            'net_cash'        => $cleanNominal,
            'label'           => 'Pembeli Tambah ' . $rp,
            'short_label'     => 'Pembeli +' . $rp,
            'detail'          => 'Pembeli menambah dana tunai ke penjual',
            'badge_class'     => 'bg-[#FFF8E1] text-[#92400E] border border-amber-300',
            'icon'            => 'ph-arrows-left-right',
        ];
    }

    // penanggung === 'penjual'
    if ($viewerRole === 'pembeli') {
        return [
            'penanggung_dana' => 'penjual',
            'tambah_dana'     => $cleanNominal,
            'net_cash'        => -$cleanNominal,
            'label'           => 'Penjual Tambah ' . $rp,
            'short_label'     => 'Penjual +' . $rp,
            'detail'          => 'Kamu meminta penjual menambah dana tunai melalui Rekber',
            'badge_class'     => 'bg-emerald-50 text-emerald-800 border border-emerald-300',
            'icon'            => 'ph-hand-coins',
        ];
    }
    if ($viewerRole === 'penjual') {
        return [
            'penanggung_dana' => 'penjual',
            'tambah_dana'     => $cleanNominal,
            'net_cash'        => -$cleanNominal,
            'label'           => 'Kamu Tambah ' . $rp,
            'short_label'     => 'Kamu +' . $rp,
            'detail'          => 'Pembeli meminta kamu menambah dana tunai melalui Rekber',
            'badge_class'     => 'bg-[#FFF8E1] text-[#92400E] border border-amber-300',
            'icon'            => 'ph-arrow-up-right',
        ];
    }

    return [
        'penanggung_dana' => 'penjual',
        'tambah_dana'     => $cleanNominal,
        'net_cash'        => -$cleanNominal,
        'label'           => 'Penjual Tambah ' . $rp,
        'short_label'     => 'Penjual +' . $rp,
        'detail'          => 'Penjual menambah dana tunai ke pembeli',
        'badge_class'     => 'bg-[#FFF8E1] text-[#92400E] border border-amber-300',
        'icon'            => 'ph-arrows-left-right',
    ];
}

/**
 * Mengekstrak tawaran terakhir pembeli & penjual pada epoch produk tukaran aktif saat ini
 * (berhenti saat riwayat terdahulu menggunakan id_produk_ditawarkan yang berbeda).
 * Parameter $riwayatDesc harus terurut terbaru lebih dulu (waktu DESC, id DESC).
 */
function ekstrakEpochRiwayatBarter(array $riwayatDesc, int $currentOfferedId): array
{
    $latestOverall = null;
    $lastBuyer     = null;
    $lastSeller    = null;

    foreach ($riwayatDesc as $idx => $rw) {
        $penanggung = (string)($rw['penanggung_dana'] ?? ((int)($rw['tambah_dana'] ?? 0) > 0 ? 'pembeli' : 'tidak_ada'));
        $nominal    = max(0, (int)($rw['tambah_dana'] ?? 0));
        $netCash    = barterToNetCash($penanggung, $nominal);
        $prodId     = isset($rw['id_produk_ditawarkan']) && (int)$rw['id_produk_ditawarkan'] > 0
            ? (int)$rw['id_produk_ditawarkan']
            : $currentOfferedId;

        $normalized = [
            'id'                   => (int)($rw['id'] ?? 0),
            'id_produk_ditawarkan' => $prodId,
            'pengirim_tawaran'     => (string)($rw['pengirim_tawaran'] ?? 'pembeli'),
            'penanggung_dana'      => $nominal === 0 ? 'tidak_ada' : $penanggung,
            'tambah_dana'          => $nominal,
            'net_cash'             => $netCash,
            'catatan'              => trim((string)($rw['catatan'] ?? '')),
            'waktu'                => (string)($rw['waktu'] ?? ''),
        ];

        if ($idx === 0) {
            $latestOverall = $normalized;
        }

        if ($prodId !== $currentOfferedId) {
            break;
        }

        if ($normalized['pengirim_tawaran'] === 'pembeli' && $lastBuyer === null) {
            $lastBuyer = $normalized;
        } elseif ($normalized['pengirim_tawaran'] === 'penjual' && $lastSeller === null) {
            $lastSeller = $normalized;
        }
    }

    return [
        'latest'      => $latestOverall,
        'last_buyer'  => $lastBuyer,
        'last_seller' => $lastSeller,
    ];
}

/**
 * Menghitung koridor mengerucut counter-offer barter berbasis NetCash (kelipatan Rp 1.000).
 * Jika pembeli mengganti produk tukaran ($isSameOfferedProduct = false), koridor di-reset penuh.
 */
function hitungAturanCounterBarter(
    ?int $lastBuyerNet,
    ?int $lastSellerNet,
    string $role = 'pembeli',
    bool $isSameOfferedProduct = true
): array {
    $step   = 1000;
    $absCap = 2000000000;

    if ($role === 'pembeli' && !$isSameOfferedProduct) {
        return [
            'role'              => $role,
            'step'              => $step,
            'is_corridor_reset' => true,
            'last_buyer_net'    => $lastBuyerNet,
            'last_seller_net'   => $lastSellerNet,
            'min_net_allowed'   => -$absCap,
            'max_net_allowed'   => $absCap,
            'can_counter'       => true,
            'suggested_net'     => 0,
            'min_label'         => 'Penjual Tambah ' . formatRupiah($absCap),
            'max_label'         => 'Pembeli Tambah ' . formatRupiah($absCap),
        ];
    }

    $minNet = ($lastBuyerNet !== null)
        ? (int)(ceil(($lastBuyerNet + 1) / $step) * $step)
        : -$absCap;
    if ($lastBuyerNet !== null && $minNet <= $lastBuyerNet) {
        $minNet = $lastBuyerNet + $step;
    }

    $maxNet = ($lastSellerNet !== null)
        ? (int)(floor(($lastSellerNet - 1) / $step) * $step)
        : $absCap;
    if ($lastSellerNet !== null && $maxNet >= $lastSellerNet) {
        $maxNet = $lastSellerNet - $step;
    }

    $minNet = max(-$absCap, $minNet);
    $maxNet = min($absCap, $maxNet);

    $canCounter = $minNet <= $maxNet;
    if ($canCounter) {
        if ($lastBuyerNet !== null && $lastSellerNet !== null) {
            $suggestedNet = (int)(round((($minNet + $maxNet) / 2) / $step) * $step);
        } elseif ($lastBuyerNet !== null) {
            $suggestedNet = $minNet;
        } else {
            $suggestedNet = 0;
        }
        $suggestedNet = min($maxNet, max($minNet, $suggestedNet));
    } else {
        $suggestedNet = $minNet;
    }

    $minBarter = netCashToBarter($minNet);
    $maxBarter = netCashToBarter($maxNet);
    $viewer    = $role === 'penjual' ? 'penjual' : 'pembeli';

    return [
        'role'              => $role,
        'step'              => $step,
        'is_corridor_reset' => false,
        'last_buyer_net'    => $lastBuyerNet,
        'last_seller_net'   => $lastSellerNet,
        'min_net_allowed'   => $minNet,
        'max_net_allowed'   => $maxNet,
        'can_counter'       => $canCounter,
        'suggested_net'     => $suggestedNet,
        'min_label'         => formatBadgePenyesuaianBarter($minBarter['penanggung_dana'], $minBarter['tambah_dana'], $viewer)['label'],
        'max_label'         => formatBadgePenyesuaianBarter($maxBarter['penanggung_dana'], $maxBarter['tambah_dana'], $viewer)['label'],
    ];
}

/**
 * Mengambil status pembayaran Dual-Checkout kedua belah pihak untuk satu id_barter.
 */
function ambilStatusCheckoutBarter(PDO $db, int $barterId, int $buyerId, int $sellerId): array
{
    ensureBarterSchemaColumns($db);

    $result = [
        'buyer_order'  => null,
        'seller_order' => null,
        'buyer_paid'   => false,
        'seller_paid'  => false,
        'both_paid'    => false,
        'paid_count'   => 0,
    ];

    if ($barterId <= 0) {
        return $result;
    }

    $stmt = $db->prepare("
        SELECT id, id_pembeli, status_pesanan, total_harga, created_at
        FROM pesanan
        WHERE id_barter = ?
          AND status_pesanan <> 'dibatalkan'
        ORDER BY id ASC
    ");
    $stmt->execute([$barterId]);
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        $uid = (int)$row['id_pembeli'];
        if ($uid === $buyerId && $result['buyer_order'] === null) {
            $result['buyer_order'] = $row;
            $result['buyer_paid']  = in_array((string)$row['status_pesanan'], ['dibayar', 'dikirim', 'selesai'], true);
        } elseif ($uid === $sellerId && $result['seller_order'] === null) {
            $result['seller_order'] = $row;
            $result['seller_paid']  = in_array((string)$row['status_pesanan'], ['dibayar', 'dikirim', 'selesai'], true);
        }
    }

    $result['paid_count'] = ($result['buyer_paid'] ? 1 : 0) + ($result['seller_paid'] ? 1 : 0);
    $result['both_paid']  = $result['buyer_paid'] && $result['seller_paid'];

    return $result;
}

/**
 * Mengecek apakah pesanan hasil_barter masih harus ditahan pengirimannya
 * karena lawan barter belum menyelesaikan pembayaran Dual-Checkout.
 */
function apakahPengirimanBarterTerkunci(PDO $db, ?int $barterId): array
{
    if ($barterId === null || $barterId <= 0) {
        return ['locked' => false, 'paid_sides' => 2, 'sisa_detik' => 0];
    }

    ensureBarterSchemaColumns($db);

    $stmt = $db->prepare("
        SELECT b.status,
               TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_detik,
               (
                   SELECT COUNT(DISTINCT ps.id_pembeli)
                   FROM pesanan ps
                   WHERE ps.id_barter = b.id
                     AND ps.status_pesanan <> 'dibatalkan'
               ) AS paid_sides
        FROM barter b
        WHERE b.id = ?
        LIMIT 1
    ");
    $stmt->execute([$barterId]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['locked' => false, 'paid_sides' => 2, 'sisa_detik' => 0];
    }

    $paidSides = (int)($row['paid_sides'] ?? 0);
    $sisaDetik = max(0, (int)($row['sisa_detik'] ?? 0));
    $locked    = ((string)$row['status'] === 'diterima') && ($paidSides < 2);

    return [
        'locked'     => $locked,
        'paid_sides' => $paidSides,
        'sisa_detik' => $sisaDetik,
    ];
}

/**
 * Sinkronisasi kedaluwarsa barter:
 * 1) Sesi tawar-menawar ('pending' / 'counter_offer') lewat 30 menit -> 'expired'.
 * 2) Sesi kesepakatan ('diterima') lewat 1 jam dengan jumlah checkout aktif < 2 ->
 *    batalkan pesanan sepihak, pulihkan stok kedua produk bila stok_ditahan = 1, dan ubah barter -> 'expired'.
 */
function sinkronkanKadaluarsaBarter(PDO $db, ?int $onlyBarterId = null): void
{
    ensureBarterSchemaColumns($db);

    try {
        if ($onlyBarterId !== null && $onlyBarterId > 0) {
            $stmtExpActive = $db->prepare("
                UPDATE barter
                SET status = 'expired'
                WHERE id = ?
                  AND status IN ('pending', 'counter_offer')
                  AND batas_waktu <= NOW()
            ");
            $stmtExpActive->execute([$onlyBarterId]);
        } else {
            $db->exec("
                UPDATE barter
                SET status = 'expired'
                WHERE status IN ('pending', 'counter_offer')
                  AND batas_waktu <= NOW()
            ");
        }

        $sqlCandidates = "
            SELECT b.id
            FROM barter b
            WHERE b.status = 'diterima'
              AND b.batas_waktu <= NOW()
              AND (
                  SELECT COUNT(DISTINCT ps.id_pembeli)
                  FROM pesanan ps
                  WHERE ps.id_barter = b.id
                    AND ps.status_pesanan <> 'dibatalkan'
              ) < 2
        ";
        $params = [];
        if ($onlyBarterId !== null && $onlyBarterId > 0) {
            $sqlCandidates .= " AND b.id = ?";
            $params[] = $onlyBarterId;
        }

        $stmtCand = $db->prepare($sqlCandidates);
        $stmtCand->execute($params);
        $expiredDealIds = $stmtCand->fetchAll(PDO::FETCH_COLUMN);

        if (empty($expiredDealIds)) {
            return;
        }

        $stmtRestoreProd = $db->prepare("
            UPDATE produk
            SET stok = stok + ?,
                status_produk = CASE WHEN status_produk = 'habis' THEN 'tersedia' ELSE status_produk END
            WHERE id = ?
        ");
        $stmtCancelOrders = $db->prepare("
            UPDATE pesanan
            SET status_pesanan = 'dibatalkan'
            WHERE id_barter = ?
              AND status_pesanan IN ('menunggu_pembayaran', 'dibayar')
        ");
        $stmtExpireBarter = $db->prepare("
            UPDATE barter
            SET status = 'expired', stok_ditahan = 0
            WHERE id = ?
        ");

        foreach ($expiredDealIds as $bidRaw) {
            $bid = (int)$bidRaw;
            $ownTx = !$db->inTransaction();
            if ($ownTx) {
                $db->beginTransaction();
            }

            try {
                $stmtLock = $db->prepare("
                    SELECT b.id, b.id_produk_diincar, b.id_produk_ditawarkan, b.kuantitas_diincar,
                           b.stok_ditahan, b.status,
                           TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_detik,
                           (
                               SELECT COUNT(DISTINCT ps.id_pembeli)
                               FROM pesanan ps
                               WHERE ps.id_barter = b.id
                                 AND ps.status_pesanan <> 'dibatalkan'
                           ) AS paid_sides
                    FROM barter b
                    WHERE b.id = ?
                    FOR UPDATE
                ");
                $stmtLock->execute([$bid]);
                $locked = $stmtLock->fetch();

                if (
                    $locked
                    && (string)$locked['status'] === 'diterima'
                    && (int)$locked['sisa_detik'] <= 0
                    && (int)$locked['paid_sides'] < 2
                ) {
                    $stmtCancelOrders->execute([$bid]);

                    if ((int)$locked['stok_ditahan'] === 1) {
                        $qtyInc = max(1, (int)$locked['kuantitas_diincar']);
                        $stmtRestoreProd->execute([$qtyInc, (int)$locked['id_produk_diincar']]);
                        $stmtRestoreProd->execute([1, (int)$locked['id_produk_ditawarkan']]);
                    }

                    $stmtExpireBarter->execute([$bid]);
                }

                if ($ownTx) {
                    $db->commit();
                }
            } catch (Throwable $innerErr) {
                if ($ownTx && $db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }
    } catch (PDOException $e) {
        // Abaikan kegagalan sinkronisasi latar agar halaman tetap dapat dirender
    }
}

/**
 * Menyetujui kesepakatan barter secara atomik (dipakai bersama oleh status_barter.php & pengajuan_barter.php):
 * mengunci stok kedua produk (stok_ditahan = 1), menjalankan BR-03 pada tawaran kompetitor,
 * dan mengaktifkan jendela Dual-Checkout 1 jam.
 */
function terimaKesepakatanBarterAtomik(PDO $db, int $barterId, int $actorUserId, string $actorRole): array
{
    ensureBarterSchemaColumns($db);

    if (!in_array($actorRole, ['pembeli', 'penjual'], true)) {
        throw new RuntimeException('Peran persetujuan barter tidak valid.');
    }

    $ownTx = !$db->inTransaction();
    if ($ownTx) {
        $db->beginTransaction();
    }

    try {
        $stmtBarter = $db->prepare("
            SELECT b.*,
                   TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_batas_detik,
                   p_inc.id_penjual AS penjual_diincar,
                   p_inc.nama_produk AS nama_diincar,
                   p_taw.id_penjual AS pemilik_tawar,
                   p_taw.nama_produk AS nama_ditawarkan
            FROM barter b
            INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            INNER JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
            WHERE b.id = ?
            FOR UPDATE
        ");
        $stmtBarter->execute([$barterId]);
        $barterRow = $stmtBarter->fetch();

        if (!$barterRow) {
            throw new RuntimeException('Data pengajuan barter tidak ditemukan.');
        }

        $buyerId  = (int)$barterRow['id_pembeli'];
        $sellerId = (int)$barterRow['penjual_diincar'];
        $status   = (string)$barterRow['status'];

        if ($buyerId === $sellerId) {
            throw new RuntimeException('Transaksi barter dengan produk milik sendiri tidak diizinkan (BR-01).');
        }

        if ($actorRole === 'pembeli') {
            if ($actorUserId !== $buyerId) {
                throw new RuntimeException('Kamu tidak berhak menyetujui sesi barter ini.');
            }
            if ($status !== 'counter_offer') {
                throw new RuntimeException('Penawaran barter hanya dapat diterima saat status Penawaran Balik.');
            }
        } else {
            if ($actorUserId !== $sellerId) {
                throw new RuntimeException('Pengajuan barter ini bukan milik tokomu.');
            }
            if ($status !== 'pending') {
                throw new RuntimeException('Pengajuan barter hanya dapat disetujui saat giliran penjual merespons.');
            }
        }

        if ((int)$barterRow['sisa_batas_detik'] <= 0) {
            $stmtExp = $db->prepare("UPDATE barter SET status = 'expired' WHERE id = ?");
            $stmtExp->execute([$barterId]);
            if ($ownTx) {
                $db->commit();
            }
            throw new RuntimeException('Batas waktu respons 30 menit pada sesi barter ini telah habis.');
        }

        $incId  = (int)$barterRow['id_produk_diincar'];
        $tawId  = (int)$barterRow['id_produk_ditawarkan'];
        $qtyInc = max(1, (int)$barterRow['kuantitas_diincar']);

        // Kunci kedua baris produk dengan urutan ID menaik untuk mencegah deadlock
        $firstLockId  = min($incId, $tawId);
        $secondLockId = max($incId, $tawId);
        $stmtProdLock = $db->prepare("
            SELECT id, id_penjual, nama_produk, stok, status_produk, bisa_barter
            FROM produk
            WHERE id IN (?, ?)
            ORDER BY id ASC
            FOR UPDATE
        ");
        $stmtProdLock->execute([$firstLockId, $secondLockId]);
        $lockedProds = [];
        foreach ($stmtProdLock->fetchAll() as $pr) {
            $lockedProds[(int)$pr['id']] = $pr;
        }

        $prodInc = $lockedProds[$incId] ?? null;
        $prodTaw = $lockedProds[$tawId] ?? null;

        if (!$prodInc || (string)$prodInc['status_produk'] !== 'tersedia' || (int)$prodInc['stok'] < $qtyInc) {
            throw new RuntimeException('Stok produk yang diincar sudah tidak mencukupi atau tidak tersedia.');
        }
        if (!$prodTaw || (int)$prodTaw['id_penjual'] !== $buyerId || (string)$prodTaw['status_produk'] !== 'tersedia' || (int)$prodTaw['stok'] < 1) {
            throw new RuntimeException('Barang tukaran dari katalog pembeli sudah tidak tersedia atau stok habis.');
        }

        // Ambil tawaran terakhir pihak lawan yang disetujui
        $opponentSender = $actorRole === 'pembeli' ? 'penjual' : 'pembeli';
        $stmtOffer = $db->prepare("
            SELECT penanggung_dana, tambah_dana
            FROM riwayat_barter
            WHERE id_barter = ? AND pengirim_tawaran = ?
            ORDER BY waktu DESC, id DESC
            LIMIT 1
        ");
        $stmtOffer->execute([$barterId, $opponentSender]);
        $offerRow = $stmtOffer->fetch();

        if (!$offerRow) {
            $stmtAny = $db->prepare("
                SELECT penanggung_dana, tambah_dana
                FROM riwayat_barter
                WHERE id_barter = ?
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtAny->execute([$barterId]);
            $offerRow = $stmtAny->fetch();
        }

        $dealNominal    = max(0, (int)($offerRow['tambah_dana'] ?? 0));
        $rawPenanggung  = (string)($offerRow['penanggung_dana'] ?? ($dealNominal > 0 ? 'pembeli' : 'tidak_ada'));
        $dealPenanggung = ($dealNominal > 0 && in_array($rawPenanggung, ['pembeli', 'penjual'], true))
            ? $rawPenanggung
            : 'tidak_ada';
        if ($dealPenanggung === 'tidak_ada') {
            $dealNominal = 0;
        }

        // BR-02: Potong/tahan stok kedua produk saat kesepakatan tercapai
        $stmtDecStok = $db->prepare("
            UPDATE produk
            SET stok = stok - ?,
                status_produk = CASE WHEN stok - ? <= 0 THEN 'habis' ELSE status_produk END
            WHERE id = ?
        ");
        $stmtDecStok->execute([$qtyInc, $qtyInc, $incId]);
        $stmtDecStok->execute([1, 1, $tawId]);

        $remStokInc = max(0, (int)$prodInc['stok'] - $qtyInc);
        $remStokTaw = max(0, (int)$prodTaw['stok'] - 1);

        // BR-03: Tutup otomatis penawaran nego & barter aktif lain yang kuantitasnya melebihi sisa stok
        $stmtFailNego = $db->prepare("
            UPDATE negosiasi
            SET status = 'gagal'
            WHERE id_produk = ?
              AND status IN ('pending', 'counter_offer')
              AND (? <= 0 OR kuantitas > ?)
        ");
        $stmtFailBarterInc = $db->prepare("
            UPDATE barter
            SET status = 'gagal'
            WHERE id <> ?
              AND id_produk_diincar = ?
              AND status IN ('pending', 'counter_offer')
              AND (? <= 0 OR kuantitas_diincar > ?)
        ");
        $stmtFailBarterTaw = $db->prepare("
            UPDATE barter
            SET status = 'gagal'
            WHERE id <> ?
              AND id_produk_ditawarkan = ?
              AND status IN ('pending', 'counter_offer')
              AND ? <= 0
        ");

        foreach ([$incId => $remStokInc, $tawId => $remStokTaw] as $pid => $rem) {
            $stmtFailNego->execute([$pid, $rem, $rem]);
            $stmtFailBarterInc->execute([$barterId, $pid, $rem, $rem]);
            $stmtFailBarterTaw->execute([$barterId, $pid, $rem]);
        }

        // Set status diterima + batas waktu Dual-Checkout 1 jam
        $stmtAccept = $db->prepare("
            UPDATE barter
            SET status = 'diterima',
                penanggung_dana_deal = ?,
                tambah_dana_deal = ?,
                stok_ditahan = 1,
                batas_waktu = DATE_ADD(NOW(), INTERVAL 1 HOUR)
            WHERE id = ?
        ");
        $stmtAccept->execute([$dealPenanggung, $dealNominal, $barterId]);

        if ($ownTx) {
            $db->commit();
        }

        return [
            'barter_id'            => $barterId,
            'penanggung_dana_deal' => $dealPenanggung,
            'tambah_dana_deal'     => $dealNominal,
            'nama_diincar'         => (string)$barterRow['nama_diincar'],
            'nama_ditawarkan'      => (string)$barterRow['nama_ditawarkan'],
        ];
    } catch (Throwable $e) {
        if ($ownTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Memvalidasi dan mengembalikan path relatif foto profil yang valid di `uploads/profil/`,
 * atau null jika kosong / tidak ditemukan di disk.
 */
function resolveFotoProfil(?string $path): ?string
{
    $raw = str_replace('\\', '/', trim((string)$path));
    if ($raw === '' || !str_starts_with($raw, 'uploads/profil/') || str_contains($raw, '..')) {
        return null;
    }

    $filename = basename($raw);
    if ($filename === '' || $filename === '.' || $filename === '..') {
        return null;
    }

    $relPath = 'uploads/profil/' . $filename;
    $absPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profil' . DIRECTORY_SEPARATOR . $filename;

    return is_file($absPath) ? $relPath : null;
}

/**
 * Menghapus file foto profil lama dari `uploads/profil/` secara aman.
 */
function hapusFileFotoProfil(?string $path): void
{
    $resolved = resolveFotoProfil($path);
    if ($resolved === null) {
        return;
    }

    $filename = basename($resolved);
    $absPath  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profil' . DIRECTORY_SEPARATOR . $filename;
    if (is_file($absPath)) {
        @unlink($absPath);
    }
}

/**
 * Memproses unggah foto profil pengguna dengan validasi ukuran (maks. 1 MB),
 * MIME asli (finfo + getimagesize), dan pembersihan file lama.
 *
 * @return array{ok: bool, path: ?string, message: string}
 */
function prosesUploadFotoProfil(array $file, int $userId, ?string $oldPath = null): array
{
    $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'path' => null, 'message' => 'Ukuran foto profil maksimal 1 MB.'];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'path' => null, 'message' => 'Gagal mengunggah foto profil. Silakan coba lagi.'];
    }

    $maxBytes = 1048576; // 1 MB
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return ['ok' => false, 'path' => null, 'message' => 'Ukuran foto profil maksimal 1 MB.'];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['ok' => false, 'path' => null, 'message' => 'Berkas unggahan tidak valid.'];
    }

    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detected = finfo_file($finfo, $tmpName);
            finfo_close($finfo);
            if (is_string($detected)) {
                $mime = $detected;
            }
        }
    }

    $imgInfo = @getimagesize($tmpName);
    if ($imgInfo === false) {
        return ['ok' => false, 'path' => null, 'message' => 'File yang dipilih bukan gambar yang valid.'];
    }
    if ($mime === '' && !empty($imgInfo['mime'])) {
        $mime = (string)$imgInfo['mime'];
    }

    $allowedMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
    ];
    if (!isset($allowedMap[$mime])) {
        return ['ok' => false, 'path' => null, 'message' => 'Format foto harus .JPG, .JPEG, atau .PNG.'];
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profil';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        return ['ok' => false, 'path' => null, 'message' => 'Direktori penyimpanan foto profil tidak dapat dibuat.'];
    }

    $ext      = $allowedMap[$mime];
    $randHex  = bin2hex(random_bytes(4));
    $filename = sprintf('avatar_%d_%d_%s.%s', $userId, time(), $randHex, $ext);
    $destAbs  = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    $destRel  = 'uploads/profil/' . $filename;

    if (!@move_uploaded_file($tmpName, $destAbs)) {
        return ['ok' => false, 'path' => null, 'message' => 'Gagal menyimpan file foto profil ke server.'];
    }

    if ($oldPath !== null && $oldPath !== $destRel) {
        hapusFileFotoProfil($oldPath);
    }

    return ['ok' => true, 'path' => $destRel, 'message' => ''];
}
