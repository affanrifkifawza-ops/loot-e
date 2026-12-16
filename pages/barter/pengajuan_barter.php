<?php
// pengajuan_barter.php - Manajemen Pengajuan Barter Masuk untuk Seller (Terintegrasi Database MySQL PDO)
require_once dirname(__DIR__, 2) . "/includes/auth.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=pengajuan_barter.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
ensureBarterSchemaColumns($db);
sinkronkanKadaluarsaBarter($db);
$userId = (int)$_SESSION['user_id'];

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

// Guard BR-04: hanya seller terverifikasi yang dapat mengelola pengajuan barter toko
if ((int)$userRow['is_verified'] !== 1) {
    $_SESSION['verifikasi_flash'] = [
        'type'    => 'error',
        'message' => 'Selesaikan verifikasi akun terlebih dahulu untuk mengakses Pengajuan Barter Toko.',
    ];
    header("Location: verifikasi_akun.php");
    exit;
}

if (empty($_SESSION['csrf_pengajuan_barter'])) {
    $_SESSION['csrf_pengajuan_barter'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_pengajuan_barter'];

if (empty($_SESSION['csrf_checkout'])) {
    $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
}
$csrfCheckout = $_SESSION['csrf_checkout'];

$flash = null;
if (!empty($_SESSION['pengajuan_barter_flash']) && is_array($_SESSION['pengajuan_barter_flash'])) {
    $flash = $_SESSION['pengajuan_barter_flash'];
    unset($_SESSION['pengajuan_barter_flash']);
}

$validTabs  = ['semua', 'perlu_respon', 'menunggu_pembeli', 'perlu_checkout', 'selesai', 'berakhir'];
$initialTab = in_array($_GET['tab'] ?? '', $validTabs, true) ? (string)$_GET['tab'] : 'semua';

function formatTanggalPengajuanBarter(?string $datetime): string
{
    if ($datetime === null || trim($datetime) === '') {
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
    return date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('M', $ts)) . ' ' . date('Y, H:i', $ts) . ' WIB';
}

// Proses aksi POST: Terima Barter, Kirim Tawar Balik, atau Tolak Barter
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');
    $barterId    = (int)($_POST['barter_id'] ?? 0);
    $returnTab   = in_array($_POST['return_tab'] ?? '', $validTabs, true) ? (string)$_POST['return_tab'] : 'semua';
    $redirectUrl = $returnTab !== 'semua' ? 'pengajuan_barter.php?tab=' . urlencode($returnTab) : 'pengajuan_barter.php';

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['pengajuan_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    if ($barterId <= 0 || !in_array($action, ['terima_barter', 'tawar_balik', 'tolak_barter'], true)) {
        $_SESSION['pengajuan_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Permintaan aksi pengajuan barter tidak valid.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    try {
        if ($action === 'terima_barter') {
            terimaKesepakatanBarterAtomik($db, $barterId, $userId, 'penjual');

            // Langsung arahkan penjual ke Dual-Checkout bagian toko
            $_SESSION['checkout_intent'] = [
                'source'     => 'barter',
                'barter_id'  => $barterId,
                'created_at' => time(),
            ];
            header("Location: checkout.php");
            exit;
        }

        $db->beginTransaction();

        $stmtLock = $db->prepare("
            SELECT b.id, b.id_pembeli, b.id_produk_diincar, b.id_produk_ditawarkan,
                   b.kuantitas_diincar, b.status,
                   TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_detik,
                   p_inc.id_penjual, p_inc.nama_produk AS nama_diincar, p_inc.stok AS stok_diincar, p_inc.status_produk AS status_diincar,
                   p_taw.nama_produk AS nama_ditawarkan, p_taw.stok AS stok_ditawarkan, p_taw.status_produk AS status_ditawarkan,
                   pb.nama AS nama_pembeli
            FROM barter b
            INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            INNER JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
            INNER JOIN pengguna pb ON pb.id = b.id_pembeli
            WHERE b.id = ?
            FOR UPDATE
        ");
        $stmtLock->execute([$barterId]);
        $bRow = $stmtLock->fetch();

        if (!$bRow || (int)$bRow['id_penjual'] !== $userId) {
            throw new RuntimeException('Pengajuan barter tidak ditemukan atau bukan untuk produk tokomu.');
        }

        if ((int)$bRow['id_pembeli'] === $userId) {
            throw new RuntimeException('Tidak dapat memproses penawaran pada produk milik sendiri (BR-01).');
        }

        if ((string)$bRow['status'] !== 'pending') {
            throw new RuntimeException('Aksi tidak dapat diproses karena saat ini sedang menunggu respons pembeli atau sesi sudah berakhir.');
        }

        if ((int)$bRow['sisa_detik'] <= 0) {
            $stmtExp = $db->prepare("UPDATE barter SET status = 'expired' WHERE id = ?");
            $stmtExp->execute([$barterId]);
            $db->commit();
            throw new RuntimeException('Batas waktu respons 30 menit untuk pengajuan barter ini telah berakhir.');
        }

        $pembeliNm  = (string)$bRow['nama_pembeli'];
        $namaProduk = (string)$bRow['nama_diincar'];
        $qtyIncar   = max(1, (int)$bRow['kuantitas_diincar']);

        if ($action === 'tolak_barter') {
            $alasanRaw = trim((string)($_POST['alasan_tolak'] ?? ''));
            $alasan    = $alasanRaw !== '' ? mb_substr($alasanRaw, 0, 255) : null;

            $stmtReject = $db->prepare("
                UPDATE barter
                SET status = 'ditolak',
                    ditolak_oleh = 'penjual',
                    alasan_tolak = ?
                WHERE id = ?
            ");
            $stmtReject->execute([$alasan, $barterId]);

            $db->commit();
            $_SESSION['pengajuan_barter_flash'] = [
                'type'    => 'success',
                'message' => 'Pengajuan barter dari ' . $pembeliNm . ' untuk "' . $namaProduk . '" telah ditolak.',
            ];
            header("Location: " . $redirectUrl);
            exit;
        }

        // action === 'tawar_balik' (mendukung penyesuaian bundle M-to-N milik penjual sendiri)
        $primaryIncId  = (int)$bRow['id_produk_diincar'];
        $buyerOwnerId  = (int)$bRow['id_pembeli'];
        $currentBundle = ambilItemBarterTunggal($db, $barterId);
        $curDiincar    = !empty($currentBundle['diincar'])
            ? $currentBundle['diincar']
            : [['id_produk' => $primaryIncId, 'kuantitas' => $qtyIncar]];
        $curDitawarkan = !empty($currentBundle['ditawarkan'])
            ? $currentBundle['ditawarkan']
            : [['id_produk' => (int)$bRow['id_produk_ditawarkan'], 'kuantitas' => 1]];
        $oldFingerprint = hitungFingerprintBundleBarter($curDiincar, $curDitawarkan);

        $rawSellerBundle = trim((string)($_POST['items_bundle_json'] ?? ''));
        if ($rawSellerBundle !== '') {
            $norm = normalisasiInputBundleBarter($rawSellerBundle, BARTER_MAX_ITEMS_PER_SIDE);
            if (!$norm['ok']) {
                throw new RuntimeException((string)$norm['message']);
            }
            $nextDiincarInput = $norm['items'];
            $pinnedFound = false;
            $reordered   = [];
            foreach ($nextDiincarInput as $it) {
                if ((int)$it['id_produk'] === $primaryIncId) {
                    array_unshift($reordered, $it);
                    $pinnedFound = true;
                } else {
                    $reordered[] = $it;
                }
            }
            if (!$pinnedFound) {
                throw new RuntimeException('Produk utama yang diincar pembeli harus tetap ada dalam bundle tokomu.');
            }
            $nextDiincarInput = $reordered;
        } else {
            $nextDiincarInput = array_map(
                static fn(array $it): array => ['id_produk' => (int)$it['id_produk'], 'kuantitas' => max(1, (int)$it['kuantitas'])],
                $curDiincar
            );
        }

        $nextDitawarkanInput = array_map(
            static fn(array $it): array => ['id_produk' => (int)$it['id_produk'], 'kuantitas' => max(1, (int)$it['kuantitas'])],
            $curDitawarkan
        );

        // Kunci seluruh produk kedua sisi dengan urutan ID menaik
        $lockIds = [];
        foreach (array_merge($nextDiincarInput, $nextDitawarkanInput) as $it) {
            $lockIds[] = (int)$it['id_produk'];
        }
        $lockIds = array_values(array_unique($lockIds));
        sort($lockIds, SORT_NUMERIC);
        $inPhLock = implode(',', array_fill(0, count($lockIds), '?'));
        $stmtProdLock = $db->prepare("
            SELECT id, id_penjual, nama_produk, harga, stok, status_produk
            FROM produk
            WHERE id IN ($inPhLock)
            ORDER BY id ASC
            FOR UPDATE
        ");
        $stmtProdLock->execute($lockIds);
        $lockedProds = [];
        foreach ($stmtProdLock->fetchAll() as $pr) {
            $lockedProds[(int)$pr['id']] = $pr;
        }

        $nextDiincarSnap = [];
        foreach ($nextDiincarInput as $it) {
            $pid = (int)$it['id_produk'];
            $qty = max(1, (int)$it['kuantitas']);
            $pr  = $lockedProds[$pid] ?? null;
            if (!$pr || (int)$pr['id_penjual'] !== $userId || (string)$pr['status_produk'] !== 'tersedia' || (int)$pr['stok'] < $qty) {
                throw new RuntimeException('Stok produk pada bundle tokomu tidak mencukupi atau sedang tidak tayang.');
            }
            $nextDiincarSnap[] = [
                'id_produk'   => $pid,
                'kuantitas'   => $qty,
                'nama_produk' => (string)$pr['nama_produk'],
                'harga'       => (int)$pr['harga'],
            ];
        }

        $nextDitawarkanSnap = [];
        foreach ($nextDitawarkanInput as $it) {
            $pid = (int)$it['id_produk'];
            $qty = max(1, (int)$it['kuantitas']);
            $pr  = $lockedProds[$pid] ?? null;
            if (!$pr || (int)$pr['id_penjual'] !== $buyerOwnerId || (string)$pr['status_produk'] !== 'tersedia' || (int)$pr['stok'] < $qty) {
                throw new RuntimeException('Barang tukaran dari katalog pembeli sedang tidak tersedia atau stok habis.');
            }
            $nextDitawarkanSnap[] = [
                'id_produk'   => $pid,
                'kuantitas'   => $qty,
                'nama_produk' => (string)$pr['nama_produk'],
                'harga'       => (int)$pr['harga'],
            ];
        }

        $penanggungPost = (string)($_POST['penanggung_dana'] ?? 'tidak_ada');
        $nominalRaw     = preg_replace('/[^0-9]/', '', (string)($_POST['nominal_tawar_balik'] ?? ''));
        $nominalInput   = $nominalRaw !== '' ? (int)$nominalRaw : 0;
        $nominal        = $penanggungPost === 'tidak_ada' ? 0 : $nominalInput;
        $catatanRaw     = trim((string)($_POST['pesan_tawar_balik'] ?? ''));
        $catatan        = $catatanRaw !== '' ? mb_substr($catatanRaw, 0, 300) : null;

        $validDana = validasiInputPenyesuaianBarter($penanggungPost, $nominal);
        if (!$validDana['ok']) {
            throw new RuntimeException((string)$validDana['message']);
        }
        $cleanPenanggung = (string)$validDana['penanggung_dana'];
        $cleanDana       = (int)$validDana['tambah_dana'];
        $newNetCash      = (int)$validDana['net_cash'];

        $newFingerprint   = hitungFingerprintBundleBarter($nextDiincarSnap, $nextDitawarkanSnap);
        $isSameBundle     = ($newFingerprint === $oldFingerprint);
        $currentOfferedId = (int)$bRow['id_produk_ditawarkan'];
        $stmtRw = $db->prepare("
            SELECT id, id_produk_ditawarkan, snapshot_items, pengirim_tawaran, penanggung_dana, tambah_dana, catatan, waktu
            FROM riwayat_barter
            WHERE id_barter = ?
            ORDER BY waktu DESC, id DESC
        ");
        $stmtRw->execute([$barterId]);
        $rwDesc = $stmtRw->fetchAll();

        $epoch         = ekstrakEpochRiwayatBarter($rwDesc, $currentOfferedId, $oldFingerprint, $primaryIncId, $qtyIncar);
        $lastBuyerNet  = $epoch['last_buyer'] ? (int)$epoch['last_buyer']['net_cash'] : null;
        $lastSellerNet = $epoch['last_seller'] ? (int)$epoch['last_seller']['net_cash'] : null;

        $sellerRules = hitungAturanCounterBarter($lastBuyerNet, $lastSellerNet, 'penjual', $isSameBundle);
        if (!$sellerRules['can_counter']) {
            throw new RuntimeException('Selisih tawaran sudah bertemu pada kelipatan Rp 1.000. Silakan terima, tolak, atau ubah komposisi bundle produkmu di halaman Lihat Detail.');
        }
        if ($newNetCash < (int)$sellerRules['min_net_allowed'] || $newNetCash > (int)$sellerRules['max_net_allowed']) {
            throw new RuntimeException(
                'Tawar balik harus berada di antara "' . $sellerRules['min_label'] . '" hingga "' . $sellerRules['max_label'] . '".'
            );
        }

        if (!$isSameBundle) {
            simpanSisiItemBarter($db, $barterId, 'diincar', $nextDiincarSnap);
        }

        $stmtCounter = $db->prepare("
            UPDATE barter
            SET status = 'counter_offer',
                batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
            WHERE id = ?
        ");
        $stmtCounter->execute([$barterId]);

        $snapshotJson = buatSnapshotRiwayatBarter($nextDiincarSnap, $nextDitawarkanSnap);
        $stmtInsRw = $db->prepare("
            INSERT INTO riwayat_barter (id_barter, id_produk_ditawarkan, snapshot_items, pengirim_tawaran, penanggung_dana, tambah_dana, catatan)
            VALUES (?, ?, ?, 'penjual', ?, ?, ?)
        ");
        $stmtInsRw->execute([$barterId, $currentOfferedId, $snapshotJson, $cleanPenanggung, $cleanDana, $catatan]);

        $db->commit();
        $badgeSent = formatBadgePenyesuaianBarter($cleanPenanggung, $cleanDana, 'penjual');
        $_SESSION['pengajuan_barter_flash'] = [
            'type'    => 'success',
            'message' => 'Tawar balik (' . $badgeSent['label'] . ') berhasil dikirim kepada ' . $pembeliNm . '.',
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['pengajuan_barter_flash'] = [
            'type'    => 'error',
            'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses pengajuan barter. Silakan coba lagi.',
        ];
    }

    header("Location: " . $redirectUrl);
    exit;
}

// Ambil seluruh pengajuan barter masuk pada produk milik seller
$pengajuanBarterList = [];

try {
    $stmtList = $db->prepare("
        SELECT
            b.id,
            b.id_pembeli,
            b.id_produk_diincar,
            b.id_produk_ditawarkan,
            b.kuantitas_diincar,
            b.tambah_dana_deal,
            b.penanggung_dana_deal,
            b.stok_ditahan,
            b.status AS status_barter,
            b.ditolak_oleh,
            b.alasan_tolak,
            b.batas_waktu,
            b.created_at,
            TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_batas_detik,
            p_inc.nama_produk AS inc_nama,
            p_inc.harga AS inc_harga,
            p_inc.stok AS inc_stok,
            p_inc.kondisi AS inc_kondisi,
            p_inc.status_produk AS inc_status_produk,
            COALESCE(NULLIF(p_inc.foto, ''), (
                SELECT pf.path_foto FROM produk_foto pf
                WHERE pf.id_produk = p_inc.id
                ORDER BY pf.urutan ASC, pf.id ASC LIMIT 1
            )) AS inc_foto,
            k_inc.nama_kategori AS inc_kategori,
            p_taw.nama_produk AS taw_nama,
            p_taw.harga AS taw_harga,
            p_taw.stok AS taw_stok,
            p_taw.kondisi AS taw_kondisi,
            p_taw.status_produk AS taw_status_produk,
            COALESCE(NULLIF(p_taw.foto, ''), (
                SELECT pf2.path_foto FROM produk_foto pf2
                WHERE pf2.id_produk = p_taw.id
                ORDER BY pf2.urutan ASC, pf2.id ASC LIMIT 1
            )) AS taw_foto,
            k_taw.nama_kategori AS taw_kategori,
            u_pemb.nama AS pembeli_nama,
            u_pemb.alamat AS pembeli_alamat,
            u_pemb.is_verified AS pembeli_verified
        FROM barter b
        INNER JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
        INNER JOIN kategori k_inc ON k_inc.id = p_inc.id_kategori
        INNER JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
        INNER JOIN kategori k_taw ON k_taw.id = p_taw.id_kategori
        INNER JOIN pengguna u_pemb ON u_pemb.id = b.id_pembeli
        WHERE p_inc.id_penjual = ?
        ORDER BY
            CASE
                WHEN b.status = 'pending' THEN 0
                WHEN b.status = 'diterima' THEN 1
                WHEN b.status = 'counter_offer' THEN 2
                ELSE 3
            END ASC,
            b.updated_at DESC,
            b.id DESC
    ");
    $stmtList->execute([$userId]);
    $rows = $stmtList->fetchAll();

    if (!empty($rows)) {
        $barterIds = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $inPlaceholders = implode(',', array_fill(0, count($barterIds), '?'));

        $stmtAllRw = $db->prepare("
            SELECT rb.id, rb.id_barter, rb.id_produk_ditawarkan, rb.snapshot_items, rb.pengirim_tawaran,
                   rb.penanggung_dana, rb.tambah_dana, rb.catatan, rb.waktu,
                   pr_rw.nama_produk AS nama_produk_putaran,
                   pr_rw.harga AS harga_produk_putaran
            FROM riwayat_barter rb
            LEFT JOIN produk pr_rw ON pr_rw.id = rb.id_produk_ditawarkan
            WHERE rb.id_barter IN ($inPlaceholders)
            ORDER BY rb.waktu DESC, rb.id DESC
        ");
        $stmtAllRw->execute($barterIds);
        $rwByBarter = [];
        foreach ($stmtAllRw->fetchAll() as $rwRow) {
            $rwByBarter[(int)$rwRow['id_barter']][] = $rwRow;
        }

        $bundlesByBarter = ambilItemBarterBatch($db, $barterIds);

        foreach ($rows as $row) {
            $bid           = (int)$row['id'];
            $buyerId       = (int)$row['id_pembeli'];
            $statusBarter  = (string)$row['status_barter'];
            $currentTawId  = (int)$row['id_produk_ditawarkan'];
            $qtyIncar      = max(1, (int)$row['kuantitas_diincar']);
            $rwList        = $rwByBarter[$bid] ?? [];
            $bData         = $bundlesByBarter[$bid] ?? null;
            $incItems      = ($bData && !empty($bData['diincar'])) ? $bData['diincar'] : [[
                'id_produk'     => (int)$row['id_produk_diincar'],
                'kuantitas'     => $qtyIncar,
                'nama_produk'   => (string)$row['inc_nama'],
                'harga'         => (int)$row['inc_harga'],
                'subtotal'      => (int)$row['inc_harga'] * $qtyIncar,
                'stok'          => (int)$row['inc_stok'],
                'kondisi'       => (string)$row['inc_kondisi'],
                'status_produk' => (string)$row['inc_status_produk'],
                'nama_kategori' => (string)$row['inc_kategori'],
                'foto'          => !empty($row['inc_foto']) ? (string)$row['inc_foto'] : '',
            ]];
            $tawItems      = ($bData && !empty($bData['ditawarkan'])) ? $bData['ditawarkan'] : [[
                'id_produk'     => $currentTawId,
                'kuantitas'     => 1,
                'nama_produk'   => (string)$row['taw_nama'],
                'harga'         => (int)$row['taw_harga'],
                'subtotal'      => (int)$row['taw_harga'],
                'stok'          => (int)$row['taw_stok'],
                'kondisi'       => (string)$row['taw_kondisi'],
                'status_produk' => (string)$row['taw_status_produk'],
                'nama_kategori' => (string)$row['taw_kategori'],
                'foto'          => !empty($row['taw_foto']) ? (string)$row['taw_foto'] : '',
            ]];
            $bundleFp      = hitungFingerprintBundleBarter($incItems, $tawItems);
            $incTotalVal   = (int)array_sum(array_column($incItems, 'subtotal'));
            $tawTotalVal   = (int)array_sum(array_column($tawItems, 'subtotal'));
            $incTotalUnits = (int)array_sum(array_column($incItems, 'kuantitas'));
            $tawTotalUnits = (int)array_sum(array_column($tawItems, 'kuantitas'));

            $epoch         = ekstrakEpochRiwayatBarter($rwList, $currentTawId, $bundleFp, (int)$row['id_produk_diincar'], $qtyIncar);
            $latestOffer   = $epoch['latest'];
            $lastBuyerNet  = $epoch['last_buyer'] ? (int)$epoch['last_buyer']['net_cash'] : null;
            $lastSellerNet = $epoch['last_seller'] ? (int)$epoch['last_seller']['net_cash'] : null;
            $counterRules  = hitungAturanCounterBarter($lastBuyerNet, $lastSellerNet, 'penjual', true);

            $checkoutInfo  = $statusBarter === 'diterima'
                ? ambilStatusCheckoutBarter($db, $bid, $buyerId, $userId)
                : ['buyer_paid' => false, 'seller_paid' => false, 'both_paid' => false, 'paid_count' => 0];

            if ($statusBarter === 'diterima') {
                $activeDana  = max(0, (int)$row['tambah_dana_deal']);
                $activePihak = (string)($row['penanggung_dana_deal'] ?? ($activeDana > 0 ? 'pembeli' : 'tidak_ada'));
            } elseif ($latestOffer !== null) {
                $activeDana  = (int)$latestOffer['tambah_dana'];
                $activePihak = (string)$latestOffer['penanggung_dana'];
            } else {
                $activeDana  = 0;
                $activePihak = 'tidak_ada';
            }
            if ($activeDana <= 0) {
                $activePihak = 'tidak_ada';
            }

            $badgeMeta = formatBadgePenyesuaianBarter($activePihak, $activeDana, 'penjual');

            // Tentukan kelompok tab berdasarkan keputusan yang perlu diambil seller
            if ($statusBarter === 'pending') {
                $tabGroup = 'perlu_respon';
            } elseif ($statusBarter === 'counter_offer') {
                $tabGroup = 'menunggu_pembeli';
            } elseif ($statusBarter === 'diterima') {
                $tabGroup = $checkoutInfo['both_paid'] ? 'selesai' : 'perlu_checkout';
            } else {
                $tabGroup = 'berakhir';
            }

            // Pesan/kutipan faktual dari DB (tanpa kalimat fiktif)
            $alasanTolakDb = trim((string)($row['alasan_tolak'] ?? ''));
            $latestNote    = $latestOffer ? trim((string)$latestOffer['catatan']) : '';
            $isQuoteAsli   = false;
            if ($statusBarter === 'pending') {
                if ($latestNote !== '') {
                    $pesanKontekstual = $latestNote;
                    $isQuoteAsli      = true;
                } else {
                    $pesanKontekstual = 'Pembeli mengajukan barter tanpa catatan tambahan.';
                }
            } elseif ($statusBarter === 'counter_offer') {
                if ($latestNote !== '') {
                    $pesanKontekstual = $latestNote;
                    $isQuoteAsli      = true;
                } else {
                    $pesanKontekstual = 'Menunggu respons pembeli atas tawar balikmu.';
                }
            } elseif ($statusBarter === 'diterima') {
                if ($checkoutInfo['both_paid']) {
                    $pesanKontekstual = 'Kedua pihak telah melunasi tagihan Rekber. Pengiriman sedang berjalan.';
                } elseif (!$checkoutInfo['seller_paid']) {
                    $pesanKontekstual = 'Segera selesaikan Checkout bagian tokomu sebelum batas waktu 1 jam habis.';
                } else {
                    $pesanKontekstual = 'Bagian tokomu sudah lunas. Menunggu pembeli menyelesaikan Checkout Rekber.';
                }
            } elseif ($statusBarter === 'ditolak') {
                $penolakLabel = ($row['ditolak_oleh'] ?? '') === 'pembeli' ? 'Ditolak pembeli' : 'Ditolak penjual';
                $pesanKontekstual = $alasanTolakDb !== ''
                    ? ($penolakLabel . ': ' . $alasanTolakDb)
                    : ($penolakLabel . ' tanpa catatan alasan.');
            } elseif ($statusBarter === 'expired') {
                $pesanKontekstual = 'Batas waktu respons telah berakhir.';
            } else {
                $pesanKontekstual = 'Sesi ditutup otomatis karena stok tidak mencukupi atau produk dinonaktifkan.';
            }

            $kotaPembeli = formatAlamatRingkas($row['pembeli_alamat'] ?? '', true) ?: 'Indonesia';
            $catSlug     = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$row['inc_kategori']), 0, 5) ?: 'ITEM');
            $barterCode  = '#BAR-' . $catSlug . '-' . str_pad((string)$bid, 4, '0', STR_PAD_LEFT);

            $allItemsAvailable = true;
            foreach (array_merge($incItems, $tawItems) as $chkIt) {
                if ((string)$chkIt['status_produk'] !== 'tersedia' || (int)$chkIt['stok'] < max(1, (int)$chkIt['kuantitas'])) {
                    $allItemsAvailable = false;
                    break;
                }
            }
            $canAct    = ($statusBarter === 'pending') && $allItemsAvailable;
            $canReject = ($statusBarter === 'pending');

            // Siapkan riwayat terformat untuk modal Riwayat Putaran
            $formattedHistory = [];
            foreach ($rwList as $rw) {
                $rwDana  = max(0, (int)$rw['tambah_dana']);
                $rwPihak = (string)($rw['penanggung_dana'] ?? ($rwDana > 0 ? 'pembeli' : 'tidak_ada'));
                $rwBadge = formatBadgePenyesuaianBarter($rwPihak, $rwDana, 'penjual');
                $rwNote  = trim((string)($rw['catatan'] ?? ''));
                $formattedHistory[] = [
                    'pengirim'     => $rw['pengirim_tawaran'] === 'penjual' ? 'Tawar Balik Kamu' : ('Tawaran ' . $row['pembeli_nama']),
                    'is_seller'    => $rw['pengirim_tawaran'] === 'penjual',
                    'barang'       => trim((string)($rw['nama_produk_putaran'] ?? '')) ?: (string)$row['taw_nama'],
                    'badge_label'  => $rwBadge['label'],
                    'badge_class'  => $rwBadge['badge_class'],
                    'catatan'      => $rwNote,
                    'waktu'        => formatTanggalPengajuanBarter((string)$rw['waktu']),
                ];
            }

            $sisaDetik = max(0, (int)($row['sisa_batas_detik'] ?? 0));
            $showTimer = in_array($statusBarter, ['pending', 'counter_offer'], true)
                || ($statusBarter === 'diterima' && !$checkoutInfo['both_paid']);

            $pengajuanBarterList[] = [
                'id'                 => $bid,
                'code'               => $barterCode,
                'tab_group'          => $tabGroup,
                'status_barter'      => $statusBarter,
                'sisa_detik'         => $showTimer ? $sisaDetik : 0,
                'show_timer'         => $showTimer,
                'timer_prefix'       => $statusBarter === 'diterima' ? 'Batas checkout:' : 'Sisa waktu:',
                'kuantitas_diincar'  => $qtyIncar,
                'inc_id'             => (int)$row['id_produk_diincar'],
                'inc_nama'           => (string)$row['inc_nama'],
                'inc_ringkas'        => formatRingkasanBundleBarter($incItems, 30),
                'inc_count'          => count($incItems),
                'inc_units'          => $incTotalUnits,
                'inc_harga'          => $incTotalVal,
                'inc_kondisi'        => (string)$row['inc_kondisi'],
                'inc_kategori'       => (string)$row['inc_kategori'],
                'inc_foto'           => !empty($row['inc_foto']) ? (string)$row['inc_foto'] : null,
                'taw_id'             => $currentTawId,
                'taw_nama'           => (string)$row['taw_nama'],
                'taw_ringkas'        => formatRingkasanBundleBarter($tawItems, 30),
                'taw_count'          => count($tawItems),
                'taw_units'          => $tawTotalUnits,
                'taw_harga'          => $tawTotalVal,
                'taw_kondisi'        => (string)$row['taw_kondisi'],
                'taw_kategori'       => (string)$row['taw_kategori'],
                'taw_foto'           => !empty($row['taw_foto']) ? (string)$row['taw_foto'] : null,
                'pembeli_nama'       => (string)$row['pembeli_nama'],
                'pembeli_kota'       => $kotaPembeli,
                'pembeli_verified'   => (int)($row['pembeli_verified'] ?? 0) === 1,
                'waktu_ajukan'       => formatTanggalPengajuanBarter((string)$row['created_at']),
                'active_penanggung'  => $activePihak,
                'active_dana'        => $activeDana,
                'badge_label'        => $badgeMeta['label'],
                'badge_detail'       => $badgeMeta['detail'],
                'badge_class'        => $badgeMeta['badge_class'],
                'seller_cash_due'    => ($activePihak === 'penjual') ? $activeDana : 0,
                'pesan_kontekstual'  => $pesanKontekstual,
                'is_quote_asli'      => $isQuoteAsli,
                'can_act'            => $canAct,
                'can_reject'         => $canReject,
                'buyer_paid'         => $checkoutInfo['buyer_paid'],
                'seller_paid'        => $checkoutInfo['seller_paid'],
                'both_paid'          => $checkoutInfo['both_paid'],
                'counter_rules'      => $counterRules,
                'history'            => $formattedHistory,
            ];
        }
    }
} catch (PDOException $e) {
    $pengajuanBarterList = [];
    if ($flash === null) {
        $flash = [
            'type'    => 'error',
            'message' => 'Gagal memuat daftar pengajuan barter. Silakan muat ulang halaman.',
        ];
    }
}

$currentUser   = getCurrentUser();
$navActivePage = 'pengajuan_barter';

$accountActiveMenu = 'toko_barter';
$accountSidebarUser = [
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'is_verified' => 1,
];

$filterTabs = [
    ['key' => 'semua',            'label' => 'Semua'],
    ['key' => 'perlu_respon',     'label' => 'Menunggu Respon'],
    ['key' => 'perlu_checkout',   'label' => 'Perlu Checkout'],
    ['key' => 'menunggu_pembeli', 'label' => 'Menunggu Pembeli'],
    ['key' => 'selesai',          'label' => 'Selesai Checkout'],
    ['key' => 'berakhir',         'label' => 'Ditolak / Berakhir'],
];

$statusMetaMap = [
    'pending' => [
        'label'     => 'Menunggu Respon',
        'icon'      => 'ph-bold ph-clock',
        'textClass' => 'text-[#B45309]',
    ],
    'counter_offer' => [
        'label'     => 'Menunggu Pembeli',
        'icon'      => 'ph-bold ph-arrows-left-right',
        'textClass' => 'text-[#52525B]',
    ],
    'diterima' => [
        'label'     => 'Diterima',
        'icon'      => '',
        'textClass' => 'text-[#158055]',
    ],
    'ditolak' => [
        'label'     => 'Ditolak',
        'icon'      => 'ph-bold ph-prohibit',
        'textClass' => 'text-gray-500',
    ],
    'expired' => [
        'label'     => 'Kedaluwarsa',
        'icon'      => 'ph-bold ph-clock',
        'textClass' => 'text-gray-500',
    ],
    'gagal' => [
        'label'     => 'Gagal',
        'icon'      => 'ph-bold ph-warning-circle',
        'textClass' => 'text-red-600',
    ],
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Pengajuan Barter Toko | Loot-E</title>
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
                            bg: '#F4F4F4'
                        }
                    },
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                        hd: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif']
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
        select:not(:disabled),
        summary,
        label[for],
        label:has(input) {
            cursor: pointer;
        }

        button:disabled,
        select:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        textarea:focus-visible,
        select:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(24, 24, 27, 0.5);
            backdrop-filter: blur(2px);
        }

        dialog[open] {
            animation: barterDialogIn 160ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes barterDialogIn {
            from {
                opacity: 0;
                transform: translateY(8px) scale(0.98);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            dialog[open] {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body class="bg-[#F4F4F4] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-8 md:py-10">
        <div class="flex flex-col lg:flex-row items-start gap-6">

            <?php require_once 'components/account_sidebar.php'; ?>

            <section class="flex-1 w-full min-w-0" aria-labelledby="heading-pengajuan-barter">

                <header>
                    <h1 id="heading-pengajuan-barter" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Pengajuan Barter
                    </h1>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                        Tinjau barang tukaran pembeli, kirim tawar balik dua arah, atau selesaikan Checkout Rekber tokomu.
                    </p>
                </header>

                <!-- Filter Tabs -->
                <div class="mt-5 flex flex-wrap items-center gap-2" role="tablist" aria-label="Filter pengajuan barter">
                    <?php foreach ($filterTabs as $tab): ?>
                        <?php $isActiveTab = $tab['key'] === $initialTab; ?>
                        <button type="button"
                            role="tab"
                            data-barter-tab="<?= htmlspecialchars($tab['key'], ENT_QUOTES, 'UTF-8') ?>"
                            aria-selected="<?= $isActiveTab ? 'true' : 'false' ?>"
                            class="barter-tab px-4 py-1.5 text-xs sm:text-[13px] rounded-[2px] border transition cursor-pointer <?= $isActiveTab ? 'bg-brand-yellow text-[#272727] font-semibold border-brand-yellow' : 'bg-white text-[#272727] font-medium border-gray-200/90 hover:bg-gray-50' ?>">
                            <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- Kontainer Daftar Kartu Pengajuan Barter -->
                <div class="mt-4 bg-[#EAEAEA] p-4 sm:p-5">
                    <?php if (!empty($pengajuanBarterList)): ?>
                        <div id="barter-cards-list" class="space-y-4">
                            <?php foreach ($pengajuanBarterList as $item): ?>
                                <?php
                                $bid        = (int)$item['id'];
                                $statusKey  = (string)$item['status_barter'];
                                $statusMeta = $statusMetaMap[$statusKey] ?? $statusMetaMap['pending'];

                                $hasIncFoto = !empty($item['inc_foto']) && is_string($item['inc_foto']) && file_exists($item['inc_foto']);
                                $hasTawFoto = !empty($item['taw_foto']) && is_string($item['taw_foto']) && file_exists($item['taw_foto']);

                                $qtyIncar    = max(1, (int)$item['kuantitas_diincar']);
                                $activeDana  = max(0, (int)$item['active_dana']);
                                $activePihak = (string)$item['active_penanggung'];
                                $dateLabel   = ($statusKey === 'diterima') ? 'Diterima' : 'Diajukan';
                                $detailUrl   = 'status_barter.php?id=' . $bid;

                                $confirmTerimaMsg = 'Setujui barter "' . $item['inc_ringkas'] . '" dengan "' . $item['taw_ringkas'] . '" (' . $item['badge_label'] . ')? Stok seluruh produk dalam bundle akan ditahan selama 1 jam untuk Checkout Rekber.';
                                ?>
                                <article data-barter-card
                                    data-barter-id="<?= $bid ?>"
                                    data-tab-group="<?= htmlspecialchars($item['tab_group'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-inc-nama="<?= htmlspecialchars($item['inc_nama'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-pembeli-nama="<?= htmlspecialchars($item['pembeli_nama'], ENT_QUOTES, 'UTF-8') ?>"
                                    class="bg-white border border-gray-200/80 p-4 sm:p-5 rounded-[4px] shadow-[0_1px_2px_rgba(0,0,0,0.03)]">

                                    <div class="flex flex-col lg:flex-row gap-4 lg:gap-5 items-stretch">

                                        <!-- Kiri: Kartu Barang dari Pembeli <-> Barangmu -->
                                        <div class="flex items-center justify-center sm:justify-start gap-2.5 sm:gap-3 shrink-0">
                                            <!-- Barang dari Pembeli -->
                                            <a href="<?= htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                class="w-[140px] sm:w-[156px] self-stretch bg-[#F7F7F7] border border-gray-200/90 hover:border-gray-300 rounded-[8px] p-2.5 flex flex-col items-center text-center transition">
                                                <span class="inline-block px-3 py-0.5 rounded-full bg-[#E5E5E5] text-[#3F3F46] text-[10px] font-semibold">
                                                    <?= (int)$item['taw_count'] > 1 ? ((int)$item['taw_count'] . ' Barang Pembeli') : 'Barang dari Pembeli' ?>
                                                </span>
                                                <div class="relative w-full h-[76px] mt-2.5 rounded-[4px] bg-white overflow-hidden flex items-center justify-center">
                                                    <?php if ($hasTawFoto): ?>
                                                        <img src="<?= htmlspecialchars((string)$item['taw_foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                            alt="<?= htmlspecialchars($item['taw_ringkas'], ENT_QUOTES, 'UTF-8') ?>"
                                                            width="136" height="76"
                                                            class="w-full h-full object-cover" />
                                                    <?php else: ?>
                                                        <i class="ph <?= htmlspecialchars(kategoriIcon($item['taw_kategori']), ENT_QUOTES, 'UTF-8') ?> text-2xl text-[#52525B]" aria-hidden="true"></i>
                                                    <?php endif; ?>
                                                    <?php if ((int)$item['taw_count'] > 1 || (int)$item['taw_units'] > 1): ?>
                                                        <span class="absolute bottom-1 right-1 px-1.5 py-0.5 rounded-[2px] bg-[#272727]/90 text-brand-yellow text-[9px] font-bold tabular-nums">
                                                            <?= (int)$item['taw_count'] > 1 ? ('+' . ((int)$item['taw_count'] - 1) . ' lainnya') : ('x' . (int)$item['taw_units']) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <p class="mt-2 text-[11px] sm:text-xs font-bold text-[#272727] leading-snug line-clamp-2">
                                                    <?= htmlspecialchars($item['taw_ringkas'], ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            </a>

                                            <!-- Ikon Tukar -->
                                            <div class="shrink-0 flex items-center justify-center text-[#52525B]" aria-hidden="true">
                                                <i class="ph-bold ph-arrows-left-right text-base"></i>
                                            </div>

                                            <!-- Barangmu -->
                                            <a href="<?= htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                class="w-[140px] sm:w-[156px] self-stretch bg-[#F7F7F7] border border-gray-200/90 hover:border-gray-300 rounded-[8px] p-2.5 flex flex-col items-center text-center transition">
                                                <span class="inline-block px-3 py-0.5 rounded-full bg-[#E5E5E5] text-[#3F3F46] text-[10px] font-semibold">
                                                    <?= (int)$item['inc_count'] > 1 ? ((int)$item['inc_count'] . ' Barangmu') : 'Barangmu' ?>
                                                </span>
                                                <div class="relative w-full h-[76px] mt-2.5 rounded-[4px] bg-white overflow-hidden flex items-center justify-center">
                                                    <?php if ($hasIncFoto): ?>
                                                        <img src="<?= htmlspecialchars((string)$item['inc_foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                            alt="<?= htmlspecialchars($item['inc_ringkas'], ENT_QUOTES, 'UTF-8') ?>"
                                                            width="136" height="76"
                                                            class="w-full h-full object-cover" />
                                                    <?php else: ?>
                                                        <i class="ph <?= htmlspecialchars(kategoriIcon($item['inc_kategori']), ENT_QUOTES, 'UTF-8') ?> text-2xl text-[#52525B]" aria-hidden="true"></i>
                                                    <?php endif; ?>
                                                    <?php if ((int)$item['inc_count'] > 1 || (int)$item['inc_units'] > 1): ?>
                                                        <span class="absolute bottom-1 right-1 px-1.5 py-0.5 rounded-[2px] bg-[#272727]/90 text-brand-yellow text-[9px] font-bold tabular-nums">
                                                            <?= (int)$item['inc_count'] > 1 ? ('+' . ((int)$item['inc_count'] - 1) . ' lainnya') : ('x' . (int)$item['inc_units']) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <p class="mt-2 text-[11px] sm:text-xs font-bold text-[#272727] leading-snug line-clamp-2">
                                                    <?= htmlspecialchars($item['inc_ringkas'], ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            </a>
                                        </div>

                                        <!-- Kanan: Info Pembeli, Status & Ringkasan Tawaran, serta Tombol Aksi -->
                                        <div class="flex-1 flex flex-col justify-between min-w-0 gap-4">
                                            <!-- Baris Atas: 2 Kolom Info -->
                                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start">
                                                <!-- Info Pembeli & Kondisi Barang -->
                                                <div class="space-y-1.5 text-xs text-[#52525B] min-w-0">
                                                    <div class="flex items-center gap-2 text-sm font-bold text-[#272727]">
                                                        <i class="ph ph-user text-[15px] text-[#272727] shrink-0" aria-hidden="true"></i>
                                                        <span class="truncate"><?= htmlspecialchars($item['pembeli_nama'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                    <div class="flex items-center gap-2">
                                                        <i class="ph-fill ph-map-pin text-[13px] text-[#272727] shrink-0" aria-hidden="true"></i>
                                                        <span class="truncate"><?= htmlspecialchars($item['pembeli_kota'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                    <div class="flex items-center gap-2">
                                                        <i class="ph-fill ph-package text-[13px] text-[#272727] shrink-0" aria-hidden="true"></i>
                                                        <span class="truncate">Kondisi: <?= htmlspecialchars($item['taw_kondisi'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                    <div class="flex items-center gap-2">
                                                        <i class="ph-bold ph-calendar-blank text-[13px] text-[#272727] shrink-0" aria-hidden="true"></i>
                                                        <span class="truncate"><?= $dateLabel ?>: <?= htmlspecialchars($item['waktu_ajukan'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                </div>

                                                <!-- Status & Ringkasan Penawaran -->
                                                <div class="space-y-1.5 min-w-0">
                                                    <div class="inline-flex items-center gap-1.5 text-xs font-bold <?= htmlspecialchars($statusMeta['textClass'], ENT_QUOTES, 'UTF-8') ?>">
                                                        <?php if ($statusMeta['icon'] !== ''): ?>
                                                            <i class="<?= htmlspecialchars($statusMeta['icon'], ENT_QUOTES, 'UTF-8') ?> text-[14px]" aria-hidden="true"></i>
                                                        <?php endif; ?>
                                                        <span><?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>

                                                    <?php if ($statusKey === 'counter_offer'): ?>
                                                        <p class="text-[11px] text-[#52525B]">Penawaran balasan:</p>
                                                    <?php endif; ?>

                                                    <?php
                                                    $tawUnitLabel = (int)$item['taw_units'] . ' unit';
                                                    $incUnitLabel = (int)$item['inc_units'] . ' unit';
                                                    $tawSummaryText = (int)$item['taw_count'] > 1
                                                        ? ((int)$item['taw_count'] . ' produk (' . $tawUnitLabel . ')')
                                                        : ($tawUnitLabel . ' barang');
                                                    $incSummaryText = (int)$item['inc_count'] > 1
                                                        ? ((int)$item['inc_count'] . ' produk (' . $incUnitLabel . ')')
                                                        : ($incUnitLabel . ' barang');
                                                    ?>
                                                    <?php if ($activeDana > 0 && $activePihak !== 'tidak_ada'): ?>
                                                        <p class="text-xs sm:text-[13px] font-bold text-[#272727] tabular-nums">
                                                            <?php if ($activePihak === 'pembeli'): ?>
                                                                <?= htmlspecialchars($tawSummaryText, ENT_QUOTES, 'UTF-8') ?> + pembeli tambah <?= htmlspecialchars(formatRupiah($activeDana), ENT_QUOTES, 'UTF-8') ?>
                                                            <?php else: ?>
                                                                <?= htmlspecialchars($tawSummaryText, ENT_QUOTES, 'UTF-8') ?> (kamu tambah <?= htmlspecialchars(formatRupiah($activeDana), ENT_QUOTES, 'UTF-8') ?>)
                                                            <?php endif; ?>
                                                        </p>
                                                    <?php else: ?>
                                                        <p class="text-xs sm:text-[13px] font-bold text-[#272727]">
                                                            <?= htmlspecialchars($tawSummaryText, ENT_QUOTES, 'UTF-8') ?> ditukar <?= htmlspecialchars($incSummaryText, ENT_QUOTES, 'UTF-8') ?>
                                                        </p>
                                                        <div>
                                                            <span class="inline-block px-2.5 py-1 rounded-[4px] bg-[#F4F4F5] text-[#52525B] text-[11px] font-medium">
                                                                Tanpa tambahan uang
                                                            </span>
                                                        </div>
                                                    <?php endif; ?>

                                                    <?php if ($item['is_quote_asli']): ?>
                                                        <p class="text-xs italic text-[#52525B] leading-relaxed line-clamp-2">
                                                            &ldquo;<?= htmlspecialchars($item['pesan_kontekstual'], ENT_QUOTES, 'UTF-8') ?>&rdquo;
                                                        </p>
                                                    <?php endif; ?>
                                                </div>
                                            </div>

                                            <!-- Baris Bawah: Tombol Aksi -->
                                            <div class="flex flex-wrap sm:flex-nowrap items-center gap-2.5">
                                                <?php if ($statusKey === 'pending'): ?>
                                                    <?php if ($item['can_act']): ?>
                                                        <form method="POST" action="pengajuan_barter.php" class="flex-1 sm:flex-[1.1]"
                                                            data-confirm-title="Terima Kesepakatan Barter"
                                                            data-confirm-message="<?= htmlspecialchars($confirmTerimaMsg, ENT_QUOTES, 'UTF-8') ?>"
                                                            data-confirm-btn="Ya, Terima & Lanjut Checkout"
                                                            data-confirm-variant="warning">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                                            <input type="hidden" name="action" value="terima_barter" />
                                                            <input type="hidden" name="barter_id" value="<?= $bid ?>" />
                                                            <input type="hidden" name="return_tab" value="<?= htmlspecialchars($initialTab, ENT_QUOTES, 'UTF-8') ?>" class="barter-return-tab" />
                                                            <button type="submit"
                                                                class="w-full h-[38px] px-4 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold rounded-[3px] inline-flex items-center justify-center gap-1.5 transition cursor-pointer">
                                                                <i class="ph-bold ph-check text-xs shrink-0" aria-hidden="true"></i>
                                                                <span>Terima</span>
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <button type="button" disabled
                                                            class="flex-1 sm:flex-[1.1] h-[38px] px-4 bg-brand-yellow text-[#272727] text-xs font-bold rounded-[3px] inline-flex items-center justify-center gap-1.5 opacity-45 cursor-not-allowed">
                                                            <i class="ph-bold ph-check text-xs shrink-0" aria-hidden="true"></i>
                                                            <span>Terima</span>
                                                        </button>
                                                    <?php endif; ?>

                                                    <button type="button"
                                                        data-action="tolak-barter"
                                                        <?= $item['can_reject'] ? '' : 'disabled' ?>
                                                        class="flex-1 sm:flex-[1.1] h-[38px] px-4 bg-white text-[#272727] border border-[#272727]/60 text-xs font-semibold rounded-[3px] inline-flex items-center justify-center gap-1.5 transition <?= $item['can_reject'] ? 'hover:bg-gray-50 active:scale-[0.99] cursor-pointer' : 'opacity-45 cursor-not-allowed' ?>">
                                                        <i class="ph-bold ph-x text-xs shrink-0" aria-hidden="true"></i>
                                                        <span>Tolak</span>
                                                    </button>

                                                    <a href="<?= htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                        class="w-full sm:w-auto sm:flex-[2] h-[38px] px-5 bg-[#333333] hover:bg-[#1F1F1F] active:scale-[0.99] text-white text-xs font-semibold rounded-[3px] inline-flex items-center justify-center gap-2 transition">
                                                        <i class="ph ph-eye text-sm shrink-0" aria-hidden="true"></i>
                                                        <span>Lihat Detail</span>
                                                    </a>
                                                <?php else: ?>
                                                    <a href="<?= htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                        class="w-full h-[38px] px-5 bg-[#333333] hover:bg-[#1F1F1F] active:scale-[0.99] text-white text-xs font-semibold rounded-[3px] inline-flex items-center justify-center gap-2 transition">
                                                        <i class="ph ph-eye text-sm shrink-0" aria-hidden="true"></i>
                                                        <span>Lihat Detail</span>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </div>

                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <!-- Empty State saat Tab Filter Kosong -->
                        <div id="barter-empty-state" class="hidden bg-white px-6 py-12 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-12 h-12 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-arrows-left-right text-2xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3 text-sm font-bold text-[#272727]">
                                Belum ada pengajuan barter pada filter ini
                            </h2>
                            <p class="mt-1 text-xs text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Pengajuan tukar tambah yang sesuai dengan kategori status terpilih akan muncul di sini.
                            </p>
                            <button type="button" id="barter-reset-filter"
                                class="mt-4 min-h-[40px] inline-flex items-center justify-center bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition">
                                Tampilkan Semua Pengajuan
                            </button>
                        </div>
                    <?php else: ?>
                        <!-- Empty State Awal -->
                        <div class="bg-white px-6 py-14 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-14 h-14 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-arrows-left-right text-3xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3.5 text-sm sm:text-base font-bold text-[#272727]">
                                Belum ada pengajuan barter dari pembeli
                            </h2>
                            <p class="mt-1 text-xs sm:text-[13px] text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Aktifkan opsi Bisa Barter pada produk di katalog tokomu agar pembeli dapat mengajukan tukar tambah barang.
                            </p>
                            <a href="katalog.php"
                                class="mt-5 min-h-[42px] inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-5 py-2.5 rounded-[2px] transition">
                                <i class="ph ph-storefront text-sm" aria-hidden="true"></i>
                                <span>Kelola Katalog Toko</span>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($pengajuanBarterList)): ?>
                    <nav id="barter-pagination" aria-label="Navigasi halaman pengajuan barter"
                        class="flex items-center justify-center gap-1.5 sm:gap-3 mt-8 mb-4 select-none">
                    </nav>
                <?php endif; ?>

            </section>
        </div>
    </main>

    <!-- Modal Dialog: Tolak Pengajuan Barter -->
    <dialog id="modal-tolak-seller"
        aria-labelledby="tolak-seller-title"
        class="p-0 bg-transparent max-w-[440px] w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white border border-gray-200 rounded-lg shadow-lg p-5 text-left max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 pb-2.5">
                <div class="min-w-0">
                    <h2 id="tolak-seller-title" class="text-[15px] font-bold text-[#18181B] tracking-tight">
                        Tolak Pengajuan Barter
                    </h2>
                    <p id="tolak-seller-subtitle" class="text-xs text-gray-500 mt-0.5 truncate"></p>
                </div>
                <button type="button" data-close-tolak-seller
                    aria-label="Tutup modal tolak barter"
                    class="w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-400 hover:text-[#272727] hover:bg-gray-100 rounded-md transition shrink-0">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>

            <form id="form-tolak-seller" method="POST" action="pengajuan_barter.php" class="mt-3.5 space-y-3.5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="tolak_barter" />
                <input type="hidden" name="barter_id" id="input-barter-id-tolak" value="" />
                <input type="hidden" name="alasan_tolak" id="input-alasan-tolak-hidden" value="" />
                <input type="hidden" name="return_tab" value="<?= htmlspecialchars($initialTab, ENT_QUOTES, 'UTF-8') ?>" class="barter-return-tab" />

                <div class="space-y-2">
                    <span class="block text-xs font-semibold text-[#272727]">Pilihan cepat</span>
                    <div class="space-y-1.5">
                        <?php foreach (['Barang tukaran belum sesuai kebutuhan', 'Selisih tambahan dana belum cocok', 'Kondisi barang tukaran kurang sesuai', 'Sudah ada pengajuan lain yang lebih cocok'] as $preset): ?>
                            <label class="flex items-center gap-2.5 px-3 py-2 rounded-md border border-gray-200 hover:border-gray-300 bg-white has-[:checked]:bg-gray-50 has-[:checked]:border-[#272727] text-xs text-[#272727] transition">
                                <input type="checkbox" value="<?= htmlspecialchars($preset, ENT_QUOTES, 'UTF-8') ?>"
                                    class="seller-reject-cb w-4 h-4 rounded border-gray-300 accent-[#272727] shrink-0" />
                                <span><?= htmlspecialchars($preset, ENT_QUOTES, 'UTF-8') ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div>
                    <label for="input-alasan-tolak-seller" class="block text-xs font-semibold text-[#272727] mb-1">
                        Alasan tambahan <span class="font-normal text-gray-500">(Opsional)</span>
                    </label>
                    <textarea id="input-alasan-tolak-seller"
                        rows="2"
                        maxlength="200"
                        placeholder="Tulis catatan penolakan untuk pembeli..."
                        class="w-full bg-white border border-gray-200 rounded-md px-3 py-2 text-xs text-[#272727] placeholder-gray-400 focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition resize-none"></textarea>
                </div>

                <div class="pt-2.5 border-t border-gray-100 flex items-center justify-end gap-2">
                    <button type="button" data-close-tolak-seller
                        class="min-h-[40px] px-4 py-2 text-xs font-semibold text-[#272727] bg-white hover:bg-gray-50 border border-gray-300 rounded-md transition">
                        Batal
                    </button>
                    <button type="submit" id="submit-tolak-seller"
                        class="min-h-[40px] px-4 py-2 text-xs font-bold text-white bg-[#DC2626] hover:bg-[#B91C1C] active:scale-[0.98] rounded-md transition">
                        Ya, Tolak Barter
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <?php require_once 'components/confirm_modal.php'; ?>

    <div id="barter-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const PER_PAGE = 4;
            const cards = Array.from(document.querySelectorAll('[data-barter-card]'));
            const tabs = Array.from(document.querySelectorAll('[data-barter-tab]'));
            const returnTabInputs = Array.from(document.querySelectorAll('.barter-return-tab'));
            const emptyState = document.getElementById('barter-empty-state');
            const resetFilterBtn = document.getElementById('barter-reset-filter');
            const paginationNav = document.getElementById('barter-pagination');
            const toast = document.getElementById('barter-toast');
            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            let activeTab = <?= json_encode($initialTab, JSON_UNESCAPED_UNICODE) ?>;
            let currentPage = 1;
            let toastTimer = null;

            const modalTolak = document.getElementById('modal-tolak-seller');
            const formTolak = document.getElementById('form-tolak-seller');
            const inputBarterIdTolak = document.getElementById('input-barter-id-tolak');
            const inputAlasanHidden = document.getElementById('input-alasan-tolak-hidden');
            const inputAlasanText = document.getElementById('input-alasan-tolak-seller');
            const tolakSubtitle = document.getElementById('tolak-seller-subtitle');
            const submitBtnTolak = document.getElementById('submit-tolak-seller');

            function showToast(message, type) {
                if (!toast || !message) return;
                toast.textContent = message;
                toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500');
                toast.classList.add(type === 'error' ? 'border-red-500' : 'border-brand-yellow');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 4000);
            }

            function getFilteredCards() {
                if (activeTab === 'semua') return cards;
                return cards.filter(function(c) {
                    return c.getAttribute('data-tab-group') === activeTab;
                });
            }

            function renderPagination(totalItems) {
                if (!paginationNav) return;
                const totalPages = Math.max(1, Math.ceil(totalItems / PER_PAGE));
                if (totalItems === 0 || totalPages <= 1) {
                    paginationNav.innerHTML = '';
                    paginationNav.classList.add('hidden');
                    return;
                }
                paginationNav.classList.remove('hidden');
                if (currentPage > totalPages) currentPage = totalPages;

                paginationNav.innerHTML = '';
                for (let p = 1; p <= totalPages; p++) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.textContent = String(p);
                    btn.className = p === currentPage
                        ? 'min-w-[36px] min-h-[36px] px-3 py-1 rounded-[2px] bg-brand-yellow text-[#272727] text-xs font-bold'
                        : 'min-w-[36px] min-h-[36px] px-3 py-1 rounded-[2px] bg-white border border-gray-200 text-[#272727] text-xs font-semibold hover:bg-gray-50';
                    btn.addEventListener('click', function() {
                        currentPage = p;
                        render();
                    });
                    paginationNav.appendChild(btn);
                }
            }

            function render() {
                const filtered = getFilteredCards();
                const start = (currentPage - 1) * PER_PAGE;
                const end = start + PER_PAGE;

                cards.forEach(function(c) { c.classList.add('hidden'); });
                filtered.slice(start, end).forEach(function(c) { c.classList.remove('hidden'); });

                if (emptyState) {
                    emptyState.classList.toggle('hidden', filtered.length > 0);
                }
                renderPagination(filtered.length);

                tabs.forEach(function(tab) {
                    const isSel = tab.getAttribute('data-barter-tab') === activeTab;
                    tab.setAttribute('aria-selected', isSel ? 'true' : 'false');
                    tab.classList.toggle('bg-brand-yellow', isSel);
                    tab.classList.toggle('border-brand-yellow', isSel);
                    tab.classList.toggle('font-semibold', isSel);
                    tab.classList.toggle('bg-white', !isSel);
                    tab.classList.toggle('border-gray-200/90', !isSel);
                    tab.classList.toggle('font-medium', !isSel);
                    tab.classList.toggle('hover:bg-gray-50', !isSel);
                });

                returnTabInputs.forEach(function(inp) {
                    inp.value = activeTab;
                });
            }

            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    activeTab = this.getAttribute('data-barter-tab') || 'semua';
                    currentPage = 1;
                    render();
                });
            });

            if (resetFilterBtn) {
                resetFilterBtn.addEventListener('click', function() {
                    activeTab = 'semua';
                    currentPage = 1;
                    render();
                });
            }

            cards.forEach(function(card) {
                const tolakBtn = card.querySelector('[data-action="tolak-barter"]');

                if (tolakBtn && modalTolak) {
                    tolakBtn.addEventListener('click', function() {
                        inputBarterIdTolak.value = card.getAttribute('data-barter-id') || '';
                        tolakSubtitle.textContent = (card.getAttribute('data-pembeli-nama') || '') + ' untuk ' + (card.getAttribute('data-inc-nama') || '');
                        modalTolak.querySelectorAll('.seller-reject-cb').forEach(function(cb) { cb.checked = false; });
                        if (inputAlasanText) inputAlasanText.value = '';
                        if (submitBtnTolak) submitBtnTolak.disabled = false;
                        modalTolak.showModal();
                    });
                }
            });

            if (formTolak && modalTolak) {
                formTolak.addEventListener('submit', function() {
                    const selected = Array.from(modalTolak.querySelectorAll('.seller-reject-cb:checked'))
                        .map(function(cb) { return cb.value.trim(); })
                        .filter(Boolean);
                    const custom = inputAlasanText ? inputAlasanText.value.trim() : '';
                    if (custom) selected.push(custom);
                    if (inputAlasanHidden) {
                        inputAlasanHidden.value = selected.join('; ').slice(0, 255);
                    }
                    if (submitBtnTolak) submitBtnTolak.disabled = true;
                });
            }

            document.querySelectorAll('[data-close-tolak-seller]').forEach(function(btn) {
                btn.addEventListener('click', function() { if (modalTolak && modalTolak.open) modalTolak.close(); });
            });

            if (modalTolak) {
                modalTolak.addEventListener('click', function(e) {
                    if (e.target === modalTolak && modalTolak.open) modalTolak.close();
                });
            }

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }

            if (cards.length > 0) {
                render();
            }
        })();
    </script>
</body>

</html>
