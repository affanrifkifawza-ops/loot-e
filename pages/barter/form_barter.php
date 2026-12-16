<?php
// form_barter.php - Halaman Pengajuan Barter (Terintegrasi Database MySQL PDO)
require_once dirname(__DIR__, 2) . "/includes/auth.php";
blockAdminAccess();

$requestedId = isset($_GET['id']) && is_numeric($_GET['id'])
    ? (int)$_GET['id']
    : (isset($_POST['id_produk_diincar']) && is_numeric($_POST['id_produk_diincar']) ? (int)$_POST['id_produk_diincar'] : 0);

if (!isLoggedIn()) {
    $redirectTarget = 'form_barter.php' . ($requestedId > 0 ? '?id=' . $requestedId : '');
    header('Location: login.php?redirect=' . urlencode($redirectTarget));
    exit;
}

$db = getDbConnection();
ensureBarterSchemaColumns($db);
sinkronkanKadaluarsaBarter($db);
$userId = (int)$_SESSION['user_id'];

// Sinkronkan data pengguna terbaru dari database
$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, is_verified
    FROM pengguna
    WHERE id = ?
    LIMIT 1
");
$stmtUser->execute([$userId]);
$userRow = $stmtUser->fetch();

if (!$userRow) {
    header("Location: auth.php?action=logout");
    exit;
}

$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

$currentUser = [
    'id'          => (int)$userRow['id'],
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'peran'       => (string)$userRow['peran'],
    'is_verified' => (int)$userRow['is_verified'],
];
$navActivePage = 'barter';

