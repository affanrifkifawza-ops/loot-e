<?php
require_once "auth.php";

if (!isLoggedIn()) {
    $redirectUrl = "status_negosiasi.php" . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header("Location: login.php?redirect=" . urlencode($redirectUrl));
    exit;
}

$currentUser = getCurrentUser();
$navActivePage = 'negosiasi';

if (empty($_SESSION['csrf_nego'])) {
    $_SESSION['csrf_nego'] = bin2hex(random_bytes(32));
}
$csrfNego = $_SESSION['csrf_nego'];

$negoFlashMessage = '';
if (!empty($_SESSION['nego_flash']) && is_array($_SESSION['nego_flash'])) {
    $negoFlashMessage = trim((string)($_SESSION['nego_flash']['message'] ?? ''));
    unset($_SESSION['nego_flash']);
}

$negoIdParam   = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : null;
$produkIdParam = isset($_GET['produk_id']) && is_numeric($_GET['produk_id']) ? (int)$_GET['produk_id'] : null;
$tawaranParam  = isset($_GET['tawaran']) && is_numeric($_GET['tawaran']) ? (int)$_GET['tawaran'] : null;

$produkRow    = null;
$negoRow      = null;
$riwayatRows  = [];
$sellerStats  = [
    'rating_toko'       => null,
    'total_ulasan_toko' => 0,
    'transaksi_selesai' => 0,
    'total_transaksi'   => 0,
];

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

