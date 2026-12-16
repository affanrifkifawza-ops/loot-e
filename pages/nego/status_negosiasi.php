<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";

if (!isLoggedIn()) {
    $redirectUrl = "status_negosiasi.php" . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header("Location: login.php?redirect=" . urlencode($redirectUrl));
    exit;
}

$currentUser   = getCurrentUser();
$userId        = (int)$currentUser['id'];
$isAdmin       = (($currentUser['peran'] ?? 'user') === 'admin');
$navActivePage = 'negosiasi';

if (empty($_SESSION['csrf_nego'])) {
    $_SESSION['csrf_nego'] = bin2hex(random_bytes(32));
}
$csrfNego = $_SESSION['csrf_nego'];

$negoFlash = null;
if (!empty($_SESSION['nego_flash']) && is_array($_SESSION['nego_flash'])) {
    $negoFlash = [
        'type'    => (string)($_SESSION['nego_flash']['type'] ?? 'success'),
        'message' => trim((string)($_SESSION['nego_flash']['message'] ?? '')),
    ];
    unset($_SESSION['nego_flash']);
}

$negoIdParam   = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : null;
$produkIdParam = isset($_GET['produk_id']) && is_numeric($_GET['produk_id']) ? (int)$_GET['produk_id'] : null;

function formatTanggalIndo(string $dateStr, bool $withTime = false, bool $shortMonth = false): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    $monthsFull = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    $monthsShort = [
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

function formatRingkasWaktu(string $dateStr): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    $monthsShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $m = (int)date('n', $ts);
    return date('j', $ts) . ' ' . $monthsShort[$m] . ', ' . date('H:i', $ts) . ' WIB';
}

function ekstrakKota(?string $alamat): string
{
    $kota = formatAlamatRingkas($alamat, true);
    return $kota !== '' ? $kota : 'Indonesia';
}

$negoRow       = null;
$produkRow     = null;
$riwayatRows   = [];
$sudahCheckout = false;
$counterpartyStats = [
    'rating_toko'       => null,
    'total_ulasan_toko' => 0,
    'transaksi_selesai' => 0,
    'total_transaksi'   => 0,
];

