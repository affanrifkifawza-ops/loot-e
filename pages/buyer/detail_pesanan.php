<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";
blockAdminAccess();
require_once LOOTE_ROOT . "/includes/review_handler.php";

$requestedOrderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$isSellerMode     = (($_GET['role'] ?? '') === 'seller');

if (!isLoggedIn()) {
    $redirectQuery = [];
    if ($requestedOrderId > 0) $redirectQuery['id'] = $requestedOrderId;
    if ($isSellerMode) $redirectQuery['role'] = 'seller';
    $redirectTarget = 'detail_pesanan.php' . (!empty($redirectQuery) ? '?' . http_build_query($redirectQuery) : '');
    header("Location: login.php?redirect=" . urlencode($redirectTarget));
    exit;
}

$db = getDbConnection();
ensureBarterSchemaColumns($db);
sinkronkanKadaluarsaBarter($db);
$userId = (int)$_SESSION['user_id'];

$stmtUser = $db->prepare("
    SELECT id, nama, email, no_hp, alamat, peran, is_verified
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

// CSRF token bersama dengan pesanan.php & lacak_pesanan.php
if (empty($_SESSION['csrf_pesanan'])) {
    $_SESSION['csrf_pesanan'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_pesanan'];

$flash = null;
if (!empty($_SESSION['detail_pesanan_flash']) && is_array($_SESSION['detail_pesanan_flash'])) {
    $flash = $_SESSION['detail_pesanan_flash'];
    unset($_SESSION['detail_pesanan_flash']);
}

// ==========================================================
// HELPER FORMAT & KONSTRUKSI PAYLOAD DETAIL PESANAN DARI DB
// ==========================================================
function formatRupiahCompact(int $angka): string
{
    return 'Rp' . number_format($angka, 0, ',', '.');
}

function formatTanggalPanjangId(int $ts): string
{
    static $bulan = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function formatTanggalRingkasId(int $ts): string
{
    static $bulan = [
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
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function formatWaktuDetailId(int $ts, bool $withWib = true): string
{
    return formatTanggalRingkasId($ts) . ', ' . date('H:i', $ts) . ($withWib ? ' WIB' : '');
}

function ekstrakKotaRingkasDetail(string $rawAddress, string $fallback = 'Bandung'): string
{
    $parsed = parseAlamatPengguna($rawAddress);
    if ($parsed !== null && !empty($parsed['is_structured']) && $parsed['kota'] !== '') {
        return $parsed['kota'];
    }
    $parts = array_values(array_filter(array_map('trim', explode(',', $rawAddress)), static fn($v) => $v !== ''));
    if (count($parts) >= 2) {
        $candidate = $parts[count($parts) - 2];
        if (strlen($candidate) >= 3 && !ctype_digit($candidate)) {
            return $candidate;
        }
    }
    if (!empty($parts)) {
        $last = trim((string)preg_replace('/\b\d{5}\b/', '', end($parts)));
        if ($last !== '') {
            return $last;
        }
    }
    return $fallback;
}

function parseSnapshotAlamatDetail(string $rawAlamatKirim, array $buyerRow): array
{
    $raw = trim($rawAlamatKirim);
    $buyerProfileParsed = parseAlamatPengguna($buyerRow['alamat'] ?? null, $buyerRow);
    $patokan = is_array($buyerProfileParsed) ? trim((string)($buyerProfileParsed['detail_tambahan'] ?? '')) : '';

    $fallbackName = trim((string)($buyerRow['nama'] ?? 'Pembeli Loot-E'));
    $fallbackPhone = trim((string)($buyerRow['no_hp'] ?? ''));

    if ($raw === '') {
        return [
            'nama'    => $fallbackName,
            'telepon' => $fallbackPhone,
            'alamat'  => 'Alamat pengiriman sesuai akun pembeli',
            'patokan' => $patokan,
        ];
    }

    if (str_contains($raw, ' | ')) {
        $segments = array_values(array_map('trim', explode(' | ', $raw)));
        if (count($segments) >= 3) {
            return [
                'nama'    => $segments[0] !== '' ? $segments[0] : $fallbackName,
                'telepon' => $segments[1] !== '' ? $segments[1] : $fallbackPhone,
                'alamat'  => implode(', ', array_slice($segments, 2)),
                'patokan' => $patokan,
            ];
        }
        if (count($segments) === 2) {
            $isPhone = (bool)preg_match('/^[\+\d\s\-]{8,20}$/', $segments[1]);
            return [
                'nama'    => $segments[0] !== '' ? $segments[0] : $fallbackName,
                'telepon' => $isPhone ? $segments[1] : $fallbackPhone,
                'alamat'  => $isPhone ? 'Alamat pengiriman sesuai akun pembeli' : $segments[1],
                'patokan' => $patokan,
            ];
        }
    }

    $parsed = parseAlamatPengguna($raw, $buyerRow);
    if ($parsed !== null) {
        $addrText = formatAlamatRingkas($raw);
        $snapPatokan = trim((string)($parsed['detail_tambahan'] ?? ''));
        return [
            'nama'    => $parsed['nama_penerima'] !== '' ? $parsed['nama_penerima'] : $fallbackName,
            'telepon' => $parsed['telepon'] !== '' ? $parsed['telepon'] : $fallbackPhone,
            'alamat'  => $addrText !== '' ? $addrText : $raw,
            'patokan' => $snapPatokan !== '' ? $snapPatokan : $patokan,
        ];
    }

    return [
        'nama'    => $fallbackName,
        'telepon' => $fallbackPhone,
        'alamat'  => $raw,
        'patokan' => $patokan,
    ];
}

function resolveCourierDetailMeta(?string $rawKurir): array
{
    $kurir = trim((string)$rawKurir);
    if ($kurir === '') {
        $kurir = 'JNE REG';
    }
    $upper = strtoupper($kurir);
    $short = trim((string)(explode(' ', $kurir)[0] ?? 'Kurir'));
    $full = $kurir;
    $serviceBadge = 'REGULER CARGO EXPRESS';

    if (str_contains($upper, 'JNE')) {
        $short = 'JNE';
        $full = 'JNE Express';
    } elseif (str_contains($upper, 'SICEPAT')) {
        $short = 'SiCepat';
        $full = 'SiCepat Ekspres';
    } elseif (str_contains($upper, 'J&T') || str_contains($upper, 'JNT')) {
        $short = 'J&T';
        $full = 'J&T Express';
    } elseif (str_contains($upper, 'ANTERAJA')) {
        $short = 'AnterAja';
        $full = 'AnterAja Logistik';
    } elseif (str_contains($upper, 'GOSEND') || str_contains($upper, 'GO-SEND')) {
        $short = 'GoSend';
        $full = 'GoSend Instant';
        $serviceBadge = 'INSTANT COURIER';
    }

    if (str_contains($upper, 'YES') || str_contains($upper, 'BEST') || str_contains($upper, 'NEXT')) {
        $serviceBadge = 'NEXT DAY EXPRESS';
    } elseif (str_contains($upper, 'CARGO') || str_contains($upper, 'JTR')) {
        $serviceBadge = 'CARGO LOGISTICS';
    }

    return [
        'courier'       => $kurir,
        'courier_full'  => $full,
        'courier_short' => $short,
        'service_badge' => $serviceBadge,
    ];
}

function fetchOrderDetailRow(PDO $db, int $userId, int $orderId, bool $isSellerMode = false): ?array
{
    if ($isSellerMode) {
        if ($orderId <= 0) {
            return null;
        }
        $stmt = $db->prepare("
            SELECT ps.id, ps.id_pembeli, ps.id_barter, ps.tipe_transaksi, ps.kurir, ps.biaya_pengiriman,
                   ps.biaya_layanan, ps.biaya_proteksi, ps.total_harga, ps.metode_bayar,
                   ps.provider_bayar, ps.alamat_kirim, ps.catatan_penjual, ps.nomor_resi,
                   ps.status_pesanan, ps.created_at
            FROM pesanan ps
            WHERE ps.id = ?
              AND EXISTS (
                  SELECT 1
                  FROM detail_pesanan dp
                  INNER JOIN produk p ON p.id = dp.id_produk
                  WHERE dp.id_pesanan = ps.id AND p.id_penjual = ?
              )
            LIMIT 1
        ");
        $stmt->execute([$orderId, $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    if ($orderId > 0) {
        $stmt = $db->prepare("
            SELECT id, id_pembeli, id_barter, tipe_transaksi, kurir, biaya_pengiriman,
                   biaya_layanan, biaya_proteksi, total_harga, metode_bayar,
                   provider_bayar, alamat_kirim, catatan_penjual, nomor_resi,
                   status_pesanan, created_at
            FROM pesanan
            WHERE id = ? AND id_pembeli = ?
            LIMIT 1
        ");
        $stmt->execute([$orderId, $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    $stmt = $db->prepare("
        SELECT id, id_pembeli, id_barter, tipe_transaksi, kurir, biaya_pengiriman,
               biaya_layanan, biaya_proteksi, total_harga, metode_bayar,
               provider_bayar, alamat_kirim, catatan_penjual, nomor_resi,
               status_pesanan, created_at
        FROM pesanan
        WHERE id_pembeli = ?
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function buildOrderDetailPayload(PDO $db, array $orderRow, array $buyerRow): array
{
    $oid = (int)$orderRow['id'];
    $createdTs = strtotime((string)$orderRow['created_at']) ?: time();
    $nowTs = time();

    $stmtItems = $db->prepare("
        SELECT dp.id_produk, dp.kuantitas, dp.harga_satuan,
               p.id_penjual, p.nama_produk, p.foto, p.kondisi, p.harga AS harga_produk,
               k.nama_kategori,
               u.nama AS nama_penjual, u.alamat AS alamat_penjual, u.is_verified AS penjual_verified
        FROM detail_pesanan dp
        JOIN produk p ON dp.id_produk = p.id
        JOIN kategori k ON p.id_kategori = k.id
        JOIN pengguna u ON p.id_penjual = u.id
        WHERE dp.id_pesanan = ?
        ORDER BY dp.id ASC
    ");
    $stmtItems->execute([$oid]);
    $itemRows = $stmtItems->fetchAll();

    $items = [];
    $subtotal = 0;
    $totalUnits = 0;
    $sellerPrimary = 'Penjual Loot-E';
    $sellerPrimaryId = 0;
    $primaryProductId = 0;
    $sellerAddrRaw = '';

    foreach ($itemRows as $idx => $ir) {
        $qty = max(1, (int)$ir['kuantitas']);
        $harga = (int)$ir['harga_satuan'];
        $lineSub = $qty * $harga;
        $subtotal += $lineSub;
        $totalUnits += $qty;

        if ($idx === 0) {
            $sellerPrimary = trim((string)($ir['nama_penjual'] ?? '')) ?: 'Penjual Loot-E';
            $sellerPrimaryId = (int)($ir['id_penjual'] ?? 0);
            $primaryProductId = (int)($ir['id_produk'] ?? 0);
            $sellerAddrRaw = trim((string)($ir['alamat_penjual'] ?? ''));
        }

        $kondisiStr = trim((string)($ir['kondisi'] ?? 'Bekas'));
        $isBaru = str_starts_with(strtolower($kondisiStr), 'baru');

        $items[] = [
            'id_produk'        => (int)$ir['id_produk'],
            'nama'             => (string)$ir['nama_produk'],
            'kategori'         => (string)($ir['nama_kategori'] ?? 'Elektronik'),
            'icon'             => kategoriIcon((string)($ir['nama_kategori'] ?? 'Elektronik')),
            'kondisi'          => $kondisiStr,
            'is_baru'          => $isBaru,
            'toko'             => trim((string)($ir['nama_penjual'] ?? 'Penjual Loot-E')),
            'is_verified'      => (int)($ir['penjual_verified'] ?? 0) === 1,
            'qty'              => $qty,
            'harga'            => $harga,
            'harga_katalog'    => (int)($ir['harga_produk'] ?? 0),
            'subtotal'         => $lineSub,
            'foto'             => !empty($ir['foto']) ? (string)$ir['foto'] : null,
        ];
    }

    $primaryProductName = !empty($items[0]['nama']) ? $items[0]['nama'] : 'Pesanan Loot-E';
    if (count($items) > 1) {
        $primaryProductName .= ' (+' . (count($items) - 1) . ' produk lainnya)';
    }

    $biayaPengiriman = (int)($orderRow['biaya_pengiriman'] ?? 0);
    $biayaProteksi   = (int)($orderRow['biaya_proteksi'] ?? 0);
    $biayaLayanan    = (int)($orderRow['biaya_layanan'] ?? 0);
    $totalPembayaran = (int)$orderRow['total_harga'];

    // Jika pesanan lama belum punya kolom subtotal terpisah atau transaksi barter murni
    if ($subtotal === 0 && $totalPembayaran > ($biayaPengiriman + $biayaProteksi + $biayaLayanan)) {
        $subtotal = max(0, $totalPembayaran - $biayaPengiriman - $biayaProteksi - $biayaLayanan);
    }

    $orderCode = 'LE-' . date('Ymd', $createdTs) . '-' . str_pad((string)$oid, 3, '0', STR_PAD_LEFT);
    $dbStatus = (string)$orderRow['status_pesanan'];
    $isArrived = ($dbStatus === 'dikirim') && !empty($_SESSION['demo_arrived_orders'][$oid]);
    $cancelMeta = $_SESSION['demo_cancel_meta'][$oid] ?? null;

    $shippedTs = isset($_SESSION['demo_shipped_at'][$oid])
        ? max($createdTs, (int)$_SESSION['demo_shipped_at'][$oid])
        : min($nowTs, $createdTs + 300);
    $arrivedTs = isset($_SESSION['demo_arrived_at'][$oid])
        ? max($shippedTs, (int)$_SESSION['demo_arrived_at'][$oid])
        : $nowTs;

    $courierMeta = resolveCourierDetailMeta($orderRow['kurir'] ?? null);
    $resiRaw = trim((string)($orderRow['nomor_resi'] ?? ''));
    $resiDisplay = $resiRaw !== '' ? $resiRaw : 'Menunggu Resi';

    $addrParsed = parseSnapshotAlamatDetail((string)($orderRow['alamat_kirim'] ?? ''), $buyerRow);
    $originCity = ekstrakKotaRingkasDetail($sellerAddrRaw, 'Bandung');
    $destCity = ekstrakKotaRingkasDetail($addrParsed['alamat'], 'Kota Tujuan');

    // Estimasi tiba (+2 s.d. +3 hari)
    $etaStartTs = $createdTs + (2 * 86400);
    $etaEndTs = $createdTs + (3 * 86400);
    static $bulanFull = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];
    static $bulanShort = [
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
    $etaLong = date('j', $etaStartTs) . ' - ' . date('j', $etaEndTs) . ' ' . $bulanFull[(int)date('n', $etaEndTs)] . ' ' . date('Y', $etaEndTs);
    $etaShort = date('j', $etaStartTs) . ' - ' . date('j', $etaEndTs) . ' ' . $bulanShort[(int)date('n', $etaEndTs)] . ' ' . date('Y', $etaEndTs);

    // Metode pembayaran
    $metodeEnum = (string)($orderRow['metode_bayar'] ?? 'qris');
    $providerRaw = trim((string)($orderRow['provider_bayar'] ?? ''));
    $metodeIcon = match ($metodeEnum) {
        'transfer_bank'    => 'ph-bank',
        'ewallet'          => 'ph-wallet',
        'tanpa_pembayaran' => 'ph-arrows-left-right',
        default            => 'ph-qr-code',
    };
    $metodeBaseLabel = match ($metodeEnum) {
        'transfer_bank'    => 'Transfer Bank',
        'ewallet'          => 'E-Wallet',
        'tanpa_pembayaran' => 'Barter Tanpa Tambah Dana',
        default            => 'QRIS',
    };
    $metodeLabel = $providerRaw !== ''
        ? $metodeBaseLabel . ' (' . $providerRaw . ')'
        : ($metodeEnum === 'qris' ? 'QRIS (Instant Verified)' : $metodeBaseLabel . ' (Terverifikasi)');

    $paymentBadge = match ($dbStatus) {
        'menunggu_pembayaran' => 'BELUM BAYAR',
        'dibatalkan'          => 'DIBATALKAN',
        default               => 'LUNAS',
    };

    // Status display + 4 Step: Pembayaran, Diproses Penjual, Dikirim, Selesai
    $uiStatusKey = $dbStatus;
    $statusLabel = 'Sedang Diproses';
    $statusIcon = 'ph-package';
    $statusSummary = 'Penjual sedang menyiapkan paket dan menunggu penjemputan kurir.';
    $shippingStatusText = 'Menunggu Kurir';
    $shippingDotClass = 'bg-amber-500';
    $activeStep = 2; // 1=Pembayaran, 2=Diproses Penjual, 3=Dikirim, 4=Selesai
    $progressPct = 33.3333;

    if ($dbStatus === 'menunggu_pembayaran') {
        $uiStatusKey = 'menunggu_pembayaran';
        $statusLabel = 'Menunggu Pembayaran';
        $statusIcon = 'ph-clock';
        $statusSummary = 'Selesaikan pembayaran agar penjual dapat segera memproses pesanan kamu.';
        $shippingStatusText = 'Menunggu Pembayaran';
        $shippingDotClass = 'bg-amber-500';
        $activeStep = 1;
        $progressPct = 0;
    } elseif ($dbStatus === 'dibayar') {
        $barterIdOrder = isset($orderRow['id_barter']) && $orderRow['id_barter'] !== null ? (int)$orderRow['id_barter'] : null;
        $barterLockInfo = ($barterIdOrder !== null && $barterIdOrder > 0)
            ? apakahPengirimanBarterTerkunci($db, $barterIdOrder)
            : ['locked' => false];

        $uiStatusKey = 'dibayar';
        if (!empty($barterLockInfo['locked'])) {
            $statusLabel = 'Menunggu Lawan Barter Checkout';
            $statusIcon = 'ph-hourglass-medium';
            $statusSummary = 'Pembayaran bagianmu sudah aman di Rekber Loot-E. Pengiriman kedua paket otomatis berjalan setelah lawan barter menyelesaikan Checkout dalam batas waktu 1 jam.';
            $shippingStatusText = 'Tertahan Rekber';
            $shippingDotClass = 'bg-amber-500';
        } else {
            $statusLabel = 'Sedang Diproses';
            $statusIcon = 'ph-package';
            $statusSummary = 'Pembayaran terverifikasi. Penjual sedang mengemas barang sebelum diserahkan ke kurir ' . $courierMeta['courier'] . '.';
            $shippingStatusText = 'Diproses Penjual';
            $shippingDotClass = 'bg-brand-yellow';
        }
        $activeStep = 2;
        $progressPct = 33.3333;
    } elseif ($dbStatus === 'dikirim' && !$isArrived) {
        $uiStatusKey = 'dikirim';
        $statusLabel = 'Sedang Dikirim';
        $statusIcon = 'ph-truck';
        $statusSummary = 'Pesanan sedang dalam perjalanan menuju alamat tujuan. Estimasi tiba ' . $etaShort . '.';
        $shippingStatusText = 'Dalam Pengiriman';
        $shippingDotClass = 'bg-brand-yellow';
        $activeStep = 3;
        $progressPct = 66.6667;
    } elseif ($dbStatus === 'dikirim' && $isArrived) {
        $uiStatusKey = 'tiba_di_tujuan';
        $statusLabel = 'Tiba di Tujuan';
        $statusIcon = 'ph-map-pin-line';
        $statusSummary = 'Paket telah tiba di lokasi tujuan. Periksa kondisi barang lalu klik Terima Pesanan untuk menyelesaikan transaksi.';
        $shippingStatusText = 'Tiba di Tujuan';
        $shippingDotClass = 'bg-emerald-600';
        $activeStep = 3;
        $progressPct = 82;
    } elseif ($dbStatus === 'selesai') {
        $uiStatusKey = 'selesai';
        $statusLabel = 'Selesai';
        $statusIcon = 'ph-check-circle';
        $statusSummary = 'Pesanan telah diterima dan dana Rekber Loot-E sudah diteruskan ke penjual. Bagikan ulasanmu untuk membantu pembeli lain.';
        $shippingStatusText = 'Paket Diterima';
        $shippingDotClass = 'bg-emerald-600';
        $activeStep = 4;
        $progressPct = 100;
    } elseif ($dbStatus === 'dibatalkan') {
        $uiStatusKey = 'dibatalkan';
        $statusLabel = 'Dibatalkan';
        $statusIcon = 'ph-x-circle';
        $cancelReasonNote = is_array($cancelMeta) && !empty($cancelMeta['reason'])
            ? ' Alasan: ' . (string)$cancelMeta['reason'] . '.'
            : '';
        $statusSummary = 'Pesanan ini telah dibatalkan dan stok produk sudah dikembalikan.' . $cancelReasonNote;
        $shippingStatusText = 'Pengiriman Dibatalkan';
        $shippingDotClass = 'bg-red-600';
        $activeStep = 1;
        $progressPct = 0;
    }

    // 4 Tahapan Stepper: Pembayaran, Diproses Penjual, Dikirim, Selesai
    $steps = [
        [
            'key'   => 'pembayaran',
            'label' => 'Pembayaran',
            'time'  => $dbStatus === 'menunggu_pembayaran' ? 'Menunggu bayar' : formatWaktuDetailId($createdTs, false),
            'icon'  => $dbStatus === 'menunggu_pembayaran' ? 'ph-bold ph-credit-card' : 'ph-bold ph-check',
        ],
        [
            'key'   => 'diproses',
            'label' => 'Diproses Penjual',
            'time'  => in_array($dbStatus, ['dibayar', 'dikirim', 'selesai'], true) ? formatWaktuDetailId($createdTs, false) : 'Menunggu',
            'icon'  => $dbStatus === 'dibayar' ? 'ph-bold ph-package' : (in_array($dbStatus, ['dikirim', 'selesai'], true) ? 'ph-bold ph-check' : 'ph ph-package'),
        ],
        [
            'key'   => 'dikirim',
            'label' => ($dbStatus === 'dikirim' && $isArrived) ? 'Tiba di Tujuan' : 'Dikirim',
            'time'  => in_array($dbStatus, ['dikirim', 'selesai'], true) ? formatWaktuDetailId($isArrived ? $arrivedTs : $shippedTs, false) : 'Menunggu kurir',
            'icon'  => $dbStatus === 'selesai' ? 'ph-bold ph-check' : (($dbStatus === 'dikirim' && $isArrived) ? 'ph-bold ph-map-pin' : ($dbStatus === 'dikirim' ? 'ph-bold ph-truck' : 'ph ph-truck')),
        ],
        [
            'key'   => 'selesai',
            'label' => 'Selesai',
            'time'  => $dbStatus === 'selesai' ? formatWaktuDetailId($arrivedTs, false) : (($dbStatus === 'dikirim' && $isArrived) ? 'Menunggu konfirmasi' : 'Menunggu tiba'),
            'icon'  => $dbStatus === 'selesai' ? 'ph-bold ph-check' : 'ph ph-archive-box',
        ],
    ];

    // Riwayat Checkpoint Pengiriman (Sinkron dengan lacak_pesanan.php)
    $checkpoints = [];

    $checkpoints[] = [
        'title'  => 'Pesanan dibuat',
        'time'   => formatWaktuDetailId($createdTs),
        'desc'   => 'Pesanan ' . $orderCode . ' dibuat oleh pembeli di toko ' . $sellerPrimary . '.',
        'latest' => false,
    ];

    if ($dbStatus !== 'menunggu_pembayaran') {
        $checkpoints[] = [
            'title'  => 'Pembayaran berhasil diverifikasi',
            'time'   => formatWaktuDetailId($createdTs),
            'desc'   => 'Pembayaran melalui ' . $metodeLabel . ' telah berhasil diverifikasi otomatis oleh sistem.',
            'latest' => false,
        ];
    }

    if (in_array($dbStatus, ['dibayar', 'dikirim', 'selesai'], true)) {
        $checkpoints[] = [
            'title'  => 'Pesanan diproses penjual',
            'time'   => formatWaktuDetailId($createdTs),
            'desc'   => 'Penjual ' . $sellerPrimary . ' telah mengemas barang dengan bubble wrap dan pelindung anti-statis.',
            'latest' => false,
        ];
    }

    if (in_array($dbStatus, ['dikirim', 'selesai'], true)) {
        $checkpoints[] = [
            'title'  => 'Paket diserahkan kepada kurir',
            'time'   => formatWaktuDetailId($shippedTs),
            'desc'   => 'Drop point ' . $courierMeta['courier_short'] . ' ' . $originCity . '. Nomor resi ' . $resiDisplay . ' diterbitkan dan paket siap diberangkatkan.',
            'latest' => false,
        ];

        $checkpoints[] = [
            'title'  => 'Paket dalam perjalanan',
            'time'   => formatWaktuDetailId($shippedTs),
            'desc'   => 'Hub Logistik ' . $courierMeta['courier_short'] . ' ' . $originCity . ' mengirim paket menuju ' . $destCity . ' via layanan ' . $courierMeta['courier'] . '.',
            'latest' => false,
        ];
    }

    if ($dbStatus === 'dikirim' && $isArrived) {
        $checkpoints[] = [
            'title'  => 'Paket telah tiba di lokasi tujuan',
            'time'   => formatWaktuDetailId($arrivedTs),
            'desc'   => 'Paket telah sampai di ' . $addrParsed['alamat'] . '. Pastikan kondisi barang sesuai sebelum menekan Terima Pesanan.',
            'latest' => false,
        ];
    }

    if ($dbStatus === 'selesai') {
        $checkpoints[] = [
            'title'  => 'Pesanan diterima & selesai',
            'time'   => formatWaktuDetailId($arrivedTs),
            'desc'   => 'Pembeli telah mengonfirmasi penerimaan paket dan dana Rekber Loot-E diteruskan ke penjual.',
            'latest' => false,
        ];
    }

    if ($dbStatus === 'dibatalkan') {
        $cancelTs = is_array($cancelMeta) && !empty($cancelMeta['time']) ? (int)$cancelMeta['time'] : $nowTs;
        $cancelReasonText = is_array($cancelMeta) && !empty($cancelMeta['reason'])
            ? (string)$cancelMeta['reason']
            : 'Dibatalkan oleh pembeli';
        $checkpoints[] = [
            'title'        => 'Pesanan dibatalkan',
            'time'         => formatWaktuDetailId($cancelTs),
            'desc'         => 'Alasan: ' . $cancelReasonText . '. Status pesanan dipindahkan ke Dibatalkan dan stok produk telah dikembalikan.',
            'latest'       => false,
            'is_cancelled' => true,
        ];
    }

    $checkpoints = array_reverse($checkpoints);
    if (!empty($checkpoints)) {
        $checkpoints[0]['latest'] = true;
    }

    $orderPayloadResult = [
        'id'                   => $oid,
        'order_code'           => $orderCode,
        'tipe_transaksi'       => (string)($orderRow['tipe_transaksi'] ?? 'beli_langsung'),
        'db_status'            => $dbStatus,
        'is_arrived'           => $isArrived,
        'status_key'           => $uiStatusKey,
        'status_label'         => $statusLabel,
        'status_icon'          => $statusIcon,
        'status_summary'       => $statusSummary,
        'primary_product_name' => $primaryProductName,
        'active_step'          => $activeStep,
        'progress_pct'         => $progressPct,
        'steps'                => $steps,
        'shipping'             => [
            'service_badge'  => $courierMeta['service_badge'],
            'courier'        => $courierMeta['courier'],
            'courier_detail' => $courierMeta['courier'] . ' (' . $courierMeta['courier_full'] . ')',
            'resi'           => $resiDisplay,
            'has_resi'       => $resiRaw !== '',
            'status_text'    => $shippingStatusText,
            'dot_class'      => $shippingDotClass,
            'eta'            => $dbStatus === 'dibatalkan' ? 'Dibatalkan' : ($dbStatus === 'selesai' ? 'Selesai ' . formatTanggalRingkasId($arrivedTs) : ($isArrived ? 'Tiba ' . formatTanggalRingkasId($arrivedTs) : $etaLong)),
            'checkpoints'    => $checkpoints,
        ],
        'items'                => $items,
        'total_macam'          => count($items),
        'total_unit'           => $totalUnits,
        'address'              => [
            'badge'          => 'Alamat Anda',
            'nama_penerima'  => $addrParsed['nama'],
            'telepon'        => $addrParsed['telepon'],
            'alamat_lengkap' => $addrParsed['alamat'],
            'patokan'        => $addrParsed['patokan'],
        ],
        'payment'              => [
            'badge'            => $paymentBadge,
            'subtotal'         => $subtotal,
            'biaya_pengiriman' => $biayaPengiriman,
            'biaya_proteksi'   => $biayaProteksi,
            'biaya_layanan'    => $biayaLayanan,
            'total_pembayaran' => $totalPembayaran,
            'metode_label'     => $metodeLabel,
            'metode_waktu'     => formatWaktuDetailId($createdTs),
            'metode_icon'      => $metodeIcon,
        ],
        'seller_primary'         => $sellerPrimary,
        'seller_primary_id'      => $sellerPrimaryId,
        'primary_product_id'     => $primaryProductId,
        'barter_waiting_partner' => !empty($barterLockInfo['locked']),
        'return_request'         => null,
        'reviews'                => (object)[],
        'review_summary'         => summarizeOrderReviews($items, []),
    ];

    try {
        $stmtRev = $db->prepare("
            SELECT id_produk, rating
            FROM ulasan
            WHERE id_pesanan = ?
        ");
        $stmtRev->execute([$oid]);
        $reviewsByProduct = [];
        foreach ($stmtRev->fetchAll() as $revRow) {
            $revPid = (int)$revRow['id_produk'];
            $reviewsByProduct[$revPid] = [
                'id_produk' => $revPid,
                'rating'    => (int)$revRow['rating'],
            ];
        }
        $orderPayloadResult['reviews'] = (object)$reviewsByProduct;
        $orderPayloadResult['review_summary'] = summarizeOrderReviews($items, $reviewsByProduct);
    } catch (Throwable $e) {
        // Abaikan jika tabel ulasan belum siap
    }

    try {
        $stmtRet = $db->prepare("
            SELECT id, alasan, deskripsi, estimasi_dana, status, alasan_tolak, created_at
            FROM pengembalian
            WHERE id_pesanan = ? AND id_pembeli = ?
            LIMIT 1
        ");
        $stmtRet->execute([$oid, (int)$orderRow['id_pembeli']]);
        $retRow = $stmtRet->fetch();
        if ($retRow) {
            $retId = (int)$retRow['id'];
            $stmtCnt = $db->prepare("SELECT COUNT(*) FROM pengembalian_bukti WHERE id_pengembalian = ?");
            $stmtCnt->execute([$retId]);
            $buktiCnt = (int)$stmtCnt->fetchColumn();
            $retTs = strtotime((string)$retRow['created_at']) ?: time();

            $payloadReturn = [
                'id'                   => $retId,
                'kode'                 => '#RET-' . str_pad((string)$retId, 3, '0', STR_PAD_LEFT),
                'status'               => (string)$retRow['status'],
                'alasan'               => (string)$retRow['alasan'],
                'deskripsi'            => (string)$retRow['deskripsi'],
                'alasan_tolak'         => trim((string)($retRow['alasan_tolak'] ?? '')),
                'estimasi_dana'        => (int)$retRow['estimasi_dana'],
                'created_at_formatted' => formatWaktuDetailId($retTs),
                'jumlah_bukti'         => $buktiCnt,
            ];

            $retStatus = $payloadReturn['status'];
            $retKode   = $payloadReturn['kode'];
            $retDana   = formatRupiahCompact($payloadReturn['estimasi_dana']);
            if ($retStatus === 'disetujui') {
                $retStatusLabel   = 'Pengembalian Disetujui';
                $retStatusIcon    = 'ph-check-circle';
                $retStatusSummary = 'Pengembalian ' . $retKode . ' telah disetujui penjual. Estimasi pengembalian dana ' . $retDana . ' sedang diproses.';
            } elseif ($retStatus === 'ditolak') {
                $retStatusLabel   = 'Pengembalian Ditolak';
                $retStatusIcon    = 'ph-x-circle';
                $retStatusSummary = 'Pengajuan pengembalian ' . $retKode . ' ditolak penjual.'
                    . ($payloadReturn['alasan_tolak'] !== '' ? ' Alasan: ' . $payloadReturn['alasan_tolak'] : '');
            } elseif ($retStatus === 'selesai') {
                $retStatusLabel   = 'Pengembalian Selesai';
                $retStatusIcon    = 'ph-check-circle';
                $retStatusSummary = 'Pengembalian ' . $retKode . ' selesai. Dana sebesar ' . $retDana . ' telah dikembalikan.';
            } else {
                $retStatusLabel   = 'Pengembalian Diajukan';
                $retStatusIcon    = 'ph-clock-counter-clockwise';
                $retStatusSummary = 'Pengajuan pengembalian ' . $retKode . ' sedang ditinjau penjual. Dana Rekber tetap aman ditahan.';
            }

            return array_merge($orderPayloadResult, [
                'status_label'   => $retStatusLabel,
                'status_icon'    => $retStatusIcon,
                'status_summary' => $retStatusSummary,
                'return_request' => $payloadReturn,
            ]);
        }
    } catch (Throwable $e) {
        // Tabel pengembalian atau kolom alasan_tolak belum dibuat; abaikan dengan aman.
    }

    return $orderPayloadResult;
}

// ==========================================================
// PROSES AKSI POST (Demo Timer Sync, Terima Pesanan, Beli Lagi)
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');

    if ($isSellerMode) {
        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Aksi ini hanya tersedia untuk pembeli.']);
            exit;
        }
        header("Location: pengiriman_saya.php");
        exit;
    }

    if ($action === 'kirim_ulasan') {
        handleSubmitReviewRequest($db, $userId, $csrfToken);
    }

    $orderIdPost = (int)($_POST['order_id'] ?? 0);
    $isAjax      = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if (!hash_equals($csrfToken, $postedToken)) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sesi formulir tidak valid.']);
            exit;
        }
        $_SESSION['detail_pesanan_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: detail_pesanan.php" . ($orderIdPost > 0 ? "?id=" . $orderIdPost : ""));
        exit;
    }

    // 1. Sinkronisasi Demo Timer: dibayar -> dikirim
    if ($action === 'demo_ship_order' && $orderIdPost > 0) {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $row = fetchOrderDetailRow($db, $userId, $orderIdPost);
            if (!$row) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Pesanan tidak ditemukan.']);
                exit;
            }

            if ($row['status_pesanan'] === 'dibayar') {
                $barterIdOrder = isset($row['id_barter']) && $row['id_barter'] !== null ? (int)$row['id_barter'] : null;
                $barterLocked  = false;
                if ($barterIdOrder !== null && $barterIdOrder > 0) {
                    sinkronkanKadaluarsaBarter($db, $barterIdOrder);
                    $lockInfo = apakahPengirimanBarterTerkunci($db, $barterIdOrder);
                    $barterLocked = !empty($lockInfo['locked']);
                }

                if (!$barterLocked) {
                    $resi = trim((string)($row['nomor_resi'] ?? ''));
                    if ($resi === '') {
                        $resi = 'LTE' . date('Ymd') . str_pad((string)$orderIdPost, 4, '0', STR_PAD_LEFT);
                    }
                    $stmtShip = $db->prepare("
                        UPDATE pesanan
                        SET status_pesanan = 'dikirim', nomor_resi = ?
                        WHERE id = ? AND id_pembeli = ? AND status_pesanan = 'dibayar'
                    ");
                    $stmtShip->execute([$resi, $orderIdPost, $userId]);

                    if (!isset($_SESSION['demo_shipped_at']) || !is_array($_SESSION['demo_shipped_at'])) {
                        $_SESSION['demo_shipped_at'] = [];
                    }
                    $_SESSION['demo_shipped_at'][$orderIdPost] = time();
                }
                $row = fetchOrderDetailRow($db, $userId, $orderIdPost);
            }

            $payload = buildOrderDetailPayload($db, $row, $userRow);
            echo json_encode(['success' => true, 'detail' => $payload], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui status pengiriman demo.']);
            exit;
        }
    }

    // 2. Sinkronisasi Demo Timer: dikirim -> tiba di tujuan
    if ($action === 'demo_arrive_order' && $orderIdPost > 0) {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $row = fetchOrderDetailRow($db, $userId, $orderIdPost);
            if (!$row || $row['status_pesanan'] !== 'dikirim') {
                echo json_encode(['success' => false, 'message' => 'Pesanan tidak sedang dalam tahap pengiriman.']);
                exit;
            }

            if (!isset($_SESSION['demo_arrived_orders']) || !is_array($_SESSION['demo_arrived_orders'])) {
                $_SESSION['demo_arrived_orders'] = [];
            }
            if (!isset($_SESSION['demo_arrived_at']) || !is_array($_SESSION['demo_arrived_at'])) {
                $_SESSION['demo_arrived_at'] = [];
            }
            $_SESSION['demo_arrived_orders'][$orderIdPost] = true;
            $_SESSION['demo_arrived_at'][$orderIdPost] = time();

            $payload = buildOrderDetailPayload($db, $row, $userRow);
            echo json_encode(['success' => true, 'detail' => $payload], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui status tiba di tujuan.']);
            exit;
        }
    }

    // 3. Konfirmasi Terima Pesanan (`dikirim` -> `selesai`)
    if ($action === 'terima_pesanan' && $orderIdPost > 0) {
        try {
            $stmtOrder = $db->prepare("
                SELECT id, status_pesanan
                FROM pesanan
                WHERE id = ? AND id_pembeli = ?
                LIMIT 1
            ");
            $stmtOrder->execute([$orderIdPost, $userId]);
            $targetOrder = $stmtOrder->fetch();

            if (!$targetOrder) {
                $_SESSION['pesanan_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan tidak ditemukan.',
                ];
                header("Location: pesanan.php");
                exit;
            } elseif ($targetOrder['status_pesanan'] !== 'dikirim') {
                $_SESSION['detail_pesanan_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan hanya dapat diterima saat berstatus Dikirim.',
                ];
            } else {
                $hasActiveReturn = false;
                try {
                    $stmtRetGuard = $db->prepare("
                        SELECT status
                        FROM pengembalian
                        WHERE id_pesanan = ? AND id_pembeli = ?
                        LIMIT 1
                    ");
                    $stmtRetGuard->execute([$orderIdPost, $userId]);
                    $retGuardRow = $stmtRetGuard->fetch();
                    if ($retGuardRow && in_array((string)$retGuardRow['status'], ['menunggu_tinjauan', 'disetujui'], true)) {
                        $hasActiveReturn = true;
                    }
                } catch (Throwable $e) {
                    $hasActiveReturn = false;
                }

                if ($hasActiveReturn) {
                    $_SESSION['detail_pesanan_flash'] = [
                        'type'    => 'error',
                        'message' => 'Pesanan tidak dapat diterima karena pengajuan pengembalian sedang diproses atau telah disetujui.',
                    ];
                } else {
                    $stmtDone = $db->prepare("
                        UPDATE pesanan
                        SET status_pesanan = 'selesai'
                        WHERE id = ? AND id_pembeli = ? AND status_pesanan = 'dikirim'
                    ");
                    $stmtDone->execute([$orderIdPost, $userId]);

                    if (isset($_SESSION['demo_arrived_orders'][$orderIdPost])) {
                        unset($_SESSION['demo_arrived_orders'][$orderIdPost]);
                    }

                    $_SESSION['detail_pesanan_flash'] = [
                        'type'    => 'success',
                        'message' => 'Pesanan berhasil diterima! Dana Rekber Loot-E telah diteruskan ke penjual.',
                    ];
                }
            }
        } catch (PDOException $e) {
            $_SESSION['detail_pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Gagal mengonfirmasi penerimaan pesanan. Silakan coba lagi.',
            ];
        }

        header("Location: detail_pesanan.php?id=" . $orderIdPost);
        exit;
    }

    // 4. Beli Lagi (tambahkan ulang produk ke keranjang sesuai BR-01 & ketersediaan stok)
    if ($action === 'beli_lagi' && $orderIdPost > 0) {
        try {
            $stmtItems = $db->prepare("
                SELECT dp.id_produk, dp.kuantitas, p.id_penjual, p.stok, p.status_produk
                FROM detail_pesanan dp
                JOIN pesanan ps ON dp.id_pesanan = ps.id
                JOIN produk p ON dp.id_produk = p.id
                WHERE ps.id = ? AND ps.id_pembeli = ?
            ");
            $stmtItems->execute([$orderIdPost, $userId]);
            $orderProducts = $stmtItems->fetchAll();

            $addedCount = 0;
            $stmtCart = $db->prepare("
                INSERT INTO keranjang (id_pembeli, id_produk, kuantitas)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE kuantitas = LEAST(kuantitas + VALUES(kuantitas), ?)
            ");

            foreach ($orderProducts as $prod) {
                $stok = (int)$prod['stok'];
                if (
                    $prod['status_produk'] === 'tersedia'
                    && $stok >= 1
                    && (int)$prod['id_penjual'] !== $userId
                ) {
                    $qtyAdd = min(max(1, (int)$prod['kuantitas']), $stok);
                    $stmtCart->execute([$userId, (int)$prod['id_produk'], $qtyAdd, $stok]);
                    $addedCount++;
                }
            }

            if ($addedCount > 0) {
                header("Location: cart.php");
                exit;
            }

            $_SESSION['detail_pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Produk pada pesanan ini sudah tidak tersedia atau stok habis.',
            ];
        } catch (PDOException $e) {
            $_SESSION['detail_pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Gagal menambahkan produk ke keranjang. Silakan coba lagi.',
            ];
        }

        header("Location: detail_pesanan.php?id=" . $orderIdPost);
        exit;
    }
}

// ==========================================================
// MUAT DATA PESANAN AKTUAL DARI DATABASE
// ==========================================================
$orderRow = fetchOrderDetailRow($db, $userId, $requestedOrderId, $isSellerMode);

if (!$orderRow) {
    if ($isSellerMode) {
        header("Location: pengiriman_saya.php");
        exit;
    }
    $_SESSION['pesanan_flash'] = [
        'type'    => 'error',
        'message' => $requestedOrderId > 0
            ? 'Detail pesanan tidak ditemukan atau bukan milik akun kamu.'
            : 'Kamu belum memiliki pesanan untuk ditampilkan.',
    ];
    header("Location: pesanan.php");
    exit;
}

$buyerForPayload = $userRow;
if ($isSellerMode) {
    $stmtBuyer = $db->prepare("SELECT id, nama, email, no_hp, alamat FROM pengguna WHERE id = ? LIMIT 1");
    $stmtBuyer->execute([(int)$orderRow['id_pembeli']]);
    $buyerForPayload = $stmtBuyer->fetch() ?: $userRow;
}

$orderDetail = buildOrderDetailPayload($db, $orderRow, $buyerForPayload);

if (($_GET['download_invoice'] ?? '') === '1') {
    require_once LOOTE_ROOT . '/vendor/autoload.php';

    $invoiceImageToDataUri = static function (?string $relativePath): ?string {
        if ($relativePath === null || trim($relativePath) === '') {
            return null;
        }
        $clean = ltrim(str_replace(['\\', "\0"], ['/', ''], trim($relativePath)), '/');
        $baseDir = realpath(LOOTE_ROOT);
        if ($baseDir === false) {
            return null;
        }
        $fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . $clean);
        if ($fullPath === false || !str_starts_with($fullPath, $baseDir) || !is_file($fullPath)) {
            return null;
        }
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png'         => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => null,
        };
        if ($mime === null) {
            return null;
        }
        $data = @file_get_contents($fullPath);
        return $data !== false ? 'data:' . $mime . ';base64,' . base64_encode($data) : null;
    };

    $invOrderCode = (string)$orderDetail['order_code'];
    $invCreatedTs = strtotime((string)$orderRow['created_at']) ?: time();
    $invCode      = 'INV/' . date('Ymd', $invCreatedTs) . '/' . str_pad((string)$orderDetail['id'], 3, '0', STR_PAD_LEFT);
    $invDate      = formatTanggalPanjangId($invCreatedTs) . ', ' . date('H.i', $invCreatedTs) . ' WIB';
    $invBuyer     = trim((string)($orderDetail['address']['nama_penerima'] ?? '')) ?: 'Pembeli Loot-E';
    $invSeller    = trim((string)($orderDetail['seller_primary'] ?? '')) ?: 'Penjual Loot-E';
    $invPayment   = $orderDetail['payment'];
    $invKurir     = strtoupper(trim((string)($orderDetail['shipping']['courier'] ?? '')) ?: 'REGULER');
    $invDbStatus  = (string)$orderDetail['db_status'];

    $invBadgeText   = 'LUNAS';
    $invBadgeBg     = '#ECFDF5';
    $invBadgeBorder = '#6EE7B7';
    $invBadgeColor  = '#047857';
    $invBadgeSvgInner = '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>';
    if ($invDbStatus === 'menunggu_bayar') {
        $invBadgeText   = 'MENUNGGU PEMBAYARAN';
        $invBadgeBg     = '#FFFBEB';
        $invBadgeBorder = '#FCD34D';
        $invBadgeColor  = '#B45309';
        $invBadgeSvgInner = '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>';
    } elseif ($invDbStatus === 'dibatalkan') {
        $invBadgeText   = 'DIBATALKAN';
        $invBadgeBg     = '#FEF2F2';
        $invBadgeBorder = '#FCA5A5';
        $invBadgeColor  = '#B91C1C';
        $invBadgeSvgInner = '<circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>';
    }
    $invBadgeIconSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="' . $invBadgeColor . '" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' . $invBadgeSvgInner . '</svg>';
    $invBadgeIconUri = 'data:image/svg+xml;base64,' . base64_encode($invBadgeIconSvg);

    $invLogoUri = $invoiceImageToDataUri('assets/logo-no_bg.png');
    $invShieldSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg>';
    $invShieldIconUri = 'data:image/svg+xml;base64,' . base64_encode($invShieldSvg);
    $invRootDir = realpath(LOOTE_ROOT) ?: LOOTE_ROOT;
    $invFontDir = str_replace('\\', '/', $invRootDir . '/assets/fonts');

    ob_start();
?>
    <!DOCTYPE html>
    <html lang="id">

    <head>
        <meta charset="UTF-8">
        <title>Invoice <?= htmlspecialchars($invOrderCode, ENT_QUOTES, 'UTF-8') ?></title>
        <style>
            @font-face {
                font-family: 'Plus Jakarta Sans';
                font-style: normal;
                font-weight: 400;
                src: url('<?= $invFontDir ?>/PlusJakartaSans-Regular.ttf') format('truetype');
            }

            @font-face {
                font-family: 'Plus Jakarta Sans';
                font-style: normal;
                font-weight: 700;
                src: url('<?= $invFontDir ?>/PlusJakartaSans-Bold.ttf') format('truetype');
            }

            @font-face {
                font-family: 'Plus Jakarta Sans';
                font-style: italic;
                font-weight: 400;
                src: url('<?= $invFontDir ?>/PlusJakartaSans-Italic.ttf') format('truetype');
            }

            @page {
                margin: 28px 32px;
            }

            body {
                font-family: 'Plus Jakarta Sans', 'DejaVu Sans', Helvetica, Arial, sans-serif;
                font-size: 11px;
                color: #272727;
                margin: 0;
                padding: 0;
                line-height: 1.45;
            }

            .invoice-card {
                border-radius: 4px;
                padding: 26px 28px;
            }

            table {
                border-collapse: collapse;
                width: 100%;
            }

            .brand-title {
                font-size: 20px;
                font-weight: bold;
                color: #272727;
                letter-spacing: -0.3px;
            }

            .brand-yellow {
                color: #FFC914;
            }

            .brand-tagline {
                font-size: 10px;
                color: #6B7280;
                margin-top: 4px;
            }

            .invoice-heading {
                font-size: 18px;
                font-weight: bold;
                color: #272727;
                letter-spacing: 0.5px;
            }

            .invoice-number {
                font-size: 10.5px;
                color: #6B7280;
                margin-top: 2px;
            }

            .status-badge {
                display: inline-block;
                margin-top: 7px;
                padding: 1px 9px 3px 9px;
                border-radius: 12px;
                font-size: 9px;
                font-weight: bold;
                line-height: 11px;
                letter-spacing: 0.4px;
                white-space: nowrap;
                background-color: <?= $invBadgeBg ?>;
                border: 1px solid <?= $invBadgeBorder ?>;
                color: <?= $invBadgeColor ?>;
            }

            .status-badge-icon {
                width: 10.5px;
                height: 10.5px;
                vertical-align: -2px;
                margin-right: 3.5px;
            }

            .accent-bar {
                height: 3px;
                background-color: #FFC914;
                margin: 18px 0 20px 0;
            }

            .section-label {
                font-size: 9px;
                font-weight: bold;
                color: #6B7280;
                text-transform: uppercase;
                letter-spacing: 0.5px;
                margin-bottom: 4px;
            }

            .party-name {
                font-size: 12.5px;
                font-weight: bold;
                color: #272727;
                margin-bottom: 2px;
            }

            .party-sub {
                font-size: 10px;
                color: #6B7280;
            }

            .divider {
                border-top: 1px solid #E5E7EB;
                margin: 18px 0;
            }

            .meta-label {
                font-size: 9.5px;
                color: #6B7280;
                margin-bottom: 3px;
            }

            .meta-value {
                font-size: 11px;
                font-weight: bold;
                color: #272727;
            }

            .items-table {
                margin-top: 18px;
            }

            .items-table th {
                background-color: #272727;
                color: #FFFFFF;
                font-size: 10px;
                font-weight: bold;
                padding: 9px 10px;
                text-align: left;
            }

            .items-table th.center,
            .items-table td.center {
                text-align: center;
            }

            .items-table th.right,
            .items-table td.right {
                text-align: right;
            }

            .items-table td {
                padding: 11px 10px;
                border-bottom: 1px solid #E5E7EB;
                vertical-align: middle;
            }

            .prod-thumb {
                width: 34px;
                height: 34px;
                object-fit: cover;
                border: 1px solid #E5E7EB;
                border-radius: 3px;
                vertical-align: middle;
            }

            .prod-name {
                font-weight: bold;
                color: #272727;
                font-size: 11px;
            }

            .summary-wrap {
                margin-top: 16px;
            }

            .summary-table td {
                padding: 4px 0;
                font-size: 10.5px;
            }

            .summary-label {
                color: #6B7280;
            }

            .summary-val {
                text-align: right;
                font-weight: bold;
                color: #272727;
            }

            .total-box {
                background-color: #FFC914;
                padding: 10px 14px;
                margin-top: 8px;
            }

            .total-label {
                font-size: 11px;
                font-weight: bold;
                color: #272727;
            }

            .total-val {
                text-align: right;
                font-size: 14px;
                font-weight: bold;
                color: #272727;
            }

            .protection-title {
                font-size: 11px;
                font-weight: bold;
                color: #272727;
                margin-bottom: 2px;
            }

            .protection-desc {
                font-size: 9.5px;
                color: #6B7280;
            }

            .thank-you {
                text-align: center;
                font-style: italic;
                font-size: 10px;
                color: #4B5563;
                margin-top: 22px;
            }
        </style>
    </head>

    <body>
        <div class="invoice-card">
            <table>
                <tr>
                    <td style="width: 55%; vertical-align: top;">
                        <table>
                            <tr>
                                <?php if ($invLogoUri !== null): ?>
                                    <td style="width: 34px; vertical-align: middle; padding-right: 8px;">
                                        <img src="<?= $invLogoUri ?>" alt="Loot-E" style="width: 28px; height: 28px;">
                                    </td>
                                <?php endif; ?>
                                <td style="vertical-align: middle;">
                                    <span class="brand-title">Loot-<span class="brand-yellow">E</span></span>
                                </td>
                            </tr>
                        </table>
                        <div class="brand-tagline">Find Better, Trade Smarter.</div>
                    </td>
                    <td style="width: 45%; text-align: right; vertical-align: top;">
                        <div class="invoice-heading">INVOICE</div>
                        <div class="invoice-number"><?= htmlspecialchars($invCode, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="status-badge"><img class="status-badge-icon" src="<?= $invBadgeIconUri ?>" alt=""><?= htmlspecialchars($invBadgeText, ENT_QUOTES, 'UTF-8') ?></div>
                    </td>
                </tr>
            </table>

            <div class="accent-bar"></div>

            <table>
                <tr>
                    <td style="width: 50%; vertical-align: top; padding-right: 16px; border-right: 1px solid #E5E7EB;">
                        <div class="section-label">DITERBITKAN UNTUK</div>
                        <div class="party-name"><?= htmlspecialchars($invBuyer, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="party-sub">Pembeli Loot-E</div>
                    </td>
                    <td style="width: 50%; vertical-align: top; padding-left: 18px;">
                        <div class="section-label">PENJUAL</div>
                        <div class="party-name"><?= htmlspecialchars($invSeller, ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="party-sub">Mitra Marketplace Loot-E</div>
                    </td>
                </tr>
            </table>

            <div class="divider"></div>

            <table>
                <tr>
                    <td style="width: 34%; vertical-align: top; padding-right: 12px; border-right: 1px solid #E5E7EB;">
                        <div class="meta-label">Nomor Pesanan</div>
                        <div class="meta-value"><?= htmlspecialchars($invOrderCode, ENT_QUOTES, 'UTF-8') ?></div>
                    </td>
                    <td style="width: 38%; vertical-align: top; padding: 0 12px; border-right: 1px solid #E5E7EB;">
                        <div class="meta-label">Tanggal Pembayaran</div>
                        <div class="meta-value"><?= htmlspecialchars($invDate, ENT_QUOTES, 'UTF-8') ?></div>
                    </td>
                    <td style="width: 28%; vertical-align: top; padding-left: 12px;">
                        <div class="meta-label">Metode Pembayaran</div>
                        <div class="meta-value"><?= htmlspecialchars((string)$invPayment['metode_label'], ENT_QUOTES, 'UTF-8') ?></div>
                    </td>
                </tr>
            </table>

            <table class="items-table">
                <thead>
                    <tr>
                        <th style="width: 48%;">Nama Produk</th>
                        <th class="center" style="width: 12%;">Jumlah</th>
                        <th class="right" style="width: 20%;">Harga Satuan</th>
                        <th class="right" style="width: 20%;">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orderDetail['items'] as $invItem): ?>
                        <?php $itemFotoUri = $invoiceImageToDataUri($invItem['foto'] ?? null); ?>
                        <tr>
                            <td>
                                <table>
                                    <tr>
                                        <?php if ($itemFotoUri !== null): ?>
                                            <td style="width: 42px; padding: 0; border: none;">
                                                <img src="<?= $itemFotoUri ?>" alt="" class="prod-thumb">
                                            </td>
                                        <?php endif; ?>
                                        <td style="padding: 0; border: none;">
                                            <span class="prod-name"><?= htmlspecialchars((string)$invItem['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                            <td class="center"><?= (int)$invItem['qty'] ?></td>
                            <td class="right"><?= formatRupiahCompact((int)$invItem['harga']) ?></td>
                            <td class="right"><?= formatRupiahCompact((int)$invItem['subtotal']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <table class="summary-wrap">
                <tr>
                    <td style="width: 48%;"></td>
                    <td style="width: 52%; vertical-align: top;">
                        <table class="summary-table">
                            <tr>
                                <td class="summary-label">Subtotal Produk</td>
                                <td class="summary-val"><?= formatRupiahCompact((int)$invPayment['subtotal']) ?></td>
                            </tr>
                            <tr>
                                <td class="summary-label">Biaya Pengiriman (<?= htmlspecialchars($invKurir, ENT_QUOTES, 'UTF-8') ?>)</td>
                                <td class="summary-val"><?= formatRupiahCompact((int)$invPayment['biaya_pengiriman']) ?></td>
                            </tr>
                            <?php if ((int)$invPayment['biaya_proteksi'] > 0): ?>
                                <tr>
                                    <td class="summary-label">Asuransi &amp; Proteksi</td>
                                    <td class="summary-val"><?= formatRupiahCompact((int)$invPayment['biaya_proteksi']) ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php if ((int)$invPayment['biaya_layanan'] > 0): ?>
                                <tr>
                                    <td class="summary-label">Biaya Layanan</td>
                                    <td class="summary-val"><?= formatRupiahCompact((int)$invPayment['biaya_layanan']) ?></td>
                                </tr>
                            <?php endif; ?>
                        </table>

                        <div class="total-box">
                            <table>
                                <tr>
                                    <td class="total-label">Total Pembayaran</td>
                                    <td class="total-val"><?= formatRupiahCompact((int)$invPayment['total_pembayaran']) ?></td>
                                </tr>
                            </table>
                        </div>
                    </td>
                </tr>
            </table>

            <div class="divider" style="margin-top: 22px;"></div>

            <table>
                <tr>
                    <td style="width: 24px; vertical-align: top; padding-top: 7px; padding-right: 6px;">
                        <img src="<?= $invShieldIconUri ?>" alt="Loot-E Protection" style="width: 18px; height: 18px; display: block;">
                    </td>
                    <td style="vertical-align: top;">
                        <div class="protection-title">Loot-E Protection</div>
                        <div class="protection-desc">Dokumen ini merupakan bukti transaksi elektronik yang diterbitkan oleh Loot-E.</div>
                    </td>
                </tr>
            </table>

            <div class="thank-you">Terima kasih telah bertransaksi melalui Loot-E.</div>
        </div>
    </body>

    </html>
<?php
    $pdfHtml = ob_get_clean();

    $dompdfFontCacheDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'loote_dompdf_fonts';
    if (!is_dir($dompdfFontCacheDir)) {
        @mkdir($dompdfFontCacheDir, 0755, true);
    }

    $dompdfOptions = new \Dompdf\Options();
    $dompdfOptions->set('isRemoteEnabled', false);
    $dompdfOptions->set('chroot', $invRootDir);
    $dompdfOptions->set('tempDir', sys_get_temp_dir());
    $dompdfOptions->set('fontDir', $dompdfFontCacheDir);
    $dompdfOptions->set('fontCache', $dompdfFontCacheDir);
    $dompdfOptions->set('defaultFont', 'Plus Jakarta Sans');

    $dompdf = new \Dompdf\Dompdf($dompdfOptions);
    $dompdf->loadHtml($pdfHtml, 'UTF-8');
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    $pdfFilename = 'Invoice-' . preg_replace('/[^A-Za-z0-9\-_]/', '', $invOrderCode) . '.pdf';
    $dompdf->stream($pdfFilename, ['Attachment' => true]);
    exit;
}

$currentUser = getCurrentUser();
$navActivePage = $isSellerMode ? 'pengiriman_saya' : 'pesanan';

if (!empty($orderDetail['return_request'])) {
    $headerBadgeClass = match ((string)$orderDetail['return_request']['status']) {
        'disetujui' => 'inline-flex items-center gap-1.5 bg-sky-50 border border-sky-200 text-sky-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
        'ditolak'   => 'inline-flex items-center gap-1.5 bg-red-50 border border-red-200 text-red-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
        'selesai'   => 'inline-flex items-center gap-1.5 bg-emerald-50 border border-emerald-200 text-emerald-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
        default     => 'inline-flex items-center gap-1.5 bg-[#FFF8DC] border border-[#F5E09A] text-[#7A5900] text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
    };
} else {
    $headerBadgeClass = match ($orderDetail['status_key']) {
        'dibatalkan'     => 'inline-flex items-center gap-1.5 bg-red-50 border border-red-200 text-red-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
        'tiba_di_tujuan',
        'selesai'        => 'inline-flex items-center gap-1.5 bg-emerald-50 border border-emerald-200 text-emerald-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
        default          => 'inline-flex items-center gap-1.5 bg-[#FFF8DC] border border-[#F5E09A] text-[#7A5900] text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
    };
}

$paymentBadgeClass = match ($orderDetail['payment']['badge']) {
    'DIBATALKAN'  => 'bg-red-50 text-red-700 border border-red-200 text-[10px] font-extrabold uppercase tracking-wide px-2 py-0.5 rounded-[2px]',
    'BELUM BAYAR' => 'bg-amber-50 text-amber-800 border border-amber-200 text-[10px] font-extrabold uppercase tracking-wide px-2 py-0.5 rounded-[2px]',
    default       => 'bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-extrabold uppercase tracking-wide px-2 py-0.5 rounded-[2px]',
};
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Detail Transaksi <?= htmlspecialchars($orderDetail['order_code'], ENT_QUOTES, 'UTF-8') ?> | Loot-E</title>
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

    <!-- Konten Utama -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-10 py-5 sm:py-7">

        <!-- Tombol Kembali ke Pesanan Saya -->
        <div class="mb-2.5">
            <a href="<?= $isSellerMode ? 'pengiriman_saya.php' : 'pesanan.php' ?>" id="btn-back-orders"
                class="inline-flex items-center gap-2 min-h-[40px] px-3 -ml-3 text-xs sm:text-[13px] font-semibold text-gray-600 hover:text-[#272727] rounded-[2px] transition">
                <i class="ph-bold ph-arrow-left text-sm" aria-hidden="true"></i>
                <span><?= $isSellerMode ? 'Kembali ke Pengiriman Saya' : 'Kembali ke Pesanan Saya' ?></span>
            </a>
        </div>

        <!-- Baris Judul Halaman & Download Invoice -->
        <header class="pb-4 border-b border-gray-200/80 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 class="text-xl sm:text-2xl font-extrabold text-[#111827] tracking-tight leading-tight">
                    Detail Transaksi
                </h1>
                <span id="detail-header-status-badge" class="<?= $headerBadgeClass ?>">
                    <i id="detail-header-status-icon" class="ph <?= htmlspecialchars($orderDetail['status_icon'], ENT_QUOTES, 'UTF-8') ?> text-xs" aria-hidden="true"></i>
                    <span id="detail-header-status-text"><?= htmlspecialchars($orderDetail['status_label'], ENT_QUOTES, 'UTF-8') ?></span>
                </span>
            </div>

            <button type="button" id="btn-download-invoice"
                class="inline-flex items-center justify-center gap-1.5 min-h-[38px] bg-white hover:bg-gray-50 active:scale-[0.99] border border-gray-200 text-[#272727] text-xs font-semibold px-3.5 py-2 rounded-[2px] shadow-2xs transition cursor-pointer">
                <i class="ph ph-download-simple text-sm" aria-hidden="true"></i>
                <span>Download Invoice</span>
            </button>
        </header>

        <!-- Stepper Horizontal 4 Tahap Transaksi: Pembayaran, Diproses Penjual, Dikirim, Selesai -->
        <section aria-label="Tahapan transaksi pesanan"
            class="mt-5 bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] px-5 sm:px-8 py-5">

            <!-- Banner Pembatalan (hanya tampil saat status dibatalkan) -->
            <div id="detail-cancelled-banner"
                class="<?= $orderDetail['status_key'] === 'dibatalkan' ? '' : 'hidden ' ?>mb-4 bg-red-50 border border-red-200 px-3.5 py-3 rounded-[2px] flex items-start gap-2.5 text-xs text-red-900">
                <i class="ph-fill ph-x-circle text-base text-red-600 shrink-0 mt-0.5" aria-hidden="true"></i>
                <div class="leading-relaxed">
                    <p class="font-bold text-red-900">Pesanan Dibatalkan</p>
                    <p id="detail-cancelled-desc" class="text-[11px] text-red-800 mt-0.5">
                        <?= htmlspecialchars($orderDetail['status_summary'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>
            </div>

            <?php
            $isCancelled = $orderDetail['status_key'] === 'dibatalkan';
            $isArrivedOrDone = in_array($orderDetail['status_key'], ['tiba_di_tujuan', 'selesai'], true);
            ?>
            <div class="relative">
                <!-- Garis Penghubung Horizontal (Desktop) -->
                <div class="hidden sm:block absolute top-[18px] left-[12.5%] right-[12.5%] h-[2px] bg-gray-200" aria-hidden="true">
                    <div id="detail-stepper-bar"
                        class="h-full <?= $isCancelled ? 'bg-red-400' : 'bg-[#272727]' ?> transition-all duration-300"
                        style="width: <?= number_format((float)$orderDetail['progress_pct'], 4, '.', '') ?>%;"></div>
                </div>

                <ol id="detail-stepper-list" class="relative z-10 grid grid-cols-2 sm:grid-cols-4 gap-y-5 gap-x-2 text-center">
                    <?php foreach ($orderDetail['steps'] as $idx => $step): ?>
                        <?php
                        $stepNum = $idx + 1;
                        $isDone = !$isCancelled && $stepNum < $orderDetail['active_step'];
                        $isActive = !$isCancelled && $stepNum === $orderDetail['active_step'];

                        if ($isCancelled) {
                            $boxClass = $stepNum === 1
                                ? 'bg-red-50 text-red-600 border border-red-200'
                                : 'bg-[#F3F4F6] text-gray-300 border border-gray-200';
                            $labelClass = $stepNum === 1 ? 'text-[11px] font-bold text-red-700' : 'text-[11px] font-medium text-gray-400';
                            $timeClass = 'text-[10px] text-gray-400';
                        } elseif ($isDone) {
                            $boxClass = 'bg-[#272727] text-white border border-[#272727]';
                            $labelClass = 'text-[11px] font-bold text-[#272727]';
                            $timeClass = 'text-[10px] text-gray-400';
                        } elseif ($isActive) {
                            $boxClass = $isArrivedOrDone
                                ? 'bg-emerald-600 text-white border border-emerald-600 shadow-sm'
                                : 'bg-brand-yellow text-[#272727] border border-brand-yellow shadow-sm';
                            $labelClass = 'text-[11px] font-bold text-[#272727]';
                            $timeClass = 'text-[10px] font-semibold text-[#272727]';
                        } else {
                            $boxClass = 'bg-[#F3F4F6] text-gray-400 border border-gray-200';
                            $labelClass = 'text-[11px] font-medium text-gray-400';
                            $timeClass = 'text-[10px] text-gray-400';
                        }
                        ?>
                        <li class="flex flex-col items-center">
                            <div class="w-9 h-9 rounded-lg flex items-center justify-center transition <?= $boxClass ?>">
                                <i class="<?= htmlspecialchars($isCancelled && $stepNum === 1 ? 'ph-bold ph-x-circle' : $step['icon'], ENT_QUOTES, 'UTF-8') ?> text-base" aria-hidden="true"></i>
                            </div>
                            <p class="mt-2 leading-tight <?= $labelClass ?>">
                                <?= htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                            <p class="mt-0.5 tabular-nums <?= $timeClass ?>">
                                <?= htmlspecialchars($isCancelled && $stepNum > 1 ? '-' : $step['time'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        </section>

        <!-- Layout 2 Kolom: Konten Detail (Kiri 8/12) + Panel Status & Pembayaran (Kanan 4/12) -->
        <div class="mt-5 grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- KOLOM KIRI -->
            <div class="lg:col-span-8 space-y-5 min-w-0">

                <!-- 1. Kartu Pengiriman & Pelacakan -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-gray-100">
                        <h2 class="inline-flex items-center gap-2 text-sm font-bold text-[#272727]">
                            <i class="ph-bold ph-truck text-base text-[#272727]" aria-hidden="true"></i>
                            <span>Pengiriman &amp; Pelacakan</span>
                        </h2>
                        <span class="bg-[#F4F5F7] border border-gray-200/80 text-gray-600 text-[10px] font-bold uppercase tracking-wider px-2.5 py-1 rounded-[2px]">
                            <?= htmlspecialchars($orderDetail['shipping']['service_badge'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <!-- Strip Ringkasan Kurir (4 Kolom) -->
                    <div class="mt-4 bg-[#F8F9FA] border border-gray-200/70 px-4 py-3 rounded-[2px] grid grid-cols-2 sm:grid-cols-4 gap-3.5">
                        <div>
                            <p class="text-[10px] font-medium text-gray-500">Kurir Pengiriman</p>
                            <p class="mt-1 inline-flex items-center gap-1 text-xs font-bold text-[#272727]">
                                <span><?= htmlspecialchars($orderDetail['shipping']['courier'], ENT_QUOTES, 'UTF-8') ?></span>
                                <i class="ph ph-check-circle text-xs text-gray-500" aria-hidden="true"></i>
                            </p>
                        </div>

                        <div>
                            <p class="text-[10px] font-medium text-gray-500">Nomor Resi</p>
                            <p class="mt-1 inline-flex items-center gap-1.5 text-xs font-bold text-[#272727] tabular-nums">
                                <span id="detail-resi-text"><?= htmlspecialchars($orderDetail['shipping']['resi'], ENT_QUOTES, 'UTF-8') ?></span>
                                <button type="button" id="btn-copy-resi"
                                    aria-label="Salin nomor resi"
                                    title="Salin nomor resi"
                                    class="text-gray-400 hover:text-[#272727] transition cursor-pointer inline-flex items-center">
                                    <i class="ph ph-copy text-xs" aria-hidden="true"></i>
                                </button>
                            </p>
                        </div>

                        <div>
                            <p class="text-[10px] font-medium text-gray-500">Status Pengiriman</p>
                            <p class="mt-1 inline-flex items-center gap-1.5 text-xs font-bold text-[#272727]">
                                <span id="detail-shipping-dot" class="w-2 h-2 rounded-full <?= htmlspecialchars($orderDetail['shipping']['dot_class'], ENT_QUOTES, 'UTF-8') ?> shrink-0" aria-hidden="true"></span>
                                <span id="detail-shipping-status"><?= htmlspecialchars($orderDetail['shipping']['status_text'], ENT_QUOTES, 'UTF-8') ?></span>
                            </p>
                        </div>

                        <div>
                            <p class="text-[10px] font-medium text-gray-500">Estimasi Tiba</p>
                            <p id="detail-shipping-eta" class="mt-1 text-xs font-bold text-[#272727] tabular-nums">
                                <?= htmlspecialchars($orderDetail['shipping']['eta'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <!-- Timeline Riwayat Pengiriman -->
                    <ol id="detail-checkpoint-list" class="mt-5 relative space-y-4">
                        <?php $cpTotal = count($orderDetail['shipping']['checkpoints']); ?>
                        <?php foreach ($orderDetail['shipping']['checkpoints'] as $cpIdx => $cp): ?>
                            <?php
                            $isLatest = !empty($cp['latest']);
                            $isCancelledItem = !empty($cp['is_cancelled']);
                            ?>
                            <li class="relative pl-6">
                                <?php if ($cpIdx < $cpTotal - 1): ?>
                                    <span class="absolute left-[4.5px] top-3 -bottom-5 w-px bg-gray-200" aria-hidden="true"></span>
                                <?php endif; ?>

                                <span class="absolute left-0 <?= $isCancelledItem ? 'top-3.5 bg-red-600' : ($isLatest ? 'top-3.5 bg-brand-yellow' : 'top-1.5 bg-[#272727]') ?> w-2.5 h-2.5 rounded-full ring-4 ring-white" aria-hidden="true"></span>

                                <?php if ($isLatest): ?>
                                    <div class="<?= $isCancelledItem ? 'bg-red-50 border border-red-200' : 'bg-[#FFFBEB] border border-[#F5E09A]/80' ?> px-3.5 py-3 rounded-[2px]">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <h3 class="text-xs font-bold <?= $isCancelledItem ? 'text-red-900' : 'text-[#272727]' ?>">
                                                    <?= htmlspecialchars($cp['title'], ENT_QUOTES, 'UTF-8') ?>
                                                </h3>
                                                <span class="<?= $isCancelledItem ? 'bg-red-600 text-white' : 'bg-brand-yellow text-[#272727]' ?> text-[9px] font-extrabold uppercase tracking-wide px-1.5 py-0.5 rounded-[2px]">
                                                    <?= $isCancelledItem ? 'Dibatalkan' : 'Terbaru' ?>
                                                </span>
                                            </div>
                                            <time class="text-[10px] font-semibold <?= $isCancelledItem ? 'text-red-700' : 'text-[#8F6900]' ?> tabular-nums">
                                                <?= htmlspecialchars($cp['time'], ENT_QUOTES, 'UTF-8') ?>
                                            </time>
                                        </div>
                                        <p class="mt-1 text-[11px] <?= $isCancelledItem ? 'text-red-800' : 'text-gray-600' ?> leading-relaxed">
                                            <?= htmlspecialchars($cp['desc'], ENT_QUOTES, 'UTF-8') ?>
                                        </p>
                                    </div>
                                <?php else: ?>
                                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                                        <h3 class="text-xs font-bold text-[#272727]">
                                            <?= htmlspecialchars($cp['title'], ENT_QUOTES, 'UTF-8') ?>
                                        </h3>
                                        <time class="text-[10px] text-gray-500 tabular-nums shrink-0">
                                            <?= htmlspecialchars($cp['time'], ENT_QUOTES, 'UTF-8') ?>
                                        </time>
                                    </div>
                                    <p class="mt-0.5 text-[11px] text-gray-500 leading-relaxed">
                                        <?= htmlspecialchars($cp['desc'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </article>

                <!-- 2. Kartu Produk yang Dipesan -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-gray-100">
                        <h2 class="inline-flex items-center gap-2 text-sm font-bold text-[#272727]">
                            <i class="ph-bold ph-package text-base text-[#272727]" aria-hidden="true"></i>
                            <span>Produk yang Dipesan</span>
                        </h2>

                        <div class="flex items-center gap-1.5">
                            <span class="bg-[#F4F5F7] border border-gray-200/80 text-gray-600 text-[10px] font-bold px-2.5 py-1 rounded-[2px] tabular-nums">
                                <?= (int)$orderDetail['total_macam'] ?> Macam Barang
                            </span>
                            <span class="bg-[#F4F5F7] border border-gray-200/80 text-[#272727] text-[10px] font-bold px-2.5 py-1 rounded-[2px] tabular-nums">
                                Total <?= (int)$orderDetail['total_unit'] ?> Unit
                            </span>
                        </div>
                    </div>

                    <div class="divide-y divide-gray-100">
                        <?php foreach ($orderDetail['items'] as $item): ?>
                            <?php
                            $condBadgeClass = !empty($item['is_baru'])
                                ? 'bg-brand-yellow text-[#272727]'
                                : 'bg-[#272727] text-white';
                            ?>
                            <div class="py-4 last:pb-1 flex items-start sm:items-center justify-between gap-3 sm:gap-4">
                                <div class="flex items-start sm:items-center gap-3.5 min-w-0">
                                    <!-- Thumbnail Produk (Fallback Ikon Kategori) -->
                                    <a href="detail_produk.php?id=<?= (int)$item['id_produk'] ?>"
                                        aria-label="Lihat produk <?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-16 h-16 shrink-0 bg-[#F4F5F7] border border-gray-200/80 rounded-[2px] flex flex-col items-center justify-center p-1.5 overflow-hidden hover:border-gray-300 transition">
                                        <?php if (!empty($item['foto'])): ?>
                                            <img src="<?= htmlspecialchars($item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                alt="<?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                                width="64" height="64"
                                                class="w-full h-full object-contain" />
                                        <?php else: ?>
                                            <i class="ph <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> text-2xl text-gray-500" aria-hidden="true"></i>
                                        <?php endif; ?>
                                    </a>

                                    <!-- Informasi Produk -->
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="inline-block text-[10px] font-bold px-2 py-0.5 rounded-[2px] leading-tight <?= $condBadgeClass ?>">
                                                <?= htmlspecialchars($item['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span class="inline-flex items-center gap-1 text-[11px] text-gray-500">
                                                <span>Toko:</span>
                                                <strong class="font-semibold text-[#272727]">
                                                    <?= htmlspecialchars($item['toko'], ENT_QUOTES, 'UTF-8') ?>
                                                </strong>
                                                <?php if (!empty($item['is_verified'])): ?>
                                                    <i class="ph ph-check-circle text-xs text-gray-500" aria-hidden="true"></i>
                                                <?php endif; ?>
                                            </span>
                                        </div>

                                        <h3 class="mt-1 text-xs sm:text-sm font-bold text-[#272727] leading-snug">
                                            <a href="detail_produk.php?id=<?= (int)$item['id_produk'] ?>" class="hover:underline">
                                                <?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>
                                            </a>
                                        </h3>

                                        <p class="mt-0.5 text-[11px] text-gray-500 tabular-nums">
                                            <?= (int)$item['qty'] ?> barang &times; <?= htmlspecialchars(formatRupiahCompact((int)$item['harga']), ENT_QUOTES, 'UTF-8') ?>
                                            <span aria-hidden="true" class="mx-1 text-gray-300">&bull;</span>
                                            <span><?= htmlspecialchars($item['kategori'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </p>
                                    </div>
                                </div>

                                <!-- Subtotal Item -->
                                <div class="text-right shrink-0">
                                    <span class="text-sm font-extrabold text-[#272727] tabular-nums">
                                        <?= htmlspecialchars(formatRupiahCompact((int)$item['subtotal']), ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </article>

                <!-- 3. Kartu Alamat Pengiriman -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex items-center justify-between gap-2 pb-3.5 border-b border-gray-100">
                        <h2 class="inline-flex items-center gap-2 text-sm font-bold text-[#272727]">
                            <i class="ph-bold ph-map-pin text-base text-[#272727]" aria-hidden="true"></i>
                            <span>Alamat Pengiriman</span>
                        </h2>
                        <span class="bg-[#272727] text-white text-[10px] font-bold px-2.5 py-1 rounded-[2px]">
                            <?= htmlspecialchars($orderDetail['address']['badge'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <div class="pt-4 space-y-2.5">
                        <p class="text-xs sm:text-[13px] font-bold text-[#272727]">
                            <?= htmlspecialchars($orderDetail['address']['nama_penerima'], ENT_QUOTES, 'UTF-8') ?>
                            <?php if ($orderDetail['address']['telepon'] !== ''): ?>
                                <span class="font-medium text-gray-500 ml-1 tabular-nums">
                                    (<?= htmlspecialchars($orderDetail['address']['telepon'], ENT_QUOTES, 'UTF-8') ?>)
                                </span>
                            <?php endif; ?>
                        </p>

                        <p class="text-xs text-gray-600 leading-relaxed">
                            <?= htmlspecialchars($orderDetail['address']['alamat_lengkap'], ENT_QUOTES, 'UTF-8') ?>
                        </p>

                        <?php if ($orderDetail['address']['patokan'] !== ''): ?>
                            <div class="bg-[#F8F9FA] border border-gray-200/70 px-3 py-2 rounded-[2px] flex items-center gap-2 text-[11px] text-gray-600">
                                <i class="ph ph-info text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                <span>
                                    <strong class="font-bold text-[#272727]">Patokan:</strong>
                                    <?= htmlspecialchars($orderDetail['address']['patokan'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                        <?php endif; ?>

                        <p class="pt-1 text-[11px] text-gray-500">
                            Layanan Kurir:
                            <strong class="font-semibold text-[#272727]">
                                <?= htmlspecialchars($orderDetail['shipping']['courier_detail'], ENT_QUOTES, 'UTF-8') ?>
                            </strong>
                            <span aria-hidden="true" class="mx-1.5 text-gray-300">&bull;</span>
                            Ongkos Kirim <?= htmlspecialchars(formatRupiahCompact((int)$orderDetail['payment']['biaya_pengiriman']), ENT_QUOTES, 'UTF-8') ?>
                            <span aria-hidden="true" class="mx-1.5 text-gray-300">&bull;</span>
                            Asuransi Pengiriman Aktif
                        </p>
                    </div>
                </article>
            </div>

            <!-- KOLOM KANAN -->
            <aside class="lg:col-span-4 space-y-4 min-w-0" aria-label="Status dan rincian pembayaran">

                <!-- 1. Kartu Status Pesanan & Aksi -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex items-start gap-3">
                        <div id="detail-status-icon-wrap"
                            class="w-9 h-9 rounded-full <?= $orderDetail['status_key'] === 'dibatalkan' ? 'bg-red-50 border border-red-200 text-red-600' : (in_array($orderDetail['status_key'], ['tiba_di_tujuan', 'selesai'], true) ? 'bg-emerald-50 border border-emerald-200 text-emerald-700' : 'bg-[#FFF8DC] border border-[#F5E09A] text-[#8F6900]') ?> flex items-center justify-center shrink-0">
                            <i id="detail-status-card-icon" class="ph-bold <?= htmlspecialchars($orderDetail['status_icon'], ENT_QUOTES, 'UTF-8') ?> text-base" aria-hidden="true"></i>
                        </div>
                        <div class="min-w-0">
                            <h2 class="text-xs sm:text-[13px] font-bold text-[#272727] leading-snug">
                                Status Pesanan
                            </h2>
                            <p id="detail-status-summary" class="mt-0.5 text-[11px] text-gray-500 leading-relaxed">
                                <?= htmlspecialchars($orderDetail['status_summary'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <div id="detail-status-actions" class="mt-4 space-y-2.5">
                        <?php if ($isSellerMode): ?>
                            <?php if (in_array($orderDetail['status_key'], ['dikirim', 'tiba_di_tujuan'], true)): ?>
                                <a href="lacak_pesanan.php?id=<?= (int)$orderDetail['id'] ?>&role=seller"
                                    class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                    <i class="ph-bold ph-truck text-sm" aria-hidden="true"></i>
                                    <span>Lacak Pengiriman</span>
                                </a>
                            <?php endif; ?>
                            <a href="pengiriman_saya.php"
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph-bold ph-arrow-left text-sm" aria-hidden="true"></i>
                                <span>Kembali ke Pengiriman Saya</span>
                            </a>
                        <?php elseif (!empty($orderDetail['return_request'])): ?>
                            <?php $retStatusAction = (string)$orderDetail['return_request']['status']; ?>
                            <?php if ($retStatusAction === 'ditolak' && $orderDetail['db_status'] === 'dikirim'): ?>
                                <button type="button" id="btn-open-receive-modal"
                                    class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                    <i class="ph-bold ph-check-circle text-sm" aria-hidden="true"></i>
                                    <span>Terima Pesanan</span>
                                </button>
                            <?php endif; ?>
                            <button type="button" data-open-return-status
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph ph-clock-counter-clockwise text-sm" aria-hidden="true"></i>
                                <span>Lihat Status Pengembalian</span>
                            </button>
                            <?php if ($retStatusAction === 'selesai'): ?>
                                <form method="POST" action="detail_pesanan.php?id=<?= (int)$orderDetail['id'] ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                    <input type="hidden" name="action" value="beli_lagi" />
                                    <input type="hidden" name="order_id" value="<?= (int)$orderDetail['id'] ?>" />
                                    <button type="submit"
                                        class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                        <i class="ph ph-shopping-cart-simple text-sm" aria-hidden="true"></i>
                                        <span>Beli Lagi</span>
                                    </button>
                                </form>
                            <?php endif; ?>
                        <?php elseif ($orderDetail['status_key'] === 'tiba_di_tujuan'): ?>
                            <button type="button" id="btn-open-receive-modal"
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph-bold ph-check-circle text-sm" aria-hidden="true"></i>
                                <span>Terima Pesanan</span>
                            </button>
                            <a href="aju_pengembalian.php?id=<?= (int)$orderDetail['id'] ?>"
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-red-50 active:scale-[0.99] text-red-700 border border-red-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph ph-arrow-u-up-left text-sm" aria-hidden="true"></i>
                                <span>Ajukan Pengembalian</span>
                            </a>
                            <a href="lacak_pesanan.php?id=<?= (int)$orderDetail['id'] ?>"
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph-bold ph-truck text-sm" aria-hidden="true"></i>
                                <span>Lacak Pengiriman</span>
                            </a>
                        <?php elseif ($orderDetail['status_key'] === 'selesai'): ?>
                            <?php $detailRevSummary = $orderDetail['review_summary']; ?>
                            <?php if (!empty($detailRevSummary['all_reviewed'])): ?>
                                <div class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-[#FFFBEB] border border-amber-200 text-[#92400E] text-xs font-bold px-4 py-2.5 rounded-[2px]">
                                    <i class="ph-fill ph-star text-[#FFC914] text-sm" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars((string)$detailRevSummary['badge_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            <?php else: ?>
                                <button type="button" data-action-review
                                    class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                    <i class="ph-bold ph-star text-sm" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars((string)$detailRevSummary['button_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                </button>
                            <?php endif; ?>
                            <form method="POST" action="detail_pesanan.php?id=<?= (int)$orderDetail['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                <input type="hidden" name="action" value="beli_lagi" />
                                <input type="hidden" name="order_id" value="<?= (int)$orderDetail['id'] ?>" />
                                <button type="submit"
                                    class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                    <i class="ph ph-shopping-cart-simple text-sm" aria-hidden="true"></i>
                                    <span>Beli Lagi</span>
                                </button>
                            </form>
                        <?php elseif ($orderDetail['status_key'] === 'dibatalkan'): ?>
                            <form method="POST" action="detail_pesanan.php?id=<?= (int)$orderDetail['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                <input type="hidden" name="action" value="beli_lagi" />
                                <input type="hidden" name="order_id" value="<?= (int)$orderDetail['id'] ?>" />
                                <button type="submit"
                                    class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                    <i class="ph ph-shopping-cart-simple text-sm" aria-hidden="true"></i>
                                    <span>Beli Lagi</span>
                                </button>
                            </form>
                        <?php else: ?>
                            <a href="lacak_pesanan.php?id=<?= (int)$orderDetail['id'] ?>"
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph-bold ph-truck text-sm" aria-hidden="true"></i>
                                <span>Lacak Pengiriman</span>
                            </a>
                        <?php endif; ?>

                        <?php if (!$isSellerMode): ?>
                            <?php
                            $sellerChatQuery = [];
                            if (!empty($orderDetail['seller_primary_id'])) {
                                $sellerChatQuery['seller_id'] = (int)$orderDetail['seller_primary_id'];
                            }
                            if (!empty($orderDetail['primary_product_id'])) {
                                $sellerChatQuery['product_id'] = (int)$orderDetail['primary_product_id'];
                            }
                            $sellerChatHref = 'chat.php' . (!empty($sellerChatQuery) ? '?' . http_build_query($sellerChatQuery) : '');
                            ?>
                            <a href="<?= htmlspecialchars($sellerChatHref, ENT_QUOTES, 'UTF-8') ?>" id="btn-contact-seller"
                                class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer">
                                <i class="ph-bold ph-chat-centered-text text-sm" aria-hidden="true"></i>
                                <span>Hubungi Penjual</span>
                            </a>
                        <?php endif; ?>
                    </div>

                    <div class="mt-3.5 pt-3 border-t border-gray-100">
                        <a href="help.php" id="btn-report-issue"
                            class="inline-flex items-center gap-1.5 text-[11px] font-medium text-gray-500 hover:text-red-600 transition">
                            <i class="ph ph-flag text-xs" aria-hidden="true"></i>
                            <span>Laporkan Masalah Pesanan</span>
                        </a>
                    </div>

                    <div id="detail-review-note"
                        class="<?= in_array($orderDetail['status_key'], ['selesai', 'dibatalkan'], true) ? 'hidden ' : '' ?>mt-3 bg-[#F8F9FA] border border-gray-200/70 px-3 py-2.5 rounded-[2px] text-[10px] text-gray-500 leading-relaxed">
                        * Tombol Beri Ulasan akan aktif setelah pesanan diterima dan dikonfirmasi selesai.
                    </div>
                </article>

                <!-- 2. Kartu Rincian Pembayaran -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex items-center justify-between gap-2 pb-3.5 border-b border-gray-100">
                        <h2 class="text-xs sm:text-[13px] font-bold text-[#272727]">
                            Rincian Pembayaran
                        </h2>
                        <span class="<?= $paymentBadgeClass ?>">
                            <?= htmlspecialchars($orderDetail['payment']['badge'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <dl class="py-3.5 space-y-2 text-xs border-b border-gray-100">
                        <div class="flex items-center justify-between gap-2">
                            <dt class="text-gray-500">Subtotal Produk (<?= (int)$orderDetail['total_unit'] ?> Item)</dt>
                            <dd class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiahCompact((int)$orderDetail['payment']['subtotal']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <dt class="text-gray-500">Biaya Pengiriman (<?= htmlspecialchars($orderDetail['shipping']['courier'], ENT_QUOTES, 'UTF-8') ?>)</dt>
                            <dd class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiahCompact((int)$orderDetail['payment']['biaya_pengiriman']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <dt class="inline-flex items-center gap-1 text-gray-500">
                                <span>Asuransi Pengiriman &amp; Proteksi</span>
                                <i class="ph ph-shield-check text-xs text-gray-400" aria-hidden="true"></i>
                            </dt>
                            <dd class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiahCompact((int)$orderDetail['payment']['biaya_proteksi']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-2">
                            <dt class="text-gray-500">Biaya Layanan</dt>
                            <dd class="font-semibold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiahCompact((int)$orderDetail['payment']['biaya_layanan']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>
                    </dl>

                    <div class="pt-3.5 pb-4 flex items-baseline justify-between gap-2">
                        <span class="text-xs font-bold text-[#272727]">Total Pembayaran</span>
                        <span class="text-lg font-extrabold text-[#111827] tabular-nums tracking-tight">
                            <?= htmlspecialchars(formatRupiahCompact((int)$orderDetail['payment']['total_pembayaran']), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <div class="bg-[#F8F9FA] border border-gray-200/70 px-3.5 py-2.5 rounded-[2px] flex items-center justify-between gap-2.5">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <div class="w-7 h-7 bg-white border border-gray-200 rounded-[2px] flex items-center justify-center text-[#272727] shrink-0">
                                <i class="ph <?= htmlspecialchars($orderDetail['payment']['metode_icon'], ENT_QUOTES, 'UTF-8') ?> text-sm" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0">
                                <p class="text-[11px] font-bold text-[#272727] leading-tight truncate">
                                    <?= htmlspecialchars($orderDetail['payment']['metode_label'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-[10px] text-gray-500 mt-0.5 tabular-nums">
                                    <?= htmlspecialchars($orderDetail['payment']['metode_waktu'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                        </div>
                        <i class="ph-fill <?= $orderDetail['status_key'] === 'dibatalkan' ? 'ph-x-circle text-red-600' : ($orderDetail['status_key'] === 'menunggu_pembayaran' ? 'ph-clock text-amber-500' : 'ph-check-circle text-emerald-600') ?> text-base shrink-0" aria-hidden="true"></i>
                    </div>
                </article>

                <!-- 3. Kartu Rekber Loot-E Protection -->
                <article class="bg-[#FFFBEB] border border-[#F3E2A2] p-4 sm:p-5 rounded-[2px]">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="inline-flex items-center gap-1.5 text-xs font-bold text-[#272727]">
                            <i class="ph-bold ph-shield-check text-base text-[#272727]" aria-hidden="true"></i>
                            <span>Rekber Loot-E Protection</span>
                        </h2>
                        <span class="bg-brand-yellow text-[#272727] text-[9px] font-extrabold uppercase tracking-wide px-2 py-0.5 rounded-[2px]">
                            Aman
                        </span>
                    </div>

                    <p class="mt-2 text-[11px] text-gray-600 leading-relaxed">
                        Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                    </p>

                    <div class="mt-3 grid grid-cols-2 gap-2">
                        <div class="bg-white/90 border border-[#F3E2A2] px-2.5 py-2 rounded-[2px] flex items-center gap-1.5 text-[10px] font-bold text-[#272727]">
                            <i class="ph ph-lock-simple text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                            <span class="leading-tight">Garansi Uang Kembali</span>
                        </div>
                        <div class="bg-white/90 border border-[#F3E2A2] px-2.5 py-2 rounded-[2px] flex items-center gap-1.5 text-[10px] font-bold text-[#272727]">
                            <i class="ph ph-shield-check text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                            <span class="leading-tight">Cek Fisik 2x24 Jam</span>
                        </div>
                    </div>
                </article>
            </aside>
        </div>
    </main>

    <!-- Modal Konfirmasi Terima Pesanan (sama seperti pesanan.php) -->
    <dialog id="confirm-receive-modal"
        aria-labelledby="receive-modal-title"
        class="bg-white border border-gray-200 p-0 max-w-md w-[calc(100%-2rem)] shadow-2xl m-auto overflow-hidden backdrop:bg-[#272727]/60">
        <div class="h-1 bg-brand-yellow" aria-hidden="true"></div>
        <div class="p-6">
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700 flex items-center justify-center shrink-0">
                        <i class="ph-bold ph-package text-xl" aria-hidden="true"></i>
                    </div>
                    <div>
                        <h2 id="receive-modal-title" class="text-base font-extrabold text-[#272727]">
                            Terima Pesanan?
                        </h2>
                        <p class="text-xs font-semibold text-gray-500 mt-0.5 tabular-nums">
                            Order ID: <?= htmlspecialchars($orderDetail['order_code'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                </div>
                <button type="button" id="btn-receive-close-x"
                    aria-label="Tutup dialog konfirmasi"
                    class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition cursor-pointer">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>

            <div class="mt-4 bg-[#FFFDF5] border border-amber-200/80 p-3.5 text-xs text-gray-700 leading-relaxed space-y-1.5">
                <p class="font-bold text-[#272727]">
                    <?= htmlspecialchars($orderDetail['primary_product_name'], ENT_QUOTES, 'UTF-8') ?>
                </p>
                <p>
                    Pastikan kamu sudah menerima paket dan memeriksa kondisi fisik serta fungsi barang secara menyeluruh (disarankan disertai video unboxing).
                </p>
                <p class="text-amber-900 font-medium">
                    Setelah pesanan diterima, dana Rekber Loot-E akan diteruskan ke penjual dan pengajuan pengembalian tidak dapat dilakukan lagi.
                </p>
            </div>

            <form method="POST" action="detail_pesanan.php?id=<?= (int)$orderDetail['id'] ?>" class="mt-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="terima_pesanan" />
                <input type="hidden" name="order_id" value="<?= (int)$orderDetail['id'] ?>" />

                <label class="flex items-start gap-2.5 text-xs text-gray-700 cursor-pointer select-none py-1">
                    <input type="checkbox" id="receive-check-confirm"
                        class="mt-0.5 w-4 h-4 accent-[#FFC914] border-gray-300 cursor-pointer shrink-0" />
                    <span class="leading-relaxed">
                        Saya sudah menerima paket dan memastikan barang dalam kondisi sesuai pesanan.
                    </span>
                </label>

                <div class="mt-5 flex flex-col-reverse sm:flex-row gap-2.5">
                    <button type="button" id="btn-receive-cancel"
                        class="sm:w-28 min-h-[44px] border border-gray-300 hover:bg-gray-50 text-gray-700 font-semibold text-xs py-2.5 px-4 transition cursor-pointer">
                        Batal
                    </button>
                    <button type="submit" id="btn-receive-submit" disabled
                        class="flex-1 min-h-[44px] bg-brand-yellow hover:bg-yellow-400 active:bg-yellow-500 disabled:opacity-50 disabled:cursor-not-allowed text-[#272727] font-bold text-xs sm:text-sm py-2.5 px-4 transition shadow-2xs cursor-pointer">
                        Ya, Terima Pesanan
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <?php if (!empty($orderDetail['return_request'])): ?>
        <?php
        $retReq       = $orderDetail['return_request'];
        $retStatus    = (string)$retReq['status'];
        $retAlasanTlk = (string)$retReq['alasan_tolak'];
        $retStatusUi  = [
            'menunggu_tinjauan' => [
                'label'       => 'Menunggu Tinjauan',
                'badgeClass'  => 'bg-[#FEF3C7] text-[#92400E]',
                'bannerClass' => 'bg-[#FEF6D8] border-[#FDE68A]',
                'iconClass'   => 'ph ph-clock text-[#92400E]',
                'title'       => 'Menunggu tanggapan penjual',
                'desc'        => 'Penjual sedang memeriksa alasan dan bukti pengembalian yang kamu kirim.',
            ],
            'disetujui' => [
                'label'       => 'Disetujui',
                'badgeClass'  => 'bg-emerald-50 text-[#158055]',
                'bannerClass' => 'bg-emerald-50 border-emerald-200',
                'iconClass'   => 'ph ph-check-circle text-[#158055]',
                'title'       => 'Pengajuan pengembalian disetujui',
                'desc'        => 'Penjual telah menyetujui pengajuan retur kamu. Silakan kirim barang retur sesuai instruksi.',
            ],
            'ditolak' => [
                'label'       => 'Ditolak',
                'badgeClass'  => 'bg-red-50 text-[#B91C1C]',
                'bannerClass' => 'bg-red-50 border-red-200',
                'iconClass'   => 'ph ph-x-circle text-[#B91C1C]',
                'title'       => 'Pengajuan pengembalian ditolak',
                'desc'        => 'Penjual menolak permintaan pengembalian barang yang kamu ajukan.',
            ],
            'selesai' => [
                'label'       => 'Selesai',
                'badgeClass'  => 'bg-emerald-50 text-[#158055]',
                'bannerClass' => 'bg-emerald-50 border-emerald-200',
                'iconClass'   => 'ph ph-check-circle text-[#158055]',
                'title'       => 'Pengembalian selesai',
                'desc'        => 'Barang retur telah diterima penjual dan dana pengembalian telah diproses.',
            ],
        ][$retStatus] ?? [
            'label'       => 'Menunggu Tinjauan',
            'badgeClass'  => 'bg-[#FEF3C7] text-[#92400E]',
            'bannerClass' => 'bg-[#FEF6D8] border-[#FDE68A]',
            'iconClass'   => 'ph ph-clock text-[#92400E]',
            'title'       => 'Menunggu tanggapan penjual',
            'desc'        => 'Penjual sedang memeriksa alasan dan bukti pengembalian yang kamu kirim.',
        ];
        ?>
        <style>
            #modal-status-pengembalian::backdrop {
                background: rgba(24, 24, 27, 0.5);
                backdrop-filter: blur(2px);
            }
        </style>
        <dialog id="modal-status-pengembalian"
            aria-labelledby="modal-return-status-title"
            class="p-0 bg-transparent max-w-[500px] w-[calc(100%-2rem)] m-auto overflow-visible">
            <div class="bg-white rounded-[2px] shadow-[0_12px_32px_rgba(0,0,0,0.16)] p-6 text-left max-h-[90vh] overflow-y-auto">
                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 id="modal-return-status-title" class="text-lg font-bold text-[#272727] tracking-tight leading-snug">
                                Status Pengembalian
                            </h2>
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-[2px] text-[11px] font-semibold <?= htmlspecialchars($retStatusUi['badgeClass'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($retStatusUi['label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <p class="text-xs text-[#6B7280] mt-1">
                            <?= htmlspecialchars((string)$retReq['kode'], ENT_QUOTES, 'UTF-8') ?> &bull; Diajukan <?= htmlspecialchars((string)$retReq['created_at_formatted'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                    <button type="button" data-close-return-status
                        aria-label="Tutup modal status pengembalian"
                        class="w-8 h-8 -mr-2 -mt-1 flex items-center justify-center text-[#52525B] hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition shrink-0 cursor-pointer">
                        <i class="ph ph-x text-lg" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="mt-4 rounded-[2px] border px-4 py-3.5 <?= htmlspecialchars($retStatusUi['bannerClass'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="flex items-start gap-2.5">
                        <i class="<?= htmlspecialchars($retStatusUi['iconClass'], ENT_QUOTES, 'UTF-8') ?> text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <p class="text-xs sm:text-[13px] font-bold text-[#272727] leading-snug">
                                <?= htmlspecialchars($retStatusUi['title'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                            <p class="text-xs text-[#52525B] mt-0.5 leading-relaxed">
                                <?= htmlspecialchars($retStatusUi['desc'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <?php if ($retStatus === 'ditolak' && $retAlasanTlk !== ''): ?>
                        <div class="mt-3 pt-3 border-t border-red-200/80 pl-7">
                            <p class="text-[11px] font-bold text-[#991B1B]">Alasan Penolakan dari Penjual:</p>
                            <p class="text-xs text-[#7F1D1D] mt-0.5 leading-relaxed">
                                <?= htmlspecialchars($retAlasanTlk, ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="mt-4 border border-gray-200 rounded-[2px] p-4 space-y-3 text-xs">
                    <div class="flex items-center justify-between gap-3 pb-2.5 border-b border-gray-100">
                        <span class="text-[#6B7280]">Estimasi Pengembalian Dana</span>
                        <span class="text-sm font-extrabold text-[#272727] tabular-nums">
                            <?= htmlspecialchars(formatRupiah((int)$retReq['estimasi_dana']), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <div>
                        <span class="block text-[11px] text-[#6B7280]">Alasan Pengembalian</span>
                        <span class="block font-semibold text-[#272727] mt-0.5">
                            <?= htmlspecialchars((string)$retReq['alasan'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <div>
                        <span class="block text-[11px] text-[#6B7280]">Deskripsi Keluhan</span>
                        <p class="text-[#374151] mt-0.5 leading-relaxed">
                            <?= htmlspecialchars((string)$retReq['deskripsi'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                    <div class="pt-2 border-t border-gray-100 flex items-center justify-between text-[11px] text-[#6B7280]">
                        <span class="inline-flex items-center gap-1.5">
                            <i class="ph ph-image text-sm text-[#52525B]" aria-hidden="true"></i>
                            <span><?= (int)$retReq['jumlah_bukti'] ?> file bukti terlampir</span>
                        </span>
                        <a href="aju_pengembalian.php?id=<?= (int)$orderDetail['id'] ?>"
                            class="font-semibold text-[#272727] underline underline-offset-2 hover:text-black transition">
                            Lihat Detail &amp; Bukti
                        </a>
                    </div>
                </div>

                <div class="mt-5 flex items-center justify-end">
                    <button type="button" data-close-return-status
                        class="w-full sm:w-auto min-h-[42px] px-6 py-2.5 bg-[#272727] hover:bg-black active:scale-[0.99] text-white text-xs font-bold rounded-[2px] transition cursor-pointer">
                        Tutup
                    </button>
                </div>
            </div>
        </dialog>
    <?php endif; ?>

    <?php require_once 'components/modal_ulasan.php'; ?>
    <?php require_once 'components/modal_invoice.php'; ?>

    <!-- Toast Notifikasi -->
    <div id="detail-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <!-- Footer & Help FAB -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            let currentDetail = <?= json_encode($orderDetail, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const csrfToken = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;
            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const DEMO_SHIP_DELAY_MS = 12000;
            const DEMO_ARRIVE_DELAY_MS = 15000;

            let toastTimer = null;
            let demoShipTimer = null;
            let demoArriveTimer = null;

            const el = {
                headerBadge: document.getElementById('detail-header-status-badge'),
                headerIcon: document.getElementById('detail-header-status-icon'),
                headerText: document.getElementById('detail-header-status-text'),
                cancelledBanner: document.getElementById('detail-cancelled-banner'),
                cancelledDesc: document.getElementById('detail-cancelled-desc'),
                stepperBar: document.getElementById('detail-stepper-bar'),
                stepperList: document.getElementById('detail-stepper-list'),
                resiText: document.getElementById('detail-resi-text'),
                copyResiBtn: document.getElementById('btn-copy-resi'),
                shippingDot: document.getElementById('detail-shipping-dot'),
                shippingStatus: document.getElementById('detail-shipping-status'),
                shippingEta: document.getElementById('detail-shipping-eta'),
                checkpointList: document.getElementById('detail-checkpoint-list'),
                statusIconWrap: document.getElementById('detail-status-icon-wrap'),
                statusCardIcon: document.getElementById('detail-status-card-icon'),
                statusSummary: document.getElementById('detail-status-summary'),
                statusActions: document.getElementById('detail-status-actions'),
                reviewNote: document.getElementById('detail-review-note'),
                downloadBtn: document.getElementById('btn-download-invoice'),
                reportBtn: document.getElementById('btn-report-issue'),
                receiveModal: document.getElementById('confirm-receive-modal'),
                receiveCheck: document.getElementById('receive-check-confirm'),
                receiveSubmit: document.getElementById('btn-receive-submit'),
                receiveCancel: document.getElementById('btn-receive-cancel'),
                receiveCloseX: document.getElementById('btn-receive-close-x'),
                toast: document.getElementById('detail-toast')
            };

            function clearDemoTimers() {
                if (demoShipTimer) {
                    clearTimeout(demoShipTimer);
                    demoShipTimer = null;
                }
                if (demoArriveTimer) {
                    clearTimeout(demoArriveTimer);
                    demoArriveTimer = null;
                }
            }

            function showToast(message, type) {
                if (!el.toast || !message) return;
                el.toast.textContent = message;
                el.toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500', 'border-emerald-500');
                if (type === 'error') {
                    el.toast.classList.add('border-red-500');
                } else if (type === 'success') {
                    el.toast.classList.add('border-emerald-500');
                } else {
                    el.toast.classList.add('border-brand-yellow');
                }
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    el.toast.classList.add('hidden');
                }, 4000);
            }

            function openReceiveModal() {
                if (!el.receiveModal) return;
                if (el.receiveCheck) el.receiveCheck.checked = false;
                if (el.receiveSubmit) el.receiveSubmit.disabled = true;
                if (typeof el.receiveModal.showModal === 'function' && !el.receiveModal.open) {
                    el.receiveModal.showModal();
                }
            }

            function closeReceiveModal() {
                if (el.receiveModal && el.receiveModal.open) {
                    el.receiveModal.close();
                }
            }

            if (el.receiveCheck && el.receiveSubmit) {
                el.receiveCheck.addEventListener('change', function() {
                    el.receiveSubmit.disabled = !el.receiveCheck.checked;
                });
            }
            if (el.receiveCancel) el.receiveCancel.addEventListener('click', closeReceiveModal);
            if (el.receiveCloseX) el.receiveCloseX.addEventListener('click', closeReceiveModal);
            if (el.receiveModal) {
                el.receiveModal.addEventListener('click', function(e) {
                    if (e.target === el.receiveModal) closeReceiveModal();
                });
            }

            function renderDetailState(detail) {
                if (!detail) return;
                currentDetail = detail;

                const isCancelled = detail.status_key === 'dibatalkan';
                const isGreen = detail.status_key === 'tiba_di_tujuan' || detail.status_key === 'selesai';

                if (el.headerBadge) {
                    el.headerBadge.className = isCancelled ?
                        'inline-flex items-center gap-1.5 bg-red-50 border border-red-200 text-red-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none' :
                        (isGreen ?
                            'inline-flex items-center gap-1.5 bg-emerald-50 border border-emerald-200 text-emerald-700 text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none' :
                            'inline-flex items-center gap-1.5 bg-[#FFF8DC] border border-[#F5E09A] text-[#7A5900] text-[11px] font-bold px-2.5 py-1 rounded-[3px] leading-none');
                }
                if (el.headerIcon) {
                    el.headerIcon.className = 'ph ' + detail.status_icon + ' text-xs';
                }
                if (el.headerText) {
                    el.headerText.textContent = detail.status_label;
                }

                if (el.cancelledBanner) {
                    el.cancelledBanner.classList.toggle('hidden', !isCancelled);
                }
                if (el.cancelledDesc) {
                    el.cancelledDesc.textContent = detail.status_summary;
                }

                // Stepper 4 tahap
                if (el.stepperBar) {
                    el.stepperBar.style.width = detail.progress_pct + '%';
                    el.stepperBar.className = (isCancelled ? 'h-full bg-red-400' : 'h-full bg-[#272727]') + ' transition-all duration-300';
                }

                if (el.stepperList) {
                    el.stepperList.innerHTML = '';
                    detail.steps.forEach(function(step, idx) {
                        const num = idx + 1;
                        const isDone = !isCancelled && num < detail.active_step;
                        const isActive = !isCancelled && num === detail.active_step;

                        const li = document.createElement('li');
                        li.className = 'flex flex-col items-center';

                        let boxClass = 'bg-[#F3F4F6] text-gray-400 border border-gray-200';
                        let labelClass = 'text-[11px] font-medium text-gray-400';
                        let timeClass = 'text-[10px] text-gray-400';

                        if (isCancelled) {
                            boxClass = num === 1 ? 'bg-red-50 text-red-600 border border-red-200' : 'bg-[#F3F4F6] text-gray-300 border border-gray-200';
                            labelClass = num === 1 ? 'text-[11px] font-bold text-red-700' : 'text-[11px] font-medium text-gray-400';
                        } else if (isDone) {
                            boxClass = 'bg-[#272727] text-white border border-[#272727]';
                            labelClass = 'text-[11px] font-bold text-[#272727]';
                        } else if (isActive) {
                            boxClass = isGreen ?
                                'bg-emerald-600 text-white border border-emerald-600 shadow-sm' :
                                'bg-brand-yellow text-[#272727] border border-brand-yellow shadow-sm';
                            labelClass = 'text-[11px] font-bold text-[#272727]';
                            timeClass = 'text-[10px] font-semibold text-[#272727]';
                        }

                        const box = document.createElement('div');
                        box.className = 'w-9 h-9 rounded-lg flex items-center justify-center transition ' + boxClass;
                        const icon = document.createElement('i');
                        icon.className = (isCancelled && num === 1 ? 'ph-bold ph-x-circle' : step.icon) + ' text-base';
                        icon.setAttribute('aria-hidden', 'true');
                        box.appendChild(icon);

                        const lp = document.createElement('p');
                        lp.className = 'mt-2 leading-tight ' + labelClass;
                        lp.textContent = step.label;

                        const tp = document.createElement('p');
                        tp.className = 'mt-0.5 tabular-nums ' + timeClass;
                        tp.textContent = isCancelled && num > 1 ? '-' : step.time;

                        li.appendChild(box);
                        li.appendChild(lp);
                        li.appendChild(tp);
                        el.stepperList.appendChild(li);
                    });
                }

                // Ringkasan pengiriman
                if (el.resiText) el.resiText.textContent = detail.shipping.resi;
                if (el.shippingDot) el.shippingDot.className = 'w-2 h-2 rounded-full ' + detail.shipping.dot_class + ' shrink-0';
                if (el.shippingStatus) el.shippingStatus.textContent = detail.shipping.status_text;
                if (el.shippingEta) el.shippingEta.textContent = detail.shipping.eta;

                // Timeline checkpoint
                if (el.checkpointList) {
                    el.checkpointList.innerHTML = '';
                    const cps = detail.shipping.checkpoints || [];
                    cps.forEach(function(cp, idx) {
                        const isLatest = Boolean(cp.latest);
                        const isCancelledItem = Boolean(cp.is_cancelled);
                        const li = document.createElement('li');
                        li.className = 'relative pl-6';

                        if (idx < cps.length - 1) {
                            const line = document.createElement('span');
                            line.className = 'absolute left-[4.5px] top-3 -bottom-5 w-px bg-gray-200';
                            line.setAttribute('aria-hidden', 'true');
                            li.appendChild(line);
                        }

                        const dot = document.createElement('span');
                        dot.setAttribute('aria-hidden', 'true');
                        dot.className = isCancelledItem ?
                            'absolute left-0 top-3.5 bg-red-600 w-2.5 h-2.5 rounded-full ring-4 ring-white' :
                            (isLatest ?
                                'absolute left-0 top-3.5 bg-brand-yellow w-2.5 h-2.5 rounded-full ring-4 ring-white' :
                                'absolute left-0 top-1.5 bg-[#272727] w-2.5 h-2.5 rounded-full ring-4 ring-white');
                        li.appendChild(dot);

                        if (isLatest) {
                            const box = document.createElement('div');
                            box.className = isCancelledItem ?
                                'bg-red-50 border border-red-200 px-3.5 py-3 rounded-[2px]' :
                                'bg-[#FFFBEB] border border-[#F5E09A]/80 px-3.5 py-3 rounded-[2px]';

                            const topRow = document.createElement('div');
                            topRow.className = 'flex flex-wrap items-center justify-between gap-2';

                            const leftWrap = document.createElement('div');
                            leftWrap.className = 'flex flex-wrap items-center gap-2';

                            const h3 = document.createElement('h3');
                            h3.className = isCancelledItem ? 'text-xs font-bold text-red-900' : 'text-xs font-bold text-[#272727]';
                            h3.textContent = cp.title;

                            const tag = document.createElement('span');
                            tag.className = isCancelledItem ?
                                'bg-red-600 text-white text-[9px] font-extrabold uppercase tracking-wide px-1.5 py-0.5 rounded-[2px]' :
                                'bg-brand-yellow text-[#272727] text-[9px] font-extrabold uppercase tracking-wide px-1.5 py-0.5 rounded-[2px]';
                            tag.textContent = isCancelledItem ? 'Dibatalkan' : 'Terbaru';

                            leftWrap.appendChild(h3);
                            leftWrap.appendChild(tag);

                            const timeEl = document.createElement('time');
                            timeEl.className = isCancelledItem ?
                                'text-[10px] font-semibold text-red-700 tabular-nums' :
                                'text-[10px] font-semibold text-[#8F6900] tabular-nums';
                            timeEl.textContent = cp.time;

                            topRow.appendChild(leftWrap);
                            topRow.appendChild(timeEl);

                            const descP = document.createElement('p');
                            descP.className = isCancelledItem ? 'mt-1 text-[11px] text-red-800 leading-relaxed' : 'mt-1 text-[11px] text-gray-600 leading-relaxed';
                            descP.textContent = cp.desc;

                            box.appendChild(topRow);
                            box.appendChild(descP);
                            li.appendChild(box);
                        } else {
                            const topRow = document.createElement('div');
                            topRow.className = 'flex flex-wrap items-baseline justify-between gap-2';

                            const h3 = document.createElement('h3');
                            h3.className = 'text-xs font-bold text-[#272727]';
                            h3.textContent = cp.title;

                            const timeEl = document.createElement('time');
                            timeEl.className = 'text-[10px] text-gray-500 tabular-nums shrink-0';
                            timeEl.textContent = cp.time;

                            topRow.appendChild(h3);
                            topRow.appendChild(timeEl);

                            const descP = document.createElement('p');
                            descP.className = 'mt-0.5 text-[11px] text-gray-500 leading-relaxed';
                            descP.textContent = cp.desc;

                            li.appendChild(topRow);
                            li.appendChild(descP);
                        }

                        el.checkpointList.appendChild(li);
                    });
                }

                // Kartu Status Pesanan (kanan)
                if (el.statusIconWrap) {
                    el.statusIconWrap.className = 'w-9 h-9 rounded-full flex items-center justify-center shrink-0 ' + (
                        isCancelled ?
                        'bg-red-50 border border-red-200 text-red-600' :
                        (isGreen ?
                            'bg-emerald-50 border border-emerald-200 text-emerald-700' :
                            'bg-[#FFF8DC] border border-[#F5E09A] text-[#8F6900]')
                    );
                }
                if (el.statusCardIcon) {
                    el.statusCardIcon.className = 'ph-bold ' + detail.status_icon + ' text-base';
                }
                if (el.statusSummary) {
                    el.statusSummary.textContent = detail.status_summary;
                }
                if (el.reviewNote) {
                    el.reviewNote.classList.toggle('hidden', detail.status_key === 'selesai' || detail.status_key === 'dibatalkan');
                }

                // Render ulang tombol aksi kanan agar sinkron saat timer berpindah ke Tiba di Tujuan
                if (el.statusActions) {
                    el.statusActions.innerHTML = '';

                    if (detail.status_key === 'tiba_di_tujuan') {
                        const btnTerima = document.createElement('button');
                        btnTerima.type = 'button';
                        btnTerima.id = 'btn-open-receive-modal';
                        btnTerima.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                        btnTerima.innerHTML = '<i class="ph-bold ph-check-circle text-sm" aria-hidden="true"></i><span>Terima Pesanan</span>';
                        el.statusActions.appendChild(btnTerima);

                        if (detail.return_request) {
                            const btnReturnStatus = document.createElement('button');
                            btnReturnStatus.type = 'button';
                            btnReturnStatus.setAttribute('data-open-return-status', '');
                            btnReturnStatus.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-[#272727] hover:bg-black active:scale-[0.99] text-white text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                            btnReturnStatus.innerHTML = '<i class="ph ph-clock-counter-clockwise text-sm" aria-hidden="true"></i><span>Lihat Status Pengembalian</span>';
                            el.statusActions.appendChild(btnReturnStatus);
                        } else {
                            const linkReturn = document.createElement('a');
                            linkReturn.href = 'aju_pengembalian.php?id=' + encodeURIComponent(String(detail.id));
                            linkReturn.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-red-50 active:scale-[0.99] text-red-700 border border-red-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                            linkReturn.innerHTML = '<i class="ph ph-arrow-u-up-left text-sm" aria-hidden="true"></i><span>Ajukan Pengembalian</span>';
                            el.statusActions.appendChild(linkReturn);
                        }

                        const linkTrack = document.createElement('a');
                        linkTrack.href = 'lacak_pesanan.php?id=' + encodeURIComponent(String(detail.id));
                        linkTrack.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                        linkTrack.innerHTML = '<i class="ph-bold ph-truck text-sm" aria-hidden="true"></i><span>Lacak Pengiriman</span>';
                        el.statusActions.appendChild(linkTrack);
                    } else if (detail.status_key === 'selesai') {
                        const reviewsMap = (detail.reviews && !Array.isArray(detail.reviews)) ? detail.reviews : {};
                        const uniqueIds = [];
                        (detail.items || []).forEach(function(it) {
                            const id = Number(it && it.id_produk ? it.id_produk : 0);
                            if (id > 0 && uniqueIds.indexOf(id) === -1) uniqueIds.push(id);
                        });
                        const totalItems = uniqueIds.length;
                        let reviewedCount = 0;
                        let ratingSum = 0;
                        let firstRating = 0;
                        uniqueIds.forEach(function(id) {
                            const entry = reviewsMap[String(id)];
                            if (entry) {
                                const r = Number(entry.rating) || 0;
                                reviewedCount++;
                                ratingSum += r;
                                if (firstRating === 0) firstRating = r;
                            }
                        });
                        const allReviewed = totalItems > 0 && reviewedCount >= totalItems;

                        if (allReviewed) {
                            const avg = reviewedCount > 0 ? Math.round((ratingSum / reviewedCount) * 10) / 10 : 0;
                            const avgText = Number.isInteger(avg) ? String(avg) : avg.toFixed(1);
                            const badgeText = totalItems > 1
                                ? ('Sudah Diulas (' + reviewedCount + '/' + totalItems + ' · ' + avgText + '/5)')
                                : ('Sudah Diulas (' + firstRating + '/5)');
                            const reviewDone = document.createElement('div');
                            reviewDone.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-[#FFFBEB] border border-amber-200 text-[#92400E] text-xs font-bold px-4 py-2.5 rounded-[2px]';
                            reviewDone.innerHTML = '<i class="ph-fill ph-star text-[#FFC914] text-sm" aria-hidden="true"></i><span>' + badgeText + '</span>';
                            el.statusActions.appendChild(reviewDone);
                        } else {
                            const btnText = totalItems > 1
                                ? ('Beri Ulasan (' + reviewedCount + '/' + totalItems + ')')
                                : 'Beri Ulasan';
                            const btnReview = document.createElement('button');
                            btnReview.type = 'button';
                            btnReview.setAttribute('data-action-review', '');
                            btnReview.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                            btnReview.innerHTML = '<i class="ph-bold ph-star text-sm" aria-hidden="true"></i><span>' + btnText + '</span>';
                            el.statusActions.appendChild(btnReview);
                        }
                    } else if (detail.status_key !== 'dibatalkan') {
                        const linkTrack = document.createElement('a');
                        linkTrack.href = 'lacak_pesanan.php?id=' + encodeURIComponent(String(detail.id));
                        linkTrack.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                        linkTrack.innerHTML = '<i class="ph-bold ph-truck text-sm" aria-hidden="true"></i><span>Lacak Pengiriman</span>';
                        el.statusActions.appendChild(linkTrack);
                    }

                    if (!(<?= $isSellerMode ? 'true' : 'false' ?>)) {
                        const chatParams = new URLSearchParams();
                        if (Number(detail.seller_primary_id) > 0) {
                            chatParams.set('seller_id', String(detail.seller_primary_id));
                        }
                        if (Number(detail.primary_product_id) > 0) {
                            chatParams.set('product_id', String(detail.primary_product_id));
                        }
                        const btnChat = document.createElement('a');
                        btnChat.href = 'chat.php' + (chatParams.toString() ? '?' + chatParams.toString() : '');
                        btnChat.id = 'btn-contact-seller';
                        btnChat.className = 'w-full min-h-[42px] inline-flex items-center justify-center gap-2 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-200 text-xs font-bold px-4 py-2.5 rounded-[2px] transition cursor-pointer';
                        btnChat.innerHTML = '<i class="ph-bold ph-chat-centered-text text-sm" aria-hidden="true"></i><span>Hubungi Penjual</span>';
                        el.statusActions.appendChild(btnChat);
                    }
                }
            }

            // Sinkronisasi Demo Timer (12s -> dikirim, 15s -> tiba di tujuan)
            function postDemoAction(actionName, orderId) {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', actionName);
                fd.append('order_id', String(orderId));
                return fetch('detail_pesanan.php?id=' + encodeURIComponent(String(orderId)), {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: fd
                }).then(function(res) {
                    return res.json().catch(function() {
                        return {
                            success: false
                        };
                    });
                }).catch(function() {
                    return {
                        success: false
                    };
                });
            }

            function scheduleDemoSync() {
                if (<?= $isSellerMode ? 'true' : 'false' ?>) return;
                clearDemoTimers();
                if (!currentDetail || !currentDetail.id) return;

                if (currentDetail.db_status === 'dibayar' && !currentDetail.barter_waiting_partner) {
                    demoShipTimer = setTimeout(function() {
                        if (!currentDetail || currentDetail.db_status !== 'dibayar') return;
                        postDemoAction('demo_ship_order', currentDetail.id).then(function(data) {
                            if (data && data.success && data.detail) {
                                renderDetailState(data.detail);
                                showToast('Notifikasi Demo: Pesanan ' + data.detail.order_code + ' telah diserahkan ke kurir dan sedang dikirim.', 'info');
                                scheduleDemoSync();
                            }
                        });
                    }, DEMO_SHIP_DELAY_MS);
                } else if (currentDetail.db_status === 'dikirim' && !currentDetail.is_arrived && !currentDetail.return_request) {
                    demoArriveTimer = setTimeout(function() {
                        if (!currentDetail || currentDetail.db_status !== 'dikirim' || currentDetail.is_arrived || currentDetail.return_request) return;
                        postDemoAction('demo_arrive_order', currentDetail.id).then(function(data) {
                            if (data && data.success && data.detail) {
                                renderDetailState(data.detail);
                                showToast('Notifikasi Demo: Paket ' + data.detail.order_code + ' telah tiba di lokasi tujuan! Klik Terima Pesanan untuk menyelesaikan.', 'success');
                            }
                        });
                    }, DEMO_ARRIVE_DELAY_MS);
                }
            }

            // Delegasi klik untuk tombol aksi dinamis
            document.addEventListener('click', function(e) {
                if (e.target.closest('#btn-open-receive-modal')) {
                    openReceiveModal();
                    return;
                }
                if (e.target.closest('[data-action-review]')) {
                    if (currentDetail && Array.isArray(currentDetail.items) && currentDetail.items.length && typeof window.openReviewModal === 'function') {
                        if (!currentDetail.reviews || Array.isArray(currentDetail.reviews)) {
                            currentDetail.reviews = {};
                        }
                        const reviewedProductIds = Object.keys(currentDetail.reviews).map(function(k) {
                            return Number(k);
                        }).filter(function(id) {
                            return id > 0;
                        });
                        window.openReviewModal({
                            orderId: currentDetail.id,
                            orderCode: currentDetail.order_code || '',
                            tipeTransaksi: currentDetail.tipe_transaksi || 'beli_langsung',
                            toko: currentDetail.seller_primary || 'Penjual Loot-E',
                            items: currentDetail.items,
                            reviewedProductIds: reviewedProductIds,
                            submitUrl: 'detail_pesanan.php?id=' + encodeURIComponent(String(currentDetail.id)),
                            csrfToken: csrfToken,
                            onSuccess: function(res) {
                                const pid = Number(res.productId) || 0;
                                const ratingVal = Number(res.rating) || 0;
                                if (pid > 0) {
                                    currentDetail.reviews[String(pid)] = {
                                        id_produk: pid,
                                        rating: ratingVal
                                    };
                                }
                                renderDetailState(currentDetail);

                                const uniqueIds = [];
                                (currentDetail.items || []).forEach(function(it) {
                                    const id = Number(it && it.id_produk ? it.id_produk : 0);
                                    if (id > 0 && uniqueIds.indexOf(id) === -1) uniqueIds.push(id);
                                });
                                const reviewedCount = uniqueIds.filter(function(id) {
                                    return Boolean(currentDetail.reviews[String(id)]);
                                }).length;
                                const remainingCount = Math.max(0, uniqueIds.length - reviewedCount);
                                if (remainingCount > 0) {
                                    showToast('Penilaian disimpan (' + reviewedCount + '/' + uniqueIds.length + '). Masih ada ' + remainingCount + ' produk lagi yang belum diulas.', 'success');
                                } else {
                                    showToast(res.serverMessage || 'Terima kasih! Penilaian Anda berhasil disimpan.', 'success');
                                }
                            }
                        });
                    }
                }
            });

            if (el.copyResiBtn) {
                el.copyResiBtn.addEventListener('click', function() {
                    if (!currentDetail || !currentDetail.shipping.has_resi) {
                        showToast('Nomor resi belum diterbitkan karena pesanan masih diproses penjual.', 'info');
                        return;
                    }
                    const resi = currentDetail.shipping.resi;
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(resi).then(function() {
                            showToast('Nomor Resi ' + resi + ' berhasil disalin.', 'info');
                        }).catch(function() {
                            showToast('Nomor Resi: ' + resi, 'info');
                        });
                    } else {
                        showToast('Nomor Resi: ' + resi, 'info');
                    }
                });
            }

            if (el.downloadBtn) {
                el.downloadBtn.addEventListener('click', function() {
                    if (currentDetail && typeof window.openInvoiceModal === 'function') {
                        window.openInvoiceModal(currentDetail);
                    }
                });
            }

            const returnStatusModal = document.getElementById('modal-status-pengembalian');
            document.addEventListener('click', function(e) {
                if (e.target.closest('[data-open-return-status]') && returnStatusModal && !returnStatusModal.open) {
                    returnStatusModal.showModal();
                    return;
                }
                if (e.target.closest('[data-close-return-status]') && returnStatusModal && returnStatusModal.open) {
                    returnStatusModal.close();
                }
            });
            if (returnStatusModal) {
                returnStatusModal.addEventListener('click', function(e) {
                    if (e.target === returnStatusModal) returnStatusModal.close();
                });
                const urlParams = new URLSearchParams(window.location.search);
                if (urlParams.get('open_return') === '1' && !returnStatusModal.open) {
                    returnStatusModal.showModal();
                }
            }

            scheduleDemoSync();

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }
        })();
    </script>
</body>

</html>