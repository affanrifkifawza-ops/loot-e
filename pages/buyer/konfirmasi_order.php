<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";

if (!isLoggedIn()) {
    header("Location: login.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
ensureProfileSchemaColumns($db);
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

$currentUser = [
    'id'          => (int)$userRow['id'],
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'peran'       => (string)$userRow['peran'],
    'is_verified' => (int)$userRow['is_verified'],
];
$navActivePage = 'cart';

// ==========================================================
// GUARD AKSES: Hanya boleh dibuka setelah menyelesaikan aksi beli di checkout.php
// ==========================================================
$lastCheckout = $_SESSION['last_checkout_orders'] ?? null;
$rawOrderIds  = is_array($lastCheckout) ? ($lastCheckout['order_ids'] ?? []) : [];
$createdAtTs  = is_array($lastCheckout) ? (int)($lastCheckout['created_at'] ?? 0) : 0;
$orderIds     = array_values(array_unique(array_filter(array_map('intval', is_array($rawOrderIds) ? $rawOrderIds : []), static fn($id) => $id > 0)));

// Batasi masa berlaku sesi konfirmasi (15 menit) agar halaman tidak bisa diakses sembarangan
if (empty($orderIds) || ($createdAtTs > 0 && (time() - $createdAtTs) > 900)) {
    unset($_SESSION['last_checkout_orders']);
    header("Location: pesanan.php");
    exit;
}

function formatHargaKonfirmasi(int $nominal): string
{
    return 'Rp' . number_format($nominal, 0, ',', '.');
}

// Ambil data pesanan asli milik user dari database
$orderPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
$stmtOrders = $db->prepare("
    SELECT id, tipe_transaksi, kurir, biaya_pengiriman, biaya_layanan, biaya_proteksi,
           total_harga, metode_bayar, provider_bayar, alamat_kirim, catatan_penjual,
           status_pesanan, created_at
    FROM pesanan
    WHERE id_pembeli = ? AND id IN ($orderPlaceholders)
    ORDER BY id ASC
");
$stmtOrders->execute([$userId, ...$orderIds]);
$orderRows = $stmtOrders->fetchAll();

if (empty($orderRows)) {
    unset($_SESSION['last_checkout_orders']);
    header("Location: pesanan.php");
    exit;
}

$orderCodes       = [];
$totalGrandPaid   = 0;
$totalOngkirPaid  = 0;
$kurirName        = '';
$metodeBayarRaw   = '';
$providerBayarRaw = '';
$catatanPenjual   = '';

foreach ($orderRows as $row) {
    $oid = (int)$row['id'];
    $ts  = strtotime((string)$row['created_at']) ?: time();
    $orderCodes[]     = 'LE-' . date('Ymd', $ts) . '-' . str_pad((string)$oid, 3, '0', STR_PAD_LEFT);
    $totalGrandPaid  += (int)$row['total_harga'];
    $totalOngkirPaid += (int)($row['biaya_pengiriman'] ?? 0);
    if ($kurirName === '' && !empty($row['kurir'])) {
        $kurirName = (string)$row['kurir'];
    }
    if ($metodeBayarRaw === '') {
        $metodeBayarRaw = (string)$row['metode_bayar'];
    }
    if ($providerBayarRaw === '' && !empty($row['provider_bayar'])) {
        $providerBayarRaw = (string)$row['provider_bayar'];
    }
    if ($catatanPenjual === '' && !empty($row['catatan_penjual'])) {
        $catatanPenjual = trim((string)$row['catatan_penjual']);
    }
}

$orderCount = count($orderRows);
$metodeLabelMap = [
    'qris'             => 'QRIS',
    'transfer_bank'    => 'Transfer Bank (Virtual Account)',
    'ewallet'          => 'E-Wallet Direct',
    'tanpa_pembayaran' => 'Tanpa Pembayaran',
];
$paymentDisplay = $metodeLabelMap[$metodeBayarRaw] ?? 'QRIS';
if ($providerBayarRaw !== '') {
    $paymentDisplay .= ' - ' . $providerBayarRaw;
}

$kurirDisplay = $kurirName !== '' ? $kurirName : 'Pengiriman Standar';
if ($orderCount > 1) {
    $kurirDisplay .= ' × ' . $orderCount . ' Toko';
}
$shippingDisplay = $kurirDisplay . ' (' . formatHargaKonfirmasi($totalOngkirPaid) . ')';

// Ambil produk yang baru dibeli untuk dikecualikan dari rekomendasi
$stmtPurchased = $db->prepare("
    SELECT DISTINCT id_produk
    FROM detail_pesanan
    WHERE id_pesanan IN ($orderPlaceholders)
");
$stmtPurchased->execute($orderIds);
$purchasedProductIds = array_values(array_filter(array_map('intval', $stmtPurchased->fetchAll(PDO::FETCH_COLUMN)), static fn($v) => $v > 0));

// Ambil maksimal 4 produk rekomendasi nyata dari database (tersedia, stok > 0, bukan milik sendiri / BR-01)
$recommendedProducts = [];
try {
    $excludeSql = '';
    $recParams  = [$userId];
    if (!empty($purchasedProductIds)) {
        $exPlaceholders = implode(',', array_fill(0, count($purchasedProductIds), '?'));
        $excludeSql = " AND p.id NOT IN ($exPlaceholders)";
        $recParams  = array_merge($recParams, $purchasedProductIds);
    }

    $stmtRec = $db->prepare("
        SELECT p.id, p.nama_produk, p.foto, p.harga, p.kondisi, p.stok,
               p.bisa_nego, p.bisa_barter,
               k.nama_kategori,
               u.nama AS nama_penjual, u.alamat AS alamat_penjual, u.foto_profil AS foto_penjual, u.is_verified AS penjual_verified,
               (SELECT AVG(rating) FROM ulasan WHERE id_produk = p.id) AS avg_rating,
               (SELECT COUNT(*) FROM ulasan WHERE id_produk = p.id) AS total_reviews
        FROM produk p
        JOIN kategori k ON k.id = p.id_kategori
        JOIN pengguna u ON u.id = p.id_penjual
        WHERE p.status_produk = 'tersedia'
          AND p.stok > 0
          AND p.id_penjual != ?
          $excludeSql
        ORDER BY p.created_at DESC, p.id DESC
        LIMIT 4
    ");
    $stmtRec->execute($recParams);
    $recommendedProducts = $stmtRec->fetchAll();
} catch (PDOException $e) {
    $recommendedProducts = [];
}

$orderSummaryData = [
    'orderCodes' => implode(', ', $orderCodes),
    'orderCount' => $orderCount,
    'payName'    => $paymentDisplay,
    'shipLabel'  => $shippingDisplay,
    'grandTotal' => $totalGrandPaid,
    'noteText'   => $catatanPenjual,
    'hasReco'    => !empty($recommendedProducts),
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Konfirmasi Pesanan | Loot-E</title>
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
        button:not(:disabled) {
            cursor: pointer;
        }

        button:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        /* Pola hover kartu produk Loot-E (seragam dengan detail_produk.php) */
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

        @keyframes cardStateIn {
            from {
                opacity: 0;
                transform: translateY(8px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .card-state-enter {
            animation: cardStateIn 240ms ease-out forwards;
        }

        @keyframes successCirclePop {
            0% {
                transform: scale(0.5);
                opacity: 0;
            }
            70% {
                transform: scale(1.08);
                opacity: 1;
            }
            100% {
                transform: scale(1);
                opacity: 1;
            }
        }

        @keyframes successCheckDraw {
            0% {
                stroke-dashoffset: 52;
            }
            100% {
                stroke-dashoffset: 0;
            }
        }

        @keyframes successRingBurst {
            0% {
                transform: scale(0.65);
                opacity: 0.85;
            }
            100% {
                transform: scale(1.38);
                opacity: 0;
            }
        }

        @keyframes successSparkPop {
            0% {
                opacity: 0;
                stroke-dashoffset: 10;
            }
            40% {
                opacity: 1;
                stroke-dashoffset: 0;
            }
            100% {
                opacity: 0;
                stroke-dashoffset: -10;
            }
        }

        .success-badge-btn {
            transition: transform 180ms cubic-bezier(0.34, 1.56, 0.64, 1);
        }

        .success-badge-btn:hover {
            transform: scale(1.06);
        }

        .success-badge-btn:active {
            transform: scale(0.95);
        }

        .success-badge-btn.is-animated .success-circle-pop {
            transform-origin: 48px 48px;
            animation: successCirclePop 420ms cubic-bezier(0.34, 1.56, 0.64, 1) forwards;
        }

        .success-badge-btn.is-animated .success-check-draw {
            stroke-dasharray: 52;
            stroke-dashoffset: 52;
            animation: successCheckDraw 360ms ease-out 180ms forwards;
        }

        .success-badge-btn.is-animated .success-ring-burst {
            animation: successRingBurst 700ms ease-out forwards;
        }

        .success-badge-btn.is-animated .success-spark {
            stroke-dasharray: 10;
            stroke-dashoffset: 10;
            animation: successSparkPop 620ms ease-out 140ms forwards;
        }

        @keyframes slideUpFromBottom {
            0% {
                opacity: 0;
                transform: translateY(36px);
            }
            100% {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .reco-slide-up {
            animation: slideUpFromBottom 520ms cubic-bezier(0.22, 1, 0.36, 1) forwards;
        }

        .reco-slide-up .reco-card-item {
            opacity: 0;
            animation: slideUpFromBottom 440ms cubic-bezier(0.22, 1, 0.36, 1) forwards;
        }

        .reco-slide-up .reco-card-item:nth-child(1) { animation-delay: 80ms; }
        .reco-slide-up .reco-card-item:nth-child(2) { animation-delay: 150ms; }
        .reco-slide-up .reco-card-item:nth-child(3) { animation-delay: 220ms; }
        .reco-slide-up .reco-card-item:nth-child(4) { animation-delay: 290ms; }

        @keyframes stepBadgePop {
            0% { transform: scale(0.8); }
            60% { transform: scale(1.15); }
            100% { transform: scale(1); }
        }

        .stepper-badge-pop {
            animation: stepBadgePop 320ms cubic-bezier(0.34, 1.56, 0.64, 1);
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
                animation-delay: 0ms !important;
            }

            .success-badge-btn.is-animated .success-check-draw {
                stroke-dashoffset: 0;
            }

            .reco-slide-up,
            .reco-slide-up .reco-card-item {
                opacity: 1;
                transform: none;
            }
        }
    </style>
</head>

<body class="bg-[#F4F5F7] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-6 sm:py-8 min-h-[calc(100vh-76px)] flex flex-col">

        <!-- Header Halaman & Stepper Dinamis (Kelanjutan dari checkout.php) -->
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
            <div>
                <h1 id="confirm-page-title" class="text-xl sm:text-2xl font-extrabold text-[#272727] tracking-tight">
                    Konfirmasi Pesanan
                </h1>
                <p id="confirm-page-subtitle" class="text-xs sm:text-sm text-gray-600 mt-1">
                    Mohon tunggu, sistem sedang memverifikasi pembayaran pesananmu.
                </p>
            </div>

            <nav aria-label="Tahap checkout"
                class="bg-white border border-gray-200/80 px-4 py-2.5 shadow-2xs inline-flex items-center gap-2 sm:gap-3 flex-wrap self-start md:self-auto">
                <!-- Tahap 1: Keranjang (Selesai) -->
                <a href="cart.php" class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#272727] hover:underline">
                    <span class="w-5 h-5 rounded-full bg-[#272727] text-white inline-flex items-center justify-center shrink-0">
                        <i class="ph-bold ph-check text-[10px]" aria-hidden="true"></i>
                    </span>
                    <span>Keranjang</span>
                </a>

                <!-- Garis Progres 1 (Penuh) -->
                <span class="w-5 sm:w-8 h-[2px] bg-[#272727] rounded-full" aria-hidden="true"></span>

                <!-- Tahap 2: Checkout (Aktif saat loading, menjadi selesai saat 100%) -->
                <span id="stepper-step-2" class="inline-flex items-center gap-1.5 text-xs font-bold text-[#272727]" aria-current="step">
                    <span id="stepper-step-2-badge" class="w-5 h-5 rounded-full bg-brand-yellow text-[#272727] inline-flex items-center justify-center text-[11px] font-extrabold shrink-0 transition-colors duration-200">
                        2
                    </span>
                    <span>Checkout</span>
                </span>

                <!-- Garis Progres 2 (Dinamis: mengisi 0% -> 100% menuju Pesanan Selesai) -->
                <span class="w-8 sm:w-12 h-[2px] bg-gray-200 rounded-full relative overflow-hidden" aria-hidden="true">
                    <span id="stepper-line-2-fill" class="block h-full bg-[#272727] rounded-full" style="width: 0%;"></span>
                </span>

                <!-- Tahap 3: Pesanan Selesai (Menyala otomatis saat pembayaran 100% berhasil) -->
                <span id="stepper-step-3" class="inline-flex items-center gap-1.5 text-xs font-medium text-gray-500 transition-colors duration-200">
                    <span id="stepper-step-3-badge" class="w-5 h-5 rounded-full bg-gray-200 text-gray-600 inline-flex items-center justify-center text-[11px] font-bold shrink-0 transition-colors duration-200">
                        3
                    </span>
                    <span>Pesanan Selesai</span>
                </span>
            </nav>
        </div>

        <!-- Card Section Utama: Progres Pembayaran -> Pembayaran Berhasil -->
        <section id="order-status-section" aria-label="Status Pembayaran Pesanan" class="max-w-xl w-full mx-auto my-auto py-6 sm:py-10">
            <div class="bg-white border border-gray-200/80 shadow-2xs overflow-hidden">

                <!-- State 1: Animated Loading Circular Progress Bar -->
                <div id="order-state-loading" role="status" aria-live="polite">
                    <div class="h-1 bg-brand-yellow" aria-hidden="true"></div>
                    <div class="px-6 py-10 sm:py-12 text-center">
                        <div class="relative w-28 h-28 mx-auto flex items-center justify-center">
                            <svg width="112" height="112" viewBox="0 0 112 112" class="w-28 h-28" aria-hidden="true">
                                <circle cx="56" cy="56" r="46" stroke="#E5E7EB" stroke-width="7" fill="none" />
                                <circle id="loading-progress-ring"
                                    cx="56"
                                    cy="56"
                                    r="46"
                                    stroke="#FFC914"
                                    stroke-width="7"
                                    stroke-linecap="round"
                                    fill="none"
                                    transform="rotate(-90 56 56)"
                                    stroke-dasharray="289.03"
                                    stroke-dashoffset="289.03" />
                            </svg>
                            <span id="loading-progress-pct" class="absolute text-lg font-extrabold text-[#272727] tabular-nums">
                                0%
                            </span>
                        </div>

                        <h2 class="text-base sm:text-lg font-extrabold text-[#272727] mt-5">
                            Pembayaran di Proses
                        </h2>
                        <p id="loading-status-sub" class="text-xs sm:text-[13px] text-gray-600 mt-1.5 min-h-[20px]">
                            Memverifikasi pembayaran via <?= htmlspecialchars($orderSummaryData['payName'], ENT_QUOTES, 'UTF-8') ?>...
                        </p>

                        <div class="mt-5 inline-flex flex-wrap items-center justify-center gap-2 bg-[#F9FAFB] border border-gray-200/80 px-4 py-2 text-xs text-gray-700">
                            <i class="ph ph-shield-check text-sm text-[#272727] shrink-0" aria-hidden="true"></i>
                            <span class="font-semibold text-[#272727]">
                                <?= htmlspecialchars($orderSummaryData['payName'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="text-gray-300" aria-hidden="true">|</span>
                            <span class="font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatHargaKonfirmasi((int)$orderSummaryData['grandTotal']), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- State 2: Pembayaran Berhasil -->
                <div id="order-state-success" class="hidden" role="status" aria-live="polite">
                    <div class="h-1 bg-emerald-600" aria-hidden="true"></div>
                    <div class="grid grid-cols-1 md:grid-cols-12">
                        <!-- Kiri: Logo Centang Hijau Interaktif & Status -->
                        <div class="md:col-span-5 bg-[#F9FAFB]/80 md:border-r border-b md:border-b-0 border-gray-100 px-6 py-6 sm:py-7 flex flex-col items-center justify-center text-center">
                            <button type="button"
                                id="btn-success-icon"
                                aria-label="Pembayaran berhasil, klik untuk memutar ulang animasi"
                                title="Klik untuk memutar ulang animasi"
                                class="success-badge-btn relative w-20 h-20 flex items-center justify-center rounded-full">
                                <span class="success-ring-burst absolute inset-1.5 rounded-full bg-emerald-100 pointer-events-none" aria-hidden="true"></span>
                                <svg width="80" height="80" viewBox="0 0 96 96" class="w-20 h-20 overflow-visible" aria-hidden="true">
                                    <line x1="48" y1="6" x2="48" y2="14" stroke="#16A34A" stroke-width="2.5" stroke-linecap="round" class="success-spark" />
                                    <line x1="84" y1="27" x2="77" y2="31" stroke="#FFC914" stroke-width="2.5" stroke-linecap="round" class="success-spark" />
                                    <line x1="84" y1="69" x2="77" y2="65" stroke="#16A34A" stroke-width="2.5" stroke-linecap="round" class="success-spark" />
                                    <line x1="48" y1="90" x2="48" y2="82" stroke="#FFC914" stroke-width="2.5" stroke-linecap="round" class="success-spark" />
                                    <line x1="12" y1="69" x2="19" y2="65" stroke="#16A34A" stroke-width="2.5" stroke-linecap="round" class="success-spark" />
                                    <line x1="12" y1="27" x2="19" y2="31" stroke="#FFC914" stroke-width="2.5" stroke-linecap="round" class="success-spark" />

                                    <circle cx="48" cy="48" r="30" fill="#16A34A" class="success-circle-pop" />
                                    <path d="M35 48.5 L44 57.5 L62 39.5"
                                        stroke="#FFFFFF"
                                        stroke-width="4.5"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        fill="none"
                                        class="success-check-draw" />
                                </svg>
                            </button>

                            <h2 class="text-lg font-extrabold text-[#272727] mt-3">
                                Pembayaran Berhasil
                            </h2>
                            <p class="text-xs text-gray-600 mt-1 max-w-xs leading-relaxed">
                                Pesananmu telah dikonfirmasi dan dana diamankan melalui Rekber Loot-E Protection.
                            </p>
                        </div>

                        <!-- Kanan: Ringkasan Transaksi & 2 Tombol Aksi -->
                        <div class="md:col-span-7 px-6 py-6 sm:py-7 flex flex-col justify-between gap-4">
                            <dl class="bg-[#F9FAFB] border border-gray-200/80 p-3.5 text-left text-xs space-y-2">
                                <div class="flex justify-between gap-3">
                                    <dt class="text-gray-600"><?= $orderCount > 1 ? 'Kode Pesanan (' . $orderCount . ' Toko)' : 'Kode Pesanan' ?></dt>
                                    <dd class="font-bold text-[#272727] text-right tabular-nums">
                                        <?= htmlspecialchars($orderSummaryData['orderCodes'], ENT_QUOTES, 'UTF-8') ?>
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-3">
                                    <dt class="text-gray-600">Metode Pembayaran</dt>
                                    <dd class="font-bold text-[#272727] text-right">
                                        <?= htmlspecialchars($orderSummaryData['payName'], ENT_QUOTES, 'UTF-8') ?>
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-3">
                                    <dt class="text-gray-600">Kurir Pengiriman</dt>
                                    <dd class="font-bold text-[#272727] text-right">
                                        <?= htmlspecialchars($orderSummaryData['shipLabel'], ENT_QUOTES, 'UTF-8') ?>
                                    </dd>
                                </div>
                                <div class="flex justify-between gap-3">
                                    <dt class="text-gray-600">Total Dibayar</dt>
                                    <dd class="font-extrabold text-emerald-700 text-right tabular-nums">
                                        <?= htmlspecialchars(formatHargaKonfirmasi((int)$orderSummaryData['grandTotal']), ENT_QUOTES, 'UTF-8') ?>
                                    </dd>
                                </div>
                                <?php if ($orderSummaryData['noteText'] !== ''): ?>
                                    <div class="pt-2 border-t border-gray-200/80">
                                        <dt class="text-gray-600 mb-1">Catatan untuk Penjual</dt>
                                        <dd class="text-gray-800 break-words">
                                            <?= htmlspecialchars($orderSummaryData['noteText'], ENT_QUOTES, 'UTF-8') ?>
                                        </dd>
                                    </div>
                                <?php endif; ?>
                            </dl>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                <a href="index.php"
                                    class="min-h-[44px] bg-[#272727] hover:bg-black text-white font-bold text-xs sm:text-[13px] py-3 px-4 transition inline-flex items-center justify-center gap-2">
                                    <i class="ph-bold ph-house text-sm" aria-hidden="true"></i>
                                    <span>Kembali ke Beranda</span>
                                </a>
                                <a href="pesanan.php"
                                    class="min-h-[44px] bg-brand-yellow hover:bg-yellow-400 active:bg-yellow-500 text-[#272727] font-bold text-xs sm:text-[13px] py-3 px-4 transition shadow-2xs inline-flex items-center justify-center gap-2">
                                    <i class="ph-bold ph-receipt text-sm" aria-hidden="true"></i>
                                    <span>Lihat Detail Pesanan</span>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <?php if (!empty($recommendedProducts)): ?>
            <!-- Section Rekomendasi Produk Lainnya (Highlighted Panel, Muncul Slide dari Bawah setelah Pembayaran Berhasil) -->
            <section id="recommended-products-section"
                aria-labelledby="heading-rekomendasi"
                class="hidden mt-6 sm:mt-8">
                <div class="bg-white border border-gray-200/90 shadow-sm overflow-hidden">
                    <div class="h-1.5 bg-brand-yellow" aria-hidden="true"></div>

                    <!-- Header Highlight Rekomendasi -->
                    <div class="bg-[#FFFDF5] border-b border-amber-200/80 px-5 sm:px-6 py-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div>
                            <span class="inline-block bg-[#272727] text-brand-yellow text-[10px] font-extrabold uppercase tracking-wider px-2.5 py-0.5 rounded-[2px] mb-1.5">
                                Rekomendasi Untukmu
                            </span>
                            <h2 id="heading-rekomendasi" class="text-base sm:text-lg font-extrabold text-[#272727] tracking-tight">
                                Produk Lainnya untuk Setup-mu
                            </h2>
                            <p class="text-xs text-gray-600 mt-0.5">
                                Temukan komponen PC dan perangkat elektronik pilihan lainnya sambil menunggu pesanan diproses.
                            </p>
                        </div>

                        <a href="search.php"
                            class="inline-flex items-center justify-center gap-1.5 bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 py-2.5 min-h-[44px] transition shrink-0 self-start sm:self-auto">
                            <span>Lihat Semua Produk</span>
                            <i class="ph-bold ph-arrow-right text-xs" aria-hidden="true"></i>
                        </a>
                    </div>

                    <!-- Grid Kartu Produk -->
                    <div class="p-5 sm:p-6 bg-white">
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            <?php foreach ($recommendedProducts as $item):
                                $cardExtraClass = 'reco-card-item';
                                require 'components/product_card.php';
                            endforeach; ?>
                        </div>
                    </div>
                </div>
            </section>
        <?php endif; ?>
    </main>

    <!-- Footer Utama -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const pageTitle           = document.getElementById('confirm-page-title');
            const pageSubtitle        = document.getElementById('confirm-page-subtitle');
            const stepperStep2        = document.getElementById('stepper-step-2');
            const stepperStep2Badge   = document.getElementById('stepper-step-2-badge');
            const stepperLine2Fill    = document.getElementById('stepper-line-2-fill');
            const stepperStep3        = document.getElementById('stepper-step-3');
            const stepperStep3Badge   = document.getElementById('stepper-step-3-badge');

            const orderStatusSection  = document.getElementById('order-status-section');
            const stateLoading        = document.getElementById('order-state-loading');
            const stateSuccess        = document.getElementById('order-state-success');
            const loadingProgressRing = document.getElementById('loading-progress-ring');
            const loadingProgressPct  = document.getElementById('loading-progress-pct');
            const loadingStatusSub    = document.getElementById('loading-status-sub');
            const btnSuccessIcon      = document.getElementById('btn-success-icon');
            const recommendedSection  = document.getElementById('recommended-products-section');

            const reducedMotion     = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            const ringCircumference = 2 * Math.PI * 46;

            function setProgress(percent) {
                const clamped = Math.max(0, Math.min(100, percent));

                if (loadingProgressRing) {
                    const offset = ringCircumference * (1 - clamped / 100);
                    loadingProgressRing.style.strokeDasharray = ringCircumference.toFixed(2);
                    loadingProgressRing.style.strokeDashoffset = offset.toFixed(2);
                }
                if (loadingProgressPct) {
                    loadingProgressPct.textContent = Math.round(clamped) + '%';
                }
                if (stepperLine2Fill) {
                    stepperLine2Fill.style.width = clamped.toFixed(1) + '%';
                }
            }

            function triggerSuccessCheckAnimation() {
                if (!btnSuccessIcon) return;
                btnSuccessIcon.classList.remove('is-animated');
                void btnSuccessIcon.offsetWidth;
                btnSuccessIcon.classList.add('is-animated');
            }

            function advanceStepperToComplete() {
                if (stepperLine2Fill) {
                    stepperLine2Fill.style.width = '100%';
                }
                if (stepperStep2) {
                    stepperStep2.removeAttribute('aria-current');
                    stepperStep2.classList.remove('font-bold');
                    stepperStep2.classList.add('font-semibold');
                }
                if (stepperStep2Badge) {
                    stepperStep2Badge.className = 'w-5 h-5 rounded-full bg-[#272727] text-white inline-flex items-center justify-center shrink-0 transition-colors duration-200';
                    stepperStep2Badge.innerHTML = '<i class="ph-bold ph-check text-[10px]" aria-hidden="true"></i>';
                }
                if (stepperStep3) {
                    stepperStep3.classList.remove('font-medium', 'text-gray-500');
                    stepperStep3.classList.add('font-bold', 'text-[#272727]');
                    stepperStep3.setAttribute('aria-current', 'step');
                }
                if (stepperStep3Badge) {
                    stepperStep3Badge.className = 'w-5 h-5 rounded-full bg-brand-yellow text-[#272727] inline-flex items-center justify-center shrink-0 stepper-badge-pop';
                    stepperStep3Badge.innerHTML = '<i class="ph-bold ph-check text-[10px]" aria-hidden="true"></i>';
                }
            }

            function revealRecommendedProducts() {
                if (!recommendedSection) return;
                recommendedSection.classList.remove('hidden');
                recommendedSection.classList.remove('reco-slide-up');
                void recommendedSection.offsetWidth;
                recommendedSection.classList.add('reco-slide-up');
            }

            function showSuccessState() {
                if (pageTitle) {
                    pageTitle.textContent = 'Pesanan Selesai';
                }
                if (pageSubtitle) {
                    pageSubtitle.textContent = 'Pembayaran berhasil dikonfirmasi. Pesananmu siap diproses penjual.';
                }
                if (orderStatusSection) {
                    orderStatusSection.classList.remove('max-w-xl', 'my-auto', 'py-6', 'sm:py-10');
                    orderStatusSection.classList.add('max-w-4xl');
                }
                if (stateLoading) {
                    stateLoading.classList.add('hidden');
                }
                if (stateSuccess) {
                    stateSuccess.classList.remove('hidden');
                    stateSuccess.classList.add('card-state-enter');
                }

                advanceStepperToComplete();
                triggerSuccessCheckAnimation();

                setTimeout(revealRecommendedProducts, reducedMotion ? 0 : 180);
            }

            function startPaymentProcessing() {
                setProgress(0);

                const duration = reducedMotion ? 850 : 2400;
                const startTime = performance.now();
                let midStatusUpdated = false;

                function frame(now) {
                    const elapsed = now - startTime;
                    const ratio = Math.min(1, elapsed / duration);
                    const eased = 1 - Math.pow(1 - ratio, 2.2);
                    const pct = eased * 100;

                    setProgress(pct);

                    if (!midStatusUpdated && pct >= 55) {
                        midStatusUpdated = true;
                        if (loadingStatusSub) {
                            loadingStatusSub.textContent = 'Mengamankan dana di Rekber Loot-E...';
                        }
                    }

                    if (ratio < 1) {
                        requestAnimationFrame(frame);
                    } else {
                        setProgress(100);
                        setTimeout(showSuccessState, reducedMotion ? 60 : 240);
                    }
                }

                requestAnimationFrame(frame);
            }

            if (btnSuccessIcon) {
                btnSuccessIcon.addEventListener('click', triggerSuccessCheckAnimation);
            }

            startPaymentProcessing();
        })();
    </script>
</body>

</html>
