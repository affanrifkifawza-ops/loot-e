<?php
// profile.php - Halaman Profil Saya (Pratinjau & Edit Profil Publik dari Sisi Seller)
require_once dirname(__DIR__, 2) . "/includes/auth.php";
require_once "config/helpers.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=profile.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
ensureProfileSchemaColumns($db);
$userId = (int)$_SESSION['user_id'];

$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, no_hp, alamat, deskripsi_toko, foto_profil, is_verified, created_at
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

// Sinkronkan session dengan data terbaru dari database
$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];
$_SESSION['foto_profil'] = $userRow['foto_profil'] ?? null;

// CSRF token untuk form edit profil toko
if (empty($_SESSION['csrf_profile_toko'])) {
    $_SESSION['csrf_profile_toko'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_profile_toko'];

$flash = null;
if (!empty($_SESSION['profile_toko_flash']) && is_array($_SESSION['profile_toko_flash'])) {
    $flash = $_SESSION['profile_toko_flash'];
    unset($_SESSION['profile_toko_flash']);
}

$formNama          = (string)$userRow['nama'];
$formDeskripsiToko = trim((string)($userRow['deskripsi_toko'] ?? ''));
$modalError        = '';
$openEditModal     = false;

// Proses update nama & deskripsi toko (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_store_profile') {
    $postedToken   = (string)($_POST['csrf_token'] ?? '');
    $namaBaru      = trim((string)($_POST['nama_toko'] ?? ''));
    $deskripsiBaru = trim((string)($_POST['deskripsi_toko'] ?? ''));

    $formNama          = $namaBaru;
    $formDeskripsiToko = $deskripsiBaru;

    if (!hash_equals($csrfToken, $postedToken)) {
        $modalError    = 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.';
        $openEditModal = true;
    } elseif ($namaBaru === '') {
        $modalError    = 'Nama toko / penjual wajib diisi.';
        $openEditModal = true;
    } elseif (mb_strlen($namaBaru) > 100) {
        $modalError    = 'Nama toko / penjual maksimal 100 karakter.';
        $openEditModal = true;
    } elseif (mb_strlen($deskripsiBaru) > 300) {
        $modalError    = 'Deskripsi toko maksimal 300 karakter.';
        $openEditModal = true;
    } else {
        try {
            $stmtUpdate = $db->prepare("
                UPDATE pengguna
                SET nama = ?, deskripsi_toko = ?
                WHERE id = ?
            ");
            $stmtUpdate->execute([
                $namaBaru,
                $deskripsiBaru !== '' ? $deskripsiBaru : null,
                $userId,
            ]);

            $_SESSION['nama'] = $namaBaru;
            $_SESSION['profile_toko_flash'] = [
                'type'    => 'success',
                'message' => 'Profil toko berhasil diperbarui.',
            ];

            header("Location: profile.php");
            exit;
        } catch (PDOException $e) {
            $modalError    = 'Gagal menyimpan perubahan profil toko. Silakan coba lagi.';
            $openEditModal = true;
        }
    }
}

// Statistik toko real dari database
$sellerStats = [
    'produk_aktif'    => 0,
    'produk_terjual'  => 0,
    'rating_toko'     => 0.0,
    'total_ulasan'    => 0,
    'pesanan_selesai' => 0,
    'pesanan_total'   => 0,
];

$stmtStats = $db->prepare("
    SELECT
        (SELECT COUNT(*)
         FROM produk
         WHERE id_penjual = ? AND status_produk = 'tersedia' AND stok > 0) AS produk_aktif,
        (SELECT COALESCE(SUM(dp.kuantitas), 0)
         FROM detail_pesanan dp
         JOIN produk pr ON dp.id_produk = pr.id
         JOIN pesanan ps ON dp.id_pesanan = ps.id
         WHERE pr.id_penjual = ? AND ps.status_pesanan = 'selesai') AS produk_terjual,
        (SELECT COALESCE(AVG(u.rating), 0)
         FROM ulasan u
         JOIN produk pr ON u.id_produk = pr.id
         WHERE pr.id_penjual = ?) AS rating_toko,
        (SELECT COUNT(u.id)
         FROM ulasan u
         JOIN produk pr ON u.id_produk = pr.id
         WHERE pr.id_penjual = ?) AS total_ulasan,
        (SELECT COUNT(DISTINCT ps.id)
         FROM pesanan ps
         JOIN detail_pesanan dp ON dp.id_pesanan = ps.id
         JOIN produk pr ON dp.id_produk = pr.id
         WHERE pr.id_penjual = ? AND ps.status_pesanan = 'selesai') AS pesanan_selesai,
        (SELECT COUNT(DISTINCT ps.id)
         FROM pesanan ps
         JOIN detail_pesanan dp ON dp.id_pesanan = ps.id
         JOIN produk pr ON dp.id_produk = pr.id
         WHERE pr.id_penjual = ? AND ps.status_pesanan != 'menunggu_pembayaran') AS pesanan_total
");
$stmtStats->execute([$userId, $userId, $userId, $userId, $userId, $userId]);
$statsRow = $stmtStats->fetch();
if ($statsRow) {
    $sellerStats = [
        'produk_aktif'    => (int)$statsRow['produk_aktif'],
        'produk_terjual'  => (int)$statsRow['produk_terjual'],
        'rating_toko'     => (float)$statsRow['rating_toko'],
        'total_ulasan'    => (int)$statsRow['total_ulasan'],
        'pesanan_selesai' => (int)$statsRow['pesanan_selesai'],
        'pesanan_total'   => (int)$statsRow['pesanan_total'],
    ];
}

// Daftar kategori dinamis untuk dropdown filter ringkas
$stmtKat = $db->prepare("
    SELECT k.id, k.nama_kategori, COUNT(p.id) AS total_produk
    FROM kategori k
    JOIN produk p ON p.id_kategori = k.id
    WHERE p.id_penjual = ? AND p.status_produk = 'tersedia' AND p.stok > 0
    GROUP BY k.id, k.nama_kategori
    ORDER BY total_produk DESC, k.nama_kategori ASC
");
$stmtKat->execute([$userId]);
$kategoriList = $stmtKat->fetchAll();

// Daftar produk aktif milik seller (format kompatibel dengan components/product_card.php)
$stmtProduk = $db->prepare("
    SELECT
        p.id,
        p.id_penjual,
        p.id_kategori,
        p.nama_produk,
        p.foto,
        p.harga,
        p.stok,
        p.kondisi,
        p.bisa_nego,
        p.bisa_barter,
        p.created_at,
        k.nama_kategori,
        u.nama AS nama_penjual,
        u.alamat AS alamat_penjual,
        u.foto_profil AS foto_penjual,
        u.is_verified AS penjual_verified,
        COALESCE(rev.avg_rating, 0) AS avg_rating,
        COALESCE(rev.total_reviews, 0) AS total_reviews,
        COALESCE(sls.total_terjual, 0) AS total_terjual
    FROM produk p
    JOIN kategori k ON p.id_kategori = k.id
    JOIN pengguna u ON p.id_penjual = u.id
    LEFT JOIN (
        SELECT id_produk, AVG(rating) AS avg_rating, COUNT(*) AS total_reviews
        FROM ulasan
        GROUP BY id_produk
    ) rev ON rev.id_produk = p.id
    LEFT JOIN (
        SELECT dp.id_produk, SUM(dp.kuantitas) AS total_terjual
        FROM detail_pesanan dp
        JOIN pesanan ps ON dp.id_pesanan = ps.id
        WHERE ps.status_pesanan = 'selesai'
        GROUP BY dp.id_produk
    ) sls ON sls.id_produk = p.id
    WHERE p.id_penjual = ? AND p.status_produk = 'tersedia' AND p.stok > 0
    ORDER BY COALESCE(sls.total_terjual, 0) DESC, p.created_at DESC
");
$stmtProduk->execute([$userId]);
$produkList = $stmtProduk->fetchAll();

// Ulasan pembeli
$ulasanList   = [];
$ratingCounts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

$stmtUlasan = $db->prepare("
    SELECT
        ul.id,
        ul.id_produk,
        ul.rating,
        ul.komentar,
        ul.foto_ulasan,
        ul.created_at,
        p.nama_produk,
        pb.nama AS nama_pembeli
    FROM ulasan ul
    JOIN produk p ON ul.id_produk = p.id
    JOIN pesanan ps ON ul.id_pesanan = ps.id
    JOIN pengguna pb ON ps.id_pembeli = pb.id
    WHERE p.id_penjual = ?
    ORDER BY ul.created_at DESC
");
$stmtUlasan->execute([$userId]);
$rawUlasan = $stmtUlasan->fetchAll();

foreach ($rawUlasan as $row) {
    $bintang = max(1, min(5, (int)$row['rating']));
    $ratingCounts[$bintang]++;

    $fotos = [];
    if (!empty($row['foto_ulasan'])) {
        $decodedFoto = json_decode((string)$row['foto_ulasan'], true);
        if (is_array($decodedFoto)) {
            foreach ($decodedFoto as $fp) {
                if (is_string($fp) && trim($fp) !== '') {
                    $fotos[] = trim($fp);
                }
            }
        }
    }

    $row['rating_int'] = $bintang;
    $row['fotos']      = $fotos;
    $ulasanList[]      = $row;
}

function formatWaktuRelatif(?string $datetime): string
{
    if ($datetime === null || trim($datetime) === '') {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '-';
    }
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'Baru saja';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' menit lalu';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' jam lalu';
    }
    if ($diff < 604800) {
        return floor($diff / 86400) . ' hari lalu';
    }
    if ($diff < 2592000) {
        return floor($diff / 604800) . ' minggu lalu';
    }
    if ($diff < 31536000) {
        return floor($diff / 2592000) . ' bulan lalu';
    }
    return floor($diff / 31536000) . ' tahun lalu';
}

$totalUlasan   = count($ulasanList);
$ulasanPuas    = $ratingCounts[5] + $ratingCounts[4];
$persenPuas    = $totalUlasan > 0 ? (int)round(($ulasanPuas / $totalUlasan) * 100) : 0;
$ratingPercent = [];
foreach ([5, 4, 3, 2, 1] as $starKey) {
    if ($totalUlasan > 0) {
        $rawPct = ($ratingCounts[$starKey] / $totalUlasan) * 100;
        $ratingPercent[$starKey] = ($rawPct > 0 && $rawPct < 1) ? round($rawPct, 1) : (int)round($rawPct);
    } else {
        $ratingPercent[$starKey] = 0;
    }
}

$currentUser = getCurrentUser();
$navActivePage = 'profile';

$isVerified       = (int)$userRow['is_verified'] === 1;
$sellerNama       = (string)$userRow['nama'];
$sellerDeskripsi  = trim((string)($userRow['deskripsi_toko'] ?? ''));
$sellerFotoProfil = resolveFotoProfil($userRow['foto_profil'] ?? null);
$sellerKota       = formatAlamatRingkas($userRow['alamat'] ?? '', true);
$sellerLokasi     = $sellerKota !== '' ? $sellerKota : 'Lokasi belum diisi';
$sellerInisial    = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $sellerNama), 0, 2) ?: 'LE');
$tahunGabung      = !empty($userRow['created_at']) ? date('Y', strtotime((string)$userRow['created_at'])) : date('Y');
$totalProdukAktif = count($produkList);
$persenSelesai    = $sellerStats['pesanan_total'] > 0
    ? (int)round(($sellerStats['pesanan_selesai'] / $sellerStats['pesanan_total']) * 100)
    : 0;

$accountActiveMenu = 'profil';
$accountSidebarUser = [
    'nama'        => $sellerNama,
    'email'       => (string)$userRow['email'],
    'is_verified' => $isVerified ? 1 : 0,
    'foto_profil' => $sellerFotoProfil,
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Profil Saya | Loot-E</title>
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

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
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
            height: 2px;
            background: var(--brand-yellow);
            transform: scaleX(0);
            transform-origin: left center;
            transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
            z-index: 2;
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
            transform: translateY(4px);
            transition: opacity 180ms ease-out, transform 180ms ease-out;
        }

        .loote-card:hover .card-hover-hint {
            opacity: 1;
            transform: translateY(0);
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

<body class="bg-[#F4F4F4] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <!-- Konten Utama -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-8 md:py-10">
        <div class="flex flex-col lg:flex-row items-start gap-6">

            <?php require_once 'components/account_sidebar.php'; ?>

            <!-- Area Konten Utama: Profil Publik Versi Seller (Ringkas, Tanpa Sidebar Kategori) -->
            <section class="flex-1 w-full min-w-0">
                <!-- Header Halaman -->
                <header class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div>
                        <h1 class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                            Profil Saya
                        </h1>
                        <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                            Pratinjau &amp; kelola profil toko publik yang tampil untuk pembeli.
                        </p>
                    </div>
                    <a href="profile_publik.php?id=<?= $userId ?>" target="_blank" rel="noopener noreferrer"
                        class="inline-flex items-center justify-center gap-1.5 bg-white hover:bg-gray-50 text-[#272727] border border-gray-300 text-xs font-semibold px-3.5 py-2 transition shrink-0 self-start sm:self-center">
                        <i class="ph ph-arrow-square-out text-sm" aria-hidden="true"></i>
                        <span>Lihat Profil Publik</span>
                    </a>
                </header>

                <!-- Banner Peringatan Belum Terverifikasi -->
                <?php if (!$isVerified): ?>
                    <div id="banner-verifikasi"
                        class="mt-5 bg-[#F5EFD9] px-5 py-4 sm:px-6 sm:py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div class="flex items-center gap-3.5 min-w-0">
                            <div class="w-11 h-11 rounded-full bg-brand-yellow flex items-center justify-center shrink-0">
                                <i class="ph-bold ph-shield-check text-[22px] text-[#854D0E]" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0">
                                <h2 class="text-sm font-bold text-[#272727] leading-snug">
                                    Belum Terverifikasi
                                </h2>
                                <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                    Selesaikan verifikasi akun terlebih dahulu untuk mulai menjual produk di Loot-E.
                                </p>
                            </div>
                        </div>
                        <a href="verifikasi_akun.php"
                            class="inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] font-bold text-xs sm:text-[13px] px-5 py-2.5 rounded-[2px] transition shrink-0 cursor-pointer self-start sm:self-center">
                            <span>Verifikasi Sekarang</span>
                            <i class="ph ph-arrow-right text-sm font-bold" aria-hidden="true"></i>
                        </a>
                    </div>
                <?php endif; ?>

                <!-- Kartu Header Profil Toko (Editable) -->
                <section class="mt-5 bg-white border border-gray-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.03)] overflow-hidden">
                    <div class="p-5 sm:p-6 flex flex-col xl:flex-row xl:items-start justify-between gap-5">
                        <!-- Kiri: Avatar + Identitas Toko -->
                        <div class="flex items-start gap-4 min-w-0 flex-1">
                            <div class="w-16 h-16 sm:w-[72px] sm:h-[72px] rounded-full bg-[#272727] text-brand-yellow flex items-center justify-center font-extrabold text-xl sm:text-2xl tracking-tight shrink-0 shadow-xs overflow-hidden">
                                <?php if ($sellerFotoProfil !== null): ?>
                                    <img src="<?= htmlspecialchars($sellerFotoProfil, ENT_QUOTES, 'UTF-8') ?>"
                                        alt="Foto profil <?= htmlspecialchars($sellerNama, ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-full h-full object-cover" />
                                <?php else: ?>
                                    <?= htmlspecialchars($sellerInisial, ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="text-lg sm:text-xl font-extrabold text-[#272727] tracking-tight leading-tight truncate">
                                        <?= htmlspecialchars($sellerNama, ENT_QUOTES, 'UTF-8') ?>
                                    </h2>
                                </div>

                                <p class="mt-1 text-xs sm:text-[13px] text-gray-500 flex items-center gap-1.5">
                                    <i class="ph ph-map-pin text-gray-400 text-sm shrink-0" aria-hidden="true"></i>
                                    <span class="truncate"><?= htmlspecialchars($sellerLokasi, ENT_QUOTES, 'UTF-8') ?></span>
                                    <a href="alamat_user.php" class="text-[11px] font-semibold text-gray-500 hover:text-[#272727] underline underline-offset-2 ml-1 shrink-0">
                                        Ubah
                                    </a>
                                </p>

                                <!-- Deskripsi / Bio Toko -->
                                <?php if ($sellerDeskripsi !== ''): ?>
                                    <p class="mt-2.5 text-xs sm:text-[13px] text-gray-600 leading-relaxed whitespace-pre-line">
                                        <?= htmlspecialchars($sellerDeskripsi, ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                <?php else: ?>
                                    <button type="button" data-open-edit-modal
                                        class="mt-2.5 inline-flex items-center gap-1.5 text-xs text-gray-400 hover:text-[#272727] italic transition cursor-pointer">
                                        <i class="ph ph-pencil-simple text-xs not-italic" aria-hidden="true"></i>
                                        <span>Tambahkan deskripsi / bio singkat tentang tokomu...</span>
                                    </button>
                                <?php endif; ?>

                                <!-- Ringkasan Metrik -->
                                <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-gray-600">
                                    <span class="inline-flex items-center gap-1">
                                        <i class="ph-fill ph-star text-brand-yellow text-sm" aria-hidden="true"></i>
                                        <?php if ($sellerStats['total_ulasan'] > 0): ?>
                                            <strong class="font-bold text-[#272727]"><?= number_format($sellerStats['rating_toko'], 1) ?></strong>
                                            <span class="text-gray-500">(<?= number_format($sellerStats['total_ulasan'], 0, ',', '.') ?> ulasan)</span>
                                        <?php else: ?>
                                            <span class="text-gray-500">Belum ada ulasan</span>
                                        <?php endif; ?>
                                    </span>
                                    <span class="hidden sm:inline text-gray-300" aria-hidden="true">|</span>
                                    <span class="inline-flex items-center gap-1.5">
                                        <i class="ph ph-shopping-bag text-gray-400 text-sm" aria-hidden="true"></i>
                                        <strong class="font-bold text-[#272727]"><?= number_format($sellerStats['produk_terjual'], 0, ',', '.') ?></strong>
                                        <span>terjual</span>
                                    </span>
                                    <span class="hidden sm:inline text-gray-300" aria-hidden="true">|</span>
                                    <span class="inline-flex items-center gap-1.5">
                                        <i class="ph ph-package text-gray-400 text-sm" aria-hidden="true"></i>
                                        <strong class="font-bold text-[#272727]"><?= number_format($totalProdukAktif, 0, ',', '.') ?></strong>
                                        <span>produk aktif</span>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Kanan: Tombol Aksi Seller -->
                        <div class="flex flex-wrap xl:flex-col items-stretch sm:items-center xl:items-stretch gap-2 shrink-0 w-full xl:w-44">
                            <button type="button" id="btn-open-edit-store" data-open-edit-modal
                                class="flex-1 xl:flex-none inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] font-bold text-xs px-4 py-2.5 transition cursor-pointer">
                                <i class="ph-bold ph-pencil-simple text-sm" aria-hidden="true"></i>
                                <span>Edit Profil Toko</span>
                            </button>
                            <a href="katalog.php"
                                class="flex-1 xl:flex-none inline-flex items-center justify-center gap-2 bg-[#272727] hover:bg-black text-white font-semibold text-xs px-4 py-2.5 transition">
                                <i class="ph ph-sliders-horizontal text-sm" aria-hidden="true"></i>
                                <span>Kelola Katalog</span>
                            </a>
                        </div>
                    </div>

                    <!-- Strip Metrik Kepercayaan (3 Kolom) -->
                    <div class="border-t border-gray-100 bg-[#FAFAFA] px-5 sm:px-6 py-3">
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 sm:gap-0 sm:divide-x sm:divide-gray-200 text-xs text-gray-600">
                            <div class="flex items-center sm:justify-center gap-2">
                                <i class="ph ph-calendar-blank text-gray-400 text-base shrink-0" aria-hidden="true"></i>
                                <span>Bergabung sejak <strong class="font-semibold text-[#272727]"><?= htmlspecialchars($tahunGabung, ENT_QUOTES, 'UTF-8') ?></strong></span>
                            </div>
                            <div class="flex items-center sm:justify-center gap-2">
                                <i class="ph-fill ph-shopping-bag text-amber-500 text-base shrink-0" aria-hidden="true"></i>
                                <span><strong class="font-semibold text-[#272727]"><?= number_format($sellerStats['produk_terjual'], 0, ',', '.') ?></strong> produk terjual</span>
                            </div>
                            <div class="flex items-center sm:justify-center gap-2">
                                <i class="ph-fill ph-check-circle text-emerald-600 text-base shrink-0" aria-hidden="true"></i>
                                <span><strong class="font-semibold text-[#272727]"><?= $persenSelesai ?>%</strong> pesanan selesai</span>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Navigasi Tab (Produk & Ulasan) -->
                <div class="mt-6 border-b border-gray-200 flex items-center justify-between gap-4">
                    <div class="flex items-center gap-6" role="tablist" aria-label="Menu Profil Toko">
                        <button type="button" role="tab" id="tab-btn-produk" aria-selected="true" aria-controls="panel-produk"
                            class="tab-trigger pb-3 text-sm font-bold text-[#272727] border-b-2 border-brand-yellow transition cursor-pointer">
                            Produk
                            <span class="ml-1 text-xs font-medium text-gray-400">(<?= $totalProdukAktif ?>)</span>
                        </button>
                        <button type="button" role="tab" id="tab-btn-ulasan" aria-selected="false" aria-controls="panel-ulasan"
                            class="tab-trigger pb-3 text-sm font-semibold text-gray-500 hover:text-[#272727] border-b-2 border-transparent transition cursor-pointer">
                            Ulasan
                            <?php if ($sellerStats['total_ulasan'] > 0): ?>
                                <span class="ml-1 text-xs font-medium text-gray-400">(<?= (int)$sellerStats['total_ulasan'] ?>)</span>
                            <?php endif; ?>
                        </button>
                    </div>

                    <?php if ($isVerified): ?>
                        <a href="upload_produk.php"
                            class="hidden sm:inline-flex items-center gap-1.5 text-xs font-bold text-[#272727] hover:text-black pb-2.5 transition">
                            <i class="ph-bold ph-plus text-sm text-[#C99700]" aria-hidden="true"></i>
                            <span>Upload Produk</span>
                        </a>
                    <?php endif; ?>
                </div>

                <!-- PANEL 1: SECTION PRODUK (Versi Ringkas Tanpa Sidebar Kategori) -->
                <section id="panel-produk" role="tabpanel" aria-labelledby="tab-btn-produk" class="mt-5">
                    <!-- Toolbar Pencarian, Filter Kategori Dropdown, Sortir & Opsi Transaksi -->
                    <div class="bg-white border border-gray-200/80 p-3.5 shadow-[0_1px_2px_rgba(0,0,0,0.02)] space-y-3">
                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                            <!-- Search -->
                            <div class="relative flex-1 min-w-0">
                                <i class="ph ph-magnifying-glass text-gray-400 text-base absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" aria-hidden="true"></i>
                                <input type="search" id="store-search-input"
                                    placeholder="Cari produk di etalasemu..."
                                    aria-label="Cari produk di etalase"
                                    class="w-full h-10 pl-10 pr-3.5 bg-white border border-gray-200 text-xs sm:text-sm text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/25 transition" />
                            </div>

                            <!-- Filter Kategori Dropdown (Menggantikan Sidebar Kategori) -->
                            <div class="relative sm:w-48 shrink-0">
                                <select id="store-category-select" aria-label="Filter kategori produk"
                                    class="w-full h-10 pl-3.5 pr-9 bg-white border border-gray-200 text-xs sm:text-sm font-medium text-[#272727] appearance-none focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/25 transition cursor-pointer">
                                    <option value="all">Semua Kategori (<?= $totalProdukAktif ?>)</option>
                                    <?php foreach ($kategoriList as $kat): ?>
                                        <option value="<?= (int)$kat['id'] ?>">
                                            <?= htmlspecialchars($kat['nama_kategori'], ENT_QUOTES, 'UTF-8') ?> (<?= (int)$kat['total_produk'] ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <i class="ph ph-caret-down text-gray-500 text-sm absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" aria-hidden="true"></i>
                            </div>

                            <!-- Sortir -->
                            <div class="relative sm:w-40 shrink-0">
                                <select id="store-sort-select" aria-label="Urutkan produk"
                                    class="w-full h-10 pl-3.5 pr-9 bg-white border border-gray-200 text-xs sm:text-sm font-medium text-[#272727] appearance-none focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/25 transition cursor-pointer">
                                    <option value="terlaris">Terlaris</option>
                                    <option value="terbaru">Terbaru</option>
                                    <option value="harga_asc">Harga Terendah</option>
                                    <option value="harga_desc">Harga Tertinggi</option>
                                </select>
                                <i class="ph ph-caret-down text-gray-500 text-sm absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" aria-hidden="true"></i>
                            </div>
                        </div>

                        <!-- Baris Opsi Transaksi + Counter -->
                        <div class="flex flex-wrap items-center justify-between gap-3 pt-2.5 border-t border-gray-100 text-xs">
                            <div class="flex flex-wrap items-center gap-4 text-gray-700">
                                <label class="inline-flex items-center gap-2 cursor-pointer hover:text-black">
                                    <input type="checkbox" id="filter-nego" value="1"
                                        class="w-3.5 h-3.5 border-gray-300 text-[#272727] accent-[#272727] focus:ring-brand-yellow cursor-pointer" />
                                    <span>Bisa Nego</span>
                                </label>
                                <label class="inline-flex items-center gap-2 cursor-pointer hover:text-black">
                                    <input type="checkbox" id="filter-barter" value="1"
                                        class="w-3.5 h-3.5 border-gray-300 text-[#272727] accent-[#272727] focus:ring-brand-yellow cursor-pointer" />
                                    <span>Bisa Barter</span>
                                </label>
                                <button type="button" id="btn-reset-filter"
                                    class="hidden text-[11px] font-semibold text-gray-500 hover:text-[#272727] underline underline-offset-2 transition cursor-pointer">
                                    Reset filter
                                </button>
                            </div>
                            <p class="text-xs text-gray-500">
                                Menampilkan <strong id="visible-product-count" class="font-semibold text-[#272727]"><?= $totalProdukAktif ?></strong> produk
                            </p>
                        </div>
                    </div>

                    <?php if ($totalProdukAktif === 0): ?>
                        <!-- Empty State: Belum Ada Produk Aktif -->
                        <div class="mt-4 bg-white border border-gray-200/80 p-10 text-center">
                            <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                                <i class="ph ph-package text-2xl" aria-hidden="true"></i>
                            </div>
                            <h3 class="text-sm font-bold text-[#272727]">Belum ada produk aktif di etalase</h3>
                            <p class="text-xs text-gray-500 mt-1 max-w-sm mx-auto leading-relaxed">
                                Produk yang berstatus tersedia dan memiliki stok akan tampil di profil publik tokomu.
                            </p>
                            <?php if ($isVerified): ?>
                                <a href="upload_produk.php"
                                    class="mt-4 inline-flex items-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs px-4 py-2.5 transition">
                                    <i class="ph-bold ph-plus text-sm" aria-hidden="true"></i>
                                    <span>Upload Produk Pertama</span>
                                </a>
                            <?php else: ?>
                                <a href="verifikasi_akun.php"
                                    class="mt-4 inline-flex items-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs px-4 py-2.5 transition">
                                    <i class="ph-bold ph-shield-check text-sm" aria-hidden="true"></i>
                                    <span>Verifikasi untuk Mulai Jual</span>
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <!-- Grid Produk (Menggunakan components/product_card.php) -->
                        <div id="store-product-grid" class="mt-4 grid grid-cols-2 md:grid-cols-3 gap-3 sm:gap-4">
                            <?php foreach ($produkList as $idx => $item): ?>
                                <?php
                                $cardExtraClass = 'store-product-item';
                                $cardDataAttrs  = sprintf(
                                    ' data-category="%d" data-price="%d" data-nego="%d" data-barter="%d" data-name="%s" data-sold="%d" data-created="%d"',
                                    (int)$item['id_kategori'],
                                    (int)$item['harga'],
                                    !empty($item['bisa_nego']) ? 1 : 0,
                                    !empty($item['bisa_barter']) ? 1 : 0,
                                    htmlspecialchars(mb_strtolower((string)$item['nama_produk'], 'UTF-8'), ENT_QUOTES, 'UTF-8'),
                                    (int)$item['total_terjual'],
                                    (int)strtotime((string)$item['created_at'])
                                );
                                require 'components/product_card.php';
                                ?>
                            <?php endforeach; ?>
                        </div>

                        <!-- Empty State Filter / Pencarian -->
                        <div id="store-empty-filter" class="hidden mt-4 bg-white border border-gray-200/80 p-10 text-center">
                            <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                                <i class="ph ph-magnifying-glass text-2xl" aria-hidden="true"></i>
                            </div>
                            <h3 class="text-sm font-bold text-[#272727]">Produk tidak ditemukan</h3>
                            <p class="text-xs text-gray-500 mt-1">Coba ubah kata kunci pencarian atau reset filter kategori &amp; opsi transaksi.</p>
                            <button type="button" id="btn-empty-reset"
                                class="mt-4 inline-flex items-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs px-4 py-2 transition cursor-pointer">
                                <i class="ph-bold ph-arrow-counter-clockwise text-sm" aria-hidden="true"></i>
                                <span>Reset Filter</span>
                            </button>
                        </div>

                        <!-- Pagination Tengah Bawah (Seragam dengan Katalog & Pencarian) -->
                        <nav id="store-pagination" aria-label="Navigasi halaman produk"
                            class="flex items-center justify-center gap-1.5 sm:gap-3 mt-6 select-none">
                        </nav>
                    <?php endif; ?>
                </section>

                <!-- PANEL 2: SECTION ULASAN -->
                <section id="panel-ulasan" role="tabpanel" aria-labelledby="tab-btn-ulasan" class="hidden mt-5">
                    <div class="bg-white border border-gray-200/80 p-5 sm:p-6 shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                        <div class="grid grid-cols-1 md:grid-cols-[220px_1fr] items-center gap-6 md:gap-8">
                            <div class="flex flex-col items-center text-center md:border-r md:border-gray-200 md:pr-6">
                                <div class="flex items-baseline gap-1">
                                    <span class="text-4xl font-extrabold text-[#272727] tracking-tight tabular-nums">
                                        <?= $totalUlasan > 0 ? number_format($sellerStats['rating_toko'], 1) : '0.0' ?>
                                    </span>
                                    <span class="text-base font-medium text-gray-400">/ 5.0</span>
                                </div>

                                <div class="flex items-center gap-1 mt-2" aria-label="Rating <?= $totalUlasan > 0 ? number_format($sellerStats['rating_toko'], 1) : '0.0' ?> dari 5">
                                    <?php $roundedAvg = (int)round($sellerStats['rating_toko']); ?>
                                    <?php for ($s = 1; $s <= 5; $s++): ?>
                                        <i class="ph-fill ph-star text-base <?= ($totalUlasan > 0 && $s <= $roundedAvg) ? 'text-brand-yellow' : 'text-gray-200' ?>" aria-hidden="true"></i>
                                    <?php endfor; ?>
                                </div>

                                <p class="mt-2 text-xs font-bold text-[#272727]">
                                    <?= $persenPuas ?>% Pembeli Merasa Puas
                                </p>
                                <p class="mt-0.5 text-[11px] text-gray-500">
                                    Berdasarkan <?= number_format($totalUlasan, 0, ',', '.') ?> ulasan terverifikasi
                                </p>
                            </div>

                            <div class="space-y-2">
                                <?php foreach ([5, 4, 3, 2, 1] as $star): ?>
                                    <?php $pct = $ratingPercent[$star]; ?>
                                    <div class="flex items-center gap-3 text-xs">
                                        <span class="inline-flex items-center gap-1 w-8 shrink-0 font-semibold text-[#272727] tabular-nums">
                                            <?= $star ?>
                                            <i class="ph-fill ph-star text-brand-yellow text-xs" aria-hidden="true"></i>
                                        </span>
                                        <div class="flex-1 h-2 bg-gray-100 rounded-full overflow-hidden">
                                            <div class="h-full bg-brand-yellow rounded-full transition-all duration-300" style="width: <?= $pct ?>%"></div>
                                        </div>
                                        <span class="w-10 text-right text-gray-500 font-medium tabular-nums shrink-0">
                                            <?= $pct ?>%
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="mt-5 pt-4 border-t border-gray-100 flex flex-wrap items-center gap-2" id="review-filter-bar">
                            <button type="button" data-review-filter="all"
                                class="review-filter-btn px-3.5 py-1.5 rounded-full text-xs font-bold bg-brand-yellow text-[#272727] border border-brand-yellow transition cursor-pointer">
                                Semua Ulasan
                            </button>
                            <button type="button" data-review-filter="star5"
                                class="review-filter-btn px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white text-gray-700 border border-gray-200 hover:border-gray-300 transition cursor-pointer">
                                5 Bintang
                            </button>
                            <button type="button" data-review-filter="photo"
                                class="review-filter-btn px-3.5 py-1.5 rounded-full text-xs font-semibold bg-white text-gray-700 border border-gray-200 hover:border-gray-300 transition cursor-pointer">
                                Dengan Foto
                            </button>
                        </div>
                    </div>

                    <?php if ($totalUlasan === 0): ?>
                        <div class="mt-4 bg-white border border-gray-200/80 p-10 text-center">
                            <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                                <i class="ph ph-chat-centered-text text-2xl" aria-hidden="true"></i>
                            </div>
                            <h3 class="text-sm font-bold text-[#272727]">Belum ada ulasan</h3>
                            <p class="text-xs text-gray-500 mt-1">Ulasan dari pembeli yang telah menyelesaikan transaksi akan tampil di sini.</p>
                        </div>
                    <?php else: ?>
                        <div id="store-review-list" class="mt-4 space-y-3.5">
                            <?php foreach ($ulasanList as $ul): ?>
                                <?php
                                $buyerName = (string)($ul['nama_pembeli'] ?? 'Pembeli');
                                $buyerInit = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $buyerName), 0, 2) ?: 'PB');
                                $hasPhoto  = !empty($ul['fotos']);
                                ?>
                                <article class="review-card-item bg-white border border-gray-200/80 p-5 shadow-[0_1px_2px_rgba(0,0,0,0.02)]"
                                    data-rating="<?= (int)$ul['rating_int'] ?>"
                                    data-has-photo="<?= $hasPhoto ? '1' : '0' ?>">
                                    <div class="flex items-center gap-3">
                                        <div class="w-9 h-9 rounded-full bg-[#272727] text-brand-yellow flex items-center justify-center font-bold text-xs shrink-0">
                                            <?= htmlspecialchars($buyerInit, ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                        <div class="min-w-0">
                                            <p class="text-sm font-bold text-[#272727] leading-tight truncate">
                                                <?= htmlspecialchars($buyerName, ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                            <div class="flex items-center gap-1.5 mt-1 text-xs text-gray-400">
                                                <span class="inline-flex items-center gap-0.5" aria-label="<?= (int)$ul['rating_int'] ?> dari 5 bintang">
                                                    <?php for ($r = 1; $r <= 5; $r++): ?>
                                                        <i class="ph-fill ph-star text-xs <?= $r <= (int)$ul['rating_int'] ? 'text-brand-yellow' : 'text-gray-200' ?>" aria-hidden="true"></i>
                                                    <?php endfor; ?>
                                                </span>
                                                <span aria-hidden="true">&bull;</span>
                                                <span><?= htmlspecialchars(formatWaktuRelatif($ul['created_at'] ?? null), ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="mt-3">
                                        <a href="detail_produk.php?id=<?= (int)$ul['id_produk'] ?>"
                                            class="inline-flex items-center gap-1.5 bg-gray-100 hover:bg-gray-200/70 text-gray-600 text-[11px] font-medium px-2.5 py-1 rounded-md transition max-w-full">
                                            <span class="truncate">Produk: <?= htmlspecialchars((string)$ul['nama_produk'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </a>
                                    </div>

                                    <?php if (trim((string)($ul['komentar'] ?? '')) !== ''): ?>
                                        <p class="mt-3 text-xs sm:text-sm text-gray-700 leading-relaxed whitespace-pre-line">
                                            <?= htmlspecialchars((string)$ul['komentar'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    <?php endif; ?>

                                    <?php if ($hasPhoto): ?>
                                        <div class="mt-3 flex flex-wrap items-center gap-2">
                                            <?php foreach ($ul['fotos'] as $fotoPath): ?>
                                                <button type="button"
                                                    class="review-photo-trigger w-16 h-16 rounded-lg border border-gray-200 overflow-hidden bg-gray-50 hover:opacity-90 transition cursor-pointer"
                                                    data-photo-src="<?= htmlspecialchars($fotoPath, ENT_QUOTES, 'UTF-8') ?>"
                                                    aria-label="Perbesar foto ulasan">
                                                    <img src="<?= htmlspecialchars($fotoPath, ENT_QUOTES, 'UTF-8') ?>"
                                                        alt="Foto ulasan <?= htmlspecialchars((string)$ul['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                                        loading="lazy"
                                                        class="w-full h-full object-cover" />
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <div id="review-empty-filter" class="hidden mt-4 bg-white border border-gray-200/80 p-10 text-center">
                            <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                                <i class="ph ph-funnel-x text-2xl" aria-hidden="true"></i>
                            </div>
                            <h3 class="text-sm font-bold text-[#272727]">Belum ada ulasan pada filter ini</h3>
                            <p class="text-xs text-gray-500 mt-1">Coba pilih filter lain untuk melihat ulasan pembeli.</p>
                            <button type="button" id="btn-review-reset"
                                class="mt-4 inline-flex items-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs px-4 py-2 transition cursor-pointer">
                                Tampilkan Semua Ulasan
                            </button>
                        </div>
                    <?php endif; ?>
                </section>
            </section>
        </div>
    </main>

    <!-- Modal Edit Profil Toko -->
    <div id="edit-store-modal"
        class="fixed inset-0 z-50 <?= $openEditModal ? 'flex' : 'hidden' ?> bg-black/50 backdrop-blur-[1px] p-4 items-center justify-center"
        role="dialog" aria-modal="true" aria-labelledby="edit-store-modal-title">
        <div class="bg-white w-full max-w-lg border border-gray-200 shadow-2xl overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between gap-4">
                <div>
                    <h2 id="edit-store-modal-title" class="text-base font-extrabold text-[#272727]">
                        Edit Profil Toko
                    </h2>
                    <p class="text-xs text-gray-500 mt-0.5">
                        Perubahan akan langsung tampil di halaman profil publikmu.
                    </p>
                </div>
                <button type="button" id="btn-close-edit-store" aria-label="Tutup modal edit"
                    class="w-8 h-8 flex items-center justify-center text-gray-400 hover:text-[#272727] hover:bg-gray-100 transition cursor-pointer">
                    <i class="ph-bold ph-x text-base" aria-hidden="true"></i>
                </button>
            </div>

            <form action="profile.php" method="POST" class="p-6 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="update_store_profile" />

                <?php if ($modalError !== ''): ?>
                    <div class="bg-red-50 border border-red-200 text-red-700 text-xs font-medium px-3.5 py-2.5">
                        <?= htmlspecialchars($modalError, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <div>
                    <label for="input-nama-toko" class="block text-xs font-semibold text-[#272727] mb-1.5">
                        Nama Toko / Penjual <span class="text-red-500">*</span>
                    </label>
                    <input type="text" id="input-nama-toko" name="nama_toko" required maxlength="100"
                        value="<?= htmlspecialchars($formNama, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Masukkan nama toko atau nama penjual"
                        class="w-full h-10 px-3.5 bg-white border border-gray-300 text-sm text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition" />
                </div>

                <div>
                    <div class="flex items-center justify-between mb-1.5">
                        <label for="input-deskripsi-toko" class="block text-xs font-semibold text-[#272727]">
                            Deskripsi / Bio Toko
                        </label>
                        <span id="deskripsi-char-count" class="text-[11px] text-gray-400 tabular-nums">
                            <?= mb_strlen($formDeskripsiToko) ?> / 300
                        </span>
                    </div>
                    <textarea id="input-deskripsi-toko" name="deskripsi_toko" rows="4" maxlength="300"
                        placeholder="Ceritakan singkat tentang tokomu, jenis part PC yang dijual, jadwal pengiriman, atau kebijakan garansi personal..."
                        class="w-full px-3.5 py-2.5 bg-white border border-gray-300 text-sm text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition resize-none"><?= htmlspecialchars($formDeskripsiToko, ENT_QUOTES, 'UTF-8') ?></textarea>
                    <p class="mt-1 text-[11px] text-gray-500">
                        Opsional. Maksimal 300 karakter.
                    </p>
                </div>

                <div class="pt-2 flex items-center justify-end gap-2.5">
                    <button type="button" id="btn-cancel-edit-store"
                        class="px-4 py-2.5 text-xs font-semibold text-gray-600 hover:text-[#272727] bg-white border border-gray-300 hover:bg-gray-50 transition cursor-pointer">
                        Batal
                    </button>
                    <button type="submit"
                        class="px-5 py-2.5 text-xs font-bold text-[#272727] bg-brand-yellow hover:brightness-95 active:scale-[0.99] transition cursor-pointer">
                        Simpan Perubahan
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Pratinjau Foto Ulasan -->
    <div id="review-photo-modal" class="fixed inset-0 z-50 hidden bg-black/75 p-4 flex items-center justify-center" role="dialog" aria-modal="true" aria-label="Pratinjau foto ulasan">
        <button type="button" id="review-photo-close" aria-label="Tutup pratinjau"
            class="absolute top-4 right-4 w-10 h-10 rounded-full bg-white/15 hover:bg-white/25 text-white flex items-center justify-center transition cursor-pointer">
            <i class="ph-bold ph-x text-lg" aria-hidden="true"></i>
        </button>
        <img id="review-photo-preview" src="" alt="Foto ulasan diperbesar" class="max-w-full max-h-[85vh] rounded-lg shadow-2xl object-contain" />
    </div>

    <!-- Toast Notifikasi -->
    <div id="profile-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg">
    </div>

    <!-- Footer Utama -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            // 1. Toast Notifikasi
            const toast = document.getElementById('profile-toast');
            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let toastTimer = null;

            function showToast(message, type) {
                if (!toast || !message) return;
                toast.textContent = message;
                toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500');
                toast.classList.add(type === 'error' ? 'border-red-500' : 'border-brand-yellow');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 3500);
            }

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }

            // 2. Modal Edit Profil Toko
            const editModal = document.getElementById('edit-store-modal');
            const closeEditBtn = document.getElementById('btn-close-edit-store');
            const cancelEditBtn = document.getElementById('btn-cancel-edit-store');
            const namaInput = document.getElementById('input-nama-toko');
            const deskripsiInput = document.getElementById('input-deskripsi-toko');
            const charCountEl = document.getElementById('deskripsi-char-count');

            function openEditModal() {
                if (!editModal) return;
                editModal.classList.remove('hidden');
                editModal.classList.add('flex');
                if (namaInput) namaInput.focus();
            }

            function closeEditModal() {
                if (!editModal) return;
                editModal.classList.add('hidden');
                editModal.classList.remove('flex');
            }

            document.querySelectorAll('[data-open-edit-modal]').forEach(function(btn) {
                btn.addEventListener('click', openEditModal);
            });
            if (closeEditBtn) closeEditBtn.addEventListener('click', closeEditModal);
            if (cancelEditBtn) cancelEditBtn.addEventListener('click', closeEditModal);
            if (editModal) {
                editModal.addEventListener('click', function(e) {
                    if (e.target === editModal) closeEditModal();
                });
            }

            if (deskripsiInput && charCountEl) {
                const updateCharCount = function() {
                    charCountEl.textContent = deskripsiInput.value.length + ' / 300';
                };
                deskripsiInput.addEventListener('input', updateCharCount);
            }

            // 3. Navigasi Tab (Produk / Ulasan)
            const tabButtons = document.querySelectorAll('.tab-trigger');
            const panelProduk = document.getElementById('panel-produk');
            const panelUlasan = document.getElementById('panel-ulasan');

            tabButtons.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const targetId = btn.getAttribute('aria-controls');
                    tabButtons.forEach(function(b) {
                        const isActive = b === btn;
                        b.setAttribute('aria-selected', isActive ? 'true' : 'false');
                        b.classList.toggle('font-bold', isActive);
                        b.classList.toggle('text-[#272727]', isActive);
                        b.classList.toggle('border-brand-yellow', isActive);
                        b.classList.toggle('font-semibold', !isActive);
                        b.classList.toggle('text-gray-500', !isActive);
                        b.classList.toggle('border-transparent', !isActive);
                    });

                    if (panelProduk) panelProduk.classList.toggle('hidden', targetId !== 'panel-produk');
                    if (panelUlasan) panelUlasan.classList.toggle('hidden', targetId !== 'panel-ulasan');
                });
            });

            // 4. Filter, Sortir & Pagination Produk Ringkas (Dropdown Kategori + Search + Sort + Nego/Barter)
            const grid = document.getElementById('store-product-grid');
            if (grid) {
                const PER_PAGE = 6;
                const cards = Array.from(grid.querySelectorAll('.store-product-item'));
                const catSelect = document.getElementById('store-category-select');
                const filterNegoEl = document.getElementById('filter-nego');
                const filterBarterEl = document.getElementById('filter-barter');
                const searchInput = document.getElementById('store-search-input');
                const sortSelect = document.getElementById('store-sort-select');
                const countEl = document.getElementById('visible-product-count');
                const emptyState = document.getElementById('store-empty-filter');
                const resetBtn = document.getElementById('btn-reset-filter');
                const emptyResetBtn = document.getElementById('btn-empty-reset');
                const paginationNav = document.getElementById('store-pagination');

                let activeCategory = 'all';
                let filterNego = false;
                let filterBarter = false;
                let searchQuery = '';
                let activeSort = 'terlaris';
                let currentPage = 1;

                function matchTransaksi(card) {
                    const isNego = card.dataset.nego === '1';
                    const isBarter = card.dataset.barter === '1';
                    if (filterNego && filterBarter) return isNego || isBarter;
                    if (filterNego) return isNego;
                    if (filterBarter) return isBarter;
                    return true;
                }

                function renderPagination(totalItems) {
                    if (!paginationNav) return;
                    const totalPages = Math.max(1, Math.ceil(totalItems / PER_PAGE));
                    if (totalItems === 0) {
                        paginationNav.innerHTML = '';
                        paginationNav.classList.add('hidden');
                        return;
                    }
                    paginationNav.classList.remove('hidden');

                    const pagesToShow = [];
                    if (totalPages <= 7) {
                        for (let i = 1; i <= totalPages; i++) pagesToShow.push(i);
                    } else {
                        pagesToShow.push(1);
                        let start = Math.max(2, currentPage - 1);
                        let end = Math.min(totalPages - 1, currentPage + 1);
                        if (currentPage <= 3) {
                            start = 2;
                            end = 4;
                        } else if (currentPage >= totalPages - 2) {
                            start = totalPages - 3;
                            end = totalPages - 1;
                        }
                        if (start > 2) pagesToShow.push('...');
                        for (let i = start; i <= end; i++) pagesToShow.push(i);
                        if (end < totalPages - 1) pagesToShow.push('...');
                        pagesToShow.push(totalPages);
                    }

                    const parts = [];
                    const prevDisabled = currentPage <= 1;
                    parts.push(
                        '<button type="button" data-page="' + (currentPage - 1) + '"' +
                        (prevDisabled ? ' disabled aria-disabled="true"' : '') +
                        ' aria-label="Halaman Sebelumnya"' +
                        ' class="w-7 h-7 sm:w-8 sm:h-8 rounded-xl border-2 border-[#373737] bg-[#F5FAFE] flex items-center justify-center text-[#373737] transition shadow-2xs shrink-0 ' +
                        (prevDisabled ? 'opacity-40 cursor-not-allowed' : 'hover:bg-white active:scale-95 cursor-pointer') +
                        '"><i class="ph-bold ph-caret-left text-sm sm:text-base" aria-hidden="true"></i></button>'
                    );

                    parts.push('<div class="flex items-center gap-1 sm:gap-2">');
                    pagesToShow.forEach(function(p) {
                        if (p === '...') {
                            parts.push(
                                '<span class="w-6 sm:w-8 h-9 sm:h-10 text-[#373737] text-xs sm:text-sm font-bold flex items-center justify-center shrink-0">&hellip;</span>'
                            );
                        } else if (p === currentPage) {
                            parts.push(
                                '<button type="button" data-page="' + p + '" aria-current="page"' +
                                ' class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-[#373737] text-[#F5FAFE] text-xs sm:text-sm font-bold flex items-center justify-center shadow-xs shrink-0">' +
                                p + '</button>'
                            );
                        } else {
                            parts.push(
                                '<button type="button" data-page="' + p + '"' +
                                ' class="w-7 h-7 sm:w-8 sm:h-8 text-[#373737] hover:text-black hover:bg-gray-100/60 rounded-full text-xs sm:text-sm font-bold flex items-center justify-center transition shrink-0 cursor-pointer">' +
                                p + '</button>'
                            );
                        }
                    });
                    parts.push('</div>');

                    const nextDisabled = currentPage >= totalPages;
                    parts.push(
                        '<button type="button" data-page="' + (currentPage + 1) + '"' +
                        (nextDisabled ? ' disabled aria-disabled="true"' : '') +
                        ' aria-label="Halaman Berikutnya"' +
                        ' class="w-7 h-7 sm:w-8 sm:h-8 rounded-xl border-2 border-[#373737] bg-[#F5FAFE] flex items-center justify-center text-[#373737] transition shadow-2xs shrink-0 ' +
                        (nextDisabled ? 'opacity-40 cursor-not-allowed' : 'hover:bg-white active:scale-95 cursor-pointer') +
                        '"><i class="ph-bold ph-caret-right text-sm sm:text-base" aria-hidden="true"></i></button>'
                    );

                    paginationNav.innerHTML = parts.join('');
                }

                function applyFilterAndSort(resetPage) {
                    if (resetPage) currentPage = 1;
                    const q = searchQuery.trim().toLowerCase();

                    const sorted = [...cards].sort(function(a, b) {
                        const priceA = Number(a.dataset.price || 0);
                        const priceB = Number(b.dataset.price || 0);
                        const soldA = Number(a.dataset.sold || 0);
                        const soldB = Number(b.dataset.sold || 0);
                        const createdA = Number(a.dataset.created || 0);
                        const createdB = Number(b.dataset.created || 0);

                        if (activeSort === 'harga_asc') return priceA - priceB;
                        if (activeSort === 'harga_desc') return priceB - priceA;
                        if (activeSort === 'terbaru') return createdB - createdA;
                        return (soldB - soldA) || (createdB - createdA);
                    });

                    const matched = [];
                    sorted.forEach(function(card) {
                        const matchesCat = activeCategory === 'all' || card.dataset.category === activeCategory;
                        const matchesTrx = matchTransaksi(card);
                        const matchesQ = q === '' || (card.dataset.name || '').includes(q);
                        if (matchesCat && matchesTrx && matchesQ) {
                            matched.push(card);
                        }
                        card.classList.add('hidden');
                        grid.appendChild(card);
                    });

                    const totalMatched = matched.length;
                    const totalPages = Math.max(1, Math.ceil(totalMatched / PER_PAGE));
                    if (currentPage > totalPages) currentPage = totalPages;

                    const startIdx = (currentPage - 1) * PER_PAGE;
                    const endIdx = startIdx + PER_PAGE;
                    matched.slice(startIdx, endIdx).forEach(function(card) {
                        card.classList.remove('hidden');
                    });

                    if (countEl) countEl.textContent = String(totalMatched);
                    if (emptyState) emptyState.classList.toggle('hidden', totalMatched > 0);
                    if (resetBtn) {
                        const hasFilter = activeCategory !== 'all' || filterNego || filterBarter || q !== '' || activeSort !== 'terlaris';
                        resetBtn.classList.toggle('hidden', !hasFilter);
                    }
                    renderPagination(totalMatched);
                }

                function resetAllFilters() {
                    activeCategory = 'all';
                    filterNego = false;
                    filterBarter = false;
                    searchQuery = '';
                    activeSort = 'terlaris';
                    currentPage = 1;
                    if (catSelect) catSelect.value = 'all';
                    if (filterNegoEl) filterNegoEl.checked = false;
                    if (filterBarterEl) filterBarterEl.checked = false;
                    if (searchInput) searchInput.value = '';
                    if (sortSelect) sortSelect.value = 'terlaris';
                    applyFilterAndSort(true);
                }

                if (paginationNav) {
                    paginationNav.addEventListener('click', function(e) {
                        const btn = e.target.closest('button[data-page]');
                        if (!btn || btn.disabled) return;
                        const nextPage = Number(btn.getAttribute('data-page'));
                        if (!Number.isFinite(nextPage) || nextPage < 1 || nextPage === currentPage) return;
                        currentPage = nextPage;
                        applyFilterAndSort(false);
                        if (panelProduk) {
                            panelProduk.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                    });
                }

                if (catSelect) {
                    catSelect.addEventListener('change', function(e) {
                        activeCategory = e.target.value || 'all';
                        applyFilterAndSort(true);
                    });
                }
                if (filterNegoEl) {
                    filterNegoEl.addEventListener('change', function(e) {
                        filterNego = Boolean(e.target.checked);
                        applyFilterAndSort(true);
                    });
                }
                if (filterBarterEl) {
                    filterBarterEl.addEventListener('change', function(e) {
                        filterBarter = Boolean(e.target.checked);
                        applyFilterAndSort(true);
                    });
                }
                if (searchInput) {
                    searchInput.addEventListener('input', function(e) {
                        searchQuery = e.target.value || '';
                        applyFilterAndSort(true);
                    });
                }
                if (sortSelect) {
                    sortSelect.addEventListener('change', function(e) {
                        activeSort = e.target.value || 'terlaris';
                        applyFilterAndSort(true);
                    });
                }
                if (resetBtn) resetBtn.addEventListener('click', resetAllFilters);
                if (emptyResetBtn) emptyResetBtn.addEventListener('click', resetAllFilters);

                // Inisialisasi pagination saat halaman pertama dimuat
                applyFilterAndSort(true);
            }

            // 5. Filter Ulasan & Modal Foto Ulasan
            const reviewFilterBtns = Array.from(document.querySelectorAll('.review-filter-btn'));
            const reviewCards = Array.from(document.querySelectorAll('.review-card-item'));
            const reviewEmpty = document.getElementById('review-empty-filter');
            const reviewResetBtn = document.getElementById('btn-review-reset');

            function applyReviewFilter(mode) {
                reviewFilterBtns.forEach(function(btn) {
                    const isActive = btn.dataset.reviewFilter === mode;
                    btn.className = 'review-filter-btn px-3.5 py-1.5 rounded-full text-xs transition cursor-pointer ' +
                        (isActive ?
                            'font-bold bg-brand-yellow text-[#272727] border border-brand-yellow' :
                            'font-semibold bg-white text-gray-700 border border-gray-200 hover:border-gray-300');
                });

                let visibleReviews = 0;
                reviewCards.forEach(function(card) {
                    const rating = Number(card.dataset.rating || 0);
                    const hasPhoto = card.dataset.hasPhoto === '1';
                    const show = mode === 'all' ||
                        (mode === 'star5' && rating === 5) ||
                        (mode === 'photo' && hasPhoto);
                    card.classList.toggle('hidden', !show);
                    if (show) visibleReviews++;
                });

                if (reviewEmpty) {
                    reviewEmpty.classList.toggle('hidden', visibleReviews > 0);
                }
            }

            reviewFilterBtns.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    applyReviewFilter(btn.dataset.reviewFilter || 'all');
                });
            });
            if (reviewResetBtn) {
                reviewResetBtn.addEventListener('click', function() {
                    applyReviewFilter('all');
                });
            }

            const photoModal = document.getElementById('review-photo-modal');
            const photoPreview = document.getElementById('review-photo-preview');
            const photoClose = document.getElementById('review-photo-close');

            function closePhotoModal() {
                if (!photoModal) return;
                photoModal.classList.add('hidden');
                if (photoPreview) photoPreview.src = '';
            }

            document.querySelectorAll('.review-photo-trigger').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const src = btn.dataset.photoSrc || '';
                    if (!src || !photoModal || !photoPreview) return;
                    photoPreview.src = src;
                    photoModal.classList.remove('hidden');
                });
            });

            if (photoClose) photoClose.addEventListener('click', closePhotoModal);
            if (photoModal) {
                photoModal.addEventListener('click', function(e) {
                    if (e.target === photoModal) closePhotoModal();
                });
            }

            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    if (photoModal && !photoModal.classList.contains('hidden')) {
                        closePhotoModal();
                    } else if (editModal && !editModal.classList.contains('hidden')) {
                        closeEditModal();
                    }
                }
            });
        })();
    </script>
</body>

</html>
