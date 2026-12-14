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

if (!defined('BARTER_MAX_ITEMS_PER_SIDE')) {
    define('BARTER_MAX_ITEMS_PER_SIDE', 3);
}

/**
 * Migrasi idempoten skema Barter Dua Arah, M-to-N Bundle, & Dual-Checkout agar database lokal tim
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

        // Tabel bundle multi-item M-to-N per sisi (diincar = milik penjual, ditawarkan = milik pembeli)
        $db->exec("
            CREATE TABLE IF NOT EXISTS `barter_item` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `id_barter` INT NOT NULL,
                `sisi` ENUM('diincar', 'ditawarkan') NOT NULL,
                `id_produk` INT NOT NULL,
                `kuantitas` INT NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_barter_item_sisi_produk` (`id_barter`, `sisi`, `id_produk`),
                KEY `idx_barter_item_barter_sisi` (`id_barter`, `sisi`),
                KEY `idx_barter_item_produk` (`id_produk`),
                CONSTRAINT `fk_barter_item_barter` FOREIGN KEY (`id_barter`) REFERENCES `barter` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk_barter_item_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        ");

        // Backfill barter lama yang belum memiliki entri di barter_item
        $db->exec("
            INSERT IGNORE INTO barter_item (id_barter, sisi, id_produk, kuantitas)
            SELECT b.id, 'diincar', b.id_produk_diincar, GREATEST(1, COALESCE(b.kuantitas_diincar, 1))
            FROM barter b
            WHERE NOT EXISTS (
                SELECT 1 FROM barter_item bi WHERE bi.id_barter = b.id AND bi.sisi = 'diincar'
            )
        ");
        $db->exec("
            INSERT IGNORE INTO barter_item (id_barter, sisi, id_produk, kuantitas)
            SELECT b.id, 'ditawarkan', b.id_produk_ditawarkan, 1
            FROM barter b
            WHERE NOT EXISTS (
                SELECT 1 FROM barter_item bi WHERE bi.id_barter = b.id AND bi.sisi = 'ditawarkan'
            )
        ");

        $riwayatCols = array_flip($db->query("SHOW COLUMNS FROM riwayat_barter")->fetchAll(PDO::FETCH_COLUMN));
        $riwayatAlters = [
            'id_produk_ditawarkan' => "ALTER TABLE riwayat_barter ADD COLUMN id_produk_ditawarkan INT DEFAULT NULL AFTER id_barter",
            'snapshot_items'       => "ALTER TABLE riwayat_barter ADD COLUMN snapshot_items TEXT DEFAULT NULL AFTER id_produk_ditawarkan",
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
 * Normalisasi input bundle barter (array of ['id_produk','kuantitas'|'qty'] atau JSON string)
 * dengan batas maksimal produk berbeda per sisi (default 3).
 */
function normalisasiInputBundleBarter($rawInput, int $maxDistinct = BARTER_MAX_ITEMS_PER_SIDE): array
{
    if (is_string($rawInput)) {
        $decoded = json_decode($rawInput, true);
        $rawInput = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($rawInput)) {
        $rawInput = [];
    }

    $normalizedMap = [];
    foreach ($rawInput as $key => $entry) {
        $pid = 0;
        $qty = 1;
        if (is_array($entry)) {
            $pid = (int)($entry['id_produk'] ?? $entry['id'] ?? 0);
            $qty = (int)($entry['kuantitas'] ?? $entry['qty'] ?? 1);
        } elseif (is_numeric($key) && is_numeric($entry)) {
            $pid = (int)$key;
            $qty = (int)$entry;
        }
        if ($pid <= 0 || $qty <= 0) {
            continue;
        }
        $normalizedMap[$pid] = $qty;
    }

    if (empty($normalizedMap)) {
        return [
            'ok'      => false,
            'items'   => [],
            'message' => 'Pilih minimal 1 barang dengan jumlah minimal 1 unit.',
        ];
    }

    if (count($normalizedMap) > $maxDistinct) {
        return [
            'ok'      => false,
            'items'   => [],
            'message' => 'Maksimal ' . $maxDistinct . ' produk berbeda dalam satu bundle barter.',
        ];
    }

    $items = [];
    foreach ($normalizedMap as $pid => $qty) {
        $items[] = [
            'id_produk' => (int)$pid,
            'kuantitas' => (int)$qty,
        ];
    }

    return [
        'ok'      => true,
        'items'   => $items,
        'message' => '',
    ];
}

/**
 * Menghasilkan fingerprint deterministik dari komposisi bundle kedua sisi (diincar & ditawarkan)
 * untuk mendeteksi perubahan item/qty pada epoch riwayat dan aturan NetCash.
 */
function hitungFingerprintBundleBarter(array $diincarItems, array $ditawarkanItems): string
{
    $formatSide = static function (array $list): string {
        $pairs = [];
        foreach ($list as $it) {
            $pid = (int)($it['id_produk'] ?? $it['id'] ?? 0);
            $qty = max(1, (int)($it['kuantitas'] ?? $it['qty'] ?? 1));
            if ($pid > 0) {
                $pairs[$pid] = $qty;
            }
        }
        ksort($pairs, SORT_NUMERIC);
        $parts = [];
        foreach ($pairs as $pid => $qty) {
            $parts[] = $pid . ':' . $qty;
        }
        return implode(',', $parts);
    };

    return 'IN:' . $formatSide($diincarItems) . '|OUT:' . $formatSide($ditawarkanItems);
}

/**
 * Mengambil seluruh baris `barter_item` (kedua sisi) secara batch untuk daftar id_barter.
 */