// CSRF Token khusus form barter
if (empty($_SESSION['csrf_form_barter'])) {
    $_SESSION['csrf_form_barter'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_form_barter'];

// Ambil flash message & old input (PRG pattern)
$flash = null;
$oldInput = [];
if (!empty($_SESSION['form_barter_flash']) && is_array($_SESSION['form_barter_flash'])) {
    $flash = $_SESSION['form_barter_flash'];
    $oldInput = is_array($flash['old'] ?? null) ? $flash['old'] : [];
    unset($_SESSION['form_barter_flash']);
}

function ekstrakKotaPenjual(?string $rawAlamat): string
{
    $parsed = parseAlamatPengguna($rawAlamat);
    if (is_array($parsed)) {
        $kota = trim((string)($parsed['kota'] ?? ''));
        if ($kota !== '') {
            return $kota;
        }
        $provinsi = trim((string)($parsed['provinsi'] ?? ''));
        if ($provinsi !== '') {
            return $provinsi;
        }
    }

    return 'Indonesia';
}

function ringkasNamaProduk(string $nama, int $maxLen = 34): string
{
    $clean = trim($nama);
    if (mb_strlen($clean) <= $maxLen) {
        return $clean;
    }
    return rtrim(mb_substr($clean, 0, $maxLen - 3)) . '...';
}

// POST Handler: Simpan Pengajuan Barter ke `barter`, `barter_item` & `riwayat_barter`
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken     = (string)($_POST['csrf_token'] ?? '');
    $targetIdPost    = isset($_POST['id_produk_diincar']) && is_numeric($_POST['id_produk_diincar']) ? (int)$_POST['id_produk_diincar'] : 0;
    $rawBundlePost   = trim((string)($_POST['items_ditawarkan_json'] ?? ''));
    if ($rawBundlePost === '' && isset($_POST['id_produk_ditawarkan']) && is_numeric($_POST['id_produk_ditawarkan'])) {
        $rawBundlePost = json_encode([['id_produk' => (int)$_POST['id_produk_ditawarkan'], 'kuantitas' => 1]]);
    }
    $bundleCheck     = normalisasiInputBundleBarter($rawBundlePost, BARTER_MAX_ITEMS_PER_SIDE);
    $offeredBundle   = $bundleCheck['ok'] ? $bundleCheck['items'] : [];
    $tipePenyesuaian = (string)($_POST['tipe_penyesuaian'] ?? 'murni');
    $nominalRaw      = preg_replace('/[^\d]/', '', (string)($_POST['nominal_tambahan'] ?? ''));
    $nominalInput    = $nominalRaw !== '' ? (int)$nominalRaw : 0;
    $nominalTambahan = in_array($tipePenyesuaian, ['tambah_uang', 'minta_uang'], true) ? $nominalInput : 0;
    $catatanPenjual  = trim((string)($_POST['catatan_penjual'] ?? ''));

    $tipeMap = [
        'murni'       => 'tidak_ada',
        'tambah_uang' => 'pembeli',
        'minta_uang'  => 'penjual',
    ];
    $penanggungDana = $tipeMap[$tipePenyesuaian] ?? '';

    $redirectSelf = 'form_barter.php' . ($targetIdPost > 0 ? '?id=' . $targetIdPost : '');
    $oldPayload = [
        'items_ditawarkan' => $offeredBundle,
        'tipe_penyesuaian' => isset($tipeMap[$tipePenyesuaian]) ? $tipePenyesuaian : 'murni',
        'nominal_tambahan' => $nominalTambahan,
        'catatan_penjual'  => mb_substr($catatanPenjual, 0, 300),
    ];

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    if ($targetIdPost <= 0) {
        header('Location: search.php?barter=1');
        exit;
    }

    if (!$bundleCheck['ok']) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => (string)$bundleCheck['message'],
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    $validDana = validasiInputPenyesuaianBarter($penanggungDana, $nominalTambahan);
    if (!$validDana['ok']) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => (string)$validDana['message'],
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }
    $penanggungDana  = (string)$validDana['penanggung_dana'];
    $nominalTambahan = (int)$validDana['tambah_dana'];
    $newNetCash      = (int)$validDana['net_cash'];

    if (mb_strlen($catatanPenjual) > 300) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Catatan untuk penjual maksimal 300 karakter.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    try {
        $db->beginTransaction();

        // Kunci seluruh produk terlibat dengan urutan ID menaik untuk mencegah deadlock
        $lockIds = [$targetIdPost];
        foreach ($offeredBundle as $ob) {
            $lockIds[] = (int)$ob['id_produk'];
        }
        $lockIds = array_values(array_unique($lockIds));
        sort($lockIds, SORT_NUMERIC);
        $lockPh = implode(',', array_fill(0, count($lockIds), '?'));

        $stmtProdsLock = $db->prepare("
            SELECT id, id_penjual, nama_produk, harga, stok, status_produk, bisa_barter
            FROM produk
            WHERE id IN ($lockPh)
            ORDER BY id ASC
            FOR UPDATE
        ");
        $stmtProdsLock->execute($lockIds);
        $lockedProds = [];
        foreach ($stmtProdsLock->fetchAll() as $pr) {
            $lockedProds[(int)$pr['id']] = $pr;
        }

        $targetLock = $lockedProds[$targetIdPost] ?? null;
        if (!$targetLock) {
            throw new RuntimeException('Produk yang ingin dibarter tidak ditemukan.');
        }

        $sellerId = (int)$targetLock['id_penjual'];

        // BR-01: Anti Self-Transaction
        if ($sellerId === $userId) {
            throw new RuntimeException('Kamu tidak dapat mengajukan barter pada produk milik sendiri (BR-01).');
        }

        if ((int)$targetLock['bisa_barter'] !== 1) {
            throw new RuntimeException('Produk ini tidak mengaktifkan fitur barter.');
        }

        if ((string)$targetLock['status_produk'] !== 'tersedia' || (int)$targetLock['stok'] <= 0) {
            throw new RuntimeException('Produk yang diincar sedang tidak tersedia atau stok sudah habis.');
        }

        // Validasi seluruh item bundle yang ditawarkan pembeli (boleh termasuk produk bisa_barter = 0 milik sendiri)
        $ditawarkanSnap = [];
        foreach ($offeredBundle as $ob) {
            $pid = (int)$ob['id_produk'];
            $qty = (int)$ob['kuantitas'];
            $offerLock = $lockedProds[$pid] ?? null;

            if (!$offerLock || (int)$offerLock['id_penjual'] !== $userId) {
                throw new RuntimeException('Salah satu barang yang kamu tawarkan tidak ditemukan di Katalog Saya.');
            }
            if ($pid === $targetIdPost) {
                throw new RuntimeException('Barang yang ditawarkan tidak boleh sama dengan produk yang diincar.');
            }
            if ((string)$offerLock['status_produk'] !== 'tersedia' || (int)$offerLock['stok'] < $qty) {
                throw new RuntimeException('Stok "' . $offerLock['nama_produk'] . '" tidak mencukupi (tersedia ' . (int)$offerLock['stok'] . ' unit) atau sedang tidak tayang.');
            }

            $ditawarkanSnap[] = [
                'id_produk'   => $pid,
                'kuantitas'   => $qty,
                'nama_produk' => (string)$offerLock['nama_produk'],
                'harga'       => (int)$offerLock['harga'],
            ];
        }

        $diincarSnap = [[
            'id_produk'   => $targetIdPost,
            'kuantitas'   => 1,
            'nama_produk' => (string)$targetLock['nama_produk'],
            'harga'       => (int)$targetLock['harga'],
        ]];
        $newFingerprint = hitungFingerprintBundleBarter($diincarSnap, $ditawarkanSnap);

        // Cegah duplikasi sesi barter aktif per toko penjual (maks 1 sesi aktif per pasangan pembeli & toko)
        $stmtActiveBarter = $db->prepare("
            SELECT b.id
            FROM barter b
            INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            WHERE b.id_pembeli = ?
              AND p_inc.id_penjual = ?
              AND b.status IN ('pending', 'counter_offer')
            ORDER BY b.id DESC
            LIMIT 1
        ");
        $stmtActiveBarter->execute([$userId, $sellerId]);
        $existingActiveId = $stmtActiveBarter->fetchColumn();
        if ($existingActiveId) {
            $db->rollBack();
            $_SESSION['barter_flash'] = ['message' => 'Kamu masih memiliki sesi barter aktif dengan toko ini. Lanjutkan negosiasi pada sesi tersebut.'];
            header('Location: status_barter.php?id=' . (int)$existingActiveId);
            exit;
        }

        // Kuota anti-spam: maksimal 3x pengajuan barter per hari per toko penjual (status 'gagal' tidak memotong kuota)
        $stmtDailyQuota = $db->prepare("
            SELECT COUNT(*)
            FROM barter b
            INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            WHERE b.id_pembeli = ?
              AND p_inc.id_penjual = ?
              AND DATE(b.created_at) = CURDATE()
              AND b.status <> 'gagal'
        ");
        $stmtDailyQuota->execute([$userId, $sellerId]);
        if ((int)$stmtDailyQuota->fetchColumn() >= 3) {
            throw new RuntimeException('Kuota pengajuan barter ke toko ini sudah mencapai batas maksimal 3 kali hari ini. Silakan coba lagi besok.');
        }

        // Cek cooldown 30 menit & aturan kenaikan NetCash pasca 'ditolak' per toko penjual
        $stmtRejected = $db->prepare("
            SELECT b.id,
                   TIMESTAMPDIFF(SECOND, b.updated_at, NOW()) AS elapsed_detik,
                   b.id_produk_diincar,
                   b.kuantitas_diincar,
                   b.id_produk_ditawarkan
            FROM barter b
            INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            WHERE b.id_pembeli = ?
              AND p_inc.id_penjual = ?
              AND b.status = 'ditolak'
            ORDER BY b.updated_at DESC, b.id DESC
            LIMIT 1
        ");
        $stmtRejected->execute([$userId, $sellerId]);
        $rejectedRow = $stmtRejected->fetch();
        if ($rejectedRow) {
            $elapsedSec = max(0, (int)($rejectedRow['elapsed_detik'] ?? 1800));
            $sisaDetik  = min(1800, max(0, 1800 - $elapsedSec));
            if ($sisaDetik > 0) {
                $sisaMenit = max(1, min(30, (int)ceil($sisaDetik / 60)));
                throw new RuntimeException('Pengajuan barter sebelumnya di toko ini baru ditolak. Tunggu ' . $sisaMenit . ' menit lagi sebelum mengajukan barter ulang.');
            }

            $stmtLastRejOffer = $db->prepare("
                SELECT id_produk_ditawarkan, snapshot_items, penanggung_dana, tambah_dana
                FROM riwayat_barter
                WHERE id_barter = ? AND pengirim_tawaran = 'pembeli'
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtLastRejOffer->execute([(int)$rejectedRow['id']]);
            $lastRejOffer = $stmtLastRejOffer->fetch();

            $rejSnap = parseSnapshotRiwayatBarter(
                $lastRejOffer['snapshot_items'] ?? null,
                (int)(($lastRejOffer['id_produk_ditawarkan'] ?? 0) ?: $rejectedRow['id_produk_ditawarkan']),
                null,
                (int)$rejectedRow['id_produk_diincar'],
                max(1, (int)$rejectedRow['kuantitas_diincar']),
                null
            );
            $rejDana  = max(0, (int)($lastRejOffer['tambah_dana'] ?? 0));
            $rejPihak = (string)($lastRejOffer['penanggung_dana'] ?? ($rejDana > 0 ? 'pembeli' : 'tidak_ada'));
            $rejNet   = barterToNetCash($rejPihak, $rejDana);

            if ($rejSnap['fp'] === $newFingerprint && $newNetCash < ($rejNet + 1000)) {
                $minNextBarter = netCashToBarter($rejNet + 1000);
                $minNextBadge  = formatBadgePenyesuaianBarter($minNextBarter['penanggung_dana'], $minNextBarter['tambah_dana'], 'pembeli');
                throw new RuntimeException(
                    'Penawaran barter ulang dengan komposisi barang yang sama wajib lebih menarik bagi penjual (minimal "' . $minNextBadge['label'] . '"), atau ubah bundle barang tukaranmu.'
                );
            }
        }

        // Simpan pengajuan barter baru (timer respons 30 menit, stok belum dipotong sebelum deal - BR-02)
        $primaryOfferedId = (int)$offeredBundle[0]['id_produk'];
        $stmtInsertBarter = $db->prepare("
            INSERT INTO barter (
                id_pembeli,
                id_produk_diincar,
                id_produk_ditawarkan,
                kuantitas_diincar,
                tambah_dana_deal,
                penanggung_dana_deal,
                stok_ditahan,
                status,
                batas_waktu
            ) VALUES (?, ?, ?, 1, 0, 'tidak_ada', 0, 'pending', DATE_ADD(NOW(), INTERVAL 30 MINUTE))
        ");
        $stmtInsertBarter->execute([$userId, $targetIdPost, $primaryOfferedId]);
        $barterId = (int)$db->lastInsertId();

        simpanSisiItemBarter($db, $barterId, 'diincar', $diincarSnap);
        simpanSisiItemBarter($db, $barterId, 'ditawarkan', $ditawarkanSnap);

        $snapshotJson = buatSnapshotRiwayatBarter($diincarSnap, $ditawarkanSnap);
        $catatanDb    = $catatanPenjual !== '' ? $catatanPenjual : null;
        $stmtInsertRiwayat = $db->prepare("
            INSERT INTO riwayat_barter (
                id_barter,
                id_produk_ditawarkan,
                snapshot_items,
                pengirim_tawaran,
                penanggung_dana,
                tambah_dana,
                catatan
            ) VALUES (?, ?, ?, 'pembeli', ?, ?, ?)
        ");
        $stmtInsertRiwayat->execute([$barterId, $primaryOfferedId, $snapshotJson, $penanggungDana, $nominalTambahan, $catatanDb]);

        $db->commit();

        $_SESSION['barter_flash'] = ['message' => 'Pengajuan barter berhasil dikirim ke penjual.'];
        header('Location: status_barter.php?id=' . $barterId);
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Gagal mengirim permintaan barter. Silakan coba lagi.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }
}

// Ambil produk target yang ingin didapatkan berdasarkan ?id=
if ($requestedId <= 0) {
    header('Location: search.php?barter=1');
    exit;
}

$stmtTarget = $db->prepare("
    SELECT p.id, p.id_penjual, p.nama_produk, p.foto, p.harga, p.stok, p.kondisi,
           p.deskripsi, p.bisa_barter, p.status_produk,
           k.nama_kategori,
           u.nama AS nama_penjual, u.alamat AS alamat_penjual,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS foto_galeri
    FROM produk p
    INNER JOIN kategori k ON k.id = p.id_kategori
    INNER JOIN pengguna u ON u.id = p.id_penjual
    WHERE p.id = ?
    LIMIT 1
");
$stmtTarget->execute([$requestedId]);
$targetRow = $stmtTarget->fetch();

if (!$targetRow) {
    $_SESSION['checkout_flash'] = ['message' => 'Produk yang ingin dibarter tidak ditemukan.'];
    header('Location: search.php?barter=1');
    exit;
}

$returnDetailUrl = 'detail_produk.php?id=' . (int)$targetRow['id'];

// Guard BR-01 & Ketersediaan Produk Target
if ((int)$targetRow['id_penjual'] === $userId) {
    $_SESSION['checkout_flash'] = ['message' => 'Anda tidak dapat mengajukan barter pada produk milik sendiri (BR-01).'];
    header('Location: ' . $returnDetailUrl);
    exit;
}

if ((int)$targetRow['bisa_barter'] !== 1) {
    $_SESSION['checkout_flash'] = ['message' => 'Produk ini tidak mengaktifkan fitur barter.'];
    header('Location: ' . $returnDetailUrl);
    exit;
}

if ((string)$targetRow['status_produk'] !== 'tersedia' || (int)$targetRow['stok'] <= 0) {
    $_SESSION['checkout_flash'] = ['message' => 'Produk sedang tidak tersedia atau stok habis.'];
    header('Location: ' . $returnDetailUrl);
    exit;
}

$targetFoto = !empty($targetRow['foto']) ? (string)$targetRow['foto'] : (string)($targetRow['foto_galeri'] ?? '');
$targetKondisi = (string)$targetRow['kondisi'];

$targetProduk = [
    'id'           => (int)$targetRow['id'],
    'id_penjual'   => (int)$targetRow['id_penjual'],
    'kode_listing' => '#LT-' . str_pad((string)$targetRow['id'], 6, '0', STR_PAD_LEFT),
    'nama_produk'  => (string)$targetRow['nama_produk'],
    'nama_singkat' => ringkasNamaProduk((string)$targetRow['nama_produk']),
    'kategori'     => (string)$targetRow['nama_kategori'],
    'kondisi'      => $targetKondisi,
    'toko'         => (string)$targetRow['nama_penjual'],
    'kota'         => ekstrakKotaPenjual($targetRow['alamat_penjual'] ?? null),
    'harga'        => (int)$targetRow['harga'],
    'stok'         => (int)$targetRow['stok'],
    'foto'         => $targetFoto,
];

// Ambil daftar barang milik user yang tersedia di Katalog Saya (termasuk produk bisa_barter = 0)
$stmtKatalog = $db->prepare("
    SELECT p.id, p.nama_produk, p.foto, p.harga, p.stok, p.kondisi, p.bisa_barter,
           k.nama_kategori,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS foto_galeri
    FROM produk p
    INNER JOIN kategori k ON k.id = p.id_kategori
    WHERE p.id_penjual = ?
      AND p.status_produk = 'tersedia'
      AND p.stok > 0
      AND p.id <> ?
    ORDER BY p.created_at DESC, p.id DESC
");
$stmtKatalog->execute([$userId, $targetProduk['id']]);
$rawKatalog = $stmtKatalog->fetchAll();

$katalogSaya = [];
$katalogById = [];
foreach ($rawKatalog as $row) {
    $fotoItem     = !empty($row['foto']) ? (string)$row['foto'] : (string)($row['foto_galeri'] ?? '');
    $kondisiItem  = (string)$row['kondisi'];
    $kategoriItem = (string)$row['nama_kategori'];
    $entry = [
        'id'              => (int)$row['id'],
        'nama_produk'     => (string)$row['nama_produk'],
        'nama_singkat'    => ringkasNamaProduk((string)$row['nama_produk']),
        'kategori'        => $kategoriItem,
        'icon'            => kategoriIcon($kategoriItem),
        'kondisi'         => $kondisiItem,
        'kondisi_classes' => kondisiBadgeClasses($kondisiItem),
        'status_label'    => 'Tersedia di Katalog',
        'estimasi'        => (int)$row['harga'],
        'stok'            => max(1, (int)$row['stok']),
        'foto'            => $fotoItem,
    ];
    $katalogSaya[] = $entry;
    $katalogById[$entry['id']] = $entry;
}

// Tentukan bundle barang terpilih awal (default 1 barang pertama, atau old input pasca validasi error)
$initialBundle = [];
if (!empty($oldInput['items_ditawarkan']) && is_array($oldInput['items_ditawarkan'])) {
    foreach ($oldInput['items_ditawarkan'] as $ob) {
        $pid = (int)($ob['id_produk'] ?? 0);
        if (isset($katalogById[$pid]) && count($initialBundle) < BARTER_MAX_ITEMS_PER_SIDE) {
            $maxStok = (int)$katalogById[$pid]['stok'];
            $initialBundle[] = [
                'id_produk' => $pid,
                'kuantitas' => min($maxStok, max(1, (int)($ob['kuantitas'] ?? 1))),
            ];
        }
    }
}
if (empty($initialBundle) && !empty($katalogSaya)) {
    $initialBundle[] = [
        'id_produk' => (int)$katalogSaya[0]['id'],
        'kuantitas' => 1,
    ];
}

$biayaLayananEscrow = 5000;
$selectedEstimasi = 0;
foreach ($initialBundle as $ib) {
    $selectedEstimasi += (int)($katalogById[$ib['id_produk']]['estimasi'] ?? 0) * (int)$ib['kuantitas'];
}
$hasInitialSelection = !empty($initialBundle);
$rawSelisihTambah = max(0, $targetProduk['harga'] - $selectedEstimasi);
$rawSelisihMinta  = max(0, $selectedEstimasi - $targetProduk['harga']);
$saranTambahAwal  = $rawSelisihTambah > 0 ? max(1000, (int)(round($rawSelisihTambah / 1000) * 1000)) : 0;
$saranMintaAwal   = $rawSelisihMinta > 0 ? max(1000, (int)(round($rawSelisihMinta / 1000) * 1000)) : 0;

if (!$hasInitialSelection || $selectedEstimasi === (int)$targetProduk['harga']) {
    $recommendedTipe = 'murni';
} elseif ($selectedEstimasi < (int)$targetProduk['harga']) {
    $recommendedTipe = 'tambah_uang';
} else {
    $recommendedTipe = 'minta_uang';
}

$initialTipe = isset($oldInput['tipe_penyesuaian']) && in_array($oldInput['tipe_penyesuaian'], ['murni', 'tambah_uang', 'minta_uang'], true)
    ? (string)$oldInput['tipe_penyesuaian']
    : $recommendedTipe;

$saranSelisihAwal = $initialTipe === 'minta_uang' ? $saranMintaAwal : $saranTambahAwal;

$initialNominal = array_key_exists('nominal_tambahan', $oldInput)
    ? (int)$oldInput['nominal_tambahan']
    : ($initialTipe === 'tambah_uang' ? $saranTambahAwal : ($initialTipe === 'minta_uang' ? $saranMintaAwal : 0));

$defaultCatatan = isset($oldInput['catatan_penjual']) ? (string)$oldInput['catatan_penjual'] : '';
$estimasiBayarCheckout = ($initialTipe === 'tambah_uang' ? $initialNominal : 0) + $biayaLayananEscrow;

// Cek apakah pembeli sedang dalam masa jeda 30 menit pasca barter ditolak pada toko penjual ini
$cooldownBarterMenit = 0;
$stmtCooldownInfo = $db->prepare("
    SELECT TIMESTAMPDIFF(SECOND, b.updated_at, NOW()) AS elapsed_detik
    FROM barter b
    INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
    WHERE b.id_pembeli = ?
      AND p_inc.id_penjual = ?
      AND b.status = 'ditolak'
    ORDER BY b.updated_at DESC, b.id DESC
    LIMIT 1
");
$stmtCooldownInfo->execute([$userId, $targetProduk['id_penjual']]);
$elapsedCol = $stmtCooldownInfo->fetchColumn();
if ($elapsedCol !== false) {
    $elapsedSec = max(0, (int)$elapsedCol);
    $sisaDetik  = min(1800, max(0, 1800 - $elapsedSec));
    if ($sisaDetik > 0) {
        $cooldownBarterMenit = max(1, min(30, (int)ceil($sisaDetik / 60)));
    }
}

// Cek apakah pembeli sudah punya sesi barter aktif pada toko ini (informasi awal sebelum submit)
$existingActiveStoreBarterId = 0;
$stmtStoreActive = $db->prepare("
    SELECT b.id
    FROM barter b
    INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
    WHERE b.id_pembeli = ?
      AND p_inc.id_penjual = ?
      AND b.status IN ('pending', 'counter_offer')
    ORDER BY b.id DESC
    LIMIT 1
");
$stmtStoreActive->execute([$userId, $targetProduk['id_penjual']]);
$existingActiveStoreBarterId = (int)($stmtStoreActive->fetchColumn() ?: 0);
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Ajukan Barter | Loot-E</title>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <link rel="apple-touch-icon" href="assets/logo.png">

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <script src="https://unpkg.com/@phosphor-icons/web" defer></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        ye: '#FFC914',
                        ch: '#272727',
                        brand: {
                            yellow: '#FFC914',
                            dark: '#272727',
                            footer: '#272727',
                            bg: '#F4F5F7'
                        }
                    },
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif']
                    }
                }
            }
        };
    </script>

    <style>
        :root {
            --brand-yellow: #FFC914;
            --brand-dark: #272727;
        }

        a[href],
        button:not(:disabled),
        label[for],
        label:has(input[type="radio"]) {
            cursor: pointer;
        }

        button:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        textarea:focus-visible,
        label:has(input[type="radio"]:focus-visible) {
            outline: 2px solid var(--brand-dark);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(39, 39, 39, 0.56);
        }

        .barter-radio {
            appearance: none;
            -webkit-appearance: none;
            width: 18px;
            height: 18px;
            border-radius: 9999px;
            border: 1.5px solid #9CA3AF;
            background-color: #FFFFFF;
            display: inline-grid;
            place-content: center;
            flex-shrink: 0;
            transition: border-color 0.15s ease, background-color 0.15s ease;
        }

        .barter-radio::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 9999px;
            background-color: #FFFFFF;
            transform: scale(0);
            transition: transform 0.12s ease;
        }

        .barter-radio:checked {
            border-color: #272727;
            background-color: #272727;
        }

        .barter-radio:checked::before {
            transform: scale(1);
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body class="bg-[#F4F5F7] font-sans text-[#272727] antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-7 sm:py-9">

        <!-- Header & Navigasi Balik -->
        <header class="mb-6">
            <a href="<?= htmlspecialchars($returnDetailUrl, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-[#272727] transition mb-1.5">
                <i class="ph ph-arrow-left text-sm" aria-hidden="true"></i>
                <span>Kembali ke Detail Produk</span>
            </a>
            <h1 class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                Ajukan Barter
            </h1>
            <p class="text-xs sm:text-sm text-gray-500 mt-1">
                Tukarkan barang milikmu dengan produk yang kamu inginkan dengan jaminan escrow penuh.
            </p>
        </header>

        <?php if ($flash && !empty($flash['message'])): ?>
            <div role="alert" class="mb-5 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-sm text-xs sm:text-sm font-medium flex items-start gap-2.5">
                <i class="ph-fill ph-warning-circle text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                <span><?= htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php elseif ($existingActiveStoreBarterId > 0): ?>
            <div role="status" class="mb-5 bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded-sm text-xs sm:text-sm font-medium flex flex-wrap items-center justify-between gap-2.5">
                <span class="inline-flex items-start gap-2">
                    <i class="ph-fill ph-info text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                    <span>Kamu masih memiliki sesi barter aktif dengan toko <strong><?= htmlspecialchars($targetProduk['toko'], ENT_QUOTES, 'UTF-8') ?></strong>. Maksimal 1 sesi barter aktif per toko agar bundle tidak tumpang tindih.</span>
                </span>
                <a href="status_barter.php?id=<?= (int)$existingActiveStoreBarterId ?>"
                    class="inline-flex items-center gap-1 px-3 py-1.5 bg-[#272727] text-white text-xs font-bold rounded-sm hover:bg-black transition">
                    <span>Lanjutkan Sesi Aktif</span>
                </a>
            </div>
        <?php elseif ($cooldownBarterMenit > 0): ?>
            <div role="status" class="mb-5 bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded-sm text-xs sm:text-sm font-medium flex items-start gap-2.5">
                <i class="ph-fill ph-clock text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                <span>Pengajuan barter sebelumnya di toko ini baru ditolak. Tunggu <?= (int)$cooldownBarterMenit ?> menit lagi sebelum mengirim pengajuan barter baru.</span>
            </div>
        <?php endif; ?>

        <!-- Section 1: Barang yang Ingin Kamu Dapatkan -->
        <section aria-labelledby="heading-target-product" class="bg-white border border-gray-200/90 shadow-2xs mb-5">
            <div class="px-5 sm:px-6 py-3.5 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="w-4 h-4 rounded-full bg-[#FEF3C7] text-[#B45309] inline-flex items-center justify-center shrink-0" aria-hidden="true">
                        <i class="ph-fill ph-target text-xs"></i>
                    </span>
                    <h2 id="heading-target-product" class="text-[11px] font-bold uppercase tracking-wider text-gray-600">
                        Barang yang Ingin Kamu Dapatkan
                    </h2>
                </div>
                <span class="text-[11px] font-medium text-gray-600">
                    ID Listing: <strong class="font-semibold text-[#272727]"><?= htmlspecialchars($targetProduk['kode_listing'], ENT_QUOTES, 'UTF-8') ?></strong>
                </span>
            </div>

            <div class="px-5 sm:px-6 py-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="flex items-start sm:items-center gap-4 min-w-0">
                    <div class="w-20 h-20 sm:w-[88px] sm:h-[88px] bg-[#F1F2F4] border border-gray-300 rounded-sm shrink-0 flex items-center justify-center overflow-hidden">
                        <?php if ($targetProduk['foto'] !== ''): ?>
                            <img src="<?= htmlspecialchars($targetProduk['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars($targetProduk['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                width="88" height="88"
                                class="w-full h-full object-contain" />
                        <?php else: ?>
                            <i class="ph <?= htmlspecialchars(kategoriIcon($targetProduk['kategori']), ENT_QUOTES, 'UTF-8') ?> text-3xl text-gray-500" aria-hidden="true"></i>
                        <?php endif; ?>
                    </div>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses($targetProduk['kondisi']), ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($targetProduk['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>

                        <h3 class="text-sm sm:text-base font-bold text-[#272727] mt-1.5 leading-snug">
                            <?= htmlspecialchars($targetProduk['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                        </h3>

                        <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-600">
                            <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                                <i class="ph ph-storefront text-sm text-gray-600" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($targetProduk['toko'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                            <span class="text-gray-400" aria-hidden="true">&bull;</span>
                            <span class="inline-flex items-center gap-1 text-gray-600">
                                <i class="ph ph-map-pin text-sm text-gray-500" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($targetProduk['kota'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                        </div>
                    </div>
                </div>

                <div class="sm:text-right shrink-0 border-t sm:border-t-0 border-gray-100 pt-3 sm:pt-0">
                    <p class="text-[11px] font-medium text-gray-600">Harga Asli Produk</p>
                    <p class="text-xl sm:text-[22px] font-extrabold text-[#272727] tracking-tight mt-0.5 tabular-nums">
                        <?= htmlspecialchars(formatRupiah($targetProduk['harga']), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-[11px] text-gray-600 mt-0.5">Belum termasuk ongkir</p>
                </div>
            </div>
        </section>

        <!-- Form Utama: 2 Kolom (Kiri 8 kolom, Kanan 4 kolom) -->
        <form id="form-ajukan-barter"
            method="POST"
            action="form_barter.php?id=<?= (int)$targetProduk['id'] ?>"
            novalidate
            class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="id_produk_diincar" value="<?= (int)$targetProduk['id'] ?>" />
            <input type="hidden" id="input-id-produk-ditawarkan" name="id_produk_ditawarkan" value="<?= $hasInitialSelection ? (int)$initialBundle[0]['id_produk'] : '' ?>" />
            <input type="hidden" id="input-items-ditawarkan-json" name="items_ditawarkan_json" value="<?= htmlspecialchars((string)json_encode($initialBundle), ENT_QUOTES, 'UTF-8') ?>" />

            <!-- Kolom Kiri: Langkah 1, 2, 3 -->
            <div class="lg:col-span-8 space-y-5">

                <!-- Kartu 1: Barang yang Akan Kamu Tukarkan -->
                <section aria-labelledby="heading-step-1" class="bg-white border border-gray-200/90 p-5 sm:p-6 shadow-2xs">
                    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <span class="w-5 h-5 rounded-full bg-[#272727] text-white text-[11px] font-bold inline-flex items-center justify-center shrink-0" aria-hidden="true">1</span>
                                <h2 id="heading-step-1" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Barang yang Akan Kamu Tukarkan
                                </h2>
                            </div>
                            <p class="text-xs text-gray-600 mt-1">
                                Pilih 1 hingga maksimal 3 produk berbeda dari Katalog Saya (boleh atur jumlah unit sesuai stok untuk menyeimbangkan nilai).
                            </p>
                        </div>

                        <span id="badge-selected-count" class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight bg-gray-100 text-gray-700 border border-gray-200/80 rounded-[3px] shrink-0 tabular-nums">
                            <?= $hasInitialSelection ? (count($initialBundle) . '/3 Produk Dipilih') : 'Belum Dipilih' ?>
                        </span>
                    </div>

                    <!-- Pesan Error Validasi Barang (Hidden by default) -->
                    <div id="error-selected-item" role="alert" class="hidden mb-3 bg-red-50 border border-red-200 text-red-800 px-3.5 py-2.5 rounded-sm text-xs font-medium flex items-center gap-2">
                        <i class="ph-fill ph-warning-circle text-sm shrink-0" aria-hidden="true"></i>
                        <span>Pilih minimal satu barang dari katalogmu sebelum mengirim permintaan barter.</span>
                    </div>

                    <!-- State: Daftar Barang Terpilih (Multi-item Bundle hingga 3 Produk) -->
                    <div id="selected-item-card" class="<?= $hasInitialSelection ? '' : 'hidden ' ?>space-y-3">
                        <div id="selected-items-list" class="space-y-2.5"></div>

                        <div class="pt-1 flex flex-wrap items-center justify-between gap-2.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <button type="button" id="btn-ganti-barang"
                                    class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-[#272727] bg-white border border-gray-300 rounded-sm hover:bg-gray-50 active:scale-[0.98] transition min-h-[38px]">
                                    <i class="ph-bold ph-plus text-sm" aria-hidden="true"></i>
                                    <span id="btn-ganti-barang-label">Tambah / Atur Barang</span>
                                </button>
                                <button type="button" id="btn-kosongkan-barang"
                                    class="inline-flex items-center justify-center gap-1 px-2.5 py-2 text-[11px] font-medium text-gray-600 hover:text-red-700 transition min-h-[38px]">
                                    <i class="ph ph-trash text-xs" aria-hidden="true"></i>
                                    <span>Kosongkan Semua</span>
                                </button>
                            </div>
                            <p class="text-xs text-gray-600">
                                Total Nilai Bundle:
                                <strong id="selected-bundle-total" class="font-extrabold text-[#272727] tabular-nums">
                                    <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>
                                </strong>
                            </p>
                        </div>
                    </div>

                    <!-- State: Empty (Belum Ada Barang Dipilih) -->
                    <div id="empty-item-card" class="<?= $hasInitialSelection ? 'hidden ' : '' ?>border border-dashed border-gray-300 bg-[#FAFAFA] p-6 text-center">
                        <div class="w-10 h-10 mx-auto rounded-full bg-gray-100 text-gray-600 flex items-center justify-center mb-2.5" aria-hidden="true">
                            <i class="ph ph-package text-xl"></i>
                        </div>
                        <p class="text-sm font-bold text-[#272727]">
                            <?= empty($katalogSaya) ? 'Katalog produkmu masih kosong' : 'Belum ada barang yang dipilih' ?>
                        </p>
                        <p class="text-xs text-gray-600 mt-1 max-w-sm mx-auto">
                            <?php if (empty($katalogSaya)): ?>
                                <?= $currentUser['is_verified'] === 1
                                    ? 'Unggah minimal satu produk aktif ke Katalog Saya terlebih dahulu untuk mengajukan barter.'
                                    : 'Verifikasi akun sebagai seller dan unggah produk ke Katalog Saya terlebih dahulu untuk mengajukan barter.' ?>
                            <?php else: ?>
                                Pilih 1 sampai 3 produk aktif dari Katalog Saya untuk ditawarkan dalam transaksi barter ini.
                            <?php endif; ?>
                        </p>
                        <?php if (empty($katalogSaya)): ?>
                            <a href="<?= $currentUser['is_verified'] === 1 ? 'upload_produk.php' : 'verifikasi_akun.php' ?>"
                                id="btn-pilih-dari-katalog"
                                class="mt-3.5 inline-flex items-center justify-center gap-1.5 px-4 py-2.5 text-xs font-bold text-[#272727] bg-brand-yellow hover:bg-[#eab308] active:scale-[0.98] rounded-sm transition min-h-[40px]">
                                <i class="ph-bold ph-plus text-sm" aria-hidden="true"></i>
                                <span><?= $currentUser['is_verified'] === 1 ? 'Upload Produk ke Katalog' : 'Verifikasi Akun Seller' ?></span>
                            </a>
                        <?php else: ?>
                            <button type="button" id="btn-pilih-dari-katalog"
                                class="mt-3.5 inline-flex items-center justify-center gap-1.5 px-4 py-2.5 text-xs font-bold text-[#272727] bg-brand-yellow hover:bg-[#eab308] active:scale-[0.98] rounded-sm transition min-h-[40px]">
                                <i class="ph-bold ph-plus text-sm" aria-hidden="true"></i>
                                <span>Pilih Barang dari Katalog</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Kartu 2: Penyesuaian Nilai Barter -->
                <section aria-labelledby="heading-step-2" class="bg-white border border-gray-200/90 p-5 sm:p-6 shadow-2xs">
                    <div class="mb-4">
                        <div class="flex items-center gap-2.5">
                            <span class="w-5 h-5 rounded-full bg-[#272727] text-white text-[11px] font-bold inline-flex items-center justify-center shrink-0" aria-hidden="true">2</span>
                            <h2 id="heading-step-2" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                Penyesuaian Nilai Barter
                            </h2>
                        </div>
                        <p class="text-xs text-gray-600 mt-1">
                            Sesuaikan selisih harga secara dua arah: tukar setara, kamu menambah uang, atau minta penjual menambah uang melalui Rekber.
                        </p>
                    </div>

                    <fieldset class="space-y-3">
                        <legend class="sr-only">Pilihan penyesuaian nilai barter</legend>

                        <!-- Opsi 1: Hanya Tukar Barang -->
                        <div id="option-card-murni" class="border <?= $initialTipe === 'murni' ? 'border-[#FACC15] bg-[#FFFDF2]' : 'border-gray-200 bg-white' ?> p-4 transition-colors">
                            <div class="flex items-start justify-between gap-3">
                                <label for="opsi-tukar-murni" class="flex items-start gap-3 flex-1">
                                    <input type="radio" id="opsi-tukar-murni" name="tipe_penyesuaian" value="murni" <?= $initialTipe === 'murni' ? 'checked' : '' ?> class="barter-radio mt-0.5" />
                                    <span class="block">
                                        <span class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                                            Hanya Tukar Barang (Tanpa Tambah Uang)
                                        </span>
                                        <span class="block text-xs text-gray-600 mt-0.5">
                                            Tukar barang tanpa tambahan dana tunai. Masing-masing pihak hanya membayar ongkir dan proteksi Rekber.
                                        </span>
                                    </span>
                                </label>
                                <span id="rec-badge-murni" class="<?= $recommendedTipe === 'murni' ? 'inline-flex ' : 'hidden ' ?>items-center px-2 py-0.5 text-[10px] font-semibold leading-tight bg-[#FFF8E1] text-[#92400E] border border-amber-200/70 rounded-[3px] shrink-0">
                                    Rekomendasi
                                </span>
                            </div>
                        </div>

                        <!-- Opsi 2: Saya Bersedia Menambahkan Uang -->
                        <div id="option-card-tambah" class="border <?= $initialTipe === 'tambah_uang' ? 'border-[#FACC15] bg-[#FFFDF2]' : 'border-gray-200 bg-white' ?> p-4 transition-colors">
                            <div class="flex items-start justify-between gap-3">
                                <label for="opsi-tambah-uang" class="flex items-start gap-3 flex-1">
                                    <input type="radio" id="opsi-tambah-uang" name="tipe_penyesuaian" value="tambah_uang" <?= $initialTipe === 'tambah_uang' ? 'checked' : '' ?> class="barter-radio mt-0.5" />
                                    <span class="block">
                                        <span class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                                            Saya Bersedia Menambahkan Uang
                                        </span>
                                        <span class="block text-xs text-gray-600 mt-0.5">
                                            Cocok saat nilai barangmu lebih rendah. Dana tambahanmu ditahan aman di Rekber Loot-E.
                                        </span>
                                    </span>
                                </label>
                                <span id="rec-badge-tambah" class="<?= $recommendedTipe === 'tambah_uang' ? 'inline-flex ' : 'hidden ' ?>items-center px-2 py-0.5 text-[10px] font-semibold leading-tight bg-[#FFF8E1] text-[#92400E] border border-amber-200/70 rounded-[3px] shrink-0">
                                    Rekomendasi
                                </span>
                            </div>
                        </div>

                        <!-- Opsi 3: Minta Penjual Menambahkan Uang -->
                        <div id="option-card-minta" class="border <?= $initialTipe === 'minta_uang' ? 'border-[#FACC15] bg-[#FFFDF2]' : 'border-gray-200 bg-white' ?> p-4 transition-colors">
                            <div class="flex items-start justify-between gap-3">
                                <label for="opsi-minta-uang" class="flex items-start gap-3 flex-1">
                                    <input type="radio" id="opsi-minta-uang" name="tipe_penyesuaian" value="minta_uang" <?= $initialTipe === 'minta_uang' ? 'checked' : '' ?> class="barter-radio mt-0.5" />
                                    <span class="block">
                                        <span class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                                            Minta Penjual Menambahkan Uang
                                        </span>
                                        <span class="block text-xs text-gray-600 mt-0.5">
                                            Cocok saat nilai barang katalogmu lebih tinggi. Jika disetujui, penjual menyetor dana tambahan ke Rekber sebelum pengiriman dimulai.
                                        </span>
                                    </span>
                                </label>
                                <span id="rec-badge-minta" class="<?= $recommendedTipe === 'minta_uang' ? 'inline-flex ' : 'hidden ' ?>items-center px-2 py-0.5 text-[10px] font-semibold leading-tight bg-[#FFF8E1] text-[#92400E] border border-amber-200/70 rounded-[3px] shrink-0">
                                    Rekomendasi
                                </span>
                            </div>
                        </div>

                        <!-- Input Nominal Penyesuaian (Aktif untuk Tambah Uang maupun Minta Uang) -->
                        <div id="nominal-input-wrapper" class="<?= in_array($initialTipe, ['tambah_uang', 'minta_uang'], true) ? '' : 'hidden ' ?>border border-gray-200 bg-[#FAFAFA] p-4">
                            <label id="label-nominal-tambahan" for="input-nominal-tambahan" class="block text-xs font-bold text-[#272727] mb-1.5">
                                <?= $initialTipe === 'minta_uang' ? 'Nominal Uang yang Diminta dari Penjual (Rp)' : 'Nominal Uang yang Kamu Tambahkan (Rp)' ?>
                            </label>
                            <div class="flex items-center max-w-sm bg-white border border-gray-300 rounded-sm focus-within:border-[#272727] focus-within:ring-2 focus-within:ring-brand-yellow/40 transition">
                                <span class="pl-3 pr-2 text-xs font-bold text-gray-600 select-none" aria-hidden="true">Rp</span>
                                <input type="text"
                                    id="input-nominal-tambahan"
                                    name="nominal_tambahan"
                                    inputmode="numeric"
                                    autocomplete="off"
                                    placeholder="Kelipatan 1.000, contoh: 250.000"
                                    value="<?= $initialNominal > 0 ? number_format($initialNominal, 0, ',', '.') : '' ?>"
                                    aria-describedby="hint-saran-selisih"
                                    class="w-full py-2.5 pr-3 text-sm font-bold text-[#272727] bg-transparent focus:outline-none tabular-nums" />
                            </div>
                            <div id="round-helper-box" class="hidden mt-2 flex flex-wrap items-center gap-2 text-[11px] text-amber-900 bg-amber-50 border border-amber-200 px-3 py-1.5 rounded-sm max-w-sm">
                                <span>Nominal wajib kelipatan Rp 1.000.</span>
                                <button type="button" id="btn-bulatkan-ribuan" class="font-bold text-[#272727] underline hover:no-underline">
                                    Bulatkan
                                </button>
                            </div>
                            <p id="error-nominal-tambahan" role="alert" class="hidden mt-1.5 text-[11px] font-semibold text-red-700">
                                Masukkan nominal kelipatan Rp 1.000 (minimal Rp 1.000), atau pilih opsi Hanya Tukar Barang.
                            </p>
                            <p id="hint-saran-selisih" class="mt-2 flex flex-wrap items-center gap-1.5 text-[11px] text-gray-600">
                                <i class="ph ph-info text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                                <span>
                                    Saran selisih harga:
                                    <button type="button" id="btn-terapkan-saran" class="font-bold text-[#272727] hover:underline">
                                        <?= htmlspecialchars(formatRupiah($saranSelisihAwal), ENT_QUOTES, 'UTF-8') ?>
                                    </button>
                                    <span id="hint-saran-detail"></span>
                                </span>
                            </p>
                        </div>
                    </fieldset>
                </section>

                <!-- Kartu 3: Catatan untuk Penjual (Opsional) -->
                <section aria-labelledby="heading-step-3" class="bg-white border border-gray-200/90 p-5 sm:p-6 shadow-2xs">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-3">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <span class="w-5 h-5 rounded-full bg-[#272727] text-white text-[11px] font-bold inline-flex items-center justify-center shrink-0" aria-hidden="true">3</span>
                                <label id="heading-step-3" for="catatan-penjual" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Catatan untuk Penjual (Opsional)
                                </label>
                            </div>
                            <p class="text-xs text-gray-600 mt-1">
                                Jelaskan detail fisik barang milikmu, masa garansi sisa, atau waktu pengiriman yang kamu harapkan.
                            </p>
                        </div>

                        <span id="catatan-counter" class="text-[11px] font-medium text-gray-600 shrink-0 tabular-nums">
                            <?= mb_strlen($defaultCatatan) ?>/300 karakter
                        </span>
                    </div>

                    <textarea id="catatan-penjual"
                        name="catatan_penjual"
                        rows="4"
                        maxlength="300"
                        placeholder="Contoh: Barang mulus pemakaian pribadi, dus lengkap, siap kirim hari ini..."
                        class="w-full border border-gray-300 rounded-sm p-3.5 text-xs sm:text-[13px] text-[#272727] placeholder:text-gray-500 focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/40 resize-y leading-relaxed"><?= htmlspecialchars($defaultCatatan, ENT_QUOTES, 'UTF-8') ?></textarea>
                </section>
            </div>

            <!-- Kolom Kanan: Ringkasan Barter & Rekber Protection -->
            <aside aria-labelledby="heading-ringkasan" class="lg:col-span-4 lg:sticky lg:top-24">
                <div class="bg-white border border-gray-200/90 shadow-2xs overflow-hidden">
                    <div class="p-5 sm:p-6">
                        <h2 id="heading-ringkasan" class="text-base font-bold text-[#272727] pb-3.5 border-b border-gray-100">
                            Ringkasan Barter
                        </h2>

                        <!-- Perbandingan 2 Barang -->
                        <div class="mt-4">
                            <div class="bg-[#F4F5F7] p-3.5 rounded-sm">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-600">
                                    Barang yang Kamu Inginkan
                                </p>
                                <p class="text-xs font-bold text-[#272727] mt-1 leading-snug">
                                    <?= htmlspecialchars($targetProduk['nama_singkat'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <div class="mt-1.5 flex items-center justify-between gap-2 text-[11px]">
                                    <span class="text-gray-600">Nilai Listing:</span>
                                    <strong class="font-bold text-[#272727] tabular-nums">
                                        <?= htmlspecialchars(formatRupiah($targetProduk['harga']), ENT_QUOTES, 'UTF-8') ?>
                                    </strong>
                                </div>
                            </div>

                            <div class="my-2.5 flex justify-center" aria-hidden="true">
                                <span class="w-7 h-7 rounded-md bg-brand-yellow text-[#272727] inline-flex items-center justify-center shadow-2xs">
                                    <i class="ph-bold ph-arrows-down-up text-xs"></i>
                                </span>
                            </div>

                            <div class="bg-[#F4F5F7] p-3.5 rounded-sm">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-600">
                                    Barang yang Kamu Tawarkan
                                </p>
                                <div id="summary-offer-list" class="mt-1 space-y-1">
                                    <p id="summary-offer-name" class="text-xs font-bold text-[#272727] leading-snug">
                                        <?= $hasInitialSelection ? htmlspecialchars($katalogById[$initialBundle[0]['id_produk']]['nama_singkat'] ?? '', ENT_QUOTES, 'UTF-8') : 'Belum ada barang dipilih' ?>
                                    </p>
                                </div>
                                <div class="mt-1.5 flex items-center justify-between gap-2 text-[11px]">
                                    <span class="text-gray-600">Total Estimasi:</span>
                                    <strong id="summary-offer-value" class="font-bold text-[#272727] tabular-nums">
                                        <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>
                                    </strong>
                                </div>
                            </div>
                        </div>

                        <!-- Rincian Nilai -->
                        <div class="mt-4 pt-4 border-t border-gray-100 space-y-2.5 text-xs">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-gray-600">Nilai Barang Tawaran</span>
                                <span id="summary-row-barang" class="font-bold text-[#272727] tabular-nums">
                                    <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span id="summary-label-tambahan" class="text-gray-600">Penyesuaian Dana</span>
                                <span id="summary-row-tambahan" class="font-bold text-[#272727] tabular-nums">
                                    <?= htmlspecialchars(formatRupiah($initialNominal), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span class="text-gray-600">Biaya Layanan Rekber (per sisi)</span>
                                <span class="font-bold text-[#272727] tabular-nums">
                                    <?= htmlspecialchars(formatRupiah($biayaLayananEscrow), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                        </div>

                        <!-- Estimasi Bayar Kamu di Checkout -->
                        <div class="mt-4 pt-3.5 border-t border-gray-100 flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-xs font-bold text-[#272727]">Estimasi Bayar di Checkout</p>
                                <p id="summary-total-sub" class="text-[11px] text-gray-600 leading-snug mt-0.5">
                                    <?= ($initialTipe === 'tambah_uang' && $initialNominal > 0)
                                        ? 'Tambah dana + layanan Rekber (belum ongkir & proteksi Rp 2.000)'
                                        : (($initialTipe === 'minta_uang' && $initialNominal > 0)
                                            ? ('Layanan Rekber (penjual setor ' . formatRupiah($initialNominal) . ', belum ongkir & proteksi)')
                                            : 'Hanya layanan Rekber (belum ongkir & proteksi Rp 2.000)') ?>
                                </p>
                            </div>
                            <p id="summary-total-value" class="text-lg sm:text-xl font-extrabold text-[#272727] tabular-nums shrink-0">
                                <?= htmlspecialchars(formatRupiah($estimasiBayarCheckout), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <!-- Status Keseimbangan Penawaran -->
                        <div id="summary-balance-box" aria-live="polite" class="mt-4 bg-[#F4F5F7] p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-gray-700 leading-relaxed">
                            <i id="summary-balance-icon" class="ph-fill ph-scales text-[#272727] text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                            <p id="summary-balance-text">
                                Nilai penawaran <strong class="text-[#272727]">seimbang</strong> dengan harga listing penjual.
                            </p>
                        </div>

                        <!-- Tombol Aksi -->
                        <div class="mt-4 space-y-2.5">
                            <button type="submit" id="btn-submit-barter"
                                class="w-full py-3 px-4 bg-brand-yellow hover:bg-[#eab308] active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-bold rounded-sm inline-flex items-center justify-center gap-2 transition min-h-[44px]">
                                <i class="ph-fill ph-paper-plane-tilt text-sm" aria-hidden="true"></i>
                                <span id="btn-submit-label">Kirim Permintaan Barter</span>
                            </button>

                            <a href="<?= htmlspecialchars($returnDetailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                class="w-full py-2.5 px-4 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-semibold border border-gray-300 rounded-sm inline-flex items-center justify-center transition min-h-[44px]">
                                Batal
                            </a>
                        </div>

                        <p class="mt-4 text-center text-[11px] text-gray-600 leading-relaxed flex items-start justify-center gap-1.5">
                            <i class="ph ph-clock text-xs text-gray-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                            <span>
                                Setelah permintaan dikirim, penjual memiliki waktu <strong class="text-[#272727]">30 menit</strong> untuk merespons. Proses tawar-menawar belum mengunci stok hingga kesepakatan disetujui.
                            </span>
                        </p>
                    </div>

                    <!-- Blok Proteksi Rekber Loot-E -->
                    <div class="px-5 sm:px-6 py-4 bg-[#FEF9E7] border-t border-[#FDE68A]">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5">
                                <i class="ph-fill ph-shield-check text-[#272727] text-base shrink-0" aria-hidden="true"></i>
                                <h3 class="text-xs sm:text-[13px] font-bold text-[#272727]">Rekber Loot-E Protection</h3>
                            </div>
                            <span class="px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide bg-brand-yellow text-[#272727] rounded-[3px] shrink-0">
                                Aman
                            </span>
                        </div>

                        <p class="mt-2 text-[11px] text-gray-700 leading-relaxed">
                            Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                        </p>

                        <div class="mt-3 grid grid-cols-2 gap-2">
                            <div class="bg-white border border-amber-200/80 px-2.5 py-2 rounded-sm flex items-center gap-1.5 text-[10px] font-semibold text-[#272727]">
                                <i class="ph ph-lock-simple text-gray-700 text-xs shrink-0" aria-hidden="true"></i>
                                <span>Garansi Uang Kembali</span>
                            </div>
                            <div class="bg-white border border-amber-200/80 px-2.5 py-2 rounded-sm flex items-center gap-1.5 text-[10px] font-semibold text-[#272727]">
                                <i class="ph ph-calendar-check text-gray-700 text-xs shrink-0" aria-hidden="true"></i>
                                <span>Cek Fisik 2x24 Jam</span>
                            </div>
                        </div>
                    </div>
                </div>
            </aside>

        </form>
    </main>

    <!-- Modal Pilih / Atur Bundle Barang dari Katalog Saya -->
    <dialog id="modal-pilih-barang" aria-labelledby="modal-pilih-title"
        class="w-[calc(100%-2rem)] max-w-lg bg-white border border-gray-200 p-0 shadow-xl rounded-sm">
        <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
            <div>
                <h2 id="modal-pilih-title" class="text-sm sm:text-base font-bold text-[#272727]">
                    Pilih Barang dari Katalog Saya
                </h2>
                <p class="text-xs text-gray-600 mt-0.5">
                    Pilih 1 hingga maksimal 3 produk berbeda dari katalogmu untuk ditawarkan.
                </p>
            </div>
            <button type="button" id="btn-close-modal" aria-label="Tutup dialog pilih barang"
                class="w-9 h-9 inline-flex items-center justify-center rounded-sm text-gray-600 hover:bg-gray-100 hover:text-[#272727] transition shrink-0">
                <i class="ph-bold ph-x text-base" aria-hidden="true"></i>
            </button>
        </div>

        <div class="px-5 py-2.5 bg-[#FAFAFA] border-b border-gray-100 flex items-center justify-between gap-2 text-xs">
            <span class="text-gray-600">Jumlah produk dipilih:</span>
            <strong id="modal-selected-counter" class="text-[#272727] tabular-nums">0/3 Produk</strong>
        </div>

        <div class="p-5 space-y-2.5 max-h-[56vh] overflow-y-auto" id="modal-katalog-list">
            <?php if (empty($katalogSaya)): ?>
                <div class="text-center py-6">
                    <i class="ph ph-package text-3xl text-gray-400" aria-hidden="true"></i>
                    <p class="text-sm font-bold text-[#272727] mt-2">Belum ada produk tersedia di katalogmu</p>
                    <p class="text-xs text-gray-600 mt-1">
                        Pastikan kamu memiliki produk berstatus tersedia dengan stok lebih dari 0.
                    </p>
                </div>
            <?php else: ?>
                <?php foreach ($katalogSaya as $item): ?>
                    <button type="button"
                        data-item-id="<?= (int)$item['id'] ?>"
                        aria-pressed="false"
                        class="katalog-option w-full text-left border border-gray-200 hover:border-[#272727] bg-white p-3.5 rounded-sm flex items-center justify-between gap-3 transition">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="w-12 h-12 bg-[#F4F5F7] border border-gray-200 rounded-sm shrink-0 flex items-center justify-center overflow-hidden">
                                <?php if ($item['foto'] !== ''): ?>
                                    <img src="<?= htmlspecialchars($item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                        width="48" height="48"
                                        class="w-full h-full object-contain" />
                                <?php else: ?>
                                    <i class="ph <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> text-xl text-gray-600" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight rounded-[3px] <?= htmlspecialchars($item['kondisi_classes'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($item['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight rounded-[3px] bg-gray-100 text-gray-700 border border-gray-200">
                                        Stok: <?= (int)$item['stok'] ?>
                                    </span>
                                </div>
                                <p class="text-xs sm:text-sm font-bold text-[#272727] mt-1 truncate">
                                    <?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-[11px] text-gray-600 mt-0.5 tabular-nums">
                                    Harga Satuan: <strong class="text-[#272727]"><?= htmlspecialchars(formatRupiah($item['estimasi']), ENT_QUOTES, 'UTF-8') ?></strong>
                                </p>
                            </div>
                        </div>
                        <span class="katalog-check-icon text-xs font-bold text-[#272727] shrink-0 px-2.5 py-1 rounded-sm border border-gray-300 bg-white">
                            Pilih
                        </span>
                    </button>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="px-5 py-3.5 border-t border-gray-100 bg-[#FAFAFA] flex items-center justify-end gap-2">
            <button type="button" id="btn-cancel-modal"
                class="px-4 py-2 text-xs font-semibold text-[#272727] bg-white border border-gray-300 rounded-sm hover:bg-gray-50 transition min-h-[38px]">
                Selesai
            </button>
        </div>
    </dialog>

    <!-- Toast Notifikasi -->
    <div id="toast-barter" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden max-w-sm bg-[#272727] text-white border-l-4 border-brand-yellow px-4 py-3 rounded-sm text-xs font-medium shadow-lg">
    </div>

    <!-- Footer Global -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const TARGET_PRICE = <?= (int)$targetProduk['harga'] ?>;
            const BIAYA_LAYANAN = <?= (int)$biayaLayananEscrow ?>;
            const MAX_ITEMS = <?= (int)BARTER_MAX_ITEMS_PER_SIDE ?>;
            const CATALOG_ITEMS = <?= json_encode($katalogSaya, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
            const INITIAL_BUNDLE = <?= json_encode($initialBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

            const catalogById = {};
            CATALOG_ITEMS.forEach(function(item) {
                catalogById[Number(item.id)] = item;
            });

            let selectedBundle = [];
            if (Array.isArray(INITIAL_BUNDLE)) {
                INITIAL_BUNDLE.forEach(function(entry) {
                    const pid = Number(entry.id_produk || entry.id || 0);
                    const cat = catalogById[pid];
                    if (cat && selectedBundle.length < MAX_ITEMS && !selectedBundle.some(function(x) { return x.id_produk === pid; })) {
                        const qty = Math.min(Number(cat.stok || 1), Math.max(1, Number(entry.kuantitas || entry.qty || 1)));
                        selectedBundle.push({ id_produk: pid, kuantitas: qty });
                    }
                });
            }

            const form = document.getElementById('form-ajukan-barter');
            const hiddenOfferInput = document.getElementById('input-id-produk-ditawarkan');
            const hiddenBundleJsonInput = document.getElementById('input-items-ditawarkan-json');
            const badgeSelectedCount = document.getElementById('badge-selected-count');
            const errorSelectedItem = document.getElementById('error-selected-item');
            const selectedItemCard = document.getElementById('selected-item-card');
            const selectedItemsList = document.getElementById('selected-items-list');
            const selectedBundleTotal = document.getElementById('selected-bundle-total');
            const emptyItemCard = document.getElementById('empty-item-card');

            const btnGantiBarang = document.getElementById('btn-ganti-barang');
            const btnGantiBarangLabel = document.getElementById('btn-ganti-barang-label');
            const btnKosongkanBarang = document.getElementById('btn-kosongkan-barang');
            const btnPilihDariKatalog = document.getElementById('btn-pilih-dari-katalog');

            const radioMurni = document.getElementById('opsi-tukar-murni');
            const radioTambah = document.getElementById('opsi-tambah-uang');
            const radioMinta = document.getElementById('opsi-minta-uang');
            const optionCardMurni = document.getElementById('option-card-murni');
            const optionCardTambah = document.getElementById('option-card-tambah');
            const optionCardMinta = document.getElementById('option-card-minta');
            const recBadgeMurni = document.getElementById('rec-badge-murni');
            const recBadgeTambah = document.getElementById('rec-badge-tambah');
            const recBadgeMinta = document.getElementById('rec-badge-minta');

            const nominalWrapper = document.getElementById('nominal-input-wrapper');
            const labelNominal = document.getElementById('label-nominal-tambahan');
            const inputNominal = document.getElementById('input-nominal-tambahan');
            const roundHelperBox = document.getElementById('round-helper-box');
            const btnBulatkanRibuan = document.getElementById('btn-bulatkan-ribuan');
            const errorNominal = document.getElementById('error-nominal-tambahan');
            const btnTerapkanSaran = document.getElementById('btn-terapkan-saran');
            const hintSaranDetail = document.getElementById('hint-saran-detail');

            const textareaCatatan = document.getElementById('catatan-penjual');
            const catatanCounter = document.getElementById('catatan-counter');

            const summaryOfferList = document.getElementById('summary-offer-list');
            const summaryOfferValue = document.getElementById('summary-offer-value');
            const summaryRowBarang = document.getElementById('summary-row-barang');
            const summaryLabelTambahan = document.getElementById('summary-label-tambahan');
            const summaryRowTambahan = document.getElementById('summary-row-tambahan');
            const summaryTotalSub = document.getElementById('summary-total-sub');
            const summaryTotalValue = document.getElementById('summary-total-value');
            const summaryBalanceBox = document.getElementById('summary-balance-box');
            const summaryBalanceIcon = document.getElementById('summary-balance-icon');
            const summaryBalanceText = document.getElementById('summary-balance-text');

            const btnSubmit = document.getElementById('btn-submit-barter');
            const btnSubmitLabel = document.getElementById('btn-submit-label');

            const modal = document.getElementById('modal-pilih-barang');
            const modalSelectedCounter = document.getElementById('modal-selected-counter');
            const btnCloseModal = document.getElementById('btn-close-modal');
            const btnCancelModal = document.getElementById('btn-cancel-modal');
            const katalogButtons = document.querySelectorAll('.katalog-option');
            const toastEl = document.getElementById('toast-barter');

            let toastTimer = null;

            function formatRp(num) {
                const safe = Math.max(0, Math.round(Number(num) || 0));
                return 'Rp ' + safe.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function formatNumberDots(num) {
                const safe = Math.max(0, Math.round(Number(num) || 0));
                return safe.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function parseNominal(str) {
                const digits = String(str || '').replace(/[^\d]/g, '');
                return digits ? parseInt(digits, 10) : 0;
            }

            function showToast(msg) {
                if (!toastEl) return;
                toastEl.textContent = msg;
                toastEl.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 3800);
            }

            function getTotalOfferedValue() {
                return selectedBundle.reduce(function(sum, entry) {
                    const item = catalogById[entry.id_produk];
                    return sum + (item ? Number(item.estimasi || 0) * Number(entry.kuantitas || 1) : 0);
                }, 0);
            }

            function getTotalOfferedUnits() {
                return selectedBundle.reduce(function(sum, entry) {
                    return sum + Number(entry.kuantitas || 1);
                }, 0);
            }

            function getSelectedMode() {
                if (radioTambah && radioTambah.checked) return 'tambah_uang';
                if (radioMinta && radioMinta.checked) return 'minta_uang';
                return 'murni';
            }

            function roundToThousand(val) {
                if (val <= 0) return 0;
                return Math.max(1000, Math.round(val / 1000) * 1000);
            }

            function getSuggestedDiff(modeOverride) {
                const mode = modeOverride || getSelectedMode();
                if (selectedBundle.length === 0) return 0;
                const itemVal = getTotalOfferedValue();
                if (mode === 'minta_uang') {
                    const raw = Math.max(0, itemVal - TARGET_PRICE);
                    return raw > 0 ? roundToThousand(raw) : 0;
                }
                if (mode === 'tambah_uang') {
                    const raw = Math.max(0, TARGET_PRICE - itemVal);
                    return raw > 0 ? roundToThousand(raw) : 0;
                }
                return 0;
            }

            function syncRecommendationBadges() {
                const itemVal = selectedBundle.length > 0 ? getTotalOfferedValue() : TARGET_PRICE;
                const recMode = selectedBundle.length === 0 || itemVal === TARGET_PRICE
                    ? 'murni'
                    : (itemVal < TARGET_PRICE ? 'tambah_uang' : 'minta_uang');

                [
                    [recBadgeMurni, recMode === 'murni'],
                    [recBadgeTambah, recMode === 'tambah_uang'],
                    [recBadgeMinta, recMode === 'minta_uang']
                ].forEach(function(pair) {
                    const el = pair[0];
                    const show = pair[1];
                    if (!el) return;
                    el.classList.toggle('hidden', !show);
                    el.classList.toggle('inline-flex', show);
                });

                return recMode;
            }

            function highlightCard(card, active) {
                if (!card) return;
                card.classList.toggle('border-[#FACC15]', active);
                card.classList.toggle('bg-[#FFFDF2]', active);
                card.classList.toggle('border-gray-200', !active);
                card.classList.toggle('bg-white', !active);
            }

            function syncRoundHelper() {
                const mode = getSelectedMode();
                const val = parseNominal(inputNominal.value);
                if (mode !== 'murni' && val > 0 && val % 1000 !== 0) {
                    const rounded = roundToThousand(val);
                    if (btnBulatkanRibuan) {
                        btnBulatkanRibuan.textContent = 'Bulatkan ke ' + formatRp(rounded);
                        btnBulatkanRibuan.dataset.rounded = String(rounded);
                    }
                    if (roundHelperBox) roundHelperBox.classList.remove('hidden');
                } else if (roundHelperBox) {
                    roundHelperBox.classList.add('hidden');
                }
            }

            function syncOptionCards() {
                const mode = getSelectedMode();
                highlightCard(optionCardMurni, mode === 'murni');
                highlightCard(optionCardTambah, mode === 'tambah_uang');
                highlightCard(optionCardMinta, mode === 'minta_uang');

                if (mode === 'murni') {
                    nominalWrapper.classList.add('hidden');
                    if (errorNominal) errorNominal.classList.add('hidden');
                    if (roundHelperBox) roundHelperBox.classList.add('hidden');
                } else {
                    nominalWrapper.classList.remove('hidden');
                    if (labelNominal) {
                        labelNominal.textContent = mode === 'minta_uang'
                            ? 'Nominal Uang yang Diminta dari Penjual (Rp)'
                            : 'Nominal Uang yang Kamu Tambahkan (Rp)';
                    }
                    syncRoundHelper();
                }
                syncSuggestionHint();
            }

            function syncSuggestionHint() {
                const mode = getSelectedMode();
                const diff = getSuggestedDiff(mode);
                const itemVal = getTotalOfferedValue();
                btnTerapkanSaran.textContent = formatRp(diff);
                if (selectedBundle.length === 0) {
                    hintSaranDetail.textContent = '(Pilih barang katalog terlebih dahulu)';
                } else if (mode === 'minta_uang') {
                    hintSaranDetail.textContent = '(Total Bundlemu ' + formatRp(itemVal) + ' - Produk Penjual ' + formatRp(TARGET_PRICE) + ')';
                } else {
                    hintSaranDetail.textContent = '(Produk Penjual ' + formatRp(TARGET_PRICE) + ' - Total Bundlemu ' + formatRp(itemVal) + ')';
                }
            }

            function syncSummary() {
                const mode = getSelectedMode();
                const itemVal = getTotalOfferedValue();
                const nominal = mode !== 'murni' ? parseNominal(inputNominal.value) : 0;
                const checkoutEstimate = (mode === 'tambah_uang' ? nominal : 0) + BIAYA_LAYANAN;

                if (summaryOfferList) {
                    summaryOfferList.innerHTML = '';
                    if (selectedBundle.length === 0) {
                        const emptyP = document.createElement('p');
                        emptyP.className = 'text-xs font-bold text-[#272727] leading-snug';
                        emptyP.textContent = 'Belum ada barang dipilih';
                        summaryOfferList.appendChild(emptyP);
                    } else {
                        selectedBundle.forEach(function(entry) {
                            const item = catalogById[entry.id_produk];
                            if (!item) return;
                            const row = document.createElement('div');
                            row.className = 'flex items-start justify-between gap-2 text-xs';
                            const nm = document.createElement('span');
                            nm.className = 'font-bold text-[#272727] leading-snug';
                            nm.textContent = item.nama_singkat + (entry.kuantitas > 1 ? ' (x' + entry.kuantitas + ')' : '');
                            const pr = document.createElement('span');
                            pr.className = 'text-[11px] font-semibold text-gray-600 shrink-0 tabular-nums';
                            pr.textContent = formatRp(item.estimasi * entry.kuantitas);
                            row.appendChild(nm);
                            row.appendChild(pr);
                            summaryOfferList.appendChild(row);
                        });
                    }
                }

                summaryOfferValue.textContent = formatRp(itemVal);
                summaryRowBarang.textContent = formatRp(itemVal);
                summaryTotalValue.textContent = formatRp(checkoutEstimate);
                if (selectedBundleTotal) {
                    selectedBundleTotal.textContent = formatRp(itemVal);
                }

                if (mode === 'tambah_uang' && nominal > 0) {
                    if (summaryLabelTambahan) summaryLabelTambahan.textContent = 'Kamu Menambah Dana';
                    summaryRowTambahan.textContent = 'Kamu +' + formatRp(nominal);
                    summaryRowTambahan.className = 'px-1.5 py-0.5 bg-[#FFF8E1] text-[#92400E] border border-amber-300 font-bold rounded-sm tabular-nums';
                    summaryTotalSub.textContent = 'Tambah dana + layanan Rekber (belum ongkir & proteksi Rp 2.000)';
                } else if (mode === 'minta_uang' && nominal > 0) {
                    if (summaryLabelTambahan) summaryLabelTambahan.textContent = 'Penjual Menambah Dana';
                    summaryRowTambahan.textContent = 'Penjual +' + formatRp(nominal);
                    summaryRowTambahan.className = 'px-1.5 py-0.5 bg-emerald-50 text-emerald-800 border border-emerald-300 font-bold rounded-sm tabular-nums';
                    summaryTotalSub.textContent = 'Layanan Rekber (penjual setor ' + formatRp(nominal) + ', belum ongkir & proteksi)';
                } else {
                    if (summaryLabelTambahan) summaryLabelTambahan.textContent = 'Penyesuaian Dana';
                    summaryRowTambahan.textContent = 'Tukar Setara (Rp 0)';
                    summaryRowTambahan.className = 'font-bold text-[#272727] tabular-nums';
                    summaryTotalSub.textContent = 'Hanya layanan Rekber (belum ongkir & proteksi Rp 2.000)';
                }

                const sellerReceives = itemVal + (mode === 'tambah_uang' ? nominal : 0);
                const sellerGives = TARGET_PRICE + (mode === 'minta_uang' ? nominal : 0);

                if (selectedBundle.length === 0) {
                    summaryBalanceBox.className = 'mt-4 bg-amber-50 border border-amber-200 p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-amber-900 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-warning-circle text-amber-700 text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Pilih <strong class="text-amber-950">barang tawaran</strong> terlebih dahulu agar estimasi keseimbangan dapat dihitung.';
                } else if (sellerReceives === sellerGives) {
                    summaryBalanceBox.className = 'mt-4 bg-[#F4F5F7] p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-gray-700 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-scales text-[#272727] text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Nilai penawaran <strong class="text-[#272727]">seimbang</strong> dengan harga listing penjual.';
                } else if (sellerReceives < sellerGives) {
                    const kurang = sellerGives - sellerReceives;
                    summaryBalanceBox.className = 'mt-4 bg-amber-50 border border-amber-200 p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-amber-900 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-scales text-amber-800 text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Nilai bagi penjual terpaut <strong class="text-amber-950">' + formatRp(kurang) + ' di bawah</strong> harga listing. Kamu bisa tambah barang lain atau sesuaikan nominal uang.';
                } else {
                    const lebih = sellerReceives - sellerGives;
                    summaryBalanceBox.className = 'mt-4 bg-emerald-50 border border-emerald-200 p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-emerald-900 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-scales text-emerald-700 text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Penawaranmu <strong class="text-emerald-950">' + formatRp(lebih) + ' lebih menguntungkan</strong> bagi penjual dibanding harga listing.';
                }
            }

            function renderBundleRow(entry) {
                const item = catalogById[entry.id_produk];
                if (!item) return null;

                const row = document.createElement('div');
                row.className = 'border border-[#FACC15] bg-[#FFFDF2] p-3.5 rounded-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3';

                const left = document.createElement('div');
                left.className = 'flex items-start sm:items-center gap-3 min-w-0';

                const thumb = document.createElement('div');
                thumb.className = 'w-14 h-14 bg-white border border-gray-200 rounded-sm shrink-0 flex items-center justify-center overflow-hidden';
                if (item.foto) {
                    const img = document.createElement('img');
                    img.src = item.foto;
                    img.alt = item.nama_produk;
                    img.width = 56;
                    img.height = 56;
                    img.className = 'w-full h-full object-contain';
                    thumb.appendChild(img);
                } else {
                    const icon = document.createElement('i');
                    icon.className = 'ph ' + (item.icon || 'ph-package') + ' text-xl text-gray-500';
                    icon.setAttribute('aria-hidden', 'true');
                    thumb.appendChild(icon);
                }

                const info = document.createElement('div');
                info.className = 'min-w-0';

                const badges = document.createElement('div');
                badges.className = 'flex flex-wrap items-center gap-1.5';
                const bKondisi = document.createElement('span');
                bKondisi.className = 'inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight ' + (item.kondisi_classes || '');
                bKondisi.textContent = item.kondisi;
                const bStok = document.createElement('span');
                bStok.className = 'inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight bg-white text-gray-700 border border-gray-200';
                bStok.textContent = 'Stok: ' + item.stok;
                badges.appendChild(bKondisi);
                badges.appendChild(bStok);

                const title = document.createElement('h3');
                title.className = 'text-xs sm:text-sm font-bold text-[#272727] mt-1 leading-snug';
                title.textContent = item.nama_produk;

                const priceP = document.createElement('p');
                priceP.className = 'text-[11px] text-gray-600 mt-0.5 tabular-nums';
                priceP.textContent = formatRp(item.estimasi) + ' x ' + entry.kuantitas + ' = ';
                const subStrong = document.createElement('strong');
                subStrong.className = 'font-bold text-[#272727]';
                subStrong.textContent = formatRp(item.estimasi * entry.kuantitas);
                priceP.appendChild(subStrong);

                info.appendChild(badges);
                info.appendChild(title);
                info.appendChild(priceP);

                left.appendChild(thumb);
                left.appendChild(info);

                const controls = document.createElement('div');
                controls.className = 'flex items-center justify-between sm:justify-end gap-2.5 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-amber-200/70';

                const stepper = document.createElement('div');
                stepper.className = 'inline-flex items-center bg-white border border-gray-300 rounded-sm overflow-hidden';

                const btnMinus = document.createElement('button');
                btnMinus.type = 'button';
                btnMinus.disabled = entry.kuantitas <= 1;
                btnMinus.setAttribute('aria-label', 'Kurangi jumlah ' + item.nama_produk);
                btnMinus.className = 'w-8 h-8 inline-flex items-center justify-center text-sm font-bold text-[#272727] hover:bg-gray-100 disabled:opacity-40 transition';
                btnMinus.textContent = '-';
                btnMinus.addEventListener('click', function() {
                    if (entry.kuantitas > 1) {
                        entry.kuantitas -= 1;
                        renderSelectedBundle(true);
                    }
                });

                const qtySpan = document.createElement('span');
                qtySpan.className = 'min-w-[30px] text-center text-xs font-bold text-[#272727] tabular-nums select-none';
                qtySpan.textContent = String(entry.kuantitas);

                const btnPlus = document.createElement('button');
                btnPlus.type = 'button';
                btnPlus.disabled = entry.kuantitas >= item.stok;
                btnPlus.setAttribute('aria-label', 'Tambah jumlah ' + item.nama_produk);
                btnPlus.className = 'w-8 h-8 inline-flex items-center justify-center text-sm font-bold text-[#272727] hover:bg-gray-100 disabled:opacity-40 transition';
                btnPlus.textContent = '+';
                btnPlus.addEventListener('click', function() {
                    if (entry.kuantitas < item.stok) {
                        entry.kuantitas += 1;
                        renderSelectedBundle(true);
                    }
                });

                stepper.appendChild(btnMinus);
                stepper.appendChild(qtySpan);
                stepper.appendChild(btnPlus);

                const btnRemove = document.createElement('button');
                btnRemove.type = 'button';
                btnRemove.setAttribute('aria-label', 'Hapus ' + item.nama_produk + ' dari bundle');
                btnRemove.className = 'w-8 h-8 inline-flex items-center justify-center text-gray-500 hover:text-red-700 hover:bg-red-50 rounded-sm transition';
                const trashIcon = document.createElement('i');
                trashIcon.className = 'ph ph-trash text-sm';
                trashIcon.setAttribute('aria-hidden', 'true');
                btnRemove.appendChild(trashIcon);
                btnRemove.addEventListener('click', function() {
                    selectedBundle = selectedBundle.filter(function(x) { return x.id_produk !== entry.id_produk; });
                    renderSelectedBundle(selectedBundle.length > 0);
                });

                controls.appendChild(stepper);
                controls.appendChild(btnRemove);

                row.appendChild(left);
                row.appendChild(controls);
                return row;
            }

            function renderSelectedBundle(autoApplySuggestion) {
                hiddenOfferInput.value = selectedBundle.length > 0 ? String(selectedBundle[0].id_produk) : '';
                if (hiddenBundleJsonInput) {
                    hiddenBundleJsonInput.value = JSON.stringify(selectedBundle);
                }

                const totalJenis = selectedBundle.length;
                const totalUnit = getTotalOfferedUnits();

                if (totalJenis > 0) {
                    selectedItemCard.classList.remove('hidden');
                    emptyItemCard.classList.add('hidden');
                    errorSelectedItem.classList.add('hidden');
                    badgeSelectedCount.textContent = totalJenis + '/' + MAX_ITEMS + ' Produk' + (totalUnit > totalJenis ? ' (' + totalUnit + ' Unit)' : '');

                    if (selectedItemsList) {
                        selectedItemsList.innerHTML = '';
                        selectedBundle.forEach(function(entry) {
                            const rowEl = renderBundleRow(entry);
                            if (rowEl) selectedItemsList.appendChild(rowEl);
                        });
                    }

                    if (btnGantiBarangLabel) {
                        btnGantiBarangLabel.textContent = totalJenis >= MAX_ITEMS ? 'Atur Pilihan Barang (Maks. 3)' : 'Tambah / Atur Barang';
                    }

                    const recMode = syncRecommendationBadges();
                    if (autoApplySuggestion) {
                        if (recMode === 'minta_uang' && radioMinta) {
                            radioMinta.checked = true;
                        } else if (recMode === 'tambah_uang' && radioTambah) {
                            radioTambah.checked = true;
                        } else if (radioMurni) {
                            radioMurni.checked = true;
                        }
                        const diff = getSuggestedDiff(recMode);
                        inputNominal.value = diff > 0 ? formatNumberDots(diff) : '';
                        syncOptionCards();
                    }
                } else {
                    selectedItemCard.classList.add('hidden');
                    emptyItemCard.classList.remove('hidden');
                    badgeSelectedCount.textContent = 'Belum Dipilih';
                    if (selectedItemsList) selectedItemsList.innerHTML = '';
                    syncRecommendationBadges();
                }

                if (modalSelectedCounter) {
                    modalSelectedCounter.textContent = totalJenis + '/' + MAX_ITEMS + ' Produk';
                }

                katalogButtons.forEach(function(btn) {
                    const pid = Number(btn.dataset.itemId);
                    const isPicked = selectedBundle.some(function(x) { return x.id_produk === pid; });
                    const labelEl = btn.querySelector('.katalog-check-icon');
                    btn.setAttribute('aria-pressed', isPicked ? 'true' : 'false');
                    if (isPicked) {
                        btn.classList.remove('border-gray-200', 'bg-white');
                        btn.classList.add('border-[#FACC15]', 'bg-[#FFFDF2]');
                        if (labelEl) {
                            labelEl.textContent = 'Terpilih';
                            labelEl.className = 'katalog-check-icon text-xs font-bold text-[#272727] shrink-0 px-2.5 py-1 rounded-sm border border-[#272727] bg-brand-yellow';
                        }
                    } else {
                        btn.classList.remove('border-[#FACC15]', 'bg-[#FFFDF2]');
                        btn.classList.add('border-gray-200', 'bg-white');
                        if (labelEl) {
                            labelEl.textContent = 'Pilih';
                            labelEl.className = 'katalog-check-icon text-xs font-bold text-[#272727] shrink-0 px-2.5 py-1 rounded-sm border border-gray-300 bg-white';
                        }
                    }
                });

                syncSuggestionHint();
                syncSummary();
            }

            function openKatalogModal() {
                if (modal && typeof modal.showModal === 'function') {
                    modal.showModal();
                }
            }

            function closeKatalogModal() {
                if (modal && modal.open) {
                    modal.close();
                }
            }

            if (btnGantiBarang) {
                btnGantiBarang.addEventListener('click', openKatalogModal);
            }
            if (btnPilihDariKatalog && btnPilihDariKatalog.tagName === 'BUTTON') {
                btnPilihDariKatalog.addEventListener('click', openKatalogModal);
            }
            if (btnCloseModal) {
                btnCloseModal.addEventListener('click', closeKatalogModal);
            }
            if (btnCancelModal) {
                btnCancelModal.addEventListener('click', closeKatalogModal);
            }

            modal.addEventListener('click', function(e) {
                if (e.target === modal) {
                    closeKatalogModal();
                }
            });

            katalogButtons.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = Number(btn.dataset.itemId);
                    const found = catalogById[id];
                    if (!found) return;

                    const existsIdx = selectedBundle.findIndex(function(x) { return x.id_produk === id; });
                    if (existsIdx >= 0) {
                        selectedBundle.splice(existsIdx, 1);
                        renderSelectedBundle(selectedBundle.length > 0);
                        showToast('"' + found.nama_singkat + '" dihapus dari bundle tawaran.');
                    } else {
                        if (selectedBundle.length >= MAX_ITEMS) {
                            showToast('Maksimal ' + MAX_ITEMS + ' produk berbeda dalam satu bundle barter.');
                            return;
                        }
                        selectedBundle.push({ id_produk: id, kuantitas: 1 });
                        renderSelectedBundle(true);
                        showToast('"' + found.nama_singkat + '" ditambahkan ke bundle (' + selectedBundle.length + '/' + MAX_ITEMS + ').');
                    }
                });
            });

            if (btnKosongkanBarang) {
                btnKosongkanBarang.addEventListener('click', function() {
                    selectedBundle = [];
                    renderSelectedBundle(false);
                });
            }

            [radioMurni, radioTambah, radioMinta].forEach(function(radioEl) {
                if (!radioEl) return;
                radioEl.addEventListener('change', function() {
                    const mode = getSelectedMode();
                    if (mode !== 'murni' && parseNominal(inputNominal.value) === 0) {
                        const diff = getSuggestedDiff(mode);
                        if (diff > 0) {
                            inputNominal.value = formatNumberDots(diff);
                        }
                    }
                    syncOptionCards();
                    syncSummary();
                });
            });

            inputNominal.addEventListener('input', function() {
                const val = parseNominal(inputNominal.value);
                inputNominal.value = val > 0 ? formatNumberDots(val) : '';
                if (errorNominal && val >= 1000 && val % 1000 === 0) {
                    errorNominal.classList.add('hidden');
                }
                syncRoundHelper();
                syncSummary();
            });

            if (btnBulatkanRibuan) {
                btnBulatkanRibuan.addEventListener('click', function() {
                    const rounded = Number(this.dataset.rounded || 0);
                    if (rounded >= 1000) {
                        inputNominal.value = formatNumberDots(rounded);
                        if (errorNominal) errorNominal.classList.add('hidden');
                        syncRoundHelper();
                        syncSummary();
                        inputNominal.focus();
                    }
                });
            }

            btnTerapkanSaran.addEventListener('click', function() {
                const diff = getSuggestedDiff();
                inputNominal.value = diff > 0 ? formatNumberDots(diff) : '';
                if (errorNominal && diff >= 1000 && diff % 1000 === 0) {
                    errorNominal.classList.add('hidden');
                }
                syncRoundHelper();
                syncSummary();
                inputNominal.focus();
            });

            textareaCatatan.addEventListener('input', function() {
                catatanCounter.textContent = textareaCatatan.value.length + '/300 karakter';
            });

            form.addEventListener('submit', function(e) {
                if (selectedBundle.length === 0) {
                    e.preventDefault();
                    errorSelectedItem.classList.remove('hidden');
                    if (btnPilihDariKatalog) btnPilihDariKatalog.focus();
                    return;
                }

                const mode = getSelectedMode();
                if (mode !== 'murni') {
                    const nominalVal = parseNominal(inputNominal.value);
                    if (nominalVal < 1000 || nominalVal % 1000 !== 0) {
                        e.preventDefault();
                        if (errorNominal) errorNominal.classList.remove('hidden');
                        syncRoundHelper();
                        inputNominal.focus();
                        return;
                    }
                }

                if (hiddenBundleJsonInput) {
                    hiddenBundleJsonInput.value = JSON.stringify(selectedBundle);
                }
                btnSubmit.disabled = true;
                btnSubmitLabel.textContent = 'Mengirim Permintaan...';
            });

            syncOptionCards();
            renderSelectedBundle(false);
        })();
    </script>
</body>

</html>
