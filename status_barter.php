<?php
// status_barter.php - Halaman Status Barter (Terintegrasi Database MySQL PDO)
require_once "auth.php";

if (!isLoggedIn()) {
    $redirectUrl = "status_barter.php" . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header("Location: login.php?redirect=" . urlencode($redirectUrl));
    exit;
}

$db = getDbConnection();
ensureBarterSchemaColumns($db);
sinkronkanKadaluarsaBarter($db);
$userId = (int)$_SESSION['user_id'];

// Sinkronkan data pengguna terbaru dari database
$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, alamat, is_verified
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

if (empty($_SESSION['csrf_barter'])) {
    $_SESSION['csrf_barter'] = bin2hex(random_bytes(32));
}
$csrfBarter = $_SESSION['csrf_barter'];

$barterFlashMessage = '';
if (!empty($_SESSION['barter_flash']) && is_array($_SESSION['barter_flash'])) {
    $barterFlashMessage = trim((string)($_SESSION['barter_flash']['message'] ?? ''));
    unset($_SESSION['barter_flash']);
}

function formatTanggalIndoBarter(string $dateStr, bool $withTime = false, bool $shortMonth = false): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    static $monthsFull = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    static $monthsShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $m = (int)date('n', $ts);
    $monthLabel = $shortMonth ? $monthsShort[$m] : $monthsFull[$m];
    $formatted = date('j', $ts) . ' ' . $monthLabel . ' ' . date('Y', $ts);
    if ($withTime) {
        $formatted .= ', ' . date('H:i', $ts) . ' WIB';
    }
    return $formatted;
}

function formatRingkasWaktuBarter(string $dateStr): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    static $monthsShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $m = (int)date('n', $ts);
    return date('j', $ts) . ' ' . $monthsShort[$m] . ', ' . date('H:i', $ts) . ' WIB';
}

function ekstrakKotaBarter(?string $alamat): string
{
    $kota = formatAlamatRingkas($alamat, true);
    return $kota !== '' ? $kota : 'Indonesia';
}

function ringkasNamaProdukBarter(string $nama, int $maxLen = 32): string
{
    $clean = trim($nama);
    if (mb_strlen($clean) <= $maxLen) {
        return $clean;
    }
    return rtrim(mb_substr($clean, 0, $maxLen - 3)) . '...';
}

