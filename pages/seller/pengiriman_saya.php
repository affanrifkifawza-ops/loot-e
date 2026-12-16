<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";
require_once "config/helpers.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=pengiriman_saya.php");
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

$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

// Guard BR-04: hanya seller terverifikasi yang dapat mengelola pengiriman toko.
if ((int)$userRow['is_verified'] !== 1) {
    $_SESSION['verifikasi_flash'] = [
        'type'    => 'error',
        'message' => 'Selesaikan verifikasi akun terlebih dahulu untuk mengakses Pengiriman Saya.',
    ];
    header("Location: verifikasi_akun.php");
    exit;
}

$currentUser = getCurrentUser();
$navActivePage      = 'pengiriman_saya';
$accountActiveMenu  = 'toko_pengiriman';
$accountSidebarUser = [
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'is_verified' => 1,
];

$filterTabs = [
    ['key' => 'semua',            'label' => 'Semua'],
    ['key' => 'perlu_diproses',   'label' => 'Perlu Diproses'],
    ['key' => 'dalam_pengiriman', 'label' => 'Dalam Pengiriman'],
    ['key' => 'pengembalian',     'label' => 'Pengembalian'],
    ['key' => 'selesai',          'label' => 'Selesai'],
    ['key' => 'dibatalkan',       'label' => 'Dibatalkan'],
    ['key' => 'menunggu_kurir',   'label' => 'Menunggu Kurir'],
];

$validTabs  = array_column($filterTabs, 'key');
$initialTab = in_array($_GET['tab'] ?? '', $validTabs, true) ? (string)$_GET['tab'] : 'semua';

function formatRupiahRingkas(int $angka): string
{
    return 'Rp' . number_format($angka, 0, ',', '.');
}

function formatTanggalWaktuId(?string $datetime): string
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
    return date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('M', $ts)) . ' ' . date('Y, H:i', $ts);
}

function ekstrakKotaPembeli(?string $alamatKirim, ?string $alamatUser): string
{
    $raw = trim((string)$alamatKirim);
    if ($raw === '') {
        $raw = trim((string)$alamatUser);
    }
    if ($raw === '') {
        return 'Alamat pembeli';
    }

    $decoded = json_decode($raw, true);
    if (is_array($decoded) && json_last_error() === JSON_ERROR_NONE) {
        $kota = trim((string)($decoded['kota'] ?? $decoded['kabupaten'] ?? ''));
        $prov = trim((string)($decoded['provinsi'] ?? ''));
        if ($kota !== '' && $prov !== '') {
            return $kota . ', ' . $prov;
        }
        if ($kota !== '') {
            return $kota;
        }
        $alamatText = trim((string)($decoded['alamat_lengkap'] ?? $decoded['alamat'] ?? ''));
        if ($alamatText !== '') {
            $raw = $alamatText;
        }
    }

    $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $v): bool => $v !== ''));
    if (count($parts) >= 2) {
        return $parts[count($parts) - 2] . ', ' . $parts[count($parts) - 1];
    }
    return mb_substr($raw, 0, 48);
}

function estimasiKurirRingkas(?string $kurir): string
{
    $k = strtolower(trim((string)$kurir));
    if (str_contains($k, 'instant') || str_contains($k, 'same day') || str_contains($k, 'sameday')) {
        return 'Hari ini';
    }
    if (str_contains($k, 'yes') || str_contains($k, 'next') || str_contains($k, 'best') || str_contains($k, 'kilat')) {
        return '1 - 2 hari';
    }
    if (str_contains($k, 'cargo') || str_contains($k, 'kargo') || str_contains($k, 'jtr')) {
        return '3 - 6 hari';
    }
    return '2 - 3 hari';
}

$statusMetaMap = [
    'perlu_diproses' => [
        'label'     => 'Perlu Diproses',
        'icon'      => 'ph ph-clock',
        'textClass' => 'text-[#B45309]',
    ],
    'dalam_pengiriman' => [
        'label'     => 'Dalam Pengiriman',
        'icon'      => 'ph ph-truck',
        'textClass' => 'text-[#0369A1]',
    ],
    'selesai' => [
        'label'     => 'Selesai',
        'icon'      => 'ph-bold ph-check',
        'textClass' => 'text-[#16A34A]',
    ],
    'dibatalkan' => [
        'label'     => 'Dibatalkan',
        'icon'      => 'ph ph-x-circle',
        'textClass' => 'text-[#DC2626]',
    ],
    'menunggu_kurir' => [
        'label'     => 'Menunggu Kurir',
        'icon'      => 'ph ph-hourglass',
        'textClass' => 'text-[#7E22CE]',
    ],
    'pengembalian' => [
        'label'     => 'Pengembalian',
        'icon'      => 'ph ph-clock-counter-clockwise',
        'textClass' => 'text-[#B45309]',
    ],
];