try {
    $db = getDbConnection();

    // POST Handler: Semua aksi giliran Pembeli dan Penjual pada Shared Room Negosiasi
    $allowedActions = [
        'ajukan_harga_baru',
        'terima_tawaran',
        'tolak_penawaran',
        'batalkan_penawaran',
        'terima_nego_seller',
        'tawar_balik_seller',
        'tolak_nego_seller',
    ];

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', $allowedActions, true)) {
        if ($isAdmin) {
            header("Location: admin/transaksi.php?tab=tawaran");
            exit;
        }
        $action       = (string)$_POST['action'];
        $postedToken  = (string)($_POST['csrf_token'] ?? '');
        $reqNegoId    = isset($_POST['nego_id']) && is_numeric($_POST['nego_id']) ? (int)$_POST['nego_id'] : 0;
        $redirectSelf = 'status_negosiasi.php' . ($reqNegoId > 0 ? '?id=' . $reqNegoId : '');

        if (!hash_equals($csrfNego, $postedToken)) {
            $_SESSION['nego_flash'] = ['type' => 'error', 'message' => 'Sesi form tidak valid. Silakan muat ulang halaman.'];
            header('Location: ' . $redirectSelf);
            exit;
        }

        try {
            $db->beginTransaction();

            $stmtTarget = $db->prepare("
                SELECT n.*, p.id_penjual, p.nama_produk, p.harga AS harga_asli, p.stok, p.status_produk, p.bisa_nego
                FROM negosiasi n
                JOIN produk p ON p.id = n.id_produk
                WHERE n.id = ?
                FOR UPDATE
            ");
            $stmtTarget->execute([$reqNegoId]);
            $targetNego = $stmtTarget->fetch();

            if (!$targetNego) {
                throw new RuntimeException('Data negosiasi tidak ditemukan.');
            }

            $isBuyerActor  = ((int)$targetNego['id_pembeli'] === $userId);
            $isSellerActor = ((int)$targetNego['id_penjual'] === $userId);

            if (!$isBuyerActor && !$isSellerActor) {
                throw new RuntimeException('Kamu tidak memiliki akses ke sesi negosiasi ini.');
            }

            $curStatus  = (string)$targetNego['status'];
            $hargaAsliN = (int)$targetNego['harga_asli'];
            $qtyN       = max(1, (int)$targetNego['kuantitas']);

            $stmtLastBuyerPost = $db->prepare("
                SELECT harga
                FROM riwayat_negosiasi
                WHERE id_negosiasi = ? AND pengirim_tawaran = 'pembeli'
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtLastBuyerPost->execute([$reqNegoId]);
            $lastBuyerOfferPost = (int)($stmtLastBuyerPost->fetchColumn() ?: 0);

            $stmtLastSellerPost = $db->prepare("
                SELECT harga
                FROM riwayat_negosiasi
                WHERE id_negosiasi = ? AND pengirim_tawaran = 'penjual'
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtLastSellerPost->execute([$reqNegoId]);
            $lastSellerOfferPost = (int)($stmtLastSellerPost->fetchColumn() ?: 0);

            // --- AKSI PEMBELI ---
            if ($action === 'batalkan_penawaran') {
                if (!$isBuyerActor) {
                    throw new RuntimeException('Hanya pembeli yang dapat membatalkan penawaran.');
                }
                if ($curStatus !== 'pending' || $lastSellerOfferPost > 0) {
                    throw new RuntimeException('Penawaran tidak dapat dibatalkan karena penjual sudah merespons atau sesi sudah berakhir.');
                }

                $stmtCancel = $db->prepare("
                    DELETE FROM negosiasi
                    WHERE id = ? AND id_pembeli = ? AND status = 'pending'
                ");
                $stmtCancel->execute([$reqNegoId, $userId]);
                $db->commit();

                $_SESSION['checkout_flash'] = ['message' => 'Penawaran berhasil dibatalkan tanpa memotong kuota harian maupun masa jeda.'];
                header('Location: detail_produk.php?id=' . (int)$targetNego['id_produk']);
                exit;
            }

            if ($action === 'ajukan_harga_baru') {
                if (!$isBuyerActor) {
                    throw new RuntimeException('Aksi ini hanya untuk pembeli.');
                }
                if ($curStatus !== 'counter_offer') {
                    throw new RuntimeException('Tawaran baru hanya dapat diajukan saat giliran pembeli (status Penawaran Balik).');
                }
                if ((string)$targetNego['status_produk'] !== 'tersedia' || (int)$targetNego['stok'] < $qtyN) {
                    throw new RuntimeException('Stok produk tidak mencukupi untuk melanjutkan negosiasi ini.');
                }

                $nominalRaw = preg_replace('/[^0-9]/', '', (string)($_POST['nominal'] ?? ''));
                $nominal    = $nominalRaw !== '' ? (int)$nominalRaw : 0;
                $catatanRaw = trim((string)($_POST['catatan'] ?? ''));
                $catatan    = $catatanRaw !== '' ? mb_substr($catatanRaw, 0, 255) : null;

                $counterRules = hitungAturanCounterNego($hargaAsliN, $lastBuyerOfferPost, $lastSellerOfferPost, 'pembeli');
                $counterStep  = (int)$counterRules['step'];
                $minCounter   = (int)$counterRules['min_allowed'];
                $maxCounter   = (int)$counterRules['max_allowed'];

                if (!$counterRules['can_counter']) {
                    throw new RuntimeException('Selisih tawaran sudah sangat dekat. Silakan langsung terima penawaran penjual atau tolak.');
                }
                if ($nominal <= 0 || $nominal % $counterStep !== 0) {
                    throw new RuntimeException('Nominal tawaran harus kelipatan ' . formatRupiah($counterStep) . ' (tanpa angka perak).');
                }
                if ($nominal < $minCounter) {
                    throw new RuntimeException('Tawaran baru harus lebih tinggi dari tawaran terakhirmu (' . formatRupiah($lastBuyerOfferPost) . '), minimal ' . formatRupiah($minCounter) . '.');
                }
                if ($nominal > $maxCounter || $nominal >= $hargaAsliN) {
                    throw new RuntimeException('Tawaran baru harus di bawah penawaran balik penjual (' . formatRupiah($lastSellerOfferPost) . '), maksimal ' . formatRupiah($maxCounter) . '.');
                }

                $stmtUpd = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'pending', batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                    WHERE id = ? AND id_pembeli = ?
                ");
                $stmtUpd->execute([$reqNegoId, $userId]);

                $stmtInsRw = $db->prepare("
                    INSERT INTO riwayat_negosiasi (id_negosiasi, pengirim_tawaran, harga, catatan)
                    VALUES (?, 'pembeli', ?, ?)
                ");
                $stmtInsRw->execute([$reqNegoId, $nominal, $catatan]);

                $db->commit();
                $_SESSION['nego_flash'] = ['type' => 'success', 'message' => 'Tawaran harga baru berhasil dikirim ke penjual.'];
                header('Location: ' . $redirectSelf);
                exit;
            }

            if ($action === 'terima_tawaran') {
                if (!$isBuyerActor) {
                    throw new RuntimeException('Aksi ini hanya untuk pembeli.');
                }
                if ($curStatus !== 'counter_offer') {
                    throw new RuntimeException('Penawaran hanya dapat diterima saat status Penawaran Balik.');
                }
                if ((string)$targetNego['status_produk'] !== 'tersedia' || (int)$targetNego['stok'] < $qtyN) {
                    throw new RuntimeException('Stok produk tidak mencukupi untuk melanjutkan negosiasi ini.');
                }
                if ($lastSellerOfferPost <= 0) {
                    throw new RuntimeException('Nominal penawaran balik penjual tidak ditemukan.');
                }

                $stmtAccept = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'diterima', harga_deal = ?
                    WHERE id = ? AND id_pembeli = ?
                ");
                $stmtAccept->execute([$lastSellerOfferPost, $reqNegoId, $userId]);
                $db->commit();

                $_SESSION['checkout_intent'] = [
                    'source'  => 'nego',
                    'nego_id' => $reqNegoId,
                ];
                header('Location: checkout.php');
                exit;
            }

            if ($action === 'tolak_penawaran') {
                if (!$isBuyerActor) {
                    throw new RuntimeException('Aksi ini hanya untuk pembeli.');
                }
                if ($curStatus !== 'counter_offer') {
                    throw new RuntimeException('Penawaran hanya dapat ditolak saat ada penawaran balik dari penjual.');
                }

                $alasanRaw = trim((string)($_POST['alasan_tolak'] ?? ''));
                $alasan    = $alasanRaw !== '' ? mb_substr($alasanRaw, 0, 255) : null;

                $stmtReject = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'ditolak', ditolak_oleh = 'pembeli', alasan_tolak = ?
                    WHERE id = ? AND id_pembeli = ?
                ");
                $stmtReject->execute([$alasan, $reqNegoId, $userId]);
                $db->commit();

                $_SESSION['nego_flash'] = ['type' => 'success', 'message' => 'Penawaran balik penjual telah ditolak.'];
                header('Location: ' . $redirectSelf);
                exit;
            }

            // --- AKSI PENJUAL ---
            if ($action === 'terima_nego_seller') {
                if (!$isSellerActor) {
                    throw new RuntimeException('Hanya penjual produk ini yang dapat menyetujui penawaran.');
                }
                if ($curStatus !== 'pending') {
                    throw new RuntimeException('Penawaran hanya dapat diterima saat giliran penjual (status Menunggu Penjual).');
                }
                if ((string)$targetNego['status_produk'] !== 'tersedia' || (int)$targetNego['stok'] < $qtyN) {
                    throw new RuntimeException('Stok produk tidak mencukupi atau produk sedang tidak tayang.');
                }
                if ($lastBuyerOfferPost <= 0) {
                    throw new RuntimeException('Nominal penawaran pembeli tidak ditemukan.');
                }

                $stmtAcceptSeller = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'diterima', harga_deal = ?
                    WHERE id = ?
                ");
                $stmtAcceptSeller->execute([$lastBuyerOfferPost, $reqNegoId]);
                $db->commit();

                $_SESSION['nego_flash'] = [
                    'type'    => 'success',
                    'message' => 'Penawaran ' . formatRupiah($lastBuyerOfferPost) . ' berhasil disetujui. Menunggu pembeli menyelesaikan checkout.',
                ];
                header('Location: ' . $redirectSelf);
                exit;
            }

            if ($action === 'tawar_balik_seller') {
                if (!$isSellerActor) {
                    throw new RuntimeException('Hanya penjual produk ini yang dapat mengirim tawar balik.');
                }
                if ($curStatus !== 'pending') {
                    throw new RuntimeException('Tawar balik hanya dapat dikirim saat giliran penjual (status Menunggu Penjual).');
                }
                if ((string)$targetNego['status_produk'] !== 'tersedia' || (int)$targetNego['stok'] < $qtyN) {
                    throw new RuntimeException('Stok produk tidak mencukupi atau produk sedang tidak tayang.');
                }
                if ($lastBuyerOfferPost <= 0) {
                    throw new RuntimeException('Nominal penawaran pembeli tidak ditemukan.');
                }

                $nominalRaw = preg_replace('/[^0-9]/', '', (string)($_POST['nominal'] ?? ''));
                $nominal    = $nominalRaw !== '' ? (int)$nominalRaw : 0;
                $catatanRaw = trim((string)($_POST['catatan'] ?? ''));
                $catatan    = $catatanRaw !== '' ? mb_substr($catatanRaw, 0, 255) : null;

                $sellerRules = hitungAturanCounterNego($hargaAsliN, $lastBuyerOfferPost, $lastSellerOfferPost, 'penjual');
                $counterStep = (int)$sellerRules['step'];
                $minCounter  = (int)$sellerRules['min_allowed'];
                $maxCounter  = (int)$sellerRules['max_allowed'];

                if (!$sellerRules['can_counter']) {
                    throw new RuntimeException('Selisih tawaran sudah sangat dekat. Silakan langsung terima penawaran pembeli.');
                }
                if ($nominal <= 0 || $nominal % $counterStep !== 0) {
                    throw new RuntimeException('Nominal tawar balik harus kelipatan ' . formatRupiah($counterStep) . ' (tanpa angka perak).');
                }
                if ($nominal < $minCounter || $nominal > $maxCounter || $nominal > 2000000000) {
                    throw new RuntimeException('Nominal tawar balik harus antara ' . formatRupiah($minCounter) . ' hingga maksimal ' . formatRupiah($maxCounter) . '.');
                }

                $stmtCounter = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'counter_offer', batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                    WHERE id = ?
                ");
                $stmtCounter->execute([$reqNegoId]);

                $stmtInsRw = $db->prepare("
                    INSERT INTO riwayat_negosiasi (id_negosiasi, pengirim_tawaran, harga, catatan)
                    VALUES (?, 'penjual', ?, ?)
                ");
                $stmtInsRw->execute([$reqNegoId, $nominal, $catatan]);

                $db->commit();
                $_SESSION['nego_flash'] = [
                    'type'    => 'success',
                    'message' => 'Tawar balik ' . formatRupiah($nominal) . ' berhasil dikirim kepada pembeli.',
                ];
                header('Location: ' . $redirectSelf);
                exit;
            }

            if ($action === 'tolak_nego_seller') {
                if (!$isSellerActor) {
                    throw new RuntimeException('Hanya penjual produk ini yang dapat menolak penawaran.');
                }
                if ($curStatus !== 'pending') {
                    throw new RuntimeException('Penawaran hanya dapat ditolak saat giliran penjual (status Menunggu Penjual).');
                }

                $alasanRaw = trim((string)($_POST['alasan_tolak'] ?? ''));
                $alasan    = $alasanRaw !== '' ? mb_substr($alasanRaw, 0, 255) : null;

                $stmtRejectSeller = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'ditolak', ditolak_oleh = 'penjual', alasan_tolak = ?
                    WHERE id = ?
                ");
                $stmtRejectSeller->execute([$alasan, $reqNegoId]);
                $db->commit();

                $_SESSION['nego_flash'] = ['type' => 'success', 'message' => 'Penawaran pembeli telah ditolak.'];
                header('Location: ' . $redirectSelf);
                exit;
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $_SESSION['nego_flash'] = [
                'type'    => 'error',
                'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses aksi negosiasi. Silakan coba lagi.',
            ];
            header('Location: ' . $redirectSelf);
            exit;
        }
    }

    // Query dasar sesi negosiasi (mendukung akses Pembeli, Penjual, maupun Admin)
    $sqlNegoBase = "
        SELECT n.*,
               TIMESTAMPDIFF(SECOND, NOW(), n.batas_waktu) AS sisa_batas_detik,
               TIMESTAMPDIFF(SECOND, n.updated_at, NOW()) AS elapsed_since_update_detik,
               p.id_penjual, p.id_kategori, p.nama_produk, p.foto, p.harga AS harga_produk,
               p.stok, p.kondisi, p.bisa_nego, p.status_produk,
               k.nama_kategori,
               pj.nama AS nama_penjual, pj.alamat AS alamat_penjual, pj.is_verified AS penjual_verified,
               pb.nama AS nama_pembeli, pb.alamat AS alamat_pembeli, pb.is_verified AS pembeli_verified,
               EXISTS (
                   SELECT 1
                   FROM pesanan ps
                   JOIN detail_pesanan dp ON dp.id_pesanan = ps.id
                   WHERE ps.id_pembeli = n.id_pembeli
                     AND dp.id_produk = n.id_produk
                     AND ps.tipe_transaksi = 'hasil_nego'
                     AND ps.status_pesanan <> 'dibatalkan'
                     AND ps.created_at >= n.created_at
               ) AS sudah_checkout
        FROM negosiasi n
        JOIN produk p ON p.id = n.id_produk
        JOIN kategori k ON k.id = p.id_kategori
        JOIN pengguna pj ON pj.id = p.id_penjual
        JOIN pengguna pb ON pb.id = n.id_pembeli
    ";

    if ($negoIdParam !== null) {
        $stmtNego = $db->prepare($sqlNegoBase . " WHERE n.id = ? AND (n.id_pembeli = ? OR p.id_penjual = ? OR ? = 1) LIMIT 1");
        $stmtNego->execute([$negoIdParam, $userId, $userId, $isAdmin ? 1 : 0]);
        $negoRow = $stmtNego->fetch() ?: null;
    } elseif ($produkIdParam !== null) {
        $stmtNego = $db->prepare($sqlNegoBase . " WHERE n.id_produk = ? AND (n.id_pembeli = ? OR p.id_penjual = ?) ORDER BY n.created_at DESC, n.id DESC LIMIT 1");
        $stmtNego->execute([$produkIdParam, $userId, $userId]);
        $negoRow = $stmtNego->fetch() ?: null;
    } else {
        $stmtNego = $db->prepare($sqlNegoBase . " WHERE n.id_pembeli = ? OR p.id_penjual = ? ORDER BY n.updated_at DESC, n.id DESC LIMIT 1");
        $stmtNego->execute([$userId, $userId]);
        $negoRow = $stmtNego->fetch() ?: null;
    }

    if ($negoRow) {
        $sudahCheckout = !empty($negoRow['sudah_checkout']);

        $stmtRiwayat = $db->prepare("
            SELECT id, pengirim_tawaran, harga, catatan, waktu
            FROM riwayat_negosiasi
            WHERE id_negosiasi = ?
            ORDER BY waktu DESC, id DESC
        ");
        $stmtRiwayat->execute([(int)$negoRow['id']]);
        $riwayatRows = $stmtRiwayat->fetchAll();

        $isSellerViewCheck = ((int)$negoRow['id_penjual'] === $userId);
        if ($isSellerViewCheck) {
            $idPembeli = (int)$negoRow['id_pembeli'];
            $stmtBuyerStats = $db->prepare("
                SELECT
                    COUNT(CASE WHEN status_pesanan = 'selesai' THEN 1 END) AS transaksi_selesai,
                    COUNT(*) AS total_transaksi
                FROM pesanan
                WHERE id_pembeli = ?
            ");
            $stmtBuyerStats->execute([$idPembeli]);
            $counterpartyStats = array_merge($counterpartyStats, $stmtBuyerStats->fetch() ?: []);
        } else {
            $idPenjual = (int)$negoRow['id_penjual'];
            $stmtSellerStats = $db->prepare("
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
            $stmtSellerStats->execute([$idPenjual, $idPenjual, $idPenjual, $idPenjual]);
            $counterpartyStats = $stmtSellerStats->fetch() ?: $counterpartyStats;
        }
    }
} catch (PDOException $e) {
    $negoRow = null;
}

if (!$negoRow) {
    header("Location: nego_buyer.php");
    exit;
}

$isSellerView = ((int)$negoRow['id_penjual'] === $userId);
$isBuyerView  = ((int)$negoRow['id_pembeli'] === $userId);
$viewerRole   = $isSellerView ? 'penjual' : 'pembeli';
$navActivePage = $isSellerView ? 'pengajuan_nego' : 'negosiasi';
$backListUrl   = $isSellerView ? 'pengajuan_nego.php' : 'nego_buyer.php';
$backListLabel = $isSellerView ? 'Kembali ke Pengajuan Nego' : 'Kembali ke Daftar Nego';

$hargaAsli    = (int)$negoRow['harga_produk'];
$stokProduk   = (int)$negoRow['stok'];
$statusProduk = (string)$negoRow['status_produk'];
$qtyNego      = max(1, (int)$negoRow['kuantitas']);
$statusKey    = (string)$negoRow['status'];
$ditolakOleh  = $negoRow['ditolak_oleh'] ?? null;
$alasanTolak  = trim((string)($negoRow['alasan_tolak'] ?? ''));

$tawaranPembeli = null;
$tawaranPenjual = null;
$waktuPembeli   = null;
$waktuPenjual   = null;
$catatanPembeli = null;
$catatanPenjual = null;

foreach ($riwayatRows as $rw) {
    if ($rw['pengirim_tawaran'] === 'pembeli' && $tawaranPembeli === null) {
        $tawaranPembeli = (int)$rw['harga'];
        $waktuPembeli   = (string)$rw['waktu'];
        $catatanPembeli = trim((string)($rw['catatan'] ?? ''));
    }
    if ($rw['pengirim_tawaran'] === 'penjual' && $tawaranPenjual === null) {
        $tawaranPenjual = (int)$rw['harga'];
        $waktuPenjual   = (string)$rw['waktu'];
        $catatanPenjual = trim((string)($rw['catatan'] ?? ''));
    }
}

$hasSellerResponded = ($tawaranPenjual !== null);
$canBuyerCancel     = ($isBuyerView && $statusKey === 'pending' && !$hasSellerResponded);
$produkAvailable    = ($statusProduk === 'tersedia' && $stokProduk >= $qtyNego);

$isMyTurn = ($isSellerView && $statusKey === 'pending') || ($isBuyerView && $statusKey === 'counter_offer');
$canActTurn = $isMyTurn && $produkAvailable;

// Hitung penghematan dari nominal nyata (tanpa angka karangan)
$hematPembeli  = $tawaranPembeli !== null ? max(0, $hargaAsli - $tawaranPembeli) : 0;
$persenPembeli = ($hargaAsli > 0 && $tawaranPembeli !== null) ? number_format(($hematPembeli / $hargaAsli) * 100, 1) . '%' : '0.0%';

$hematPenjual  = $tawaranPenjual !== null ? max(0, $hargaAsli - $tawaranPenjual) : 0;
$persenPenjual = ($hargaAsli > 0 && $tawaranPenjual !== null) ? number_format(($hematPenjual / $hargaAsli) * 100, 1) . '%' : '0.0%';

// Aturan counter dinamis untuk pihak yang sedang pegang bola
$activeCounterRules = hitungAturanCounterNego(
    $hargaAsli,
    (int)($tawaranPembeli ?? 0),
    (int)($tawaranPenjual ?? 0),
    $viewerRole
);

// Metadata status kontekstual berdasarkan POV (Pembeli vs Penjual)
if ($statusProduk === 'habis' || $stokProduk <= 0) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Produk Habis)',
        'judul'     => 'Produk Sudah Habis Terjual',
        'deskripsi' => 'Sesi negosiasi ditutup karena stok produk sudah habis terjual.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'nonaktif') {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Produk Nonaktif)',
        'judul'     => 'Produk Dinonaktifkan Penjual',
        'deskripsi' => 'Produk sedang dinonaktifkan sementara sehingga sesi negosiasi ditutup.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'tersedia' && $stokProduk < $qtyNego) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Stok Tidak Cukup)',
        'judul'     => 'Sisa Stok Tidak Mencukupi',
        'deskripsi' => 'Sisa stok produk (' . $stokProduk . ' unit) tidak lagi mencukupi jumlah unit pada tawaran (' . $qtyNego . ' unit).',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} else {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Stok Kembali Tersedia)',
        'judul'     => 'Sesi Sebelumnya Ditutup, Produk Kembali Tersedia',
        'deskripsi' => 'Sesi ini sebelumnya tertutup saat stok sempat habis, namun produk saat ini tersedia kembali.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
}

$penolakLabel = $ditolakOleh === 'penjual'
    ? ($isSellerView ? 'Kamu (Penjual)' : 'Penjual')
    : ($ditolakOleh === 'pembeli' ? ($isBuyerView ? 'Kamu (Pembeli)' : 'Pembeli') : '');

$statusMap = [
    'pending' => [
        'badge'     => $isSellerView ? 'Giliran Kamu' : 'Menunggu Penjual',
        'label'     => $isSellerView ? 'Menunggu Keputusan Kamu' : 'Menunggu Respons Penjual',
        'judul'     => $isSellerView
            ? ($hasSellerResponded ? 'Pembeli Mengajukan Harga Baru' : 'Ada Penawaran Harga Baru dari Pembeli')
            : ($hasSellerResponded ? 'Tawaran Barumu Sedang Ditinjau Penjual' : 'Menunggu Respons dari Penjual'),
        'deskripsi' => $isSellerView
            ? 'Tinjau penawaran harga pembeli di bawah ini. Kamu dapat menerima langsung, mengajukan tawar balik, atau menolak penawaran.'
            : 'Penawaran harga kamu telah dikirim ke penjual. Pantau halaman ini untuk melihat apakah penjual menerima, mengajukan tawar balik, atau menolak.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'counter_offer' => [
        'badge'     => $isBuyerView ? 'Giliran Kamu' : 'Menunggu Pembeli',
        'label'     => $isBuyerView ? 'Penawaran Balik dari Penjual' : 'Menunggu Respons Pembeli',
        'judul'     => $isBuyerView
            ? 'Penjual Memberikan Penawaran Balik'
            : 'Tawar Balikmu Sedang Ditinjau Pembeli',
        'deskripsi' => $isBuyerView
            ? 'Penjual mengirimkan harga baru untuk barang ini. Kamu dapat langsung menerima & checkout, mengajukan harga baru, atau menolak.'
            : 'Penawaran balik kamu sudah dikirim ke pembeli. Tunggu konfirmasi atau tawaran lanjutan dari pembeli.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'diterima' => [
        'badge'     => 'Disetujui',
        'label'     => $sudahCheckout ? 'Kesepakatan Selesai (Sudah Checkout)' : 'Penawaran Disetujui',
        'judul'     => 'Kesepakatan Harga Tercapai',
        'deskripsi' => $isSellerView
            ? ($sudahCheckout
                ? 'Pembeli sudah melanjutkan pesanan ke checkout dengan harga kesepakatan. Pantau pesanan masuk di halaman toko.'
                : 'Harga kesepakatan telah dikonfirmasi. Menunggu pembeli menyelesaikan pembayaran melalui checkout.')
            : ($sudahCheckout
                ? 'Kesepakatan harga sudah masuk ke pesanan kamu. Pantau status pembayaran dan pengiriman di Pesanan Saya.'
                : 'Harga negosiasi telah disepakati. Segera lanjutkan ke checkout sebelum stok habis dibeli pembeli lain.'),
        'step2'     => 'done',
        'step3'     => 'done',
    ],
    'ditolak' => [
        'badge'     => 'Ditolak',
        'label'     => $penolakLabel !== '' ? ('Ditolak oleh ' . $penolakLabel) : 'Penawaran Ditolak',
        'judul'     => 'Penawaran Harga Belum Disepakati',
        'deskripsi' => $isBuyerView
            ? 'Sesi negosiasi ini ditutup karena penawaran ditolak. Kamu dapat menawar ulang dengan nominal lebih tinggi setelah masa jeda 30 menit.'
            : 'Sesi negosiasi ini telah ditutup karena penawaran ditolak.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'expired' => [
        'badge'     => 'Kedaluwarsa',
        'label'     => 'Batas Waktu Negosiasi Habis',
        'judul'     => 'Sesi Negosiasi Telah Berakhir',
        'deskripsi' => 'Batas waktu konfirmasi negosiasi telah habis.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'gagal' => $gagalMeta,
];
$statusMeta = $statusMap[$statusKey] ?? $statusMap['pending'];

// Countdown dari MySQL TIMESTAMPDIFF (bebas selisih timezone)
$cooldownDetik = 0;
if ($isBuyerView && $statusKey === 'ditolak' && isset($negoRow['elapsed_since_update_detik'])) {
    $elapsedSec    = max(0, (int)$negoRow['elapsed_since_update_detik']);
    $cooldownDetik = min(1800, max(0, 1800 - $elapsedSec));
}

$countdownLabel = '';
$countdownStr   = '';
if (in_array($statusKey, ['pending', 'counter_offer'], true)) {
    $countdownLabel = 'Berakhir dalam:';
    $sisaDetik      = max(0, (int)($negoRow['sisa_batas_detik'] ?? 0));
    $h = str_pad((string)floor($sisaDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($sisaDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($sisaDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
} elseif ($isBuyerView && $statusKey === 'ditolak' && $cooldownDetik > 0) {
    $countdownLabel = 'Dapat ajukan lagi dalam:';
    $h = str_pad((string)floor($cooldownDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($cooldownDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($cooldownDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
}

$createdBase  = (string)$negoRow['created_at'];
$tanggalMulai = formatTanggalIndo($createdBase, false, false);
$waktuStep1   = $waktuPembeli ? formatRingkasWaktu($waktuPembeli) : formatRingkasWaktu($createdBase);
$waktuStep2   = $waktuPenjual
    ? formatRingkasWaktu($waktuPenjual)
    : ($statusKey === 'pending' ? 'Menunggu respons' : formatRingkasWaktu((string)$negoRow['updated_at']));
$waktuStep3   = $statusKey === 'diterima'
    ? 'Kesepakatan disetujui'
    : ($statusKey === 'ditolak' ? 'Ditolak' : 'Menunggu keputusan');

// Susun daftar Riwayat Penawaran murni dari database
$riwayatTampil = [];
foreach ($riwayatRows as $idx => $rw) {
    $isPengirimPenjual = ($rw['pengirim_tawaran'] === 'penjual');
    if ($isSellerView) {
        $judulRw = $isPengirimPenjual
            ? 'Kamu mengirim penawaran balik'
            : ((string)$negoRow['nama_pembeli'] . ' mengajukan penawaran');
    } else {
        $judulRw = $isPengirimPenjual
            ? 'Penjual mengirim penawaran balik'
            : 'Kamu mengajukan penawaran';
    }
    $riwayatTampil[] = [
        'aktor'    => $isPengirimPenjual ? 'penjual' : 'pembeli',
        'judul'    => $judulRw,
        'status'   => $idx === 0 && in_array($statusKey, ['pending', 'counter_offer'], true)
            ? 'Penawaran Terbaru'
            : ($isPengirimPenjual ? 'Tawar Balik' : 'Pengajuan'),
        'is_badge' => $idx === 0 && in_array($statusKey, ['pending', 'counter_offer'], true),
        'nominal'  => (int)$rw['harga'],
        'waktu'    => formatTanggalIndo((string)$rw['waktu'], true, true),
        'catatan'  => trim((string)($rw['catatan'] ?? '')),
    ];
}

// Nominal aktif pada kotak ringkasan sidebar
if ($statusKey === 'diterima' && !empty($negoRow['harga_deal'])) {
    $hargaAktifSidebar = (int)$negoRow['harga_deal'];
    $labelAktifSidebar = 'HARGA KESEPAKATAN';
    $descAktifSidebar  = $sudahCheckout
        ? 'Harga kesepakatan ini sudah dilanjutkan ke checkout.'
        : ($isBuyerView ? 'Klik Lanjut ke Checkout untuk menyelesaikan transaksi.' : 'Menunggu pembeli menyelesaikan pembayaran.');
} elseif ($statusKey === 'counter_offer' && $tawaranPenjual !== null) {
    $hargaAktifSidebar = $tawaranPenjual;
    $labelAktifSidebar = 'PENAWARAN BALIK AKTIF';
    $descAktifSidebar  = $isBuyerView
        ? 'Menunggu keputusan kamu untuk menerima, menawar balik, atau menolak.'
        : 'Menunggu keputusan pembeli atas penawaran balik kamu.';
} else {
    $hargaAktifSidebar = (int)($tawaranPembeli ?? 0);
    $labelAktifSidebar = 'PENAWARAN AKTIF';
    $descAktifSidebar  = $statusKey === 'pending'
        ? ($isSellerView ? 'Menunggu keputusan kamu untuk menerima, menawar balik, atau menolak.' : 'Menunggu respons dari penjual atas penawaran ini.')
        : 'Nominal penawaran terakhir pada sesi ini.';
}
$hematAktifSidebar = $hargaAktifSidebar > 0 ? max(0, $hargaAsli - $hargaAktifSidebar) : 0;

$kategoriKode    = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$negoRow['nama_kategori']), 0, 5) ?: 'ITEM');
$idKodeNegosiasi = '#NEG-' . $kategoriKode . '-' . str_pad((string)$negoRow['id'], 4, '0', STR_PAD_LEFT);

// Info pihak lawan untuk kartu sidebar kanan
$counterpartyNama     = $isSellerView ? (string)$negoRow['nama_pembeli'] : (string)$negoRow['nama_penjual'];
$counterpartyInisial  = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $counterpartyNama), 0, 1) ?: 'U');
$counterpartyKota     = ekstrakKota($isSellerView ? ($negoRow['alamat_pembeli'] ?? '') : ($negoRow['alamat_penjual'] ?? ''));
$counterpartyVerified = $isSellerView
    ? ((int)($negoRow['pembeli_verified'] ?? 0) === 1)
    : ((int)($negoRow['penjual_verified'] ?? 0) === 1);

$totalUlasanToko  = (int)($counterpartyStats['total_ulasan_toko'] ?? 0);
$ratingTokoText   = $totalUlasanToko > 0 ? number_format((float)$counterpartyStats['rating_toko'], 1) . ' / 5.0' : 'Belum ada rating';
$ulasanTokoLabel  = $totalUlasanToko > 0 ? $totalUlasanToko . ' Ulasan Toko' : 'Belum ada ulasan';
$totalTransaksi   = (int)($counterpartyStats['total_transaksi'] ?? 0);
$transaksiSelesai = (int)($counterpartyStats['transaksi_selesai'] ?? 0);
$persenSukses     = $totalTransaksi > 0 ? (int)round(($transaksiSelesai / $totalTransaksi) * 100) . '%' : 'Baru';

$tahapan = [
    [
        'label' => "Penawaran\nDikirim",
        'waktu' => $waktuStep1,
        'state' => 'done',
        'icon'  => 'ph-bold ph-check',
    ],
    [
        'label' => 'Proses Negosiasi',
        'waktu' => $waktuStep2,
        'state' => $statusMeta['step2'],
        'icon'  => $statusMeta['step2'] === 'done' ? 'ph-bold ph-check' : 'ph-bold ph-arrows-clockwise',
    ],
    [
        'label' => "Keputusan\nAkhir",
        'waktu' => $waktuStep3,
        'state' => $statusMeta['step3'],
        'icon'  => $statusMeta['step3'] === 'done' ? 'ph-bold ph-check' : 'ph ph-scales',
    ],
];

// Pilihan cepat alasan tolak sesuai peran
$rejectPresets = $isSellerView
    ? [
        'Harga belum sesuai',
        'Masih di bawah harga modal',
        'Sudah ada tawaran lebih tinggi',
        'Harga sudah pas (nett)',
    ]
    : [
        'Harga masih terlalu tinggi',
        'Budget belum masuk',
        'Menemukan produk lain',
        'Berubah pikiran',
    ];

// Catatan terbaru yang relevan untuk ditampilkan di kartu utama
$catatanUtama = '';
$catatanUtamaLabel = '';
if ($statusKey === 'counter_offer' && !empty($catatanPenjual)) {
    $catatanUtama      = $catatanPenjual;
    $catatanUtamaLabel = $isSellerView ? 'Catatan tawar balikmu' : 'Catatan penjual';
} elseif ($statusKey === 'pending' && !empty($catatanPembeli)) {
    $catatanUtama      = $catatanPembeli;
    $catatanUtamaLabel = $isBuyerView ? 'Catatanmu untuk penjual' : 'Catatan pembeli';
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Status Negosiasi | <?= htmlspecialchars((string)$negoRow['nama_produk']) ?> | Loot-E</title>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <link rel="apple-touch-icon" href="assets/logo.png">

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <script src="https://unpkg.com/@phosphor-icons/web"></script>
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
        label[for] {
            cursor: pointer;
        }

        button:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(24, 24, 27, 0.5);
            backdrop-filter: blur(2px);
        }

        dialog[open] {
            animation: looteModalIn 160ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes looteModalIn {
            from {
                opacity: 0;
                transform: translateY(6px) scale(0.985);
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

<body class="bg-[#F4F5F7] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-10 py-8 sm:py-10 space-y-5">
        <?php if ($isAdmin): ?>
            <div class="px-4 py-3 rounded-lg bg-[#272727] text-white flex flex-wrap items-center justify-between gap-3 text-xs">
                <span class="font-semibold flex items-center gap-2">
                    <i class="ph-bold ph-shield-check text-brand-yellow text-base" aria-hidden="true"></i>
                    <span>Mode Inspeksi Admin (Read-Only): Anda memantau sesi negosiasi pengguna.</span>
                </span>
                <a href="admin/transaksi.php?tab=tawaran"
                    class="px-3 py-1.5 rounded-md bg-brand-yellow text-[#272727] font-bold hover:brightness-95 transition">
                    Kembali ke Panel Admin
                </a>
            </div>
        <?php endif; ?>

        <!-- Header & Navigasi Balik -->
        <header class="flex flex-col sm:flex-row sm:items-end justify-between gap-2 pb-1">
            <div>
                <a href="<?= htmlspecialchars($backListUrl) ?>" class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-[#272727] transition mb-1.5">
                    <i class="ph ph-arrow-left text-sm" aria-hidden="true"></i>
                    <span><?= htmlspecialchars($backListLabel) ?></span>
                </a>
                <h1 class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                    Status Negosiasi
                </h1>
                <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                    <?= $isSellerView ? 'Tinjau penawaran harga pembeli dan tentukan keputusan negosiasi.' : 'Pantau perkembangan penawaran harga kamu dengan penjual.' ?>
                </p>
            </div>
            <span class="inline-flex items-center gap-1.5 text-[11px] font-semibold text-gray-600 bg-white border border-gray-200 px-3 py-1.5 rounded self-start sm:self-end">
                <i class="ph <?= $isSellerView ? 'ph-storefront' : 'ph-user' ?> text-xs text-gray-500" aria-hidden="true"></i>
                <span>Mode <?= $isSellerView ? 'Penjual' : 'Pembeli' ?></span>
            </span>
        </header>

        <!-- Kartu Ringkasan Produk -->
        <section class="bg-white border border-gray-200/90 p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="flex items-start sm:items-center gap-4 sm:gap-5 min-w-0">
                <a href="detail_produk.php?id=<?= (int)$negoRow['id_produk'] ?>" class="w-20 h-20 sm:w-[88px] sm:h-[88px] shrink-0 rounded-[4px] bg-[#F3F4F6] border border-gray-200 flex items-center justify-center overflow-hidden hover:border-gray-400 transition">
                    <?php if (!empty($negoRow['foto']) && file_exists((string)$negoRow['foto'])): ?>
                        <img src="<?= htmlspecialchars((string)$negoRow['foto']) ?>" alt="<?= htmlspecialchars((string)$negoRow['nama_produk']) ?>" width="88" height="88" class="w-full h-full object-contain" />
                    <?php else: ?>
                        <i class="ph <?= htmlspecialchars(kategoriIcon((string)$negoRow['nama_kategori'])) ?> text-3xl text-gray-400" aria-hidden="true"></i>
                    <?php endif; ?>
                </a>

                <div class="min-w-0 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses((string)$negoRow['kondisi']), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars((string)$negoRow['kondisi']) ?>
                        </span>
                        <?php if ($qtyNego > 1): ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] bg-gray-100 text-gray-700 text-[10px] font-semibold">
                                <?= $qtyNego ?> Unit
                            </span>
                        <?php endif; ?>
                    </div>

                    <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                        <a href="detail_produk.php?id=<?= (int)$negoRow['id_produk'] ?>" class="hover:underline">
                            <?= htmlspecialchars((string)$negoRow['nama_produk']) ?>
                        </a>
                    </h2>

                    <div class="flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
                        <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                            <i class="ph ph-storefront text-gray-500 text-xs" aria-hidden="true"></i>
                            <?= htmlspecialchars((string)$negoRow['nama_penjual']) ?>
                        </span>
                        <span class="text-gray-300">&bull;</span>
                        <span class="inline-flex items-center gap-1 text-gray-500">
                            <i class="ph ph-map-pin text-gray-400 text-xs" aria-hidden="true"></i>
                            <?= htmlspecialchars(ekstrakKota($negoRow['alamat_penjual'] ?? '')) ?>
                        </span>
                    </div>
                </div>
            </div>

            <div class="sm:text-right shrink-0 border-t sm:border-t-0 border-gray-100 pt-3 sm:pt-0">
                <p class="text-[11px] text-gray-500 font-medium">Harga Asli Produk</p>
                <p class="text-lg sm:text-[22px] font-extrabold text-[#272727] tracking-tight leading-tight mt-0.5 tabular-nums">
                    <?= formatRupiah($hargaAsli) ?>
                </p>
                <p class="text-[10px] text-gray-400 mt-0.5">Belum termasuk ongkir</p>
            </div>
        </section>

        <!-- Konten Utama 2 Kolom -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- Kolom Kiri (8 Kolom): Perkembangan Negosiasi & Riwayat Penawaran -->
            <div class="lg:col-span-8 space-y-5">

                <!-- Kartu 1: Perkembangan Negosiasi -->
                <section class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-6">
                        <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-trend-up text-base text-[#272727]" aria-hidden="true"></i>
                            Perkembangan Negosiasi
                        </h2>
                        <p class="text-[11px] text-gray-500">
                            ID Negosiasi: <span class="font-bold text-[#272727]"><?= htmlspecialchars($idKodeNegosiasi) ?></span>
                        </p>
                    </div>

                    <!-- Stepper 3 Tahap -->
                    <div class="px-2 sm:px-6 pt-1 pb-2">
                        <div class="relative">
                            <div class="grid grid-cols-2 absolute top-[17px] left-[16.666%] right-[16.666%] z-0" aria-hidden="true">
                                <div class="h-[2px] bg-brand-yellow"></div>
                                <div class="h-[2px] <?= $statusMeta['step3'] === 'done' ? 'bg-brand-yellow' : 'bg-gray-200' ?>"></div>
                            </div>

                            <ol class="relative z-10 grid grid-cols-3 gap-2 sm:gap-4 text-center">
                                <?php foreach ($tahapan as $step): ?>
                                    <?php
                                    $boxClass = 'bg-[#F3F4F6] text-gray-400';
                                    $titleClass = 'font-semibold text-gray-500';
                                    if ($step['state'] === 'done') {
                                        $boxClass = 'bg-[#272727] text-brand-yellow';
                                        $titleClass = 'font-bold text-[#272727]';
                                    } elseif ($step['state'] === 'active') {
                                        $boxClass = 'bg-brand-yellow text-[#272727]';
                                        $titleClass = 'font-bold text-[#272727]';
                                    }
                                    ?>
                                    <li class="flex flex-col items-center">
                                        <div class="w-9 h-9 rounded-lg flex items-center justify-center <?= $boxClass ?>">
                                            <i class="<?= htmlspecialchars($step['icon']) ?> text-sm" aria-hidden="true"></i>
                                        </div>
                                        <p class="text-[11px] sm:text-xs <?= $titleClass ?> mt-2.5 leading-snug whitespace-pre-line"><?= htmlspecialchars($step['label']) ?></p>
                                        <p class="text-[10px] text-gray-500 mt-1"><?= htmlspecialchars($step['waktu']) ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </div>
                    </div>

                    <hr class="border-gray-100 my-5" />

                    <!-- Badge Status & Countdown -->
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
                        <span class="<?= $isMyTurn ? 'bg-brand-yellow text-[#272727]' : ($statusKey === 'diterima' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : ($statusKey === 'ditolak' || $statusKey === 'gagal' ? 'bg-gray-100 text-gray-700 border border-gray-200' : 'bg-gray-100 text-[#272727] border border-gray-200')) ?> text-[11px] font-bold px-2.5 py-0.5 rounded-[2px] inline-flex items-center gap-1.5">
                            <?= htmlspecialchars($statusMeta['label']) ?>
                        </span>
                        <?php if ($countdownStr !== ''): ?>
                            <p class="text-[11px] text-gray-500">
                                <?= htmlspecialchars($countdownLabel) ?>
                                <span id="nego-countdown" class="font-bold text-[#272727] tabular-nums"><?= htmlspecialchars($countdownStr) ?></span>
                            </p>
                        <?php endif; ?>
                    </div>

                    <!-- Judul & Deskripsi Status -->
                    <h3 class="text-base sm:text-[17px] font-bold text-[#272727] leading-snug">
                        <?= htmlspecialchars($statusMeta['judul']) ?>
                    </h3>
                    <p class="text-xs text-gray-600 leading-relaxed mt-1">
                        <?= htmlspecialchars($statusMeta['deskripsi']) ?>
                    </p>

                    <!-- Area Harga Penawaran (Opsi B: Clean, hanya menampilkan nominal yang benar-benar ada) -->
                    <?php if ($statusKey === 'diterima'): ?>
                        <?php
                        $hargaDealTampil = (int)($negoRow['harga_deal'] ?? $hargaAktifSidebar);
                        $hematDeal       = max(0, $hargaAsli - $hargaDealTampil);
                        $persenDeal      = $hargaAsli > 0 ? number_format(($hematDeal / $hargaAsli) * 100, 1) . '%' : '0.0%';
                        ?>
                        <!-- Harga Kesepakatan Final (Highlight Tengah) -->
                        <div class="bg-[#F4F5F7] border border-gray-200/80 px-5 py-5 mt-4 text-center">
                            <p class="text-[11px] font-semibold uppercase tracking-wider text-gray-500">
                                Harga Kesepakatan
                            </p>
                            <p class="text-2xl sm:text-[28px] font-extrabold text-[#18181B] tracking-tight leading-tight mt-1.5 tabular-nums">
                                <?= formatRupiah($hargaDealTampil) ?>
                            </p>
                            <p class="text-[11px] text-gray-500 mt-1.5 tabular-nums">
                                Harga asli <span class="line-through text-gray-400"><?= formatRupiah($hargaAsli) ?></span>
                                <span class="mx-1 text-gray-300" aria-hidden="true">&bull;</span>
                                <span class="font-semibold text-emerald-700">Hemat <?= formatRupiah($hematDeal) ?> (<?= htmlspecialchars($persenDeal) ?>)</span>
                            </p>
                        </div>
                    <?php elseif ($tawaranPenjual === null): ?>
                        <!-- Belum ada penawaran balik dari penjual -->
                        <div class="bg-[#F4F5F7] border border-gray-200/70 p-4 sm:p-5 mt-4">
                            <p class="text-[11px] text-gray-600 font-medium">
                                <?= $isSellerView ? 'Penawaran Harga dari Pembeli:' : 'Penawaran Harga Kamu:' ?>
                            </p>
                            <p class="text-lg sm:text-[22px] font-extrabold text-[#272727] leading-tight mt-1 tabular-nums">
                                <?= $tawaranPembeli !== null ? formatRupiah($tawaranPembeli) : '-' ?>
                            </p>
                            <?php if ($tawaranPembeli !== null): ?>
                                <p class="text-[11px] text-gray-500 mt-1 tabular-nums">
                                    Selisih <?= formatRupiah($hematPembeli) ?> (<?= htmlspecialchars($persenPembeli) ?> di bawah harga asli)
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <!-- Sudah ada penawaran balik dari penjual -->
                        <?php $buyerIsActiveOffer = ($statusKey === 'pending') || ($statusKey === 'ditolak' && $ditolakOleh === 'penjual'); ?>
                        <div class="bg-[#F4F5F7] border border-gray-200/70 p-4 sm:p-5 mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                            <div>
                                <p class="text-[11px] <?= $buyerIsActiveOffer ? 'text-[#272727] font-semibold' : 'text-gray-500 font-medium' ?>">
                                    <?= $isSellerView ? 'Penawaran Terakhir Pembeli:' : 'Penawaran Terakhir Kamu:' ?>
                                </p>
                                <p class="<?= $buyerIsActiveOffer ? 'text-lg sm:text-[22px] font-extrabold text-[#272727]' : 'text-sm sm:text-base font-bold text-gray-400 line-through' ?> leading-tight mt-1 tabular-nums">
                                    <?= $tawaranPembeli !== null ? formatRupiah($tawaranPembeli) : '-' ?>
                                </p>
                                <?php if ($tawaranPembeli !== null): ?>
                                    <p class="text-[11px] <?= $buyerIsActiveOffer ? 'text-gray-600' : 'text-gray-400' ?> mt-0.5 tabular-nums">
                                        Hemat <?= formatRupiah($hematPembeli) ?> (<?= htmlspecialchars($persenPembeli) ?>)
                                    </p>
                                <?php endif; ?>
                            </div>
                            <div class="sm:border-l sm:border-gray-200 sm:pl-6">
                                <p class="text-[11px] <?= !$buyerIsActiveOffer ? 'text-[#272727] font-semibold' : 'text-gray-500 font-medium' ?>">
                                    <?= $isSellerView ? 'Penawaran Balik Kamu:' : 'Penawaran Balik Penjual:' ?>
                                </p>
                                <p class="<?= !$buyerIsActiveOffer ? 'text-lg sm:text-[22px] font-extrabold text-[#272727]' : 'text-sm sm:text-base font-bold text-gray-400 line-through' ?> leading-tight mt-1 tabular-nums">
                                    <?= formatRupiah($tawaranPenjual) ?>
                                </p>
                                <p class="text-[11px] <?= !$buyerIsActiveOffer ? 'text-gray-600 font-medium' : 'text-gray-400' ?> mt-0.5 tabular-nums">
                                    Hemat <?= formatRupiah($hematPenjual) ?> (<?= htmlspecialchars($persenPenjual) ?> dari harga asli)
                                </p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Catatan Asli dari Tawaran Aktif (hanya muncul bila ada catatan) -->
                    <?php if ($catatanUtama !== ''): ?>
                        <div class="border-l-2 border-brand-yellow bg-[#FAFAFA] pl-3.5 pr-3 py-2 mt-4">
                            <p class="text-[10.5px] font-semibold text-gray-500"><?= htmlspecialchars($catatanUtamaLabel) ?></p>
                            <p class="text-xs text-gray-700 leading-relaxed mt-0.5">
                                &ldquo;<?= htmlspecialchars($catatanUtama) ?>&rdquo;
                            </p>
                        </div>
                    <?php endif; ?>

                    <!-- Info Alasan Penolakan (jika status ditolak) -->
                    <?php if ($statusKey === 'ditolak'): ?>
                        <div class="mt-4 rounded-[4px] bg-gray-50 border border-gray-200 px-4 py-3 text-xs">
                            <p class="font-bold text-[#272727]">
                                <?= $penolakLabel !== '' ? ('Ditolak oleh ' . htmlspecialchars($penolakLabel)) : 'Penawaran Ditolak' ?>
                            </p>
                            <?php if ($alasanTolak !== ''): ?>
                                <p class="text-gray-600 mt-1 leading-relaxed">
                                    Alasan: &ldquo;<?= htmlspecialchars($alasanTolak) ?>&rdquo;
                                </p>
                            <?php else: ?>
                                <p class="text-gray-500 mt-1">Tidak ada catatan alasan tambahan.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <!-- Tombol Aksi Utama (Turn-Based sesuai POV) -->
                    <div class="flex flex-col sm:flex-row sm:items-center gap-2.5 mt-5">
                        <?php if ($statusKey === 'gagal'): ?>
                            <?php if ($isBuyerView && $statusProduk === 'tersedia' && $stokProduk > 0): ?>
                                <a href="detail_produk.php?id=<?= (int)$negoRow['id_produk'] ?>"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                    Ajukan Penawaran Baru (Sisa Stok: <?= $stokProduk ?>)
                                </a>
                            <?php endif; ?>
                            <a href="<?= htmlspecialchars($backListUrl) ?>"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <?= htmlspecialchars($backListLabel) ?>
                            </a>

                        <?php elseif ($statusKey === 'pending'): ?>
                            <?php if ($isSellerView): ?>
                                <?php if ($canActTurn): ?>
                                    <button type="button" id="btn-seller-terima"
                                        class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph-bold ph-check text-sm" aria-hidden="true"></i>
                                        Terima (<?= formatRupiah((int)$tawaranPembeli) ?>)
                                    </button>
                                    <button type="button" id="btn-open-counter"
                                        class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-arrows-left-right text-sm" aria-hidden="true"></i>
                                        Tawar Balik
                                    </button>
                                    <button type="button" id="btn-open-tolak"
                                        class="bg-white hover:bg-red-50 text-red-700 border border-red-200 text-xs font-bold px-4 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-1.5 transition active:scale-[0.99]">
                                        <i class="ph ph-x-circle text-sm" aria-hidden="true"></i>
                                        Tolak
                                    </button>
                                <?php else: ?>
                                    <span class="bg-gray-100 border border-gray-200 text-gray-600 text-xs font-semibold px-4 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2">
                                        <i class="ph ph-warning-circle text-sm" aria-hidden="true"></i>
                                        Stok tidak mencukupi atau produk sedang tidak tayang
                                    </span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="bg-gray-50 border border-gray-200 text-gray-700 text-xs font-semibold px-4 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2">
                                    <i class="ph ph-clock text-sm text-gray-500" aria-hidden="true"></i>
                                    Menunggu Respons Penjual
                                </span>
                                <?php if ($canBuyerCancel): ?>
                                    <button type="button" id="btn-batalkan-penawaran"
                                        class="bg-white hover:bg-red-50 text-red-700 border border-red-200 text-xs font-bold px-4 min-h-[42px] py-2.5 inline-flex items-center justify-center transition active:scale-[0.99]">
                                        Batalkan Penawaran
                                    </button>
                                <?php endif; ?>
                            <?php endif; ?>

                        <?php elseif ($statusKey === 'counter_offer'): ?>
                            <?php if ($isBuyerView): ?>
                                <?php if ($canActTurn): ?>
                                    <button type="button" id="btn-terima-checkout"
                                        class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                        Terima &amp; Checkout (<?= formatRupiah((int)$tawaranPenjual) ?>)
                                    </button>
                                    <button type="button" id="btn-open-counter"
                                        class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                        Ajukan Harga Baru
                                    </button>
                                    <button type="button" id="btn-open-tolak"
                                        class="bg-white hover:bg-red-50 text-red-700 border border-red-200 text-xs font-bold px-4 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-1.5 transition active:scale-[0.99]">
                                        <i class="ph ph-x-circle text-sm" aria-hidden="true"></i>
                                        Tolak
                                    </button>
                                <?php else: ?>
                                    <span class="bg-gray-100 border border-gray-200 text-gray-600 text-xs font-semibold px-4 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2">
                                        Stok produk saat ini tidak mencukupi
                                    </span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="bg-gray-50 border border-gray-200 text-gray-700 text-xs font-semibold px-4 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2">
                                    <i class="ph ph-clock text-sm text-gray-500" aria-hidden="true"></i>
                                    Menunggu Respons Pembeli
                                </span>
                            <?php endif; ?>

                        <?php elseif ($statusKey === 'diterima'): ?>
                            <?php if ($isBuyerView && !$sudahCheckout): ?>
                                <?php
                                if (empty($_SESSION['csrf_checkout'])) {
                                    $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
                                }
                                ?>
                                <form method="POST" action="checkout.php" class="flex-1">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES, 'UTF-8') ?>" />
                                    <input type="hidden" name="action" value="init_checkout" />
                                    <input type="hidden" name="source" value="nego" />
                                    <input type="hidden" name="nego_id" value="<?= (int)$negoRow['id'] ?>" />
                                    <button type="submit"
                                        class="w-full bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                        Lanjut ke Checkout (<?= formatRupiah((int)($negoRow['harga_deal'] ?? $hargaAktifSidebar)) ?>)
                                    </button>
                                </form>
                            <?php elseif ($sudahCheckout): ?>
                                <a href="<?= $isSellerView ? 'dashboard_seller.php' : 'pesanan.php' ?>"
                                    class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-receipt text-sm" aria-hidden="true"></i>
                                    <?= $isSellerView ? 'Lihat Pesanan Toko' : 'Lihat Pesanan Saya' ?>
                                </a>
                            <?php else: ?>
                                <span class="bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold px-4 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2">
                                    <i class="ph ph-check-circle text-sm" aria-hidden="true"></i>
                                    Disetujui pada <?= formatRupiah((int)($negoRow['harga_deal'] ?? $hargaAktifSidebar)) ?>, menunggu pembeli checkout
                                </span>
                            <?php endif; ?>

                        <?php elseif (in_array($statusKey, ['ditolak', 'expired'], true)): ?>
                            <?php if ($isBuyerView): ?>
                                <?php if ($statusKey === 'ditolak' && $cooldownDetik > 0): ?>
                                    <button type="button" id="btn-nego-cooldown" disabled
                                        data-reoffer-url="detail_produk.php?id=<?= (int)$negoRow['id_produk'] ?>"
                                        class="bg-gray-200 text-[#52525B] text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 opacity-80">
                                        <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                        <span>Tunggu Masa Jeda (<span id="nego-cooldown-btn-timer" class="tabular-nums"><?= htmlspecialchars(substr($countdownStr, 3)) ?></span>)</span>
                                    </button>
                                <?php elseif ($produkAvailable): ?>
                                    <a href="detail_produk.php?id=<?= (int)$negoRow['id_produk'] ?>"
                                        class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                        <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                        Ajukan Penawaran Baru
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>
                            <a href="<?= htmlspecialchars($backListUrl) ?>"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 min-h-[42px] py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <?= htmlspecialchars($backListLabel) ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Kartu 2: Riwayat Penawaran (Real DB) -->
                <section class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-clock-counter-clockwise text-base text-[#272727]" aria-hidden="true"></i>
                            Riwayat Penawaran
                        </h2>
                        <span class="text-[11px] text-gray-500"><?= count($riwayatTampil) ?> aktivitas tercatat</span>
                    </div>

                    <?php if (empty($riwayatTampil)): ?>
                        <div class="bg-[#F4F5F7] border border-gray-200/70 p-6 text-center text-xs text-gray-500">
                            Belum ada riwayat penawaran tercatat pada sesi ini.
                        </div>
                    <?php else: ?>
                        <div class="space-y-3">
                            <?php foreach ($riwayatTampil as $item): ?>
                                <article class="bg-[#F4F5F7] border border-gray-200/70 p-4">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <p class="text-xs font-bold text-[#272727] inline-flex items-center gap-2">
                                            <i class="ph <?= $item['aktor'] === 'penjual' ? 'ph-storefront' : 'ph-user' ?> text-sm text-[#272727]" aria-hidden="true"></i>
                                            <?= htmlspecialchars($item['judul']) ?>
                                        </p>
                                        <?php if ($item['is_badge']): ?>
                                            <span class="bg-brand-yellow text-[#272727] text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                                <?= htmlspecialchars($item['status']) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-[11px] text-gray-500 font-medium">
                                                <?= htmlspecialchars($item['status']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="flex flex-wrap items-baseline justify-between gap-2 mt-2">
                                        <p class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums">
                                            <?= formatRupiah((int)$item['nominal']) ?>
                                        </p>
                                        <time class="text-[11px] text-gray-500">
                                            <?= htmlspecialchars($item['waktu']) ?>
                                        </time>
                                    </div>

                                    <?php if ($item['catatan'] !== ''): ?>
                                        <div class="bg-white border border-gray-200/80 px-3 py-2 mt-2.5 text-xs text-gray-700 leading-relaxed">
                                            &ldquo;<?= htmlspecialchars($item['catatan']) ?>&rdquo;
                                        </div>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

            </div>

            <!-- Kolom Kanan (4 Kolom): Ringkasan, Info Pihak Lawan, Bantuan, Proteksi -->
            <aside class="lg:col-span-4 space-y-4">

                <!-- Kartu 1: Ringkasan Negosiasi -->
                <section class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 class="text-sm font-bold text-[#272727]">Ringkasan Negosiasi</h2>
                        <i class="ph ph-receipt text-gray-400 text-base" aria-hidden="true"></i>
                    </div>

                    <dl class="divide-y divide-gray-100 text-xs">
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Harga Asli Produk</dt>
                            <dd class="font-bold text-[#272727] tabular-nums"><?= formatRupiah($hargaAsli) ?></dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500"><?= $isSellerView ? 'Penawaran Pembeli' : 'Penawaran Kamu' ?></dt>
                            <dd class="font-bold text-[#272727] tabular-nums"><?= $tawaranPembeli !== null ? formatRupiah($tawaranPembeli) : '-' ?></dd>
                        </div>
                        <?php if ($tawaranPenjual !== null): ?>
                            <div class="flex items-center justify-between gap-2 py-2.5">
                                <dt class="text-gray-500"><?= $isSellerView ? 'Tawaran Balik Kamu' : 'Penawaran Penjual' ?></dt>
                                <dd class="font-bold text-[#272727] tabular-nums"><?= formatRupiah($tawaranPenjual) ?></dd>
                            </div>
                        <?php endif; ?>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Status</dt>
                            <dd>
                                <span class="<?= $isMyTurn ? 'bg-brand-yellow text-[#272727]' : 'bg-gray-100 text-[#272727]' ?> text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                    <?= htmlspecialchars($statusMeta['badge']) ?>
                                </span>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Metode Transaksi</dt>
                            <dd class="font-bold text-[#272727] inline-flex items-center gap-1">
                                <i class="ph ph-lock-simple text-xs text-[#272727]" aria-hidden="true"></i>
                                Rekber Loot-E Escrow
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Tanggal Mulai</dt>
                            <dd class="font-medium text-gray-600"><?= htmlspecialchars($tanggalMulai) ?></dd>
                        </div>
                    </dl>

                    <!-- Kotak Harga Penawaran Aktif -->
                    <div class="bg-[#F4F5F7] p-3.5 mt-1">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-gray-500">
                            <?= htmlspecialchars($labelAktifSidebar) ?>
                        </p>
                        <div class="flex items-baseline justify-between gap-2 mt-1">
                            <p class="text-base sm:text-lg font-extrabold text-[#272727] tabular-nums">
                                <?= $hargaAktifSidebar > 0 ? formatRupiah($hargaAktifSidebar) : '-' ?>
                            </p>
                            <?php if ($hematAktifSidebar > 0): ?>
                                <span class="text-[11px] font-bold text-[#272727] tabular-nums">
                                    Hemat <?= formatRupiah($hematAktifSidebar) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <p class="text-[11px] text-gray-600 leading-relaxed mt-1.5">
                            <?= htmlspecialchars($descAktifSidebar) ?>
                        </p>
                    </div>
                </section>

                <!-- Kartu 2: Informasi Pihak Lawan (Penjual untuk Buyer, Pembeli untuk Seller) -->
                <section class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 class="text-sm font-bold text-[#272727]"><?= $isSellerView ? 'Informasi Pembeli' : 'Informasi Penjual' ?></h2>
                        <i class="ph <?= $isSellerView ? 'ph-user' : 'ph-storefront' ?> text-gray-400 text-base" aria-hidden="true"></i>
                    </div>

                    <div class="flex items-center gap-3 mt-4">
                        <div class="w-10 h-10 rounded-full bg-[#272727] text-white flex items-center justify-center font-bold text-sm shrink-0">
                            <?= htmlspecialchars($counterpartyInisial) ?>
                        </div>
                        <div class="min-w-0">
                            <p class="text-sm font-bold text-[#272727] inline-flex items-center gap-1.5">
                                <span class="truncate"><?= htmlspecialchars($counterpartyNama) ?></span>
                                <?php if ($counterpartyVerified): ?>
                                    <i class="ph-fill ph-seal-check text-brand-yellow text-sm shrink-0" title="Akun Terverifikasi" aria-hidden="true"></i>
                                <?php endif; ?>
                            </p>
                            <p class="text-[11px] text-gray-500 mt-0.5">
                                <?= htmlspecialchars($counterpartyKota) ?> &bull; <?= $counterpartyVerified ? 'Terverifikasi' : 'Pengguna Loot-E' ?>
                            </p>
                        </div>
                    </div>

                    <?php if ($isSellerView): ?>
                        <div class="grid grid-cols-2 gap-2.5 mt-4">
                            <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                                <p class="text-xs sm:text-[13px] font-extrabold text-[#272727] tabular-nums"><?= $transaksiSelesai ?></p>
                                <p class="text-[10px] text-gray-500 mt-0.5">Pesanan Selesai</p>
                            </div>
                            <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                                <p class="text-xs sm:text-[13px] font-extrabold text-[#272727] tabular-nums"><?= $totalTransaksi ?></p>
                                <p class="text-[10px] text-gray-500 mt-0.5">Total Transaksi</p>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="grid grid-cols-2 gap-2.5 mt-4">
                            <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                                <p class="text-xs sm:text-[13px] font-extrabold text-[#272727] inline-flex items-center justify-center gap-1">
                                    <i class="ph-fill ph-star text-brand-yellow text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($ratingTokoText) ?>
                                </p>
                                <p class="text-[10px] text-gray-500 mt-0.5"><?= htmlspecialchars($ulasanTokoLabel) ?></p>
                            </div>
                            <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                                <p class="text-xs sm:text-[13px] font-extrabold text-[#272727]">
                                    <?= htmlspecialchars($persenSukses) ?>
                                </p>
                                <p class="text-[10px] text-gray-500 mt-0.5">Transaksi Sukses</p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <ul class="space-y-2.5 mt-4 pt-4 border-t border-gray-100 text-[11px] text-gray-600 leading-relaxed">
                        <li class="flex items-start gap-2">
                            <i class="ph ph-lock-key text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span>
                                <strong class="text-[#272727] font-semibold">Loot-E Guard:</strong>
                                Dana pembayaran ditahan aman di Rekber sampai barang diterima dan dikonfirmasi pembeli.
                            </span>
                        </li>
                    </ul>
                </section>

                <!-- Kartu 3: Bantuan -->
                <section class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-start gap-3">
                        <i class="ph ph-question text-gray-500 text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <h2 class="text-xs font-bold text-[#272727]">Butuh Bantuan Negosiasi?</h2>
                            <p class="text-[11px] text-gray-500 leading-relaxed mt-1">
                                Punya pertanyaan seputar kesepakatan harga atau perlindungan Rekber? Cek halaman bantuan Loot-E.
                            </p>
                            <a href="help.php" class="inline-flex items-center gap-1 text-[11px] font-bold text-[#272727] hover:underline transition mt-2.5">
                                Hubungi Bantuan Loot-E
                            </a>
                        </div>
                    </div>
                </section>

            </aside>
        </div>

    </main>

    <?php if ($canActTurn): ?>
        <!-- Modal 1: Counter-Offer Dinamis (Buyer maupun Seller, tanpa Wheel Picker) -->
        <dialog
            id="modal-counter-nego"
            aria-labelledby="modal-counter-title"
            class="p-0 bg-transparent max-w-[440px] w-[calc(100%-2rem)] m-auto overflow-visible">
            <div class="bg-white text-[#272727] rounded-lg border border-gray-200 shadow-lg p-5 space-y-3.5 text-left max-h-[90vh] overflow-y-auto">
                <div class="flex items-start justify-between gap-3 border-b border-gray-100 pb-2.5">
                    <div class="min-w-0">
                        <h3 id="modal-counter-title" class="text-[15px] font-bold text-[#18181B] tracking-tight leading-snug">
                            <?= $isSellerView ? 'Ajukan Tawar Balik' : 'Ajukan Harga Baru' ?>
                        </h3>
                        <p class="text-xs text-gray-500 mt-0.5 truncate">
                            <?= htmlspecialchars((string)$negoRow['nama_produk']) ?>
                        </p>
                    </div>
                    <button
                        type="button"
                        data-close-dialog="modal-counter-nego"
                        class="w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-400 hover:text-[#272727] hover:bg-gray-100 rounded-md transition shrink-0"
                        aria-label="Tutup dialog">
                        <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                    </button>
                </div>

                <!-- Koridor Harga Aktif -->
                <div class="grid grid-cols-2 gap-3 bg-[#FAFAFA] border border-gray-200/80 rounded-md p-3">
                    <div>
                        <span class="block text-[11px] text-gray-500">
                            <?= $isSellerView ? 'Penawaran Pembeli' : 'Tawaran Terakhirmu' ?>
                        </span>
                        <span class="block text-sm font-bold text-[#18181B] tabular-nums mt-0.5">
                            <?= formatRupiah((int)$tawaranPembeli) ?>
                        </span>
                    </div>
                    <div class="border-l border-gray-200 pl-3">
                        <span class="block text-[11px] text-gray-500">
                            <?= $isSellerView ? ($tawaranPenjual !== null ? 'Tawar Balik Sebelumnya' : 'Harga Asli') : 'Tawaran Balik Penjual' ?>
                        </span>
                        <span class="block text-sm font-bold text-[#18181B] tabular-nums mt-0.5">
                            <?= formatRupiah((int)($tawaranPenjual ?? $hargaAsli)) ?>
                        </span>
                    </div>
                </div>

                <?php if (!$activeCounterRules['can_counter']): ?>
                    <div class="rounded-md bg-gray-50 border border-gray-200 px-3 py-2.5 text-xs text-gray-700 leading-relaxed">
                        Selisih tawaran sudah sangat dekat. Silakan langsung terima penawaran yang ada atau tolak sesi ini.
                    </div>
                <?php else: ?>
                    <!-- Input Angka Dinamis -->
                    <div class="space-y-2">
                        <label for="input-counter-nominal" class="block text-xs font-semibold text-[#272727]">
                            <?= $isSellerView ? 'Nominal Tawar Balik' : 'Nominal Tawaran Baru' ?>
                        </label>
                        <div class="relative">
                            <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm font-bold text-gray-500">Rp</span>
                            <input
                                type="text"
                                inputmode="numeric"
                                autocomplete="off"
                                id="input-counter-nominal"
                                value="<?= number_format((int)$activeCounterRules['suggested'], 0, ',', '.') ?>"
                                placeholder="<?= number_format((int)$activeCounterRules['suggested'], 0, ',', '.') ?>"
                                class="w-full bg-white border border-gray-300 rounded-md pl-10 pr-3.5 py-2.5 text-base font-extrabold text-[#18181B] tabular-nums placeholder-gray-400 focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition" />
                        </div>
                        <p class="text-[11px] text-gray-500 tabular-nums leading-relaxed">
                            Rentang valid: <strong class="text-gray-700"><?= formatRupiah((int)$activeCounterRules['min_allowed']) ?></strong> s/d <strong class="text-gray-700"><?= formatRupiah((int)$activeCounterRules['max_allowed']) ?></strong> (kelipatan Rp 1.000).
                        </p>

                        <div id="counter-error-wrap" class="hidden rounded-md bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-800 space-y-1.5" role="alert">
                            <p id="counter-error-msg" class="font-medium leading-snug"></p>
                            <button
                                type="button"
                                id="btn-counter-round"
                                class="hidden inline-flex items-center gap-1 px-2.5 py-1 rounded bg-white border border-rose-300 text-rose-800 hover:bg-rose-100 text-[11px] font-bold transition">
                                Bulatkan ke Rp 0
                            </button>
                        </div>

                        <div class="flex items-center justify-between gap-2 pt-0.5">
                            <span class="text-[11px] text-gray-500 shrink-0">Isi cepat</span>
                            <div class="flex flex-wrap justify-end gap-1.5">
                                <button type="button" data-counter-preset="mid"
                                    class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition tabular-nums">
                                    Titik Tengah
                                </button>
                                <?php if ($isSellerView): ?>
                                    <button type="button" data-counter-bump="-10000"
                                        class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition tabular-nums">
                                        -10rb
                                    </button>
                                    <button type="button" data-counter-bump="-25000"
                                        class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition tabular-nums">
                                        -25rb
                                    </button>
                                <?php else: ?>
                                    <button type="button" data-counter-bump="10000"
                                        class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition tabular-nums">
                                        +10rb
                                    </button>
                                    <button type="button" data-counter-bump="25000"
                                        class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition tabular-nums">
                                        +25rb
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Catatan Opsional -->
                    <div>
                        <label for="input-counter-catatan" class="block text-xs font-semibold text-[#272727] mb-1">
                            Catatan untuk <?= $isSellerView ? 'Pembeli' : 'Penjual' ?> <span class="font-normal text-gray-400">(Opsional)</span>
                        </label>
                        <textarea
                            id="input-counter-catatan"
                            rows="2"
                            maxlength="255"
                            placeholder="<?= $isSellerView ? 'Contoh: Naik sedikit ke harga ini ya, barang mulus siap kirim hari ini.' : 'Contoh: Budget mentok di harga ini, siap langsung checkout.' ?>"
                            class="w-full bg-white border border-gray-200 rounded-md px-3 py-2 text-xs text-[#272727] placeholder-gray-400 focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition resize-none"></textarea>
                    </div>
                <?php endif; ?>

                <div class="pt-2.5 border-t border-gray-100 flex items-center justify-end gap-2">
                    <button
                        type="button"
                        data-close-dialog="modal-counter-nego"
                        class="min-h-[40px] px-4 py-2 border border-gray-300 rounded-md text-xs font-semibold text-[#272727] bg-white hover:bg-gray-50 transition">
                        Batal
                    </button>
                    <button
                        type="button"
                        id="submit-counter-nego"
                        <?= $activeCounterRules['can_counter'] ? '' : 'disabled' ?>
                        class="min-h-[40px] px-4 py-2 bg-brand-yellow rounded-md text-[#272727] text-xs font-bold hover:brightness-95 active:scale-[0.98] disabled:opacity-45 transition">
                        <?= $isSellerView ? 'Kirim Tawar Balik' : 'Kirim Tawaran Baru' ?>
                    </button>
                </div>
            </div>
        </dialog>

        <!-- Modal 2: Tolak Penawaran (Pilihan Cepat Checklist + Ketik Sendiri) -->
        <dialog
            id="modal-tolak-nego"
            aria-labelledby="modal-tolak-title"
            class="p-0 bg-transparent max-w-[440px] w-[calc(100%-2rem)] m-auto overflow-visible">
            <div class="bg-white text-[#272727] rounded-lg border border-gray-200 shadow-lg p-5 space-y-3.5 text-left max-h-[90vh] overflow-y-auto">
                <div class="flex items-start justify-between gap-3 border-b border-gray-100 pb-2.5">
                    <div class="min-w-0">
                        <h3 id="modal-tolak-title" class="text-[15px] font-bold text-[#18181B] tracking-tight leading-snug">
                            <?= $isSellerView ? 'Tolak Penawaran Pembeli' : 'Tolak Penawaran Penjual' ?>
                        </h3>
                        <p class="text-xs text-gray-500 mt-0.5">
                            Pilih atau tulis alasan penolakan (opsional).
                        </p>
                    </div>
                    <button
                        type="button"
                        data-close-dialog="modal-tolak-nego"
                        class="w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-400 hover:text-[#272727] hover:bg-gray-100 rounded-md transition shrink-0"
                        aria-label="Tutup dialog">
                        <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                    </button>
                </div>

                <!-- Pilihan Cepat Alasan (Checklist) -->
                <div class="space-y-2">
                    <span class="block text-xs font-semibold text-[#272727]">Pilihan cepat</span>
                    <div class="space-y-1.5">
                        <?php foreach ($rejectPresets as $idxPreset => $presetText): ?>
                            <label class="flex items-center gap-2.5 px-3 py-2 rounded-md border border-gray-200 hover:border-gray-300 bg-white has-[:checked]:bg-gray-50 has-[:checked]:border-[#272727] text-xs text-[#272727] transition cursor-pointer">
                                <input type="checkbox" name="reject_preset[]" value="<?= htmlspecialchars($presetText, ENT_QUOTES, 'UTF-8') ?>"
                                    class="reject-preset-cb w-4 h-4 rounded border-gray-300 accent-[#272727] shrink-0" />
                                <span><?= htmlspecialchars($presetText) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Ketik Alasan Sendiri -->
                <div>
                    <label for="input-alasan-tolak" class="block text-xs font-semibold text-[#272727] mb-1">
                        Alasan tambahan <span class="font-normal text-gray-400">(Opsional)</span>
                    </label>
                    <textarea
                        id="input-alasan-tolak"
                        rows="2"
                        maxlength="200"
                        placeholder="Tulis alasan lain jika diperlukan..."
                        class="w-full bg-white border border-gray-200 rounded-md px-3 py-2 text-xs text-[#272727] placeholder-gray-400 focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition resize-none"></textarea>
                </div>

                <?php if ($isBuyerView): ?>
                    <p class="text-[11px] text-gray-500 leading-relaxed">
                        Menolak penawaran akan menutup sesi ini, menghitung kuota harian, dan memberlakukan masa jeda 30 menit sebelum menawar ulang.
                    </p>
                <?php endif; ?>

                <div class="pt-2.5 border-t border-gray-100 flex items-center justify-end gap-2">
                    <button
                        type="button"
                        data-close-dialog="modal-tolak-nego"
                        class="min-h-[40px] px-4 py-2 border border-gray-300 rounded-md text-xs font-semibold text-[#272727] bg-white hover:bg-gray-50 transition">
                        Batal
                    </button>
                    <button
                        type="button"
                        id="submit-tolak-nego"
                        class="min-h-[40px] px-4 py-2 bg-[#DC2626] hover:bg-[#B91C1C] rounded-md text-white text-xs font-bold active:scale-[0.98] transition">
                        Ya, Tolak Penawaran
                    </button>
                </div>
            </div>
        </dialog>
    <?php endif; ?>

    <!-- Modal 3: Konfirmasi Ringkas (Batalkan Penawaran / Terima Seller) -->
    <dialog id="modal-konfirmasi-aksi" aria-labelledby="modal-konfirmasi-title" class="p-0 bg-transparent max-w-sm w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white rounded-lg border border-gray-200 shadow-lg p-5 space-y-4 text-left">
            <div class="flex items-center justify-between border-b border-gray-100 pb-2.5">
                <h3 id="modal-konfirmasi-title" class="text-[15px] font-bold text-[#18181B]">Konfirmasi Aksi</h3>
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="w-8 h-8 -mr-1.5 flex items-center justify-center text-gray-400 hover:text-[#272727] rounded-md" aria-label="Tutup dialog">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>
            <p id="modal-konfirmasi-desc" class="text-xs text-gray-600 leading-relaxed"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="px-4 py-2 min-h-[40px] border border-gray-300 rounded-md text-xs font-semibold text-[#272727] hover:bg-gray-50 transition">
                    Batal
                </button>
                <button type="button" id="btn-konfirmasi-ya" class="px-4 py-2 min-h-[40px] bg-brand-yellow rounded-md text-[#272727] text-xs font-bold hover:brightness-95 transition">
                    Ya, Lanjutkan
                </button>
            </div>
        </div>
    </dialog>

    <!-- Notifikasi Toast -->
    <div id="toast-msg" class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm" role="status" aria-live="polite">
        <span id="toast-text">Status diperbarui</span>
    </div>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const negoId = <?= (int)$negoRow['id'] ?>;
            const csrfToken = <?= json_encode($csrfNego, JSON_UNESCAPED_UNICODE) ?>;
            const isSellerView = <?= $isSellerView ? 'true' : 'false' ?>;
            const initialFlash = <?= json_encode($negoFlash, JSON_UNESCAPED_UNICODE) ?>;

            // Countdown Timer
            const countdownEl = document.getElementById('nego-countdown');
            const cooldownBtn = document.getElementById('btn-nego-cooldown');
            const cooldownBtnTimer = document.getElementById('nego-cooldown-btn-timer');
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
                            if (cooldownBtnTimer) cooldownBtnTimer.textContent = m + ':' + s;
                            if (remaining === 0 && cooldownBtn) {
                                const link = document.createElement('a');
                                link.href = cooldownBtn.getAttribute('data-reoffer-url') || 'nego_buyer.php';
                                link.className = 'bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 min-h-[42px] py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]';
                                link.innerHTML = '<i class="ph ph-tag text-sm" aria-hidden="true"></i> Ajukan Penawaran Baru';
                                cooldownBtn.replaceWith(link);
                            }
                        }, 1000);
                    }
                }
            }

            // Toast helper
            const toast = document.getElementById('toast-msg');
            const toastText = document.getElementById('toast-text');
            let toastTimer = null;

            function showToast(message, type) {
                if (!toast || !toastText || !message) return;
                toastText.textContent = message;
                toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500');
                toast.classList.add(type === 'error' ? 'border-red-500' : 'border-brand-yellow');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 4000);
            }

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }

            function submitNegoAction(action, extraFields) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'status_negosiasi.php?id=' + negoId;
                form.className = 'hidden';

                const fields = Object.assign({
                    csrf_token: csrfToken,
                    action: action,
                    nego_id: String(negoId)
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

            // Close dialog handlers (buttons + backdrop click)
            document.querySelectorAll('[data-close-dialog]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const dlg = document.getElementById(this.getAttribute('data-close-dialog') || '');
                    if (dlg && dlg.open) dlg.close();
                });
            });

            ['modal-counter-nego', 'modal-tolak-nego', 'modal-konfirmasi-aksi'].forEach(function(id) {
                const dlg = document.getElementById(id);
                if (!dlg) return;
                dlg.addEventListener('click', function(e) {
                    if (e.target === dlg) dlg.close();
                });
            });

            // --- Modal Counter Dinamis ---
            const modalCounter = document.getElementById('modal-counter-nego');
            const btnOpenCounter = document.getElementById('btn-open-counter');
            const inputNominal = document.getElementById('input-counter-nominal');
            const inputCatatan = document.getElementById('input-counter-catatan');
            const submitCounterBtn = document.getElementById('submit-counter-nego');
            const errWrap = document.getElementById('counter-error-wrap');
            const errMsg = document.getElementById('counter-error-msg');
            const btnRound = document.getElementById('btn-counter-round');

            const counterCfg = <?= json_encode([
                'step'            => (int)$activeCounterRules['step'],
                'minAllowed'      => (int)$activeCounterRules['min_allowed'],
                'maxAllowed'      => (int)$activeCounterRules['max_allowed'],
                'lastBuyerOffer'  => (int)$activeCounterRules['last_buyer_offer'],
                'lastSellerOffer' => (int)$activeCounterRules['last_seller_offer'],
                'suggested'       => (int)$activeCounterRules['suggested'],
                'canCounter'      => (bool)$activeCounterRules['can_counter'],
            ], JSON_UNESCAPED_UNICODE) ?>;

            function formatAngka(num) {
                return Math.max(0, Math.round(num)).toLocaleString('id-ID');
            }

            function parseNominal(str) {
                const digits = String(str || '').replace(/[^0-9]/g, '');
                return digits ? parseInt(digits, 10) : 0;
            }

            function validateCounter(showErrors) {
                if (!inputNominal || !counterCfg.canCounter) return { valid: false, nominal: 0 };
                const nominal = parseNominal(inputNominal.value);
                let err = '';
                let roundTarget = 0;

                if (!nominal) {
                    err = 'Masukkan nominal penawaran.';
                } else if (nominal % counterCfg.step !== 0) {
                    roundTarget = Math.min(
                        counterCfg.maxAllowed,
                        Math.max(counterCfg.minAllowed, Math.round(nominal / counterCfg.step) * counterCfg.step)
                    );
                    err = 'Nominal tidak boleh mengandung angka perak (wajib kelipatan Rp 1.000).';
                } else if (nominal < counterCfg.minAllowed) {
                    err = 'Nominal minimal Rp ' + formatAngka(counterCfg.minAllowed) + '.';
                } else if (nominal > counterCfg.maxAllowed) {
                    err = 'Nominal maksimal Rp ' + formatAngka(counterCfg.maxAllowed) + '.';
                }

                if (errWrap && errMsg) {
                    if (showErrors && err) {
                        errMsg.textContent = err;
                        errWrap.classList.remove('hidden');
                        if (btnRound) {
                            if (roundTarget > 0) {
                                btnRound.textContent = 'Bulatkan ke Rp ' + formatAngka(roundTarget);
                                btnRound.dataset.target = String(roundTarget);
                                btnRound.classList.remove('hidden');
                            } else {
                                btnRound.classList.add('hidden');
                            }
                        }
                    } else {
                        errWrap.classList.add('hidden');
                        if (btnRound) btnRound.classList.add('hidden');
                    }
                }
                return { valid: !err, nominal: nominal };
            }

            if (btnOpenCounter && modalCounter) {
                btnOpenCounter.addEventListener('click', function() {
                    if (inputNominal && counterCfg.canCounter) {
                        inputNominal.value = formatAngka(counterCfg.suggested);
                        validateCounter(false);
                    }
                    if (inputCatatan) inputCatatan.value = '';
                    modalCounter.showModal();
                    if (inputNominal && counterCfg.canCounter) {
                        inputNominal.focus();
                        inputNominal.select();
                    }
                });
            }

            if (inputNominal) {
                inputNominal.addEventListener('keydown', function(e) {
                    if (this.selectionStart !== this.selectionEnd) return;
                    const pos = this.selectionStart || 0;
                    if (e.key === 'Backspace' && pos > 0 && this.value[pos - 1] === '.') {
                        this.setSelectionRange(pos - 1, pos - 1);
                    } else if (e.key === 'Delete' && pos < this.value.length && this.value[pos] === '.') {
                        this.setSelectionRange(pos + 1, pos + 1);
                    }
                });

                inputNominal.addEventListener('input', function() {
                    const raw = this.value;
                    const selStart = this.selectionStart ?? raw.length;
                    const digitsBefore = raw.slice(0, selStart).replace(/[^0-9]/g, '').length;
                    const num = parseNominal(raw);
                    const formatted = num > 0 ? formatAngka(num) : '';
                    this.value = formatted;

                    let nextPos = 0;
                    let seen = 0;
                    while (nextPos < formatted.length && seen < digitsBefore) {
                        if (formatted[nextPos] >= '0' && formatted[nextPos] <= '9') seen++;
                        nextPos++;
                    }
                    this.setSelectionRange(nextPos, nextPos);
                    validateCounter(true);
                });
            }

            if (btnRound) {
                btnRound.addEventListener('click', function() {
                    const target = parseInt(this.dataset.target || '0', 10);
                    if (target > 0 && inputNominal) {
                        inputNominal.value = formatAngka(target);
                        validateCounter(true);
                    }
                });
            }

            document.querySelectorAll('[data-counter-preset="mid"]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    if (!inputNominal || !counterCfg.canCounter) return;
                    inputNominal.value = formatAngka(counterCfg.suggested);
                    validateCounter(true);
                });
            });

            document.querySelectorAll('[data-counter-bump]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    if (!inputNominal || !counterCfg.canCounter) return;
                    const bump = parseInt(this.getAttribute('data-counter-bump') || '0', 10);
                    const fallbackBase = isSellerView ? counterCfg.maxAllowed : counterCfg.lastBuyerOffer;
                    const base = parseNominal(inputNominal.value) || fallbackBase;
                    const snapped = Math.round((base + bump) / counterCfg.step) * counterCfg.step;
                    const clamped = Math.min(counterCfg.maxAllowed, Math.max(counterCfg.minAllowed, snapped));
                    inputNominal.value = formatAngka(clamped);
                    validateCounter(true);
                });
            });

            if (submitCounterBtn && modalCounter) {
                submitCounterBtn.addEventListener('click', function() {
                    const check = validateCounter(true);
                    if (!check.valid) {
                        if (inputNominal) inputNominal.focus();
                        return;
                    }
                    submitCounterBtn.disabled = true;
                    modalCounter.close();
                    const actionName = isSellerView ? 'tawar_balik_seller' : 'ajukan_harga_baru';
                    submitNegoAction(actionName, {
                        nominal: String(check.nominal),
                        catatan: inputCatatan ? inputCatatan.value.trim().slice(0, 255) : ''
                    });
                });
            }

            // --- Modal Tolak Penawaran (2 arah dengan Checklist + Alasan Ketik) ---
            const modalTolak = document.getElementById('modal-tolak-nego');
            const btnOpenTolak = document.getElementById('btn-open-tolak');
            const submitTolakBtn = document.getElementById('submit-tolak-nego');
            const inputAlasanTolak = document.getElementById('input-alasan-tolak');

            if (btnOpenTolak && modalTolak) {
                btnOpenTolak.addEventListener('click', function() {
                    modalTolak.querySelectorAll('.reject-preset-cb').forEach(function(cb) {
                        cb.checked = false;
                    });
                    if (inputAlasanTolak) inputAlasanTolak.value = '';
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
                    const actionName = isSellerView ? 'tolak_nego_seller' : 'tolak_penawaran';
                    submitNegoAction(actionName, { alasan_tolak: combinedReason });
                });
            }

            // --- Modal Konfirmasi Ringkas (Batalkan Buyer / Terima Seller) ---
            const modalKonfirmasi = document.getElementById('modal-konfirmasi-aksi');
            const konfTitle = document.getElementById('modal-konfirmasi-title');
            const konfDesc = document.getElementById('modal-konfirmasi-desc');
            const btnKonfYa = document.getElementById('btn-konfirmasi-ya');
            const btnBatalkan = document.getElementById('btn-batalkan-penawaran');
            const btnSellerTerima = document.getElementById('btn-seller-terima');
            const btnBuyerTerima = document.getElementById('btn-terima-checkout');
            let pendingAction = null;

            if (btnBatalkan && modalKonfirmasi) {
                btnBatalkan.addEventListener('click', function() {
                    pendingAction = 'batalkan_penawaran';
                    if (konfTitle) konfTitle.textContent = 'Batalkan Penawaran';
                    if (konfDesc) konfDesc.textContent = 'Yakin ingin membatalkan penawaran ini? Karena penjual belum merespons, pembatalan tidak mengurangi kuota harian dan tanpa masa jeda.';
                    if (btnKonfYa) {
                        btnKonfYa.textContent = 'Ya, Batalkan';
                        btnKonfYa.className = 'px-4 py-2 min-h-[40px] bg-[#DC2626] hover:bg-[#B91C1C] rounded-md text-white text-xs font-bold transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnSellerTerima && modalKonfirmasi) {
                btnSellerTerima.addEventListener('click', function() {
                    pendingAction = 'terima_nego_seller';
                    if (konfTitle) konfTitle.textContent = 'Terima Penawaran Pembeli';
                    if (konfDesc) konfDesc.textContent = 'Setujui penawaran <?= formatRupiah((int)($tawaranPembeli ?? 0)) ?> dari <?= htmlspecialchars((string)$negoRow['nama_pembeli'], ENT_QUOTES, 'UTF-8') ?>? Setelah disetujui, pembeli dapat langsung melanjutkan ke checkout.';
                    if (btnKonfYa) {
                        btnKonfYa.textContent = 'Ya, Terima Penawaran';
                        btnKonfYa.className = 'px-4 py-2 min-h-[40px] bg-brand-yellow hover:brightness-95 rounded-md text-[#272727] text-xs font-bold transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnKonfYa && modalKonfirmasi) {
                btnKonfYa.addEventListener('click', function() {
                    if (!pendingAction) return;
                    btnKonfYa.disabled = true;
                    modalKonfirmasi.close();
                    submitNegoAction(pendingAction);
                });
            }

            if (btnBuyerTerima) {
                btnBuyerTerima.addEventListener('click', function() {
                    btnBuyerTerima.disabled = true;
                    submitNegoAction('terima_tawaran');
                });
            }
        })();
    </script>
</body>

</html>
