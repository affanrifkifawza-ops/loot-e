<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";
require_once LOOTE_ROOT . "/includes/review_handler.php";

if (!isLoggedIn()) {
    $redirectUrl = "detail_produk.php" . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header("Location: login.php?redirect=" . urlencode($redirectUrl));
    exit;
}

$currentUser = getCurrentUser();
$navActivePage = 'categories';

if (empty($_SESSION['csrf_checkout'])) {
    $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
}
$csrfCheckout = $_SESSION['csrf_checkout'];

$checkoutFlashMessage = '';
if (!empty($_SESSION['checkout_flash']) && is_array($_SESSION['checkout_flash'])) {
    $checkoutFlashMessage = trim((string)($_SESSION['checkout_flash']['message'] ?? ''));
    unset($_SESSION['checkout_flash']);
}

$productId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : null;
$produk = null;
$idProduk = 0;
$productPhotos = [];
$relatedProducts = [];
$reviews = [];
$sellerStats = [
    'produk_aktif'      => 0,
    'produk_terjual'    => 0,
    'rating_toko'       => null,
    'total_ulasan_toko' => 0,
];
$negoDailyUsed         = 0;
$negoLastRejectedOffer = 0;
$negoCooldownMin       = 0;

try {
    $db = getDbConnection();
    ensureProfileSchemaColumns($db);

    // POST Handler: Ajukan Penawaran Harga (Negosiasi)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajukan_nego') {
        if (hasRole('admin')) {
            header("Location: admin/produk.php");
            exit;
        }
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $reqProdId   = isset($_POST['produk_id']) && is_numeric($_POST['produk_id']) ? (int)$_POST['produk_id'] : 0;
        $nominal     = isset($_POST['nominal']) && is_numeric($_POST['nominal']) ? (int)$_POST['nominal'] : 0;
        $qty         = isset($_POST['qty']) && is_numeric($_POST['qty']) ? max(1, (int)$_POST['qty']) : 1;
        $catatanRaw  = trim((string)($_POST['catatan'] ?? ''));
        $catatan     = $catatanRaw !== '' ? mb_substr($catatanRaw, 0, 255) : null;
        $userId      = (int)$currentUser['id'];
        $redirectBack = 'detail_produk.php' . ($reqProdId > 0 ? '?id=' . $reqProdId : '');

        if (!hash_equals($csrfCheckout, $postedToken)) {
            $_SESSION['checkout_flash'] = ['message' => 'Sesi form tidak valid. Silakan muat ulang halaman.'];
            header('Location: ' . $redirectBack);
            exit;
        }

        $stmtCheckProd = $db->prepare("
            SELECT id, id_penjual, harga, stok, status_produk, bisa_nego
            FROM produk
            WHERE id = ?
            LIMIT 1
        ");
        $stmtCheckProd->execute([$reqProdId]);
        $prodRow = $stmtCheckProd->fetch();

        if (!$prodRow) {
            $_SESSION['checkout_flash'] = ['message' => 'Produk tidak ditemukan.'];
            header('Location: search.php');
            exit;
        }
        if ((int)$prodRow['id_penjual'] === $userId) {
            $_SESSION['checkout_flash'] = ['message' => 'Anda tidak dapat menawar produk milik sendiri (BR-01).'];
            header('Location: ' . $redirectBack);
            exit;
        }
        if ((int)$prodRow['bisa_nego'] !== 1) {
            $_SESSION['checkout_flash'] = ['message' => 'Produk ini tidak mengaktifkan fitur negosiasi.'];
            header('Location: ' . $redirectBack);
            exit;
        }
        if ((string)$prodRow['status_produk'] !== 'tersedia' || (int)$prodRow['stok'] <= 0) {
            $_SESSION['checkout_flash'] = ['message' => 'Produk sedang tidak tersedia atau stok habis.'];
            header('Location: ' . $redirectBack);
            exit;
        }
        if ($qty > (int)$prodRow['stok']) {
            $_SESSION['checkout_flash'] = ['message' => 'Jumlah unit melebihi sisa stok tersedia (' . (int)$prodRow['stok'] . ').'];
            header('Location: ' . $redirectBack);
            exit;
        }

        $hargaAsliProd = (int)$prodRow['harga'];
        $baseNegoRules = hitungAturanNego($hargaAsliProd);
        $negoStep      = (int)$baseNegoRules['step'];
        $minWajar      = (int)$baseNegoRules['base_min'];
        $maxWajar      = (int)$baseNegoRules['max_valid'];

        if ($nominal < $minWajar || $nominal > $maxWajar || $nominal >= $hargaAsliProd) {
            $_SESSION['checkout_flash'] = [
                'message' => 'Nominal tawaran harus antara ' . formatRupiah($minWajar) . ' hingga ' . formatRupiah($maxWajar) . '.'
            ];
            header('Location: ' . $redirectBack);
            exit;
        }
        if ($nominal % $negoStep !== 0) {
            $_SESSION['checkout_flash'] = [
                'message' => 'Nominal tawaran tidak sesuai opsi harga yang tersedia. Pilih nominal melalui pemilih harga.'
            ];
            header('Location: ' . $redirectBack);
            exit;
        }

        // Cek sesi aktif (maks 1 sesi aktif per pembeli per produk)
        $stmtActive = $db->prepare("
            SELECT id
            FROM negosiasi
            WHERE id_pembeli = ? AND id_produk = ? AND status IN ('pending', 'counter_offer')
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmtActive->execute([$userId, $reqProdId]);
        $activeId = $stmtActive->fetchColumn();
        if ($activeId) {
            $_SESSION['nego_flash'] = ['message' => 'Kamu sudah memiliki sesi negosiasi aktif untuk produk ini.'];
            header('Location: status_negosiasi.php?id=' . (int)$activeId);
            exit;
        }

        // Cek batas harian (maks 3x per hari, status 'gagal' tidak memotong kuota)
        $stmtDaily = $db->prepare("
            SELECT COUNT(*)
            FROM negosiasi
            WHERE id_pembeli = ? AND id_produk = ? AND DATE(created_at) = CURDATE() AND status <> 'gagal'
        ");
        $stmtDaily->execute([$userId, $reqProdId]);
        if ((int)$stmtDaily->fetchColumn() >= 3) {
            $_SESSION['checkout_flash'] = ['message' => 'Batas maksimal 3x pengajuan negosiasi per hari untuk produk ini telah tercapai.'];
            header('Location: ' . $redirectBack);
            exit;
        }

        // Cek cooldown 30 menit & kenaikan tawaran pasca 'ditolak'
        // Hitung selisih waktu langsung di MySQL agar bebas perbedaan timezone PHP vs MySQL
        $stmtRejected = $db->prepare("
            SELECT TIMESTAMPDIFF(SECOND, n.updated_at, NOW()) AS elapsed_detik,
                   (
                       SELECT rn.harga
                       FROM riwayat_negosiasi rn
                       WHERE rn.id_negosiasi = n.id AND rn.pengirim_tawaran = 'pembeli'
                       ORDER BY rn.waktu DESC, rn.id DESC
                       LIMIT 1
                   ) AS last_buyer_offer
            FROM negosiasi n
            WHERE n.id_pembeli = ? AND n.id_produk = ? AND n.status = 'ditolak'
            ORDER BY n.updated_at DESC, n.id DESC
            LIMIT 1
        ");
        $stmtRejected->execute([$userId, $reqProdId]);
        $rejectedRow = $stmtRejected->fetch();
        if ($rejectedRow) {
            $elapsedSec = max(0, (int)($rejectedRow['elapsed_detik'] ?? 1800));
            $sisaDetik  = min(1800, max(0, 1800 - $elapsedSec));
            if ($sisaDetik > 0) {
                $sisaMenit = max(1, min(30, (int)ceil($sisaDetik / 60)));
                $_SESSION['checkout_flash'] = ['message' => 'Penawaran sebelumnya baru ditolak. Tunggu ' . $sisaMenit . ' menit lagi sebelum menawar ulang.'];
                header('Location: ' . $redirectBack);
                exit;
            }
            $lastBuyerOffer = (int)($rejectedRow['last_buyer_offer'] ?? 0);
            if ($lastBuyerOffer > 0) {
                $afterRejectRules = hitungAturanNego($hargaAsliProd, $lastBuyerOffer);
                if (!$afterRejectRules['can_offer']) {
                    $_SESSION['checkout_flash'] = [
                        'message' => 'Tawaran sebelumnya (' . formatRupiah($lastBuyerOffer) . ') sudah mendekati harga asli dan tidak dapat dinaikkan lagi di bawah harga produk. Silakan beli langsung.'
                    ];
                    header('Location: ' . $redirectBack);
                    exit;
                }
                if ($nominal < (int)$afterRejectRules['effective_min']) {
                    $_SESSION['checkout_flash'] = [
                        'message' => 'Tawaran baru pasca penolakan minimal ' . formatRupiah((int)$afterRejectRules['effective_min']) . ' (naik minimal ' . formatRupiah((int)$afterRejectRules['min_raise']) . ' dari tawaran sebelumnya ' . formatRupiah($lastBuyerOffer) . ').'
                    ];
                    header('Location: ' . $redirectBack);
                    exit;
                }
            }
        }

        $db->beginTransaction();
        try {
            $stmtInsertNego = $db->prepare("
                INSERT INTO negosiasi (id_pembeli, id_produk, kuantitas, harga_deal, status, batas_waktu)
                VALUES (?, ?, ?, NULL, 'pending', DATE_ADD(NOW(), INTERVAL 30 MINUTE))
            ");
            $stmtInsertNego->execute([$userId, $reqProdId, $qty]);
            $newNegoId = (int)$db->lastInsertId();

            $stmtInsertRiwayat = $db->prepare("
                INSERT INTO riwayat_negosiasi (id_negosiasi, pengirim_tawaran, harga, catatan)
                VALUES (?, 'pembeli', ?, ?)
            ");
            $stmtInsertRiwayat->execute([$newNegoId, $nominal, $catatan]);

            $db->commit();
            $_SESSION['nego_flash'] = ['message' => 'Penawaran harga berhasil dikirim ke penjual.'];
            header('Location: status_negosiasi.php?id=' . $newNegoId);
            exit;
        } catch (Throwable $txErr) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $_SESSION['checkout_flash'] = ['message' => 'Gagal mengirim penawaran. Silakan coba lagi.'];
            header('Location: ' . $redirectBack);
            exit;
        }
    }

    $sqlBase = "
        SELECT p.*, k.nama_kategori, u.nama AS nama_penjual, u.alamat AS alamat_penjual, u.foto_profil AS foto_penjual, u.is_verified AS penjual_verified
        FROM produk p
        JOIN kategori k ON p.id_kategori = k.id
        JOIN pengguna u ON p.id_penjual = u.id
    ";
    if ($productId !== null) {
        $stmt = $db->prepare($sqlBase . " WHERE p.id = ? LIMIT 1");
        $stmt->execute([$productId]);
        $produk = $stmt->fetch() ?: null;
    } else {
        $produk = $db->query($sqlBase . " WHERE p.status_produk = 'tersedia' AND p.stok > 0 ORDER BY p.id ASC LIMIT 1")->fetch() ?: null;
    }

    if ($produk) {
        $idProduk  = (int)$produk['id'];
        $idPenjual = (int)$produk['id_penjual'];

        $stmtPhotos = $db->prepare("
            SELECT path_foto
            FROM produk_foto
            WHERE id_produk = ?
            ORDER BY urutan ASC, id ASC
        ");
        $stmtPhotos->execute([$idProduk]);
        foreach ($stmtPhotos->fetchAll(PDO::FETCH_COLUMN) as $photoPath) {
            $cleanPath = trim((string)$photoPath);
            if ($cleanPath !== '') {
                $productPhotos[] = $cleanPath;
            }
        }
        // Fallback untuk produk lama yang hanya menyimpan foto di kolom produk.foto
        if (empty($productPhotos) && !empty($produk['foto'])) {
            $legacyPath = trim((string)$produk['foto']);
            if ($legacyPath !== '') {
                $productPhotos[] = $legacyPath;
            }
        }

        $stmtRel = $db->prepare("
            SELECT p.id, p.nama_produk, p.foto, p.harga, p.kondisi, p.stok,
                   p.bisa_nego, p.bisa_barter, k.nama_kategori,
                   u.nama AS nama_penjual, u.alamat AS alamat_penjual, u.foto_profil AS foto_penjual, u.is_verified AS penjual_verified,
                   (SELECT AVG(rating) FROM ulasan WHERE id_produk = p.id) AS avg_rating,
                   (SELECT COUNT(*) FROM ulasan WHERE id_produk = p.id) AS total_reviews
            FROM produk p
            JOIN kategori k ON p.id_kategori = k.id
            JOIN pengguna u ON p.id_penjual = u.id
            WHERE p.status_produk = 'tersedia' AND p.stok > 0 AND p.id != ?
            ORDER BY (p.id_kategori = ?) DESC, p.id DESC
            LIMIT 4
        ");
        $stmtRel->execute([$idProduk, (int)$produk['id_kategori']]);
        $relatedProducts = $stmtRel->fetchAll();

        $stmtRev = $db->prepare("
            SELECT ul.id, ul.rating, ul.komentar, ul.foto_ulasan, ul.created_at, pb.nama AS nama_pembeli, pb.foto_profil AS foto_pembeli
            FROM ulasan ul
            JOIN pesanan ps ON ul.id_pesanan = ps.id
            JOIN pengguna pb ON ps.id_pembeli = pb.id
            WHERE ul.id_produk = ?
            ORDER BY ul.created_at DESC, ul.id DESC
        ");
        $stmtRev->execute([$idProduk]);
        $reviews = $stmtRev->fetchAll();

        $stmtSeller = $db->prepare("
            SELECT
                (SELECT COUNT(*) FROM produk WHERE id_penjual = ? AND status_produk = 'tersedia' AND stok > 0) AS produk_aktif,
                (SELECT COALESCE(SUM(dp.kuantitas), 0)
                 FROM detail_pesanan dp
                 JOIN pesanan ps ON dp.id_pesanan = ps.id
                 JOIN produk pr ON dp.id_produk = pr.id
                 WHERE pr.id_penjual = ? AND ps.status_pesanan = 'selesai') AS produk_terjual,
                (SELECT AVG(ul.rating)
                 FROM ulasan ul
                 JOIN produk pr ON ul.id_produk = pr.id
                 WHERE pr.id_penjual = ?) AS rating_toko,
                (SELECT COUNT(ul.id)
                 FROM ulasan ul
                 JOIN produk pr ON ul.id_produk = pr.id
                 WHERE pr.id_penjual = ?) AS total_ulasan_toko
        ");
        $stmtSeller->execute([$idPenjual, $idPenjual, $idPenjual, $idPenjual]);
        $sellerStats = $stmtSeller->fetch() ?: $sellerStats;

        if ((int)$currentUser['id'] !== $idPenjual && (int)$produk['bisa_nego'] === 1) {
            $stmtNegoDailyView = $db->prepare("
                SELECT COUNT(*)
                FROM negosiasi
                WHERE id_pembeli = ? AND id_produk = ? AND DATE(created_at) = CURDATE() AND status <> 'gagal'
            ");
            $stmtNegoDailyView->execute([(int)$currentUser['id'], $idProduk]);
            $negoDailyUsed = (int)$stmtNegoDailyView->fetchColumn();

            $stmtNegoRejView = $db->prepare("
                SELECT TIMESTAMPDIFF(SECOND, n.updated_at, NOW()) AS elapsed_detik,
                       (
                           SELECT rn.harga
                           FROM riwayat_negosiasi rn
                           WHERE rn.id_negosiasi = n.id AND rn.pengirim_tawaran = 'pembeli'
                           ORDER BY rn.waktu DESC, rn.id DESC
                           LIMIT 1
                       ) AS last_buyer_offer
                FROM negosiasi n
                WHERE n.id_pembeli = ? AND n.id_produk = ? AND n.status = 'ditolak'
                ORDER BY n.updated_at DESC, n.id DESC
                LIMIT 1
            ");
            $stmtNegoRejView->execute([(int)$currentUser['id'], $idProduk]);
            $rejViewRow = $stmtNegoRejView->fetch();
            if ($rejViewRow) {
                $negoLastRejectedOffer = (int)($rejViewRow['last_buyer_offer'] ?? 0);
                $elapsedSecView = max(0, (int)($rejViewRow['elapsed_detik'] ?? 1800));
                $sisaDetikView  = min(1800, max(0, 1800 - $elapsedSecView));
                if ($sisaDetikView > 0) {
                    $negoCooldownMin = max(1, min(30, (int)ceil($sisaDetikView / 60)));
                }
            }
        }
    }
} catch (PDOException $e) {
    $produk = null;
    $productPhotos = [];
    $relatedProducts = [];
    $reviews = [];
}

if (!$produk) {
    header("Location: search.php");
    exit;
}

$idProduk        = (int)$produk['id'];
$namaProduk      = $produk['nama_produk'];
$kategoriNama    = $produk['nama_kategori'];
$kondisiProduk   = $produk['kondisi'];
$hargaProduk     = (int)$produk['harga'];
$stokProduk      = (int)$produk['stok'];
$statusProduk    = $produk['status_produk'];
$bisaNego        = (int)$produk['bisa_nego'] === 1;
$bisaBarter      = (int)$produk['bisa_barter'] === 1;
$namaPenjual     = $produk['nama_penjual'];
$alamatPenjual   = formatAlamatRingkas($produk['alamat_penjual'] ?? '');
$penjualVerified = (int)($produk['penjual_verified'] ?? 0) === 1;
$isOwnProduct    = ($currentUser['id'] === (int)$produk['id_penjual']); // BR-01

// Produk draft belum dipublikasikan sehingga hanya dapat dilihat pemilik atau admin
if ($statusProduk === 'draft' && !$isOwnProduct && ($currentUser['peran'] ?? 'user') !== 'admin') {
    header("Location: search.php");
    exit;
}

// shortcut: estimasi rentang referensi pasar berbasis ±12% harga produk karena belum ada tabel harga pasar, ganti dengan query referensi saat tersedia
$refStep     = $hargaProduk >= 2000000 ? 50000 : ($hargaProduk >= 500000 ? 25000 : ($hargaProduk >= 100000 ? 10000 : 1000));
$refHargaMin = max($refStep, (int)(round(($hargaProduk * 0.88) / $refStep) * $refStep));
$refHargaMax = max($refHargaMin + $refStep, (int)(round(($hargaProduk * 1.12) / $refStep) * $refStep));
if ($hargaProduk < $refHargaMin) {
    $marketStatusLabel = 'Di bawah pasar';
    $marketStatusClass = 'bg-emerald-100 text-emerald-800';
} elseif ($hargaProduk > $refHargaMax) {
    $marketStatusLabel = 'Di atas pasar';
    $marketStatusClass = 'bg-amber-100 text-amber-900';
} else {
    $marketStatusLabel = 'Sesuai pasar';
    $marketStatusClass = 'bg-emerald-100 text-emerald-800';
}

$negoRemainingQuota = max(0, 3 - $negoDailyUsed);
$negoRules          = hitungAturanNego($hargaProduk, $negoLastRejectedOffer);
$defaultTawaran     = (int)$negoRules['default_offer'];

$totalUlasan = count($reviews);
$avgRating   = $totalUlasan > 0 ? array_sum(array_column($reviews, 'rating')) / $totalUlasan : 0.0;
$ratingCounts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$puasCount    = 0;
foreach ($reviews as $rev) {
    $star = (int)$rev['rating'];
    if (isset($ratingCounts[$star])) {
        $ratingCounts[$star]++;
    }
    if ($star >= 4) {
        $puasCount++;
    }
}
$puasPct = $totalUlasan > 0 ? (int)round(($puasCount / $totalUlasan) * 100) : 0;

$parsedDeskripsi = parseDeskripsiProduk($produk['deskripsi'] ?? '');
$labelRiwayatMap = [
    'fisik'       => 'Kondisi Fisik',
    'fungsi'      => 'Fungsi',
    'lama_pakai'  => 'Lama Pemakaian',
    'servis'      => 'Riwayat Servis',
    'minus'       => 'Minus / Defect',
    'kelengkapan' => 'Kelengkapan',
];

// Susun maks 4 poin ringkasan unit dari data riwayat/spesifikasi asli untuk mengisi ruang setelah banner harga dipersingkat
$quickHighlights = [];
$riwayatOrder = ['kelengkapan', 'fisik', 'lama_pakai', 'minus', 'fungsi', 'servis'];
foreach ($riwayatOrder as $key) {
    if (!empty($parsedDeskripsi['riwayat'][$key])) {
        $quickHighlights[] = [
            'label' => $labelRiwayatMap[$key] ?? ucwords(str_replace('_', ' ', $key)),
            'value' => $parsedDeskripsi['riwayat'][$key],
        ];
    }
    if (count($quickHighlights) >= 4) {
        break;
    }
}
if (count($quickHighlights) < 4 && !empty($parsedDeskripsi['spesifikasi'])) {
    foreach ($parsedDeskripsi['spesifikasi'] as $spec) {
        $quickHighlights[] = [
            'label' => $spec['label'],
            'value' => $spec['nilai'],
        ];
        if (count($quickHighlights) >= 4) {
            break;
        }
    }
}
if (empty($quickHighlights)) {
    $opsiList = ['Beli Langsung'];
    if ($bisaNego) $opsiList[] = 'Nego';
    if ($bisaBarter) $opsiList[] = 'Barter';
    $quickHighlights = [
        ['label' => 'Kondisi', 'value' => $kondisiProduk],
        ['label' => 'Kategori', 'value' => $kategoriNama],
        ['label' => 'Stok Tersedia', 'value' => $stokProduk . ' Unit'],
        ['label' => 'Opsi Transaksi', 'value' => implode(', ', $opsiList)],
    ];
}
$detailTargetTab = !empty($parsedDeskripsi['riwayat'])
    ? 'panel-riwayat'
    : (!empty($parsedDeskripsi['spesifikasi']) ? 'panel-spesifikasi' : 'panel-deskripsi');

$inisialPenjual = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $namaPenjual), 0, 2) ?: 'LE');
$fotoPenjual    = resolveFotoProfil($produk['foto_penjual'] ?? null);
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars($namaProduk) ?> | Loot-E</title>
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

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        button:disabled {
            cursor: not-allowed;
        }

        .gallery-thumbs-scroll {
            scrollbar-width: thin;
            scrollbar-color: #D1D5DB transparent;
        }

        .loote-card {
            position: relative;
            transition: transform 200ms cubic-bezier(0.22, 1, 0.36, 1),
                box-shadow 200ms ease-out,
                border-color 200ms ease-out;
        }

        .loote-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--brand-yellow);
            transform: scaleX(0);
            transform-origin: left;
            transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
            z-index: 5;
        }

        .loote-card:hover {
            transform: translateY(-3px);
            border-color: #D1D5DB;
            box-shadow: 0 10px 22px -10px rgba(39, 39, 39, 0.12);
        }

        .loote-card:hover::before {
            transform: scaleX(1);
        }

        .loote-card .card-img-primary {
            transition: transform 240ms ease-out;
        }

        .loote-card:hover .card-img-primary {
            transform: scale(1.05);
        }

        .loote-card .card-hover-hint {
            opacity: 0;
            transform: translateY(6px);
            transition: opacity 180ms ease-out, transform 180ms ease-out;
        }

        .loote-card:hover .card-hover-hint {
            opacity: 1;
            transform: translateY(0);
        }

        /* Wheel Picker Modal Nego (selaras confirm_modal.php) */
        #modal-nego::backdrop {
            background: rgba(39, 39, 39, 0.55);
            backdrop-filter: blur(2px);
        }

        #modal-nego[open] {
            animation: negoModalIn 180ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes negoModalIn {
            from {
                opacity: 0;
                transform: translateY(8px) scale(0.98);
            }

            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .nego-drum-wrap {
            --nego-row-h: 36px;
            --nego-visible-rows: 3;
            height: calc(var(--nego-row-h) * var(--nego-visible-rows));
            perspective: 720px;
        }

        .nego-drum-viewport {
            height: 100%;
            mask-image: linear-gradient(to bottom, transparent 0%, rgba(0, 0, 0, 0.5) 22%, #000 38%, #000 62%, rgba(0, 0, 0, 0.5) 78%, transparent 100%);
            -webkit-mask-image: linear-gradient(to bottom, transparent 0%, rgba(0, 0, 0, 0.5) 22%, #000 38%, #000 62%, rgba(0, 0, 0, 0.5) 78%, transparent 100%);
            scrollbar-width: none;
            transform-style: preserve-3d;
        }

        .nego-drum-viewport::-webkit-scrollbar {
            display: none;
        }

        .nego-drum-viewport.is-dragging {
            cursor: grabbing !important;
            user-select: none;
            scroll-snap-type: none !important;
        }

        .nego-drum-spacer {
            height: var(--nego-row-h);
            flex: 0 0 auto;
        }

        .nego-drum-item {
            height: var(--nego-row-h);
            flex: 0 0 var(--nego-row-h);
            box-sizing: border-box;
            will-change: transform, opacity;
            transform-origin: center center;
        }

        .nego-drum-highlight {
            top: var(--nego-row-h);
            height: var(--nego-row-h);
        }

        @keyframes negoTickSettle {
            0% {
                transform: scale(1);
            }

            45% {
                transform: scale(1.03);
            }

            100% {
                transform: scale(1);
            }
        }

        .nego-tick-settle {
            animation: negoTickSettle 150ms cubic-bezier(0.22, 1, 0.36, 1);
        }

        @keyframes negoBarPulse {
            0% {
                transform: translateY(-50%) scaleY(0.75);
                opacity: 0.7;
            }

            50% {
                transform: translateY(-50%) scaleY(1.18);
                opacity: 1;
            }

            100% {
                transform: translateY(-50%) scaleY(1);
                opacity: 1;
            }
        }

        .nego-bar-hit {
            animation: negoBarPulse 180ms cubic-bezier(0.22, 1, 0.36, 1);
        }

        .nego-gauge-blocked {
            background-image: repeating-linear-gradient(-45deg,
                    rgba(225, 29, 72, 0.2),
                    rgba(225, 29, 72, 0.2) 4px,
                    rgba(225, 29, 72, 0.06) 4px,
                    rgba(225, 29, 72, 0.06) 8px);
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

    <!-- Header & Navigasi Utama dari components/navbar.php -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 space-y-6">
        <div class="bg-white border border-gray-200/80 rounded-lg px-2.5 py-1.5 shadow-2xs flex items-center justify-between gap-3">
            <nav aria-label="Breadcrumb" class="min-w-0 flex-1">
                <ol class="flex items-center flex-wrap gap-1 text-xs">
                    <li>
                        <a href="index.php" class="inline-flex items-center gap-1 px-2 py-1 rounded-md font-medium text-gray-600 hover:text-brand-dark hover:bg-gray-100 transition">
                            <i class="ph ph-house text-sm" aria-hidden="true"></i>
                            <span>Beranda</span>
                        </a>
                    </li>
                    <li aria-hidden="true" class="text-gray-300 flex items-center">
                        <i class="ph ph-caret-right text-[11px]"></i>
                    </li>
                    <li>
                        <a href="categories.php" class="px-2 py-1 rounded-md font-medium text-gray-600 hover:text-brand-dark hover:bg-gray-100 transition">
                            Kategori
                        </a>
                    </li>
                    <li aria-hidden="true" class="text-gray-300 flex items-center">
                        <i class="ph ph-caret-right text-[11px]"></i>
                    </li>
                    <li>
                        <a href="search.php?kategori=<?= (int)$produk['id_kategori'] ?>" class="px-2 py-1 rounded-md font-semibold text-gray-700 hover:text-brand-dark hover:bg-brand-yellow/25 transition">
                            <?= htmlspecialchars($kategoriNama, ENT_QUOTES, 'UTF-8') ?>
                        </a>
                    </li>
                    <li aria-hidden="true" class="text-gray-300 flex items-center">
                        <i class="ph ph-caret-right text-[11px]"></i>
                    </li>
                    <li class="px-1.5 py-1 font-semibold text-gray-900 truncate max-w-[180px] sm:max-w-[300px] md:max-w-[420px]" aria-current="page" title="<?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>
                    </li>
                </ol>
            </nav>
        </div>

        <!-- Baris Utama Produk: Galeri (Kiri) + Info & Harga (Tengah) + Info Penjual (Kanan) -->
        <section class="grid grid-cols-1 md:grid-cols-12 gap-5 items-start" aria-label="Informasi Utama Produk">

            <!-- Kolom 1: Foto Produk -->
            <?php
            $totalPhotos = count($productPhotos);
            $hasMultiplePhotos = $totalPhotos > 1;
            ?>
            <div class="md:col-span-12 lg:col-span-5 bg-white border border-gray-200/80 p-4 shadow-2xs">
                <div id="product-gallery" class="<?= $hasMultiplePhotos ? 'flex flex-col-reverse sm:flex-row gap-3' : '' ?>">
                    <?php if ($hasMultiplePhotos): ?>
                        <!-- Rail Pilihan Foto (Kiri di desktop, bawah di mobile) -->
                        <div class="sm:w-[72px] shrink-0 sm:relative">
                            <div
                                id="gallery-thumbs"
                                role="group"
                                aria-label="Pilihan foto produk"
                                class="flex flex-row sm:flex-col gap-2 overflow-x-auto sm:overflow-x-hidden sm:overflow-y-auto sm:absolute sm:inset-0 p-1 gallery-thumbs-scroll">
                                <?php foreach ($productPhotos as $idx => $photoPath): ?>
                                    <?php $isFirst = ($idx === 0); ?>
                                    <button
                                        type="button"
                                        class="gallery-thumb relative w-14 h-14 sm:w-16 sm:h-16 shrink-0 rounded-lg bg-[#FAFAFA] overflow-hidden p-1 transition cursor-pointer flex items-center justify-center <?= $isFirst ? 'border-2 border-brand-dark ring-2 ring-brand-yellow/70 opacity-100' : 'border border-gray-200 opacity-75 hover:opacity-100 hover:border-gray-400' ?>"
                                        data-index="<?= $idx ?>"
                                        data-src="<?= htmlspecialchars($photoPath, ENT_QUOTES, 'UTF-8') ?>"
                                        aria-label="Tampilkan foto <?= $idx + 1 ?> dari <?= $totalPhotos ?>"
                                        aria-pressed="<?= $isFirst ? 'true' : 'false' ?>">
                                        <img
                                            src="<?= htmlspecialchars($photoPath, ENT_QUOTES, 'UTF-8') ?>"
                                            alt="<?= htmlspecialchars($namaProduk . ' - foto ' . ($idx + 1), ENT_QUOTES, 'UTF-8') ?>"
                                            width="64"
                                            height="64"
                                            loading="lazy"
                                            class="w-full h-full object-cover rounded-md pointer-events-none" />
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Area Foto Utama -->
                    <div class="relative flex-1 min-w-0 aspect-square bg-[#FAFAFA] border border-gray-200/80 rounded-lg flex items-center justify-center p-5 sm:p-6 overflow-hidden">
                        <!-- Badge Kondisi -->
                        <span class="absolute top-3 left-3 z-10 <?= kondisiBadgeClasses($kondisiProduk) ?> text-xs font-bold px-2.5 py-1 rounded-md tracking-wide">
                            <?= htmlspecialchars($kondisiProduk, ENT_QUOTES, 'UTF-8') ?>
                        </span>

                        <?php if ($totalPhotos > 0): ?>
                            <img
                                id="gallery-main-img"
                                src="<?= htmlspecialchars($productPhotos[0], ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>"
                                width="600"
                                height="600"
                                fetchpriority="high"
                                class="w-full h-full object-contain transition-opacity duration-150" />

                            <!-- Status Memuat & Gagal Muat Foto -->
                            <div id="gallery-loading" class="hidden absolute inset-0 bg-[#FAFAFA]/80 flex items-center justify-center text-xs font-semibold text-gray-700" role="status" aria-live="polite">
                                Memuat foto...
                            </div>
                            <div id="gallery-error" class="hidden absolute inset-0 bg-[#FAFAFA] flex flex-col items-center justify-center text-center p-6" role="alert">
                                <i class="ph ph-image-broken text-4xl text-gray-400 mb-2" aria-hidden="true"></i>
                                <p class="text-xs font-semibold text-gray-800">Foto tidak dapat dimuat</p>
                                <p class="text-[11px] text-gray-500 mt-1">Pilih foto lain atau muat ulang halaman.</p>
                            </div>

                            <?php if ($hasMultiplePhotos): ?>
                                <!-- Navigasi Foto Sebelumnya & Berikutnya -->
                                <button
                                    type="button"
                                    id="btn-gallery-prev"
                                    disabled
                                    aria-label="Foto sebelumnya"
                                    class="absolute left-2.5 top-1/2 -translate-y-1/2 z-10 w-11 h-11 rounded-full bg-white/95 hover:bg-white border border-gray-200 text-gray-800 shadow-xs flex items-center justify-center transition cursor-pointer disabled:opacity-35 disabled:cursor-not-allowed">
                                    <i class="ph-bold ph-caret-left text-base" aria-hidden="true"></i>
                                </button>
                                <button
                                    type="button"
                                    id="btn-gallery-next"
                                    aria-label="Foto berikutnya"
                                    class="absolute right-2.5 top-1/2 -translate-y-1/2 z-10 w-11 h-11 rounded-full bg-white/95 hover:bg-white border border-gray-200 text-gray-800 shadow-xs flex items-center justify-center transition cursor-pointer disabled:opacity-35 disabled:cursor-not-allowed">
                                    <i class="ph-bold ph-caret-right text-base" aria-hidden="true"></i>
                                </button>

                                <!-- Indikator Urutan Foto -->
                                <span
                                    id="gallery-counter"
                                    aria-live="polite"
                                    class="absolute bottom-3 right-3 z-10 bg-white/95 border border-gray-200 text-gray-700 text-xs font-semibold px-2.5 py-1 rounded-full shadow-xs tabular-nums">
                                    1/<?= $totalPhotos ?>
                                </span>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="w-full h-full flex flex-col items-center justify-center text-center p-4">
                                <i class="ph <?= htmlspecialchars(kategoriIcon($kategoriNama)) ?> text-7xl text-gray-700 mb-2" aria-hidden="true"></i>
                                <p class="text-sm font-bold text-gray-800"><?= htmlspecialchars($namaProduk) ?></p>
                                <p class="text-xs text-gray-500 mt-1"><?= htmlspecialchars($kategoriNama) ?> &bull; <?= htmlspecialchars($kondisiProduk) ?></p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Kolom 2: Detail Produk, Harga, Banner Referensi Harga, Ringkasan Unit, dan Aksi -->
            <div class="md:col-span-12 lg:col-span-4 bg-white border border-gray-200/80 p-5 sm:p-6 space-y-4 shadow-2xs">
                <!-- Judul Produk -->
                <div>
                    <h1 id="produk-title" class="text-xl sm:text-2xl font-bold text-gray-900 leading-tight">
                        <?= htmlspecialchars($namaProduk) ?>
                    </h1>

                    <!-- Rating & Meta -->
                    <div class="flex flex-wrap items-center gap-1.5 mt-2 text-xs text-gray-500">
                        <?php if ($totalUlasan > 0): ?>
                            <div class="flex items-center gap-1 text-gray-900 font-semibold">
                                <i class="ph-fill ph-star text-amber-500 text-sm" aria-hidden="true"></i>
                                <span><?= number_format($avgRating, 1) ?></span>
                                <span class="text-gray-500 font-normal">(<?= $totalUlasan ?> ulasan)</span>
                            </div>
                        <?php else: ?>
                            <div class="flex items-center gap-1 text-gray-500 font-medium">
                                <i class="ph ph-star text-sm" aria-hidden="true"></i>
                                <span>Belum ada ulasan</span>
                            </div>
                        <?php endif; ?>
                        <span aria-hidden="true" class="text-gray-300">&bull;</span>
                        <span><?= htmlspecialchars($kategoriNama) ?></span>
                        <span class="<?= kondisiBadgeClasses($kondisiProduk) ?> text-[11px] font-bold px-2 py-0.5 rounded-md">
                            <?= htmlspecialchars($kondisiProduk, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                </div>

                <!-- Bagian Harga & Stok -->
                <div class="flex items-baseline justify-between gap-3 pt-2 border-t border-gray-100">
                    <span class="text-2xl sm:text-3xl font-extrabold text-gray-900 leading-tight tabular-nums">
                        <?= formatRupiah($hargaProduk) ?>
                    </span>
                    <span class="text-xs text-gray-500 font-medium shrink-0">
                        Stok: <span class="font-semibold text-gray-700"><?= $stokProduk ?></span>
                    </span>
                </div>

                <!-- Banner Referensi Harga (Minimalis, 2 baris agar angka tidak terpotong) -->
                <div class="bg-[#FFFDF5] border border-amber-200/80 rounded-lg px-3.5 py-2.5 space-y-1.5">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 text-[11px] font-medium text-amber-900">
                            <i class="ph-fill ph-tag text-amber-600 text-sm shrink-0" aria-hidden="true"></i>
                            <span>Referensi Harga Pasar</span>
                        </div>
                        <button
                            type="button"
                            id="btn-info-harga"
                            aria-expanded="false"
                            aria-controls="price-info-note"
                            aria-label="Penjelasan referensi harga pasar"
                            class="w-7 h-7 -mr-1 flex items-center justify-center rounded-md text-amber-900 hover:bg-amber-100 transition cursor-pointer shrink-0">
                            <i class="ph ph-info text-base" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-sm font-bold text-gray-900 tabular-nums">
                            <?= formatRupiah($refHargaMin) ?> - <?= formatRupiah($refHargaMax) ?>
                        </span>
                        <span id="market-status-badge" class="<?= htmlspecialchars($marketStatusClass) ?> text-[11px] font-semibold px-2 py-0.5 rounded-md shrink-0">
                            <?= htmlspecialchars($marketStatusLabel) ?>
                        </span>
                    </div>
                    <p id="price-info-note" class="hidden text-[11px] text-gray-600 leading-relaxed border-t border-amber-200/70 pt-2">
                        Estimasi kisaran harga pasar membantu kamu menilai kewajaran harga produk. Harga akhir tetap ditentukan oleh penjual.
                    </p>
                </div>

                <!-- Ringkasan Unit -->
                <div class="bg-gray-50/80 border border-gray-200/80 rounded-lg p-3.5 space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-xs font-bold text-gray-900">Ringkasan Unit</h2>
                        <button
                            type="button"
                            id="btn-lihat-detail-unit"
                            data-target="<?= htmlspecialchars($detailTargetTab) ?>"
                            class="text-[11px] font-semibold text-amber-800 hover:text-amber-950 transition cursor-pointer">
                            Lihat lengkap
                        </button>
                    </div>
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-2.5 text-xs">
                        <?php foreach ($quickHighlights as $item): ?>
                            <div class="min-w-0">
                                <dt class="text-[11px] text-gray-500"><?= htmlspecialchars($item['label']) ?></dt>
                                <dd class="font-semibold text-gray-900 leading-snug line-clamp-2" title="<?= htmlspecialchars($item['value']) ?>">
                                    <?= htmlspecialchars($item['value']) ?>
                                </dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                </div>

                <!-- Badges Fasilitas Transaksi (selaras dengan search.php) -->
                <div class="flex flex-wrap items-center gap-2">
                    <?php if ($bisaNego): ?>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-amber-50 text-amber-800 border border-amber-200/80 text-xs font-bold">
                            <i class="ph-bold ph-tag text-sm" aria-hidden="true"></i> Bisa Nego
                        </span>
                    <?php endif; ?>
                    <?php if ($bisaBarter): ?>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-sky-50 text-sky-700 border border-sky-200/80 text-xs font-bold">
                            <i class="ph-bold ph-arrows-left-right text-sm" aria-hidden="true"></i> Bisa Barter
                        </span>
                    <?php endif; ?>
                    <?php if (!$bisaNego && !$bisaBarter): ?>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-gray-50 text-gray-600 border border-gray-200/80 text-xs font-semibold">
                            <i class="ph ph-check-circle text-sm" aria-hidden="true"></i> Harga Pas
                        </span>
                    <?php endif; ?>
                </div>

                <!-- Grid Tombol Aksi / Guard BR-01 & Mode Inspeksi Admin -->
                <?php if (($currentUser['peran'] ?? 'user') === 'admin'): ?>
                    <div class="bg-[#272727] text-white rounded-lg p-4 text-xs leading-relaxed space-y-2.5">
                        <p class="font-bold flex items-center gap-1.5 text-brand-yellow">
                            <i class="ph-bold ph-shield-check text-sm" aria-hidden="true"></i>
                            <span>Mode Inspeksi Admin (Read-Only)</span>
                        </p>
                        <p class="text-gray-300">
                            Akun admin tidak dapat membeli, menawar, atau mengajukan barter. Gunakan Panel Admin untuk moderasi atau takedown produk ini.
                        </p>
                        <a href="admin/produk.php?q=<?= urlencode((string)$produk['nama_produk']) ?>"
                            class="inline-flex items-center justify-center gap-1.5 w-full min-h-[40px] rounded-lg bg-brand-yellow text-[#272727] font-bold hover:brightness-95 transition">
                            <i class="ph-bold ph-sliders-horizontal text-sm" aria-hidden="true"></i>
                            <span>Kelola Produk di Panel Admin</span>
                        </a>
                    </div>
                <?php elseif ($isOwnProduct): ?>
                    <div class="bg-amber-50 border border-amber-200 rounded-lg p-3.5 text-xs text-amber-900 leading-relaxed">
                        <p class="font-bold flex items-center gap-1.5 mb-1">
                            <i class="ph-fill ph-storefront text-amber-600 text-sm" aria-hidden="true"></i>
                            <span>Produk Milik Anda Sendiri</span>
                        </p>
                        <p class="text-amber-800">
                            Anda tidak dapat membeli, menawar, atau mengajukan barter pada produk Anda sendiri.
                        </p>
                    </div>
                <?php elseif ($statusProduk !== 'tersedia' || $stokProduk <= 0): ?>
                    <div class="bg-gray-100 border border-gray-200 rounded-lg p-3.5 text-xs text-gray-700 leading-relaxed">
                        <?php if ($statusProduk === 'nonaktif'): ?>
                            <p class="font-bold mb-0.5">Produk Dinonaktifkan</p>
                            <p>Penjual sedang menonaktifkan produk ini untuk sementara.</p>
                        <?php else: ?>
                            <p class="font-bold mb-0.5">Produk Habis Terjual</p>
                            <p>Stok produk ini sudah habis terjual.</p>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <?php if ($stokProduk > 1): ?>
                        <!-- Pemilih Jumlah Beli (hanya tampil jika stok > 1 pcs) -->
                        <div class="flex items-center justify-between gap-3 pt-2 border-t border-gray-100">
                            <div class="flex items-center gap-2.5">
                                <label for="input-qty" class="text-xs font-semibold text-gray-700">Jumlah</label>
                                <div class="inline-flex items-center border border-gray-300 rounded-md overflow-hidden bg-white">
                                    <button
                                        type="button"
                                        id="btn-qty-minus"
                                        aria-label="Kurangi jumlah"
                                        disabled
                                        class="w-9 h-9 flex items-center justify-center text-gray-700 hover:bg-gray-100 disabled:opacity-40 disabled:cursor-not-allowed transition cursor-pointer">
                                        <i class="ph ph-minus text-xs font-bold" aria-hidden="true"></i>
                                    </button>
                                    <input
                                        type="number"
                                        id="input-qty"
                                        value="1"
                                        min="1"
                                        max="<?= $stokProduk ?>"
                                        inputmode="numeric"
                                        aria-label="Jumlah pembelian"
                                        class="w-11 h-9 text-center text-xs font-bold text-gray-900 border-x border-gray-200 focus:outline-none [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none" />
                                    <button
                                        type="button"
                                        id="btn-qty-plus"
                                        aria-label="Tambah jumlah"
                                        class="w-9 h-9 flex items-center justify-center text-gray-700 hover:bg-gray-100 disabled:opacity-40 disabled:cursor-not-allowed transition cursor-pointer">
                                        <i class="ph ph-plus text-xs font-bold" aria-hidden="true"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="text-right min-w-0">
                                <span class="block text-[11px] text-gray-500">Subtotal</span>
                                <span id="subtotal-display" class="block text-sm font-extrabold text-gray-900 tabular-nums">
                                    <?= formatRupiah($hargaProduk) ?>
                                </span>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="grid grid-cols-2 gap-2.5 pt-1">
                        <?php if ($bisaNego): ?>
                            <button
                                type="button"
                                id="btn-nego"
                                class="min-h-[44px] px-3 py-2.5 bg-brand-yellow hover:bg-yellow-400 text-brand-dark font-bold text-xs uppercase tracking-wide transition shadow-2xs cursor-pointer">
                                Ajukan Harga
                            </button>
                        <?php endif; ?>

                        <?php if ($bisaBarter): ?>
                            <a
                                href="form_barter.php?id=<?= (int)$idProduk ?>"
                                id="btn-barter"
                                class="min-h-[44px] px-3 py-2.5 bg-white hover:bg-amber-50 text-amber-800 font-bold text-xs uppercase tracking-wide transition border border-amber-400 flex items-center justify-center cursor-pointer">
                                Ajukan Barter
                            </a>
                        <?php endif; ?>

                        <button
                            type="button"
                            id="btn-cart"
                            data-id="<?= (int)$idProduk ?>"
                            class="min-h-[44px] px-3 py-2.5 bg-white hover:bg-gray-100 text-gray-800 font-bold text-xs uppercase tracking-wide transition border border-gray-300 flex items-center justify-center gap-1.5 cursor-pointer">
                            <i class="ph ph-shopping-cart text-sm font-bold" aria-hidden="true"></i>
                            <span>Tambah ke Keranjang</span>
                        </button>

                        <button
                            type="button"
                            id="btn-buy"
                            data-id="<?= (int)$idProduk ?>"
                            class="min-h-[44px] px-3 py-2.5 bg-[#272727] hover:bg-black text-white font-bold text-xs uppercase tracking-wide transition cursor-pointer">
                            Beli Sekarang
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Kolom 3: Informasi Penjual -->
            <aside class="md:col-span-12 lg:col-span-3 bg-white border border-gray-200/80 p-5 space-y-4 shadow-2xs" aria-label="Informasi Penjual">
                <h2 class="font-bold text-sm text-gray-900 border-b border-gray-100 pb-2.5 uppercase tracking-wide">
                    Informasi Penjual
                </h2>

                <a href="profile_publik.php?id=<?= (int)$produk['id_penjual'] ?>" class="flex items-center gap-3 group rounded-lg -m-1.5 p-1.5 hover:bg-gray-50 transition">
                    <div class="w-12 h-12 rounded-full bg-brand-dark text-brand-yellow flex items-center justify-center font-bold text-base shadow-xs shrink-0 overflow-hidden">
                        <?php if ($fotoPenjual !== null): ?>
                            <img src="<?= htmlspecialchars($fotoPenjual, ENT_QUOTES, 'UTF-8') ?>"
                                alt="Foto profil <?= htmlspecialchars($namaPenjual, ENT_QUOTES, 'UTF-8') ?>"
                                class="w-full h-full object-cover" />
                        <?php else: ?>
                            <?= htmlspecialchars($inisialPenjual, ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </div>
                    <div class="min-w-0">
                        <h3 class="font-bold text-sm text-gray-900 group-hover:text-black group-hover:underline leading-tight truncate"><?= htmlspecialchars($namaPenjual) ?></h3>
                        <p class="text-xs text-gray-500 mt-0.5 truncate"><?= htmlspecialchars($alamatPenjual ?: 'Lokasi belum diisi') ?></p>
                        <?php if ($penjualVerified): ?>
                            <span class="inline-block mt-1 text-[10px] bg-emerald-50 text-emerald-700 px-2 py-0.5 rounded-full font-medium">
                                Verified Seller
                            </span>
                        <?php else: ?>
                            <span class="inline-block mt-1 text-[10px] bg-gray-100 text-gray-600 px-2 py-0.5 rounded-full font-medium">
                                Belum Verifikasi
                            </span>
                        <?php endif; ?>
                    </div>
                </a>

                <div class="grid grid-cols-2 gap-2 text-xs bg-gray-50 p-3">
                    <div>
                        <span class="text-gray-500 block text-[11px]">Rating Toko</span>
                        <span class="font-bold text-gray-900 flex items-center gap-1 mt-0.5">
                            <?php if ((int)$sellerStats['total_ulasan_toko'] > 0): ?>
                                <i class="ph-fill ph-star text-amber-500" aria-hidden="true"></i>
                                <?= number_format((float)$sellerStats['rating_toko'], 1) ?> / 5.0
                            <?php else: ?>
                                <span class="text-gray-500 font-semibold">Belum ada</span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div>
                        <span class="text-gray-500 block text-[11px]">Produk Aktif</span>
                        <span class="font-bold text-gray-900 block mt-0.5"><?= (int)$sellerStats['produk_aktif'] ?> Listing</span>
                    </div>
                    <div>
                        <span class="text-gray-500 block text-[11px]">Produk Terjual</span>
                        <span class="font-bold text-gray-900 block mt-0.5"><?= (int)$sellerStats['produk_terjual'] ?> Unit</span>
                    </div>
                    <div>
                        <span class="text-gray-500 block text-[11px]">Status Akun</span>
                        <span class="font-bold <?= $penjualVerified ? 'text-emerald-700' : 'text-gray-600' ?> block mt-0.5">
                            <?= $penjualVerified ? 'Terverifikasi' : 'Standar' ?>
                        </span>
                    </div>
                </div>

                <?php if (!$isOwnProduct && ($currentUser['peran'] ?? 'user') !== 'admin'): ?>
                    <a href="chat.php?seller_id=<?= (int)$produk['id_penjual'] ?>&product_id=<?= (int)$idProduk ?>"
                        id="btn-chat-penjual"
                        class="w-full min-h-[42px] px-4 py-2.5 bg-[#272727] hover:bg-black text-white font-bold text-xs uppercase tracking-wide flex items-center justify-center gap-2 transition cursor-pointer">
                        <i class="ph ph-chat-circle-dots text-base text-brand-yellow" aria-hidden="true"></i>
                        <span>Tanya Produk Ini</span>
                    </a>
                <?php endif; ?>

                <div class="border-t border-gray-100 pt-3 text-[11px] text-gray-500 space-y-1.5">
                    <div class="flex items-center gap-2 text-gray-700 font-medium">
                        <i class="ph ph-shield-check text-emerald-600 text-sm" aria-hidden="true"></i>
                        <span>Rekening Bersama Loot-E</span>
                    </div>
                    <p class="leading-relaxed">
                        Dana diteruskan ke penjual setelah kamu menerima barang dan memeriksa kesesuaian unit.
                    </p>
                </div>
            </aside>
        </section>

        <!-- Tab Navigasi Konten Detail -->
        <section id="section-tab-detail" class="bg-white border border-gray-200/80 overflow-hidden shadow-2xs" aria-label="Tab Detail Produk">
            <div class="border-b border-gray-200 px-4 sm:px-6 overflow-x-auto" role="tablist">
                <nav class="flex gap-2 sm:gap-6 min-w-max" aria-label="Bagian Detail">
                    <button
                        type="button"
                        class="tab-link py-3.5 px-3 text-xs sm:text-sm font-bold border-b-2 border-brand-yellow text-gray-900 cursor-pointer"
                        data-target="panel-deskripsi"
                        role="tab"
                        aria-selected="true"
                        aria-controls="panel-deskripsi">
                        Deskripsi
                    </button>
                    <button
                        type="button"
                        class="tab-link py-3.5 px-3 text-xs sm:text-sm font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-900 cursor-pointer transition"
                        data-target="panel-spesifikasi"
                        role="tab"
                        aria-selected="false"
                        aria-controls="panel-spesifikasi">
                        Spesifikasi
                    </button>
                    <button
                        type="button"
                        class="tab-link py-3.5 px-3 text-xs sm:text-sm font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-900 cursor-pointer transition"
                        data-target="panel-riwayat"
                        role="tab"
                        aria-selected="false"
                        aria-controls="panel-riwayat">
                        Riwayat &amp; Kondisi
                    </button>
                    <button
                        type="button"
                        class="tab-link py-3.5 px-3 text-xs sm:text-sm font-semibold border-b-2 border-transparent text-gray-500 hover:text-gray-900 cursor-pointer transition"
                        data-target="panel-ulasan"
                        role="tab"
                        aria-selected="false"
                        aria-controls="panel-ulasan">
                        Ulasan (<?= $totalUlasan ?>)
                    </button>
                </nav>
            </div>

            <!-- Konten Tab + Ulasan Rating -->
            <div class="p-5 sm:p-6 grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">

                <!-- Area Kiri: Deskripsi & Spesifikasi Produk -->
                <div class="lg:col-span-7 space-y-6">
                    <!-- Panel Deskripsi -->
                    <div id="panel-deskripsi" class="tab-panel space-y-4" role="tabpanel">
                        <div>
                            <h2 class="text-base font-bold text-gray-900 mb-2">Deskripsi Produk</h2>
                            <p class="text-xs sm:text-sm text-gray-600 leading-relaxed">
                                <?php if ($parsedDeskripsi['ringkasan'] !== ''): ?>
                                    <?= nl2br(htmlspecialchars($parsedDeskripsi['ringkasan'])) ?>
                                <?php else: ?>
                                    Belum ada deskripsi tambahan untuk produk ini.
                                <?php endif; ?>
                            </p>
                        </div>

                        <div class="border-t border-gray-100 pt-4">
                            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-y-2.5 gap-x-6 text-xs sm:text-sm">
                                <div class="flex items-center justify-between border-b border-gray-100 pb-1.5">
                                    <dt class="text-gray-500 font-medium">Kondisi:</dt>
                                    <dd class="text-gray-900 font-semibold"><?= htmlspecialchars($kondisiProduk) ?></dd>
                                </div>
                                <div class="flex items-center justify-between border-b border-gray-100 pb-1.5">
                                    <dt class="text-gray-500 font-medium">Kategori:</dt>
                                    <dd class="text-gray-900 font-semibold"><?= htmlspecialchars($kategoriNama) ?></dd>
                                </div>
                                <div class="flex items-center justify-between border-b border-gray-100 pb-1.5">
                                    <dt class="text-gray-500 font-medium">Stok Tersedia:</dt>
                                    <dd class="text-gray-900 font-semibold"><?= $stokProduk ?> Unit</dd>
                                </div>
                                <div class="flex items-center justify-between border-b border-gray-100 pb-1.5">
                                    <dt class="text-gray-500 font-medium">Opsi Transaksi:</dt>
                                    <dd class="text-gray-900 font-semibold">
                                        <?php
                                        $opsi = ['Beli Langsung'];
                                        if ($bisaNego) $opsi[] = 'Nego';
                                        if ($bisaBarter) $opsi[] = 'Barter';
                                        echo htmlspecialchars(implode(' - ', $opsi));
                                        ?>
                                    </dd>
                                </div>
                                <?php if (!empty($parsedDeskripsi['riwayat']['kelengkapan'])): ?>
                                    <div class="flex items-center justify-between border-b border-gray-100 pb-1.5">
                                        <dt class="text-gray-500 font-medium">Kelengkapan:</dt>
                                        <dd class="text-gray-900 font-semibold text-right"><?= htmlspecialchars($parsedDeskripsi['riwayat']['kelengkapan']) ?></dd>
                                    </div>
                                <?php endif; ?>
                            </dl>
                        </div>
                    </div>

                    <!-- Panel Spesifikasi Lengkap -->
                    <div id="panel-spesifikasi" class="tab-panel hidden space-y-4" role="tabpanel">
                        <h2 class="text-base font-bold text-gray-900 mb-2">Spesifikasi Lengkap</h2>
                        <?php if (!empty($parsedDeskripsi['spesifikasi'])): ?>
                            <table class="w-full text-xs sm:text-sm border border-gray-200 overflow-hidden">
                                <tbody>
                                    <?php foreach ($parsedDeskripsi['spesifikasi'] as $idx => $spec): ?>
                                        <tr class="border-b border-gray-200 <?= $idx % 2 === 0 ? 'bg-gray-50' : '' ?>">
                                            <th class="p-2.5 text-left font-medium text-gray-600 w-1/3"><?= htmlspecialchars($spec['label']) ?></th>
                                            <td class="p-2.5 text-gray-900 font-semibold"><?= htmlspecialchars($spec['nilai']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php else: ?>
                            <p class="text-xs sm:text-sm text-gray-500">
                                Penjual belum menambahkan detail spesifikasi teknis untuk produk ini.
                            </p>
                        <?php endif; ?>
                    </div>

                    <!-- Panel Riwayat & Kondisi -->
                    <div id="panel-riwayat" class="tab-panel hidden space-y-4" role="tabpanel">
                        <h2 class="text-base font-bold text-gray-900 mb-2">Riwayat Pemakaian &amp; Kondisi Fisik</h2>
                        <?php if (!empty($parsedDeskripsi['riwayat'])): ?>
                            <ul class="space-y-2.5 text-xs sm:text-sm text-gray-700">
                                <?php foreach ($parsedDeskripsi['riwayat'] as $key => $val): ?>
                                    <?php $label = $labelRiwayatMap[$key] ?? ucwords(str_replace('_', ' ', $key)); ?>
                                    <li class="flex items-start gap-2">
                                        <i class="ph ph-check-circle text-emerald-600 text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                                        <span>
                                            <strong class="text-gray-900"><?= htmlspecialchars($label) ?>:</strong>
                                            <?= htmlspecialchars($val) ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <ul class="space-y-2.5 text-xs sm:text-sm text-gray-700">
                                <?php foreach ($labelRiwayatMap as $label): ?>
                                    <li class="flex items-start gap-2">
                                        <i class="ph ph-minus-circle text-gray-400 text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                                        <span>
                                            <strong class="text-gray-900"><?= htmlspecialchars($label) ?>:</strong>
                                            <span class="text-gray-500">-</span>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

                    <!-- Panel Ulasan Full -->
                    <div id="panel-ulasan" class="tab-panel hidden space-y-4" role="tabpanel">
                        <h2 class="text-base font-bold text-gray-900 mb-2">Seluruh Ulasan Pembeli (<?= $totalUlasan ?>)</h2>
                        <?php if ($totalUlasan > 0): ?>
                            <div class="space-y-4">
                                <?php foreach ($reviews as $rev): ?>
                                    <?php
                                    $inisialPembeli = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $rev['nama_pembeli']), 0, 1) ?: 'P');
                                    $fotoPembeli    = resolveFotoProfil($rev['foto_pembeli'] ?? null);
                                    $bintang = (int)$rev['rating'];
                                    ?>
                                    <article class="border-t border-gray-100 pt-3.5 space-y-1.5">
                                        <div class="flex items-center justify-between gap-2">
                                            <div class="flex items-center gap-2.5">
                                                <div class="w-8 h-8 rounded-full bg-gray-200 text-gray-700 flex items-center justify-center font-bold text-xs shrink-0 overflow-hidden">
                                                    <?php if ($fotoPembeli !== null): ?>
                                                        <img src="<?= htmlspecialchars($fotoPembeli, ENT_QUOTES, 'UTF-8') ?>"
                                                            alt="Foto profil <?= htmlspecialchars($rev['nama_pembeli'], ENT_QUOTES, 'UTF-8') ?>"
                                                            class="w-full h-full object-cover" />
                                                    <?php else: ?>
                                                        <?= htmlspecialchars($inisialPembeli, ENT_QUOTES, 'UTF-8') ?>
                                                    <?php endif; ?>
                                                </div>
                                                <div>
                                                    <span class="font-bold text-xs text-gray-900 block leading-tight"><?= htmlspecialchars($rev['nama_pembeli']) ?></span>
                                                    <time datetime="<?= htmlspecialchars(date('Y-m-d', strtotime($rev['created_at']))) ?>" class="text-[10px] text-gray-400 block">
                                                        <?= htmlspecialchars(date('d M Y', strtotime($rev['created_at']))) ?>
                                                    </time>
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-0.5 text-amber-500 text-xs" aria-label="Bintang <?= $bintang ?>">
                                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                                    <i class="<?= $s <= $bintang ? 'ph-fill ph-star' : 'ph ph-star text-gray-300' ?>" aria-hidden="true"></i>
                                                <?php endfor; ?>
                                            </div>
                                        </div>
                                        <?php if (!empty($rev['komentar'])): ?>
                                            <p class="text-xs sm:text-sm text-gray-700 leading-relaxed">
                                                <?= nl2br(htmlspecialchars($rev['komentar'])) ?>
                                            </p>
                                        <?php endif; ?>
                                        <?php $revFotos = decodeReviewPhotos($rev['foto_ulasan'] ?? null); ?>
                                        <?php if (!empty($revFotos)): ?>
                                            <div class="mt-2.5 flex flex-wrap gap-2">
                                                <?php foreach ($revFotos as $rfIdx => $rfPath): ?>
                                                    <?php $rfAlt = 'Foto ulasan ' . ($rfIdx + 1) . ' oleh ' . (string)$rev['nama_pembeli']; ?>
                                                    <button type="button"
                                                        data-review-lightbox-src="<?= htmlspecialchars($rfPath, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-review-lightbox-alt="<?= htmlspecialchars($rfAlt, ENT_QUOTES, 'UTF-8') ?>"
                                                        aria-label="Perbesar <?= htmlspecialchars($rfAlt, ENT_QUOTES, 'UTF-8') ?>"
                                                        class="relative group block w-16 h-16 rounded-[4px] border border-gray-200 overflow-hidden bg-gray-50 cursor-pointer">
                                                        <img src="<?= htmlspecialchars($rfPath, ENT_QUOTES, 'UTF-8') ?>"
                                                            alt="<?= htmlspecialchars($rfAlt, ENT_QUOTES, 'UTF-8') ?>"
                                                            width="64" height="64"
                                                            class="w-full h-full object-cover" />
                                                        <span aria-hidden="true"
                                                            class="absolute inset-0 bg-black/0 group-hover:bg-black/30 flex items-center justify-center text-white opacity-0 group-hover:opacity-100 transition">
                                                            <i class="ph-bold ph-corners-out text-sm"></i>
                                                        </span>
                                                    </button>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-xs sm:text-sm text-gray-500">
                                Belum ada ulasan untuk produk ini. Ulasan hanya dapat ditulis oleh pembeli setelah pesanan berstatus selesai.
                            </p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Area Kanan: Ringkasan Rating & Kartu Ulasan Singkat -->
                <div class="lg:col-span-5 bg-white border border-gray-200/80 p-5 space-y-5 shadow-2xs">
                    <div class="flex items-center justify-between border-b border-gray-100 pb-2.5">
                        <h2 class="font-bold text-sm text-gray-900">Ulasan (<?= $totalUlasan ?>)</h2>
                        <?php if ($totalUlasan > 0): ?>
                            <button type="button" id="btn-lihat-ulasan" class="text-xs text-amber-700 hover:text-amber-900 font-semibold transition cursor-pointer">
                                Lihat semua &gt;
                            </button>
                        <?php endif; ?>
                    </div>

                    <!-- Bintang Ringkasan -->
                    <div class="flex items-center gap-2">
                        <div class="flex items-center gap-1 <?= $totalUlasan > 0 ? 'text-amber-500' : 'text-gray-300' ?> text-base" aria-label="Rating <?= $totalUlasan > 0 ? number_format($avgRating, 1) : '0' ?> dari 5 bintang">
                            <?php $roundedStar = (int)round($avgRating); ?>
                            <?php for ($s = 1; $s <= 5; $s++): ?>
                                <i class="<?= ($totalUlasan > 0 && $s <= $roundedStar) ? 'ph-fill ph-star' : 'ph ph-star' ?>" aria-hidden="true"></i>
                            <?php endfor; ?>
                        </div>
                        <span class="text-xs font-bold text-gray-800">
                            <?= $totalUlasan > 0 ? number_format($avgRating, 1) . ' / 5.0' : 'Belum ada rating' ?>
                        </span>
                    </div>

                    <!-- Distribusi Rating 5 Bintang s/d 1 Bintang -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2.5 text-xs">
                        <?php foreach ([5, 2, 4, 1, 3] as $star): ?>
                            <?php $pct = $totalUlasan > 0 ? (int)round(($ratingCounts[$star] / $totalUlasan) * 100) : 0; ?>
                            <div class="flex items-center gap-2">
                                <span class="w-7 font-semibold text-gray-700 flex items-center gap-0.5 shrink-0">
                                    <?= $star ?> <i class="ph-fill ph-star text-amber-500 text-[11px]" aria-hidden="true"></i>
                                </span>
                                <div class="flex-1 h-2 rounded-full bg-gray-100 overflow-hidden">
                                    <div class="h-full bg-amber-400 rounded-full" style="width: <?= $pct ?>%;"></div>
                                </div>
                                <span class="w-8 text-right text-[11px] font-medium <?= $pct > 0 ? 'text-gray-500' : 'text-gray-400' ?> shrink-0"><?= $pct ?>%</span>
                            </div>
                        <?php endforeach; ?>

                        <div class="flex items-center justify-between text-[11px] <?= $totalUlasan > 0 ? 'text-emerald-800 bg-emerald-50/80' : 'text-gray-500 bg-gray-50' ?> px-2.5 py-1 rounded-md font-medium">
                            <span class="flex items-center gap-1">
                                <i class="ph ph-check-circle <?= $totalUlasan > 0 ? 'text-emerald-600' : 'text-gray-400' ?> text-xs" aria-hidden="true"></i>
                                <span><?= $totalUlasan > 0 ? $puasPct . '% Pembeli Puas' : 'Belum ada ulasan' ?></span>
                            </span>
                            <?php if ($totalUlasan > 0): ?>
                                <span class="text-emerald-700 font-bold"><?= number_format($avgRating, 1) ?>/5.0</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($totalUlasan > 0): ?>
                        <?php foreach (array_slice($reviews, 0, 2) as $rev): ?>
                            <?php
                            $inisialPembeli = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $rev['nama_pembeli']), 0, 1) ?: 'P');
                            $fotoPembeli    = resolveFotoProfil($rev['foto_pembeli'] ?? null);
                            $bintang = (int)$rev['rating'];
                            ?>
                            <article class="border-t border-gray-100 pt-3.5 space-y-2">
                                <div class="flex items-center gap-2.5">
                                    <div class="w-8 h-8 rounded-full bg-gray-200 text-gray-700 flex items-center justify-center font-bold text-xs shrink-0 overflow-hidden">
                                        <?php if ($fotoPembeli !== null): ?>
                                            <img src="<?= htmlspecialchars($fotoPembeli, ENT_QUOTES, 'UTF-8') ?>"
                                                alt="Foto profil <?= htmlspecialchars($rev['nama_pembeli'], ENT_QUOTES, 'UTF-8') ?>"
                                                class="w-full h-full object-cover" />
                                        <?php else: ?>
                                            <?= htmlspecialchars($inisialPembeli, ENT_QUOTES, 'UTF-8') ?>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <span class="font-bold text-xs text-gray-900 block leading-tight"><?= htmlspecialchars($rev['nama_pembeli']) ?></span>
                                        <time datetime="<?= htmlspecialchars(date('Y-m-d', strtotime($rev['created_at']))) ?>" class="text-[10px] text-gray-400 block">
                                            <?= htmlspecialchars(date('d M Y', strtotime($rev['created_at']))) ?>
                                        </time>
                                    </div>
                                </div>

                                <div class="flex items-center gap-0.5 text-amber-500 text-xs" aria-label="Bintang <?= $bintang ?>">
                                    <?php for ($s = 1; $s <= 5; $s++): ?>
                                        <i class="<?= $s <= $bintang ? 'ph-fill ph-star' : 'ph ph-star text-gray-300' ?>" aria-hidden="true"></i>
                                    <?php endfor; ?>
                                </div>

                                <?php if (!empty($rev['komentar'])): ?>
                                    <p class="text-xs text-gray-700 leading-normal">
                                        <?= nl2br(htmlspecialchars($rev['komentar'])) ?>
                                    </p>
                                <?php endif; ?>
                                <?php $revFotos = decodeReviewPhotos($rev['foto_ulasan'] ?? null); ?>
                                <?php if (!empty($revFotos)): ?>
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        <?php foreach ($revFotos as $rfIdx => $rfPath): ?>
                                            <?php $rfAlt = 'Foto ulasan ' . ($rfIdx + 1) . ' oleh ' . (string)$rev['nama_pembeli']; ?>
                                            <button type="button"
                                                data-review-lightbox-src="<?= htmlspecialchars($rfPath, ENT_QUOTES, 'UTF-8') ?>"
                                                data-review-lightbox-alt="<?= htmlspecialchars($rfAlt, ENT_QUOTES, 'UTF-8') ?>"
                                                aria-label="Perbesar <?= htmlspecialchars($rfAlt, ENT_QUOTES, 'UTF-8') ?>"
                                                class="relative group block w-14 h-14 rounded-[4px] border border-gray-200 overflow-hidden bg-gray-50 cursor-pointer">
                                                <img src="<?= htmlspecialchars($rfPath, ENT_QUOTES, 'UTF-8') ?>"
                                                    alt="<?= htmlspecialchars($rfAlt, ENT_QUOTES, 'UTF-8') ?>"
                                                    width="56" height="56"
                                                    class="w-full h-full object-cover" />
                                                <span aria-hidden="true"
                                                    class="absolute inset-0 bg-black/0 group-hover:bg-black/30 flex items-center justify-center text-white opacity-0 group-hover:opacity-100 transition">
                                                    <i class="ph-bold ph-corners-out text-xs"></i>
                                                </span>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p class="border-t border-gray-100 pt-3.5 text-xs text-gray-500">
                            Belum ada ulasan pembeli untuk produk ini.
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- Bagian Produk Terkait -->
        <section class="space-y-4 pt-2" aria-label="Produk Terkait">
            <div class="flex items-center justify-between">
                <h2 class="text-base sm:text-lg font-bold text-gray-900">Produk Terkait</h2>
                <a href="index.php" class="text-xs sm:text-sm font-semibold text-gray-600 hover:text-gray-900 transition flex items-center gap-1">
                    <span>Lihat Lainnya</span>
                    <i class="ph ph-arrow-right text-xs" aria-hidden="true"></i>
                </a>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
                <?php if (!empty($relatedProducts)): ?>
                    <?php foreach ($relatedProducts as $item): ?>
                        <?php require 'components/product_card.php'; ?>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="col-span-full text-xs text-gray-500 bg-white border border-gray-200/80 p-6 text-center">
                        Belum ada produk terkait lainnya.
                    </p>
                <?php endif; ?>
            </div>
        </section>

    </main>

    <!-- Dialog Modal: Ajukan Penawaran Harga (Wheel Picker Opsi A) -->
    <?php
    $negoCanSubmitNow = $negoRules['can_offer'] && $negoRemainingQuota > 0 && $negoCooldownMin <= 0;
    ?>
    <dialog
        id="modal-nego"
        aria-labelledby="modal-nego-title"
        class="p-0 bg-transparent max-w-[440px] w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white text-[#272727] rounded-lg border border-gray-200 shadow-lg p-4 sm:p-5 space-y-3 text-left max-h-[90vh] overflow-y-auto">
            <!-- Header Modal -->
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 pb-2.5">
                <div class="min-w-0">
                    <h3 id="modal-nego-title" class="text-[15px] font-bold text-[#18181B] tracking-tight leading-snug">
                        Ajukan Penawaran Harga
                    </h3>
                    <p class="text-xs text-gray-500 mt-0.5 truncate">
                        <span><?= htmlspecialchars($namaProduk) ?></span>
                        <span class="mx-1 text-gray-300" aria-hidden="true">&bull;</span>
                        <span class="tabular-nums text-gray-700 font-semibold"><?= formatRupiah($hargaProduk) ?></span>
                    </p>
                </div>
                <button
                    type="button"
                    class="close-dialog w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-400 hover:text-[#272727] hover:bg-gray-100 rounded-md transition shrink-0 cursor-pointer"
                    aria-label="Tutup dialog">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>

            <!-- Info Guard Harian / Cooldown / Pasca Ditolak -->
            <?php if ($negoRemainingQuota <= 0): ?>
                <div class="rounded-md bg-gray-50 border border-gray-200 px-3 py-2 text-xs text-gray-700 flex items-start gap-2">
                    <i class="ph ph-prohibit text-sm text-gray-500 shrink-0 mt-0.5" aria-hidden="true"></i>
                    <p class="leading-snug">
                        Batas maksimal <strong>3x pengajuan negosiasi hari ini</strong> untuk produk ini sudah tercapai.
                    </p>
                </div>
            <?php elseif ($negoCooldownMin > 0): ?>
                <div class="rounded-md bg-gray-50 border border-gray-200 px-3 py-2 text-xs text-gray-700 flex items-start gap-2">
                    <i class="ph ph-clock text-sm text-gray-500 shrink-0 mt-0.5" aria-hidden="true"></i>
                    <p class="leading-snug">
                        Penawaran sebelumnya ditolak. Tunggu <strong><?= (int)$negoCooldownMin ?> menit</strong> lagi sebelum menawar ulang.
                    </p>
                </div>
            <?php elseif (!$negoRules['can_offer']): ?>
                <div class="rounded-md bg-gray-50 border border-gray-200 px-3 py-2 text-xs text-gray-700 flex items-start gap-2">
                    <i class="ph ph-info text-sm text-gray-500 shrink-0 mt-0.5" aria-hidden="true"></i>
                    <p class="leading-snug">
                        Tawaran terakhirmu (<strong><?= formatRupiah($negoLastRejectedOffer) ?></strong>) sudah mendekati harga asli. Gunakan tombol <strong>Beli Sekarang</strong>.
                    </p>
                </div>
            <?php elseif ($negoLastRejectedOffer > 0): ?>
                <div class="rounded-md bg-gray-50 border border-gray-200 px-3 py-2 text-xs text-gray-700 flex items-start gap-2">
                    <i class="ph ph-lock-simple text-sm text-gray-500 shrink-0 mt-0.5" aria-hidden="true"></i>
                    <p class="leading-snug">
                        Tawaran <strong class="tabular-nums"><?= formatRupiah($negoLastRejectedOffer) ?></strong> ditolak. Minimal baru <strong class="tabular-nums"><?= formatRupiah((int)$negoRules['effective_min']) ?></strong>.
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($negoRules['can_offer']): ?>
                <!-- Nominal Aktif + Stepper -->
                <div class="flex items-center justify-between gap-2 bg-[#FAFAFA] border border-gray-200/80 rounded-md px-3 py-2.5">
                    <button
                        type="button"
                        id="nego-step-down"
                        aria-label="Turunkan tawaran"
                        class="w-9 h-9 rounded-md border border-gray-200 bg-white hover:bg-gray-50 hover:border-gray-300 active:scale-95 disabled:opacity-35 text-gray-700 flex items-center justify-center shrink-0 transition cursor-pointer">
                        <i class="ph-bold ph-minus text-xs" aria-hidden="true"></i>
                    </button>

                    <div class="text-center min-w-0 flex-1">
                        <output
                            id="nego-offer-readout"
                            aria-live="polite"
                            class="block text-lg sm:text-xl font-extrabold text-[#18181B] tabular-nums tracking-tight leading-tight">
                            <?= formatRupiah($defaultTawaran) ?>
                        </output>
                        <div class="mt-0.5 flex items-center justify-center gap-1.5 text-[11px]">
                            <span id="nego-zone-badge" class="font-semibold px-1.5 py-0.5 rounded bg-gray-100 text-gray-700 tabular-nums transition-colors duration-200">
                                -10%
                            </span>
                            <span id="nego-savings-label" class="text-gray-500 tabular-nums">
                                Hemat <?= formatRupiah(max(0, $hargaProduk - $defaultTawaran)) ?>
                            </span>
                        </div>
                    </div>

                    <button
                        type="button"
                        id="nego-step-up"
                        aria-label="Naikkan tawaran"
                        class="w-9 h-9 rounded-md border border-gray-200 bg-white hover:bg-gray-50 hover:border-gray-300 active:scale-95 disabled:opacity-35 text-gray-700 flex items-center justify-center shrink-0 transition cursor-pointer">
                        <i class="ph-bold ph-plus text-xs" aria-hidden="true"></i>
                    </button>
                </div>

                <!-- Wheel Picker Compact (3 baris terlihat) -->
                <div class="space-y-1.5">
                    <div class="rounded-md bg-[#F4F5F7] border border-gray-200/80 px-2 py-1 select-none">
                        <div class="nego-drum-wrap relative overflow-hidden">
                            <div
                                class="nego-drum-highlight pointer-events-none absolute left-0 right-0 rounded bg-white border border-gray-200 shadow-2xs"
                                aria-hidden="true">
                            </div>

                            <div
                                id="nego-wheel-drum"
                                role="listbox"
                                tabindex="0"
                                aria-label="Putar untuk memilih nominal penawaran"
                                class="nego-drum-viewport relative z-10 w-full overflow-y-auto overscroll-y-contain snap-y snap-mandatory cursor-grab rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-yellow touch-pan-y">
                            </div>
                        </div>
                    </div>

                    <!-- Indikator Rentang Tipis -->
                    <div class="space-y-1">
                        <div class="relative h-1 rounded-full bg-gray-200 overflow-hidden">
                            <div id="nego-gauge-locked" class="hidden absolute left-0 top-0 bottom-0 nego-gauge-blocked border-r border-gray-400 transition-all duration-200"></div>
                            <div id="nego-gauge-fill" class="absolute top-0 bottom-0 rounded-full transition-all duration-200 ease-out bg-[#52525B]" style="left: 0%; width: 50%;"></div>
                        </div>
                        <div class="flex items-center justify-between text-[11px] text-gray-500 tabular-nums">
                            <span>Min <?= formatRupiah((int)$negoRules['base_min']) ?></span>
                            <span id="nego-zone-desc" class="text-gray-600">Dekat harga asli</span>
                            <span>Asli <?= formatRupiah($hargaProduk) ?></span>
                        </div>
                    </div>
                </div>

                <!-- Pilih Cepat -->
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-gray-500 shrink-0">Pilih cepat</span>
                    <div id="nego-quick-chips" class="flex flex-wrap justify-end gap-1.5"></div>
                </div>

                <!-- Catatan untuk Penjual (Opsional) -->
                <div>
                    <label for="nego-catatan" class="block text-xs font-semibold text-[#272727] mb-1">
                        Catatan untuk Penjual <span class="font-normal text-gray-400">(Opsional)</span>
                    </label>
                    <textarea
                        id="nego-catatan"
                        rows="2"
                        maxlength="255"
                        placeholder="Contoh: Siap checkout hari ini kalau cocok di harga ini."
                        class="w-full bg-white border border-gray-200 rounded-md px-3 py-2 text-xs text-[#272727] placeholder-gray-400 focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition resize-none"></textarea>
                </div>
            <?php endif; ?>

            <p class="text-[11px] text-gray-500 leading-relaxed">
                Pengajuan negosiasi tidak memotong stok sampai penawaran disepakati dan masuk tahap checkout.
            </p>

            <div class="pt-2.5 border-t border-gray-100 flex items-center justify-end gap-2">
                <button
                    type="button"
                    class="close-dialog min-h-[40px] px-4 py-2 text-xs font-semibold text-[#272727] bg-white hover:bg-gray-50 border border-gray-300 rounded-md transition cursor-pointer">
                    Batal
                </button>
                <button
                    type="button"
                    id="submit-tawaran"
                    <?= $negoCanSubmitNow ? '' : 'disabled' ?>
                    class="min-h-[40px] px-4 py-2 text-xs font-bold text-[#272727] bg-brand-yellow hover:brightness-95 active:scale-[0.98] disabled:opacity-45 rounded-md transition cursor-pointer">
                    Kirim Tawaran
                </button>
            </div>
        </div>
    </dialog>

    <?php require_once 'components/confirm_modal.php'; ?>

    <!-- Notifikasi Toast Interaktif -->
    <div id="toast-msg" class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm" role="status" aria-live="polite">
        <div class="flex items-center gap-2">
            <i class="ph ph-check-circle text-brand-yellow text-base" aria-hidden="true"></i>
            <span id="toast-text">Berhasil ditambahkan</span>
        </div>
    </div>

    <!-- Footer Standar Loot-E dari components/footer.php -->
    <?php require_once 'components/footer.php'; ?>

    <!-- Skrip Interaktivitas Halaman -->
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const produkTitleEl = document.getElementById('produk-title');
            const namaProduk = produkTitleEl ? produkTitleEl.textContent.trim() : 'Produk';

            // Galeri Multi-Foto Produk
            const galleryMainImg = document.getElementById('gallery-main-img');
            const galleryLoading = document.getElementById('gallery-loading');
            const galleryError = document.getElementById('gallery-error');
            const galleryThumbs = Array.from(document.querySelectorAll('.gallery-thumb'));
            const galleryCounter = document.getElementById('gallery-counter');
            const btnGalleryPrev = document.getElementById('btn-gallery-prev');
            const btnGalleryNext = document.getElementById('btn-gallery-next');
            const galleryRoot = document.getElementById('product-gallery');

            if (galleryMainImg) {
                galleryMainImg.addEventListener('load', function() {
                    if (galleryLoading) galleryLoading.classList.add('hidden');
                    if (galleryError) galleryError.classList.add('hidden');
                    galleryMainImg.classList.remove('opacity-0');
                });
                galleryMainImg.addEventListener('error', function() {
                    if (galleryLoading) galleryLoading.classList.add('hidden');
                    if (galleryError) galleryError.classList.remove('hidden');
                    galleryMainImg.classList.add('opacity-0');
                });
                if (galleryMainImg.complete && galleryMainImg.naturalWidth === 0) {
                    if (galleryError) galleryError.classList.remove('hidden');
                    galleryMainImg.classList.add('opacity-0');
                }
            }

            if (galleryMainImg && galleryThumbs.length > 1) {
                let currentPhotoIndex = 0;
                const totalPhotos = galleryThumbs.length;

                function setActivePhoto(nextIndex) {
                    const clamped = Math.max(0, Math.min(nextIndex, totalPhotos - 1));
                    const targetBtn = galleryThumbs[clamped];
                    if (!targetBtn) return;

                    currentPhotoIndex = clamped;
                    const nextSrc = targetBtn.getAttribute('data-src') || '';

                    if (nextSrc && galleryMainImg.getAttribute('src') !== nextSrc) {
                        if (galleryError) galleryError.classList.add('hidden');
                        if (galleryLoading) galleryLoading.classList.remove('hidden');
                        galleryMainImg.classList.add('opacity-0');
                        galleryMainImg.setAttribute('src', nextSrc);
                        galleryMainImg.setAttribute('alt', namaProduk + ' - foto ' + (clamped + 1) + ' dari ' + totalPhotos);
                        if (galleryMainImg.complete && galleryMainImg.naturalWidth > 0) {
                            if (galleryLoading) galleryLoading.classList.add('hidden');
                            galleryMainImg.classList.remove('opacity-0');
                        }
                    }

                    galleryThumbs.forEach(function(btn, idx) {
                        const isActive = idx === clamped;
                        btn.setAttribute('aria-pressed', String(isActive));
                        btn.classList.toggle('border-2', isActive);
                        btn.classList.toggle('border-brand-dark', isActive);
                        btn.classList.toggle('ring-2', isActive);
                        btn.classList.toggle('ring-brand-yellow/70', isActive);
                        btn.classList.toggle('opacity-100', isActive);
                        btn.classList.toggle('border', !isActive);
                        btn.classList.toggle('border-gray-200', !isActive);
                        btn.classList.toggle('opacity-75', !isActive);
                        btn.classList.toggle('hover:opacity-100', !isActive);
                        btn.classList.toggle('hover:border-gray-400', !isActive);
                    });

                    targetBtn.scrollIntoView({
                        behavior: 'smooth',
                        block: 'nearest',
                        inline: 'nearest'
                    });

                    if (galleryCounter) {
                        galleryCounter.textContent = (clamped + 1) + '/' + totalPhotos;
                    }
                    if (btnGalleryPrev) btnGalleryPrev.disabled = clamped <= 0;
                    if (btnGalleryNext) btnGalleryNext.disabled = clamped >= totalPhotos - 1;
                }

                galleryThumbs.forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        const idx = parseInt(this.getAttribute('data-index') || '0', 10);
                        setActivePhoto(idx);
                    });
                });

                if (btnGalleryPrev) {
                    btnGalleryPrev.addEventListener('click', function() {
                        setActivePhoto(currentPhotoIndex - 1);
                    });
                }

                if (btnGalleryNext) {
                    btnGalleryNext.addEventListener('click', function() {
                        setActivePhoto(currentPhotoIndex + 1);
                    });
                }

                if (galleryRoot) {
                    galleryRoot.addEventListener('keydown', function(e) {
                        if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
                            if (currentPhotoIndex < totalPhotos - 1) {
                                e.preventDefault();
                                setActivePhoto(currentPhotoIndex + 1);
                            }
                        } else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
                            if (currentPhotoIndex > 0) {
                                e.preventDefault();
                                setActivePhoto(currentPhotoIndex - 1);
                            }
                        }
                    });
                }
            }

            // Toggle keterangan singkat pada banner referensi harga
            const btnInfoHarga = document.getElementById('btn-info-harga');
            const priceInfoNote = document.getElementById('price-info-note');
            if (btnInfoHarga && priceInfoNote) {
                btnInfoHarga.addEventListener('click', function() {
                    const isOpen = !priceInfoNote.classList.contains('hidden');
                    priceInfoNote.classList.toggle('hidden', isOpen);
                    this.setAttribute('aria-expanded', String(!isOpen));
                });
            }

            // Logika Tab Navigasi
            const tabLinks = document.querySelectorAll('.tab-link');
            const tabPanels = document.querySelectorAll('.tab-panel');

            function activateTab(targetId) {
                tabLinks.forEach(function(t) {
                    const isActive = t.getAttribute('data-target') === targetId;
                    t.classList.toggle('border-brand-yellow', isActive);
                    t.classList.toggle('text-gray-900', isActive);
                    t.classList.toggle('border-transparent', !isActive);
                    t.classList.toggle('text-gray-500', !isActive);
                    t.setAttribute('aria-selected', String(isActive));
                });

                tabPanels.forEach(function(panel) {
                    panel.classList.toggle('hidden', panel.id !== targetId);
                });
            }

            tabLinks.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    activateTab(this.getAttribute('data-target'));
                });
            });

            // Tombol "Lihat lengkap" di Ringkasan Unit mengarah langsung ke tab detail yang relevan
            const btnLihatDetailUnit = document.getElementById('btn-lihat-detail-unit');
            if (btnLihatDetailUnit) {
                btnLihatDetailUnit.addEventListener('click', function() {
                    const targetTab = this.getAttribute('data-target') || 'panel-deskripsi';
                    activateTab(targetTab);
                    const tabSection = document.getElementById('section-tab-detail');
                    if (tabSection) {
                        tabSection.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                    }
                });
            }

            const btnLihatUlasan = document.getElementById('btn-lihat-ulasan');
            if (btnLihatUlasan) {
                btnLihatUlasan.addEventListener('click', function() {
                    activateTab('panel-ulasan');
                    const panelUlasan = document.getElementById('panel-ulasan');
                    if (panelUlasan) {
                        panelUlasan.scrollIntoView({
                            behavior: 'smooth',
                            block: 'start'
                        });
                    }
                });
            }

            // Konfigurasi & Wheel Picker Negosiasi (Single Source of Truth dari PHP)
            const negoConfig = <?= json_encode([
                                    'hargaAsli'        => (int)$negoRules['harga_asli'],
                                    'step'             => (int)$negoRules['step'],
                                    'baseMin'          => (int)$negoRules['base_min'],
                                    'effectiveMin'     => (int)$negoRules['effective_min'],
                                    'maxValid'         => (int)$negoRules['max_valid'],
                                    'defaultOffer'     => (int)$negoRules['default_offer'],
                                    'lastRejected'     => (int)$negoRules['last_rejected'],
                                    'canOffer'         => (bool)$negoRules['can_offer'],
                                    'canSubmitNow'     => (bool)$negoCanSubmitNow,
                                    'remainingQuota'   => (int)$negoRemainingQuota,
                                    'severeDiscountGt' => (int)$negoRules['severe_discount_gt'],
                                    'options'          => $negoRules['options'],
                                ], JSON_UNESCAPED_UNICODE) ?>;

            // Logika Dialog Modal dan Wheel Picker Nego
            const modalNego = document.getElementById('modal-nego');
            const btnNego = document.getElementById('btn-nego');
            const closeDialogButtons = document.querySelectorAll('.close-dialog');
            const toast = document.getElementById('toast-msg');
            const toastText = document.getElementById('toast-text');

            function showToast(message) {
                if (!toast || !toastText) return;
                toastText.textContent = message;
                toast.classList.remove('hidden');
                setTimeout(function() {
                    toast.classList.add('hidden');
                }, 3500);
            }

            const fmtRpNego = function(n) {
                return 'Rp ' + Math.round(n).toLocaleString('id-ID');
            };

            const wheelDrum = document.getElementById('nego-wheel-drum');
            const offerReadout = document.getElementById('nego-offer-readout');
            const zoneBadge = document.getElementById('nego-zone-badge');
            const savingsLabel = document.getElementById('nego-savings-label');
            const gaugeLocked = document.getElementById('nego-gauge-locked');
            const gaugeFill = document.getElementById('nego-gauge-fill');
            const zoneDesc = document.getElementById('nego-zone-desc');
            const quickChipsWrap = document.getElementById('nego-quick-chips');
            const btnStepDown = document.getElementById('nego-step-down');
            const btnStepUp = document.getElementById('nego-step-up');
            const negoCatatanInput = document.getElementById('nego-catatan');

            const negoOptions = Array.isArray(negoConfig.options) ? negoConfig.options : [];
            let activeNegoIdx = Math.max(0, negoOptions.indexOf(negoConfig.defaultOffer));
            let lastTickedIdx = -1;
            let displayedOfferVal = negoOptions[activeNegoIdx] || negoConfig.defaultOffer;
            let offerAnimFrame = null;
            let negoAudioCtx = null;

            function playNegoTick() {
                try {
                    if (navigator.vibrate) navigator.vibrate(4);
                    if (!negoAudioCtx) {
                        const AudioCtx = window.AudioContext || window.webkitAudioContext;
                        if (!AudioCtx) return;
                        negoAudioCtx = new AudioCtx();
                    }
                    if (negoAudioCtx.state === 'suspended') negoAudioCtx.resume();
                    const now = negoAudioCtx.currentTime;
                    const osc = negoAudioCtx.createOscillator();
                    const gain = negoAudioCtx.createGain();
                    osc.type = 'triangle';
                    osc.frequency.setValueAtTime(860, now);
                    osc.frequency.exponentialRampToValueAtTime(300, now + 0.016);
                    gain.gain.setValueAtTime(0.03, now);
                    gain.gain.exponentialRampToValueAtTime(0.0008, now + 0.018);
                    osc.connect(gain);
                    gain.connect(negoAudioCtx.destination);
                    osc.start(now);
                    osc.stop(now + 0.02);
                } catch (_) {}
            }

            function negoRowHeight() {
                if (!wheelDrum) return 36;
                const wrap = wheelDrum.closest('.nego-drum-wrap');
                return wrap ? (parseFloat(getComputedStyle(wrap).getPropertyValue('--nego-row-h')) || 36) : 36;
            }

            function animateNegoReadout(target) {
                if (!offerReadout) return;
                if (offerAnimFrame) cancelAnimationFrame(offerAnimFrame);
                const start = displayedOfferVal || target;
                if (Math.abs(target - start) === 0) {
                    offerReadout.textContent = fmtRpNego(target);
                    displayedOfferVal = target;
                    return;
                }
                const duration = 120;
                const t0 = performance.now();

                function stepFrame(now) {
                    const p = Math.min(1, (now - t0) / duration);
                    const eased = 1 - Math.pow(1 - p, 3);
                    const val = Math.round(start + (target - start) * eased);
                    offerReadout.textContent = fmtRpNego(val);
                    if (p < 1) {
                        offerAnimFrame = requestAnimationFrame(stepFrame);
                    } else {
                        displayedOfferVal = target;
                        offerReadout.textContent = fmtRpNego(target);
                    }
                }
                offerAnimFrame = requestAnimationFrame(stepFrame);
            }

            function updateNegoUI(amount, animate) {
                const hargaAsli = negoConfig.hargaAsli;
                const diff = Math.max(0, hargaAsli - amount);
                const discountPct = Math.max(1, Math.round((diff / hargaAsli) * 100));

                if (offerReadout) {
                    if (animate) {
                        animateNegoReadout(amount);
                        offerReadout.classList.remove('nego-tick-settle');
                        void offerReadout.offsetWidth;
                        offerReadout.classList.add('nego-tick-settle');
                    } else {
                        displayedOfferVal = amount;
                        offerReadout.textContent = fmtRpNego(amount);
                    }
                }

                if (savingsLabel) savingsLabel.textContent = 'Hemat ' + fmtRpNego(diff);

                let badgeCls = 'bg-gray-100 text-gray-700';
                let fillCls = 'bg-[#52525B]';
                let zoneText = 'Dekat harga asli';
                if (discountPct > negoConfig.severeDiscountGt) {
                    badgeCls = 'bg-amber-50 text-amber-800';
                    fillCls = 'bg-amber-600/80';
                    zoneText = 'Potongan besar';
                } else if (discountPct > 12) {
                    badgeCls = 'bg-gray-100 text-gray-700';
                    fillCls = 'bg-[#52525B]';
                    zoneText = 'Tawaran menengah';
                }

                if (zoneBadge) {
                    zoneBadge.textContent = '-' + discountPct + '%';
                    zoneBadge.className = 'font-semibold px-1.5 py-0.5 rounded tabular-nums transition-colors duration-200 ' + badgeCls;
                }
                if (zoneDesc) zoneDesc.textContent = zoneText;

                const span = Math.max(1, hargaAsli - negoConfig.baseMin);
                const hasRejectedLock = negoConfig.lastRejected > 0 && negoConfig.effectiveMin > negoConfig.baseMin;
                const lockedPct = hasRejectedLock ?
                    Math.max(0, Math.min(95, ((negoConfig.effectiveMin - negoConfig.baseMin) / span) * 100)) :
                    0;
                const currentPct = Math.max(lockedPct + 2, Math.min(100, ((amount - negoConfig.baseMin) / span) * 100));

                if (gaugeLocked) {
                    gaugeLocked.classList.toggle('hidden', !hasRejectedLock || lockedPct <= 0);
                    gaugeLocked.style.width = lockedPct.toFixed(1) + '%';
                }
                if (gaugeFill) {
                    gaugeFill.className = 'absolute top-0 bottom-0 rounded-full transition-all duration-200 ease-out ' + fillCls;
                    gaugeFill.style.left = lockedPct.toFixed(1) + '%';
                    gaugeFill.style.width = Math.max(3, currentPct - lockedPct).toFixed(1) + '%';
                }

                if (btnStepDown) btnStepDown.disabled = activeNegoIdx <= 0;
                if (btnStepUp) btnStepUp.disabled = activeNegoIdx >= negoOptions.length - 1;

                if (quickChipsWrap) {
                    quickChipsWrap.querySelectorAll('button[data-amount]').forEach(function(chip) {
                        const isMatch = Number(chip.dataset.amount) === amount;
                        chip.className = 'min-h-[30px] px-2.5 py-1 rounded border text-xs font-semibold tabular-nums transition active:scale-95 cursor-pointer ' + (
                            isMatch ?
                            'bg-[#272727] text-white border-[#272727]' :
                            'bg-white text-gray-600 border-gray-200 hover:border-gray-400 hover:text-gray-900'
                        );
                    });
                }
            }

            function scrollNegoToIndex(idx, smooth) {
                if (!wheelDrum || negoOptions.length === 0) return;
                const clamped = Math.max(0, Math.min(negoOptions.length - 1, idx));
                wheelDrum.scrollTo({
                    top: clamped * negoRowHeight(),
                    behavior: smooth ? 'smooth' : 'auto'
                });
            }

            function applyNegoDrum3D() {
                if (!wheelDrum || negoOptions.length === 0) return;
                const rh = negoRowHeight();
                const scrollIndex = wheelDrum.scrollTop / rh;
                const nodes = wheelDrum.querySelectorAll('.nego-drum-item');
                const nearest = Math.max(0, Math.min(negoOptions.length - 1, Math.round(scrollIndex)));

                nodes.forEach(function(node, idx) {
                    const dist = idx - scrollIndex;
                    const clamped = Math.min(Math.abs(dist), 2.5);
                    const rotateX = Math.max(-42, Math.min(42, -dist * 17));
                    const scale = 1 - clamped * 0.08;
                    const opacity = Math.max(0.22, 1 - clamped * 0.34);
                    const isCenter = idx === nearest;

                    node.style.transform = 'rotateX(' + rotateX.toFixed(1) + 'deg) scale(' + scale.toFixed(3) + ')';
                    node.style.opacity = opacity.toFixed(3);
                    node.classList.toggle('text-[#111827]', isCenter);
                    node.classList.toggle('font-extrabold', isCenter);
                    node.classList.toggle('text-gray-400', !isCenter);
                    node.classList.toggle('font-semibold', !isCenter);
                    node.setAttribute('aria-selected', String(isCenter));

                    const pctTag = node.querySelector('.nego-row-pct');
                    if (pctTag) {
                        pctTag.classList.toggle('bg-gray-100', isCenter);
                        pctTag.classList.toggle('text-gray-700', isCenter);
                        pctTag.classList.toggle('text-gray-400', !isCenter);
                    }
                });

                if (nearest !== lastTickedIdx && negoOptions[nearest] !== undefined) {
                    const wasInit = lastTickedIdx !== -1;
                    lastTickedIdx = nearest;
                    activeNegoIdx = nearest;
                    if (wasInit) {
                        playNegoTick();
                    }
                    updateNegoUI(negoOptions[nearest], wasInit);
                }
            }

            function alignNegoWheel() {
                if (!wheelDrum || negoOptions.length === 0) return;
                const rh = negoRowHeight();
                wheelDrum.scrollTop = activeNegoIdx * rh;
                applyNegoDrum3D();
            }

            if (wheelDrum && negoOptions.length > 0) {
                const topSpacer = document.createElement('div');
                topSpacer.className = 'nego-drum-spacer pointer-events-none';
                topSpacer.setAttribute('aria-hidden', 'true');
                wheelDrum.appendChild(topSpacer);

                negoOptions.forEach(function(val, idx) {
                    const pct = Math.max(1, Math.round(((negoConfig.hargaAsli - val) / negoConfig.hargaAsli) * 100));
                    const row = document.createElement('div');
                    row.className = 'nego-drum-item flex items-center justify-center gap-2.5 px-3 leading-none tabular-nums select-none snap-center snap-always cursor-pointer';
                    row.dataset.index = String(idx);
                    row.setAttribute('role', 'option');
                    row.setAttribute('aria-selected', 'false');
                    row.innerHTML =
                        '<span class="text-sm sm:text-[15px] tracking-tight">' + fmtRpNego(val) + '</span>' +
                        '<span class="nego-row-pct text-[11px] font-semibold px-1.5 py-0.5 rounded transition-colors duration-150">-' + pct + '%</span>';
                    wheelDrum.appendChild(row);
                });

                wheelDrum.appendChild(topSpacer.cloneNode(true));

                // Render Quick Chips (-5%, -10%, -15%, -25%)
                if (quickChipsWrap) {
                    const chipSeen = new Set();
                    [5, 10, 15, 25].forEach(function(pct) {
                        const raw = negoConfig.hargaAsli * (1 - pct / 100);
                        const snapped = Math.round(raw / negoConfig.step) * negoConfig.step;
                        if (snapped < negoConfig.effectiveMin || snapped > negoConfig.maxValid || chipSeen.has(snapped)) return;
                        chipSeen.add(snapped);

                        const chip = document.createElement('button');
                        chip.type = 'button';
                        chip.dataset.amount = String(snapped);
                        chip.textContent = '-' + pct + '%';
                        chip.title = fmtRpNego(snapped);
                        chip.addEventListener('click', function() {
                            const idx = negoOptions.indexOf(snapped);
                            if (idx !== -1) scrollNegoToIndex(idx, true);
                        });
                        quickChipsWrap.appendChild(chip);
                    });

                    if (chipSeen.size === 0) {
                        const note = document.createElement('span');
                        note.className = 'text-xs text-gray-400';
                        note.textContent = 'Pilih langsung di roda';
                        quickChipsWrap.appendChild(note);
                    }
                }

                let isDragging = false;
                let hasDragged = false;
                let startY = 0;
                let startScrollTop = 0;
                let lastY = 0;
                let lastTime = 0;
                let velocityY = 0;
                let preventClickUntil = 0;
                let snapTimer = null;
                let rafScroll = null;

                wheelDrum.addEventListener('scroll', function() {
                    if (!rafScroll) {
                        rafScroll = requestAnimationFrame(function() {
                            rafScroll = null;
                            applyNegoDrum3D();
                        });
                    }
                    if (isDragging) return;
                    clearTimeout(snapTimer);
                    snapTimer = setTimeout(function() {
                        const settled = Math.max(0, Math.min(negoOptions.length - 1, Math.round(wheelDrum.scrollTop / negoRowHeight())));
                        scrollNegoToIndex(settled, true);
                    }, 90);
                }, {
                    passive: true
                });

                wheelDrum.addEventListener('dragstart', function(e) {
                    e.preventDefault();
                });

                wheelDrum.addEventListener('pointerdown', function(e) {
                    if (e.pointerType !== 'mouse' || e.button !== 0) return;
                    isDragging = true;
                    hasDragged = false;
                    startY = e.clientY;
                    lastY = e.clientY;
                    lastTime = performance.now();
                    velocityY = 0;
                    startScrollTop = wheelDrum.scrollTop;

                    wheelDrum.focus();
                    wheelDrum.classList.add('is-dragging');
                    wheelDrum.style.scrollBehavior = 'auto';
                    wheelDrum.style.scrollSnapType = 'none';
                    wheelDrum.setPointerCapture(e.pointerId);
                });

                wheelDrum.addEventListener('pointermove', function(e) {
                    if (!isDragging) return;
                    const dy = e.clientY - startY;
                    if (!hasDragged && Math.abs(dy) > 3) hasDragged = true;

                    const now = performance.now();
                    const dt = now - lastTime;
                    if (dt > 0) {
                        const v = (e.clientY - lastY) / dt;
                        velocityY = v * 0.6 + velocityY * 0.4;
                        lastY = e.clientY;
                        lastTime = now;
                    }
                    wheelDrum.scrollTop = startScrollTop - dy;
                });

                const endNegoDrag = function(e) {
                    if (!isDragging) return;
                    isDragging = false;
                    wheelDrum.classList.remove('is-dragging');
                    if (wheelDrum.hasPointerCapture(e.pointerId)) wheelDrum.releasePointerCapture(e.pointerId);
                    wheelDrum.style.removeProperty('scroll-snap-type');
                    wheelDrum.style.removeProperty('scroll-behavior');

                    if (hasDragged) {
                        preventClickUntil = performance.now() + 100;
                        if (performance.now() - lastTime > 80) velocityY = 0;
                        const projected = wheelDrum.scrollTop - velocityY * 115;
                        const target = Math.max(0, Math.min(negoOptions.length - 1, Math.round(projected / negoRowHeight())));
                        scrollNegoToIndex(target, true);
                    } else {
                        const clicked = e.target.closest('.nego-drum-item');
                        if (clicked && wheelDrum.contains(clicked)) {
                            scrollNegoToIndex(Number(clicked.dataset.index), true);
                        } else {
                            scrollNegoToIndex(Math.round(wheelDrum.scrollTop / negoRowHeight()), true);
                        }
                    }
                };

                wheelDrum.addEventListener('pointerup', endNegoDrag);
                wheelDrum.addEventListener('pointercancel', endNegoDrag);

                wheelDrum.addEventListener('click', function(e) {
                    if (performance.now() < preventClickUntil) {
                        e.preventDefault();
                        e.stopPropagation();
                        return;
                    }
                    const clicked = e.target.closest('.nego-drum-item');
                    if (clicked && wheelDrum.contains(clicked)) {
                        const idx = Number(clicked.dataset.index);
                        if (idx !== activeNegoIdx) scrollNegoToIndex(idx, true);
                    }
                }, true);

                wheelDrum.addEventListener('keydown', function(e) {
                    if (!['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'].includes(e.key)) return;
                    e.preventDefault();
                    let next = activeNegoIdx;
                    if (e.key === 'ArrowUp') next -= 1;
                    if (e.key === 'ArrowDown') next += 1;
                    if (e.key === 'PageUp') next -= 4;
                    if (e.key === 'PageDown') next += 4;
                    if (e.key === 'Home') next = 0;
                    if (e.key === 'End') next = negoOptions.length - 1;
                    scrollNegoToIndex(next, true);
                });

                if (btnStepDown) {
                    btnStepDown.addEventListener('click', function() {
                        if (activeNegoIdx > 0) scrollNegoToIndex(activeNegoIdx - 1, true);
                    });
                }
                if (btnStepUp) {
                    btnStepUp.addEventListener('click', function() {
                        if (activeNegoIdx < negoOptions.length - 1) scrollNegoToIndex(activeNegoIdx + 1, true);
                    });
                }

                updateNegoUI(negoOptions[activeNegoIdx], false);
            }

            function openNegoModal() {
                if (!modalNego) return;
                modalNego.showModal();
                requestAnimationFrame(function() {
                    requestAnimationFrame(alignNegoWheel);
                });
            }

            if (btnNego && modalNego) {
                btnNego.addEventListener('click', openNegoModal);
                modalNego.addEventListener('click', function(e) {
                    if (e.target === modalNego) modalNego.close();
                });
            }

            // Auto-open modal nego bila diakses melalui hash #nego dari search.php
            if (window.location.hash === '#nego' && btnNego && modalNego) {
                openNegoModal();
            }

            closeDialogButtons.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    if (modalNego && modalNego.open) modalNego.close();
                });
            });

            const submitTawaran = document.getElementById('submit-tawaran');

            function dispatchNegoForm(nominal) {
                if (submitTawaran) submitTawaran.disabled = true;
                if (modalNego && modalNego.open) modalNego.close();

                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'detail_produk.php?id=<?= (int)$idProduk ?>';
                form.className = 'hidden';

                const fields = {
                    csrf_token: <?= json_encode($csrfCheckout, JSON_UNESCAPED_UNICODE) ?>,
                    action: 'ajukan_nego',
                    produk_id: '<?= (int)$idProduk ?>',
                    nominal: String(nominal),
                    qty: String(getSelectedQty()),
                    catatan: negoCatatanInput ? negoCatatanInput.value.trim().slice(0, 255) : ''
                };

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

            if (submitTawaran) {
                submitTawaran.addEventListener('click', function() {
                    if (!negoConfig.canSubmitNow || negoOptions.length === 0) return;
                    const nominal = negoOptions[activeNegoIdx];
                    if (!nominal || nominal < negoConfig.effectiveMin || nominal > negoConfig.maxValid) {
                        showToast('Pilih nominal penawaran yang valid.');
                        return;
                    }

                    const discountPct = Math.max(1, Math.round(((negoConfig.hargaAsli - nominal) / negoConfig.hargaAsli) * 100));
                    if (discountPct > negoConfig.severeDiscountGt && typeof window.looteConfirm === 'function') {
                        const sisaInfo = negoConfig.remainingQuota < 3 ?
                            ' (sisa ' + negoConfig.remainingQuota + 'x kesempatan hari ini)' :
                            '';
                        window.looteConfirm({
                            variant: 'warning',
                            title: 'Tawaran Terlalu Sadis (-' + discountPct + '%)',
                            message: 'Nominal ' + fmtRpNego(nominal) + ' terpaut jauh dari harga asli (' + fmtRpNego(negoConfig.hargaAsli) + '), sehingga kemungkinan besar akan ditolak penjual. Kesempatan pengajuan negosiasi dibatasi maksimal 3x per hari' + sisaInfo + ', dan setelah ditolak kamu harus menunggu 30 menit serta menaikkan tawaran.',
                            confirmText: 'Tetap Kirim Tawaran',
                            cancelText: 'Ubah Tawaran',
                            onConfirm: function() {
                                dispatchNegoForm(nominal);
                            }
                        });
                        return;
                    }

                    dispatchNegoForm(nominal);
                });
            }

            // Pemilih Jumlah Beli (Quantity Stepper) & Subtotal
            const hargaSatuan = <?= (int)$hargaProduk ?>;
            const maxStok = <?= max(1, (int)$stokProduk) ?>;
            const inputQty = document.getElementById('input-qty');
            const btnQtyMinus = document.getElementById('btn-qty-minus');
            const btnQtyPlus = document.getElementById('btn-qty-plus');
            const subtotalDisplay = document.getElementById('subtotal-display');

            function getSelectedQty() {
                if (!inputQty) return 1;
                const parsed = parseInt(inputQty.value, 10);
                if (isNaN(parsed) || parsed < 1) return 1;
                return Math.min(parsed, maxStok);
            }

            function syncQtyUI(nextQty) {
                const clamped = Math.max(1, Math.min(nextQty, maxStok));
                if (inputQty) inputQty.value = String(clamped);
                if (btnQtyMinus) btnQtyMinus.disabled = clamped <= 1;
                if (btnQtyPlus) btnQtyPlus.disabled = clamped >= maxStok;
                if (subtotalDisplay) {
                    subtotalDisplay.textContent = 'Rp ' + (hargaSatuan * clamped).toLocaleString('id-ID');
                }
            }

            if (inputQty) {
                if (btnQtyMinus) {
                    btnQtyMinus.addEventListener('click', function() {
                        syncQtyUI(getSelectedQty() - 1);
                    });
                }
                if (btnQtyPlus) {
                    btnQtyPlus.addEventListener('click', function() {
                        syncQtyUI(getSelectedQty() + 1);
                    });
                }
                inputQty.addEventListener('change', function() {
                    syncQtyUI(getSelectedQty());
                });
                syncQtyUI(1);
            }

            // Keranjang & Beli Sekarang
            const btnCart = document.getElementById('btn-cart');
            if (btnCart) {
                btnCart.addEventListener('click', function() {
                    const idProduk = this.getAttribute('data-id') || '<?= (int)$idProduk ?>';
                    const qty = getSelectedQty();
                    const formData = new FormData();
                    formData.append('action', 'add_to_cart');
                    formData.append('produk_id', idProduk);
                    formData.append('qty', String(qty));

                    btnCart.disabled = true;
                    fetch('cart.php', {
                            method: 'POST',
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: formData
                        })
                        .then(res => res.json())
                        .then(data => {
                            btnCart.disabled = false;
                            if (data.success) {
                                showToast(data.message || (namaProduk + ' (' + qty + ' pcs) berhasil ditambahkan ke keranjang!'));
                            } else {
                                showToast(data.message || 'Gagal menambahkan ke keranjang.');
                            }
                        })
                        .catch(() => {
                            btnCart.disabled = false;
                            showToast('Terjadi kesalahan saat menambahkan ke keranjang.');
                        });
                });
            }

            const btnBuy = document.getElementById('btn-buy');
            if (btnBuy) {
                btnBuy.addEventListener('click', function() {
                    const idProduk = this.getAttribute('data-id') || '<?= (int)$idProduk ?>';
                    const qty = getSelectedQty();
                    btnBuy.disabled = true;

                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = 'checkout.php';
                    form.className = 'hidden';

                    const fields = {
                        csrf_token: <?= json_encode($csrfCheckout, JSON_UNESCAPED_UNICODE) ?>,
                        action: 'init_checkout',
                        source: 'buy_now',
                        produk_id: String(idProduk),
                        qty: String(qty)
                    };

                    Object.keys(fields).forEach(function(key) {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = key;
                        input.value = fields[key];
                        form.appendChild(input);
                    });

                    document.body.appendChild(form);
                    form.submit();
                });
            }

            const initialCheckoutFlash = <?= json_encode($checkoutFlashMessage, JSON_UNESCAPED_UNICODE) ?>;
            if (initialCheckoutFlash) {
                showToast(initialCheckoutFlash);
            }

            // Lightbox Preview Foto Ulasan (selaras dengan Detail Pengajuan Return)
            const reviewLightbox = document.getElementById('modal-lightbox-ulasan');
            const reviewLightboxImg = document.getElementById('review-lightbox-img');
            const reviewLightboxCaption = document.getElementById('review-lightbox-caption');

            document.addEventListener('click', function(e) {
                const lbTrigger = e.target.closest('[data-review-lightbox-src]');
                if (lbTrigger && reviewLightbox && reviewLightboxImg) {
                    const src = lbTrigger.getAttribute('data-review-lightbox-src') || '';
                    const alt = lbTrigger.getAttribute('data-review-lightbox-alt') || 'Foto ulasan';
                    reviewLightboxImg.src = src;
                    reviewLightboxImg.alt = alt;
                    if (reviewLightboxCaption) reviewLightboxCaption.textContent = alt;
                    if (!reviewLightbox.open) reviewLightbox.showModal();
                    return;
                }
                if (e.target.closest('[data-close-review-lightbox]') && reviewLightbox && reviewLightbox.open) {
                    reviewLightbox.close();
                }
            });

            if (reviewLightbox) {
                reviewLightbox.addEventListener('click', function(e) {
                    if (e.target === reviewLightbox) reviewLightbox.close();
                });
            }
        });
    </script>

    <!-- Lightbox Preview Foto Ulasan -->
    <style>
        #modal-lightbox-ulasan::backdrop {
            background: rgba(24, 24, 27, 0.55);
            backdrop-filter: blur(2px);
        }
    </style>
    <dialog id="modal-lightbox-ulasan"
        aria-label="Pratinjau foto ulasan pembeli"
        class="p-0 bg-transparent max-w-3xl w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-[#18181B] rounded-[4px] overflow-hidden shadow-2xl">
            <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-white/10">
                <p id="review-lightbox-caption" class="text-xs font-medium text-gray-200 truncate"></p>
                <button type="button" data-close-review-lightbox
                    aria-label="Tutup pratinjau foto"
                    class="w-8 h-8 flex items-center justify-center text-gray-300 hover:text-white hover:bg-white/10 rounded-[2px] transition shrink-0 cursor-pointer">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>
            <div class="p-3 sm:p-4 flex items-center justify-center bg-black/40">
                <img id="review-lightbox-img" src="" alt="" class="max-h-[72vh] max-w-full w-auto h-auto object-contain rounded-[2px]" />
            </div>
        </div>
    </dialog>
</body>

</html>