try {
    $db = getDbConnection();

    // POST Handler: Aksi Lanjutan Pembeli pada Negosiasi
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['ajukan_harga_baru', 'terima_tawaran', 'tolak_penawaran', 'batalkan_penawaran'], true)) {
        $action      = (string)$_POST['action'];
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $reqNegoId   = isset($_POST['nego_id']) && is_numeric($_POST['nego_id']) ? (int)$_POST['nego_id'] : 0;
        $userId      = (int)$currentUser['id'];
        $redirectSelf = 'status_negosiasi.php' . ($reqNegoId > 0 ? '?id=' . $reqNegoId : '');

        if (!hash_equals($csrfNego, $postedToken)) {
            $_SESSION['nego_flash'] = ['message' => 'Sesi form tidak valid. Silakan muat ulang halaman.'];
            header('Location: ' . $redirectSelf);
            exit;
        }

        $stmtTarget = $db->prepare("
            SELECT n.*, p.harga AS harga_asli, p.stok, p.status_produk, p.bisa_nego
            FROM negosiasi n
            JOIN produk p ON p.id = n.id_produk
            WHERE n.id = ? AND n.id_pembeli = ?
            LIMIT 1
        ");
        $stmtTarget->execute([$reqNegoId, $userId]);
        $targetNego = $stmtTarget->fetch();

        if (!$targetNego) {
            $_SESSION['nego_flash'] = ['message' => 'Data negosiasi tidak ditemukan.'];
            header('Location: nego_buyer.php');
            exit;
        }

        $curStatus  = (string)$targetNego['status'];
        $hargaAsliN = (int)$targetNego['harga_asli'];

        if ($action === 'ajukan_harga_baru') {
            $nominalRaw = preg_replace('/[^0-9]/', '', (string)($_POST['nominal'] ?? ''));
            $nominal    = $nominalRaw !== '' ? (int)$nominalRaw : 0;
            if ($curStatus !== 'counter_offer') {
                $_SESSION['nego_flash'] = ['message' => 'Tawaran baru hanya dapat diajukan saat ada penawaran balik dari penjual.'];
                header('Location: ' . $redirectSelf);
                exit;
            }

            // Ambil tawaran terakhir pembeli & penjual pada sesi ini agar koridor negosiasi selalu mengerucut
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

            $counterRules = hitungAturanCounterNego($hargaAsliN, $lastBuyerOfferPost, $lastSellerOfferPost, 'pembeli');
            $counterStep  = (int)$counterRules['step'];
            $minCounter   = (int)$counterRules['min_allowed'];
            $maxCounter   = (int)$counterRules['max_allowed'];

            if (!$counterRules['can_counter']) {
                $_SESSION['nego_flash'] = ['message' => 'Selisih tawaran sudah sangat dekat. Silakan langsung terima penawaran penjual atau tolak.'];
                header('Location: ' . $redirectSelf);
                exit;
            }
            if ($nominal <= 0 || $nominal % $counterStep !== 0) {
                $_SESSION['nego_flash'] = ['message' => 'Nominal tawaran harus kelipatan ' . formatRupiah($counterStep) . ' (tidak diperbolehkan angka perak).'];
                header('Location: ' . $redirectSelf);
                exit;
            }
            if ($nominal < $minCounter) {
                $floorHint = $lastBuyerOfferPost > 0
                    ? 'Tawaran baru harus lebih tinggi dari tawaran terakhirmu (' . formatRupiah($lastBuyerOfferPost) . '), minimal ' . formatRupiah($minCounter) . '.'
                    : 'Nominal tawaran minimal ' . formatRupiah($minCounter) . '.';
                $_SESSION['nego_flash'] = ['message' => $floorHint];
                header('Location: ' . $redirectSelf);
                exit;
            }
            if ($nominal > $maxCounter || $nominal >= $hargaAsliN) {
                $ceilHint = $lastSellerOfferPost > 0
                    ? 'Tawaran baru harus di bawah penawaran balik penjual (' . formatRupiah($lastSellerOfferPost) . '), maksimal ' . formatRupiah($maxCounter) . '. Jika setuju, klik Terima & Checkout.'
                    : 'Nominal tawaran maksimal ' . formatRupiah($maxCounter) . '.';
                $_SESSION['nego_flash'] = ['message' => $ceilHint];
                header('Location: ' . $redirectSelf);
                exit;
            }

            $db->beginTransaction();
            try {
                $stmtUpd = $db->prepare("
                    UPDATE negosiasi
                    SET status = 'pending', batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                    WHERE id = ? AND id_pembeli = ?
                ");
                $stmtUpd->execute([$reqNegoId, $userId]);

                $stmtInsRw = $db->prepare("
                    INSERT INTO riwayat_negosiasi (id_negosiasi, pengirim_tawaran, harga)
                    VALUES (?, 'pembeli', ?)
                ");
                $stmtInsRw->execute([$reqNegoId, $nominal]);

                $db->commit();
                $_SESSION['nego_flash'] = ['message' => 'Tawaran harga baru berhasil dikirim ke penjual.'];
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $_SESSION['nego_flash'] = ['message' => 'Gagal mengirim tawaran baru. Silakan coba lagi.'];
            }
            header('Location: ' . $redirectSelf);
            exit;
        }

        if ($action === 'terima_tawaran') {
            $qtyN = max(1, (int)$targetNego['kuantitas']);
            if ($curStatus !== 'counter_offer') {
                $_SESSION['nego_flash'] = ['message' => 'Penawaran hanya dapat diterima saat status Penawaran Balik.'];
                header('Location: ' . $redirectSelf);
                exit;
            }
            if ((string)$targetNego['status_produk'] !== 'tersedia' || (int)$targetNego['stok'] < $qtyN) {
                $_SESSION['nego_flash'] = ['message' => 'Stok produk tidak mencukupi untuk melanjutkan negosiasi ini.'];
                header('Location: ' . $redirectSelf);
                exit;
            }

            $stmtLastSeller = $db->prepare("
                SELECT harga
                FROM riwayat_negosiasi
                WHERE id_negosiasi = ? AND pengirim_tawaran = 'penjual'
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtLastSeller->execute([$reqNegoId]);
            $sellerOffer = $stmtLastSeller->fetchColumn();
            $hargaDeal = $sellerOffer !== false ? (int)$sellerOffer : (int)($targetNego['harga_deal'] ?? 0);

            if ($hargaDeal <= 0) {
                $_SESSION['nego_flash'] = ['message' => 'Nominal penawaran balik penjual tidak ditemukan.'];
                header('Location: ' . $redirectSelf);
                exit;
            }

            $stmtAccept = $db->prepare("
                UPDATE negosiasi
                SET status = 'diterima', harga_deal = ?
                WHERE id = ? AND id_pembeli = ?
            ");
            $stmtAccept->execute([$hargaDeal, $reqNegoId, $userId]);

            $_SESSION['checkout_intent'] = [
                'source'  => 'nego',
                'nego_id' => $reqNegoId,
            ];
            header('Location: checkout.php');
            exit;
        }

        if ($action === 'batalkan_penawaran') {
            $db->beginTransaction();
            try {
                $stmtLockCancel = $db->prepare("
                    SELECT id, id_produk, status
                    FROM negosiasi
                    WHERE id = ? AND id_pembeli = ?
                    FOR UPDATE
                ");
                $stmtLockCancel->execute([$reqNegoId, $userId]);
                $lockedNego = $stmtLockCancel->fetch();

                if (!$lockedNego) {
                    $db->rollBack();
                    $_SESSION['nego_flash'] = ['message' => 'Data negosiasi tidak ditemukan.'];
                    header('Location: nego_buyer.php');
                    exit;
                }

                if ((string)$lockedNego['status'] !== 'pending') {
                    $db->rollBack();
                    $_SESSION['nego_flash'] = ['message' => 'Penawaran tidak dapat dibatalkan karena penjual sudah merespons atau sesi sudah berakhir.'];
                    header('Location: ' . $redirectSelf);
                    exit;
                }

                $stmtCancel = $db->prepare("
                    DELETE FROM negosiasi
                    WHERE id = ? AND id_pembeli = ? AND status = 'pending'
                ");
                $stmtCancel->execute([$reqNegoId, $userId]);
                $db->commit();

                $_SESSION['checkout_flash'] = ['message' => 'Penawaran berhasil dibatalkan. Kamu dapat langsung mengajukan penawaran baru.'];
                header('Location: detail_produk.php?id=' . (int)$lockedNego['id_produk']);
                exit;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                $_SESSION['nego_flash'] = ['message' => 'Gagal membatalkan penawaran. Silakan coba lagi.'];
                header('Location: ' . $redirectSelf);
                exit;
            }
        }

        if ($action === 'tolak_penawaran') {
            if ($curStatus !== 'counter_offer') {
                $_SESSION['nego_flash'] = ['message' => 'Penawaran hanya dapat ditolak saat ada penawaran balik dari penjual.'];
                header('Location: ' . $redirectSelf);
                exit;
            }
            $stmtReject = $db->prepare("
                UPDATE negosiasi
                SET status = 'ditolak'
                WHERE id = ? AND id_pembeli = ?
            ");
            $stmtReject->execute([$reqNegoId, $userId]);
            $_SESSION['nego_flash'] = ['message' => 'Penawaran telah ditolak.'];
            header('Location: ' . $redirectSelf);
            exit;
        }
    }

    $sqlProdukBase = "
        SELECT p.*, k.nama_kategori,
               u.nama AS nama_penjual,
               u.alamat AS alamat_penjual,
               u.is_verified AS penjual_verified
        FROM produk p
        JOIN kategori k ON p.id_kategori = k.id
        JOIN pengguna u ON p.id_penjual = u.id
    ";

    // 1. Jika akses dengan ?id=<negosiasi.id>, muat negosiasi beserta produknya
    if ($negoIdParam !== null) {
        $stmtNego = $db->prepare("
            SELECT n.*,
                   TIMESTAMPDIFF(SECOND, NOW(), n.batas_waktu) AS sisa_batas_detik,
                   TIMESTAMPDIFF(SECOND, n.updated_at, NOW()) AS elapsed_since_update_detik
            FROM negosiasi n
            WHERE n.id = ? AND (n.id_pembeli = ? OR ? = 'admin')
            LIMIT 1
        ");
        $stmtNego->execute([$negoIdParam, (int)$currentUser['id'], $currentUser['peran']]);
        $negoRow = $stmtNego->fetch() ?: null;

        if ($negoRow) {
            $stmtProd = $db->prepare($sqlProdukBase . " WHERE p.id = ? AND p.bisa_nego = 1 LIMIT 1");
            $stmtProd->execute([(int)$negoRow['id_produk']]);
            $produkRow = $stmtProd->fetch() ?: null;
        }
    }

    // 2. Jika akses dengan ?produk_id=<produk.id>, muat produk yang bisa dinego
    if (!$produkRow && $produkIdParam !== null) {
        $stmtProd = $db->prepare($sqlProdukBase . " WHERE p.id = ? AND p.bisa_nego = 1 LIMIT 1");
        $stmtProd->execute([$produkIdParam]);
        $produkRow = $stmtProd->fetch() ?: null;

        if ($produkRow) {
            $stmtNego = $db->prepare("
                SELECT n.*,
                       TIMESTAMPDIFF(SECOND, NOW(), n.batas_waktu) AS sisa_batas_detik,
                       TIMESTAMPDIFF(SECOND, n.updated_at, NOW()) AS elapsed_since_update_detik
                FROM negosiasi n
                WHERE n.id_produk = ? AND n.id_pembeli = ?
                ORDER BY n.created_at DESC, n.id DESC
                LIMIT 1
            ");
            $stmtNego->execute([(int)$produkRow['id'], (int)$currentUser['id']]);
            $negoRow = $stmtNego->fetch() ?: null;
        }
    }

    // 3. Fallback jika tanpa parameter: cari negosiasi terbaru user atau produk bisa_nego pertama
    if (!$produkRow && $negoIdParam === null && $produkIdParam === null) {
        $stmtLastNego = $db->prepare("
            SELECT n.*,
                   TIMESTAMPDIFF(SECOND, NOW(), n.batas_waktu) AS sisa_batas_detik,
                   TIMESTAMPDIFF(SECOND, n.updated_at, NOW()) AS elapsed_since_update_detik
            FROM negosiasi n
            JOIN produk p ON n.id_produk = p.id
            WHERE n.id_pembeli = ? AND p.bisa_nego = 1
            ORDER BY n.created_at DESC, n.id DESC
            LIMIT 1
        ");
        $stmtLastNego->execute([(int)$currentUser['id']]);
        $negoRow = $stmtLastNego->fetch() ?: null;

        if ($negoRow) {
            $stmtProd = $db->prepare($sqlProdukBase . " WHERE p.id = ? LIMIT 1");
            $stmtProd->execute([(int)$negoRow['id_produk']]);
            $produkRow = $stmtProd->fetch() ?: null;
        } else {
            $produkRow = $db->query($sqlProdukBase . " WHERE p.bisa_nego = 1 AND p.status_produk = 'tersedia' AND p.stok > 0 ORDER BY p.id ASC LIMIT 1")->fetch() ?: null;
        }
    }

    // Muat riwayat negosiasi dari DB jika sesi negosiasi sudah ada
    if ($negoRow) {
        $stmtRiwayat = $db->prepare("
            SELECT id, pengirim_tawaran, harga, waktu
            FROM riwayat_negosiasi
            WHERE id_negosiasi = ?
            ORDER BY waktu DESC, id DESC
        ");
        $stmtRiwayat->execute([(int)$negoRow['id']]);
        $riwayatRows = $stmtRiwayat->fetchAll();
    }

    // Muat statistik penjual dari DB
    if ($produkRow) {
        $idPenjual = (int)$produkRow['id_penjual'];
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
    }
} catch (PDOException $e) {
    $produkRow = null;
}

if (!$produkRow) {
    header("Location: search.php");
    exit;
}

// Hitung nilai tampilan berdasarkan data produk DB (+ data negosiasi DB jika tersedia)
$hargaAsli = (int)$produkRow['harga'];
$kategoriKode = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $produkRow['nama_kategori']), 0, 5) ?: 'ITEM');

$tawaranPembeli = null;
$tawaranPenjual = null;
$waktuPembeli   = null;
$waktuPenjual   = null;

if (!empty($riwayatRows)) {
    foreach ($riwayatRows as $rw) {
        if ($rw['pengirim_tawaran'] === 'pembeli' && $tawaranPembeli === null) {
            $tawaranPembeli = (int)$rw['harga'];
            $waktuPembeli   = $rw['waktu'];
        }
        if ($rw['pengirim_tawaran'] === 'penjual' && $tawaranPenjual === null) {
            $tawaranPenjual = (int)$rw['harga'];
            $waktuPenjual   = $rw['waktu'];
        }
    }
}

// Jika belum ada row di DB (preview langsung dari detail_produk.php), selaraskan nominal dengan harga produk DB
if ($tawaranPembeli === null) {
    if ($tawaranParam !== null && $tawaranParam >= 1000 && $tawaranParam < $hargaAsli) {
        $tawaranPembeli = $tawaranParam;
    } else {
        $tawaranPembeli = max(1000, (int)(round(($hargaAsli * 0.85) / 1000) * 1000));
    }
}

if ($tawaranPenjual === null) {
    if ($negoRow && !empty($negoRow['harga_deal'])) {
        $tawaranPenjual = (int)$negoRow['harga_deal'];
    } else {
        $mid = (int)(round((($tawaranPembeli + $hargaAsli) / 2) / 1000) * 1000);
        $tawaranPenjual = ($mid > $tawaranPembeli && $mid < $hargaAsli) ? $mid : min($hargaAsli, $tawaranPembeli + 50000);
    }
}

$hematAwal   = max(0, $hargaAsli - $tawaranPembeli);
$persenAwal  = $hargaAsli > 0 ? number_format(($hematAwal / $hargaAsli) * 100, 1) . '%' : '0.0%';
$hematBalik  = max(0, $hargaAsli - $tawaranPenjual);
$persenBalik = $hargaAsli > 0 ? number_format(($hematBalik / $hargaAsli) * 100, 1) . '%' : '0.0%';
$buyerCounterRules = hitungAturanCounterNego($hargaAsli, (int)$tawaranPembeli, (int)$tawaranPenjual, 'pembeli');

// Status & metadata negosiasi
$statusKey     = $negoRow['status'] ?? 'counter_offer';
$stokProduk    = (int)($produkRow['stok'] ?? 0);
$statusProduk  = (string)($produkRow['status_produk'] ?? 'tersedia');
$qtyNego       = max(1, (int)($negoRow['kuantitas'] ?? 1));

// Bedakan feedback status 'gagal' sesuai kondisi aktual produk & sisa stok (ADR-0002 / BR-03)
if ($statusProduk === 'habis' || $stokProduk <= 0) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Produk Habis)',
        'judul'     => 'Produk Sudah Habis Terjual',
        'deskripsi' => 'Tawaranmu kalah bersaing dan produk ini sudah habis terjual.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'nonaktif') {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Produk Nonaktif)',
        'judul'     => 'Produk Dinonaktifkan Penjual',
        'deskripsi' => 'Penjual sedang menonaktifkan produk ini untuk sementara sehingga sesi penawaran ditutup.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'tersedia' && $stokProduk < $qtyNego) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Stok Tidak Cukup)',
        'judul'     => 'Sisa Stok Tidak Mencukupi',
        'deskripsi' => 'Sisa stok produk saat ini (' . $stokProduk . ' unit) tidak lagi mencukupi jumlah unit pada tawaranmu (' . $qtyNego . ' unit). Kamu dapat mengajukan penawaran baru sesuai sisa stok yang tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} else {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Penawaran Gagal (Stok Kembali Tersedia)',
        'judul'     => 'Sesi Sebelumnya Gagal, Produk Kembali Tersedia',
        'deskripsi' => 'Tawaran pada sesi ini sebelumnya gagal saat stok sempat habis, namun saat ini produk tersedia kembali. Kamu dapat mengajukan penawaran baru.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
}

$statusMap = [
    'pending' => [
        'badge'     => 'Menunggu Penjual',
        'label'     => 'Penawaran Menunggu Tinjauan Penjual',
        'judul'     => 'Menunggu Respons dari Penjual',
        'deskripsi' => 'Penawaran harga kamu telah dikirim ke penjual. Pantau halaman ini untuk melihat persetujuan atau penawaran balik dari penjual.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'counter_offer' => [
        'badge'     => 'Penawaran Balik',
        'label'     => 'Penawaran Balik dari Penjual',
        'judul'     => 'Penjual Memberikan Penawaran Balik',
        'deskripsi' => 'Penjual memberikan harga baru untuk barang ini. Kamu dapat mengajukan penawaran harga kembali atau menolak kesepakatan ini.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'diterima' => [
        'badge'     => 'Disetujui',
        'label'     => 'Penawaran Disetujui Penjual',
        'judul'     => 'Kesepakatan Harga Tercapai',
        'deskripsi' => 'Penjual telah menyetujui harga negosiasi. Pesanan telah dibuat dan stok dialokasikan untuk kamu; segera selesaikan pembayaran sebelum batas waktu berakhir.',
        'step2'     => 'done',
        'step3'     => 'done',
    ],
    'ditolak' => [
        'badge'     => 'Ditolak',
        'label'     => 'Penawaran Ditolak',
        'judul'     => 'Penawaran Harga Belum Disepakati',
        'deskripsi' => 'Penawaran pada sesi ini ditolak. Kamu masih dapat mengajukan penawaran harga baru yang lebih tinggi setelah masa jeda 30 menit selama produk tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'expired' => [
        'badge'     => 'Kedaluwarsa',
        'label'     => 'Batas Waktu Negosiasi Habis',
        'judul'     => 'Sesi Negosiasi Telah Berakhir',
        'deskripsi' => 'Batas waktu konfirmasi negosiasi telah habis. Silakan ajukan penawaran harga baru jika produk masih tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'gagal' => $gagalMeta,
];
$statusMeta = $statusMap[$statusKey] ?? $statusMap['counter_offer'];

// Hitung countdown dari batas_waktu DB (untuk aktif) atau masa jeda 30 menit pasca 'ditolak'
// Gunakan selisih waktu langsung dari MySQL (TIMESTAMPDIFF) agar bebas selisih timezone PHP vs MySQL
$cooldownDetik = 0;
if ($statusKey === 'ditolak' && $negoRow && isset($negoRow['elapsed_since_update_detik'])) {
    $elapsedSec = max(0, (int)$negoRow['elapsed_since_update_detik']);
    $cooldownDetik = min(1800, max(0, 1800 - $elapsedSec));
}

$countdownLabel = 'Berakhir dalam:';
$countdownStr   = '00:00:00';
if (in_array($statusKey, ['pending', 'counter_offer'], true)) {
    if ($negoRow && isset($negoRow['sisa_batas_detik'])) {
        $sisaDetik = max(0, (int)$negoRow['sisa_batas_detik']);
        $h = str_pad((string)floor($sisaDetik / 3600), 2, '0', STR_PAD_LEFT);
        $m = str_pad((string)floor(($sisaDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
        $s = str_pad((string)($sisaDetik % 60), 2, '0', STR_PAD_LEFT);
        $countdownStr = "{$h}:{$m}:{$s}";
    } else {
        $countdownStr = '00:30:00';
    }
} elseif ($statusKey === 'ditolak' && $cooldownDetik > 0) {
    $countdownLabel = 'Dapat ajukan lagi dalam:';
    $h = str_pad((string)floor($cooldownDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($cooldownDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($cooldownDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
}

$createdBase   = $negoRow['created_at'] ?? date('Y-m-d H:i:s');
$tanggalMulai  = formatTanggalIndo($createdBase, false, false);
$waktuStep1    = $waktuPembeli ? formatRingkasWaktu($waktuPembeli) : formatRingkasWaktu($createdBase);
$waktuStep2    = $waktuPenjual ? formatRingkasWaktu($waktuPenjual) : ($statusKey === 'pending' ? 'Sedang ditinjau' : formatRingkasWaktu($createdBase));
$waktuStep3    = $statusKey === 'diterima' ? 'Kesepakatan disetujui' : 'Menunggu konfirmasi';

// Riwayat penawaran dari DB atau simulasi selaras produk DB
$riwayatTampil = [];
if (!empty($riwayatRows)) {
    foreach ($riwayatRows as $idx => $rw) {
        $isPenjual = $rw['pengirim_tawaran'] === 'penjual';
        $riwayatTampil[] = [
            'aktor'    => $isPenjual ? 'penjual' : 'pembeli',
            'judul'    => $isPenjual ? 'Penjual memberikan penawaran balik' : 'Kamu mengajukan penawaran',
            'status'   => $isPenjual ? 'Penawaran Balik' : 'Terkirim',
            'is_badge' => $isPenjual && $idx === 0,
            'nominal'  => (int)$rw['harga'],
            'waktu'    => formatTanggalIndo($rw['waktu'], true, true),
            'pesan'    => $isPenjual
                ? 'Penawaran balik sebesar ' . formatRupiah((int)$rw['harga']) . ' untuk unit ' . $produkRow['nama_produk'] . '.'
                : 'Pengajuan penawaran harga sebesar ' . formatRupiah((int)$rw['harga']) . ' untuk ' . $produkRow['nama_produk'] . '.',
        ];
    }
} else {
    $riwayatTampil = [
        [
            'aktor'    => 'penjual',
            'judul'    => 'Penjual memberikan penawaran balik',
            'status'   => 'Penawaran Balik',
            'is_badge' => true,
            'nominal'  => $tawaranPenjual,
            'waktu'    => formatTanggalIndo($createdBase, true, true),
            'pesan'    => 'Halo, harga pasnya ' . formatRupiah($tawaranPenjual) . ' ya untuk unit ' . $produkRow['nama_produk'] . ' (' . $produkRow['kondisi'] . ').',
        ],
        [
            'aktor'    => 'pembeli',
            'judul'    => 'Kamu mengajukan penawaran',
            'status'   => 'Terkirim',
            'is_badge' => false,
            'nominal'  => $tawaranPembeli,
            'waktu'    => formatTanggalIndo($createdBase, true, true),
            'pesan'    => 'Halo gan, izin tawar ' . formatRupiah($tawaranPembeli) . '. Siap checkout via Rekber Loot-E hari ini.',
        ],
    ];
}

// Statistik penjual dari DB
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

$idKodeNegosiasi = $negoRow
    ? '#NEG-' . $kategoriKode . '-' . str_pad((string)$negoRow['id'], 4, '0', STR_PAD_LEFT)
    : '#NEG-' . $kategoriKode . '-' . str_pad((string)$produkRow['id'], 4, '0', STR_PAD_LEFT);

$namaPenjual    = $produkRow['nama_penjual'];
$inisialPenjual = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $namaPenjual), 0, 1) ?: 'L');
$kotaPenjual    = ekstrakKota($produkRow['alamat_penjual'] ?? '');

$negosiasi = [
    'id_kode'          => $idKodeNegosiasi,
    'status_badge'     => $statusMeta['badge'],
    'status_label'     => $statusMeta['label'],
    'status_judul'     => $statusMeta['judul'],
    'status_deskripsi' => $statusMeta['deskripsi'],
    'berakhir_dalam'   => $countdownStr,
    'tanggal_mulai'    => $tanggalMulai,
    'metode_transaksi' => 'Rekber Loot-E Escrow',
    'produk'           => [
        'id'            => (int)$produkRow['id'],
        'nama'          => $produkRow['nama_produk'],
        'kategori'      => $produkRow['nama_kategori'],
        'foto'          => (string)($produkRow['foto'] ?? ''),
        'kondisi_badge' => $produkRow['kondisi'],
        'harga_asli'    => $hargaAsli,
        'proteksi'      => 'Rekber Proteksi Loot-E',
    ],
    'penawaran'        => [
        'awal_pembeli'    => $tawaranPembeli,
        'hemat_awal'      => $hematAwal,
        'persen_awal'     => $persenAwal,
        'balik_penjual'   => $tawaranPenjual,
        'hemat_balik'     => $hematBalik,
        'persen_balik'    => $persenBalik,
        'catatan_penjual' => $riwayatTampil[0]['pesan'],
    ],
    'penjual'          => [
        'nama'             => $namaPenjual,
        'inisial'          => $inisialPenjual,
        'kota'             => $kotaPenjual,
        'online_terakhir'  => 'Penjual Terverifikasi',
        'verified'         => (int)($produkRow['penjual_verified'] ?? 0) === 1,
        'rating'           => $ratingTokoText,
        'total_ulasan'     => $ulasanTokoLabel,
        'transaksi_sukses' => $persenSukses,
        'garansi_toko'     => '7 hari pergantian unit apabila barang cacat pabrik atau tidak sesuai deskripsi.',
        'loote_guard'      => 'Uang tertahan di Rekber sampai Anda menekan konfirmasi terima barang.',
    ],
    'tahapan'          => [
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
    ],
    'riwayat'          => $riwayatTampil,
];

$produk    = $negosiasi['produk'];
$penawaran = $negosiasi['penawaran'];
$penjual   = $negosiasi['penjual'];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Status Negosiasi - <?= htmlspecialchars($produk['nama']) ?> | Loot-E</title>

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

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(39, 39, 39, 0.55);
            backdrop-filter: blur(2px);
        }

        dialog[open] {
            animation: looteCounterModalIn 180ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes looteCounterModalIn {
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

        <!-- Judul Halaman -->
        <header class="pb-1">
            <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-tight">
                Status Negosiasi
            </h1>
            <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                Pantau perkembangan penawaran harga kamu dengan penjual.
            </p>
        </header>

        <!-- Kartu Ringkasan Produk -->
        <section class="bg-white border border-gray-200/90 p-5 sm:p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="flex items-start sm:items-center gap-4 sm:gap-5 min-w-0">
                <!-- Thumbnail Produk -->
                <a href="detail_produk.php?id=<?= (int)$produk['id'] ?>" class="w-20 h-20 sm:w-[88px] sm:h-[88px] shrink-0 rounded-[4px] bg-[#F3F4F6] border border-gray-400/70 flex items-center justify-center overflow-hidden hover:border-brand-yellow transition">
                    <?php if (!empty($produk['foto'])): ?>
                        <img src="<?= htmlspecialchars($produk['foto']) ?>" alt="<?= htmlspecialchars($produk['nama']) ?>" class="w-full h-full object-contain" />
                    <?php else: ?>
                        <i class="ph <?= htmlspecialchars(kategoriIcon($produk['kategori'])) ?> text-3xl text-gray-300" aria-hidden="true"></i>
                    <?php endif; ?>
                </a>

                <!-- Detail Produk -->
                <div class="min-w-0 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses((string)$produk['kondisi_badge']), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars((string)$produk['kondisi_badge'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                        <a href="detail_produk.php?id=<?= (int)$produk['id'] ?>" class="hover:underline">
                            <?= htmlspecialchars($produk['nama']) ?>
                        </a>
                    </h2>

                    <div class="flex flex-wrap items-center gap-1.5 text-xs text-gray-500">
                        <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                            <i class="ph ph-storefront text-gray-500 text-xs" aria-hidden="true"></i>
                            <?= htmlspecialchars($penjual['nama']) ?>
                        </span>
                        <span class="text-gray-300">&bull;</span>
                        <span class="inline-flex items-center gap-1 text-gray-500">
                            <i class="ph ph-map-pin text-gray-400 text-xs" aria-hidden="true"></i>
                            <?= htmlspecialchars($penjual['kota']) ?>
                        </span>
                    </div>

                    <div class="flex items-center gap-1.5 text-[11px] font-medium text-gray-700 pt-0.5">
                        <i class="ph-fill ph-shield-check text-brand-yellow text-sm" aria-hidden="true"></i>
                        <span><?= htmlspecialchars($produk['proteksi']) ?></span>
                    </div>
                </div>
            </div>

            <!-- Harga Asli Produk -->
            <div class="sm:text-right shrink-0 border-t sm:border-t-0 border-gray-100 pt-3 sm:pt-0">
                <p class="text-[11px] text-gray-400 font-medium">Harga Asli Produk</p>
                <p class="text-lg sm:text-[22px] font-extrabold text-[#272727] tracking-tight leading-tight mt-0.5">
                    <?= formatRupiah((int)$produk['harga_asli']) ?>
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
                    <!-- Header Kartu -->
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-6">
                        <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-trend-up text-base text-[#272727]" aria-hidden="true"></i>
                            Perkembangan Negosiasi
                        </h2>
                        <p class="text-[11px] text-gray-400">
                            ID Negosiasi: <span class="font-bold text-[#272727]"><?= htmlspecialchars($negosiasi['id_kode']) ?></span>
                        </p>
                    </div>

                    <!-- Stepper 3 Tahap -->
                    <div class="px-2 sm:px-6 pt-1 pb-2">
                        <div class="relative">
                            <!-- Garis Penghubung Horizontal -->
                            <div class="grid grid-cols-2 absolute top-[17px] left-[16.666%] right-[16.666%] z-0" aria-hidden="true">
                                <div class="h-[2px] bg-brand-yellow"></div>
                                <div class="h-[2px] <?= $statusMeta['step3'] === 'done' ? 'bg-brand-yellow' : 'bg-gray-200' ?>"></div>
                            </div>

                            <ol class="relative z-10 grid grid-cols-3 gap-2 sm:gap-4 text-center">
                                <?php foreach ($negosiasi['tahapan'] as $step): ?>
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
                                        <p class="text-[10px] text-gray-400 mt-1"><?= htmlspecialchars($step['waktu']) ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </div>
                    </div>

                    <hr class="border-gray-100 my-5" />

                    <!-- Badge Status & Countdown -->
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
                        <span class="bg-brand-yellow text-[#272727] text-[11px] font-bold px-2.5 py-0.5 rounded-[2px] inline-flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-[#272727]" aria-hidden="true"></span>
                            <?= htmlspecialchars($negosiasi['status_label']) ?>
                        </span>
                        <p class="text-[11px] text-gray-500">
                            <?= htmlspecialchars($countdownLabel) ?>
                            <span id="nego-countdown" class="font-bold text-red-600 tabular-nums"><?= htmlspecialchars($negosiasi['berakhir_dalam']) ?></span>
                        </p>
                    </div>

                    <!-- Judul & Deskripsi Status -->
                    <h3 class="text-base sm:text-[17px] font-bold text-[#272727] leading-snug">
                        <?= htmlspecialchars($negosiasi['status_judul']) ?>
                    </h3>
                    <p class="text-xs text-gray-500 leading-relaxed mt-1">
                        <?= htmlspecialchars($negosiasi['status_deskripsi']) ?>
                    </p>

                    <!-- Perbandingan Harga Penawaran -->
                    <div class="bg-[#F4F5F7] p-4 sm:p-5 mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                        <div>
                            <p class="text-[11px] text-gray-500 font-medium">Penawaran Awal Kamu:</p>
                            <p class="text-sm sm:text-base font-bold text-gray-400 line-through mt-1">
                                <?= formatRupiah((int)$penawaran['awal_pembeli']) ?>
                            </p>
                            <p class="text-[11px] text-gray-400 mt-0.5">
                                Hemat <?= formatRupiah((int)$penawaran['hemat_awal']) ?> (<?= htmlspecialchars($penawaran['persen_awal']) ?>)
                            </p>
                        </div>
                        <div>
                            <p class="text-[11px] text-[#272727] font-semibold">Harga Penawaran Balik Penjual:</p>
                            <p class="text-lg sm:text-[22px] font-extrabold text-[#272727] leading-tight mt-0.5">
                                <?= formatRupiah((int)$penawaran['balik_penjual']) ?>
                            </p>
                            <p class="text-[11px] text-gray-600 font-medium mt-0.5">
                                Hemat <?= formatRupiah((int)$penawaran['hemat_balik']) ?> (<?= htmlspecialchars($penawaran['persen_balik']) ?> dari harga asli)
                            </p>
                        </div>
                    </div>

                    <!-- Catatan Penjual -->
                    <blockquote class="border-l-2 border-brand-yellow pl-3.5 py-1 mt-4 text-xs italic text-gray-500 leading-relaxed">
                        &ldquo;<?= htmlspecialchars($penawaran['catatan_penjual']) ?>&rdquo;
                    </blockquote>

                    <!-- Tombol Aksi Utama -->
                    <div class="flex flex-col sm:flex-row sm:items-center gap-3 mt-5">
                        <?php if ($statusKey === 'gagal'): ?>
                            <?php if ($statusProduk === 'tersedia' && $stokProduk > 0): ?>
                                <a href="detail_produk.php?id=<?= (int)$produk['id'] ?>"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                    Ajukan Penawaran Baru (Sisa Stok: <?= $stokProduk ?>)
                                </a>
                            <?php endif; ?>
                            <a href="search.php"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <i class="ph ph-magnifying-glass text-sm" aria-hidden="true"></i>
                                Cari Produk Serupa
                            </a>
                        <?php elseif ($statusKey === 'pending'): ?>
                            <span class="bg-amber-50 border border-amber-200 text-amber-800 text-xs font-semibold px-4 py-2.5 flex-1 inline-flex items-center justify-center gap-2">
                                <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                Menunggu Respons Penjual
                            </span>
                            <button type="button" id="btn-batalkan-penawaran"
                                class="bg-[#F00000] hover:bg-red-700 text-white text-xs font-bold px-5 py-2.5 inline-flex items-center justify-center transition active:scale-[0.99] cursor-pointer">
                                Batalkan Penawaran
                            </button>
                        <?php elseif ($statusKey === 'diterima'): ?>
                            <?php
                            if (empty($_SESSION['csrf_checkout'])) {
                                $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
                            }
                            ?>
                            <form method="POST" action="checkout.php" class="flex-1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES, 'UTF-8') ?>" />
                                <input type="hidden" name="action" value="init_checkout" />
                                <input type="hidden" name="source" value="nego" />
                                <input type="hidden" name="nego_id" value="<?= (int)($negoRow['id'] ?? 0) ?>" />
                                <button type="submit"
                                    class="w-full bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99] cursor-pointer">
                                    <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                    Lanjut ke Checkout (<?= formatRupiah((int)($negoRow['harga_deal'] ?? $penawaran['balik_penjual'])) ?>)
                                </button>
                            </form>
                        <?php elseif (in_array($statusKey, ['ditolak', 'expired'], true)): ?>
                            <?php if ($statusKey === 'ditolak' && $cooldownDetik > 0): ?>
                                <button type="button" id="btn-nego-cooldown" disabled
                                    data-reoffer-url="detail_produk.php?id=<?= (int)$produk['id'] ?>"
                                    class="bg-gray-200 text-[#52525B] text-xs font-bold px-5 py-2.5 flex-1 inline-flex items-center justify-center gap-2 opacity-80 cursor-not-allowed">
                                    <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                    <span>Tunggu Masa Jeda (<span id="nego-cooldown-btn-timer" class="tabular-nums"><?= htmlspecialchars(substr($countdownStr, 3)) ?></span>)</span>
                                </button>
                            <?php else: ?>
                                <a href="detail_produk.php?id=<?= (int)$produk['id'] ?>"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                    Ajukan Penawaran Baru
                                </a>
                            <?php endif; ?>
                            <a href="nego_buyer.php"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                Kembali ke Daftar Nego
                            </a>
                        <?php else: ?>
                            <button type="button" id="btn-ajukan-harga-baru"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 py-2.5 inline-flex items-center justify-center gap-2 transition active:scale-[0.99] cursor-pointer">
                                <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                Ajukan Harga Baru
                            </button>
                            <button type="button" id="btn-terima-checkout"
                                class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99] cursor-pointer">
                                <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                Terima &amp; Checkout (<?= formatRupiah((int)$penawaran['balik_penjual']) ?>)
                            </button>
                            <button type="button" id="btn-tolak-penawaran"
                                class="bg-[#F00000] hover:bg-red-700 text-white text-xs font-bold px-5 py-2.5 inline-flex items-center justify-center transition active:scale-[0.99] cursor-pointer">
                                Tolak Penawaran
                            </button>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Kartu 2: Riwayat Penawaran -->
                <section class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-clock-counter-clockwise text-base text-[#272727]" aria-hidden="true"></i>
                            Riwayat Penawaran
                        </h2>
                        <span class="text-[11px] text-gray-400">Catatan resmi negosiasi</span>
                    </div>

                    <div class="space-y-3.5">
                        <?php foreach ($negosiasi['riwayat'] as $item): ?>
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
                                        <span class="text-[11px] text-gray-400 font-medium">
                                            <?= htmlspecialchars($item['status']) ?>
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <div class="flex flex-wrap items-baseline justify-between gap-2 mt-2.5">
                                    <p class="text-sm sm:text-[15px] font-extrabold text-[#272727]">
                                        <?= formatRupiah((int)$item['nominal']) ?>
                                    </p>
                                    <time class="text-[11px] text-gray-400">
                                        <?= htmlspecialchars($item['waktu']) ?>
                                    </time>
                                </div>

                                <div class="bg-white border border-gray-200/80 px-3 py-2.5 mt-2.5 text-xs text-gray-500 leading-relaxed">
                                    &ldquo;<?= htmlspecialchars($item['pesan']) ?>&rdquo;
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>

            </div>

            <!-- Kolom Kanan (4 Kolom): Ringkasan, Informasi Penjual, Bantuan, Proteksi -->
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
                            <dd class="font-bold text-[#272727]"><?= formatRupiah((int)$produk['harga_asli']) ?></dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Penawaran Kamu</dt>
                            <dd class="font-bold text-[#272727]"><?= formatRupiah((int)$penawaran['awal_pembeli']) ?></dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Penawaran Penjual</dt>
                            <dd class="font-bold text-[#272727]"><?= formatRupiah((int)$penawaran['balik_penjual']) ?></dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Status Negosiasi</dt>
                            <dd>
                                <span class="bg-brand-yellow text-[#272727] text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                    <?= htmlspecialchars($negosiasi['status_badge']) ?>
                                </span>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Metode Transaksi</dt>
                            <dd class="font-bold text-[#272727] inline-flex items-center gap-1">
                                <i class="ph ph-lock-simple text-xs text-[#272727]" aria-hidden="true"></i>
                                <?= htmlspecialchars($negosiasi['metode_transaksi']) ?>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-gray-500">Tanggal Mulai</dt>
                            <dd class="font-medium text-gray-600"><?= htmlspecialchars($negosiasi['tanggal_mulai']) ?></dd>
                        </div>
                    </dl>

                    <!-- Harga Penawaran Aktif -->
                    <div class="bg-[#F4F5F7] p-3.5 mt-1">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-gray-500">
                            HARGA PENAWARAN AKTIF
                        </p>
                        <div class="flex items-baseline justify-between gap-2 mt-1">
                            <p class="text-base sm:text-lg font-extrabold text-[#272727]">
                                <?= formatRupiah((int)$penawaran['balik_penjual']) ?>
                            </p>
                            <span class="text-[11px] font-bold text-[#272727]">
                                Hemat <?= formatRupiah((int)$penawaran['hemat_balik']) ?>
                            </span>
                        </div>
                        <p class="text-[11px] text-gray-500 leading-relaxed mt-1.5">
                            Menunggu keputusan Anda untuk menerima atau menolak harga balik ini.
                        </p>
                    </div>
                </section>

                <!-- Kartu 2: Informasi Penjual -->
                <section class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 class="text-sm font-bold text-[#272727]">Informasi Penjual</h2>
                        <i class="ph ph-storefront text-gray-400 text-base" aria-hidden="true"></i>
                    </div>

                    <div class="flex items-center gap-3 mt-4">
                        <div class="w-10 h-10 rounded-full bg-[#272727] text-white flex items-center justify-center font-bold text-sm shrink-0">
                            <?= htmlspecialchars($penjual['inisial']) ?>
                        </div>
                        <div class="min-w-0">
                            <p class="text-sm font-bold text-[#272727] inline-flex items-center gap-1.5">
                                <span class="truncate"><?= htmlspecialchars($penjual['nama']) ?></span>
                                <?php if ($penjual['verified']): ?>
                                    <i class="ph-fill ph-seal-check text-brand-yellow text-sm shrink-0" title="Verified Seller" aria-hidden="true"></i>
                                <?php endif; ?>
                            </p>
                            <p class="text-[11px] text-gray-400 mt-0.5">
                                <?= htmlspecialchars($penjual['kota']) ?> &bull; <?= htmlspecialchars($penjual['online_terakhir']) ?>
                            </p>
                        </div>
                    </div>

                    <!-- Statistik Toko -->
                    <div class="grid grid-cols-2 gap-2.5 mt-4">
                        <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                            <p class="text-xs sm:text-[13px] font-extrabold text-[#272727] inline-flex items-center justify-center gap-1">
                                <i class="ph-fill ph-star text-brand-yellow text-xs" aria-hidden="true"></i>
                                <?= htmlspecialchars($penjual['rating']) ?>
                            </p>
                            <p class="text-[10px] text-gray-400 mt-0.5"><?= htmlspecialchars($penjual['total_ulasan']) ?></p>
                        </div>
                        <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                            <p class="text-xs sm:text-[13px] font-extrabold text-[#272727]">
                                <?= htmlspecialchars($penjual['transaksi_sukses']) ?>
                            </p>
                            <p class="text-[10px] text-gray-400 mt-0.5">Transaksi Sukses</p>
                        </div>
                    </div>

                    <!-- Garansi & Loot-E Guard -->
                    <ul class="space-y-2.5 mt-4 pt-4 border-t border-gray-100 text-[11px] text-gray-500 leading-relaxed">
                        <li class="flex items-start gap-2">
                            <i class="ph ph-shield-check text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span>
                                <strong class="text-[#272727] font-semibold">Garansi Toko:</strong>
                                <?= htmlspecialchars($penjual['garansi_toko']) ?>
                            </span>
                        </li>
                        <li class="flex items-start gap-2">
                            <i class="ph ph-lock-key text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span>
                                <strong class="text-[#272727] font-semibold">Loot-E Guard:</strong>
                                <?= htmlspecialchars($penjual['loote_guard']) ?>
                            </span>
                        </li>
                    </ul>
                </section>

                <!-- Kartu 3: Butuh Bantuan Negosiasi? -->
                <section class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-start gap-3">
                        <i class="ph ph-question text-gray-500 text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <h2 class="text-xs font-bold text-[#272727]">Butuh Bantuan Negosiasi?</h2>
                            <p class="text-[11px] text-gray-500 leading-relaxed mt-1">
                                Punya pertanyaan seputar kesepakatan harga atau perlindungan garansi? Tim CS Loot-E siap melayani 24/7.
                            </p>
                            <a href="help.php" class="inline-flex items-center gap-1 text-[11px] font-bold text-[#272727] hover:text-brand-yellow transition mt-2.5">
                                Hubungi Bantuan Loot-E
                                <span aria-hidden="true">&rarr;</span>
                            </a>
                        </div>
                    </div>
                </section>

                <!-- Kartu 4: Rekber Loot-E Protection -->
                <section class="bg-gradient-to-br from-[#FFFDF2] via-[#FEF6D6] to-[#FDEEA8] border border-[#F5E08E] p-5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-xs font-bold text-[#272727] inline-flex items-center gap-1.5">
                            <i class="ph ph-shield-check text-[#272727] text-base" aria-hidden="true"></i>
                            Rekber Loot-E Protection
                        </h2>
                        <span class="bg-brand-yellow text-[#272727] text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-[2px]">
                            AMAN
                        </span>
                    </div>
                    <p class="text-[11px] text-gray-600 leading-relaxed mt-2">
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

    <!-- Dialog Modal: Ajukan Harga Baru (Counter Dinamis Pembeli) -->
    <dialog
        id="modal-harga-baru"
        aria-labelledby="modal-harga-baru-title"
        class="p-0 bg-transparent max-w-[420px] w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white text-[#272727] rounded-lg border border-gray-200/90 shadow-xl p-5 space-y-4 text-left">
            <div class="flex items-start justify-between gap-3 border-b border-gray-200 pb-3">
                <div class="min-w-0">
                    <h3 id="modal-harga-baru-title" class="text-[15px] font-extrabold text-[#111827] tracking-tight leading-snug">
                        Ajukan Harga Baru
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5 truncate">
                        <?= htmlspecialchars($produk['nama']) ?>
                    </p>
                </div>
                <button
                    type="button"
                    class="close-dialog w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-400 hover:text-[#111827] hover:bg-gray-100 rounded-md transition shrink-0 cursor-pointer"
                    aria-label="Tutup dialog">
                    <i class="ph-bold ph-x text-base" aria-hidden="true"></i>
                </button>
            </div>

            <!-- Koridor Negosiasi Aktif -->
            <div class="grid grid-cols-2 gap-2.5 bg-[#F4F5F7] border border-gray-200/90 rounded-md p-3">
                <div>
                    <span class="block text-[11px] text-gray-500">Tawaran Terakhirmu</span>
                    <span class="block text-sm font-extrabold text-[#111827] tabular-nums mt-0.5">
                        <?= formatRupiah((int)$penawaran['awal']) ?>
                    </span>
                </div>
                <div class="border-l border-gray-200 pl-2.5">
                    <span class="block text-[11px] text-gray-500">Tawaran Balik Penjual</span>
                    <span class="block text-sm font-extrabold text-amber-800 tabular-nums mt-0.5">
                        <?= formatRupiah((int)$penawaran['balik_penjual']) ?>
                    </span>
                </div>
            </div>

            <?php if (!$buyerCounterRules['can_counter']): ?>
                <div class="rounded-md bg-amber-50 border border-amber-200/90 px-3 py-2.5 text-xs text-amber-900 leading-relaxed">
                    Selisih tawaranmu dengan penawaran penjual sudah sangat rapat. Silakan langsung klik <strong>Terima &amp; Checkout</strong> atau tolak penawaran.
                </div>
            <?php else: ?>
                <!-- Input Angka Dinamis (Bebas Ketik, Wajib Kelipatan Rp 1.000) -->
                <div class="space-y-2">
                    <label for="input-harga-baru" class="block text-xs font-bold text-[#111827]">
                        Nominal Tawaran Baru
                    </label>
                    <div class="relative">
                        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm font-bold text-gray-500">Rp</span>
                        <input
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            id="input-harga-baru"
                            value="<?= number_format((int)$buyerCounterRules['suggested'], 0, ',', '.') ?>"
                            placeholder="<?= number_format((int)$buyerCounterRules['suggested'], 0, ',', '.') ?>"
                            class="w-full bg-white border border-gray-300 rounded-md pl-10 pr-3.5 py-2.5 text-base font-extrabold text-[#111827] tabular-nums placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition" />
                    </div>
                    <p class="text-[11px] text-gray-500 tabular-nums leading-relaxed">
                        Rentang valid: <strong class="text-gray-700"><?= formatRupiah((int)$buyerCounterRules['min_allowed']) ?></strong> s/d <strong class="text-gray-700"><?= formatRupiah((int)$buyerCounterRules['max_allowed']) ?></strong> (kelipatan Rp 1.000, tanpa angka perak).
                    </p>

                    <!-- Feedback Error Inline + Tombol Auto-Bulatkan Perak -->
                    <div id="buyer-counter-error-wrap" class="hidden rounded-md bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-800 space-y-1.5" role="alert">
                        <p id="buyer-counter-error-msg" class="font-medium leading-snug"></p>
                        <button
                            type="button"
                            id="btn-buyer-round-thousand"
                            class="hidden inline-flex items-center gap-1 px-2.5 py-1 rounded bg-white border border-rose-300 text-rose-800 hover:bg-rose-100 text-[11px] font-bold transition cursor-pointer">
                            Bulatkan ke Rp 0
                        </button>
                    </div>

                    <!-- Akses Cepat Penyesuaian Nominal -->
                    <div class="flex items-center justify-between gap-2 pt-0.5">
                        <span class="text-[11px] text-gray-500 shrink-0">Isi cepat</span>
                        <div id="buyer-counter-chips" class="flex flex-wrap justify-end gap-1.5">
                            <button type="button" data-counter-preset="mid"
                                class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition cursor-pointer tabular-nums">
                                Titik Tengah
                            </button>
                            <button type="button" data-counter-bump="10000"
                                class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition cursor-pointer tabular-nums">
                                +10rb
                            </button>
                            <button type="button" data-counter-bump="25000"
                                class="min-h-[30px] px-2.5 py-1 rounded border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-gray-700 transition cursor-pointer tabular-nums">
                                +25rb
                            </button>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="pt-3 border-t border-gray-200 flex items-center justify-end gap-2">
                <button
                    type="button"
                    class="close-dialog min-h-[40px] px-4 py-2 border border-gray-300 rounded-md text-xs font-bold text-[#272727] bg-white hover:bg-gray-100 transition cursor-pointer">
                    Batal
                </button>
                <button
                    type="button"
                    id="submit-harga-baru"
                    <?= $buyerCounterRules['can_counter'] ? '' : 'disabled' ?>
                    class="min-h-[40px] px-4 py-2 bg-brand-yellow rounded-md text-[#272727] text-xs font-bold hover:brightness-95 active:scale-[0.98] disabled:opacity-45 transition cursor-pointer">
                    Kirim Tawaran Baru
                </button>
            </div>
        </div>
    </dialog>

    <!-- Dialog Modal: Konfirmasi Batalkan / Tolak -->
    <dialog id="modal-konfirmasi-aksi" aria-labelledby="modal-konfirmasi-title" class="p-6 bg-white rounded-md border border-gray-300 shadow-2xl w-[calc(100%-2rem)] max-w-sm backdrop:bg-black/40">
        <div class="space-y-4">
            <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
                <h3 id="modal-konfirmasi-title" class="text-base font-bold text-[#272727]">Konfirmasi Aksi</h3>
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="text-[#52525B] hover:text-[#272727] p-1 font-bold text-lg cursor-pointer" aria-label="Tutup dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <p id="modal-konfirmasi-desc" class="text-xs text-[#52525B] leading-relaxed"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="px-4 py-2 min-h-[40px] border border-gray-300 rounded-sm text-xs font-bold text-[#272727] hover:bg-gray-100 transition cursor-pointer">
                    Batal
                </button>
                <button type="button" id="btn-konfirmasi-ya" class="px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition cursor-pointer">
                    Ya, Lanjutkan
                </button>
            </div>
        </div>
    </dialog>

    <!-- Notifikasi Toast Interaktif -->
    <div id="toast-msg" class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm" role="status" aria-live="polite">
        <div class="flex items-center gap-2">
            <i class="ph ph-check-circle text-brand-yellow text-base" aria-hidden="true"></i>
            <span id="toast-text">Status diperbarui</span>
        </div>
    </div>

    <!-- Footer Standar Loot-E -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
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
                            if (cooldownBtnTimer) {
                                cooldownBtnTimer.textContent = m + ':' + s;
                            }
                            if (remaining === 0 && cooldownBtn) {
                                const link = document.createElement('a');
                                link.href = cooldownBtn.getAttribute('data-reoffer-url') || 'nego_buyer.php';
                                link.className = 'bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]';
                                link.innerHTML = '<i class="ph ph-tag text-sm" aria-hidden="true"></i> Ajukan Penawaran Baru';
                                cooldownBtn.replaceWith(link);
                            }
                        }, 1000);
                    }
                }
            }

            const modalHargaBaru = document.getElementById('modal-harga-baru');
            const modalKonfirmasi = document.getElementById('modal-konfirmasi-aksi');
            const modalKonfirmasiTitle = document.getElementById('modal-konfirmasi-title');
            const modalKonfirmasiDesc = document.getElementById('modal-konfirmasi-desc');
            const btnKonfirmasiYa = document.getElementById('btn-konfirmasi-ya');
            const btnAjukanBaru = document.getElementById('btn-ajukan-harga-baru');
            const btnTerima = document.getElementById('btn-terima-checkout');
            const btnBatalkan = document.getElementById('btn-batalkan-penawaran');
            const btnTolak = document.getElementById('btn-tolak-penawaran');
            const submitHargaBaru = document.getElementById('submit-harga-baru');
            const inputHargaBaru = document.getElementById('input-harga-baru');
            const buyerErrorWrap = document.getElementById('buyer-counter-error-wrap');
            const buyerErrorMsg = document.getElementById('buyer-counter-error-msg');
            const btnBuyerRound = document.getElementById('btn-buyer-round-thousand');
            const closeButtons = document.querySelectorAll('.close-dialog');
            const buyerCounterCfg = <?= json_encode([
                'step'            => (int)$buyerCounterRules['step'],
                'minAllowed'      => (int)$buyerCounterRules['min_allowed'],
                'maxAllowed'      => (int)$buyerCounterRules['max_allowed'],
                'lastBuyerOffer'  => (int)$buyerCounterRules['last_buyer_offer'],
                'lastSellerOffer' => (int)$buyerCounterRules['last_seller_offer'],
                'suggested'       => (int)$buyerCounterRules['suggested'],
                'canCounter'      => (bool)$buyerCounterRules['can_counter'],
            ], JSON_UNESCAPED_UNICODE) ?>;
            const toast = document.getElementById('toast-msg');
            const toastText = document.getElementById('toast-text');
            let toastTimer = null;
            let pendingConfirmAction = null;

            function formatAngkaID(num) {
                return Math.max(0, Math.round(num)).toLocaleString('id-ID');
            }

            function parseNominalInput(str) {
                const digits = String(str || '').replace(/[^0-9]/g, '');
                return digits ? parseInt(digits, 10) : 0;
            }

            function validateBuyerCounterInput(showErrors) {
                if (!inputHargaBaru || !buyerCounterCfg.canCounter) return { valid: false, nominal: 0 };
                const nominal = parseNominalInput(inputHargaBaru.value);
                let err = '';
                let roundSuggestion = 0;

                if (!nominal) {
                    err = 'Masukkan nominal tawaran baru.';
                } else if (nominal % buyerCounterCfg.step !== 0) {
                    const rounded = Math.min(
                        buyerCounterCfg.maxAllowed,
                        Math.max(buyerCounterCfg.minAllowed, Math.round(nominal / buyerCounterCfg.step) * buyerCounterCfg.step)
                    );
                    roundSuggestion = rounded;
                    err = 'Nominal tidak boleh mengandung angka perak (wajib kelipatan Rp 1.000).';
                } else if (nominal < buyerCounterCfg.minAllowed) {
                    err = 'Tidak boleh sama atau di bawah tawaran terakhirmu (Rp ' + formatAngkaID(buyerCounterCfg.lastBuyerOffer) + '). Minimal Rp ' + formatAngkaID(buyerCounterCfg.minAllowed) + '.';
                } else if (nominal > buyerCounterCfg.maxAllowed) {
                    err = 'Nominal sudah mencapai tawaran penjual (Rp ' + formatAngkaID(buyerCounterCfg.lastSellerOffer) + '). Maksimal Rp ' + formatAngkaID(buyerCounterCfg.maxAllowed) + ', atau klik Terima & Checkout.';
                }

                if (buyerErrorWrap && buyerErrorMsg) {
                    if (showErrors && err) {
                        buyerErrorMsg.textContent = err;
                        buyerErrorWrap.classList.remove('hidden');
                        if (btnBuyerRound) {
                            if (roundSuggestion > 0) {
                                btnBuyerRound.textContent = 'Bulatkan ke Rp ' + formatAngkaID(roundSuggestion);
                                btnBuyerRound.dataset.target = String(roundSuggestion);
                                btnBuyerRound.classList.remove('hidden');
                            } else {
                                btnBuyerRound.classList.add('hidden');
                            }
                        }
                    } else {
                        buyerErrorWrap.classList.add('hidden');
                        if (btnBuyerRound) btnBuyerRound.classList.add('hidden');
                    }
                }

                return { valid: !err, nominal: nominal };
            }

            function setBuyerCounterValue(val) {
                if (!inputHargaBaru) return;
                inputHargaBaru.value = val > 0 ? formatAngkaID(val) : '';
                validateBuyerCounterInput(true);
            }

            function showToast(message) {
                if (!toast || !toastText) return;
                toastText.textContent = message;
                toast.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 3500);
            }

            if (btnAjukanBaru && modalHargaBaru) {
                btnAjukanBaru.addEventListener('click', function() {
                    if (inputHargaBaru && buyerCounterCfg.canCounter) {
                        inputHargaBaru.value = formatAngkaID(buyerCounterCfg.suggested);
                        validateBuyerCounterInput(false);
                    }
                    modalHargaBaru.showModal();
                    if (inputHargaBaru && buyerCounterCfg.canCounter) {
                        inputHargaBaru.focus();
                        inputHargaBaru.select();
                    }
                });
                modalHargaBaru.addEventListener('click', function(e) {
                    if (e.target === modalHargaBaru) modalHargaBaru.close();
                });
            }

            if (inputHargaBaru) {
                inputHargaBaru.addEventListener('input', function() {
                    const num = parseNominalInput(this.value);
                    this.value = num > 0 ? formatAngkaID(num) : '';
                    validateBuyerCounterInput(true);
                });
            }

            if (btnBuyerRound) {
                btnBuyerRound.addEventListener('click', function() {
                    const target = parseInt(this.dataset.target || '0', 10);
                    if (target > 0) setBuyerCounterValue(target);
                });
            }

            document.querySelectorAll('[data-counter-preset="mid"]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    setBuyerCounterValue(buyerCounterCfg.suggested);
                });
            });

            document.querySelectorAll('[data-counter-bump]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const bump = parseInt(this.getAttribute('data-counter-bump') || '0', 10);
                    const base = parseNominalInput(inputHargaBaru ? inputHargaBaru.value : '') || buyerCounterCfg.lastBuyerOffer;
                    const snapped = Math.round((base + bump) / buyerCounterCfg.step) * buyerCounterCfg.step;
                    const clamped = Math.min(buyerCounterCfg.maxAllowed, Math.max(buyerCounterCfg.minAllowed, snapped));
                    setBuyerCounterValue(clamped);
                });
            });

            closeButtons.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    if (modalHargaBaru && modalHargaBaru.open) modalHargaBaru.close();
                });
            });

            document.querySelectorAll('[data-close-dialog]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const targetId = this.getAttribute('data-close-dialog');
                    const dlg = targetId ? document.getElementById(targetId) : null;
                    if (dlg && dlg.open) dlg.close();
                });
            });

            if (modalKonfirmasi) {
                modalKonfirmasi.addEventListener('click', function(e) {
                    const rect = modalKonfirmasi.getBoundingClientRect();
                    const outside = e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom;
                    if (outside) modalKonfirmasi.close();
                });
            }

            function submitNegoAction(action, extraFields) {
                const negoId = <?= (int)($negoRow['id'] ?? 0) ?>;
                if (!negoId) {
                    showToast('Sesi negosiasi belum tersimpan di database.');
                    return;
                }
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'status_negosiasi.php?id=' + negoId;
                form.className = 'hidden';

                const fields = Object.assign({
                    csrf_token: <?= json_encode($csrfNego, JSON_UNESCAPED_UNICODE) ?>,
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

            if (submitHargaBaru && inputHargaBaru && modalHargaBaru) {
                submitHargaBaru.addEventListener('click', function() {
                    const res = validateBuyerCounterInput(true);
                    if (!res.valid) {
                        inputHargaBaru.focus();
                        return;
                    }
                    submitHargaBaru.disabled = true;
                    modalHargaBaru.close();
                    submitNegoAction('ajukan_harga_baru', { nominal: String(res.nominal) });
                });
            }

            if (btnTerima) {
                btnTerima.addEventListener('click', function() {
                    btnTerima.disabled = true;
                    submitNegoAction('terima_tawaran');
                });
            }

            if (btnBatalkan && modalKonfirmasi) {
                btnBatalkan.addEventListener('click', function() {
                    pendingConfirmAction = 'batalkan_penawaran';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Batalkan Penawaran';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Yakin ingin membatalkan penawaran ini? Kamu dapat langsung mengajukan penawaran baru setelahnya tanpa masa jeda.';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Batalkan Penawaran';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-[#DC2626] rounded-sm text-white text-xs font-bold hover:bg-[#B91C1C] transition cursor-pointer';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnTolak && modalKonfirmasi) {
                btnTolak.addEventListener('click', function() {
                    pendingConfirmAction = 'tolak_penawaran';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Tolak Penawaran';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Yakin ingin menolak penawaran balik dari penjual ini?';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Tolak Penawaran';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-[#DC2626] rounded-sm text-white text-xs font-bold hover:bg-[#B91C1C] transition cursor-pointer';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnKonfirmasiYa && modalKonfirmasi) {
                btnKonfirmasiYa.addEventListener('click', function() {
                    if (!pendingConfirmAction) return;
                    btnKonfirmasiYa.disabled = true;
                    modalKonfirmasi.close();
                    submitNegoAction(pendingConfirmAction);
                });
            }

            const initialNegoFlash = <?= json_encode($negoFlashMessage, JSON_UNESCAPED_UNICODE) ?>;
            if (initialNegoFlash) {
                showToast(initialNegoFlash);
            }
        })();
    </script>
</body>

</html>
