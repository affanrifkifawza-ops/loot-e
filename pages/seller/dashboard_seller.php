<?php
// dashboard_seller.php - Halaman Dashboard Seller (Guard Login & BR-04)
require_once dirname(__DIR__, 2) . "/includes/auth.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=dashboard_seller.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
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

// Sinkronkan session dengan data terbaru dari database (BR-04)
$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

if ((int)$userRow['is_verified'] !== 1) {
    $_SESSION['verifikasi_flash'] = [
        'type'    => 'error',
        'message' => 'Selesaikan verifikasi akun terlebih dahulu untuk mengakses Toko Saya.',
    ];
    header("Location: verifikasi_akun.php");
    exit;
}

$currentUser = getCurrentUser();
$navActivePage = 'dashboard_seller';

$accountActiveMenu = 'toko_dashboard';
$accountSidebarUser = [
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'is_verified' => 1,
];

// 1. Ringkasan Toko & Status Produk (Query PDO dari tabel produk, pesanan, ulasan)
$stmtProdSummary = $db->prepare("
    SELECT
        COUNT(*) AS total_produk,
        COALESCE(SUM(CASE WHEN status_produk = 'tersedia' AND stok > 0 THEN 1 ELSE 0 END), 0) AS produk_aktif,
        COALESCE(SUM(CASE WHEN status_produk = 'draft' THEN 1 ELSE 0 END), 0) AS produk_draft,
        COALESCE(SUM(CASE WHEN status_produk = 'nonaktif' THEN 1 ELSE 0 END), 0) AS produk_nonaktif,
        COALESCE(SUM(CASE WHEN status_produk = 'habis' OR (status_produk = 'tersedia' AND stok <= 0) THEN 1 ELSE 0 END), 0) AS produk_habis,
        COALESCE(SUM(CASE WHEN status_produk = 'tersedia' AND (deskripsi IS NULL OR TRIM(deskripsi) = '') THEN 1 ELSE 0 END), 0) AS perlu_diperbarui
    FROM produk
    WHERE id_penjual = ?
");
$stmtProdSummary->execute([$userId]);
$prodSummary = $stmtProdSummary->fetch() ?: [];

$stmtPesananAktif = $db->prepare("
    SELECT COUNT(DISTINCT ps.id) AS total
    FROM pesanan ps
    INNER JOIN detail_pesanan dp ON dp.id_pesanan = ps.id
    INNER JOIN produk pr ON pr.id = dp.id_produk
    WHERE pr.id_penjual = ?
      AND ps.status_pesanan IN ('menunggu_pembayaran', 'dibayar', 'dikirim')
");
$stmtPesananAktif->execute([$userId]);
$pesananAktif = (int)$stmtPesananAktif->fetchColumn();

$stmtUlasanSummary = $db->prepare("
    SELECT
        COUNT(u.id) AS total_ulasan,
        COALESCE(ROUND(AVG(u.rating), 1), 0) AS avg_rating
    FROM ulasan u
    INNER JOIN produk pr ON pr.id = u.id_produk
    WHERE pr.id_penjual = ?
");
$stmtUlasanSummary->execute([$userId]);
$ulasanSummary = $stmtUlasanSummary->fetch() ?: [];
$totalUlasan = (int)($ulasanSummary['total_ulasan'] ?? 0);
$ratingToko  = $totalUlasan > 0 ? number_format((float)$ulasanSummary['avg_rating'], 1, '.', '') : '0.0';

$ringkasanToko = [
    ['value' => (string)(int)($prodSummary['total_produk'] ?? 0), 'label' => 'Total Produk',  'icon' => 'ph-cube'],
    ['value' => (string)(int)($prodSummary['produk_aktif'] ?? 0), 'label' => 'Produk Aktif',  'icon' => 'ph-monitor'],
    ['value' => (string)$pesananAktif,                            'label' => 'Pesanan Aktif', 'icon' => 'ph-shopping-cart'],
    ['value' => $ratingToko,                                      'label' => 'Rating Toko',   'icon' => 'ph-star'],
];

$statusProduk = [
    ['value' => (string)(int)($prodSummary['produk_draft'] ?? 0),     'label' => 'Draft',            'icon' => 'ph-file-text'],
    ['value' => (string)(int)($prodSummary['produk_nonaktif'] ?? 0),  'label' => 'Nonaktif',         'icon' => 'ph-power'],
    ['value' => (string)(int)($prodSummary['produk_habis'] ?? 0),     'label' => 'Stok Habis',       'icon' => 'ph-package'],
    ['value' => (string)(int)($prodSummary['perlu_diperbarui'] ?? 0), 'label' => 'Perlu Diperbarui', 'icon' => 'ph-arrows-clockwise'],
];

// 2. Ringkasan Performa (Penawaran Masuk & Pembeli Unik yang Berinteraksi)
$stmtNegoMasuk = $db->prepare("
    SELECT COUNT(*)
    FROM negosiasi n
    INNER JOIN produk pr ON pr.id = n.id_produk
    WHERE pr.id_penjual = ?
      AND n.status IN ('pending', 'counter_offer')
");
$stmtNegoMasuk->execute([$userId]);
$negoMasuk = (int)$stmtNegoMasuk->fetchColumn();

$stmtBarterMasuk = $db->prepare("
    SELECT COUNT(*)
    FROM barter b
    INNER JOIN produk pr ON pr.id = b.id_produk_diincar
    WHERE pr.id_penjual = ?
      AND b.status IN ('pending', 'counter_offer')
");
$stmtBarterMasuk->execute([$userId]);
$barterMasuk = (int)$stmtBarterMasuk->fetchColumn();

$stmtInteraksiPembeli = $db->prepare("
    SELECT COUNT(DISTINCT buyer_id) FROM (
        SELECT ps.id_pembeli AS buyer_id
        FROM pesanan ps
        INNER JOIN detail_pesanan dp ON dp.id_pesanan = ps.id
        INNER JOIN produk pr ON pr.id = dp.id_produk
        WHERE pr.id_penjual = ?
        UNION
        SELECT n.id_pembeli AS buyer_id
        FROM negosiasi n
        INNER JOIN produk pr ON pr.id = n.id_produk
        WHERE pr.id_penjual = ?
        UNION
        SELECT b.id_pembeli AS buyer_id
        FROM barter b
        INNER JOIN produk pr ON pr.id = b.id_produk_diincar
        WHERE pr.id_penjual = ?
        UNION
        SELECT k.id_pembeli AS buyer_id
        FROM keranjang k
        INNER JOIN produk pr ON pr.id = k.id_produk
        WHERE pr.id_penjual = ?
    ) AS unique_buyers
");
$stmtInteraksiPembeli->execute([$userId, $userId, $userId, $userId]);
$pengunjungToko = (int)$stmtInteraksiPembeli->fetchColumn();

$ringkasanPerforma = [
    ['value' => (string)$pengunjungToko,                'label' => 'Pengunjung Toko', 'icon' => 'ph-users-three'],
    ['value' => (string)($negoMasuk + $barterMasuk),    'label' => 'Penawaran Masuk', 'icon' => 'ph-chat-circle-dots'],
    ['value' => (string)$totalUlasan,                   'label' => 'Total Ulasan',    'icon' => 'ph-star'],
];

// 3. Statistik Penjualan (7 Hari, 30 Hari, 90 Hari)
function buildSellerSalesPeriod(PDO $db, int $userId, string $key, string $label, string $subtitle, int $days): array
{
    $tz = new DateTimeZone('Asia/Jakarta');
    $endDate = new DateTimeImmutable('today', $tz);
    $startDate = $endDate->modify('-' . ($days - 1) . ' days');
    $startDateStr = $startDate->format('Y-m-d 00:00:00');

    $stmtKpi = $db->prepare("
        SELECT
            COALESCE(SUM(dp.kuantitas * dp.harga_satuan), 0) AS pendapatan,
            COUNT(DISTINCT ps.id) AS transaksi_selesai,
            COALESCE(SUM(dp.kuantitas), 0) AS produk_terjual
        FROM detail_pesanan dp
        INNER JOIN pesanan ps ON ps.id = dp.id_pesanan
        INNER JOIN produk pr ON pr.id = dp.id_produk
        WHERE pr.id_penjual = ?
          AND ps.status_pesanan = 'selesai'
          AND ps.created_at >= ?
    ");
    $stmtKpi->execute([$userId, $startDateStr]);
    $kpiRow = $stmtKpi->fetch() ?: [];

    $stmtDaily = $db->prepare("
        SELECT DATE(ps.created_at) AS tgl, COALESCE(SUM(dp.kuantitas), 0) AS qty
        FROM detail_pesanan dp
        INNER JOIN pesanan ps ON ps.id = dp.id_pesanan
        INNER JOIN produk pr ON pr.id = dp.id_produk
        WHERE pr.id_penjual = ?
          AND ps.status_pesanan = 'selesai'
          AND ps.created_at >= ?
        GROUP BY DATE(ps.created_at)
        ORDER BY tgl ASC
    ");
    $stmtDaily->execute([$userId, $startDateStr]);
    $dailyMap = [];
    foreach ($stmtDaily->fetchAll() as $row) {
        $dailyMap[(string)$row['tgl']] = (int)$row['qty'];
    }

    $bulanShort = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    $labels = [];
    $values = [];

    if ($key === '7d') {
        for ($i = 0; $i < 7; $i++) {
            $d = $startDate->modify('+' . $i . ' days');
            $mIdx = (int)$d->format('n');
            $labels[] = $d->format('j') . ' ' . ($bulanShort[$mIdx] ?? $d->format('M'));
            $values[] = $dailyMap[$d->format('Y-m-d')] ?? 0;
        }
    } elseif ($key === '30d') {
        $buckets = [0, 0, 0, 0];
        for ($i = 0; $i < 30; $i++) {
            $d = $startDate->modify('+' . $i . ' days');
            $qty = $dailyMap[$d->format('Y-m-d')] ?? 0;
            $bucketIdx = min(3, (int)floor($i / 8));
            $buckets[$bucketIdx] += $qty;
        }
        $labels = ['Minggu 1', 'Minggu 2', 'Minggu 3', 'Minggu 4'];
        $values = $buckets;
    } else {
        $monthBuckets = [];
        for ($m = 2; $m >= 0; $m--) {
            $monthDate = $endDate->modify('first day of this month')->modify('-' . $m . ' months');
            $ym = $monthDate->format('Y-m');
            $mIdx = (int)$monthDate->format('n');
            $monthBuckets[$ym] = [
                'label' => $bulanShort[$mIdx] ?? $monthDate->format('M'),
                'qty'   => 0,
            ];
        }
        foreach ($dailyMap as $tgl => $qty) {
            $ym = substr($tgl, 0, 7);
            if (isset($monthBuckets[$ym])) {
                $monthBuckets[$ym]['qty'] += $qty;
            }
        }
        foreach ($monthBuckets as $mb) {
            $labels[] = $mb['label'];
            $values[] = $mb['qty'];
        }
    }

    $maxVal = !empty($values) ? max($values) : 0;
    $yMax = max(6, (int)(ceil($maxVal / 3) * 3));

    return [
        'label'    => $label,
        'subtitle' => $subtitle,
        'kpis'     => [
            ['value' => formatRupiah((int)($kpiRow['pendapatan'] ?? 0)),        'label' => 'Pendapatan',        'icon' => 'ph-coins'],
            ['value' => (string)(int)($kpiRow['transaksi_selesai'] ?? 0),       'label' => 'Transaksi Selesai', 'icon' => 'ph-check-circle'],
            ['value' => (string)(int)($kpiRow['produk_terjual'] ?? 0),          'label' => 'Produk Terjual',    'icon' => 'ph-cube'],
        ],
        'labels' => $labels,
        'values' => $values,
        'yMax'   => $yMax,
    ];
}

$statistikPeriode = [
    '7d'  => buildSellerSalesPeriod($db, $userId, '7d', '7 Hari Terakhir', 'Performa penjualan tokomu dalam 7 hari terakhir.', 7),
    '30d' => buildSellerSalesPeriod($db, $userId, '30d', '30 Hari Terakhir', 'Performa penjualan tokomu dalam 30 hari terakhir.', 30),
    '90d' => buildSellerSalesPeriod($db, $userId, '90d', '90 Hari Terakhir', 'Performa penjualan tokomu dalam 90 hari terakhir.', 90),
];

$defaultStatistik = $statistikPeriode['7d'];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Dashboard Toko | Loot-E</title>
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
        #chart-points-layer circle:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        .chart-area-path {
            transition: opacity 480ms ease;
        }

        .chart-point-node {
            transform-box: fill-box;
            transform-origin: center;
            transition:
                opacity 260ms cubic-bezier(0.16, 1, 0.3, 1),
                transform 260ms cubic-bezier(0.16, 1, 0.3, 1),
                stroke-width 150ms ease;
        }

        .chart-point-node:hover,
        .chart-point-node:focus-visible {
            transform: scale(1.3);
            stroke-width: 3;
        }

        @keyframes dashboardSectionIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .dashboard-section-reveal {
            animation: dashboardSectionIn 420ms cubic-bezier(0.16, 1, 0.3, 1) both;
            animation-delay: var(--section-delay, 0ms);
        }

        .chart-guide-line {
            transition: opacity 150ms ease;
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

            <!-- Area Konten Utama Dashboard Seller -->
            <section class="flex-1 w-full min-w-0">
                <header>
                    <h1 class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Dashboard
                    </h1>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                        Pantau produk yang kamu jual di Loot-E
                    </p>
                </header>

                <div class="mt-5 space-y-5">

                    <!-- Section 1: Ringkasan Toko -->
                    <section aria-labelledby="heading-ringkasan-toko"
                        style="--section-delay: 0ms;"
                        class="dashboard-section-reveal bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5 sm:p-6">
                        <h2 id="heading-ringkasan-toko" class="text-sm sm:text-[15px] font-bold text-[#272727] mb-3.5">
                            Ringkasan Toko
                        </h2>
                        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5">
                            <?php foreach ($ringkasanToko as $item): ?>
                                <div class="group bg-[#F4F4F4] hover:bg-[#ECECEC] hover:-translate-y-0.5 transition-all duration-150 px-4 py-3.5 flex items-center gap-3.5">
                                    <div class="w-11 h-11 rounded-[4px] bg-[#272727] flex items-center justify-center shrink-0 transition-transform duration-150 group-hover:scale-105">
                                        <i class="ph <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> text-[21px] text-[#FFC914]" aria-hidden="true"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <p data-kpi-countup class="text-[19px] font-extrabold text-[#272727] leading-tight">
                                            <?= htmlspecialchars($item['value'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-[11px] font-medium text-[#52525B] mt-0.5 truncate">
                                            <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <!-- Section 2: Statistik Penjualan -->
                    <section aria-labelledby="heading-statistik-penjualan"
                        style="--section-delay: 70ms;"
                        class="dashboard-section-reveal bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5 sm:p-6">
                        <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                            <div>
                                <h2 id="heading-statistik-penjualan" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Statistik Penjualan
                                </h2>
                                <p id="sales-period-subtitle" class="text-[11px] sm:text-xs text-[#52525B] mt-0.5">
                                    <?= htmlspecialchars($defaultStatistik['subtitle'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>

                            <div class="relative">
                                <label for="sales-period-select" class="sr-only">Pilih periode statistik penjualan</label>
                                <select id="sales-period-select"
                                    class="bg-[#F4F4F4] border border-gray-200 text-xs font-medium text-[#272727] pl-3 pr-8 py-1.5 rounded-[3px] appearance-none hover:border-gray-300 transition">
                                    <?php foreach ($statistikPeriode as $periodKey => $periodData): ?>
                                        <option value="<?= htmlspecialchars($periodKey, ENT_QUOTES, 'UTF-8') ?>" <?= $periodKey === '7d' ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($periodData['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <i class="ph ph-caret-down text-xs text-[#52525B] pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2" aria-hidden="true"></i>
                            </div>
                        </div>

                        <!-- 3 KPI Penjualan -->
                        <div id="sales-kpi-grid" class="grid grid-cols-1 sm:grid-cols-3 gap-3.5 mb-5">
                            <?php foreach ($defaultStatistik['kpis'] as $idx => $kpi): ?>
                                <div class="group bg-[#F4F4F4] hover:bg-[#ECECEC] hover:-translate-y-0.5 transition-all duration-150 px-4 py-3.5 flex items-center gap-3.5">
                                    <div class="w-11 h-11 rounded-[4px] bg-[#272727] flex items-center justify-center shrink-0 transition-transform duration-150 group-hover:scale-105">
                                        <i class="ph <?= htmlspecialchars($kpi['icon'], ENT_QUOTES, 'UTF-8') ?> text-[21px] text-[#FFC914]" aria-hidden="true"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <p data-sales-kpi-value="<?= $idx ?>" class="text-[19px] font-extrabold text-[#272727] leading-tight truncate">
                                            <?= htmlspecialchars($kpi['value'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-[11px] font-medium text-[#52525B] mt-0.5 truncate">
                                            <?= htmlspecialchars($kpi['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <!-- Grafik Tren Penjualan -->
                        <div class="relative w-full">
                            <svg id="sales-trend-chart" viewBox="0 0 760 220" class="w-full h-auto block overflow-visible"
                                role="img" aria-label="Grafik tren penjualan dalam 7 hari terakhir">
                                <defs>
                                    <linearGradient id="salesAreaGradient" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0%" stop-color="#FFC914" stop-opacity="0.24" />
                                        <stop offset="100%" stop-color="#FFC914" stop-opacity="0.02" />
                                    </linearGradient>
                                </defs>
                                <g id="chart-grid-layer"></g>
                                <line id="chart-guide-line" class="chart-guide-line opacity-0 pointer-events-none" x1="0" x2="0" y1="16" y2="186" stroke="#D1D5DB" stroke-width="1" stroke-dasharray="3 3"></line>
                                <path id="chart-area-path" class="chart-area-path" fill="url(#salesAreaGradient)" d=""></path>
                                <path id="chart-line-path" fill="none" stroke="#EAB308" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" d=""></path>
                                <g id="chart-points-layer"></g>
                            </svg>
                            <div id="chart-tooltip"
                                class="pointer-events-none hidden absolute z-10 -translate-x-1/2 -translate-y-full bg-[#272727] text-white text-[11px] font-semibold px-2.5 py-1 rounded-[3px] shadow-md whitespace-nowrap">
                            </div>
                        </div>
                    </section>

                    <!-- Section 3: Status Produk -->
                    <section aria-labelledby="heading-status-produk"
                        style="--section-delay: 140ms;"
                        class="dashboard-section-reveal bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5 sm:p-6">
                        <h2 id="heading-status-produk" class="text-sm sm:text-[15px] font-bold text-[#272727] mb-3.5">
                            Status Produk
                        </h2>
                        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5">
                            <?php foreach ($statusProduk as $item): ?>
                                <div class="group bg-[#F4F4F4] hover:bg-[#ECECEC] hover:-translate-y-0.5 transition-all duration-150 px-4 py-3.5 flex items-center gap-3.5">
                                    <div class="w-11 h-11 rounded-[4px] bg-[#272727] flex items-center justify-center shrink-0 transition-transform duration-150 group-hover:scale-105">
                                        <i class="ph <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> text-[21px] text-[#FFC914]" aria-hidden="true"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <p data-kpi-countup class="text-[19px] font-extrabold text-[#272727] leading-tight">
                                            <?= htmlspecialchars($item['value'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-[11px] font-medium text-[#52525B] mt-0.5 truncate">
                                            <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <!-- Section 4: Ringkasan Performa -->
                    <section aria-labelledby="heading-ringkasan-performa"
                        style="--section-delay: 210ms;"
                        class="dashboard-section-reveal bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5 sm:p-6">
                        <h2 id="heading-ringkasan-performa" class="text-sm sm:text-[15px] font-bold text-[#272727] mb-3.5">
                            Ringkasan Performa
                        </h2>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
                            <?php foreach ($ringkasanPerforma as $item): ?>
                                <div class="group bg-[#F4F4F4] hover:bg-[#ECECEC] hover:-translate-y-0.5 transition-all duration-150 px-4 py-3.5 flex items-center gap-3.5">
                                    <div class="w-11 h-11 rounded-[4px] bg-[#272727] flex items-center justify-center shrink-0 transition-transform duration-150 group-hover:scale-105">
                                        <i class="ph <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> text-[21px] text-[#FFC914]" aria-hidden="true"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <p data-kpi-countup class="text-[19px] font-extrabold text-[#272727] leading-tight">
                                            <?= htmlspecialchars($item['value'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                        <p class="text-[11px] font-medium text-[#52525B] mt-0.5 truncate">
                                            <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                </div>
            </section>

        </div>
    </main>

    <!-- Toast Notifikasi -->
    <div id="dashboard-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <!-- Footer & Help FAB -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const toast = document.getElementById('dashboard-toast');
            let toastTimer = null;

            function showToast(message) {
                if (!toast || !message) return;
                toast.textContent = message;
                toast.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 3200);
            }

            document.querySelectorAll('[data-demo-toast]').forEach(function(el) {
                el.addEventListener('click', function() {
                    const msg = el.getAttribute('data-demo-toast');
                    if (msg) showToast(msg);
                });
            });

            const salesPeriods = <?= json_encode($statistikPeriode, JSON_UNESCAPED_UNICODE) ?>;
            const periodSelect = document.getElementById('sales-period-select');
            const periodSubtitle = document.getElementById('sales-period-subtitle');
            const chartSvg = document.getElementById('sales-trend-chart');
            const gridLayer = document.getElementById('chart-grid-layer');
            const guideLine = document.getElementById('chart-guide-line');
            const areaPath = document.getElementById('chart-area-path');
            const linePath = document.getElementById('chart-line-path');
            const pointsLayer = document.getElementById('chart-points-layer');
            const tooltip = document.getElementById('chart-tooltip');
            const prefersReducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            let kpiAnimationFrame = null;

            function parseKpiValue(raw) {
                const str = String(raw || '').trim();
                const isRupiah = str.startsWith('Rp');
                const isDecimal = !isRupiah && /^\d+\.\d+$/.test(str);
                const numeric = isDecimal ?
                    parseFloat(str) :
                    parseInt(str.replace(/[^0-9]/g, ''), 10);
                return {
                    isRupiah: isRupiah,
                    isDecimal: isDecimal,
                    target: Number.isNaN(numeric) ? 0 : numeric,
                    raw: str
                };
            }

            function formatKpiNumber(num, isRupiah, isDecimal) {
                if (isDecimal) {
                    return num.toFixed(1);
                }
                const formatted = Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
                return isRupiah ? 'Rp ' + formatted : formatted;
            }

            function animateKpiElements(elementsWithTargets, frameSetter, frameGetter) {
                const existingFrame = frameGetter ? frameGetter() : null;
                if (existingFrame) {
                    cancelAnimationFrame(existingFrame);
                    frameSetter(null);
                }

                const items = elementsWithTargets.filter(function(item) {
                    return item.el !== null;
                });

                if (prefersReducedMotion || items.length === 0) {
                    items.forEach(function(item) {
                        item.el.textContent = item.raw;
                    });
                    return;
                }

                const duration = 520;
                const startTime = performance.now();

                function tick(now) {
                    const elapsed = now - startTime;
                    const progress = Math.min(elapsed / duration, 1);
                    const eased = 1 - Math.pow(1 - progress, 3);

                    items.forEach(function(item) {
                        if (progress >= 1) {
                            item.el.textContent = item.raw;
                        } else {
                            item.el.textContent = formatKpiNumber(item.target * eased, item.isRupiah, item.isDecimal);
                        }
                    });

                    if (progress < 1 && frameSetter) {
                        frameSetter(requestAnimationFrame(tick));
                    }
                }

                const frameId = requestAnimationFrame(tick);
                if (frameSetter) frameSetter(frameId);
            }

            function animateSalesKpis(kpis) {
                const items = kpis.map(function(kpi, idx) {
                    const el = document.querySelector('[data-sales-kpi-value="' + idx + '"]');
                    const parsed = parseKpiValue(kpi.value);
                    return {
                        el: el,
                        isRupiah: parsed.isRupiah,
                        isDecimal: parsed.isDecimal,
                        target: parsed.target,
                        raw: parsed.raw
                    };
                });

                animateKpiElements(
                    items,
                    function(id) {
                        kpiAnimationFrame = id;
                    },
                    function() {
                        return kpiAnimationFrame;
                    }
                );
            }

            let staticKpiFrame = null;
            const staticKpiItems = Array.prototype.slice.call(document.querySelectorAll('[data-kpi-countup]')).map(function(el) {
                const parsed = parseKpiValue(el.textContent);
                return {
                    el: el,
                    isRupiah: parsed.isRupiah,
                    isDecimal: parsed.isDecimal,
                    target: parsed.target,
                    raw: parsed.raw
                };
            });
            animateKpiElements(
                staticKpiItems,
                function(id) {
                    staticKpiFrame = id;
                },
                function() {
                    return staticKpiFrame;
                }
            );

            function renderSalesChart(periodKey) {
                const data = salesPeriods[periodKey];
                if (!data || !chartSvg) return;

                if (periodSubtitle) {
                    periodSubtitle.textContent = data.subtitle;
                }

                animateSalesKpis(data.kpis);

                chartSvg.setAttribute('aria-label', 'Grafik tren penjualan dalam ' + data.label.toLowerCase());

                const svgNS = 'http://www.w3.org/2000/svg';
                const padLeft = 34;
                const padRight = 22;
                const padTop = 16;
                const padBottom = 34;
                const width = 760;
                const height = 220;
                const plotW = width - padLeft - padRight;
                const plotH = height - padTop - padBottom;
                const yMax = data.yMax || 6;
                const stepCount = yMax <= 6 ? yMax : 5;

                gridLayer.innerHTML = '';
                pointsLayer.innerHTML = '';
                if (tooltip) tooltip.classList.add('hidden');
                if (guideLine) {
                    guideLine.setAttribute('y1', padTop);
                    guideLine.setAttribute('y2', padTop + plotH);
                    guideLine.classList.add('opacity-0');
                }

                for (let i = 0; i <= stepCount; i++) {
                    const val = Math.round((yMax / stepCount) * i);
                    const y = padTop + plotH - (val / yMax) * plotH;

                    const line = document.createElementNS(svgNS, 'line');
                    line.setAttribute('x1', padLeft);
                    line.setAttribute('x2', width - padRight);
                    line.setAttribute('y1', y);
                    line.setAttribute('y2', y);
                    line.setAttribute('stroke', '#E5E7EB');
                    line.setAttribute('stroke-width', '1');
                    gridLayer.appendChild(line);

                    const label = document.createElementNS(svgNS, 'text');
                    label.setAttribute('x', padLeft - 10);
                    label.setAttribute('y', y + 4);
                    label.setAttribute('text-anchor', 'end');
                    label.setAttribute('fill', '#52525B');
                    label.setAttribute('font-size', '11');
                    label.setAttribute('font-family', '"Plus Jakarta Sans", system-ui, sans-serif');
                    label.textContent = String(val);
                    gridLayer.appendChild(label);
                }

                const count = data.values.length;
                const coords = data.values.map(function(val, idx) {
                    const x = count === 1 ? padLeft + plotW / 2 : padLeft + (idx / (count - 1)) * plotW;
                    const y = padTop + plotH - (val / yMax) * plotH;
                    return {
                        x: x,
                        y: y,
                        val: val,
                        label: data.labels[idx] || ''
                    };
                });

                if (coords.length > 0) {
                    const lineD = coords.map(function(pt, idx) {
                        return (idx === 0 ? 'M ' : 'L ') + pt.x.toFixed(1) + ' ' + pt.y.toFixed(1);
                    }).join(' ');
                    const baseY = (padTop + plotH).toFixed(1);
                    const areaD = lineD +
                        ' L ' + coords[coords.length - 1].x.toFixed(1) + ' ' + baseY +
                        ' L ' + coords[0].x.toFixed(1) + ' ' + baseY + ' Z';

                    linePath.style.transition = 'none';
                    linePath.setAttribute('d', lineD);
                    areaPath.setAttribute('d', areaD);

                    if (prefersReducedMotion) {
                        linePath.style.strokeDasharray = 'none';
                        linePath.style.strokeDashoffset = '0';
                        areaPath.style.opacity = '1';
                    } else {
                        const totalLen = linePath.getTotalLength();
                        linePath.style.strokeDasharray = String(totalLen);
                        linePath.style.strokeDashoffset = String(totalLen);
                        areaPath.style.opacity = '0';

                        linePath.getBoundingClientRect();

                        requestAnimationFrame(function() {
                            linePath.style.transition = 'stroke-dashoffset 700ms cubic-bezier(0.16, 1, 0.3, 1)';
                            linePath.style.strokeDashoffset = '0';
                            areaPath.style.opacity = '1';
                        });
                    }
                }

                coords.forEach(function(pt, idx) {
                    const xText = document.createElementNS(svgNS, 'text');
                    xText.setAttribute('x', pt.x);
                    xText.setAttribute('y', height - 10);
                    xText.setAttribute('text-anchor', 'middle');
                    xText.setAttribute('fill', '#52525B');
                    xText.setAttribute('font-size', '11');
                    xText.setAttribute('font-family', '"Plus Jakarta Sans", system-ui, sans-serif');
                    xText.textContent = pt.label;
                    gridLayer.appendChild(xText);

                    const circle = document.createElementNS(svgNS, 'circle');
                    circle.setAttribute('cx', pt.x);
                    circle.setAttribute('cy', pt.y);
                    circle.setAttribute('r', '4.5');
                    circle.setAttribute('fill', '#FFFFFF');
                    circle.setAttribute('stroke', '#EAB308');
                    circle.setAttribute('stroke-width', '2.5');
                    circle.setAttribute('tabindex', '0');
                    circle.setAttribute('role', 'img');
                    circle.setAttribute('aria-label', pt.label + ': ' + pt.val + ' produk terjual');
                    circle.classList.add('chart-point-node');
                    circle.style.cursor = 'pointer';

                    if (!prefersReducedMotion) {
                        circle.style.opacity = '0';
                        circle.style.transform = 'scale(0.5)';
                        setTimeout(function() {
                            circle.style.opacity = '1';
                            circle.style.transform = '';
                        }, 160 + idx * 65);
                    }

                    function showPointTooltip() {
                        if (guideLine) {
                            guideLine.setAttribute('x1', pt.x);
                            guideLine.setAttribute('x2', pt.x);
                            guideLine.classList.remove('opacity-0');
                        }
                        if (!tooltip) return;
                        const rect = chartSvg.getBoundingClientRect();
                        const leftPct = (pt.x / width) * 100;
                        const topPx = (pt.y / height) * rect.height - 10;
                        tooltip.textContent = pt.label + ': ' + pt.val + ' terjual';
                        tooltip.style.left = leftPct + '%';
                        tooltip.style.top = topPx + 'px';
                        tooltip.classList.remove('hidden');
                    }

                    function hidePointTooltip() {
                        if (guideLine) guideLine.classList.add('opacity-0');
                        if (tooltip) tooltip.classList.add('hidden');
                    }

                    circle.addEventListener('mouseenter', showPointTooltip);
                    circle.addEventListener('mouseleave', hidePointTooltip);
                    circle.addEventListener('focus', showPointTooltip);
                    circle.addEventListener('blur', hidePointTooltip);

                    pointsLayer.appendChild(circle);
                });
            }

            if (periodSelect) {
                periodSelect.addEventListener('change', function() {
                    renderSalesChart(periodSelect.value);
                });
                renderSalesChart(periodSelect.value || '7d');
            }
        })();
    </script>
</body>

</html>