// ==========================================================
// POST HANDLER: Ajukan Barter Baru | Terima Barter | Batalkan | Tolak Penawaran
// ==========================================================
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['ajukan_barter_baru', 'terima_barter', 'batalkan_penawaran', 'tolak_penawaran'], true)
) {
    $action       = (string)$_POST['action'];
    $postedToken  = (string)($_POST['csrf_token'] ?? '');
    $reqBarterId  = isset($_POST['barter_id']) && is_numeric($_POST['barter_id']) ? (int)$_POST['barter_id'] : 0;
    $redirectSelf = 'status_barter.php' . ($reqBarterId > 0 ? '?id=' . $reqBarterId : '');

    if (!hash_equals($csrfBarter, $postedToken)) {
        $_SESSION['barter_flash'] = ['message' => 'Sesi form tidak valid. Silakan muat ulang halaman.'];
        header('Location: ' . $redirectSelf);
        exit;
    }

    try {
        $db->beginTransaction();

        // Kunci baris barter + produk diincar + produk ditawarkan (cegah race condition)
        $stmtLock = $db->prepare("
            SELECT b.*,
                   TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_batas_detik,
                   p_inc.id_penjual AS penjual_diincar,
                   p_inc.harga AS harga_diincar,
                   p_inc.stok AS stok_diincar,
                   p_inc.status_produk AS status_diincar,
                   p_inc.bisa_barter AS bisa_barter_diincar,
                   p_taw.id_penjual AS pemilik_tawar,
                   p_taw.stok AS stok_tawar,
                   p_taw.status_produk AS status_tawar
            FROM barter b
            JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
            WHERE b.id = ? AND (b.id_pembeli = ? OR p_inc.id_penjual = ?)
            FOR UPDATE
        ");
        $stmtLock->execute([$reqBarterId, $userId, $userId]);
        $targetBarter = $stmtLock->fetch();

        if (!$targetBarter) {
            $db->rollBack();
            $_SESSION['barter_flash'] = ['message' => 'Data barter tidak ditemukan atau tidak memiliki akses.'];
            header('Location: barter_buyer.php');
            exit;
        }

        $isBuyerActor  = ((int)$targetBarter['id_pembeli'] === $userId);
        $isSellerActor = ((int)$targetBarter['penjual_diincar'] === $userId);
        $curStatus     = (string)$targetBarter['status'];
        $qtyIncar      = max(1, (int)$targetBarter['kuantitas_diincar']);

        // Cek batas waktu kedaluwarsa sebelum memproses aksi aktif
        if (in_array($curStatus, ['pending', 'counter_offer'], true) && (int)$targetBarter['sisa_batas_detik'] <= 0) {
            $stmtExp = $db->prepare("UPDATE barter SET status = 'expired' WHERE id = ?");
            $stmtExp->execute([$reqBarterId]);
            $db->commit();
            $_SESSION['barter_flash'] = ['message' => 'Batas waktu sesi barter ini telah berakhir.'];
            header('Location: ' . $redirectSelf);
            exit;
        }

        if ($action === 'terima_barter') {
            $db->rollBack();
            $actorRole = $isSellerActor ? 'penjual' : 'pembeli';
            terimaKesepakatanBarterAtomik($db, $reqBarterId, $userId, $actorRole);

            $_SESSION['checkout_intent'] = [
                'source'     => 'barter',
                'barter_id'  => $reqBarterId,
                'created_at' => time(),
            ];
            header('Location: checkout.php');
            exit;
        }

        if ($action === 'ajukan_barter_baru') {
            $expectedStatus = $isSellerActor ? 'pending' : 'counter_offer';
            if ($curStatus !== $expectedStatus) {
                throw new RuntimeException(
                    $isSellerActor
                        ? 'Tawar balik hanya dapat dikirim saat giliran kamu merespons pengajuan pembeli.'
                        : 'Penawaran balik baru hanya dapat diajukan saat giliran kamu merespons penawaran penjual.'
                );
            }
            if ((int)$targetBarter['bisa_barter_diincar'] !== 1 || (string)$targetBarter['status_diincar'] !== 'tersedia' || (int)$targetBarter['stok_diincar'] < $qtyIncar) {
                throw new RuntimeException('Produk yang diincar sudah tidak tersedia atau stok tidak mencukupi.');
            }

            $currentOfferedId = (int)$targetBarter['id_produk_ditawarkan'];
            $newOfferedId = $currentOfferedId;
            if ($isBuyerActor && isset($_POST['id_produk_ditawarkan']) && is_numeric($_POST['id_produk_ditawarkan'])) {
                $newOfferedId = (int)$_POST['id_produk_ditawarkan'];
            }

            $penanggungPost = (string)($_POST['penanggung_dana'] ?? 'tidak_ada');
            $rawTambahan    = preg_replace('/[^\d]/', '', (string)($_POST['tambah_dana'] ?? '0'));
            $nominalInput   = $rawTambahan !== '' ? (int)$rawTambahan : 0;
            $tambahDana     = $penanggungPost === 'tidak_ada' ? 0 : $nominalInput;
            $catatanCounter = trim((string)($_POST['catatan_counter'] ?? ''));
            if (mb_strlen($catatanCounter) > 300) {
                throw new RuntimeException('Catatan penawaran maksimal 300 karakter.');
            }

            $validDana = validasiInputPenyesuaianBarter($penanggungPost, $tambahDana);
            if (!$validDana['ok']) {
                throw new RuntimeException((string)$validDana['message']);
            }
            $cleanPenanggung = (string)$validDana['penanggung_dana'];
            $cleanDana       = (int)$validDana['tambah_dana'];
            $newNetCash      = (int)$validDana['net_cash'];

            if ($isBuyerActor) {
                // BR-01: Anti Self-Transaction
                if ((int)$targetBarter['penjual_diincar'] === $userId) {
                    throw new RuntimeException('Kamu tidak dapat mengajukan barter pada produk milik sendiri (BR-01).');
                }
                // Kunci & validasi produk milik pembeli yang dipilih
                $stmtOffer = $db->prepare("
                    SELECT id, id_penjual, stok, status_produk
                    FROM produk
                    WHERE id = ?
                    FOR UPDATE
                ");
                $stmtOffer->execute([$newOfferedId]);
                $offerRow = $stmtOffer->fetch();

                if (!$offerRow || (int)$offerRow['id_penjual'] !== $userId) {
                    throw new RuntimeException('Barang yang kamu pilih tidak ditemukan di Katalog Saya.');
                }
                if ((int)$offerRow['id'] === (int)$targetBarter['id_produk_diincar']) {
                    throw new RuntimeException('Barang yang ditawarkan tidak boleh sama dengan produk yang diincar.');
                }
                if ((string)$offerRow['status_produk'] !== 'tersedia' || (int)$offerRow['stok'] <= 0) {
                    throw new RuntimeException('Barang yang kamu pilih sedang tidak tersedia atau stok habis.');
                }
            } else {
                if ((string)$targetBarter['status_tawar'] !== 'tersedia' || (int)$targetBarter['stok_tawar'] <= 0) {
                    throw new RuntimeException('Barang yang ditawarkan pembeli sedang tidak tersedia atau stok habis.');
                }
            }

            // Validasi koridor mengerucut NetCash (reset otomatis bila pembeli mengganti barang tukaran)
            $isSameProduct = ($newOfferedId === $currentOfferedId);
            $stmtRwLock = $db->prepare("
                SELECT id, id_produk_ditawarkan, pengirim_tawaran, penanggung_dana, tambah_dana, catatan, waktu
                FROM riwayat_barter
                WHERE id_barter = ?
                ORDER BY waktu DESC, id DESC
            ");
            $stmtRwLock->execute([$reqBarterId]);
            $rwDesc = $stmtRwLock->fetchAll();

            $epoch = ekstrakEpochRiwayatBarter($rwDesc, $currentOfferedId);
            $lastBuyerNet  = $epoch['last_buyer'] ? (int)$epoch['last_buyer']['net_cash'] : null;
            $lastSellerNet = $epoch['last_seller'] ? (int)$epoch['last_seller']['net_cash'] : null;

            $actorRole = $isSellerActor ? 'penjual' : 'pembeli';
            $rules = hitungAturanCounterBarter($lastBuyerNet, $lastSellerNet, $actorRole, $isSameProduct);
            if (!$rules['can_counter']) {
                throw new RuntimeException(
                    $isSellerActor
                        ? 'Selisih penawaran sudah bertemu pada kelipatan Rp 1.000. Silakan terima atau tolak penawaran pembeli.'
                        : 'Selisih penawaran sudah bertemu pada kelipatan Rp 1.000. Silakan terima penawaran penjual, tolak, atau ganti barang tukaran.'
                );
            }
            if ($newNetCash < (int)$rules['min_net_allowed'] || $newNetCash > (int)$rules['max_net_allowed']) {
                throw new RuntimeException(
                    'Pada barang tukaran yang sama, tawaran baru harus berada di antara "' . $rules['min_label'] . '" hingga "' . $rules['max_label'] . '".'
                );
            }

            $nextStatus = $isSellerActor ? 'counter_offer' : 'pending';
            $stmtUpd = $db->prepare("
                UPDATE barter
                SET id_produk_ditawarkan = ?,
                    status = ?,
                    batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                WHERE id = ?
            ");
            $stmtUpd->execute([$newOfferedId, $nextStatus, $reqBarterId]);

            $stmtInsRw = $db->prepare("
                INSERT INTO riwayat_barter (id_barter, id_produk_ditawarkan, pengirim_tawaran, penanggung_dana, tambah_dana, catatan)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmtInsRw->execute([
                $reqBarterId,
                $newOfferedId,
                $actorRole,
                $cleanPenanggung,
                $cleanDana,
                $catatanCounter !== '' ? $catatanCounter : null,
            ]);

            $db->commit();
            $_SESSION['barter_flash'] = [
                'message' => $isSellerActor
                    ? 'Penawaran balik barter berhasil dikirim ke pembeli.'
                    : 'Penawaran barter balasan berhasil dikirim ke penjual.',
            ];
            header('Location: ' . $redirectSelf);
            exit;
        }

        if ($action === 'batalkan_penawaran') {
            if (!$isBuyerActor) {
                throw new RuntimeException('Hanya pembeli yang dapat membatalkan pengajuan barter awal.');
            }
            if ($curStatus !== 'pending') {
                throw new RuntimeException('Penawaran barter tidak dapat dibatalkan karena penjual sudah merespons atau sesi sudah berakhir.');
            }

            $targetProdukId = (int)$targetBarter['id_produk_diincar'];
            $stmtCancel = $db->prepare("
                DELETE FROM barter
                WHERE id = ? AND id_pembeli = ? AND status = 'pending'
            ");
            $stmtCancel->execute([$reqBarterId, $userId]);

            $db->commit();
            $_SESSION['checkout_flash'] = ['message' => 'Penawaran barter berhasil dibatalkan. Kamu dapat langsung mengajukan barter baru.'];
            header('Location: detail_produk.php?id=' . $targetProdukId);
            exit;
        }

        if ($action === 'tolak_penawaran') {
            $expectedStatus = $isSellerActor ? 'pending' : 'counter_offer';
            if ($curStatus !== $expectedStatus) {
                throw new RuntimeException(
                    $isSellerActor
                        ? 'Pengajuan barter hanya dapat ditolak saat menunggu keputusan kamu.'
                        : 'Penawaran barter hanya dapat ditolak saat ada penawaran balik dari penjual.'
                );
            }

            $alasanRaw = trim((string)($_POST['alasan_tolak'] ?? ''));
            $alasanDb  = $alasanRaw !== '' ? mb_substr($alasanRaw, 0, 255) : null;
            $ditolakOleh = $isSellerActor ? 'penjual' : 'pembeli';

            $stmtReject = $db->prepare("
                UPDATE barter
                SET status = 'ditolak',
                    ditolak_oleh = ?,
                    alasan_tolak = ?
                WHERE id = ?
            ");
            $stmtReject->execute([$ditolakOleh, $alasanDb, $reqBarterId]);

            $db->commit();
            $_SESSION['barter_flash'] = ['message' => 'Penawaran barter telah ditolak.'];
            header('Location: ' . $redirectSelf);
            exit;
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['barter_flash'] = [
            'message' => $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Gagal memproses aksi barter. Silakan coba lagi.',
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }
}

// ==========================================================
// MUAT DATA BARTER DARI DATABASE
// ==========================================================
$barterIdParam = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : null;

$sqlBarterSelect = "
    SELECT b.*,
           TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_batas_detik,
           TIMESTAMPDIFF(SECOND, b.updated_at, NOW()) AS elapsed_since_update_detik,
           p_inc.id AS inc_id,
           p_inc.id_penjual AS inc_id_penjual,
           p_inc.nama_produk AS inc_nama,
           p_inc.foto AS inc_foto,
           p_inc.harga AS inc_harga,
           p_inc.stok AS inc_stok,
           p_inc.kondisi AS inc_kondisi,
           p_inc.deskripsi AS inc_deskripsi,
           p_inc.status_produk AS inc_status_produk,
           k_inc.nama_kategori AS inc_kategori,
           u_penj.nama AS penjual_nama,
           u_penj.alamat AS penjual_alamat,
           u_penj.is_verified AS penjual_verified,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p_inc.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS inc_foto_galeri,
           p_taw.id AS taw_id,
           p_taw.nama_produk AS taw_nama,
           p_taw.foto AS taw_foto,
           p_taw.harga AS taw_harga,
           p_taw.stok AS taw_stok,
           p_taw.kondisi AS taw_kondisi,
           p_taw.status_produk AS taw_status_produk,
           k_taw.nama_kategori AS taw_kategori,
           u_pemb.nama AS pembeli_nama,
           u_pemb.alamat AS pembeli_alamat,
           u_pemb.is_verified AS pembeli_verified,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p_taw.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS taw_foto_galeri
    FROM barter b
    JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
    JOIN kategori k_inc ON k_inc.id = p_inc.id_kategori
    JOIN pengguna u_penj ON u_penj.id = p_inc.id_penjual
    JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
    JOIN kategori k_taw ON k_taw.id = p_taw.id_kategori
    JOIN pengguna u_pemb ON u_pemb.id = b.id_pembeli
";

$barterRow   = null;
$riwayatRows = [];
$katalogSaya = [];
$sellerStats = [
    'rating_toko'       => null,
    'total_ulasan_toko' => 0,
    'transaksi_selesai' => 0,
    'total_transaksi'   => 0,
];

try {
    if ($barterIdParam !== null) {
        $stmtBarter = $db->prepare($sqlBarterSelect . " WHERE b.id = ? AND (b.id_pembeli = ? OR p_inc.id_penjual = ? OR ? = 'admin') LIMIT 1");
        $stmtBarter->execute([$barterIdParam, $userId, $userId, $currentUser['peran']]);
        $barterRow = $stmtBarter->fetch() ?: null;
    } else {
        $stmtBarter = $db->prepare($sqlBarterSelect . " WHERE b.id_pembeli = ? OR p_inc.id_penjual = ? ORDER BY b.updated_at DESC, b.id DESC LIMIT 1");
        $stmtBarter->execute([$userId, $userId]);
        $barterRow = $stmtBarter->fetch() ?: null;
    }

    if (!$barterRow) {
        header("Location: barter_buyer.php");
        exit;
    }

    // Sinkronkan kedaluwarsa sesi (termasuk timeout Dual-Checkout 1 jam) sebelum merender
    sinkronkanKadaluarsaBarter($db, (int)$barterRow['id']);
    if ($barterIdParam !== null) {
        $stmtBarter->execute([$barterIdParam, $userId, $userId, $currentUser['peran']]);
    } else {
        $stmtBarter->execute([$userId, $userId]);
    }
    $barterRow = $stmtBarter->fetch() ?: $barterRow;

    // Muat riwayat barter dari DB lengkap dengan snapshot produk per putaran
    $stmtRiwayat = $db->prepare("
        SELECT rb.id, rb.id_produk_ditawarkan, rb.pengirim_tawaran, rb.penanggung_dana, rb.tambah_dana, rb.catatan, rb.waktu,
               pr_rw.nama_produk AS nama_produk_putaran,
               pr_rw.harga AS harga_produk_putaran
        FROM riwayat_barter rb
        LEFT JOIN produk pr_rw ON pr_rw.id = rb.id_produk_ditawarkan
        WHERE rb.id_barter = ?
        ORDER BY rb.waktu DESC, rb.id DESC
    ");
    $stmtRiwayat->execute([(int)$barterRow['id']]);
    $riwayatRows = $stmtRiwayat->fetchAll();

    // Muat statistik penjual dari DB
    $idPenjual = (int)$barterRow['inc_id_penjual'];
    $stmtSeller = $db->prepare("
        SELECT
            (SELECT AVG(ul.rating)
             FROM ulasan ul
             JOIN produk pr ON ul.id_produk = pr.id
             WHERE pr.id_penjual = ?) AS rating_toko,
            (SELECT COUNT(ul.id)
             FROM ulasan ul
             JOIN produk pr ON ul.id_produk = pr.id
             WHERE pr.id_penjual = ?) AS total_ulasan_toko,
            (SELECT COUNT(DISTINCT ps.id)
             FROM detail_pesanan dp
             JOIN pesanan ps ON dp.id_pesanan = ps.id
             JOIN produk pr ON dp.id_produk = pr.id
             WHERE pr.id_penjual = ? AND ps.status_pesanan = 'selesai') AS transaksi_selesai,
            (SELECT COUNT(DISTINCT ps.id)
             FROM detail_pesanan dp
             JOIN pesanan ps ON dp.id_pesanan = ps.id
             JOIN produk pr ON dp.id_produk = pr.id
             WHERE pr.id_penjual = ?) AS total_transaksi
    ");
    $stmtSeller->execute([$idPenjual, $idPenjual, $idPenjual, $idPenjual]);
    $sellerStats = $stmtSeller->fetch() ?: $sellerStats;

    // Muat Katalog Saya hanya untuk sisi pembeli (untuk ganti barang tukaran pada modal Tawar Balik)
    if ((int)$barterRow['inc_id_penjual'] !== $userId) {
        $stmtKatalog = $db->prepare("
            SELECT id, nama_produk, harga
            FROM produk
            WHERE id_penjual = ?
              AND status_produk = 'tersedia'
              AND stok > 0
              AND id <> ?
            ORDER BY created_at DESC, id DESC
        ");
        $stmtKatalog->execute([$userId, (int)$barterRow['inc_id']]);
        $katalogSaya = $stmtKatalog->fetchAll();
    }
} catch (PDOException $e) {
    header("Location: barter_buyer.php");
    exit;
}

// ==========================================================
// MAPPING DATA TAMPILAN
// ==========================================================
$barterId     = (int)$barterRow['id'];
$statusKey    = (string)$barterRow['status'];
$qtyIncar     = max(1, (int)$barterRow['kuantitas_diincar']);
$stokIncar    = (int)$barterRow['inc_stok'];
$statusProduk = (string)$barterRow['inc_status_produk'];

$nilaiBarangKamu   = (int)$barterRow['taw_harga'];
$nilaiProdukTujuan = (int)$barterRow['inc_harga'];
$biayaEscrowBarter = 5000;
$currentOfferedId  = (int)$barterRow['taw_id'];
$idPenjualTujuan   = (int)$barterRow['inc_id_penjual'];

$isSellerView  = ($idPenjualTujuan === $userId);
$isBuyerView   = !$isSellerView;
$viewerRole    = $isSellerView ? 'penjual' : 'pembeli';
$navActivePage = $isSellerView ? 'pengajuan_barter' : 'barter';
$backListUrl   = $isSellerView ? 'pengajuan_barter.php' : 'barter_buyer.php';
$backListLabel = $isSellerView ? 'Kembali ke Pengajuan Barter' : 'Kembali ke Daftar Barter';
$isMyTurn      = ($isSellerView && $statusKey === 'pending') || ($isBuyerView && $statusKey === 'counter_offer');
$isWaitingTurn = ($isBuyerView && $statusKey === 'pending') || ($isSellerView && $statusKey === 'counter_offer');

$epochInfo     = ekstrakEpochRiwayatBarter($riwayatRows, $currentOfferedId);
$latestOffer   = $epochInfo['latest'];
$lastBuyerNet  = $epochInfo['last_buyer'] ? (int)$epochInfo['last_buyer']['net_cash'] : null;
$lastSellerNet = $epochInfo['last_seller'] ? (int)$epochInfo['last_seller']['net_cash'] : null;

$counterRulesSameItem = hitungAturanCounterBarter($lastBuyerNet, $lastSellerNet, $viewerRole, true);
$checkoutState        = $statusKey === 'diterima'
    ? ambilStatusCheckoutBarter($db, $barterId, (int)$barterRow['id_pembeli'], $idPenjualTujuan)
    : ['buyer_paid' => false, 'seller_paid' => false, 'both_paid' => false, 'paid_count' => 0, 'buyer_order' => null, 'seller_order' => null];

$waktuPembeli = null;
$waktuPenjual = null;
foreach ($riwayatRows as $rw) {
    if ($rw['pengirim_tawaran'] === 'pembeli' && $waktuPembeli === null) {
        $waktuPembeli = (string)$rw['waktu'];
    }
    if ($rw['pengirim_tawaran'] === 'penjual' && $waktuPenjual === null) {
        $waktuPenjual = (string)$rw['waktu'];
    }
}

if ($statusKey === 'diterima') {
    $tambahanUangAktif = max(0, (int)$barterRow['tambah_dana_deal']);
    $penanggungAktif   = (string)($barterRow['penanggung_dana_deal'] ?? ($tambahanUangAktif > 0 ? 'pembeli' : 'tidak_ada'));
} elseif ($latestOffer !== null) {
    $tambahanUangAktif = (int)$latestOffer['tambah_dana'];
    $penanggungAktif   = (string)$latestOffer['penanggung_dana'];
} else {
    $tambahanUangAktif = max(0, (int)$barterRow['tambah_dana_deal']);
    $penanggungAktif   = (string)($barterRow['penanggung_dana_deal'] ?? 'tidak_ada');
}
if ($tambahanUangAktif <= 0) {
    $penanggungAktif = 'tidak_ada';
}

$activeBadgeMeta = formatBadgePenyesuaianBarter($penanggungAktif, $tambahanUangAktif, $viewerRole);
$totalNilaiPenawaran = $penanggungAktif === 'pembeli'
    ? ($nilaiBarangKamu + $tambahanUangAktif)
    : ($penanggungAktif === 'penjual' ? max(0, $nilaiBarangKamu - $tambahanUangAktif) : $nilaiBarangKamu);
$buyerCheckoutCash  = $penanggungAktif === 'pembeli' ? $tambahanUangAktif : 0;
$sellerCheckoutCash = $penanggungAktif === 'penjual' ? $tambahanUangAktif : 0;
$myCheckoutCash     = $isSellerView ? $sellerCheckoutCash : $buyerCheckoutCash;
$myPaid             = $isSellerView ? (bool)$checkoutState['seller_paid'] : (bool)$checkoutState['buyer_paid'];
$otherPaid          = $isSellerView ? (bool)$checkoutState['buyer_paid'] : (bool)$checkoutState['seller_paid'];

// Bedakan feedback status 'gagal' sesuai kondisi aktual produk & sisa stok (ADR-0002 / BR-03)
if ($statusProduk === 'habis' || $stokIncar <= 0) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Produk Habis)',
        'judul'     => 'Produk Tujuan Sudah Habis Terjual',
        'deskripsi' => 'Sesi barter ditutup otomatis karena produk tujuan sudah habis terjual.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'nonaktif') {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Produk Nonaktif)',
        'judul'     => 'Produk Tujuan Dinonaktifkan Penjual',
        'deskripsi' => 'Penjual sedang menonaktifkan produk tujuan untuk sementara sehingga sesi barter ditutup.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'tersedia' && $stokIncar < $qtyIncar) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Stok Tidak Cukup)',
        'judul'     => 'Sisa Stok Tidak Mencukupi',
        'deskripsi' => 'Sisa stok produk tujuan (' . $stokIncar . ' unit) tidak lagi mencukupi permintaan barter kamu. Kamu dapat mengajukan barter baru sesuai stok tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} else {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Stok Kembali Tersedia)',
        'judul'     => 'Sesi Sebelumnya Gagal, Produk Kembali Tersedia',
        'deskripsi' => 'Sesi barter sebelumnya gagal saat stok sempat habis, namun saat ini produk tersedia kembali. Kamu dapat mengajukan barter baru.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
}

$statusMap = [
    'pending' => [
        'badge'     => $isSellerView ? 'Giliran Kamu' : 'Menunggu Penjual',
        'label'     => $isSellerView ? 'Menunggu Keputusan Kamu' : 'Menunggu Tinjauan Penjual',
        'judul'     => $isSellerView ? 'Pembeli Mengajukan Penawaran Barter' : 'Menunggu Respons dari Penjual',
        'deskripsi' => $isSellerView
            ? 'Tinjau barang tukaran dari pembeli. Kamu dapat menerima kesepakatan, mengirim tawar balik, atau menolak pengajuan ini.'
            : 'Pengajuan barter kamu telah dikirim ke penjual. Pantau halaman ini untuk melihat persetujuan atau penawaran balik dari penjual.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'counter_offer' => [
        'badge'     => $isSellerView ? 'Menunggu Pembeli' : 'Penawaran Balik',
        'label'     => $isSellerView ? 'Menunggu Respons Pembeli' : 'Penawaran Balik dari Penjual',
        'judul'     => $isSellerView ? 'Menunggu Keputusan dari Pembeli' : 'Penjual Memberikan Penawaran Balik',
        'deskripsi' => $isSellerView
            ? 'Penawaran balik kamu telah dikirim ke pembeli. Pantau halaman ini untuk melihat persetujuan atau penawaran balasan dari pembeli.'
            : 'Penjual meninjau barang barter kamu dan memberikan penawaran balik. Kamu dapat menerima, mengajukan barter baru, atau menolak penawaran ini.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'diterima' => [
        'badge'     => $checkoutState['both_paid'] ? 'Selesai Checkout' : 'Disetujui',
        'label'     => $checkoutState['both_paid'] ? 'Dual-Checkout Lunas' : 'Barter Disetujui (Dual-Checkout)',
        'judul'     => $checkoutState['both_paid']
            ? 'Kedua Pihak Telah Menyelesaikan Pembayaran Rekber'
            : 'Kesepakatan Barter Tercapai',
        'deskripsi' => $checkoutState['both_paid']
            ? 'Pembayaran ongkir, proteksi, dan penyesuaian dana dari kedua belah pihak sudah diterima Rekber. Pengiriman kedua barang berjalan otomatis.'
            : 'Stok kedua barang ditahan selama 1 jam. Kedua pihak wajib menyelesaikan Checkout masing-masing ke Rekber sebelum pengiriman dimulai.',
        'step2'     => 'done',
        'step3'     => 'done',
    ],
    'ditolak' => [
        'badge'     => 'Ditolak',
        'label'     => $isSellerView
            ? (($barterRow['ditolak_oleh'] ?? '') === 'penjual' ? 'Kamu Menolak Pengajuan Barter' : 'Pembeli Menolak Penawaran Balik')
            : (($barterRow['ditolak_oleh'] ?? '') === 'pembeli' ? 'Kamu Menolak Penawaran Balik' : 'Penawaran Barter Ditolak'),
        'judul'     => 'Penawaran Barter Belum Disepakati',
        'deskripsi' => !empty($barterRow['alasan_tolak'])
            ? ('Alasan penolakan: "' . trim((string)$barterRow['alasan_tolak']) . '".' . ($isBuyerView ? ' Kamu dapat mengajukan barter baru setelah masa jeda 30 menit.' : ''))
            : ($isSellerView
                ? 'Penawaran barter pada sesi ini tidak mencapai kesepakatan dan telah ditutup.'
                : 'Penawaran barter pada sesi ini ditolak. Kamu masih dapat mengajukan barter baru setelah masa jeda 30 menit selama produk tersedia.'),
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'expired' => [
        'badge'     => 'Kedaluwarsa',
        'label'     => 'Batas Waktu Barter Habis',
        'judul'     => 'Sesi Barter Telah Berakhir',
        'deskripsi' => 'Batas waktu respons 30 menit atau batas waktu Dual-Checkout 1 jam telah berakhir. Stok produk yang sempat ditahan otomatis dikembalikan.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'gagal' => $gagalMeta,
];
$statusMeta = $statusMap[$statusKey] ?? $statusMap['pending'];

// Hitung countdown dari batas_waktu DB (untuk aktif) atau masa jeda 30 menit pasca 'ditolak'
// Gunakan selisih waktu langsung dari MySQL (TIMESTAMPDIFF) agar bebas selisih timezone PHP vs MySQL
$cooldownDetik = 0;
if ($statusKey === 'ditolak' && isset($barterRow['elapsed_since_update_detik'])) {
    $elapsedSec = max(0, (int)$barterRow['elapsed_since_update_detik']);
    $cooldownDetik = min(1800, max(0, 1800 - $elapsedSec));
}

$countdownLabel = 'Berakhir dalam:';
$countdownStr   = '00:00:00';
$showCountdown  = false;
if (in_array($statusKey, ['pending', 'counter_offer'], true) && isset($barterRow['sisa_batas_detik'])) {
    $showCountdown = true;
    $sisaDetik = max(0, (int)$barterRow['sisa_batas_detik']);
    $h = str_pad((string)floor($sisaDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($sisaDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($sisaDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
} elseif ($statusKey === 'diterima' && !$checkoutState['both_paid'] && isset($barterRow['sisa_batas_detik'])) {
    $showCountdown  = true;
    $countdownLabel = 'Batas Dual-Checkout:';
    $sisaDetik = max(0, (int)$barterRow['sisa_batas_detik']);
    $h = str_pad((string)floor($sisaDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($sisaDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($sisaDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
} elseif ($statusKey === 'ditolak' && $cooldownDetik > 0) {
    $showCountdown  = true;
    $countdownLabel = 'Dapat ajukan lagi dalam:';
    $h = str_pad((string)floor($cooldownDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($cooldownDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($cooldownDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
}

$createdBase  = (string)$barterRow['created_at'];
$tanggalMulai = formatTanggalIndoBarter($createdBase, false, false);
$waktuStep1   = $waktuPembeli ? formatRingkasWaktuBarter($waktuPembeli) : formatRingkasWaktuBarter($createdBase);
$waktuStep2   = $waktuPenjual ? formatRingkasWaktuBarter($waktuPenjual) : ($statusKey === 'pending' ? 'Sedang ditinjau' : formatRingkasWaktuBarter((string)$barterRow['updated_at']));
$waktuStep3   = $statusKey === 'diterima'
    ? ($checkoutState['both_paid'] ? 'Dual-Checkout Lunas' : 'Menunggu Dual-Checkout')
    : 'Menunggu konfirmasi';

// Susun riwayat tampil dari tabel `riwayat_barter` dengan catatan faktual & snapshot barang per putaran
$riwayatTampil = [];
foreach ($riwayatRows as $idx => $rw) {
    $isPenjual    = $rw['pengirim_tawaran'] === 'penjual';
    $danaItem     = max(0, (int)$rw['tambah_dana']);
    $pihakItem    = (string)($rw['penanggung_dana'] ?? ($danaItem > 0 ? 'pembeli' : 'tidak_ada'));
    $badgePutaran = formatBadgePenyesuaianBarter($pihakItem, $danaItem, $viewerRole);
    $namaBarangRw = trim((string)($rw['nama_produk_putaran'] ?? '')) ?: (string)$barterRow['taw_nama'];
    $catatanAsli  = trim((string)($rw['catatan'] ?? ''));

    if ($isPenjual) {
        $judulRiwayat = $isSellerView ? 'Kamu mengirim penawaran balik' : 'Penjual mengirim penawaran balik';
        $pesanDefault = $isSellerView ? 'Penawaran balik dikirim tanpa catatan tambahan.' : 'Penjual mengirim penawaran balik tanpa catatan tambahan.';
    } else {
        $judulRiwayat = $isSellerView ? ((string)$barterRow['pembeli_nama'] . ' mengirim penawaran barter') : 'Kamu mengirim penawaran barter';
        $pesanDefault = $isSellerView ? 'Pembeli mengirim penawaran tanpa catatan tambahan.' : 'Penawaran dikirim tanpa catatan tambahan.';
    }

    $riwayatTampil[] = [
        'aktor'        => $isPenjual ? 'penjual' : 'pembeli',
        'judul'        => $judulRiwayat,
        'status'       => $isPenjual ? 'Penawaran Balik' : 'Terkirim',
        'is_badge'     => $idx === 0,
        'barang_tawar' => ringkasNamaProdukBarter($namaBarangRw, 42),
        'dana_label'   => $badgePutaran['label'],
        'dana_class'   => $badgePutaran['badge_class'],
        'waktu'        => formatTanggalIndoBarter((string)$rw['waktu'], true, true),
        'catatan'      => $catatanAsli,
        'pesan'        => $catatanAsli !== '' ? $catatanAsli : $pesanDefault,
        'has_note'     => $catatanAsli !== '',
    ];
}

if (empty($riwayatTampil)) {
    $riwayatTampil[] = [
        'aktor'        => 'pembeli',
        'judul'        => $isSellerView ? ((string)$barterRow['pembeli_nama'] . ' mengirim penawaran barter') : 'Kamu mengirim penawaran barter',
        'status'       => 'Terkirim',
        'is_badge'     => false,
        'barang_tawar' => ringkasNamaProdukBarter((string)$barterRow['taw_nama'], 42),
        'dana_label'   => $activeBadgeMeta['label'],
        'dana_class'   => $activeBadgeMeta['badge_class'],
        'waktu'        => formatTanggalIndoBarter($createdBase, true, true),
        'catatan'      => '',
        'pesan'        => $isSellerView ? 'Pengajuan barter masuk dari pembeli.' : 'Pengajuan barter telah dikirim ke penjual.',
        'has_note'     => false,
    ];
}

// Statistik penjual
$totalUlasanToko  = (int)($sellerStats['total_ulasan_toko'] ?? 0);
$ratingTokoText   = $totalUlasanToko > 0
    ? number_format((float)$sellerStats['rating_toko'], 1) . ' / 5.0'
    : '0.0 / 5.0';
$ulasanTokoLabel  = $totalUlasanToko > 0
    ? $totalUlasanToko . ' Ulasan Toko'
    : 'Belum ada ulasan';

$totalTransaksi   = (int)($sellerStats['total_transaksi'] ?? 0);
$transaksiSelesai = (int)($sellerStats['transaksi_selesai'] ?? 0);
$persenSukses     = $totalTransaksi > 0
    ? (int)round(($transaksiSelesai / $totalTransaksi) * 100) . '%'
    : '100%';

$catSlug  = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$barterRow['inc_kategori']), 0, 5) ?: 'ITEM');
$idKode   = '#BAR-' . $catSlug . '-' . str_pad((string)$barterId, 4, '0', STR_PAD_LEFT);

$namaPenjual    = (string)$barterRow['penjual_nama'];
$inisialPenjual = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $namaPenjual), 0, 1) ?: 'L');
$kotaPenjual    = ekstrakKotaBarter($barterRow['penjual_alamat'] ?? null);
$namaPembeli    = (string)$barterRow['pembeli_nama'];
$inisialPembeli = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $namaPembeli), 0, 1) ?: 'U');
$kotaPembeli    = ekstrakKotaBarter($barterRow['pembeli_alamat'] ?? null);
$pembeliVerified = (int)($barterRow['pembeli_verified'] ?? 0) === 1;
$lawanNama      = $isSellerView ? $namaPembeli : $namaPenjual;

// Pilihan cepat alasan tolak sesuai peran
$rejectPresets = $isSellerView
    ? [
        'Barang tukaran belum sesuai kebutuhan',
        'Selisih tambahan dana belum cocok',
        'Kondisi barang tukaran kurang sesuai',
        'Sudah ada pengajuan lain yang lebih cocok',
    ]
    : [
        'Selisih tambahan dana belum sesuai',
        'Kondisi barang kurang cocok',
        'Menemukan produk lain',
        'Berubah pikiran',
    ];

$fotoIncar = !empty($barterRow['inc_foto']) ? (string)$barterRow['inc_foto'] : (string)($barterRow['inc_foto_galeri'] ?? '');
$fotoTawar = !empty($barterRow['taw_foto']) ? (string)$barterRow['taw_foto'] : (string)($barterRow['taw_foto_galeri'] ?? '');

$barangPembeli = [
    'id'            => (int)$barterRow['taw_id'],
    'nama'          => (string)$barterRow['taw_nama'],
    'nama_ringkas'  => ringkasNamaProdukBarter((string)$barterRow['taw_nama']),
    'kategori'      => (string)$barterRow['taw_kategori'],
    'kondisi_badge' => (string)$barterRow['taw_kondisi'],
    'pemilik'       => (string)$barterRow['pembeli_nama'],
    'kota'          => $kotaPembeli,
    'estimasi'      => $nilaiBarangKamu,
    'foto'          => $fotoTawar,
];

$produkTujuan = [
    'id'            => (int)$barterRow['inc_id'],
    'nama'          => (string)$barterRow['inc_nama'],
    'nama_ringkas'  => ringkasNamaProdukBarter((string)$barterRow['inc_nama']),
    'kategori'      => (string)$barterRow['inc_kategori'],
    'kondisi_badge' => (string)$barterRow['inc_kondisi'],
    'toko'          => $namaPenjual,
    'kota'          => $kotaPenjual,
    'harga_asli'    => $nilaiProdukTujuan,
    'proteksi'      => 'Rekber Proteksi Loot-E',
    'foto'          => $fotoIncar,
];

$penawaran = [
    'nilai_barang_kamu'     => $nilaiBarangKamu,
    'nilai_produk_tujuan'   => $nilaiProdukTujuan,
    'tambahan_uang_diminta' => $tambahanUangAktif,
    'biaya_escrow_barter'   => $biayaEscrowBarter,
    'total_nilai_penawaran' => $totalNilaiPenawaran,
    'catatan_penjual'       => $riwayatTampil[0]['pesan'],
];

$penjual = [
    'nama'             => $namaPenjual,
    'inisial'          => $inisialPenjual,
    'kota'             => $kotaPenjual,
    'online_terakhir'  => (int)($barterRow['penjual_verified'] ?? 0) === 1 ? 'Penjual Terverifikasi' : 'Penjual Loot-E',
    'verified'         => (int)($barterRow['penjual_verified'] ?? 0) === 1,
    'rating'           => $ratingTokoText,
    'total_ulasan'     => $ulasanTokoLabel,
    'transaksi_sukses' => $persenSukses,
    'garansi_toko'     => '7 hari pergantian unit apabila barang cacat pabrik atau tidak sesuai deskripsi.',
    'loote_guard'      => 'Uang tertahan di Rekber sampai Anda menekan konfirmasi terima barang.',
];

$tahapan = [
    [
        'label' => "Penawaran\nDikirim",
        'waktu' => $waktuStep1,
        'state' => 'done',
        'icon'  => 'ph-bold ph-check',
    ],
    [
        'label' => 'Ditinjau Penjual',
        'waktu' => $waktuStep2,
        'state' => $statusMeta['step2'],
        'icon'  => $statusMeta['step2'] === 'done' ? 'ph-bold ph-check' : 'ph-bold ph-arrows-clockwise',
    ],
    [
        'label' => "Keputusan\nPenjual",
        'waktu' => $waktuStep3,
        'state' => $statusMeta['step3'],
        'icon'  => $statusMeta['step3'] === 'done' ? 'ph-bold ph-check' : 'ph ph-scales',
    ],
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Status Barter - <?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?> | Loot-E</title>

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
        select:not(:disabled),
        summary,
        label[for] {
            cursor: pointer;
        }

        button:disabled,
        select:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-dark);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(39, 39, 39, 0.55);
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

<body class="bg-[#F4F5F7] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-10 py-8 sm:py-10 space-y-5">

        <!-- Header & Navigasi Balik -->
        <header class="flex flex-col sm:flex-row sm:items-end justify-between gap-2 pb-1">
            <div>
                <a href="<?= htmlspecialchars($backListUrl, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-[#272727] transition mb-1.5">
                    <i class="ph ph-arrow-left text-sm" aria-hidden="true"></i>
                    <span><?= htmlspecialchars($backListLabel, ENT_QUOTES, 'UTF-8') ?></span>
                </a>
                <h1 class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                    Status Barter
                </h1>
                <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                    <?= $isSellerView
                        ? 'Tinjau pengajuan barter pembeli, kirim tawar balik, dan pantau kesepakatan pertukaran barang tokomu.'
                        : 'Pantau perkembangan pertukaran barang milikmu dengan produk yang kamu inginkan.' ?>
                </p>
            </div>
            <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-gray-600 bg-white border border-gray-200 px-3 py-1.5 rounded self-start sm:self-end">
                <i class="ph <?= $isSellerView ? 'ph-storefront' : 'ph-user' ?> text-xs text-gray-500" aria-hidden="true"></i>
                <span>Mode <?= $isSellerView ? 'Penjual' : 'Pembeli' ?></span>
            </span>
        </header>

        <!-- Kartu Perbandingan Barang Barter -->
        <section aria-label="Ringkasan produk barter" class="bg-white border border-gray-200/90 p-5 sm:p-6">
            <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-5">

                <!-- Dua Barang + Ikon Pertukaran -->
                <div class="flex flex-col md:flex-row md:items-center gap-4 lg:gap-6 flex-1 min-w-0">

                    <!-- Barang Milik Pembeli -->
                    <div class="flex items-start sm:items-center gap-4 min-w-0 flex-1">
                        <a href="detail_produk.php?id=<?= (int)$barangPembeli['id'] ?>" class="w-20 h-20 sm:w-[88px] sm:h-[88px] shrink-0 rounded-[4px] bg-[#F3F4F6] border border-gray-400/70 flex items-center justify-center overflow-hidden hover:border-brand-yellow transition">
                            <?php if ($barangPembeli['foto'] !== ''): ?>
                                <img src="<?= htmlspecialchars($barangPembeli['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="<?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                    width="88" height="88"
                                    class="w-full h-full object-contain" />
                            <?php else: ?>
                                <i class="ph <?= htmlspecialchars(kategoriIcon($barangPembeli['kategori']), ENT_QUOTES, 'UTF-8') ?> text-3xl text-gray-400" aria-hidden="true"></i>
                                <span class="sr-only">Foto <?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </a>

                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses($barangPembeli['kondisi_badge']), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($barangPembeli['kondisi_badge'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <h2 id="summary-buyer-item-name" class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                <a href="detail_produk.php?id=<?= (int)$barangPembeli['id'] ?>" class="hover:underline">
                                    <?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </h2>

                            <div class="flex flex-wrap items-center gap-1.5 text-xs text-[#52525B]">
                                <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                                    <i class="ph ph-storefront text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($barangPembeli['pemilik'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="text-gray-400" aria-hidden="true">&bull;</span>
                                <span class="inline-flex items-center gap-1 text-[#52525B]">
                                    <i class="ph ph-map-pin text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($barangPembeli['kota'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <p class="text-[11px] text-[#52525B] pt-0.5">
                                Estimasi Nilai:
                                <strong id="summary-buyer-item-price" class="text-xs font-extrabold text-[#272727] tabular-nums">
                                    Rp<?= number_format((int)$barangPembeli['estimasi'], 0, ',', '.') ?>
                                </strong>
                            </p>
                        </div>
                    </div>

                    <!-- Ikon Panah Tukar -->
                    <div class="flex items-center justify-center shrink-0 py-1 md:py-0 md:px-1" aria-hidden="true">
                        <i class="ph ph-arrows-left-right text-2xl text-[#272727]"></i>
                    </div>

                    <!-- Produk Tujuan Penjual -->
                    <div class="flex items-start sm:items-center gap-4 min-w-0 flex-[1.25]">
                        <a href="detail_produk.php?id=<?= (int)$produkTujuan['id'] ?>" class="w-20 h-20 sm:w-[88px] sm:h-[88px] shrink-0 rounded-[4px] bg-[#F3F4F6] border border-gray-400/70 flex items-center justify-center overflow-hidden hover:border-brand-yellow transition">
                            <?php if ($produkTujuan['foto'] !== ''): ?>
                                <img src="<?= htmlspecialchars($produkTujuan['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="<?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                    width="88" height="88"
                                    class="w-full h-full object-contain" />
                            <?php else: ?>
                                <i class="ph <?= htmlspecialchars(kategoriIcon($produkTujuan['kategori']), ENT_QUOTES, 'UTF-8') ?> text-3xl text-gray-400" aria-hidden="true"></i>
                                <span class="sr-only">Foto <?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </a>

                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses($produkTujuan['kondisi_badge']), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($produkTujuan['kondisi_badge'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                <a href="detail_produk.php?id=<?= (int)$produkTujuan['id'] ?>" class="hover:underline">
                                    <?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </h2>

                            <div class="flex flex-wrap items-center gap-1.5 text-xs text-[#52525B]">
                                <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                                    <i class="ph ph-storefront text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($produkTujuan['toko'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="text-gray-400" aria-hidden="true">&bull;</span>
                                <span class="inline-flex items-center gap-1 text-[#52525B]">
                                    <i class="ph ph-map-pin text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($produkTujuan['kota'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <div class="flex items-center gap-1.5 text-[11px] font-medium text-[#272727] pt-0.5">
                                <i class="ph-fill ph-shield-check text-[#D97706] text-sm" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($produkTujuan['proteksi'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- Harga Asli Produk -->
                <div class="xl:text-right shrink-0 border-t xl:border-t-0 border-gray-100 pt-3 xl:pt-0 xl:pl-4">
                    <p class="text-[11px] text-[#52525B] font-medium">Harga Asli Produk</p>
                    <p class="text-lg sm:text-[22px] font-extrabold text-[#272727] tracking-tight leading-tight mt-0.5 tabular-nums">
                        <?= htmlspecialchars(formatRupiah((int)$produkTujuan['harga_asli']), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-[10px] text-[#52525B] mt-0.5">Belum termasuk ongkir</p>
                </div>

            </div>
        </section>

        <!-- Konten Utama 2 Kolom -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- Kolom Kiri (8 Kolom): Perkembangan Barter & Riwayat Barter -->
            <div class="lg:col-span-8 space-y-5">

                <!-- Kartu 1: Perkembangan Barter -->
                <section aria-labelledby="heading-perkembangan-barter" class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <!-- Header Kartu -->
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-6">
                        <h2 id="heading-perkembangan-barter" class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-trend-up text-base text-[#272727]" aria-hidden="true"></i>
                            Perkembangan Barter
                        </h2>
                        <p class="text-[11px] text-[#52525B]">
                            ID Barter: <span class="font-bold text-[#272727]"><?= htmlspecialchars($idKode, ENT_QUOTES, 'UTF-8') ?></span>
                        </p>
                    </div>

                    <!-- Stepper 3 Tahap -->
                    <div class="px-2 sm:px-6 pt-1 pb-2">
                        <div class="relative">
                            <!-- Garis Penghubung Horizontal -->
                            <div class="grid grid-cols-2 absolute top-[17px] left-[16.666%] right-[16.666%] z-0" aria-hidden="true">
                                <div class="h-[2px] bg-brand-yellow"></div>
                                <div id="stepper-line-2" class="h-[2px] <?= $statusMeta['step3'] === 'done' ? 'bg-brand-yellow' : 'bg-gray-200' ?>"></div>
                            </div>

                            <ol class="relative z-10 grid grid-cols-3 gap-2 sm:gap-4 text-center">
                                <?php foreach ($tahapan as $idx => $step): ?>
                                    <?php
                                    $boxClass   = 'bg-[#F3F4F6] text-[#52525B]';
                                    $titleClass = 'font-semibold text-[#52525B]';
                                    if ($step['state'] === 'done') {
                                        $boxClass   = 'bg-[#272727] text-brand-yellow';
                                        $titleClass = 'font-bold text-[#272727]';
                                    } elseif ($step['state'] === 'active') {
                                        $boxClass   = 'bg-brand-yellow text-[#272727]';
                                        $titleClass = 'font-bold text-[#272727]';
                                    }
                                    ?>
                                    <li class="flex flex-col items-center">
                                        <div data-step-box="<?= (int)$idx ?>" class="w-9 h-9 rounded-lg flex items-center justify-center <?= $boxClass ?>">
                                            <i class="<?= htmlspecialchars($step['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm" aria-hidden="true"></i>
                                        </div>
                                        <p data-step-title="<?= (int)$idx ?>" class="text-[11px] sm:text-xs <?= $titleClass ?> mt-2.5 leading-snug whitespace-pre-line"><?= htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8') ?></p>
                                        <p data-step-time="<?= (int)$idx ?>" class="text-[10px] text-[#52525B] mt-1"><?= htmlspecialchars($step['waktu'], ENT_QUOTES, 'UTF-8') ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </div>
                    </div>

                    <hr class="border-gray-100 my-5" />

                    <!-- Badge Status & Countdown -->
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
                        <span id="status-pill" class="bg-brand-yellow text-[#272727] text-[11px] font-bold px-2.5 py-0.5 rounded-[2px] inline-flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-[#272727]" aria-hidden="true"></span>
                            <span id="status-pill-text"><?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                        <?php if ($showCountdown): ?>
                            <p class="text-[11px] text-[#52525B]">
                                <?= htmlspecialchars($countdownLabel, ENT_QUOTES, 'UTF-8') ?>
                                <span id="barter-countdown" class="font-bold text-[#DC2626] tabular-nums"><?= htmlspecialchars($countdownStr, ENT_QUOTES, 'UTF-8') ?></span>
                            </p>
                        <?php elseif ($statusKey === 'diterima' && $checkoutState['both_paid']): ?>
                            <span class="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700">
                                <i class="ph-fill ph-check-circle text-sm" aria-hidden="true"></i>
                                Kedua Pihak Lunas
                            </span>
                        <?php endif; ?>
                    </div>

                    <!-- Judul & Deskripsi Status -->
                    <h3 id="status-heading" class="text-base sm:text-[17px] font-bold text-[#272727] leading-snug">
                        <?= htmlspecialchars($statusMeta['judul'], ENT_QUOTES, 'UTF-8') ?>
                    </h3>
                    <p id="status-description" class="text-xs text-[#52525B] leading-relaxed mt-1">
                        <?= htmlspecialchars($statusMeta['deskripsi'], ENT_QUOTES, 'UTF-8') ?>
                    </p>

                    <!-- Perbandingan 3 Nilai Barter -->
                    <div class="bg-[#F4F5F7] p-4 sm:p-5 mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4 sm:gap-5">
                        <div>
                            <p class="text-[11px] text-[#52525B] font-medium"><?= $isSellerView ? 'Nilai Barang Pembeli:' : 'Nilai Barang Kamu:' ?></p>
                            <p id="compare-buyer-value" class="text-lg sm:text-[20px] font-extrabold text-[#272727] leading-tight mt-1 tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['nilai_barang_kamu']), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p class="text-[11px] text-[#52525B] font-medium"><?= $isSellerView ? 'Nilai Produk Tokomu:' : 'Nilai Produk Tujuan:' ?></p>
                            <p class="text-lg sm:text-[20px] font-extrabold text-[#272727] leading-tight mt-1 tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['nilai_produk_tujuan']), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p class="text-[11px] text-[#272727] font-semibold">Penyesuaian Dana:</p>
                            <div class="mt-1">
                                <span id="compare-cash-value" class="inline-flex items-center px-2.5 py-1 rounded-[3px] text-xs sm:text-sm font-extrabold tabular-nums <?= htmlspecialchars($activeBadgeMeta['badge_class'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($activeBadgeMeta['label'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                            <p class="text-[11px] text-[#52525B] mt-1">
                                <?= htmlspecialchars($activeBadgeMeta['detail'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <?php if ($statusKey === 'diterima'): ?>
                        <!-- Panel Status Dual-Checkout Kedua Pihak -->
                        <div class="mt-4 border border-gray-200 bg-[#FAFAFA] p-4 space-y-2.5">
                            <p class="text-xs font-bold text-[#272727] flex items-center gap-1.5">
                                <i class="ph-fill ph-shield-check text-sm text-[#D97706]" aria-hidden="true"></i>
                                <span>Status Pembayaran Dual-Checkout Rekber</span>
                            </p>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                                <div class="bg-white border border-gray-200 p-3 flex items-center justify-between gap-2">
                                    <div>
                                        <p class="font-bold text-[#272727]"><?= $isSellerView ? 'Bagian Pembeli' : 'Bagian Kamu (Pembeli)' ?></p>
                                        <p class="text-[11px] text-gray-600">
                                            <?= $buyerCheckoutCash > 0 ? ('Tambah dana ' . formatRupiah($buyerCheckoutCash) . ' + ongkir & layanan') : 'Ongkir + biaya layanan & proteksi Rekber' ?>
                                        </p>
                                    </div>
                                    <?php if ($checkoutState['buyer_paid']): ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-emerald-50 text-emerald-800 border border-emerald-300 text-[10px] font-bold rounded-[3px] shrink-0">
                                            <i class="ph-bold ph-check" aria-hidden="true"></i> Lunas
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-[#FFF8E1] text-[#92400E] border border-amber-300 text-[10px] font-bold rounded-[3px] shrink-0">
                                            <?= $isSellerView ? 'Menunggu' : 'Belum Bayar' ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="bg-white border border-gray-200 p-3 flex items-center justify-between gap-2">
                                    <div>
                                        <p class="font-bold text-[#272727]"><?= $isSellerView ? 'Bagian Kamu (Penjual)' : 'Bagian Penjual' ?></p>
                                        <p class="text-[11px] text-gray-600">
                                            <?= $sellerCheckoutCash > 0 ? ('Tambah dana ' . formatRupiah($sellerCheckoutCash) . ' + ongkir & layanan') : 'Ongkir + biaya layanan & proteksi Rekber' ?>
                                        </p>
                                    </div>
                                    <?php if ($checkoutState['seller_paid']): ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-emerald-50 text-emerald-800 border border-emerald-300 text-[10px] font-bold rounded-[3px] shrink-0">
                                            <i class="ph-bold ph-check" aria-hidden="true"></i> Lunas
                                        </span>
                                    <?php else: ?>
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-[#FFF8E1] text-[#92400E] border border-amber-300 text-[10px] font-bold rounded-[3px] shrink-0">
                                            <?= $isSellerView ? 'Belum Bayar' : 'Menunggu' ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($riwayatTampil[0]['has_note'])): ?>
                        <blockquote id="seller-quote" class="border-l-2 border-brand-yellow pl-3.5 py-1 mt-4 text-xs italic text-[#52525B] leading-relaxed">
                            &ldquo;<?= htmlspecialchars($riwayatTampil[0]['catatan'], ENT_QUOTES, 'UTF-8') ?>&rdquo;
                        </blockquote>
                    <?php endif; ?>

                    <!-- Tombol Aksi Utama -->
                    <div id="barter-actions" class="flex flex-col sm:flex-row sm:items-center gap-3 mt-5">
                        <?php if ($statusKey === 'gagal'): ?>
                            <?php if ($isBuyerView && $statusProduk === 'tersedia' && $stokIncar > 0): ?>
                                <a href="form_barter.php?id=<?= (int)$produkTujuan['id'] ?>"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                    <span>Ajukan Barter Baru (Sisa Stok: <?= (int)$stokIncar ?>)</span>
                                </a>
                            <?php endif; ?>
                            <?php if ($isBuyerView): ?>
                                <a href="search.php?barter=1"
                                    class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-magnifying-glass text-sm" aria-hidden="true"></i>
                                    <span>Cari Produk Serupa</span>
                                </a>
                            <?php else: ?>
                                <a href="<?= htmlspecialchars($backListUrl, ENT_QUOTES, 'UTF-8') ?>"
                                    class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <span><?= htmlspecialchars($backListLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                </a>
                            <?php endif; ?>
                        <?php elseif ($isWaitingTurn): ?>
                            <span class="bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold px-4 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2">
                                <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                <span><?= $isSellerView ? 'Menunggu Respons Pembeli' : 'Menunggu Respons Penjual' ?></span>
                            </span>
                            <?php if ($isBuyerView): ?>
                                <button type="button" id="btn-batalkan-penawaran"
                                    class="bg-[#DC2626] hover:bg-[#B91C1C] text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center transition active:scale-[0.99]">
                                    Batalkan Penawaran
                                </button>
                            <?php else: ?>
                                <a href="<?= htmlspecialchars($backListUrl, ENT_QUOTES, 'UTF-8') ?>"
                                    class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <span><?= htmlspecialchars($backListLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                </a>
                            <?php endif; ?>
                        <?php elseif ($statusKey === 'diterima'): ?>
                            <?php if (!$myPaid): ?>
                                <?php
                                if (empty($_SESSION['csrf_checkout'])) {
                                    $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
                                }
                                ?>
                                <form method="POST" action="checkout.php" class="flex-1">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES, 'UTF-8') ?>" />
                                    <input type="hidden" name="action" value="init_checkout" />
                                    <input type="hidden" name="source" value="barter" />
                                    <input type="hidden" name="barter_id" value="<?= (int)$barterId ?>" />
                                    <button type="submit"
                                        class="w-full bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                        <span><?= $myCheckoutCash > 0 ? ('Checkout Bagian Kamu (' . htmlspecialchars(formatRupiah($myCheckoutCash), ENT_QUOTES, 'UTF-8') . ' + Ongkir)') : 'Checkout Bagian Kamu (Ongkir & Proteksi Rekber)' ?></span>
                                    </button>
                                </form>
                            <?php elseif (!$otherPaid): ?>
                                <span class="bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold px-4 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2">
                                    <i class="ph ph-hourglass-medium text-sm" aria-hidden="true"></i>
                                    <span><?= $isSellerView ? 'Menunggu Pembeli Menyelesaikan Checkout' : 'Menunggu Penjual Menyelesaikan Checkout' ?></span>
                                </span>
                                <a href="pesanan.php"
                                    class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-package text-sm" aria-hidden="true"></i>
                                    <span>Lihat Pesanan Saya</span>
                                </a>
                            <?php else: ?>
                                <a href="pesanan.php"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-truck text-sm" aria-hidden="true"></i>
                                    <span>Lacak Pengiriman di Pesanan Saya</span>
                                </a>
                            <?php endif; ?>
                        <?php elseif (in_array($statusKey, ['ditolak', 'expired'], true)): ?>
                            <?php if ($isBuyerView): ?>
                                <?php if ($statusKey === 'ditolak' && $cooldownDetik > 0): ?>
                                    <button type="button" id="btn-ajukan-cooldown" disabled
                                        data-reoffer-url="form_barter.php?id=<?= (int)$produkTujuan['id'] ?>"
                                        class="bg-gray-200 text-[#52525B] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 opacity-80">
                                        <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                        <span>Tunggu Masa Jeda (<span id="cooldown-btn-timer" class="tabular-nums"><?= htmlspecialchars(substr($countdownStr, 3), ENT_QUOTES, 'UTF-8') ?></span>)</span>
                                    </button>
                                <?php else: ?>
                                    <a href="form_barter.php?id=<?= (int)$produkTujuan['id'] ?>"
                                        class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                        <span>Ajukan Barter Baru</span>
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>
                            <a href="<?= htmlspecialchars($backListUrl, ENT_QUOTES, 'UTF-8') ?>"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] <?= $isSellerView ? 'flex-1' : '' ?> inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <span><?= htmlspecialchars($backListLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            </a>
                        <?php elseif ($isMyTurn): ?>
                            <button type="button" id="btn-ajukan-barter-baru"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <i class="ph ph-arrows-left-right text-sm" aria-hidden="true"></i>
                                <span><?= $isSellerView ? 'Tawar Balik' : 'Tawar Balik / Ganti Barang' ?></span>
                            </button>
                            <button type="button" id="btn-terima-checkout"
                                class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                <span id="btn-terima-label">Terima &amp; Checkout (<?= htmlspecialchars($activeBadgeMeta['short_label'], ENT_QUOTES, 'UTF-8') ?>)</span>
                            </button>
                            <button type="button" id="btn-tolak-penawaran"
                                class="bg-[#DC2626] hover:bg-[#B91C1C] text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center transition active:scale-[0.99]">
                                Tolak Penawaran
                            </button>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Kartu 2: Riwayat Barter -->
                <section aria-labelledby="heading-riwayat-barter" class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <h2 id="heading-riwayat-barter" class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-clock-counter-clockwise text-base text-[#272727]" aria-hidden="true"></i>
                            Riwayat Barter
                        </h2>
                        <span class="text-[11px] text-[#52525B]">Catatan resmi barter</span>
                    </div>

                    <div id="riwayat-barter-list" class="space-y-3.5">
                        <?php foreach ($riwayatTampil as $item): ?>
                            <article class="bg-[#F4F5F7] border border-gray-200/70 p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="text-xs font-bold text-[#272727] inline-flex items-center gap-2">
                                        <i class="ph <?= $item['aktor'] === 'penjual' ? 'ph-storefront' : 'ph-user' ?> text-sm text-[#272727]" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($item['judul'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </p>
                                    <?php if ($item['is_badge']): ?>
                                        <span class="bg-brand-yellow text-[#272727] text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                            <?= htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-[11px] text-[#52525B] font-medium">
                                            <?= htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 mt-2.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-xs text-[#52525B]">
                                            Barang: <strong class="text-[#272727]"><?= htmlspecialchars($item['barang_tawar'], ENT_QUOTES, 'UTF-8') ?></strong>
                                        </span>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[11px] font-bold tabular-nums <?= htmlspecialchars($item['dana_class'], ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($item['dana_label'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </div>
                                    <time class="text-[11px] text-[#52525B]">
                                        <?= htmlspecialchars($item['waktu'], ENT_QUOTES, 'UTF-8') ?>
                                    </time>
                                </div>

                                <div class="bg-white border border-gray-200/80 px-3 py-2.5 mt-2.5 text-xs <?= $item['has_note'] ? 'text-[#272727]' : 'text-[#52525B] italic' ?> leading-relaxed">
                                    <?= $item['has_note'] ? ('&ldquo;' . htmlspecialchars($item['pesan'], ENT_QUOTES, 'UTF-8') . '&rdquo;') : htmlspecialchars($item['pesan'], ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>

            </div>

            <!-- Kolom Kanan (4 Kolom): Ringkasan Barter, Informasi Penjual, Bantuan, Proteksi -->
            <aside class="lg:col-span-4 space-y-4">

                <!-- Kartu 1: Ringkasan Barter -->
                <section aria-labelledby="heading-ringkasan-barter" class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 id="heading-ringkasan-barter" class="text-sm font-bold text-[#272727]">Ringkasan Barter</h2>
                        <i class="ph ph-receipt text-[#52525B] text-base" aria-hidden="true"></i>
                    </div>

                    <dl class="divide-y divide-gray-100 text-xs">
                        <div class="flex items-start justify-between gap-3 py-2.5">
                            <dt class="text-[#52525B] leading-snug">
                                <span class="block text-[11px]"><?= $isSellerView ? 'Produk tokomu' : 'Barang yang kamu inginkan' ?></span>
                                <span class="block font-bold text-[#272727] mt-0.5"><?= htmlspecialchars($produkTujuan['nama_ringkas'], ENT_QUOTES, 'UTF-8') ?></span>
                            </dt>
                            <dd class="font-bold text-[#272727] shrink-0 tabular-nums mt-0.5">
                                <?= htmlspecialchars(formatRupiah((int)$produkTujuan['harga_asli']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-start justify-between gap-3 py-2.5">
                            <dt class="text-[#52525B] leading-snug">
                                <span class="block text-[11px]"><?= $isSellerView ? 'Barang ditawarkan pembeli' : 'Barang yang kamu tawarkan' ?></span>
                                <span id="ringkasan-buyer-item" class="block font-bold text-[#272727] mt-0.5"><?= htmlspecialchars($barangPembeli['nama_ringkas'], ENT_QUOTES, 'UTF-8') ?></span>
                            </dt>
                            <dd id="ringkasan-buyer-price" class="font-bold text-[#272727] shrink-0 tabular-nums mt-0.5">
                                <?= htmlspecialchars(formatRupiah((int)$barangPembeli['estimasi']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Penyesuaian Dana</dt>
                            <dd id="ringkasan-cash" class="font-bold text-[#272727] tabular-nums text-right">
                                <?= htmlspecialchars($activeBadgeMeta['label'], ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Biaya Layanan Rekber (per sisi)</dt>
                            <dd class="font-bold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['biaya_escrow_barter']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-3">
                            <dt class="font-bold text-[#272727]">Nilai Efektif Tawaranmu</dt>
                            <dd id="ringkasan-total" class="text-base font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['total_nilai_penawaran']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Status Negosiasi</dt>
                            <dd>
                                <span id="ringkasan-status-badge" class="bg-brand-yellow text-[#272727] text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                    <?= htmlspecialchars($statusMeta['badge'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Metode Transaksi</dt>
                            <dd class="font-bold text-[#272727] inline-flex items-center gap-1">
                                <i class="ph ph-lock-simple text-xs text-[#272727]" aria-hidden="true"></i>
                                Rekber Loot-E Escrow
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 pt-2.5">
                            <dt class="text-[#52525B]">Tanggal Mulai</dt>
                            <dd class="font-medium text-[#272727]"><?= htmlspecialchars($tanggalMulai, ENT_QUOTES, 'UTF-8') ?></dd>
                        </div>
                    </dl>
                </section>

                <!-- Kartu 2: Informasi Penjual / Pembeli -->
                <section aria-labelledby="heading-info-penjual" class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 id="heading-info-penjual" class="text-sm font-bold text-[#272727]"><?= $isSellerView ? 'Informasi Pembeli' : 'Informasi Penjual' ?></h2>
                        <i class="ph <?= $isSellerView ? 'ph-user' : 'ph-storefront' ?> text-[#52525B] text-base" aria-hidden="true"></i>
                    </div>

                    <?php if ($isSellerView): ?>
                        <div class="flex items-center gap-3 mt-4">
                            <div class="w-10 h-10 rounded-full bg-[#272727] text-white flex items-center justify-center font-bold text-sm shrink-0" aria-hidden="true">
                                <?= htmlspecialchars($inisialPembeli, ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-bold text-[#272727] inline-flex items-center gap-1.5">
                                    <span class="truncate"><?= htmlspecialchars($namaPembeli, ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if ($pembeliVerified): ?>
                                        <i class="ph-fill ph-seal-check text-brand-yellow text-sm shrink-0" title="Pengguna Terverifikasi" aria-hidden="true"></i>
                                    <?php endif; ?>
                                </p>
                                <p class="text-[11px] text-[#52525B] mt-0.5">
                                    <?= htmlspecialchars($kotaPembeli, ENT_QUOTES, 'UTF-8') ?> &bull; <?= $pembeliVerified ? 'Pengguna Terverifikasi' : 'Pengguna Loot-E' ?>
                                </p>
                            </div>
                        </div>

                        <ul class="space-y-2.5 mt-4 pt-4 border-t border-gray-100 text-[11px] text-[#52525B] leading-relaxed">
                            <li class="flex items-start gap-2">
                                <i class="ph ph-lock-key text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                                <span>
                                    <strong class="text-[#272727] font-semibold">Loot-E Guard:</strong>
                                    <?= htmlspecialchars($penjual['loote_guard'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </li>
                        </ul>
                    <?php else: ?>
                        <div class="flex items-center gap-3 mt-4">
                            <div class="w-10 h-10 rounded-full bg-[#272727] text-white flex items-center justify-center font-bold text-sm shrink-0" aria-hidden="true">
                                <?= htmlspecialchars($penjual['inisial'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-bold text-[#272727] inline-flex items-center gap-1.5">
                                    <span class="truncate"><?= htmlspecialchars($penjual['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if ($penjual['verified']): ?>
                                        <i class="ph-fill ph-seal-check text-brand-yellow text-sm shrink-0" title="Verified Seller" aria-hidden="true"></i>
                                    <?php endif; ?>
                                </p>
                                <p class="text-[11px] text-[#52525B] mt-0.5">
                                    <?= htmlspecialchars($penjual['kota'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars($penjual['online_terakhir'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                        </div>

                        <!-- Statistik Toko -->
                        <div class="grid grid-cols-2 gap-2.5 mt-4">
                            <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                                <p class="text-xs sm:text-[13px] font-extrabold text-[#272727] inline-flex items-center justify-center gap-1">
                                    <i class="ph-fill ph-star text-[#D97706] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($penjual['rating'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-[10px] text-[#52525B] mt-0.5"><?= htmlspecialchars($penjual['total_ulasan'], ENT_QUOTES, 'UTF-8') ?></p>
                            </div>
                            <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                                <p class="text-xs sm:text-[13px] font-extrabold text-[#272727]">
                                    <?= htmlspecialchars($penjual['transaksi_sukses'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-[10px] text-[#52525B] mt-0.5">Transaksi Sukses</p>
                            </div>
                        </div>

                        <!-- Garansi & Loot-E Guard -->
                        <ul class="space-y-2.5 mt-4 pt-4 border-t border-gray-100 text-[11px] text-[#52525B] leading-relaxed">
                            <li class="flex items-start gap-2">
                                <i class="ph ph-shield-check text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                                <span>
                                    <strong class="text-[#272727] font-semibold">Garansi Toko:</strong>
                                    <?= htmlspecialchars($penjual['garansi_toko'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </li>
                            <li class="flex items-start gap-2">
                                <i class="ph ph-lock-key text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                                <span>
                                    <strong class="text-[#272727] font-semibold">Loot-E Guard:</strong>
                                    <?= htmlspecialchars($penjual['loote_guard'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </li>
                        </ul>
                    <?php endif; ?>
                </section>

                <!-- Kartu 3: Butuh Bantuan Barter? -->
                <section aria-labelledby="heading-bantuan-barter" class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-start gap-3">
                        <i class="ph ph-question text-[#52525B] text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <h2 id="heading-bantuan-barter" class="text-xs font-bold text-[#272727]">Butuh Bantuan Barter?</h2>
                            <p class="text-[11px] text-[#52525B] leading-relaxed mt-1">
                                Punya pertanyaan seputar kesepakatan harga atau perlindungan garansi? Tim CS Loot-E siap melayani 24/7.
                            </p>
                            <a href="help.php" class="inline-flex items-center gap-1 text-[11px] font-bold text-[#272727] hover:underline transition mt-2.5">
                                Hubungi Bantuan Loot-E
                                <span aria-hidden="true">&rarr;</span>
                            </a>
                        </div>
                    </div>
                </section>

                <!-- Kartu 4: Rekber Loot-E Protection -->
                <section aria-labelledby="heading-rekber-protection" class="bg-gradient-to-br from-[#FFFDF2] via-[#FEF6D6] to-[#FDEEA8] border border-[#F5E08E] p-5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 id="heading-rekber-protection" class="text-xs font-bold text-[#272727] inline-flex items-center gap-1.5">
                            <i class="ph ph-shield-check text-[#272727] text-base" aria-hidden="true"></i>
                            Rekber Loot-E Protection
                        </h2>
                        <span class="bg-brand-yellow text-[#272727] text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-[2px]">
                            AMAN
                        </span>
                    </div>
                    <p class="text-[11px] text-[#374151] leading-relaxed mt-2">
                        Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                    </p>
                    <div class="grid grid-cols-2 gap-2 mt-3.5">
                        <div class="bg-white border border-[#F3E5AB] px-2.5 py-2 flex items-center gap-1.5">
                            <i class="ph ph-lock-simple text-[#272727] text-xs shrink-0" aria-hidden="true"></i>
                            <span class="text-[10px] font-bold text-[#272727] leading-tight">Garansi Uang Kembali</span>
                        </div>
                        <div class="bg-white border border-[#F3E5AB] px-2.5 py-2 flex items-center gap-1.5">
                            <i class="ph ph-clock-countdown text-[#272727] text-xs shrink-0" aria-hidden="true"></i>
                            <span class="text-[10px] font-bold text-[#272727] leading-tight">Cek Fisik 2x24 Jam</span>
                        </div>
                    </div>
                </section>

            </aside>
        </div>

    </main>

    <!-- Dialog Modal: Tawar Balik / Ganti Barang Barter -->
    <dialog id="modal-barter-baru" aria-labelledby="modal-barter-title" class="p-6 bg-white rounded-md border border-gray-300 shadow-2xl w-[calc(100%-2rem)] max-w-lg backdrop:bg-black/40">
        <form id="form-barter-baru" method="POST" action="status_barter.php?id=<?= (int)$barterId ?>" novalidate class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfBarter, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="action" value="ajukan_barter_baru" />
            <input type="hidden" name="barter_id" value="<?= (int)$barterId ?>" />

            <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
                <h3 id="modal-barter-title" class="text-base font-bold text-[#272727]">Tawar Balik Penawaran Barter</h3>
                <button type="button" data-close-dialog="modal-barter-baru" class="text-[#52525B] hover:text-[#272727] p-1 font-bold text-lg" aria-label="Tutup dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <p class="text-xs text-[#52525B] leading-relaxed">
                <?php if ($isSellerView): ?>
                    Sesuaikan arah penyesuaian dana untuk penawaran barter <strong class="text-[#272727]"><?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?></strong> dengan <strong class="text-[#272727]"><?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?></strong>.
                <?php else: ?>
                    Sesuaikan arah penyesuaian dana atau ganti barang tukaran dari katalogmu untuk <strong class="text-[#272727]"><?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?></strong>.
                <?php endif; ?>
            </p>

            <div id="corridor-info-box" class="bg-[#FFFDF5] border border-amber-200 px-3.5 py-2.5 text-xs text-amber-950 leading-relaxed">
                <?php if ($counterRulesSameItem['can_counter']): ?>
                    Rentang valid<?= $isBuyerView ? ' pada barang yang sama' : '' ?>: <strong><?= htmlspecialchars($counterRulesSameItem['min_label'], ENT_QUOTES, 'UTF-8') ?></strong> s/d <strong><?= htmlspecialchars($counterRulesSameItem['max_label'], ENT_QUOTES, 'UTF-8') ?></strong> (kelipatan Rp 1.000).<?= $isBuyerView ? ' Mengganti barang tukaran akan me-reset batas ini.' : '' ?>
                <?php else: ?>
                    <?= $isSellerView
                        ? 'Selisih tawaran sudah mentok di kelipatan Rp 1.000. Silakan terima atau tolak penawaran pembeli.'
                        : 'Selisih tawaran pada barang ini sudah mentok di kelipatan Rp 1.000. Ganti barang tukaran dari katalogmu bila ingin mengirim penawaran baru.' ?>
                <?php endif; ?>
            </div>

            <div id="error-barter-baru" role="alert" class="hidden bg-red-50 border border-red-200 text-red-800 px-3 py-2 text-xs font-medium rounded-sm"></div>

            <?php if ($isBuyerView): ?>
                <div>
                    <label for="select-barang-barter" class="block text-xs font-semibold text-[#272727] mb-1">Barang dari Katalog Saya</label>
                    <select id="select-barang-barter" name="id_produk_ditawarkan"
                        class="w-full border border-gray-300 rounded-sm p-2.5 text-xs sm:text-sm text-[#272727] bg-white focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30">
                        <?php if (!empty($katalogSaya)): ?>
                            <?php foreach ($katalogSaya as $kat): ?>
                                <option value="<?= (int)$kat['id'] ?>" <?= (int)$kat['id'] === (int)$barangPembeli['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string)$kat['nama_produk'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(formatRupiah((int)$kat['harga']), ENT_QUOTES, 'UTF-8') ?>)
                                </option>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <option value="<?= (int)$barangPembeli['id'] ?>" selected>
                                <?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(formatRupiah((int)$barangPembeli['estimasi']), ENT_QUOTES, 'UTF-8') ?>)
                            </option>
                        <?php endif; ?>
                    </select>
                </div>
            <?php else: ?>
                <input type="hidden" name="id_produk_ditawarkan" value="<?= (int)$barangPembeli['id'] ?>" />
            <?php endif; ?>

            <?php
            $suggestedBarter = netCashToBarter((int)$counterRulesSameItem['suggested_net']);
            $defaultModalPihak = $counterRulesSameItem['can_counter'] ? $suggestedBarter['penanggung_dana'] : $penanggungAktif;
            $defaultModalDana  = $counterRulesSameItem['can_counter'] ? (int)$suggestedBarter['tambah_dana'] : (int)$tambahanUangAktif;
            ?>
            <fieldset class="space-y-2">
                <legend class="block text-xs font-semibold text-[#272727] mb-1">Arah Penyesuaian Dana</legend>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <label class="border border-gray-300 rounded-sm p-2.5 flex items-center gap-2 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                        <input type="radio" name="penanggung_dana" value="tidak_ada" <?= $defaultModalPihak === 'tidak_ada' ? 'checked' : '' ?> class="accent-[#272727]" />
                        <span>Tukar Setara</span>
                    </label>
                    <label class="border border-gray-300 rounded-sm p-2.5 flex items-center gap-2 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                        <input type="radio" name="penanggung_dana" value="pembeli" <?= $defaultModalPihak === 'pembeli' ? 'checked' : '' ?> class="accent-[#272727]" />
                        <span><?= $isSellerView ? 'Pembeli Tambah' : 'Saya Tambah' ?></span>
                    </label>
                    <label class="border border-gray-300 rounded-sm p-2.5 flex items-center gap-2 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                        <input type="radio" name="penanggung_dana" value="penjual" <?= $defaultModalPihak === 'penjual' ? 'checked' : '' ?> class="accent-[#272727]" />
                        <span><?= $isSellerView ? 'Saya Tambah' : 'Penjual Tambah' ?></span>
                    </label>
                </div>
            </fieldset>

            <div id="wrapper-tambahan-baru" class="<?= $defaultModalPihak === 'tidak_ada' ? 'hidden' : '' ?>">
                <label id="label-tambahan-baru" for="input-tambahan-baru" class="block text-xs font-semibold text-[#272727] mb-1">
                    <?php if ($isSellerView): ?>
                        <?= $defaultModalPihak === 'pembeli' ? 'Nominal yang Diminta dari Pembeli (Rp)' : 'Nominal yang Kamu Tambahkan ke Pembeli (Rp)' ?>
                    <?php else: ?>
                        <?= $defaultModalPihak === 'penjual' ? 'Nominal yang Diminta dari Penjual (Rp)' : 'Nominal yang Kamu Tambahkan (Rp)' ?>
                    <?php endif; ?>
                </label>
                <div class="flex items-center border border-gray-300 rounded-sm bg-white focus-within:border-brand-yellow focus-within:ring-2 focus-within:ring-brand-yellow/30">
                    <span class="pl-3 pr-2 text-xs font-bold text-gray-600 select-none">Rp</span>
                    <input
                        type="text"
                        id="input-tambahan-baru"
                        name="tambah_dana"
                        inputmode="numeric"
                        autocomplete="off"
                        placeholder="Kelipatan 1.000"
                        value="<?= $defaultModalDana > 0 ? number_format($defaultModalDana, 0, ',', '.') : '' ?>"
                        class="w-full py-2.5 pr-3 text-sm font-bold text-[#272727] bg-transparent focus:outline-none tabular-nums" />
                </div>
                <div id="round-counter-box" class="hidden mt-1.5 flex items-center gap-2 text-[11px] text-amber-900 bg-amber-50 border border-amber-200 px-2.5 py-1 rounded-sm">
                    <span>Wajib kelipatan Rp 1.000.</span>
                    <button type="button" id="btn-round-counter" class="font-bold text-[#272727] underline">Bulatkan</button>
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1">
                    <label for="input-catatan-counter" class="text-xs font-semibold text-[#272727]">Catatan Penawaran (Opsional)</label>
                    <span id="counter-note-len" class="text-[11px] text-gray-500 tabular-nums">0/300</span>
                </div>
                <textarea id="input-catatan-counter" name="catatan_counter" rows="2" maxlength="300"
                    placeholder="Jelaskan alasan penawaran atau kondisi barang..."
                    class="w-full border border-gray-300 rounded-sm p-2.5 text-xs text-[#272727] focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 resize-y"></textarea>
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-dialog="modal-barter-baru" class="px-4 py-2 min-h-[40px] border border-gray-300 rounded-sm text-xs font-bold text-[#272727] hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit" id="submit-barter-baru" class="px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition">
                    Kirim Tawar Balik
                </button>
            </div>
        </form>
    </dialog>

    <!-- Dialog Modal: Tolak Penawaran Barter (Pilihan Cepat Checklist + Ketik Sendiri) -->
    <dialog id="modal-tolak-barter"
        aria-labelledby="modal-tolak-title"
        class="p-0 bg-transparent max-w-[440px] w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white text-[#272727] rounded-lg border border-gray-200 shadow-lg p-5 space-y-3.5 text-left max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 pb-2.5">
                <div class="min-w-0">
                    <h3 id="modal-tolak-title" class="text-[15px] font-bold text-[#18181B] tracking-tight leading-snug">
                        <?= $isSellerView ? 'Tolak Pengajuan Barter Pembeli' : 'Tolak Penawaran Balik Penjual' ?>
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5">
                        Pilih atau tulis alasan penolakan (opsional).
                    </p>
                </div>
                <button type="button"
                    data-close-dialog="modal-tolak-barter"
                    class="w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-400 hover:text-[#272727] hover:bg-gray-100 rounded-md transition shrink-0"
                    aria-label="Tutup dialog">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>

            <!-- Pilihan Cepat Alasan (Checklist) -->
            <div class="space-y-2">
                <span class="block text-xs font-semibold text-[#272727]">Pilihan cepat</span>
                <div class="space-y-1.5">
                    <?php foreach ($rejectPresets as $presetText): ?>
                        <label class="flex items-center gap-2.5 px-3 py-2 rounded-md border border-gray-200 hover:border-gray-300 bg-white has-[:checked]:bg-gray-50 has-[:checked]:border-[#272727] text-xs text-[#272727] transition cursor-pointer">
                            <input type="checkbox" name="reject_preset[]" value="<?= htmlspecialchars($presetText, ENT_QUOTES, 'UTF-8') ?>"
                                class="reject-preset-cb w-4 h-4 rounded border-gray-300 accent-[#272727] shrink-0" />
                            <span><?= htmlspecialchars($presetText, ENT_QUOTES, 'UTF-8') ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Ketik Alasan Sendiri -->
            <div>
                <label for="input-alasan-tolak" class="block text-xs font-semibold text-[#272727] mb-1">
                    Alasan tambahan <span class="font-normal text-gray-400">(Opsional)</span>
                </label>
                <textarea id="input-alasan-tolak"
                    rows="2"
                    maxlength="200"
                    placeholder="Tulis alasan lain jika diperlukan..."
                    class="w-full bg-white border border-gray-200 rounded-md px-3 py-2 text-xs text-[#272727] placeholder-gray-400 focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition resize-none"></textarea>
            </div>

            <?php if ($isBuyerView): ?>
                <p class="text-[11px] text-gray-500 leading-relaxed">
                    Menolak penawaran akan menutup sesi ini dan memberlakukan masa jeda 30 menit sebelum mengajukan barter ulang.
                </p>
            <?php endif; ?>

            <div class="pt-2.5 border-t border-gray-100 flex items-center justify-end gap-2">
                <button type="button"
                    data-close-dialog="modal-tolak-barter"
                    class="min-h-[40px] px-4 py-2 border border-gray-300 rounded-md text-xs font-semibold text-[#272727] bg-white hover:bg-gray-50 transition">
                    Batal
                </button>
                <button type="button"
                    id="submit-tolak-barter"
                    class="min-h-[40px] px-4 py-2 bg-[#DC2626] hover:bg-[#B91C1C] rounded-md text-white text-xs font-bold active:scale-[0.98] transition">
                    Ya, Tolak Penawaran
                </button>
            </div>
        </div>
    </dialog>

    <!-- Dialog Modal: Konfirmasi Terima / Batalkan -->
    <dialog id="modal-konfirmasi-aksi" aria-labelledby="modal-konfirmasi-title" class="p-6 bg-white rounded-md border border-gray-300 shadow-2xl w-[calc(100%-2rem)] max-w-sm backdrop:bg-black/40">
        <div class="space-y-4">
            <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
                <h3 id="modal-konfirmasi-title" class="text-base font-bold text-[#272727]">Konfirmasi Aksi</h3>
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="text-[#52525B] hover:text-[#272727] p-1 font-bold text-lg" aria-label="Tutup dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <p id="modal-konfirmasi-desc" class="text-xs text-[#52525B] leading-relaxed"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="px-4 py-2 min-h-[40px] border border-gray-300 rounded-sm text-xs font-bold text-[#272727] hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="button" id="btn-konfirmasi-ya" class="px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition">
                    Ya, Lanjutkan
                </button>
            </div>
        </div>
    </dialog>

    <!-- Notifikasi Toast Interaktif -->
    <div id="toast-msg" class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm" role="status" aria-live="polite">
        <div class="flex items-center gap-2">
            <i class="ph ph-check-circle text-brand-yellow text-base shrink-0" aria-hidden="true"></i>
            <span id="toast-text">Status diperbarui</span>
        </div>
    </div>

    <!-- Footer Standar Loot-E -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const barterId = <?= (int)$barterId ?>;
            const csrfToken = <?= json_encode($csrfBarter, JSON_UNESCAPED_UNICODE) ?>;
            const lawanNama = <?= json_encode($lawanNama, JSON_UNESCAPED_UNICODE) ?>;
            const isSellerView = <?= $isSellerView ? 'true' : 'false' ?>;

            // Countdown timer (berlaku untuk batas_waktu aktif maupun masa jeda 30 menit pasca ditolak)
            const countdownEl = document.getElementById('barter-countdown');
            const cooldownBtn = document.getElementById('btn-ajukan-cooldown');
            const cooldownBtnTimer = document.getElementById('cooldown-btn-timer');
            if (countdownEl) {
                const parts = countdownEl.textContent.trim().split(':').map(Number);
                if (parts.length === 3 && parts.every(function(n) { return !isNaN(n); })) {
                    let remaining = parts[0] * 3600 + parts[1] * 60 + parts[2];
                    if (remaining > 0) {
                        const timerHandle = setInterval(function() {
                            if (remaining <= 0) {
                                clearInterval(timerHandle);
                                return;
                            }
                            remaining -= 1;
                            const h = String(Math.floor(remaining / 3600)).padStart(2, '0');
                            const m = String(Math.floor((remaining % 3600) / 60)).padStart(2, '0');
                            const s = String(remaining % 60).padStart(2, '0');
                            countdownEl.textContent = h + ':' + m + ':' + s;
                            if (cooldownBtnTimer) {
                                cooldownBtnTimer.textContent = m + ':' + s;
                            }
                            if (remaining === 0 && cooldownBtn) {
                                const link = document.createElement('a');
                                link.href = cooldownBtn.getAttribute('data-reoffer-url') || 'barter_buyer.php';
                                link.className = 'bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]';
                                link.innerHTML = '<i class="ph ph-tag text-sm" aria-hidden="true"></i><span>Ajukan Barter Baru</span>';
                                cooldownBtn.replaceWith(link);
                            }
                        }, 1000);
                    }
                }
            }

            const modalBarterBaru = document.getElementById('modal-barter-baru');
            const formBarterBaru = document.getElementById('form-barter-baru');
            const selectBarangBarter = document.getElementById('select-barang-barter');
            const corridorInfoBox = document.getElementById('corridor-info-box');
            const wrapperTambahanBaru = document.getElementById('wrapper-tambahan-baru');
            const labelTambahanBaru = document.getElementById('label-tambahan-baru');
            const inputTambahan = document.getElementById('input-tambahan-baru');
            const roundCounterBox = document.getElementById('round-counter-box');
            const btnRoundCounter = document.getElementById('btn-round-counter');
            const inputCatatanCounter = document.getElementById('input-catatan-counter');
            const counterNoteLen = document.getElementById('counter-note-len');
            const errorBarter = document.getElementById('error-barter-baru');
            const submitBarterBtn = document.getElementById('submit-barter-baru');
            const penanggungRadios = formBarterBaru ? formBarterBaru.querySelectorAll('input[name="penanggung_dana"]') : [];

            const CURRENT_OFFERED_ID = <?= (int)$currentOfferedId ?>;
            const COUNTER_RULES = <?= json_encode($counterRulesSameItem, JSON_UNESCAPED_UNICODE) ?>;

            const modalTolak = document.getElementById('modal-tolak-barter');
            const submitTolakBtn = document.getElementById('submit-tolak-barter');
            const inputAlasanTolak = document.getElementById('input-alasan-tolak');

            const modalKonfirmasi = document.getElementById('modal-konfirmasi-aksi');
            const modalKonfirmasiTitle = document.getElementById('modal-konfirmasi-title');
            const modalKonfirmasiDesc = document.getElementById('modal-konfirmasi-desc');
            const btnKonfirmasiYa = document.getElementById('btn-konfirmasi-ya');

            const btnAjukanBaru = document.getElementById('btn-ajukan-barter-baru');
            const btnTerima = document.getElementById('btn-terima-checkout');
            const btnBatalkan = document.getElementById('btn-batalkan-penawaran');
            const btnTolak = document.getElementById('btn-tolak-penawaran');

            const toast = document.getElementById('toast-msg');
            const toastText = document.getElementById('toast-text');
            let toastTimer = null;
            let pendingConfirmAction = null;

            function showToast(message) {
                if (!toast || !toastText || !message) return;
                toastText.textContent = message;
                toast.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 4000);
            }

            function formatNumberDots(num) {
                const safe = Math.max(0, Math.round(Number(num) || 0));
                return safe.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function parseDigits(val) {
                const d = String(val || '').replace(/[^\d]/g, '');
                return d ? parseInt(d, 10) : 0;
            }

            function getModalPenanggung() {
                let selected = 'tidak_ada';
                penanggungRadios.forEach(function(r) {
                    if (r.checked) selected = r.value;
                });
                return selected;
            }

            function syncModalCounterState() {
                const pihak = getModalPenanggung();
                if (wrapperTambahanBaru) {
                    wrapperTambahanBaru.classList.toggle('hidden', pihak === 'tidak_ada');
                }
                if (labelTambahanBaru && pihak !== 'tidak_ada') {
                    if (isSellerView) {
                        labelTambahanBaru.textContent = pihak === 'pembeli'
                            ? 'Nominal yang Diminta dari Pembeli (Rp)'
                            : 'Nominal yang Kamu Tambahkan ke Pembeli (Rp)';
                    } else {
                        labelTambahanBaru.textContent = pihak === 'penjual'
                            ? 'Nominal yang Diminta dari Penjual (Rp)'
                            : 'Nominal yang Kamu Tambahkan (Rp)';
                    }
                }
                if (inputTambahan && roundCounterBox) {
                    const num = parseDigits(inputTambahan.value);
                    if (pihak !== 'tidak_ada' && num > 0 && num % 1000 !== 0) {
                        const rounded = Math.max(1000, Math.round(num / 1000) * 1000);
                        if (btnRoundCounter) {
                            btnRoundCounter.textContent = 'Bulatkan ke Rp ' + formatNumberDots(rounded);
                            btnRoundCounter.dataset.rounded = String(rounded);
                        }
                        roundCounterBox.classList.remove('hidden');
                    } else {
                        roundCounterBox.classList.add('hidden');
                    }
                }
                if (selectBarangBarter && corridorInfoBox) {
                    const sameItem = Number(selectBarangBarter.value) === Number(CURRENT_OFFERED_ID);
                    if (!sameItem) {
                        corridorInfoBox.textContent = 'Kamu memilih barang tukaran baru dari katalogmu. Batas koridor sebelumnya di-reset penuh (kelipatan Rp 1.000).';
                    } else if (COUNTER_RULES.can_counter) {
                        corridorInfoBox.innerHTML = 'Rentang valid pada barang yang sama: <strong>' + COUNTER_RULES.min_label + '</strong> s/d <strong>' + COUNTER_RULES.max_label + '</strong> (kelipatan Rp 1.000).';
                    } else {
                        corridorInfoBox.textContent = 'Selisih tawaran pada barang ini sudah mentok di kelipatan Rp 1.000. Ganti barang tukaran bila ingin mengirim penawaran baru.';
                    }
                }
            }

            penanggungRadios.forEach(function(r) {
                r.addEventListener('change', syncModalCounterState);
            });
            if (selectBarangBarter) {
                selectBarangBarter.addEventListener('change', syncModalCounterState);
            }
            if (inputTambahan) {
                inputTambahan.addEventListener('input', function() {
                    const num = parseDigits(inputTambahan.value);
                    inputTambahan.value = num > 0 ? formatNumberDots(num) : '';
                    if (errorBarter) errorBarter.classList.add('hidden');
                    syncModalCounterState();
                });
            }
            if (btnRoundCounter && inputTambahan) {
                btnRoundCounter.addEventListener('click', function() {
                    const rounded = Number(this.dataset.rounded || 0);
                    if (rounded >= 1000) {
                        inputTambahan.value = formatNumberDots(rounded);
                        syncModalCounterState();
                        inputTambahan.focus();
                    }
                });
            }
            if (inputCatatanCounter && counterNoteLen) {
                inputCatatanCounter.addEventListener('input', function() {
                    counterNoteLen.textContent = inputCatatanCounter.value.length + '/300';
                });
            }

            function submitBarterAction(action, extraFields) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'status_barter.php?id=' + barterId;
                form.className = 'hidden';

                const fields = Object.assign({
                    csrf_token: csrfToken,
                    action: action,
                    barter_id: String(barterId)
                }, extraFields || {});

                Object.keys(fields).forEach(function(key) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = key;
                    input.value = fields[key];
                    form.appendChild(input);
                });

                document.body.appendChild(form);
                form.submit();
            }

            // Tutup modal via tombol close atau klik backdrop
            document.querySelectorAll('[data-close-dialog]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const targetId = this.getAttribute('data-close-dialog');
                    const dlg = targetId ? document.getElementById(targetId) : null;
                    if (dlg && dlg.open) dlg.close();
                });
            });

            [modalBarterBaru, modalTolak, modalKonfirmasi].forEach(function(dlg) {
                if (!dlg) return;
                dlg.addEventListener('click', function(e) {
                    const rect = dlg.getBoundingClientRect();
                    const outside = e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom;
                    if (outside) dlg.close();
                });
            });

            if (btnAjukanBaru && modalBarterBaru) {
                btnAjukanBaru.addEventListener('click', function() {
                    if (errorBarter) errorBarter.classList.add('hidden');
                    modalBarterBaru.showModal();
                });
            }

            if (formBarterBaru) {
                formBarterBaru.addEventListener('submit', function(e) {
                    const pihak = getModalPenanggung();
                    const nominal = inputTambahan ? parseDigits(inputTambahan.value) : 0;
                    if (pihak !== 'tidak_ada' && (nominal < 1000 || nominal % 1000 !== 0)) {
                        e.preventDefault();
                        if (errorBarter) {
                            errorBarter.textContent = 'Nominal tambahan uang wajib kelipatan Rp 1.000 (minimal Rp 1.000), atau pilih Tukar Setara.';
                            errorBarter.classList.remove('hidden');
                        }
                        syncModalCounterState();
                        return;
                    }

                    const sameItem = !selectBarangBarter || Number(selectBarangBarter.value) === Number(CURRENT_OFFERED_ID);
                    const netVal = pihak === 'pembeli' ? nominal : (pihak === 'penjual' ? -nominal : 0);
                    if (sameItem) {
                        if (!COUNTER_RULES.can_counter) {
                            e.preventDefault();
                            if (errorBarter) {
                                errorBarter.textContent = 'Selisih tawaran pada barang ini sudah mentok. Pilih barang lain dari katalog atau terima penawaran penjual.';
                                errorBarter.classList.remove('hidden');
                            }
                            return;
                        }
                        if (netVal < Number(COUNTER_RULES.min_net_allowed) || netVal > Number(COUNTER_RULES.max_net_allowed)) {
                            e.preventDefault();
                            if (errorBarter) {
                                errorBarter.textContent = 'Tawaran pada barang yang sama harus berada di antara "' + COUNTER_RULES.min_label + '" hingga "' + COUNTER_RULES.max_label + '".';
                                errorBarter.classList.remove('hidden');
                            }
                            return;
                        }
                    }

                    if (submitBarterBtn) submitBarterBtn.disabled = true;
                });
            }

            if (btnTerima && modalKonfirmasi) {
                btnTerima.addEventListener('click', function() {
                    pendingConfirmAction = 'terima_barter';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Terima & Lanjut Checkout';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Kamu menyetujui kesepakatan barter dengan ' + lawanNama + '. Stok kedua barang ditahan selama 1 jam untuk Dual-Checkout ke Rekber Loot-E.';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Terima & Checkout';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnBatalkan && modalKonfirmasi) {
                btnBatalkan.addEventListener('click', function() {
                    pendingConfirmAction = 'batalkan_penawaran';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Batalkan Penawaran Barter';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Yakin ingin membatalkan penawaran barter ini? Kamu dapat langsung mengajukan barter baru setelahnya tanpa masa jeda.';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Batalkan Penawaran';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-[#DC2626] rounded-sm text-white text-xs font-bold hover:bg-[#B91C1C] transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnTolak && modalTolak) {
                btnTolak.addEventListener('click', function() {
                    modalTolak.querySelectorAll('.reject-preset-cb').forEach(function(cb) {
                        cb.checked = false;
                    });
                    if (inputAlasanTolak) inputAlasanTolak.value = '';
                    if (submitTolakBtn) submitTolakBtn.disabled = false;
                    modalTolak.showModal();
                });
            }

            if (submitTolakBtn && modalTolak) {
                submitTolakBtn.addEventListener('click', function() {
                    const selected = Array.from(modalTolak.querySelectorAll('.reject-preset-cb:checked'))
                        .map(function(cb) { return cb.value.trim(); })
                        .filter(Boolean);
                    const customText = inputAlasanTolak ? inputAlasanTolak.value.trim() : '';
                    if (customText) selected.push(customText);
                    const combinedReason = selected.join('; ').slice(0, 255);

                    submitTolakBtn.disabled = true;
                    modalTolak.close();
                    submitBarterAction('tolak_penawaran', { alasan_tolak: combinedReason });
                });
            }

            if (btnKonfirmasiYa && modalKonfirmasi) {
                btnKonfirmasiYa.addEventListener('click', function() {
                    if (!pendingConfirmAction) return;
                    btnKonfirmasiYa.disabled = true;
                    modalKonfirmasi.close();
                    submitBarterAction(pendingConfirmAction);
                });
            }

            const initialFlash = <?= json_encode($barterFlashMessage, JSON_UNESCAPED_UNICODE) ?>;
            if (initialFlash) {
                showToast(initialFlash);
            }
        })();
    </script>
</body>

</html>