function ambilItemBarterBatch(PDO $db, array $barterIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $barterIds), static fn(int $id): bool => $id > 0)));
    if (empty($ids)) {
        return [];
    }

    $result = [];
    foreach ($ids as $bid) {
        $result[$bid] = [
            'diincar'          => [],
            'ditawarkan'       => [],
            'total_diincar'    => 0,
            'total_ditawarkan' => 0,
            'qty_diincar'      => 0,
            'qty_ditawarkan'   => 0,
            'fingerprint'      => 'IN:|OUT:',
        ];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("
        SELECT bi.id AS item_row_id,
               bi.id_barter,
               bi.sisi,
               bi.id_produk,
               bi.kuantitas,
               p.id_penjual,
               p.nama_produk,
               p.harga,
               p.stok,
               p.kondisi,
               p.status_produk,
               p.bisa_barter,
               COALESCE(NULLIF(p.foto, ''), (
                   SELECT pf.path_foto
                   FROM produk_foto pf
                   WHERE pf.id_produk = p.id
                   ORDER BY pf.urutan ASC, pf.id ASC
                   LIMIT 1
               )) AS foto_utama,
               k.nama_kategori
        FROM barter_item bi
        INNER JOIN produk p ON p.id = bi.id_produk
        INNER JOIN kategori k ON k.id = p.id_kategori
        WHERE bi.id_barter IN ($placeholders)
        ORDER BY bi.id ASC
    ");
    $stmt->execute($ids);

    foreach ($stmt->fetchAll() as $row) {
        $bid  = (int)$row['id_barter'];
        $sisi = (string)$row['sisi'] === 'diincar' ? 'diincar' : 'ditawarkan';
        $qty  = max(1, (int)$row['kuantitas']);
        $hrg  = (int)$row['harga'];
        $sub  = $hrg * $qty;

        $entry = [
            'id_produk'     => (int)$row['id_produk'],
            'kuantitas'     => $qty,
            'id_penjual'    => (int)$row['id_penjual'],
            'nama_produk'   => (string)$row['nama_produk'],
            'harga'         => $hrg,
            'subtotal'      => $sub,
            'stok'          => (int)$row['stok'],
            'kondisi'       => (string)$row['kondisi'],
            'status_produk' => (string)$row['status_produk'],
            'bisa_barter'   => (int)$row['bisa_barter'],
            'nama_kategori' => (string)$row['nama_kategori'],
            'foto'          => !empty($row['foto_utama']) ? (string)$row['foto_utama'] : '',
        ];

        $result[$bid][$sisi][] = $entry;
        if ($sisi === 'diincar') {
            $result[$bid]['total_diincar'] += $sub;
            $result[$bid]['qty_diincar']   += $qty;
        } else {
            $result[$bid]['total_ditawarkan'] += $sub;
            $result[$bid]['qty_ditawarkan']   += $qty;
        }
    }

    foreach ($result as $bid => &$bundle) {
        $bundle['fingerprint'] = hitungFingerprintBundleBarter($bundle['diincar'], $bundle['ditawarkan']);
    }
    unset($bundle);

    return $result;
}

/**
 * Mengambil bundle item kedua sisi untuk satu sesi barter.
 */
function ambilItemBarterTunggal(PDO $db, int $barterId): array
{
    $batch = ambilItemBarterBatch($db, [$barterId]);
    return $batch[$barterId] ?? [
        'diincar'          => [],
        'ditawarkan'       => [],
        'total_diincar'    => 0,
        'total_ditawarkan' => 0,
        'qty_diincar'      => 0,
        'qty_ditawarkan'   => 0,
        'fingerprint'      => 'IN:|OUT:',
    ];
}

/**
 * Menyimpan/mengganti daftar item untuk satu sisi ('diincar' atau 'ditawarkan') pada `barter_item`
 * dan menyinkronkan kolom produk utama pada tabel `barter`.
 */
function simpanSisiItemBarter(PDO $db, int $barterId, string $sisi, array $items): void
{
    if (!in_array($sisi, ['diincar', 'ditawarkan'], true) || empty($items)) {
        throw new RuntimeException('Data sisi bundle barter tidak valid.');
    }

    $stmtDel = $db->prepare("DELETE FROM barter_item WHERE id_barter = ? AND sisi = ?");
    $stmtDel->execute([$barterId, $sisi]);

    $stmtIns = $db->prepare("
        INSERT INTO barter_item (id_barter, sisi, id_produk, kuantitas)
        VALUES (?, ?, ?, ?)
    ");
    foreach ($items as $it) {
        $pid = (int)($it['id_produk'] ?? $it['id'] ?? 0);
        $qty = max(1, (int)($it['kuantitas'] ?? $it['qty'] ?? 1));
        if ($pid > 0) {
            $stmtIns->execute([$barterId, $sisi, $pid, $qty]);
        }
    }

    $primaryPid = (int)($items[0]['id_produk'] ?? $items[0]['id'] ?? 0);
    $primaryQty = max(1, (int)($items[0]['kuantitas'] ?? $items[0]['qty'] ?? 1));
    if ($primaryPid > 0) {
        if ($sisi === 'diincar') {
            $stmtSync = $db->prepare("UPDATE barter SET id_produk_diincar = ?, kuantitas_diincar = ? WHERE id = ?");
            $stmtSync->execute([$primaryPid, $primaryQty, $barterId]);
        } else {
            $stmtSync = $db->prepare("UPDATE barter SET id_produk_ditawarkan = ? WHERE id = ?");
            $stmtSync->execute([$primaryPid, $barterId]);
        }
    }
}

/**
 * Membuat JSON snapshot bundle kedua sisi untuk disimpan pada kolom `riwayat_barter.snapshot_items`.
 */
function buatSnapshotRiwayatBarter(array $diincarItems, array $ditawarkanItems): string
{
    $pack = static function (array $list): array {
        $out = [];
        foreach ($list as $it) {
            $pid = (int)($it['id_produk'] ?? $it['id'] ?? 0);
            $qty = max(1, (int)($it['kuantitas'] ?? $it['qty'] ?? 1));
            if ($pid <= 0) {
                continue;
            }
            $out[] = [
                'id'    => $pid,
                'qty'   => $qty,
                'nama'  => (string)($it['nama_produk'] ?? $it['nama'] ?? ''),
                'harga' => (int)($it['harga'] ?? 0),
            ];
        }
        return $out;
    };

    $incPacked = $pack($diincarItems);
    $tawPacked = $pack($ditawarkanItems);

    return (string)json_encode([
        'fp'         => hitungFingerprintBundleBarter($incPacked, $tawPacked),
        'diincar'    => $incPacked,
        'ditawarkan' => $tawPacked,
    ], JSON_UNESCAPED_UNICODE);
}

/**
 * Membaca snapshot bundle dari `riwayat_barter.snapshot_items` dengan fallback baris legacy.
 */
function parseSnapshotRiwayatBarter(
    ?string $rawJson,
    ?int $fallbackTawId = null,
    ?string $fallbackTawNama = null,
    ?int $fallbackIncId = null,
    int $fallbackIncQty = 1,
    ?string $fallbackIncNama = null
): array {
    if ($rawJson !== null && trim($rawJson) !== '') {
        $decoded = json_decode($rawJson, true);
        if (is_array($decoded) && (isset($decoded['diincar']) || isset($decoded['ditawarkan']))) {
            $inc = is_array($decoded['diincar'] ?? null) ? $decoded['diincar'] : [];
            $taw = is_array($decoded['ditawarkan'] ?? null) ? $decoded['ditawarkan'] : [];
            $fp  = !empty($decoded['fp']) && is_string($decoded['fp'])
                ? $decoded['fp']
                : hitungFingerprintBundleBarter($inc, $taw);
            return [
                'fp'         => $fp,
                'diincar'    => $inc,
                'ditawarkan' => $taw,
            ];
        }
    }

    $inc = ($fallbackIncId !== null && $fallbackIncId > 0)
        ? [['id' => $fallbackIncId, 'qty' => max(1, $fallbackIncQty), 'nama' => (string)($fallbackIncNama ?? ''), 'harga' => 0]]
        : [];
    $taw = ($fallbackTawId !== null && $fallbackTawId > 0)
        ? [['id' => $fallbackTawId, 'qty' => 1, 'nama' => (string)($fallbackTawNama ?? ''), 'harga' => 0]]
        : [];

    return [
        'fp'         => hitungFingerprintBundleBarter($inc, $taw),
        'diincar'    => $inc,
        'ditawarkan' => $taw,
    ];
}

/**
 * Merangkum daftar item bundle menjadi teks ringkas untuk kartu, notifikasi, dan riwayat.
 */
function formatRingkasanBundleBarter(array $items, int $maxNamaLen = 36): string
{
    if (empty($items)) {
        return '-';
    }
    $first = $items[0];
    $nama  = trim((string)($first['nama_produk'] ?? $first['nama'] ?? 'Produk'));
    if (mb_strlen($nama) > $maxNamaLen) {
        $nama = rtrim(mb_substr($nama, 0, $maxNamaLen - 3)) . '...';
    }
    $qty = max(1, (int)($first['kuantitas'] ?? $first['qty'] ?? 1));
    $label = $qty > 1 ? ($nama . ' (x' . $qty . ')') : $nama;
    $extra = count($items) - 1;
    if ($extra > 0) {
        $label .= ' +' . $extra . ' barang lainnya';
    }
    return $label;
}

/**
 * BR-03: Menutup otomatis sesi barter aktif ('pending' / 'counter_offer') yang mengandung
 * produk tertentu bila sisa stok habis atau lebih kecil dari kuantitas yang dibutuhkan.
 */
function gugurkanPenawaranKenaStokBarter(PDO $db, int $produkId, int $sisaStok, ?int $excludeBarterId = null): int
{
    if ($produkId <= 0) {
        return 0;
    }

    $excludeSql = ($excludeBarterId !== null && $excludeBarterId > 0) ? " AND b.id <> ?" : "";
    $sql = "
        UPDATE barter b
        SET b.status = 'gagal'
        WHERE b.status IN ('pending', 'counter_offer')
          {$excludeSql}
          AND (
              EXISTS (
                  SELECT 1
                  FROM barter_item bi
                  WHERE bi.id_barter = b.id
                    AND bi.id_produk = ?
                    AND (? <= 0 OR bi.kuantitas > ?)
              )
              OR (b.id_produk_diincar = ? AND (? <= 0 OR b.kuantitas_diincar > ?))
              OR (b.id_produk_ditawarkan = ? AND ? <= 0)
          )
    ";
    $params = [];
    if ($excludeBarterId !== null && $excludeBarterId > 0) {
        $params[] = $excludeBarterId;
    }
    $params[] = $produkId;
    $params[] = $sisaStok;
    $params[] = $sisaStok;
    $params[] = $produkId;
    $params[] = $sisaStok;
    $params[] = $sisaStok;
    $params[] = $produkId;
    $params[] = $sisaStok;

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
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
            'detail'          => 'Tukar barang tanpa tambahan dana tunai',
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
 * Mengekstrak tawaran terakhir pembeli & penjual pada epoch komposisi bundle aktif saat ini
 * (berhenti saat riwayat terdahulu memiliki fingerprint bundle atau produk ditawarkan yang berbeda).
 * Parameter $riwayatDesc harus terurut terbaru lebih dulu (waktu DESC, id DESC).
 */
function ekstrakEpochRiwayatBarter(
    array $riwayatDesc,
    int $currentOfferedId,
    ?string $currentFingerprint = null,
    ?int $fallbackIncId = null,
    int $fallbackIncQty = 1
): array {
    $latestOverall = null;
    $lastBuyer     = null;
    $lastSeller    = null;
    $useFp         = ($currentFingerprint !== null && $currentFingerprint !== '' && $currentFingerprint !== 'IN:|OUT:');

    foreach ($riwayatDesc as $idx => $rw) {
        $penanggung = (string)($rw['penanggung_dana'] ?? ((int)($rw['tambah_dana'] ?? 0) > 0 ? 'pembeli' : 'tidak_ada'));
        $nominal    = max(0, (int)($rw['tambah_dana'] ?? 0));
        $netCash    = barterToNetCash($penanggung, $nominal);
        $prodId     = isset($rw['id_produk_ditawarkan']) && (int)$rw['id_produk_ditawarkan'] > 0
            ? (int)$rw['id_produk_ditawarkan']
            : $currentOfferedId;
        $snap       = parseSnapshotRiwayatBarter(
            $rw['snapshot_items'] ?? null,
            $prodId,
            null,
            $fallbackIncId,
            $fallbackIncQty,
            null
        );

        $normalized = [
            'id'                   => (int)($rw['id'] ?? 0),
            'id_produk_ditawarkan' => $prodId,
            'fingerprint'          => (string)$snap['fp'],
            'snapshot'             => $snap,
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

        if ($useFp) {
            if ($normalized['fingerprint'] !== $currentFingerprint) {
                break;
            }
        } elseif ($prodId !== $currentOfferedId) {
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
 * Jika pembeli atau penjual mengubah komposisi bundle/qty miliknya ($isSameBundle = false), koridor di-reset penuh.
 */
function hitungAturanCounterBarter(
    ?int $lastBuyerNet,
    ?int $lastSellerNet,
    string $role = 'pembeli',
    bool $isSameBundle = true
): array {
    $step   = 1000;
    $absCap = 2000000000;

    if (!$isSameBundle) {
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
                        $stmtItemsRestore = $db->prepare("
                            SELECT id_produk, kuantitas
                            FROM barter_item
                            WHERE id_barter = ?
                            ORDER BY id_produk ASC
                        ");
                        $stmtItemsRestore->execute([$bid]);
                        $itemsToRestore = $stmtItemsRestore->fetchAll();

                        if (!empty($itemsToRestore)) {
                            foreach ($itemsToRestore as $ir) {
                                $stmtRestoreProd->execute([max(1, (int)$ir['kuantitas']), (int)$ir['id_produk']]);
                            }
                        } else {
                            $qtyInc = max(1, (int)$locked['kuantitas_diincar']);
                            $stmtRestoreProd->execute([$qtyInc, (int)$locked['id_produk_diincar']]);
                            $stmtRestoreProd->execute([1, (int)$locked['id_produk_ditawarkan']]);
                        }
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

        // Ambil seluruh item M-to-N dari barter_item (dengan fallback baris legacy)
        $stmtItemsLock = $db->prepare("
            SELECT sisi, id_produk, kuantitas
            FROM barter_item
            WHERE id_barter = ?
            ORDER BY id ASC
        ");
        $stmtItemsLock->execute([$barterId]);
        $allBarterItems = $stmtItemsLock->fetchAll();

        $diincarItems    = [];
        $ditawarkanItems = [];
        foreach ($allBarterItems as $bi) {
            $entry = [
                'id_produk' => (int)$bi['id_produk'],
                'kuantitas' => max(1, (int)$bi['kuantitas']),
            ];
            if ((string)$bi['sisi'] === 'diincar') {
                $diincarItems[] = $entry;
            } else {
                $ditawarkanItems[] = $entry;
            }
        }
        if (empty($diincarItems)) {
            $diincarItems[] = [
                'id_produk' => (int)$barterRow['id_produk_diincar'],
                'kuantitas' => max(1, (int)$barterRow['kuantitas_diincar']),
            ];
        }
        if (empty($ditawarkanItems)) {
            $ditawarkanItems[] = [
                'id_produk' => (int)$barterRow['id_produk_ditawarkan'],
                'kuantitas' => 1,
            ];
        }

        if (count($diincarItems) > BARTER_MAX_ITEMS_PER_SIDE || count($ditawarkanItems) > BARTER_MAX_ITEMS_PER_SIDE) {
            throw new RuntimeException('Jumlah jenis produk dalam bundle barter melebihi batas maksimal ' . BARTER_MAX_ITEMS_PER_SIDE . ' produk per sisi.');
        }

        // Kunci seluruh baris produk terlibat dengan urutan ID menaik untuk mencegah deadlock
        $allProdIds = [];
        foreach (array_merge($diincarItems, $ditawarkanItems) as $it) {
            $allProdIds[] = (int)$it['id_produk'];
        }
        $allProdIds = array_values(array_unique($allProdIds));
        sort($allProdIds, SORT_NUMERIC);

        $inPlaceholders = implode(',', array_fill(0, count($allProdIds), '?'));
        $stmtProdLock = $db->prepare("
            SELECT id, id_penjual, nama_produk, stok, status_produk, bisa_barter
            FROM produk
            WHERE id IN ($inPlaceholders)
            ORDER BY id ASC
            FOR UPDATE
        ");
        $stmtProdLock->execute($allProdIds);
        $lockedProds = [];
        foreach ($stmtProdLock->fetchAll() as $pr) {
            $lockedProds[(int)$pr['id']] = $pr;
        }

        $diincarIdSet = [];
        foreach ($diincarItems as $it) {
            $pid = (int)$it['id_produk'];
            $qty = (int)$it['kuantitas'];
            $pr  = $lockedProds[$pid] ?? null;
            if (!$pr || (int)$pr['id_penjual'] !== $sellerId || (string)$pr['status_produk'] !== 'tersedia' || (int)$pr['stok'] < $qty) {
                $nm = $pr ? ('"' . $pr['nama_produk'] . '"') : 'produk penjual';
                throw new RuntimeException('Stok ' . $nm . ' pada bundle penjual sudah tidak mencukupi atau tidak tersedia.');
            }
            $diincarIdSet[$pid] = true;
        }

        foreach ($ditawarkanItems as $it) {
            $pid = (int)$it['id_produk'];
            $qty = (int)$it['kuantitas'];
            if (isset($diincarIdSet[$pid])) {
                throw new RuntimeException('Terdapat produk yang sama pada kedua sisi barter.');
            }
            $pr = $lockedProds[$pid] ?? null;
            if (!$pr || (int)$pr['id_penjual'] !== $buyerId || (string)$pr['status_produk'] !== 'tersedia' || (int)$pr['stok'] < $qty) {
                $nm = $pr ? ('"' . $pr['nama_produk'] . '"') : 'barang tukaran pembeli';
                throw new RuntimeException('Stok ' . $nm . ' pada bundle pembeli sudah tidak mencukupi atau tidak tersedia.');
            }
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

        // BR-02: Potong/tahan stok seluruh produk pada kedua sisi bundle saat kesepakatan tercapai
        $stmtDecStok = $db->prepare("
            UPDATE produk
            SET stok = stok - ?,
                status_produk = CASE WHEN stok - ? <= 0 THEN 'habis' ELSE status_produk END
            WHERE id = ?
        ");
        $remStokByProd = [];
        foreach (array_merge($diincarItems, $ditawarkanItems) as $it) {
            $pid = (int)$it['id_produk'];
            $qty = (int)$it['kuantitas'];
            $stmtDecStok->execute([$qty, $qty, $pid]);
            $remStokByProd[$pid] = max(0, (int)$lockedProds[$pid]['stok'] - $qty);
        }

        // BR-03: Tutup otomatis penawaran nego & barter aktif lain yang kuantitasnya melebihi sisa stok
        $stmtFailNego = $db->prepare("
            UPDATE negosiasi
            SET status = 'gagal'
            WHERE id_produk = ?
              AND status IN ('pending', 'counter_offer')
              AND (? <= 0 OR kuantitas > ?)
        ");

        foreach ($remStokByProd as $pid => $rem) {
            $stmtFailNego->execute([$pid, $rem, $rem]);
            gugurkanPenawaranKenaStokBarter($db, $pid, $rem, $barterId);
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
 * Migrasi idempoten kolom profil (`deskripsi_toko`, `foto_profil`) pada tabel `pengguna`
 * agar database lokal tim tetap berjalan aman sebelum re-import `db_loote.sql`.
 */
function ensureProfileSchemaColumns(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $cols = array_flip($db->query("SHOW COLUMNS FROM pengguna")->fetchAll(PDO::FETCH_COLUMN));
        if (!isset($cols['deskripsi_toko'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN deskripsi_toko TEXT DEFAULT NULL COMMENT 'Bio / deskripsi singkat toko yang tampil di profil publik' AFTER alamat");
        }
        if (!isset($cols['foto_profil'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN foto_profil VARCHAR(255) DEFAULT NULL COMMENT 'Path relatif foto profil di uploads/profil/' AFTER deskripsi_toko");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten unique index tabel `ulasan` dari `uq_ulasan_pesanan (id_pesanan)`
 * menjadi `uq_ulasan_pesanan_produk (id_pesanan, id_produk)` agar 1 pesanan multi-item
 * (termasuk barter M-to-N) dapat diulas per produk unik.
 */
function ensureUlasanMultiItemSchema(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $indexes = $db->query("SHOW INDEX FROM ulasan")->fetchAll();
        $keyNames = [];
        foreach ($indexes as $idx) {
            $keyNames[(string)($idx['Key_name'] ?? '')] = true;
        }

        // Tambah index komposit terlebih dahulu agar FK `fk_ulasan_pesanan` tetap memiliki index pendukung
        if (!isset($keyNames['uq_ulasan_pesanan_produk'])) {
            $db->exec("ALTER TABLE ulasan ADD UNIQUE KEY `uq_ulasan_pesanan_produk` (`id_pesanan`, `id_produk`)");
        }
        if (isset($keyNames['uq_ulasan_pesanan'])) {
            $db->exec("ALTER TABLE ulasan DROP INDEX `uq_ulasan_pesanan`");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * Migrasi idempoten kolom pendukung Admin Panel pada tabel `pengguna`, `produk`, dan `pesanan`
 * agar database lokal tim tetap berjalan aman tanpa wajib re-import `db_loote.sql`.
 */
function ensureAdminSchemaColumns(PDO $db): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $penggunaCols = array_flip($db->query("SHOW COLUMNS FROM pengguna")->fetchAll(PDO::FETCH_COLUMN));
        $addedStatusVerif = false;
        if (!isset($penggunaCols['status_verifikasi'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN status_verifikasi ENUM('belum', 'menunggu', 'disetujui', 'ditolak') NOT NULL DEFAULT 'belum' COMMENT 'Status alur approval verifikasi seller oleh admin' AFTER is_verified");
            $addedStatusVerif = true;
        }
        if (!isset($penggunaCols['catatan_verifikasi'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN catatan_verifikasi VARCHAR(255) DEFAULT NULL COMMENT 'Catatan/alasan admin saat menolak atau mencabut verifikasi seller' AFTER status_verifikasi");
        }
        if (!isset($penggunaCols['verifikasi_diajukan_at'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN verifikasi_diajukan_at DATETIME DEFAULT NULL COMMENT 'Waktu pengajuan verifikasi seller terakhir' AFTER catatan_verifikasi");
        }
        if (!isset($penggunaCols['status_akun'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN status_akun ENUM('aktif', 'nonaktif') NOT NULL DEFAULT 'aktif' COMMENT 'Status keaktifan akun (nonaktif = disuspend admin)' AFTER verifikasi_diajukan_at");
        }
        if (!isset($penggunaCols['alasan_suspend'])) {
            $db->exec("ALTER TABLE pengguna ADD COLUMN alasan_suspend VARCHAR(255) DEFAULT NULL COMMENT 'Alasan penonaktifan akun oleh admin' AFTER status_akun");
        }
        if ($addedStatusVerif) {
            $db->exec("UPDATE pengguna SET status_verifikasi = 'disetujui' WHERE is_verified = 1 AND status_verifikasi = 'belum'");
        }

        $produkCols = array_flip($db->query("SHOW COLUMNS FROM produk")->fetchAll(PDO::FETCH_COLUMN));
        if (!isset($produkCols['dinonaktifkan_admin'])) {
            $db->exec("ALTER TABLE produk ADD COLUMN dinonaktifkan_admin TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Produk di-takedown oleh admin dan terkunci dari re-aktivasi seller' AFTER status_produk");
        }
        if (!isset($produkCols['alasan_moderasi'])) {
            $db->exec("ALTER TABLE produk ADD COLUMN alasan_moderasi VARCHAR(255) DEFAULT NULL COMMENT 'Alasan moderasi/takedown produk oleh admin' AFTER dinonaktifkan_admin");
        }

        $pesananCols = array_flip($db->query("SHOW COLUMNS FROM pesanan")->fetchAll(PDO::FETCH_COLUMN));
        $addedEscrow = false;
        if (!isset($pesananCols['status_escrow'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN status_escrow ENUM('ditahan', 'siap_dicairkan', 'dicairkan', 'dikembalikan') NOT NULL DEFAULT 'ditahan' COMMENT 'Status dana rekber/escrow yang dikelola admin' AFTER status_pesanan");
            $addedEscrow = true;
        }
        if (!isset($pesananCols['escrow_dicairkan_at'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN escrow_dicairkan_at DATETIME DEFAULT NULL COMMENT 'Waktu konfirmasi pencairan escrow oleh admin' AFTER status_escrow");
        }
        if (!isset($pesananCols['escrow_dicairkan_oleh'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN escrow_dicairkan_oleh INT DEFAULT NULL COMMENT 'ID admin yang mengonfirmasi pencairan escrow' AFTER escrow_dicairkan_at");
        }
        if (!isset($pesananCols['escrow_catatan'])) {
            $db->exec("ALTER TABLE pesanan ADD COLUMN escrow_catatan VARCHAR(255) DEFAULT NULL COMMENT 'Referensi transfer atau catatan pencairan escrow' AFTER escrow_dicairkan_oleh");
        }
        if ($addedEscrow) {
            $db->exec("UPDATE pesanan SET status_escrow = 'siap_dicairkan' WHERE status_pesanan = 'selesai' AND status_escrow = 'ditahan'");
            $db->exec("UPDATE pesanan SET status_escrow = 'dikembalikan' WHERE status_pesanan = 'dibatalkan' AND status_escrow = 'ditahan'");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB tidak memiliki izin DDL
    }
}

/**
 * BR-03: Menutup otomatis seluruh sesi negosiasi dan barter aktif ('pending' / 'counter_offer')
 * pada sebuah produk saat produk dinonaktifkan (oleh seller maupun admin).
 */
function tutupPenawaranAktifProduk(PDO $db, int $produkId): int
{
    if ($produkId <= 0) {
        return 0;
    }

    ensureBarterSchemaColumns($db);
    sinkronkanKadaluarsaBarter($db);

    $stmtFailNego = $db->prepare("
        UPDATE negosiasi
        SET status = 'gagal'
        WHERE id_produk = ? AND status IN ('pending', 'counter_offer')
    ");
    $stmtFailNego->execute([$produkId]);
    $closedNego = $stmtFailNego->rowCount();

    $closedBarter = gugurkanPenawaranKenaStokBarter($db, $produkId, 0);
    return $closedNego + $closedBarter;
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

/**
 * Format tanggal notifikasi (contoh: 14 Okt 2025, 10:15 WIB).
 */
function formatTanggalNotif(?string $datetime): string
{
    if (empty($datetime)) {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return (string)$datetime;
    }
    static $bulan = [
        1  => 'Jan',
        2  => 'Feb',
        3  => 'Mar',
        4  => 'Apr',
        5  => 'Mei',
        6  => 'Jun',
        7  => 'Jul',
        8  => 'Agu',
        9  => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y, H:i', $ts) . ' WIB';
}

/**
 * Mengambil daftar notifikasi terpadu milik user (Negosiasi, Barter, Transaksi/Pengiriman, Sistem).
 * Dipakai bersama oleh notifikasi_page.php dan modal notifikasi di components/navbar.php.
 */
function ambilDaftarNotifikasiUser(PDO $db, array $user, int $limitPerType = 20, ?int $maxTotal = null): array
{
    $userId     = (int)($user['id'] ?? 0);
    $isVerified = (int)($user['is_verified'] ?? 0) === 1;
    $createdAt  = (string)($user['created_at'] ?? '');

    if ($userId <= 0) {
        return [];
    }

    ensureBarterSchemaColumns($db);
    sinkronkanKadaluarsaBarter($db);

    $limit = max(1, min(50, $limitPerType));
    $notifications = [];

    // 1. Notifikasi Negosiasi
    $stmtNego = $db->prepare("
        SELECT n.id, n.id_pembeli, n.id_produk, n.harga_deal, n.status, n.ditolak_oleh, n.alasan_tolak, n.created_at, n.updated_at,
               pr.id_penjual, pr.nama_produk, pr.foto, kt.nama_kategori,
               pembeli.nama AS nama_pembeli,
               (
                   SELECT rn.harga
                   FROM riwayat_negosiasi rn
                   WHERE rn.id_negosiasi = n.id
                   ORDER BY rn.waktu DESC, rn.id DESC
                   LIMIT 1
               ) AS tawaran_terakhir
        FROM negosiasi n
        JOIN produk pr ON pr.id = n.id_produk
        LEFT JOIN kategori kt ON kt.id = pr.id_kategori
        JOIN pengguna pembeli ON pembeli.id = n.id_pembeli
        WHERE n.id_pembeli = ? OR pr.id_penjual = ?
        ORDER BY n.updated_at DESC, n.id DESC
        LIMIT {$limit}
    ");
    $stmtNego->execute([$userId, $userId]);
    foreach ($stmtNego->fetchAll() as $row) {
        $isSeller   = (int)$row['id_penjual'] === $userId;
        $status     = (string)$row['status'];
        $eventTime  = (string)($row['updated_at'] ?: $row['created_at']);
        $hargaTawar = (int)($row['harga_deal'] ?: $row['tawaran_terakhir'] ?: 0);
        $detailHref = 'status_negosiasi.php?id=' . (int)$row['id'];

        $isActionNeeded = ($isSeller && $status === 'pending')
            || (!$isSeller && in_array($status, ['counter_offer', 'diterima'], true));

        $metaIcon      = '';
        $metaPrefix    = '';
        $metaHighlight = '';
        $desc          = '';

        if ($isSeller && $status === 'pending') {
            $subtitle      = 'Menunggu Respon Kamu';
            $title         = $row['nama_pembeli'] . ' mengajukan penawaran untuk ' . $row['nama_produk'] . '.';
            $metaIcon      = 'ph-tag';
            $metaPrefix    = 'Penawaran pembeli:';
            $metaHighlight = $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '';
        } elseif (!$isSeller && $status === 'counter_offer') {
            $subtitle      = 'Penawaran Balik';
            $title         = 'Penjual mengirim penawaran balik untuk ' . $row['nama_produk'] . '.';
            $metaIcon      = 'ph-tag';
            $metaPrefix    = 'Tawaran balik penjual:';
            $metaHighlight = $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '';
        } elseif ($status === 'diterima') {
            $subtitle      = 'Negosiasi Disetujui';
            $title         = 'Kesepakatan harga tercapai untuk ' . $row['nama_produk'] . '.';
            $metaIcon      = 'ph-check-circle';
            $metaPrefix    = 'Harga kesepakatan:';
            $metaHighlight = $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '';
        } else {
            $subtitleMap = [
                'pending'       => 'Menunggu Tinjauan Penjual',
                'counter_offer' => 'Menunggu Respons Pembeli',
                'ditolak'       => 'Negosiasi Ditolak',
                'expired'       => 'Negosiasi Kedaluwarsa',
                'gagal'         => 'Negosiasi Ditutup',
            ];
            $descMap = [
                'pending'       => 'Penawaran harga sedang menunggu respons dari penjual.',
                'counter_offer' => 'Penawaran balik sudah dikirim. Menunggu keputusan pembeli.',
                'ditolak'       => !empty($row['alasan_tolak'])
                    ? ('Ditolak. Alasan: ' . $row['alasan_tolak'])
                    : 'Penawaran negosiasi belum mencapai kesepakatan.',
                'expired'       => 'Batas waktu negosiasi telah habis.',
                'gagal'         => 'Negosiasi ditutup otomatis karena stok tidak mencukupi atau produk nonaktif.',
            ];
            $subtitle = $subtitleMap[$status] ?? 'Pembaruan Negosiasi';
            $title    = 'Negosiasi ' . $row['nama_produk'] . '.';
            $desc     = $descMap[$status] ?? 'Status negosiasi diperbarui.';
        }

        $kategori = (string)($row['nama_kategori'] ?? '');
        $foto     = (string)($row['foto'] ?? '');
        $notifications[] = [
            'id'             => 'nego-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => $isActionNeeded,
            'badge_label'    => 'Negosiasi',
            'badge_variant'  => $isActionNeeded ? 'amber' : 'neutral',
            'subtitle'       => $subtitle,
            'title'          => $title,
            'meta_icon'      => $metaIcon,
            'meta_prefix'    => $metaPrefix,
            'meta_highlight' => $metaHighlight,
            'desc'           => $desc,
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => $kategori,
            'foto'           => ($foto !== '' && file_exists(__DIR__ . '/../' . $foto)) ? $foto : '',
            'thumb_icon'     => $kategori !== '' ? kategoriIcon($kategori) : 'ph-package',
            'detail_href'    => $detailHref,
            'actions'        => [
                [
                    'type'  => 'link',
                    'href'  => $detailHref,
                    'label' => 'Lihat Detail',
                    'style' => $isActionNeeded ? 'yellow' : 'dark',
                    'icon'  => 'ph-eye',
                ],
            ],
        ];
    }

    // 2. Notifikasi Barter
    $stmtBarter = $db->prepare("
        SELECT b.id, b.id_pembeli, b.id_produk_diincar, b.tambah_dana_deal, b.penanggung_dana_deal,
               b.status, b.ditolak_oleh, b.alasan_tolak, b.created_at, b.updated_at,
               pr.id_penjual, pr.nama_produk AS nama_produk_diincar, pr.foto, kt.nama_kategori,
               pr_tawar.nama_produk AS nama_produk_ditawarkan,
               pembeli.nama AS nama_pembeli,
               (
                   SELECT rb.tambah_dana
                   FROM riwayat_barter rb
                   WHERE rb.id_barter = b.id
                   ORDER BY rb.waktu DESC, rb.id DESC
                   LIMIT 1
               ) AS dana_terakhir,
               (
                   SELECT rb.penanggung_dana
                   FROM riwayat_barter rb
                   WHERE rb.id_barter = b.id
                   ORDER BY rb.waktu DESC, rb.id DESC
                   LIMIT 1
               ) AS pihak_terakhir,
               EXISTS (
                   SELECT 1 FROM pesanan ps
                   WHERE ps.id_barter = b.id
                     AND ps.id_pembeli = b.id_pembeli
                     AND ps.status_pesanan <> 'dibatalkan'
               ) AS buyer_paid,
               EXISTS (
                   SELECT 1 FROM pesanan ps
                   WHERE ps.id_barter = b.id
                     AND ps.id_pembeli = pr.id_penjual
                     AND ps.status_pesanan <> 'dibatalkan'
               ) AS seller_paid
        FROM barter b
        JOIN produk pr ON pr.id = b.id_produk_diincar
        JOIN produk pr_tawar ON pr_tawar.id = b.id_produk_ditawarkan
        LEFT JOIN kategori kt ON kt.id = pr.id_kategori
        JOIN pengguna pembeli ON pembeli.id = b.id_pembeli
        WHERE b.id_pembeli = ? OR pr.id_penjual = ?
        ORDER BY b.updated_at DESC, b.id DESC
        LIMIT {$limit}
    ");
    $stmtBarter->execute([$userId, $userId]);
    $notifBarterRows = $stmtBarter->fetchAll();
    $notifBarterIds  = array_map(static fn(array $r): int => (int)$r['id'], $notifBarterRows);
    $notifBundles    = !empty($notifBarterIds) ? ambilItemBarterBatch($db, $notifBarterIds) : [];

    foreach ($notifBarterRows as $row) {
        $bidNotif   = (int)$row['id'];
        $bNotif     = $notifBundles[$bidNotif] ?? null;
        $incLabel   = ($bNotif && !empty($bNotif['diincar']))
            ? formatRingkasanBundleBarter($bNotif['diincar'], 40)
            : (string)$row['nama_produk_diincar'];
        $tawLabel   = ($bNotif && !empty($bNotif['ditawarkan']))
            ? formatRingkasanBundleBarter($bNotif['ditawarkan'], 40)
            : (string)$row['nama_produk_ditawarkan'];
        $isSeller   = (int)$row['id_penjual'] === $userId;
        $status     = (string)$row['status'];
        $eventTime  = (string)($row['updated_at'] ?: $row['created_at']);
        $viewerRole = $isSeller ? 'penjual' : 'pembeli';
        $detailHref = $isSeller ? 'pengajuan_barter.php' : ('status_barter.php?id=' . $bidNotif);

        $activeDana  = $status === 'diterima' ? (int)$row['tambah_dana_deal'] : (int)($row['dana_terakhir'] ?? 0);
        $activePihak = $status === 'diterima'
            ? (string)($row['penanggung_dana_deal'] ?? 'tidak_ada')
            : (string)($row['pihak_terakhir'] ?? 'tidak_ada');
        $badgeMeta   = formatBadgePenyesuaianBarter($activePihak, $activeDana, $viewerRole);

        $buyerPaid  = !empty($row['buyer_paid']);
        $sellerPaid = !empty($row['seller_paid']);
        $mySidePaid = $isSeller ? $sellerPaid : $buyerPaid;

        $isActionNeeded = ($isSeller && $status === 'pending')
            || (!$isSeller && $status === 'counter_offer')
            || ($status === 'diterima' && !$mySidePaid);

        $metaIcon      = 'ph-arrows-left-right';
        $metaPrefix    = 'Penyesuaian:';
        $metaHighlight = $badgeMeta['label'];
        $desc          = 'Bundle ditawarkan: ' . $tawLabel . '.';

        if ($isSeller && $status === 'pending') {
            $subtitle = 'Menunggu Respon Kamu';
            $title    = $row['nama_pembeli'] . ' mengajukan barter untuk ' . $incLabel . '.';
        } elseif (!$isSeller && $status === 'counter_offer') {
            $subtitle = 'Penawaran Balik Barter';
            $title    = 'Penjual mengirim tawar balik untuk barter ' . $incLabel . '.';
        } elseif ($status === 'diterima') {
            if ($buyerPaid && $sellerPaid) {
                $subtitle = 'Dual-Checkout Barter Lunas';
                $title    = 'Kedua pihak telah melunasi pembayaran Rekber untuk ' . $incLabel . '.';
            } elseif (!$mySidePaid) {
                $subtitle = 'Segera Selesaikan Checkout Barter';
                $title    = 'Kesepakatan barter tercapai untuk ' . $incLabel . '. Selesaikan bagian checkoutmu dalam 1 jam.';
            } else {
                $subtitle = 'Menunggu Lawan Barter Checkout';
                $title    = 'Pembayaran Rekbermu sudah diterima. Menunggu lawan barter menyelesaikan checkout.';
            }
        } else {
            $subtitleMap = [
                'pending'       => 'Menunggu Tinjauan Penjual',
                'counter_offer' => 'Menunggu Respons Pembeli',
                'ditolak'       => 'Barter Ditolak',
                'expired'       => 'Barter Kedaluwarsa',
                'gagal'         => 'Barter Ditutup',
            ];
            if ($status === 'ditolak' && !empty($row['alasan_tolak'])) {
                $desc = 'Ditolak. Alasan: ' . $row['alasan_tolak'];
            } elseif ($status === 'expired') {
                $desc = 'Batas waktu respons 30 menit atau batas Dual-Checkout 1 jam telah berakhir.';
            } elseif ($status === 'gagal') {
                $desc = 'Barter ditutup otomatis karena stok tidak mencukupi atau produk dinonaktifkan.';
            }
            $subtitle = $subtitleMap[$status] ?? 'Pembaruan Barter';
            $title    = 'Barter ' . $row['nama_produk_diincar'] . '.';
        }

        $kategori = (string)($row['nama_kategori'] ?? '');
        $foto     = (string)($row['foto'] ?? '');
        $notifications[] = [
            'id'             => 'barter-' . $bidNotif,
            'target_id'      => $bidNotif,
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => $isActionNeeded,
            'badge_label'    => 'Barter',
            'badge_variant'  => $isActionNeeded ? 'amber' : 'neutral',
            'subtitle'       => $subtitle,
            'title'          => $title,
            'meta_icon'      => $metaIcon,
            'meta_prefix'    => $metaPrefix,
            'meta_highlight' => $metaHighlight,
            'desc'           => $desc,
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => $kategori,
            'foto'           => ($foto !== '' && file_exists(__DIR__ . '/../' . $foto)) ? $foto : '',
            'thumb_icon'     => $kategori !== '' ? kategoriIcon($kategori) : 'ph-package',
            'detail_href'    => $detailHref,
            'actions'        => [
                [
                    'type'  => 'link',
                    'href'  => $detailHref,
                    'label' => $status === 'diterima' && !$mySidePaid ? 'Lanjut Checkout' : 'Lihat Detail',
                    'style' => $isActionNeeded ? 'yellow' : 'dark',
                    'icon'  => $status === 'diterima' && !$mySidePaid ? 'ph-shopping-bag' : 'ph-eye',
                ],
            ],
        ];
    }

    // 3. Notifikasi Transaksi & Pengiriman
    $stmtOrders = $db->prepare("
        SELECT ps.id, ps.id_pembeli, ps.status_pesanan, ps.created_at,
               pr.id_penjual, pr.nama_produk, pr.foto, kt.nama_kategori
        FROM pesanan ps
        LEFT JOIN detail_pesanan dp ON dp.id = (
            SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
        )
        LEFT JOIN produk pr ON pr.id = dp.id_produk
        LEFT JOIN kategori kt ON kt.id = pr.id_kategori
        WHERE ps.id_pembeli = ? OR pr.id_penjual = ?
        ORDER BY ps.created_at DESC, ps.id DESC
        LIMIT {$limit}
    ");
    $stmtOrders->execute([$userId, $userId]);
    foreach ($stmtOrders->fetchAll() as $row) {
        $isSeller   = (int)($row['id_penjual'] ?? 0) === $userId;
        $status     = (string)$row['status_pesanan'];
        $namaProduk = (string)($row['nama_produk'] ?? 'Komponen Elektronik');
        $detailLink = 'detail_pesanan.php?id=' . (int)$row['id'];
        $kategori   = (string)($row['nama_kategori'] ?? '');
        $foto       = (string)($row['foto'] ?? '');
        $validFoto  = ($foto !== '' && file_exists(__DIR__ . '/../' . $foto)) ? $foto : '';
        $thumbIcon  = $kategori !== '' ? kategoriIcon($kategori) : 'ph-package';

        if ($isSeller && $status === 'dibayar') {
            $notifications[] = [
                'id'             => 'order-' . (int)$row['id'],
                'target_id'      => (int)$row['id'],
                'sort_ts'        => strtotime((string)$row['created_at']) ?: 0,
                'is_unread'      => true,
                'badge_label'    => 'Pengiriman',
                'badge_variant'  => 'amber',
                'subtitle'       => 'Pesanan Siap Dikirim',
                'title'          => 'Pesanan siap dikirim.',
                'meta_icon'      => '',
                'meta_prefix'    => '',
                'meta_highlight' => '',
                'desc'           => 'Pesanan ' . $namaProduk . ' sudah dibayar dan siap untuk kamu kirim.',
                'time'           => formatTanggalNotif((string)$row['created_at']),
                'kategori'       => $kategori,
                'foto'           => $validFoto,
                'thumb_icon'     => $thumbIcon,
                'detail_href'    => $detailLink,
                'actions'        => [
                    ['type' => 'link', 'href' => $detailLink, 'label' => 'Proses Pengiriman', 'style' => 'yellow', 'icon' => 'ph-truck'],
                ],
            ];
        } else {
            $badgeLabel = $status === 'dikirim' ? 'Pengiriman' : 'Transaksi';
            $subtitleMap = [
                'menunggu_pembayaran' => 'Menunggu Pembayaran',
                'dibayar'             => 'Pembayaran Terverifikasi',
                'dikirim'             => 'Pesanan Dalam Pengiriman',
                'selesai'             => 'Pesanan Selesai',
                'dibatalkan'          => 'Pesanan Dibatalkan',
            ];
            $titleMap = [
                'menunggu_pembayaran' => 'Pesanan menunggu pembayaran.',
                'dibayar'             => $isSeller ? 'Pembayaran pembeli telah terverifikasi.' : 'Pembayaran pesanan telah terverifikasi.',
                'dikirim'             => 'Pesanan sedang dalam pengiriman.',
                'selesai'             => 'Pesanan telah selesai.',
                'dibatalkan'          => 'Pesanan dibatalkan.',
            ];
            $descMap = [
                'menunggu_pembayaran' => 'Segera selesaikan pembayaran untuk pesanan ' . $namaProduk . '.',
                'dibayar'             => 'Pembayaran untuk pesanan ' . $namaProduk . ' sudah berhasil diverifikasi. Silakan lanjutkan proses selanjutnya.',
                'dikirim'             => 'Pesanan ' . $namaProduk . ' sedang dalam perjalanan ke alamat tujuan.',
                'selesai'             => 'Transaksi untuk pesanan ' . $namaProduk . ' telah selesai.',
                'dibatalkan'          => 'Pesanan ' . $namaProduk . ' telah dibatalkan.',
            ];

            $notifications[] = [
                'id'             => 'order-' . (int)$row['id'],
                'target_id'      => (int)$row['id'],
                'sort_ts'        => strtotime((string)$row['created_at']) ?: 0,
                'is_unread'      => false,
                'badge_label'    => $badgeLabel,
                'badge_variant'  => 'neutral',
                'subtitle'       => $subtitleMap[$status] ?? 'Pembaruan Pesanan',
                'title'          => $titleMap[$status] ?? 'Pembaruan status pesanan.',
                'meta_icon'      => '',
                'meta_prefix'    => '',
                'meta_highlight' => '',
                'desc'           => $descMap[$status] ?? ('Pembaruan untuk pesanan ' . $namaProduk . '.'),
                'time'           => formatTanggalNotif((string)$row['created_at']),
                'kategori'       => $kategori,
                'foto'           => $validFoto,
                'thumb_icon'     => $thumbIcon,
                'detail_href'    => $detailLink,
                'actions'        => [
                    ['type' => 'link', 'href' => $detailLink, 'label' => 'Lihat Detail', 'style' => 'dark', 'icon' => 'ph-eye'],
                ],
            ];
        }
    }

    // 4. Notifikasi Sistem (Verifikasi Akun & Moderasi Admin)
    ensureAdminSchemaColumns($db);
    $stmtUserMeta = $db->prepare("
        SELECT is_verified, status_verifikasi, catatan_verifikasi, verifikasi_diajukan_at, created_at
        FROM pengguna
        WHERE id = ?
        LIMIT 1
    ");
    $stmtUserMeta->execute([$userId]);
    $userMeta = $stmtUserMeta->fetch() ?: [];

    $statusVerif = (string)($userMeta['status_verifikasi'] ?? ($isVerified ? 'disetujui' : 'belum'));
    $catatanVerif = trim((string)($userMeta['catatan_verifikasi'] ?? ''));
    $verifTime = (string)($userMeta['verifikasi_diajukan_at'] ?: $userMeta['created_at'] ?: $createdAt);

    if ($statusVerif === 'menunggu') {
        $notifications[] = [
            'id'             => 'sys-verif-pending',
            'target_id'      => 0,
            'sort_ts'        => strtotime($verifTime) ?: time(),
            'is_unread'      => false,
            'badge_label'    => 'Sistem',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Verifikasi Sedang Ditinjau',
            'title'          => 'Pengajuan verifikasi penjual sedang diperiksa admin.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => 'Data NIK dan rekening pencairan kamu sudah diterima. Fitur jual produk akan aktif setelah disetujui admin.',
            'time'           => formatTanggalNotif($verifTime),
            'kategori'       => '',
            'foto'           => '',
            'thumb_icon'     => 'ph-clock-countdown',
            'detail_href'    => 'verifikasi_akun.php',
            'actions'        => [
                ['type' => 'link', 'href' => 'verifikasi_akun.php', 'label' => 'Cek Status', 'style' => 'outline', 'icon' => 'ph-eye'],
            ],
        ];
    } elseif ($statusVerif === 'ditolak') {
        $notifications[] = [
            'id'             => 'sys-verif-rejected',
            'target_id'      => 0,
            'sort_ts'        => strtotime($verifTime) ?: time(),
            'is_unread'      => true,
            'badge_label'    => 'Sistem',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Verifikasi Ditolak',
            'title'          => 'Pengajuan verifikasi penjual perlu diperbaiki.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $catatanVerif !== ''
                ? ('Alasan penolakan: ' . $catatanVerif . '. Silakan perbaiki data dan ajukan ulang.')
                : 'Pengajuan verifikasi kamu belum dapat disetujui. Silakan periksa kembali NIK dan info rekening lalu ajukan ulang.',
            'time'           => formatTanggalNotif($verifTime),
            'kategori'       => '',
            'foto'           => '',
            'thumb_icon'     => 'ph-warning-circle',
            'detail_href'    => 'verifikasi_akun.php?state=form',
            'actions'        => [
                ['type' => 'link', 'href' => 'verifikasi_akun.php?state=form', 'label' => 'Ajukan Ulang', 'style' => 'yellow', 'icon' => 'ph-pencil-simple'],
            ],
        ];
    } elseif ($isVerified || $statusVerif === 'disetujui') {
        $notifications[] = [
            'id'             => 'sys-verified',
            'target_id'      => 0,
            'sort_ts'        => strtotime($verifTime) ?: 0,
            'is_unread'      => false,
            'badge_label'    => 'Sistem',
            'badge_variant'  => 'neutral',
            'subtitle'       => 'Akun Terverifikasi',
            'title'          => 'Verifikasi akun berhasil.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => 'Akun Loot-E kamu telah diverifikasi admin. Kini kamu dapat berjualan, bernegosiasi, dan menerima pencairan dana Escrow.',
            'time'           => formatTanggalNotif($verifTime),
            'kategori'       => '',
            'foto'           => '',
            'thumb_icon'     => 'ph-shield-check',
            'detail_href'    => 'verifikasi_akun.php',
            'actions'        => [
                ['type' => 'link', 'href' => 'verifikasi_akun.php', 'label' => 'Lihat', 'style' => 'outline', 'icon' => 'ph-eye'],
            ],
        ];
    }

    // 5. Notifikasi Moderasi Produk oleh Admin (khusus seller)
    $stmtModProd = $db->prepare("
        SELECT pr.id, pr.nama_produk, pr.foto, pr.alasan_moderasi, pr.created_at, kt.nama_kategori
        FROM produk pr
        LEFT JOIN kategori kt ON kt.id = pr.id_kategori
        WHERE pr.id_penjual = ? AND pr.dinonaktifkan_admin = 1
        ORDER BY pr.id DESC
        LIMIT 5
    ");
    $stmtModProd->execute([$userId]);
    foreach ($stmtModProd->fetchAll() as $mp) {
        $fotoMp = (string)($mp['foto'] ?? '');
        $katMp = (string)($mp['nama_kategori'] ?? '');
        $alasanMp = trim((string)($mp['alasan_moderasi'] ?? ''));
        $notifications[] = [
            'id'             => 'mod-prod-' . (int)$mp['id'],
            'target_id'      => (int)$mp['id'],
            'sort_ts'        => strtotime((string)$mp['created_at']) ?: 0,
            'is_unread'      => true,
            'badge_label'    => 'Moderasi',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Produk Dinonaktifkan Admin',
            'title'          => 'Produk ' . $mp['nama_produk'] . ' dinonaktifkan oleh admin.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $alasanMp !== ''
                ? ('Alasan moderasi: ' . $alasanMp . '.')
                : 'Produk ini disembunyikan dari etalase oleh admin Loot-E.',
            'time'           => formatTanggalNotif((string)$mp['created_at']),
            'kategori'       => $katMp,
            'foto'           => ($fotoMp !== '' && file_exists(__DIR__ . '/../' . $fotoMp)) ? $fotoMp : '',
            'thumb_icon'     => 'ph-shield-warning',
            'detail_href'    => 'katalog.php?tab=nonaktif',
            'actions'        => [
                ['type' => 'link', 'href' => 'katalog.php?tab=nonaktif', 'label' => 'Lihat Katalog', 'style' => 'dark', 'icon' => 'ph-package'],
            ],
        ];
    }

    usort($notifications, static function (array $a, array $b): int {
        if ($a['is_unread'] !== $b['is_unread']) {
            return $a['is_unread'] ? -1 : 1;
        }
        return $b['sort_ts'] <=> $a['sort_ts'];
    });

    if ($maxTotal !== null && $maxTotal > 0 && count($notifications) > $maxTotal) {
        return array_slice($notifications, 0, $maxTotal);
    }

    return $notifications;
}
