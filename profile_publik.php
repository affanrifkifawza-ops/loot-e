<?php
// profile_publik.php - Halaman Profil Publik User / Penjual (Storefront)
require_once "auth.php";
require_once "config/helpers.php";

$db = getDbConnection();
ensureProfileSchemaColumns($db);
$currentUser = getCurrentUser();
$navActivePage = '';

$sellerId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($sellerId <= 0 && isLoggedIn()) {
    $sellerId = (int)$_SESSION['user_id'];
}

$seller = null;
$sellerStats = [
    'produk_aktif'       => 0,
    'produk_terjual'     => 0,
    'rating_toko'        => 0.0,
    'total_ulasan'       => 0,
    'pesanan_selesai'    => 0,
    'pesanan_total'      => 0,
];
$kategoriList = [];
$produkList   = [];
$ulasanList   = [];
$ratingCounts = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

if ($sellerId > 0) {
    $stmtSeller = $db->prepare("
        SELECT id, nama, alamat, deskripsi_toko, foto_profil, is_verified, created_at
        FROM pengguna
        WHERE id = ?
        LIMIT 1
    ");
    $stmtSeller->execute([$sellerId]);
    $seller = $stmtSeller->fetch() ?: null;

    if ($seller) {
        // Statistik toko real dari database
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
        $stmtStats->execute([$sellerId, $sellerId, $sellerId, $sellerId, $sellerId, $sellerId]);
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

        // Daftar kategori dinamis beserta jumlah produk aktif milik seller
        $stmtKat = $db->prepare("
            SELECT k.id, k.nama_kategori, COUNT(p.id) AS total_produk
            FROM kategori k
            JOIN produk p ON p.id_kategori = k.id
            WHERE p.id_penjual = ? AND p.status_produk = 'tersedia' AND p.stok > 0
            GROUP BY k.id, k.nama_kategori
            ORDER BY total_produk DESC, k.nama_kategori ASC
        ");
        $stmtKat->execute([$sellerId]);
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
        $stmtProduk->execute([$sellerId]);
        $produkList = $stmtProduk->fetchAll();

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
        $stmtUlasan->execute([$sellerId]);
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
    }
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

$totalUlasan = count($ulasanList);
$ulasanPuas  = $ratingCounts[5] + $ratingCounts[4];
$persenPuas  = $totalUlasan > 0 ? (int)round(($ulasanPuas / $totalUlasan) * 100) : 0;
$ratingPercent = [];
foreach ([5, 4, 3, 2, 1] as $starKey) {
    if ($totalUlasan > 0) {
        $rawPct = ($ratingCounts[$starKey] / $totalUlasan) * 100;
        $ratingPercent[$starKey] = ($rawPct > 0 && $rawPct < 1) ? round($rawPct, 1) : (int)round($rawPct);
    } else {
        $ratingPercent[$starKey] = 0;
    }
}

// Helper tampilan header toko
$sellerNama       = $seller ? (string)$seller['nama'] : 'Penjual Tidak Ditemukan';
$sellerDeskripsi  = $seller ? trim((string)($seller['deskripsi_toko'] ?? '')) : '';
$sellerFotoProfil = $seller ? resolveFotoProfil($seller['foto_profil'] ?? null) : null;
$sellerVerified   = $seller && (int)$seller['is_verified'] === 1;
$sellerKota       = $seller ? formatAlamatRingkas($seller['alamat'] ?? '', true) : '';
$sellerLokasi     = $sellerKota !== '' ? $sellerKota : 'Lokasi belum diisi';
$sellerInisial    = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $sellerNama), 0, 2) ?: 'LE');
$tahunGabung      = ($seller && !empty($seller['created_at'])) ? date('Y', strtotime((string)$seller['created_at'])) : date('Y');
$totalProdukAktif = count($produkList);
$persenSelesai    = $sellerStats['pesanan_total'] > 0
    ? (int)round(($sellerStats['pesanan_selesai'] / $sellerStats['pesanan_total']) * 100)
    : 0;
$isOwnStore       = ($seller && isLoggedIn() && (int)$_SESSION['user_id'] === (int)$seller['id']);