$shipmentList = [];
$loadError    = false;

try {
    ensureBarterSchemaColumns($db);

    $stmtShipments = $db->prepare("
        SELECT
            ps.id,
            ps.id_barter,
            ps.tipe_transaksi,
            ps.kurir,
            ps.biaya_pengiriman,
            ps.biaya_layanan,
            ps.biaya_proteksi,
            ps.total_harga,
            ps.alamat_kirim,
            ps.nomor_resi,
            ps.status_pesanan,
            ps.created_at,
            pb.nama AS pembeli_nama,
            pb.alamat AS pembeli_alamat
        FROM pesanan ps
        INNER JOIN pengguna pb ON pb.id = ps.id_pembeli
        WHERE ps.status_pesanan <> 'menunggu_pembayaran'
          AND EXISTS (
              SELECT 1
              FROM detail_pesanan dp2
              INNER JOIN produk p2 ON p2.id = dp2.id_produk
              WHERE dp2.id_pesanan = ps.id
                AND p2.id_penjual = ?
          )
        ORDER BY ps.created_at DESC, ps.id DESC
    ");
    $stmtShipments->execute([$userId]);
    $rows = $stmtShipments->fetchAll();

    $itemsByOrder  = [];
    $returnByOrder = [];
    if (!empty($rows)) {
        $shipmentOrderIds = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $inPlaceholders   = implode(',', array_fill(0, count($shipmentOrderIds), '?'));

        // Ambil seluruh item detail_pesanan milik seller ini per pesanan (mendukung bundle multi-item & barter M-to-N)
        $stmtItems = $db->prepare("
            SELECT
                dp.id_pesanan,
                dp.id_produk,
                dp.kuantitas,
                dp.harga_satuan,
                p.nama_produk,
                COALESCE(NULLIF(p.foto, ''), (
                    SELECT pf.path_foto
                    FROM produk_foto pf
                    WHERE pf.id_produk = p.id
                    ORDER BY pf.urutan ASC, pf.id ASC
                    LIMIT 1
                )) AS foto,
                p.kondisi,
                COALESCE(k.nama_kategori, 'Elektronik') AS nama_kategori
            FROM detail_pesanan dp
            INNER JOIN produk p ON p.id = dp.id_produk
            LEFT JOIN kategori k ON k.id = p.id_kategori
            WHERE dp.id_pesanan IN ($inPlaceholders)
              AND p.id_penjual = ?
            ORDER BY dp.id ASC
        ");
        $stmtItems->execute(array_merge($shipmentOrderIds, [$userId]));
        foreach ($stmtItems->fetchAll() as $itRow) {
            $itemsByOrder[(int)$itRow['id_pesanan']][] = [
                'id_produk' => (int)$itRow['id_produk'],
                'nama'      => (string)$itRow['nama_produk'],
                'kategori'  => (string)$itRow['nama_kategori'],
                'kondisi'   => (string)($itRow['kondisi'] ?? 'Bekas'),
                'qty'       => max(1, (int)$itRow['kuantitas']),
                'harga'     => (int)$itRow['harga_satuan'],
                'foto'      => !empty($itRow['foto']) ? (string)$itRow['foto'] : null,
            ];
        }

        try {
            $stmtRetMap = $db->prepare("
                SELECT id, id_pesanan, status, created_at
                FROM pengembalian
                WHERE id_pesanan IN ($inPlaceholders)
            ");
            $stmtRetMap->execute($shipmentOrderIds);
            foreach ($stmtRetMap->fetchAll() as $retRow) {
                $returnByOrder[(int)$retRow['id_pesanan']] = [
                    'id'         => (int)$retRow['id'],
                    'status'     => (string)$retRow['status'],
                    'created_at' => (string)$retRow['created_at'],
                ];
            }
        } catch (Throwable $e) {
            $returnByOrder = [];
        }
    }

    foreach ($rows as $row) {
        $orderId    = (int)$row['id'];
        $orderItems = $itemsByOrder[$orderId] ?? [];
        if (empty($orderItems)) {
            continue;
        }
        $dbStatus      = (string)$row['status_pesanan'];
        $tipeTransaksi = (string)($row['tipe_transaksi'] ?? 'beli_langsung');
        $isBarterOrder = ($tipeTransaksi === 'hasil_barter');
        $barterCashDue = $isBarterOrder
            ? max(0, (int)$row['total_harga'] - (int)$row['biaya_pengiriman'] - (int)$row['biaya_layanan'] - (int)$row['biaya_proteksi'])
            : 0;
        $totalUnits    = array_sum(array_column($orderItems, 'qty'));

        $prefix = match ($tipeTransaksi) {
            'hasil_nego'   => '#NGS-',
            'hasil_barter' => '#BTR-',
            default        => '#ORD-',
        };
        $kodePesanan = $prefix . str_pad((string)$orderId, 6, '0', STR_PAD_LEFT);

        $createdTs  = strtotime((string)$row['created_at']) ?: time();
        $deadlineTs = $createdTs + (2 * 86400);

        $barterIdOrder = isset($row['id_barter']) && $row['id_barter'] !== null ? (int)$row['id_barter'] : null;
        $barterLock    = ($dbStatus === 'dibayar' && $barterIdOrder !== null && $barterIdOrder > 0)
            ? apakahPengirimanBarterTerkunci($db, $barterIdOrder)
            : ['locked' => false];
        $isBarterLocked = !empty($barterLock['locked']);

        $statusKey     = 'perlu_diproses';
        $statusLabel   = '';
        $statusIcon    = '';
        $statusClass   = '';
        $subPrefix     = '';
        $subStrong     = '';
        $subSuffix     = '';
        $subAccent     = '';
        $ctaLabel      = 'Lihat Detail';
        $ctaHref       = 'detail_pesanan.php?id=' . $orderId . '&role=seller';

        $retInfo = $returnByOrder[$orderId] ?? null;
        if ($retInfo !== null) {
            $statusKey = 'pengembalian';
            $retSt     = (string)$retInfo['status'];
            if ($retSt === 'disetujui') {
                $statusLabel = 'Return Disetujui';
                $statusIcon  = 'ph-bold ph-check-circle';
                $statusClass = 'text-[#0369A1]';
                $subStrong   = 'Pengembalian telah disetujui';
                $subAccent   = 'text-[#0369A1]';
                $ctaLabel    = 'Lihat Return';
                $ctaHref     = 'kelola_return.php?tab=disetujui';
            } elseif ($retSt === 'ditolak') {
                $statusLabel = 'Return Ditolak';
                $statusIcon  = 'ph ph-x-circle';
                $statusClass = 'text-[#DC2626]';
                $subStrong   = 'Pengajuan pengembalian ditolak';
                $subAccent   = 'text-[#DC2626]';
                $ctaLabel    = 'Lihat Return';
                $ctaHref     = 'kelola_return.php?tab=ditolak';
            } elseif ($retSt === 'selesai') {
                $statusLabel = 'Return Selesai';
                $statusIcon  = 'ph ph-check-circle';
                $statusClass = 'text-[#16A34A]';
                $subStrong   = 'Pengembalian dana selesai diproses';
                $subAccent   = 'text-[#16A34A]';
                $ctaLabel    = 'Lihat Return';
                $ctaHref     = 'kelola_return.php?tab=selesai';
            } else {
                $statusLabel = 'Return Diajukan';
                $statusIcon  = 'ph ph-clock-counter-clockwise';
                $statusClass = 'text-[#B45309]';
                $subStrong   = 'Pembeli mengajukan pengembalian, perlu ditinjau';
                $subAccent   = 'text-[#B45309]';
                $ctaLabel    = 'Kelola Return';
                $ctaHref     = 'kelola_return.php?tab=menunggu_persetujuan';
            }
        } elseif ($isBarterLocked) {
            $statusKey   = 'perlu_diproses';
            $statusLabel = 'Menunggu Lawan Barter Checkout';
            $statusIcon  = 'ph ph-hourglass-medium';
            $statusClass = 'text-[#B45309]';
            $subPrefix   = 'Pengiriman dibuka otomatis setelah kedua pihak lunas Dual-Checkout.';
            $ctaLabel    = 'Lihat Detail';
            $ctaHref     = 'detail_pesanan.php?id=' . $orderId . '&role=seller';
        } elseif ($dbStatus === 'dibayar') {
            $statusKey = 'perlu_diproses';
            $subPrefix = 'Kirim sebelum ';
            $subStrong = formatTanggalWaktuId(date('Y-m-d H:i:s', $deadlineTs));
            $subAccent = 'text-[#C2410C]';
            $ctaLabel  = 'Lacak Pengiriman';
            $ctaHref   = 'lacak_pesanan.php?id=' . $orderId . '&role=seller';
        } elseif ($dbStatus === 'dikirim') {
            $statusKey = 'dalam_pengiriman';
            $subPrefix = 'Terakhir diperbarui: ' . formatTanggalWaktuId((string)$row['created_at']);
            $ctaLabel  = 'Lacak Pengiriman';
            $ctaHref   = 'lacak_pesanan.php?id=' . $orderId . '&role=seller';
        } elseif ($dbStatus === 'selesai') {
            $statusKey = 'selesai';
            $subPrefix = 'Pesanan selesai: ' . formatTanggalWaktuId((string)$row['created_at']);
        } elseif ($dbStatus === 'dibatalkan') {
            $statusKey = 'dibatalkan';
            $subStrong = 'Pesanan dibatalkan';
            $subAccent = 'text-[#DC2626]';
        }

        $kurirNama = trim((string)($row['kurir'] ?? ''));
        if ($kurirNama === '') {
            $kurirNama = 'Kurir Reguler';
        }

        $shipmentList[] = [
            'id'              => $orderId,
            'kode_pesanan'    => $kodePesanan,
            'tipe_transaksi'  => $tipeTransaksi,
            'is_barter'       => $isBarterOrder,
            'barter_cash_due' => $barterCashDue,
            'total_units'     => $totalUnits,
            'items'           => $orderItems,
            'pembeli_nama'    => (string)$row['pembeli_nama'],
            'pembeli_kota'    => ekstrakKotaPembeli($row['alamat_kirim'] ?? null, $row['pembeli_alamat'] ?? null),
            'kurir'           => $kurirNama,
            'resi'            => trim((string)($row['nomor_resi'] ?? '')),
            'estimasi'        => estimasiKurirRingkas($kurirNama),
            'status'          => $statusKey,
            'status_label'    => $statusLabel,
            'status_icon'     => $statusIcon,
            'status_class'    => $statusClass,
            'subtext_prefix'  => $subPrefix,
            'subtext_strong'  => $subStrong,
            'subtext_suffix'  => $subSuffix,
            'subtext_accent'  => $subAccent,
            'cta_label'       => $ctaLabel,
            'cta_href'        => $ctaHref,
        ];
    }
} catch (PDOException $e) {
    $shipmentList = [];
    $loadError    = true;
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Pengiriman Saya | Loot-E</title>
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
        textarea:focus-visible,
        select:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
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

    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-8 md:py-10">
        <div class="flex flex-col lg:flex-row items-start gap-6">

            <?php require_once 'components/account_sidebar.php'; ?>

            <section class="flex-1 w-full min-w-0" aria-labelledby="heading-pengiriman-saya">
                <header>
                    <h1 id="heading-pengiriman-saya" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Pengiriman Saya
                    </h1>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                        Kelola pengiriman barang hasil penjualan kamu di Loot-E
                    </p>
                </header>

                <div class="mt-5 flex flex-wrap items-center gap-2" role="tablist" aria-label="Filter status pengiriman">
                    <?php foreach ($filterTabs as $tab): ?>
                        <?php $isActiveTab = $tab['key'] === $initialTab; ?>
                        <button type="button"
                            role="tab"
                            data-shipment-tab="<?= htmlspecialchars($tab['key'], ENT_QUOTES, 'UTF-8') ?>"
                            aria-selected="<?= $isActiveTab ? 'true' : 'false' ?>"
                            class="shipment-tab min-h-[40px] sm:min-h-0 px-4 py-1.5 text-xs sm:text-[13px] rounded-[2px] border transition <?= $isActiveTab ? 'bg-brand-yellow text-[#272727] font-semibold border-brand-yellow' : 'bg-white text-[#272727] font-medium border-gray-200/90 hover:bg-gray-50' ?>">
                            <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <div class="mt-4 bg-[#EAEAEA] p-3.5 sm:p-5">
                    <?php if ($loadError): ?>
                        <div id="shipment-error-state" role="alert" class="bg-white px-6 py-12 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-12 h-12 mx-auto rounded-full bg-red-50 flex items-center justify-center text-[#DC2626]">
                                <i class="ph ph-warning-circle text-2xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3 text-sm font-bold text-[#272727]">Gagal memuat data pengiriman</h2>
                            <p class="mt-1 text-xs text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Terjadi kendala saat mengambil daftar pengiriman. Muat ulang halaman untuk mencoba lagi.
                            </p>
                        </div>
                    <?php elseif (!empty($shipmentList)): ?>
                        <div id="shipment-cards-list" class="space-y-3">
                            <?php foreach ($shipmentList as $item): ?>
                                <?php
                                $itemId        = (int)$item['id'];
                                $kodePesanan   = (string)$item['kode_pesanan'];
                                $orderItems    = $item['items'];
                                $itemCount     = count($orderItems);
                                $totalUnits    = (int)$item['total_units'];
                                $isBarterOrder = !empty($item['is_barter']);
                                $barterCashDue = (int)$item['barter_cash_due'];
                                $pembeliNama   = (string)$item['pembeli_nama'];
                                $pembeliKota   = (string)$item['pembeli_kota'];
                                $kurir         = (string)$item['kurir'];
                                $resi          = (string)$item['resi'];
                                $estimasi      = (string)$item['estimasi'];
                                $statusKey     = (string)$item['status'];
                                $statusMeta    = $statusMetaMap[$statusKey] ?? $statusMetaMap['perlu_diproses'];
                                if (!empty($item['status_label'])) {
                                    $statusMeta = [
                                        'label'     => (string)$item['status_label'],
                                        'icon'      => (string)$item['status_icon'],
                                        'textClass' => (string)$item['status_class'],
                                    ];
                                }
                                $ctaLabel  = (string)$item['cta_label'];
                                $ctaHref   = (string)$item['cta_href'];
                                $subPrefix = (string)$item['subtext_prefix'];
                                $subStrong = (string)$item['subtext_strong'];
                                $subSuffix = (string)$item['subtext_suffix'];
                                $subAccent = (string)$item['subtext_accent'];
                                ?>
                                <article data-shipment-card
                                    data-id="<?= $itemId ?>"
                                    data-status="<?= htmlspecialchars($statusKey, ENT_QUOTES, 'UTF-8') ?>"
                                    class="bg-white px-4 py-3.5 sm:px-5 sm:py-4 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">

                                    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-[minmax(0,1.65fr)_minmax(0,0.9fr)_minmax(0,1.05fr)_minmax(0,1.2fr)_116px] gap-y-3 gap-x-4 xl:gap-x-3.5 items-start">

                                        <!-- Daftar Produk dalam Pesanan / Bundle -->
                                        <div class="min-w-0 md:col-span-2 xl:col-span-1 space-y-2">
                                            <div class="flex flex-wrap items-center gap-1.5 text-[11px] text-[#6B7280] leading-tight">
                                                <span class="font-medium tabular-nums truncate"><?= htmlspecialchars($kodePesanan, ENT_QUOTES, 'UTF-8') ?></span>
                                                <button type="button"
                                                    data-copy="<?= htmlspecialchars($kodePesanan, ENT_QUOTES, 'UTF-8') ?>"
                                                    data-copy-label="Kode pesanan"
                                                    aria-label="Salin kode pesanan <?= htmlspecialchars($kodePesanan, ENT_QUOTES, 'UTF-8') ?>"
                                                    class="inline-flex items-center justify-center p-1 -m-1 text-[#71717A] hover:text-[#272727] rounded-[2px] transition shrink-0">
                                                    <i class="ph ph-copy text-[12px]" aria-hidden="true"></i>
                                                </button>
                                                <?php if ($itemCount > 1): ?>
                                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded-[2px] bg-[#272727] text-brand-yellow text-[10px] font-bold tabular-nums">
                                                        <?= $itemCount ?> Produk &bull; <?= $totalUnits ?> Unit
                                                    </span>
                                                <?php elseif ($isBarterOrder): ?>
                                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded-[2px] bg-[#FFF8E1] text-[#92400E] border border-amber-200 text-[10px] font-semibold">
                                                        Barter
                                                    </span>
                                                <?php endif; ?>
                                            </div>

                                            <div class="space-y-2 <?= $itemCount > 1 ? 'divide-y divide-gray-100' : '' ?>">
                                                <?php foreach ($orderItems as $itIdx => $prod): ?>
                                                    <?php
                                                    $prodId    = (int)$prod['id_produk'];
                                                    $prodNama  = (string)$prod['nama'];
                                                    $prodKat   = (string)$prod['kategori'];
                                                    $prodIcon  = kategoriIcon($prodKat);
                                                    $prodQty   = (int)$prod['qty'];
                                                    $prodHarga = (int)$prod['harga'];
                                                    $hasFoto   = !empty($prod['foto']) && is_string($prod['foto']) && file_exists($prod['foto']);
                                                    ?>
                                                    <div class="flex items-center gap-3 min-w-0 <?= $itIdx > 0 ? 'pt-2' : '' ?>">
                                                        <a href="detail_produk.php?id=<?= $prodId ?>"
                                                            aria-label="Lihat detail <?= htmlspecialchars($prodNama, ENT_QUOTES, 'UTF-8') ?>"
                                                            class="w-[58px] h-[48px] sm:w-[64px] sm:h-[52px] rounded-[4px] bg-[#F4F4F4] border border-[#E5E7EB] hover:border-gray-300 shrink-0 flex flex-col items-center justify-center overflow-hidden p-1 transition">
                                                            <?php if ($hasFoto): ?>
                                                                <img src="<?= htmlspecialchars((string)$prod['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                                    alt="<?= htmlspecialchars($prodNama, ENT_QUOTES, 'UTF-8') ?>"
                                                                    width="64" height="52"
                                                                    class="w-full h-full object-contain" />
                                                            <?php else: ?>
                                                                <i class="ph <?= htmlspecialchars($prodIcon, ENT_QUOTES, 'UTF-8') ?> text-[20px] text-[#52525B]" aria-hidden="true"></i>
                                                                <span class="text-[8px] font-semibold text-[#52525B] uppercase tracking-wide mt-0.5 truncate max-w-full">
                                                                    <?= htmlspecialchars($prodKat, ENT_QUOTES, 'UTF-8') ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </a>

                                                        <div class="min-w-0 flex-1">
                                                            <h2 class="text-[12.5px] sm:text-[13px] font-bold text-[#272727] leading-snug truncate"
                                                                title="<?= htmlspecialchars($prodNama, ENT_QUOTES, 'UTF-8') ?>">
                                                                <a href="detail_produk.php?id=<?= $prodId ?>" class="hover:underline">
                                                                    <?= htmlspecialchars($prodNama, ENT_QUOTES, 'UTF-8') ?>
                                                                </a>
                                                            </h2>
                                                            <p class="text-[11.5px] text-[#52525B] mt-0.5 tabular-nums">
                                                                <?php if ($isBarterOrder): ?>
                                                                    <?= $prodQty ?>x Barter<?= ($itIdx === 0 && $barterCashDue > 0) ? (' + Tambah Dana ' . htmlspecialchars(formatRupiahRingkas($barterCashDue), ENT_QUOTES, 'UTF-8')) : '' ?>
                                                                <?php else: ?>
                                                                    <?= $prodQty ?> x <span class="font-bold text-[#272727]"><?= htmlspecialchars(formatRupiahRingkas($prodHarga), ENT_QUOTES, 'UTF-8') ?></span>
                                                                <?php endif; ?>
                                                            </p>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>

                                        <div class="min-w-0 space-y-1 pt-2.5 md:pt-0 border-t md:border-t-0 border-gray-100">
                                            <p class="flex items-center gap-1.5 text-xs font-semibold text-[#272727] leading-snug min-w-0">
                                                <i class="ph ph-user text-[13px] text-[#52525B] shrink-0" aria-hidden="true"></i>
                                                <span class="truncate"><?= htmlspecialchars($pembeliNama, ENT_QUOTES, 'UTF-8') ?></span>
                                            </p>
                                            <p class="flex items-start gap-1.5 text-[11px] text-[#6B7280] leading-snug min-w-0">
                                                <i class="ph ph-map-pin text-[13px] text-[#6B7280] shrink-0 mt-[1px]" aria-hidden="true"></i>
                                                <span class="truncate" title="<?= htmlspecialchars($pembeliKota, ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= htmlspecialchars($pembeliKota, ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                            </p>
                                        </div>

                                        <div class="min-w-0 space-y-0.5 pt-2.5 md:pt-0 border-t md:border-t-0 border-gray-100">
                                            <p class="flex items-center gap-1.5 text-xs font-semibold text-[#272727] leading-snug min-w-0">
                                                <i class="ph ph-truck text-[13px] text-[#272727] shrink-0" aria-hidden="true"></i>
                                                <span class="truncate"><?= htmlspecialchars($kurir, ENT_QUOTES, 'UTF-8') ?></span>
                                            </p>
                                            <?php if ($resi !== ''): ?>
                                                <div class="flex items-center gap-1 text-[11px] text-[#6B7280] leading-snug min-w-0">
                                                    <span class="truncate tabular-nums">Resi: <?= htmlspecialchars($resi, ENT_QUOTES, 'UTF-8') ?></span>
                                                    <button type="button"
                                                        data-copy="<?= htmlspecialchars($resi, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-copy-label="Nomor resi"
                                                        aria-label="Salin nomor resi <?= htmlspecialchars($resi, ENT_QUOTES, 'UTF-8') ?>"
                                                        class="inline-flex items-center justify-center p-1 -m-1 text-[#71717A] hover:text-[#272727] rounded-[2px] transition shrink-0">
                                                        <i class="ph ph-copy text-[12px]" aria-hidden="true"></i>
                                                    </button>
                                                </div>
                                            <?php endif; ?>
                                            <p class="text-[11px] text-[#6B7280] leading-snug">
                                                Estimasi: <?= htmlspecialchars($estimasi, ENT_QUOTES, 'UTF-8') ?>
                                            </p>
                                        </div>

                                        <div class="min-w-0 space-y-1 pt-2.5 xl:pt-0 border-t xl:border-t-0 border-gray-100">
                                            <p class="inline-flex items-center gap-1.5 text-xs font-bold leading-snug <?= htmlspecialchars($statusMeta['textClass'], ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="<?= htmlspecialchars($statusMeta['icon'], ENT_QUOTES, 'UTF-8') ?> text-[13px] shrink-0" aria-hidden="true"></i>
                                                <span><?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </p>
                                            <p class="text-[11px] text-[#6B7280] leading-snug">
                                                <?php if ($subPrefix !== ''): ?>
                                                    <span><?= htmlspecialchars($subPrefix, ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                                <?php if ($subStrong !== ''): ?>
                                                    <span class="font-semibold <?= htmlspecialchars($subAccent, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($subStrong, ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                                <?php if ($subSuffix !== ''): ?>
                                                    <span><?= htmlspecialchars($subSuffix, ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                            </p>
                                        </div>

                                        <div class="pt-2 xl:pt-0 flex xl:justify-end">
                                            <a href="<?= htmlspecialchars($ctaHref, ENT_QUOTES, 'UTF-8') ?>"
                                                class="w-full xl:w-[116px] min-h-[44px] xl:min-h-[38px] px-3 py-2 bg-[#333333] hover:bg-[#1F1F1F] active:scale-[0.99] text-white text-xs font-bold leading-tight rounded-[2px] inline-flex items-center justify-center text-center transition">
                                                <?= htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8') ?>
                                            </a>
                                        </div>

                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <div id="shipment-empty-state" class="hidden bg-white px-6 py-12 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-12 h-12 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-truck text-2xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3 text-sm font-bold text-[#272727]">
                                Belum ada pengiriman pada status ini
                            </h2>
                            <p class="mt-1 text-xs text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Daftar pengiriman dengan status yang kamu pilih akan ditampilkan di sini.
                            </p>
                            <button type="button" id="shipment-reset-filter"
                                class="mt-4 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition">
                                Tampilkan Semua Pengiriman
                            </button>
                        </div>

                        <div id="shipment-loading-state" role="status" aria-live="polite" class="hidden bg-white px-6 py-12 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-10 h-10 mx-auto rounded-full border-2 border-gray-200 border-t-[#272727] animate-spin" aria-hidden="true"></div>
                            <p class="mt-3 text-xs font-semibold text-[#52525B]">Memuat daftar pengiriman...</p>
                        </div>
                    <?php else: ?>
                        <div class="bg-white px-6 py-14 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-14 h-14 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-truck text-3xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3.5 text-sm sm:text-base font-bold text-[#272727]">
                                Belum ada pengiriman barang
                            </h2>
                            <p class="mt-1 text-xs sm:text-[13px] text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Pesanan yang perlu dikirim atau sedang dalam proses pengiriman akan muncul di sini.
                            </p>
                            <a href="dashboard_seller.php"
                                class="mt-5 inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-5 py-2.5 rounded-[2px] transition">
                                <i class="ph ph-storefront text-sm" aria-hidden="true"></i>
                                <span>Kembali ke Dashboard Toko</span>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!$loadError && !empty($shipmentList)): ?>
                    <nav id="shipment-pagination" aria-label="Navigasi halaman pengiriman saya"
                        class="flex items-center justify-center gap-1.5 sm:gap-3 mt-8 mb-4 select-none">
                    </nav>
                <?php endif; ?>
            </section>

        </div>
    </main>

    <div id="pengiriman-toast"
        role="status"
        aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-[#272727] text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const PER_PAGE = 6;
            const cards = Array.from(document.querySelectorAll('[data-shipment-card]'));
            const tabs = Array.from(document.querySelectorAll('.shipment-tab'));
            const emptyState = document.getElementById('shipment-empty-state');
            const resetFilterBtn = document.getElementById('shipment-reset-filter');
            const paginationNav = document.getElementById('shipment-pagination');
            const toastEl = document.getElementById('pengiriman-toast');

            let activeTab = <?= json_encode($initialTab, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let currentPage = 1;
            let toastTimer = null;

            function showToast(message) {
                if (!toastEl) return;
                toastEl.textContent = message;
                toastEl.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 2800);
            }

            function copyText(text, label) {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(function() {
                        showToast(label + ' ' + text + ' berhasil disalin.');
                    }).catch(function() {
                        showToast(label + ': ' + text);
                    });
                    return;
                }
                // Fallback for non-HTTPS local preview environments.
                const tempInput = document.createElement('textarea');
                tempInput.value = text;
                tempInput.setAttribute('readonly', '');
                tempInput.style.position = 'fixed';
                tempInput.style.opacity = '0';
                document.body.appendChild(tempInput);
                tempInput.select();
                try {
                    document.execCommand('copy');
                    showToast(label + ' ' + text + ' berhasil disalin.');
                } catch (err) {
                    showToast(label + ': ' + text);
                }
                document.body.removeChild(tempInput);
            }

            function getFilteredCards() {
                if (activeTab === 'semua') return cards;
                return cards.filter(function(card) {
                    return card.getAttribute('data-status') === activeTab;
                });
            }

            function renderPagination(totalItems) {
                if (!paginationNav) return;
                if (totalItems === 0) {
                    paginationNav.classList.add('hidden');
                    paginationNav.innerHTML = '';
                    return;
                }

                const totalPages = Math.max(1, Math.ceil(totalItems / PER_PAGE));
                if (currentPage > totalPages) currentPage = totalPages;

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
                    ' class="w-8 h-8 rounded-xl border-2 border-[#373737] bg-[#F5FAFE] flex items-center justify-center text-[#373737] transition shadow-2xs shrink-0 ' +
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
                            ' class="w-8 h-8 rounded-full bg-[#373737] text-[#F5FAFE] text-xs sm:text-sm font-bold flex items-center justify-center shadow-xs shrink-0">' +
                            p + '</button>'
                        );
                    } else {
                        parts.push(
                            '<button type="button" data-page="' + p + '"' +
                            ' class="w-8 h-8 text-[#373737] hover:text-black hover:bg-gray-100/60 rounded-full text-xs sm:text-sm font-bold flex items-center justify-center transition shrink-0 cursor-pointer">' +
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
                    ' class="w-8 h-8 rounded-xl border-2 border-[#373737] bg-[#F5FAFE] flex items-center justify-center text-[#373737] transition shadow-2xs shrink-0 ' +
                    (nextDisabled ? 'opacity-40 cursor-not-allowed' : 'hover:bg-white active:scale-95 cursor-pointer') +
                    '"><i class="ph-bold ph-caret-right text-sm sm:text-base" aria-hidden="true"></i></button>'
                );

                paginationNav.innerHTML = parts.join('');
            }

            function renderList() {
                if (cards.length === 0) return;

                const matched = getFilteredCards();
                const totalPages = Math.max(1, Math.ceil(matched.length / PER_PAGE));
                if (currentPage > totalPages) currentPage = totalPages;

                const startIdx = (currentPage - 1) * PER_PAGE;
                const visibleSet = new Set(matched.slice(startIdx, startIdx + PER_PAGE));

                cards.forEach(function(card) {
                    card.classList.toggle('hidden', !visibleSet.has(card));
                });

                if (emptyState) {
                    emptyState.classList.toggle('hidden', matched.length > 0);
                }

                renderPagination(matched.length);
            }

            function setActiveTab(tabKey) {
                activeTab = tabKey;
                currentPage = 1;
                tabs.forEach(function(tab) {
                    const isSelected = tab.getAttribute('data-shipment-tab') === tabKey;
                    tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                    tab.classList.toggle('bg-brand-yellow', isSelected);
                    tab.classList.toggle('border-brand-yellow', isSelected);
                    tab.classList.toggle('font-semibold', isSelected);
                    tab.classList.toggle('bg-white', !isSelected);
                    tab.classList.toggle('border-gray-200/90', !isSelected);
                    tab.classList.toggle('font-medium', !isSelected);
                    tab.classList.toggle('hover:bg-gray-50', !isSelected);
                });
                renderList();
            }

            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    setActiveTab(tab.getAttribute('data-shipment-tab') || 'semua');
                });
            });

            if (resetFilterBtn) {
                resetFilterBtn.addEventListener('click', function() {
                    setActiveTab('semua');
                });
            }

            if (paginationNav) {
                paginationNav.addEventListener('click', function(e) {
                    const btn = e.target.closest('button[data-page]');
                    if (!btn || btn.disabled) return;
                    const targetPage = parseInt(btn.getAttribute('data-page') || '1', 10);
                    if (!isNaN(targetPage) && targetPage >= 1) {
                        currentPage = targetPage;
                        renderList();
                    }
                });
            }

            document.addEventListener('click', function(e) {
                const copyBtn = e.target.closest('[data-copy]');
                if (copyBtn) {
                    copyText(
                        copyBtn.getAttribute('data-copy') || '',
                        copyBtn.getAttribute('data-copy-label') || 'Teks'
                    );
                    return;
                }

                const demoBtn = e.target.closest('[data-demo-toast]');
                if (demoBtn) {
                    const msg = demoBtn.getAttribute('data-demo-toast');
                    if (msg) showToast(msg);
                }
            });

            renderList();
        })();
    </script>
</body>

</html>