$pageTitle = $seller ? ($sellerNama . ' | Profil Toko Loot-E') : 'Toko Tidak Ditemukan | Loot-E';
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>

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
        select:focus-visible {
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

    <!-- Navbar Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <!-- Toast Notifikasi Demo (Chat Seller) -->
    <div id="demo-toast" role="status" aria-live="polite"
        class="fixed bottom-5 right-5 z-50 hidden max-w-sm bg-[#272727] text-white px-4 py-3 rounded-lg shadow-lg border border-white/10 flex items-start gap-3 transition-all duration-200">
        <div class="w-8 h-8 rounded-full bg-brand-yellow/15 text-brand-yellow flex items-center justify-center shrink-0 mt-0.5">
            <i class="ph-fill ph-chat-circle-dots text-lg" aria-hidden="true"></i>
        </div>
        <div class="text-xs leading-relaxed flex-1">
            <p class="font-bold text-white">Mode Demo Chat Seller</p>
            <p class="text-gray-300 mt-0.5">Fitur obrolan langsung dengan penjual sedang dalam tahap pengembangan.</p>
        </div>
        <button type="button" id="demo-toast-close" aria-label="Tutup notifikasi"
            class="text-gray-400 hover:text-white transition p-0.5 cursor-pointer">
            <i class="ph ph-x text-sm" aria-hidden="true"></i>
        </button>
    </div>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-10 py-6 sm:py-8">
        <?php if (hasRole('admin')): ?>
            <div class="mb-4 px-4 py-3 rounded-lg bg-[#272727] text-white flex flex-wrap items-center justify-between gap-3 text-xs">
                <span class="font-semibold flex items-center gap-2">
                    <i class="ph-bold ph-shield-check text-brand-yellow text-base" aria-hidden="true"></i>
                    <span>Mode Inspeksi Admin: Anda sedang melihat profil publik pengguna.</span>
                </span>
                <a href="admin/pengguna.php<?= $seller ? '?q=' . urlencode((string)$seller['nama']) : '' ?>"
                    class="px-3 py-1.5 rounded-md bg-brand-yellow text-[#272727] font-bold hover:brightness-95 transition">
                    Kelola Pengguna di Panel Admin
                </a>
            </div>
        <?php endif; ?>

        <!-- Navigasi Balik -->
        <div class="mb-4">
            <a href="<?= $isOwnStore ? 'profile.php' : 'index.php' ?>"
                onclick="if (window.history.length > 1) { event.preventDefault(); window.history.back(); }"
                class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-[#272727] transition">
                <i class="ph ph-arrow-left text-sm" aria-hidden="true"></i>
                <span>Kembali</span>
            </a>
        </div>

        <?php if (!$seller): ?>
            <!-- State Penjual Tidak Ditemukan -->
            <section class="bg-white border border-gray-200/80 rounded-xl p-10 sm:p-14 text-center max-w-xl mx-auto my-8 shadow-2xs">
                <div class="w-16 h-16 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-4">
                    <i class="ph ph-storefront text-3xl" aria-hidden="true"></i>
                </div>
                <h1 class="text-xl font-extrabold text-[#272727]">Profil Penjual Tidak Ditemukan</h1>
                <p class="text-sm text-gray-500 mt-2 leading-relaxed">
                    Akun penjual yang kamu cari tidak tersedia atau tautan tidak valid.
                </p>
                <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                    <a href="index.php"
                        class="inline-flex items-center gap-2 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-sm px-5 py-2.5 rounded-lg transition">
                        <i class="ph-bold ph-house" aria-hidden="true"></i>
                        Kembali ke Beranda
                    </a>
                    <a href="search.php"
                        class="inline-flex items-center gap-2 bg-white hover:bg-gray-50 text-[#272727] border border-gray-300 font-semibold text-sm px-5 py-2.5 rounded-lg transition">
                        Jelajahi Produk
                    </a>
                </div>
            </section>
        <?php else: ?>

            <!-- Kartu Header Profil Toko -->
            <section class="bg-white border border-gray-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.03)] overflow-hidden">
                <div class="p-5 sm:p-7 flex flex-col md:flex-row md:items-center justify-between gap-5">
                    <!-- Kiri: Avatar + Info Utama -->
                    <div class="flex items-start sm:items-center gap-4 sm:gap-5 min-w-0">
                        <div class="w-16 h-16 sm:w-20 sm:h-20 rounded-full bg-[#272727] text-brand-yellow flex items-center justify-center font-extrabold text-xl sm:text-2xl tracking-tight shrink-0 shadow-xs overflow-hidden">
                            <?php if ($sellerFotoProfil !== null): ?>
                                <img src="<?= htmlspecialchars($sellerFotoProfil, ENT_QUOTES, 'UTF-8') ?>"
                                    alt="Foto profil <?= htmlspecialchars($sellerNama, ENT_QUOTES, 'UTF-8') ?>"
                                    class="w-full h-full object-cover" />
                            <?php else: ?>
                                <?= htmlspecialchars($sellerInisial, ENT_QUOTES, 'UTF-8') ?>
                            <?php endif; ?>
                        </div>
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h1 class="text-xl sm:text-2xl font-extrabold text-[#272727] tracking-tight leading-tight truncate">
                                    <?= htmlspecialchars($sellerNama, ENT_QUOTES, 'UTF-8') ?>
                                </h1>
                            </div>

                            <p class="mt-1 text-xs sm:text-sm text-gray-500 flex items-center gap-1.5">
                                <i class="ph ph-map-pin text-gray-400 text-sm shrink-0" aria-hidden="true"></i>
                                <span class="truncate"><?= htmlspecialchars($sellerLokasi, ENT_QUOTES, 'UTF-8') ?></span>
                            </p>

                            <?php if ($sellerDeskripsi !== ''): ?>
                                <p class="mt-2 text-xs sm:text-[13px] text-gray-600 leading-relaxed whitespace-pre-line max-w-2xl">
                                    <?= htmlspecialchars($sellerDeskripsi, ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            <?php endif; ?>

                            <!-- Ringkasan Metrik Baris Bawah Nama -->
                            <div class="mt-2.5 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs sm:text-[13px] text-gray-600">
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
                                    <span>produk</span>
                                </span>
                            </div>
                        </div>
                    </div>

                    <!-- Kanan: Tombol Aksi -->
                    <div class="flex flex-wrap items-center gap-2.5 shrink-0 w-full md:w-auto">
                        <?php if ($isOwnStore): ?>
                            <a href="profile.php"
                                class="flex-1 md:flex-none inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs sm:text-sm px-4 py-2.5 transition">
                                <i class="ph-bold ph-pencil-simple text-base" aria-hidden="true"></i>
                                Edit Profil
                            </a>
                            <a href="katalog.php"
                                class="flex-1 md:flex-none inline-flex items-center justify-center gap-2 bg-[#272727] hover:bg-black text-white font-semibold text-xs sm:text-sm px-5 py-2.5 transition">
                                <i class="ph ph-sliders-horizontal text-base" aria-hidden="true"></i>
                                Kelola Katalog
                            </a>
                        <?php else: ?>
                            <button type="button" id="btn-chat-seller"
                                class="w-full md:w-auto inline-flex items-center justify-center gap-2 bg-[#272727] hover:bg-black active:scale-[0.99] text-white font-semibold text-xs sm:text-sm px-5 py-2.5 transition cursor-pointer">
                                <i class="ph ph-chat-circle-dots text-base" aria-hidden="true"></i>
                                Chat Seller
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Strip Metrik Kepercayaan (3 Kolom) -->
                <div class="border-t border-gray-100 bg-[#FAFAFA] px-5 sm:px-7 py-3.5">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-0 sm:divide-x sm:divide-gray-200 text-xs sm:text-[13px] text-gray-600">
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
            <div class="mt-6 border-b border-gray-200 flex items-center gap-6" role="tablist" aria-label="Menu Profil Toko">
                <button type="button" role="tab" id="tab-btn-produk" aria-selected="true" aria-controls="panel-produk"
                    class="tab-trigger pb-3 text-sm font-bold text-[#272727] border-b-2 border-brand-yellow transition cursor-pointer">
                    Produk
                </button>
                <button type="button" role="tab" id="tab-btn-ulasan" aria-selected="false" aria-controls="panel-ulasan"
                    class="tab-trigger pb-3 text-sm font-semibold text-gray-500 hover:text-[#272727] border-b-2 border-transparent transition cursor-pointer">
                    Ulasan
                    <?php if ($sellerStats['total_ulasan'] > 0): ?>
                        <span class="ml-1 text-xs font-medium text-gray-400">(<?= (int)$sellerStats['total_ulasan'] ?>)</span>
                    <?php endif; ?>
                </button>
            </div>

            <!-- PANEL 1: SECTION PRODUK -->
            <section id="panel-produk" role="tabpanel" aria-labelledby="tab-btn-produk" class="mt-6">
                <div class="flex items-center justify-between gap-3 mb-4">
                    <h2 class="text-lg sm:text-xl font-extrabold text-[#272727] tracking-tight">
                        Produk dari toko ini
                    </h2>
                    <!-- Tombol Filter Mobile -->
                    <button type="button" id="mobile-filter-toggle"
                        class="lg:hidden inline-flex items-center gap-1.5 bg-white border border-gray-300 text-[#272727] text-xs font-semibold px-3.5 py-2 shadow-2xs cursor-pointer">
                        <i class="ph ph-funnel text-sm" aria-hidden="true"></i>
                        <span>Filter</span>
                        <span id="mobile-filter-badge" class="hidden ml-0.5 w-4 h-4 rounded-full bg-brand-yellow text-[#272727] text-[10px] font-bold items-center justify-center">!</span>
                    </button>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-[250px_1fr] items-start gap-5 sm:gap-6">
                    <!-- Sidebar Filter (Desktop selalu tampil, Mobile collapsible) -->
                    <aside id="filter-sidebar"
                        class="hidden lg:block bg-white border border-gray-200/80 p-4 sm:p-5 shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                        <!-- Filter Kategori Produk -->
                        <div>
                            <div class="flex items-center justify-between mb-3">
                                <h3 class="text-xs sm:text-[13px] font-bold text-[#272727] flex items-center gap-1.5">
                                    <i class="ph ph-sliders-horizontal text-sm text-gray-500" aria-hidden="true"></i>
                                    Kategori produk
                                </h3>
                                <button type="button" id="btn-reset-filter"
                                    class="text-[11px] font-semibold text-gray-500 hover:text-[#272727] transition cursor-pointer">
                                    Reset
                                </button>
                            </div>

                            <div class="space-y-1" id="category-filter-list">
                                <button type="button" data-category="all"
                                    class="cat-filter-btn w-full flex items-center justify-between px-3 py-2 text-xs sm:text-[13px] font-bold bg-brand-yellow text-[#272727] transition cursor-pointer">
                                    <span class="truncate">Semua</span>
                                    <span class="cat-count inline-flex items-center justify-center min-w-[22px] h-5 px-1.5 rounded-full text-[11px] font-bold bg-white text-[#272727]">
                                        <?= $totalProdukAktif ?>
                                    </span>
                                </button>

                                <?php foreach ($kategoriList as $kat): ?>
                                    <button type="button" data-category="<?= (int)$kat['id'] ?>"
                                        class="cat-filter-btn w-full flex items-center justify-between px-3 py-2 text-xs sm:text-[13px] font-medium text-gray-700 hover:bg-gray-50 transition cursor-pointer">
                                        <span class="truncate"><?= htmlspecialchars($kat['nama_kategori'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="cat-count inline-flex items-center justify-center min-w-[22px] h-5 px-1.5 rounded-full text-[11px] font-semibold bg-gray-100 text-gray-600">
                                            <?= (int)$kat['total_produk'] ?>
                                        </span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- Filter Opsi Transaksi (mengikuti pola search.php) -->
                        <div class="mt-5 pt-5 border-t border-gray-100">
                            <h3 class="text-xs sm:text-[13px] font-bold text-[#272727] mb-3">
                                Opsi Transaksi
                            </h3>
                            <div class="space-y-2.5 text-xs sm:text-[13px] text-gray-700">
                                <label class="flex items-center gap-2.5 cursor-pointer hover:text-black">
                                    <input type="checkbox" id="filter-nego" value="1"
                                        class="w-4 h-4 border-gray-300 text-[#272727] accent-[#272727] focus:ring-brand-yellow cursor-pointer" />
                                    <span>Bisa Nego</span>
                                </label>
                                <label class="flex items-center gap-2.5 cursor-pointer hover:text-black">
                                    <input type="checkbox" id="filter-barter" value="1"
                                        class="w-4 h-4 border-gray-300 text-[#272727] accent-[#272727] focus:ring-brand-yellow cursor-pointer" />
                                    <span>Bisa Barter</span>
                                </label>
                            </div>
                        </div>
                    </aside>

                    <!-- Konten Kanan: Search, Sort & Grid Produk -->
                    <div class="min-w-0">
                        <!-- Toolbar Pencarian & Sortir -->
                        <div class="bg-white border border-gray-200/80 p-3 flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                            <div class="relative flex-1">
                                <i class="ph ph-magnifying-glass text-gray-400 text-base absolute left-3.5 top-1/2 -translate-y-1/2 pointer-events-none" aria-hidden="true"></i>
                                <input type="search" id="store-search-input"
                                    placeholder="Cari nama produk di etalase..."
                                    aria-label="Cari nama produk di etalase"
                                    class="w-full h-10 pl-10 pr-3.5 bg-white border border-gray-200 text-xs sm:text-sm text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/25 transition" />
                            </div>
                            <div class="relative sm:w-44 shrink-0">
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

                        <!-- Counter Hasil -->
                        <p class="mt-3.5 mb-3 text-xs text-gray-500">
                            Menampilkan <strong id="visible-product-count" class="font-semibold text-[#272727]"><?= $totalProdukAktif ?></strong> produk
                        </p>

                        <?php if ($totalProdukAktif === 0): ?>
                            <!-- Empty State: Toko Belum Punya Produk Aktif -->
                            <div class="bg-white border border-gray-200/80 rounded-xl p-10 text-center">
                                <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                                    <i class="ph ph-package text-2xl" aria-hidden="true"></i>
                                </div>
                                <h3 class="text-sm font-bold text-[#272727]">Belum ada produk tersedia</h3>
                                <p class="text-xs text-gray-500 mt-1">Penjual ini belum menampilkan produk aktif di etalase.</p>
                            </div>
                        <?php else: ?>
                            <!-- Grid Produk (Menggunakan components/product_card.php) -->
                            <div id="store-product-grid" class="grid grid-cols-2 md:grid-cols-3 gap-3 sm:gap-4">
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
                            <div id="store-empty-filter" class="hidden bg-white border border-gray-200/80 rounded-xl p-10 text-center mt-2">
                                <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                                    <i class="ph ph-magnifying-glass text-2xl" aria-hidden="true"></i>
                                </div>
                                <h3 class="text-sm font-bold text-[#272727]">Produk tidak ditemukan</h3>
                                <p class="text-xs text-gray-500 mt-1">Coba ubah kata kunci pencarian atau reset filter kategori &amp; opsi transaksi.</p>
                                <button type="button" id="btn-empty-reset"
                                    class="mt-4 inline-flex items-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs px-4 py-2 rounded-lg transition cursor-pointer">
                                    <i class="ph-bold ph-arrow-counter-clockwise text-sm" aria-hidden="true"></i>
                                    Reset Filter
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <section id="panel-ulasan" role="tabpanel" aria-labelledby="tab-btn-ulasan" class="hidden mt-6">
                <h2 class="text-lg sm:text-xl font-extrabold text-[#272727] tracking-tight mb-4">
                    Ulasan Pembeli
                </h2>

                <div class="bg-white border border-gray-200/80 p-5 sm:p-7 shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                    <div class="grid grid-cols-1 md:grid-cols-[240px_1fr] items-center gap-6 md:gap-8">
                        <div class="flex flex-col items-center text-center md:border-r md:border-gray-200 md:pr-8">
                            <div class="flex items-baseline gap-1">
                                <span class="text-4xl sm:text-5xl font-extrabold text-[#272727] tracking-tight tabular-nums">
                                    <?= $totalUlasan > 0 ? number_format($sellerStats['rating_toko'], 1) : '0.0' ?>
                                </span>
                                <span class="text-base sm:text-lg font-medium text-gray-400">/ 5.0</span>
                            </div>

                            <div class="flex items-center gap-1 mt-2" aria-label="Rating <?= $totalUlasan > 0 ? number_format($sellerStats['rating_toko'], 1) : '0.0' ?> dari 5">
                                <?php $roundedAvg = (int)round($sellerStats['rating_toko']); ?>
                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                    <i class="ph-fill ph-star text-lg <?= ($totalUlasan > 0 && $s <= $roundedAvg) ? 'text-brand-yellow' : 'text-gray-200' ?>" aria-hidden="true"></i>
                                <?php endfor; ?>
                            </div>

                            <p class="mt-2.5 text-xs sm:text-[13px] font-bold text-[#272727]">
                                <?= $persenPuas ?>% Pembeli Merasa Puas
                            </p>
                            <p class="mt-0.5 text-[11px] sm:text-xs text-gray-500">
                                Berdasarkan <?= number_format($totalUlasan, 0, ',', '.') ?> ulasan terverifikasi
                            </p>
                        </div>

                        <div class="space-y-2.5">
                            <?php foreach ([5, 4, 3, 2, 1] as $star): ?>
                                <?php $pct = $ratingPercent[$star]; ?>
                                <div class="flex items-center gap-3 text-xs sm:text-[13px]">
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

                    <div class="mt-6 pt-5 border-t border-gray-100 flex flex-wrap items-center gap-2.5" id="review-filter-bar">
                        <button type="button" data-review-filter="all"
                            class="review-filter-btn px-4 py-2 rounded-full text-xs font-bold bg-brand-yellow text-[#272727] border border-brand-yellow transition cursor-pointer">
                            Semua Ulasan
                        </button>
                        <button type="button" data-review-filter="star5"
                            class="review-filter-btn px-4 py-2 rounded-full text-xs font-semibold bg-white text-gray-700 border border-gray-200 hover:border-gray-300 transition cursor-pointer">
                            5 Bintang
                        </button>
                        <button type="button" data-review-filter="photo"
                            class="review-filter-btn px-4 py-2 rounded-full text-xs font-semibold bg-white text-gray-700 border border-gray-200 hover:border-gray-300 transition cursor-pointer">
                            Dengan Foto
                        </button>
                    </div>
                </div>

                <?php if ($totalUlasan === 0): ?>
                    <div class="mt-4 bg-white border border-gray-200/80 rounded-xl p-10 text-center">
                        <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                            <i class="ph ph-chat-centered-text text-2xl" aria-hidden="true"></i>
                        </div>
                        <h3 class="text-sm font-bold text-[#272727]">Belum ada ulasan</h3>
                        <p class="text-xs text-gray-500 mt-1">Ulasan dari pembeli yang telah menyelesaikan transaksi akan tampil di sini.</p>
                    </div>
                <?php else: ?>
                    <div id="store-review-list" class="mt-4 space-y-4">
                        <?php foreach ($ulasanList as $ul): ?>
                            <?php
                            $buyerName = (string)($ul['nama_pembeli'] ?? 'Pembeli');
                            $buyerInit = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $buyerName), 0, 2) ?: 'PB');
                            $hasPhoto  = !empty($ul['fotos']);
                            ?>
                            <article class="review-card-item bg-white border border-gray-200/80 p-5 sm:p-6 shadow-[0_1px_2px_rgba(0,0,0,0.02)]"
                                data-rating="<?= (int)$ul['rating_int'] ?>"
                                data-has-photo="<?= $hasPhoto ? '1' : '0' ?>">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-full bg-[#272727] text-brand-yellow flex items-center justify-center font-bold text-xs shrink-0">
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
                                        class="inline-flex items-center gap-1.5 bg-gray-100 hover:bg-gray-200/70 text-gray-600 text-[11px] sm:text-xs font-medium px-2.5 py-1 rounded-md transition max-w-full">
                                        <span class="truncate">Produk: <?= htmlspecialchars((string)$ul['nama_produk'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </a>
                                </div>

                                <?php if (trim((string)($ul['komentar'] ?? '')) !== ''): ?>
                                    <p class="mt-3 text-xs sm:text-sm text-gray-700 leading-relaxed whitespace-pre-line">
                                        <?= htmlspecialchars((string)$ul['komentar'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                <?php endif; ?>

                                <?php if ($hasPhoto): ?>
                                    <div class="mt-3.5 flex flex-wrap items-center gap-2.5">
                                        <?php foreach ($ul['fotos'] as $fotoPath): ?>
                                            <button type="button"
                                                class="review-photo-trigger w-16 h-16 sm:w-20 sm:h-20 rounded-lg border border-gray-200 overflow-hidden bg-gray-50 hover:opacity-90 transition cursor-pointer"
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

                    <div id="review-empty-filter" class="hidden mt-4 bg-white border border-gray-200/80 rounded-xl p-10 text-center">
                        <div class="w-12 h-12 rounded-full bg-gray-100 text-gray-400 flex items-center justify-center mx-auto mb-3">
                            <i class="ph ph-funnel-x text-2xl" aria-hidden="true"></i>
                        </div>
                        <h3 class="text-sm font-bold text-[#272727]">Belum ada ulasan pada filter ini</h3>
                        <p class="text-xs text-gray-500 mt-1">Coba pilih filter lain untuk melihat ulasan pembeli.</p>
                        <button type="button" id="btn-review-reset"
                            class="mt-4 inline-flex items-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold text-xs px-4 py-2 rounded-lg transition cursor-pointer">
                            Tampilkan Semua Ulasan
                        </button>
                    </div>
                <?php endif; ?>
            </section>

            <div id="review-photo-modal" class="fixed inset-0 z-50 hidden bg-black/75 p-4 flex items-center justify-center" role="dialog" aria-modal="true" aria-label="Pratinjau foto ulasan">
                <button type="button" id="review-photo-close" aria-label="Tutup pratinjau"
                    class="absolute top-4 right-4 w-10 h-10 rounded-full bg-white/15 hover:bg-white/25 text-white flex items-center justify-center transition cursor-pointer">
                    <i class="ph-bold ph-x text-lg" aria-hidden="true"></i>
                </button>
                <img id="review-photo-preview" src="" alt="Foto ulasan diperbesar" class="max-w-full max-h-[85vh] rounded-lg shadow-2xl object-contain" />
            </div>

        <?php endif; ?>
    </main>

    <!-- Footer Utama -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            // 1. Toast Demo Chat Seller
            const btnChat = document.getElementById('btn-chat-seller');
            const demoToast = document.getElementById('demo-toast');
            const demoToastClose = document.getElementById('demo-toast-close');
            let toastTimer = null;

            function showDemoToast() {
                if (!demoToast) return;
                demoToast.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(() => {
                    demoToast.classList.add('hidden');
                }, 4000);
            }

            if (btnChat) {
                btnChat.addEventListener('click', showDemoToast);
            }
            if (demoToastClose && demoToast) {
                demoToastClose.addEventListener('click', () => {
                    demoToast.classList.add('hidden');
                    if (toastTimer) clearTimeout(toastTimer);
                });
            }

            // 2. Navigasi Tab (Produk / Ulasan)
            const tabButtons = document.querySelectorAll('.tab-trigger');
            const panelProduk = document.getElementById('panel-produk');
            const panelUlasan = document.getElementById('panel-ulasan');

            tabButtons.forEach((btn) => {
                btn.addEventListener('click', () => {
                    const targetId = btn.getAttribute('aria-controls');
                    tabButtons.forEach((b) => {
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

            // 3. Toggle Sidebar Filter di Mobile
            const mobileFilterToggle = document.getElementById('mobile-filter-toggle');
            const filterSidebar = document.getElementById('filter-sidebar');
            if (mobileFilterToggle && filterSidebar) {
                mobileFilterToggle.addEventListener('click', () => {
                    filterSidebar.classList.toggle('hidden');
                });
            }

            const grid = document.getElementById('store-product-grid');
            if (grid) {
                const cards = Array.from(grid.querySelectorAll('.store-product-item'));
                const catBtns = Array.from(document.querySelectorAll('.cat-filter-btn'));
                const filterNegoEl = document.getElementById('filter-nego');
                const filterBarterEl = document.getElementById('filter-barter');
                const searchInput = document.getElementById('store-search-input');
                const sortSelect = document.getElementById('store-sort-select');
                const countEl = document.getElementById('visible-product-count');
                const emptyState = document.getElementById('store-empty-filter');
                const resetBtn = document.getElementById('btn-reset-filter');
                const emptyResetBtn = document.getElementById('btn-empty-reset');
                const mobileFilterBadge = document.getElementById('mobile-filter-badge');

                let activeCategory = 'all';
                let filterNego = false;
                let filterBarter = false;
                let searchQuery = '';
                let activeSort = 'terlaris';

                function matchTransaksi(card) {
                    const isNego = card.dataset.nego === '1';
                    const isBarter = card.dataset.barter === '1';
                    if (filterNego && filterBarter) return isNego || isBarter;
                    if (filterNego) return isNego;
                    if (filterBarter) return isBarter;
                    return true;
                }

                function updateCategoryUI() {
                    catBtns.forEach((btn) => {
                        const isActive = btn.dataset.category === activeCategory;
                        const badge = btn.querySelector('.cat-count');
                        btn.className = 'cat-filter-btn w-full flex items-center justify-between px-3 py-2 text-xs sm:text-[13px] transition cursor-pointer ' +
                            (isActive ?
                                'font-bold bg-brand-yellow text-[#272727]' :
                                'font-medium text-gray-700 hover:bg-gray-50');
                        if (badge) {
                            badge.className = 'cat-count inline-flex items-center justify-center min-w-[22px] h-5 px-1.5 rounded-full text-[11px] ' +
                                (isActive ?
                                    'font-bold bg-white text-[#272727]' :
                                    'font-semibold bg-gray-100 text-gray-600');
                        }
                    });
                }

                function applyFilterAndSort() {
                    const q = searchQuery.trim().toLowerCase();
                    let visibleCount = 0;

                    // Sortir DOM
                    const sorted = [...cards].sort((a, b) => {
                        const priceA = Number(a.dataset.price || 0);
                        const priceB = Number(b.dataset.price || 0);
                        const soldA = Number(a.dataset.sold || 0);
                        const soldB = Number(b.dataset.sold || 0);
                        const createdA = Number(a.dataset.created || 0);
                        const createdB = Number(b.dataset.created || 0);

                        if (activeSort === 'harga_asc') return priceA - priceB;
                        if (activeSort === 'harga_desc') return priceB - priceA;
                        if (activeSort === 'terbaru') return createdB - createdA;
                        // default: terlaris
                        return (soldB - soldA) || (createdB - createdA);
                    });

                    sorted.forEach((card) => {
                        const matchesCat = activeCategory === 'all' || card.dataset.category === activeCategory;
                        const matchesTrx = matchTransaksi(card);
                        const matchesQ = q === '' || (card.dataset.name || '').includes(q);
                        const show = matchesCat && matchesTrx && matchesQ;

                        card.classList.toggle('hidden', !show);
                        if (show) visibleCount++;
                        grid.appendChild(card);
                    });

                    if (countEl) countEl.textContent = String(visibleCount);
                    if (emptyState) emptyState.classList.toggle('hidden', visibleCount > 0);

                    if (mobileFilterBadge) {
                        const hasFilter = activeCategory !== 'all' || filterNego || filterBarter;
                        mobileFilterBadge.classList.toggle('hidden', !hasFilter);
                        mobileFilterBadge.classList.toggle('inline-flex', hasFilter);
                    }
                }

                function resetAllFilters() {
                    activeCategory = 'all';
                    filterNego = false;
                    filterBarter = false;
                    searchQuery = '';
                    activeSort = 'terlaris';
                    if (filterNegoEl) filterNegoEl.checked = false;
                    if (filterBarterEl) filterBarterEl.checked = false;
                    if (searchInput) searchInput.value = '';
                    if (sortSelect) sortSelect.value = 'terlaris';
                    updateCategoryUI();
                    applyFilterAndSort();
                }

                catBtns.forEach((btn) => {
                    btn.addEventListener('click', () => {
                        activeCategory = btn.dataset.category || 'all';
                        updateCategoryUI();
                        applyFilterAndSort();
                    });
                });

                if (filterNegoEl) {
                    filterNegoEl.addEventListener('change', (e) => {
                        filterNego = Boolean(e.target.checked);
                        applyFilterAndSort();
                    });
                }

                if (filterBarterEl) {
                    filterBarterEl.addEventListener('change', (e) => {
                        filterBarter = Boolean(e.target.checked);
                        applyFilterAndSort();
                    });
                }

                if (searchInput) {
                    searchInput.addEventListener('input', (e) => {
                        searchQuery = e.target.value || '';
                        applyFilterAndSort();
                    });
                }

                if (sortSelect) {
                    sortSelect.addEventListener('change', (e) => {
                        activeSort = e.target.value || 'terlaris';
                        applyFilterAndSort();
                    });
                }

                if (resetBtn) resetBtn.addEventListener('click', resetAllFilters);
                if (emptyResetBtn) emptyResetBtn.addEventListener('click', resetAllFilters);
            }

            const reviewFilterBtns = Array.from(document.querySelectorAll('.review-filter-btn'));
            const reviewCards = Array.from(document.querySelectorAll('.review-card-item'));
            const reviewEmpty = document.getElementById('review-empty-filter');
            const reviewResetBtn = document.getElementById('btn-review-reset');

            function applyReviewFilter(mode) {
                reviewFilterBtns.forEach((btn) => {
                    const isActive = btn.dataset.reviewFilter === mode;
                    btn.className = 'review-filter-btn px-4 py-2 rounded-full text-xs transition cursor-pointer ' +
                        (isActive ?
                            'font-bold bg-brand-yellow text-[#272727] border border-brand-yellow' :
                            'font-semibold bg-white text-gray-700 border border-gray-200 hover:border-gray-300');
                });

                let visibleReviews = 0;
                reviewCards.forEach((card) => {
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

            reviewFilterBtns.forEach((btn) => {
                btn.addEventListener('click', () => {
                    applyReviewFilter(btn.dataset.reviewFilter || 'all');
                });
            });

            if (reviewResetBtn) {
                reviewResetBtn.addEventListener('click', () => applyReviewFilter('all'));
            }

            const photoModal = document.getElementById('review-photo-modal');
            const photoPreview = document.getElementById('review-photo-preview');
            const photoClose = document.getElementById('review-photo-close');

            function closePhotoModal() {
                if (!photoModal) return;
                photoModal.classList.add('hidden');
                if (photoPreview) photoPreview.src = '';
            }

            document.querySelectorAll('.review-photo-trigger').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const src = btn.dataset.photoSrc || '';
                    if (!src || !photoModal || !photoPreview) return;
                    photoPreview.src = src;
                    photoModal.classList.remove('hidden');
                });
            });

            if (photoClose) photoClose.addEventListener('click', closePhotoModal);
            if (photoModal) {
                photoModal.addEventListener('click', (e) => {
                    if (e.target === photoModal) closePhotoModal();
                });
            }
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && photoModal && !photoModal.classList.contains('hidden')) {
                    closePhotoModal();
                }
            });
        })();
    </script>
</body>

</html>