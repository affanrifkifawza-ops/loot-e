<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";
blockAdminAccess();

$requestedOrderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$isSellerMode     = (($_GET['role'] ?? '') === 'seller');

if (!isLoggedIn()) {
    $redirectQuery  = [];
    if ($requestedOrderId > 0) $redirectQuery['id'] = $requestedOrderId;
    if ($isSellerMode) $redirectQuery['role'] = 'seller';
    $redirectTarget = 'lacak_pesanan.php' . (!empty($redirectQuery) ? '?' . http_build_query($redirectQuery) : '');
    header("Location: login.php?redirect=" . urlencode($redirectTarget));
    exit;
}

$db = getDbConnection();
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

// Gunakan CSRF token bersama dengan pesanan.php
if (empty($_SESSION['csrf_pesanan'])) {
    $_SESSION['csrf_pesanan'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_pesanan'];

$flash = null;
if (!empty($_SESSION['lacak_flash']) && is_array($_SESSION['lacak_flash'])) {
    $flash = $_SESSION['lacak_flash'];
    unset($_SESSION['lacak_flash']);
}

// ==========================================================
// HELPER FORMAT & KONSTRUKSI PAYLOAD PELACAKAN DARI DB
// ==========================================================
function formatTanggalSingkatId(int $ts): string
{
    static $bulan = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function formatStepperTimeId(int $ts): string
{
    static $bulan = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ', ' . date('H:i', $ts);
}

function formatCheckpointTimeId(int $ts): string
{
    return formatTanggalSingkatId($ts) . ', ' . date('H:i', $ts) . ' WIB';
}

function formatWaktuBerangkatId(int $ts): string
{
    static $bulan = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . " '" . date('y', $ts) . ', ' . date('H:i', $ts) . ' WIB';
}

function formatDurasiBerjalan(int $fromTs, int $toTs): string
{
    $diff = max(60, $toTs - $fromTs);
    $days = intdiv($diff, 86400);
    $hours = intdiv($diff % 86400, 3600);
    $mins = intdiv($diff % 3600, 60);

    if ($days > 0) {
        return $days . ' Hari ' . $hours . ' Jam';
    }
    if ($hours > 0) {
        return $hours . ' Jam ' . $mins . ' Menit';
    }
    return max(1, $mins) . ' Menit';
}

function ekstrakNamaKotaRingkas(string $rawAddress, string $fallback = 'Bandung'): string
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
        $last = preg_replace('/\b\d{5}\b/', '', end($parts));
        $last = trim((string)$last);
        if ($last !== '') {
            return $last;
        }
    }
    return $fallback;
}

function parseSnapshotAlamatKirim(string $rawAlamatKirim, array $buyerRow): array
{
    $raw = trim($rawAlamatKirim);
    $fallbackName = trim((string)($buyerRow['nama'] ?? 'Pembeli Loot-E'));
    $fallbackPhone = trim((string)($buyerRow['no_hp'] ?? ''));

    if ($raw === '') {
        return [
            'nama'    => $fallbackName,
            'telepon' => $fallbackPhone,
            'alamat'  => 'Alamat pengiriman sesuai akun pembeli',
        ];
    }

    // Format snapshot dari checkout.php: "Nama Penerima | Telepon | Alamat Lengkap"
    if (str_contains($raw, ' | ')) {
        $segments = array_values(array_map('trim', explode(' | ', $raw)));
        if (count($segments) >= 3) {
            return [
                'nama'    => $segments[0] !== '' ? $segments[0] : $fallbackName,
                'telepon' => $segments[1] !== '' ? $segments[1] : $fallbackPhone,
                'alamat'  => implode(', ', array_slice($segments, 2)),
            ];
        }
        if (count($segments) === 2) {
            $isPhone = (bool)preg_match('/^[\+\d\s\-]{8,20}$/', $segments[1]);
            return [
                'nama'    => $segments[0] !== '' ? $segments[0] : $fallbackName,
                'telepon' => $isPhone ? $segments[1] : $fallbackPhone,
                'alamat'  => $isPhone ? 'Alamat pengiriman sesuai akun pembeli' : $segments[1],
            ];
        }
    }

    $parsed = parseAlamatPengguna($raw, $buyerRow);
    if ($parsed !== null) {
        $addrText = formatAlamatRingkas($raw);
        return [
            'nama'    => $parsed['nama_penerima'] !== '' ? $parsed['nama_penerima'] : $fallbackName,
            'telepon' => $parsed['telepon'] !== '' ? $parsed['telepon'] : $fallbackPhone,
            'alamat'  => $addrText !== '' ? $addrText : $raw,
        ];
    }

    return [
        'nama'    => $fallbackName,
        'telepon' => $fallbackPhone,
        'alamat'  => $raw,
    ];
}

function resolveCourierMeta(?string $rawKurir): array
{
    $kurir = trim((string)$rawKurir);
    if ($kurir === '') {
        $kurir = 'JNE REG';
    }

    $upper = strtoupper($kurir);
    $short = trim((string)(explode(' ', $kurir)[0] ?? 'Kurir'));
    $full = $kurir;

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
    }

    return [
        'badge' => $kurir,
        'short' => $short,
        'full'  => $full,
    ];
}

function fetchBuyerOrderForTracking(PDO $db, int $userId, int $orderId, bool $isSellerMode = false): ?array
{
    if ($isSellerMode) {
        if ($orderId <= 0) {
            return null;
        }
        $stmt = $db->prepare("
            SELECT ps.id, ps.id_pembeli, ps.tipe_transaksi, ps.kurir, ps.biaya_pengiriman,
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
            SELECT id, id_pembeli, tipe_transaksi, kurir, biaya_pengiriman,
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

    // Jika dibuka tanpa ?id=, tampilkan pesanan terbaru milik pembeli (prioritas pengiriman aktif)
    $stmt = $db->prepare("
        SELECT id, id_pembeli, tipe_transaksi, kurir, biaya_pengiriman,
               biaya_layanan, biaya_proteksi, total_harga, metode_bayar,
               provider_bayar, alamat_kirim, catatan_penjual, nomor_resi,
               status_pesanan, created_at
        FROM pesanan
        WHERE id_pembeli = ?
        ORDER BY FIELD(status_pesanan, 'dikirim', 'dibayar', 'menunggu_pembayaran', 'selesai', 'dibatalkan'),
                 created_at DESC, id DESC
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function buildTrackingPayload(PDO $db, array $orderRow, array $buyerRow): array
{
    $oid = (int)$orderRow['id'];
    $createdTs = strtotime((string)$orderRow['created_at']) ?: time();
    $nowTs = time();

    $stmtSeller = $db->prepare("
        SELECT u.id AS seller_id, u.nama AS seller_name, u.alamat AS seller_alamat, u.no_hp AS seller_phone,
               p.id AS product_id, p.nama_produk
        FROM detail_pesanan dp
        JOIN produk p ON dp.id_produk = p.id
        JOIN pengguna u ON p.id_penjual = u.id
        WHERE dp.id_pesanan = ?
        ORDER BY dp.id ASC
        LIMIT 1
    ");
    $stmtSeller->execute([$oid]);
    $sellerRow = $stmtSeller->fetch() ?: [];

    $sellerId = (int)($sellerRow['seller_id'] ?? 0);
    $productId = (int)($sellerRow['product_id'] ?? 0);
    $sellerName = trim((string)($sellerRow['seller_name'] ?? 'Penjual Loot-E'));
    $sellerPhone = trim((string)($sellerRow['seller_phone'] ?? ''));
    $sellerAddrRaw = trim((string)($sellerRow['seller_alamat'] ?? ''));
    $sellerAddrDisplay = formatAlamatRingkas($sellerAddrRaw);
    if ($sellerAddrDisplay === '') {
        $sellerAddrDisplay = 'Drop Point Logistik Penjual, Kota Bandung, Jawa Barat';
    }
    $originCity = ekstrakNamaKotaRingkas($sellerAddrRaw !== '' ? $sellerAddrRaw : $sellerAddrDisplay, 'Bandung');

    $destParsed = parseSnapshotAlamatKirim((string)($orderRow['alamat_kirim'] ?? ''), $buyerRow);
    $destTitle = $destParsed['nama'];
    if ($destParsed['telepon'] !== '') {
        $destTitle .= ' (' . $destParsed['telepon'] . ')';
    }
    $destAddress = $destParsed['alamat'];
    $destCity = ekstrakNamaKotaRingkas($destAddress, 'Kota Tujuan');

    $courierMeta = resolveCourierMeta($orderRow['kurir'] ?? null);
    $dbStatus = (string)$orderRow['status_pesanan'];
    $isArrived = ($dbStatus === 'dikirim') && !empty($_SESSION['demo_arrived_orders'][$oid]);
    $cancelMeta = $_SESSION['demo_cancel_meta'][$oid] ?? null;

    $shippedTs = isset($_SESSION['demo_shipped_at'][$oid])
        ? max($createdTs, (int)$_SESSION['demo_shipped_at'][$oid])
        : min($nowTs, $createdTs + 300);
    $arrivedTs = isset($_SESSION['demo_arrived_at'][$oid])
        ? max($shippedTs, (int)$_SESSION['demo_arrived_at'][$oid])
        : $nowTs;

    $orderCode = 'LE-' . date('Ymd', $createdTs) . '-' . str_pad((string)$oid, 3, '0', STR_PAD_LEFT);
    $shipmentCode = 'SHP-' . str_pad((string)(5500 + $oid), 4, '0', STR_PAD_LEFT);
    $resiRaw = trim((string)($orderRow['nomor_resi'] ?? ''));
    $resiDisplay = $resiRaw !== '' ? $resiRaw : 'Menunggu Resi';

    $metodeLabelMap = [
        'qris'             => 'QRIS',
        'transfer_bank'    => 'Transfer Bank',
        'ewallet'          => 'E-Wallet',
        'tanpa_pembayaran' => 'Barter Tanpa Tambah Dana',
    ];
    $payMethodLabel = $metodeLabelMap[(string)$orderRow['metode_bayar']] ?? 'QRIS';
    if (!empty($orderRow['provider_bayar'])) {
        $payMethodLabel .= ' (' . trim((string)$orderRow['provider_bayar']) . ')';
    }

    // Estimasi tiba (+2 s.d. +3 hari dari tanggal buat/kirim)
    $etaStartTs = $createdTs + (2 * 86400);
    $etaEndTs = $createdTs + (3 * 86400);
    static $bulanShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $etaRangeLabel = date('j', $etaStartTs) . ' - ' . date('j', $etaEndTs) . ' ' . $bulanShort[(int)date('n', $etaEndTs)] . ' ' . date('Y', $etaEndTs);
    $etaStepLabel = 'Est. ' . date('j', $etaStartTs) . '-' . date('j', $etaEndTs) . ' ' . $bulanShort[(int)date('n', $etaEndTs)];

    // Mapping status DB + session demo -> state UI 4 tahap
    $statusKey = 'dijemput_kurir';
    $statusLabel = 'Sedang Diproses';
    $activeStep = 2;
    $canCancel = false;
    $updatedTs = $createdTs;
    $departedLabel = 'Menunggu Kurir';
    $etaDisplay = $etaRangeLabel;

    $truckX = 42;
    $truckY = 52;
    $hubTitle = 'Drop Point ' . $courierMeta['short'] . ' ' . $originCity;
    $hubAddress = $sellerAddrDisplay;
    $nextRoute = 'Menunggu penjemputan kurir';
    $legendCurrent = 'Posisi Terkini: Drop Point ' . $originCity;

    if ($dbStatus === 'menunggu_pembayaran') {
        $statusKey = 'menunggu_pembayaran';
        $statusLabel = 'Menunggu Pembayaran';
        $activeStep = 1;
        $canCancel = true;
        $updatedTs = $createdTs;
        $truckX = 28;
        $truckY = 34;
        $hubTitle = 'Pesanan Menunggu Pembayaran';
        $nextRoute = 'Menunggu verifikasi pembayaran';
        $legendCurrent = 'Status: Menunggu Pembayaran';
    } elseif ($dbStatus === 'dibayar') {
        $statusKey = 'dijemput_kurir';
        $statusLabel = 'Sedang Diproses';
        $activeStep = 2;
        $canCancel = true;
        $updatedTs = max($createdTs, $nowTs);
        $departedLabel = formatWaktuBerangkatId($createdTs);
        $truckX = 42;
        $truckY = 52;
        $hubTitle = 'Drop Point ' . $courierMeta['short'] . ' ' . $originCity;
        $hubAddress = $sellerAddrDisplay;
        $nextRoute = 'Menuju Hub Logistik ' . $originCity;
        $legendCurrent = 'Posisi Terkini: Pengemasan & Penjemputan';
    } elseif ($dbStatus === 'dikirim' && !$isArrived) {
        $statusKey = 'dalam_perjalanan';
        $statusLabel = 'Dalam Perjalanan';
        $activeStep = 3;
        $canCancel = true;
        $updatedTs = max($shippedTs, $nowTs);
        $departedLabel = formatWaktuBerangkatId($shippedTs);
        $truckX = 57;
        $truckY = 64;
        $hubTitle = 'Hub Logistik ' . $courierMeta['short'] . ' ' . $originCity;
        $hubAddress = 'Pusat Sortir ' . $courierMeta['full'] . ', ' . $originCity;
        $nextRoute = 'Menuju ' . $destCity;
        $legendCurrent = 'Posisi Terkini: Hub ' . $courierMeta['short'] . ' ' . $originCity;
    } elseif ($dbStatus === 'dikirim' && $isArrived) {
        $statusKey = 'tiba_di_tujuan';
        $statusLabel = 'Tiba di Tujuan';
        $activeStep = 4;
        $canCancel = false;
        $updatedTs = $arrivedTs;
        $departedLabel = formatWaktuBerangkatId($shippedTs);
        $etaDisplay = 'Tiba ' . formatTanggalSingkatId($arrivedTs);
        $truckX = 64;
        $truckY = 46;
        $hubTitle = 'Lokasi Tujuan (' . $destCity . ')';
        $hubAddress = $destAddress;
        $nextRoute = 'Menunggu konfirmasi terima pesanan';
        $legendCurrent = 'Posisi Terkini: Tiba di ' . $destCity;
    } elseif ($dbStatus === 'selesai') {
        $statusKey = 'paket_diterima';
        $statusLabel = 'Paket Diterima';
        $activeStep = 4;
        $canCancel = false;
        $updatedTs = $arrivedTs;
        $departedLabel = formatWaktuBerangkatId($shippedTs);
        $etaDisplay = 'Diterima ' . formatTanggalSingkatId($arrivedTs);
        $truckX = 66;
        $truckY = 42;
        $hubTitle = 'Paket Diterima (' . $destCity . ')';
        $hubAddress = $destAddress;
        $nextRoute = 'Pesanan selesai & dana diteruskan';
        $legendCurrent = 'Posisi Terkini: Paket Diterima';
    } elseif ($dbStatus === 'dibatalkan') {
        $statusKey = 'dibatalkan';
        $statusLabel = 'Dibatalkan';
        $activeStep = 1;
        $canCancel = false;
        $updatedTs = is_array($cancelMeta) && !empty($cancelMeta['time']) ? (int)$cancelMeta['time'] : $nowTs;
        $departedLabel = 'Pengiriman Dihentikan';
        $etaDisplay = 'Dibatalkan';
        $truckX = 42;
        $truckY = 52;
        $hubTitle = 'Pengiriman Dibatalkan';
        $hubAddress = 'Pesanan telah dibatalkan oleh pembeli. Paket tidak lagi dilanjutkan ke tujuan.';
        $nextRoute = 'Rute dihentikan';
        $legendCurrent = 'Status: Pengiriman Dibatalkan';
    }

    // 4 Tahapan Stepper
    $steps = [
        [
            'key'   => 'pesanan_dibuat',
            'label' => 'Pesanan Dibuat',
            'time'  => formatStepperTimeId($createdTs),
            'icon'  => 'ph-fill ph-archive-box',
        ],
        [
            'key'   => 'dijemput_kurir',
            'label' => 'Dijemput Kurir',
            'time'  => $activeStep >= 2 && $dbStatus !== 'dibatalkan' ? formatStepperTimeId($createdTs) : 'Menunggu',
            'icon'  => 'ph-bold ph-cube',
        ],
        [
            'key'   => 'dalam_perjalanan',
            'label' => 'Dalam Perjalanan',
            'time'  => $activeStep >= 3 && $dbStatus !== 'dibatalkan' ? formatStepperTimeId($shippedTs) : 'Menunggu',
            'icon'  => 'ph-bold ph-truck',
        ],
        [
            'key'   => 'paket_diterima',
            'label' => ($dbStatus === 'dikirim' && $isArrived) ? 'Tiba di Tujuan' : 'Paket Diterima',
            'time'  => $activeStep >= 4 && $dbStatus !== 'dibatalkan' ? formatStepperTimeId($arrivedTs) : $etaStepLabel,
            'icon'  => $activeStep >= 4 && $dbStatus !== 'dibatalkan' ? 'ph-bold ph-map-pin' : 'ph ph-map-pin',
        ],
    ];

    // Riwayat Checkpoint Dinamis (urutan terbaru di paling atas)
    $checkpoints = [];

    $checkpoints[] = [
        'title'  => 'Pesanan dibuat',
        'time'   => formatCheckpointTimeId($createdTs),
        'desc'   => 'Pesanan ' . $orderCode . ' dibuat oleh pembeli di toko ' . $sellerName . '.',
        'latest' => false,
    ];

    if ($dbStatus !== 'menunggu_pembayaran') {
        $checkpoints[] = [
            'title'  => 'Pembayaran berhasil diverifikasi',
            'time'   => formatCheckpointTimeId($createdTs),
            'desc'   => 'Pembayaran melalui ' . $payMethodLabel . ' telah berhasil diverifikasi otomatis oleh sistem Rekber Loot-E.',
            'latest' => false,
        ];
    }

    if (in_array($dbStatus, ['dibayar', 'dikirim', 'selesai'], true)) {
        $checkpoints[] = [
            'title'  => 'Pesanan diproses penjual',
            'time'   => formatCheckpointTimeId($createdTs),
            'desc'   => 'Penjual ' . $sellerName . ' telah mengemas barang dengan bubble wrap dan pelindung anti-statis, siap dijemput kurir ' . $courierMeta['full'] . '.',
            'latest' => false,
        ];
    }

    if (in_array($dbStatus, ['dikirim', 'selesai'], true)) {
        $checkpoints[] = [
            'title'  => 'Paket diserahkan kepada kurir',
            'time'   => formatCheckpointTimeId($shippedTs),
            'desc'   => 'Drop point ' . $courierMeta['short'] . ' ' . $originCity . '. Nomor resi ' . $resiDisplay . ' telah diterbitkan dan paket siap diberangkatkan.',
            'latest' => false,
        ];

        $checkpoints[] = [
            'title'  => 'Paket dalam perjalanan',
            'time'   => formatCheckpointTimeId($shippedTs),
            'desc'   => 'Hub Logistik ' . $courierMeta['short'] . ' ' . $originCity . ' sedang mengirim paket menuju ' . $destCity . ' via layanan ' . $courierMeta['badge'] . '.',
            'latest' => false,
        ];
    }

    if ($dbStatus === 'dikirim' && $isArrived) {
        $checkpoints[] = [
            'title'  => 'Paket telah tiba di lokasi tujuan',
            'time'   => formatCheckpointTimeId($arrivedTs),
            'desc'   => 'Paket telah sampai di ' . $destAddress . '. Periksa kondisi barang sebelum mengonfirmasi Terima Pesanan di halaman Pesanan Saya.',
            'latest' => false,
        ];
    }

    if ($dbStatus === 'selesai') {
        $checkpoints[] = [
            'title'  => 'Paket diterima oleh pembeli',
            'time'   => formatCheckpointTimeId($arrivedTs),
            'desc'   => 'Pesanan telah dikonfirmasi selesai oleh pembeli dan dana Rekber Loot-E diteruskan ke penjual.',
            'latest' => false,
        ];
    }

    if ($dbStatus === 'dibatalkan') {
        $cancelReasonText = is_array($cancelMeta) && !empty($cancelMeta['reason'])
            ? (string)$cancelMeta['reason']
            : 'Dibatalkan oleh pembeli';
        $checkpoints[] = [
            'title'        => 'Pesanan dibatalkan oleh pembeli',
            'time'         => formatCheckpointTimeId($updatedTs),
            'desc'         => 'Alasan: ' . $cancelReasonText . '. Status pesanan dipindahkan ke Dibatalkan dan stok produk telah dikembalikan.',
            'latest'       => false,
            'is_cancelled' => true,
        ];
    }

    $checkpoints = array_reverse($checkpoints);
    if (!empty($checkpoints)) {
        $checkpoints[0]['latest'] = true;
    }

    return [
        'id'              => $oid,
        'shipment_code'   => $shipmentCode,
        'order_code'      => $orderCode,
        'db_status'       => $dbStatus,
        'is_arrived'      => $isArrived,
        'status_key'      => $statusKey,
        'status_label'    => $statusLabel,
        'courier_badge'   => $courierMeta['badge'],
        'courier_full'    => $courierMeta['full'],
        'courier_short'   => $courierMeta['short'],
        'ship_date'       => formatTanggalSingkatId($dbStatus === 'dikirim' || $dbStatus === 'selesai' ? $shippedTs : $createdTs),
        'resi'            => $resiDisplay,
        'has_resi'        => $resiRaw !== '',
        'updated_time'    => date('H:i', $updatedTs) . ' WIB',
        'can_cancel'      => $canCancel,
        'cancel_reason'   => is_array($cancelMeta) && !empty($cancelMeta['reason']) ? (string)$cancelMeta['reason'] : '',
        'seller_id'       => $sellerId,
        'product_id'      => $productId,
        'seller_name'     => $sellerName,
        'seller_phone'    => $sellerPhone,
        'origin_title'    => 'Drop Point ' . $courierMeta['short'] . ' / Toko: ' . $sellerName,
        'origin_address'  => $sellerAddrDisplay,
        'dest_title'      => $destTitle,
        'dest_address'    => $destAddress,
        'active_step'     => $activeStep,
        'steps'           => $steps,
        'metrics'         => [
            'elapsed'  => formatDurasiBerjalan($createdTs, $updatedTs),
            'departed' => $departedLabel,
            'eta'      => $etaDisplay,
        ],
        'map' => [
            'origin_pin'     => $originCity . ' (Asal)',
            'dest_pin'       => 'Tujuan (' . $destCity . ')',
            'hub_title'      => $hubTitle,
            'hub_time'       => date('H:i', $updatedTs) . ' WIB',
            'hub_address'    => $hubAddress,
            'next_route'     => $nextRoute,
            'legend_origin'  => 'Asal: Seller ' . $sellerName . ' (' . $originCity . ')',
            'legend_current' => $legendCurrent,
            'legend_dest'    => 'Tujuan Akhir: ' . $destCity,
            'gps'            => '-6.942410, 107.638520',
            'service_meta'   => 'OpenMap Logistics v2.4 • ' . $originCity . ' Regional Service',
            'truck_x'        => $truckX,
            'truck_y'        => $truckY,
        ],
        'checkpoints'     => $checkpoints,
    ];
}

// ==========================================================
// PROSES AKSI POST (Batalkan Pesanan + Sinkronisasi Demo Timer)
// ==========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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

    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');
    $orderIdPost = (int)($_POST['order_id'] ?? 0);
    $isAjax      = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if (!hash_equals($csrfToken, $postedToken)) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sesi formulir tidak valid.']);
            exit;
        }
        $_SESSION['lacak_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: lacak_pesanan.php" . ($orderIdPost > 0 ? "?id=" . $orderIdPost : ""));
        exit;
    }

    // 1. Sinkronisasi Demo Timer: dibayar -> dikirim (generate nomor_resi di DB)
    if ($action === 'demo_ship_order' && $orderIdPost > 0) {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $orderRow = fetchBuyerOrderForTracking($db, $userId, $orderIdPost);
            if (!$orderRow) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Pesanan tidak ditemukan.']);
                exit;
            }

            if ($orderRow['status_pesanan'] === 'dibayar') {
                $resi = trim((string)($orderRow['nomor_resi'] ?? ''));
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
                $orderRow = fetchBuyerOrderForTracking($db, $userId, $orderIdPost);
            }

            $payload = buildTrackingPayload($db, $orderRow, $userRow);
            echo json_encode(['success' => true, 'shipment' => $payload], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui status pengiriman demo.']);
            exit;
        }
    }

    // 2. Sinkronisasi Demo Timer: dikirim -> tiba di tujuan (session demo sama dengan pesanan.php)
    if ($action === 'demo_arrive_order' && $orderIdPost > 0) {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $orderRow = fetchBuyerOrderForTracking($db, $userId, $orderIdPost);
            if (!$orderRow || $orderRow['status_pesanan'] !== 'dikirim') {
                echo json_encode(['success' => false, 'message' => 'Pesanan tidak sedang dalam perjalanan.']);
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

            $payload = buildTrackingPayload($db, $orderRow, $userRow);
            echo json_encode(['success' => true, 'shipment' => $payload], JSON_UNESCAPED_UNICODE);
            exit;
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui status tiba di tujuan.']);
            exit;
        }
    }

    // 3. Batalkan Pesanan -> update status_pesanan = 'dibatalkan' + kembalikan stok (BR-02)
    if ($action === 'batalkan_pesanan' && $orderIdPost > 0) {
        $alasanBatal = trim((string)($_POST['alasan_batal'] ?? 'Dibatalkan oleh pembeli'));
        if ($alasanBatal === '') {
            $alasanBatal = 'Dibatalkan oleh pembeli';
        }
        $alasanBatal = mb_substr($alasanBatal, 0, 160);

        try {
            $db->beginTransaction();

            $stmtOrder = $db->prepare("
                SELECT id, status_pesanan, created_at
                FROM pesanan
                WHERE id = ? AND id_pembeli = ?
                FOR UPDATE
            ");
            $stmtOrder->execute([$orderIdPost, $userId]);
            $targetOrder = $stmtOrder->fetch();

            $alreadyArrived = !empty($_SESSION['demo_arrived_orders'][$orderIdPost]);
            $cancellableStatuses = ['menunggu_pembayaran', 'dibayar', 'dikirim'];

            if (!$targetOrder) {
                $db->rollBack();
                $_SESSION['pesanan_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan tidak ditemukan.',
                ];
                header("Location: pesanan.php");
                exit;
            } elseif (!in_array((string)$targetOrder['status_pesanan'], $cancellableStatuses, true) || $alreadyArrived) {
                $db->rollBack();
                $_SESSION['lacak_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan tidak dapat dibatalkan karena sudah tiba, selesai, atau sudah dibatalkan.',
                ];
            } else {
                $stmtCancel = $db->prepare("
                    UPDATE pesanan
                    SET status_pesanan = 'dibatalkan'
                    WHERE id = ? AND id_pembeli = ?
                ");
                $stmtCancel->execute([$orderIdPost, $userId]);

                // Kembalikan stok & aktifkan kembali produk jika sebelumnya habis terjual (BR-02)
                $stmtItems = $db->prepare("
                    SELECT id_produk, kuantitas
                    FROM detail_pesanan
                    WHERE id_pesanan = ?
                ");
                $stmtItems->execute([$orderIdPost]);
                $detailRows = $stmtItems->fetchAll();

                $stmtRestore = $db->prepare("
                    UPDATE produk
                    SET stok = stok + ?,
                        status_produk = CASE
                            WHEN status_produk = 'habis' THEN 'tersedia'
                            ELSE status_produk
                        END
                    WHERE id = ?
                ");
                foreach ($detailRows as $dRow) {
                    $stmtRestore->execute([(int)$dRow['kuantitas'], (int)$dRow['id_produk']]);
                }

                $db->commit();

                if (isset($_SESSION['demo_arrived_orders'][$orderIdPost])) {
                    unset($_SESSION['demo_arrived_orders'][$orderIdPost]);
                }
                if (!isset($_SESSION['demo_cancel_meta']) || !is_array($_SESSION['demo_cancel_meta'])) {
                    $_SESSION['demo_cancel_meta'] = [];
                }
                $_SESSION['demo_cancel_meta'][$orderIdPost] = [
                    'reason' => $alasanBatal,
                    'time'   => time(),
                ];

                $tsOrd = strtotime((string)$targetOrder['created_at']) ?: time();
                $cancelledCode = 'LE-' . date('Ymd', $tsOrd) . '-' . str_pad((string)$orderIdPost, 3, '0', STR_PAD_LEFT);
                $_SESSION['lacak_flash'] = [
                    'type'    => 'success',
                    'message' => 'Pesanan ' . $cancelledCode . ' berhasil dibatalkan dan dipindahkan ke status Dibatalkan.',
                ];
            }
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $_SESSION['lacak_flash'] = [
                'type'    => 'error',
                'message' => 'Gagal membatalkan pesanan. Silakan coba lagi.',
            ];
        }

        header("Location: lacak_pesanan.php?id=" . $orderIdPost);
        exit;
    }
}

// ==========================================================
// MUAT DATA PESANAN AKTUAL DARI DATABASE
// ==========================================================
$orderRow = fetchBuyerOrderForTracking($db, $userId, $requestedOrderId, $isSellerMode);

if (!$orderRow) {
    if ($isSellerMode) {
        header("Location: pengiriman_saya.php");
        exit;
    }
    $_SESSION['pesanan_flash'] = [
        'type'    => 'error',
        'message' => $requestedOrderId > 0
            ? 'Pesanan tidak ditemukan atau bukan milik akun kamu.'
            : 'Kamu belum memiliki pesanan yang dapat dilacak.',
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

$initialShipment = buildTrackingPayload($db, $orderRow, $buyerForPayload);
if ($isSellerMode) {
    $initialShipment['can_cancel'] = false;
}

$currentUser = getCurrentUser();
$navActivePage = $isSellerMode ? 'pengiriman_saya' : 'pesanan';

$statusBadgeClass = match ($initialShipment['status_key']) {
    'dibatalkan'     => 'inline-flex items-center bg-red-100 text-red-700 border border-red-200 text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
    'tiba_di_tujuan',
    'paket_diterima' => 'inline-flex items-center bg-emerald-100 text-emerald-800 border border-emerald-200 text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
    default          => 'inline-flex items-center bg-[#FFC914] text-[#272727] text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none',
};
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Lacak Pesanan <?= htmlspecialchars($initialShipment['shipment_code'], ENT_QUOTES, 'UTF-8') ?> | Loot-E</title>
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
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        #modal-cancel-order::backdrop {
            background: rgba(39, 39, 39, 0.58);
            backdrop-filter: blur(2px);
        }

        #modal-cancel-order[open] {
            animation: trackModalIn 180ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes trackModalIn {
            from {
                opacity: 0;
                transform: translateY(8px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        /* Peta Logistik: transisi mode Map View <-> Satelit */
        .logistics-map-canvas {
            background-color: #E7E5DE;
            transition: background-color 220ms ease;
        }

        .logistics-map-canvas.is-satellite {
            background-color: #2B332C;
        }

        .logistics-map-canvas .map-block {
            fill: #DDDAD1;
            transition: fill 220ms ease;
        }

        .logistics-map-canvas.is-satellite .map-block {
            fill: #353F36;
        }

        .logistics-map-canvas .map-park {
            fill: #D7E0D1;
            transition: fill 220ms ease;
        }

        .logistics-map-canvas.is-satellite .map-park {
            fill: #243929;
        }

        .logistics-map-canvas .map-road-minor {
            stroke: #F8F7F4;
            transition: stroke 220ms ease;
        }

        .logistics-map-canvas.is-satellite .map-road-minor {
            stroke: rgba(255, 255, 255, 0.16);
        }

        .logistics-map-canvas .map-road-major {
            stroke: #F4DE8A;
            transition: stroke 220ms ease;
        }

        .logistics-map-canvas.is-satellite .map-road-major {
            stroke: rgba(255, 201, 20, 0.42);
        }

        .logistics-map-canvas .route-done-path {
            stroke: #272727;
            transition: stroke 220ms ease;
        }

        .logistics-map-canvas.is-satellite .route-done-path {
            stroke: #FFFFFF;
        }

        .map-viewport-layer {
            transform-origin: center center;
            transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            #modal-cancel-order[open],
            .map-viewport-layer,
            .logistics-map-canvas {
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

        <!-- Layout 2 Kolom: Detail Logistik (Kiri) + Peta Logistik Live (Kanan) -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- KOLOM KIRI: Kartu Informasi & Timeline Pengiriman -->
            <section class="lg:col-span-7 space-y-4 min-w-0" aria-label="Detail pelacakan pengiriman">

                <!-- 1. Kartu Header Pengiriman -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)]">
                    <div class="px-5 pt-4 pb-3.5 border-b border-gray-100 flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                    <h1 id="track-shipment-code"
                                        class="text-lg sm:text-xl font-extrabold text-[#111827] tracking-tight leading-none tabular-nums">
                                        <?= htmlspecialchars($initialShipment['shipment_code'], ENT_QUOTES, 'UTF-8') ?>
                                    </h1>
                                    <span id="track-status-badge" class="<?= $statusBadgeClass ?>">
                                        <?= htmlspecialchars($initialShipment['status_label'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span id="track-courier-badge"
                                        class="inline-flex items-center bg-[#272727] text-white text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none tracking-wide uppercase">
                                        <?= htmlspecialchars($initialShipment['courier_badge'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>

                                <p class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-[11px] text-gray-500">
                                    <span>
                                        Tanggal Kirim:
                                        <strong id="track-ship-date" class="font-semibold text-[#272727]">
                                            <?= htmlspecialchars($initialShipment['ship_date'], ENT_QUOTES, 'UTF-8') ?>
                                        </strong>
                                    </span>
                                    <span aria-hidden="true" class="text-gray-300">&bull;</span>
                                    <span class="inline-flex items-center gap-1">
                                        <span>Order ID:</span>
                                        <button type="button" id="btn-copy-order-id"
                                            title="Salin Order ID"
                                            class="font-semibold text-[#272727] underline underline-offset-2 decoration-gray-300 hover:decoration-[#272727] transition cursor-pointer tabular-nums">
                                            <?= htmlspecialchars($initialShipment['order_code'], ENT_QUOTES, 'UTF-8') ?>
                                        </button>
                                    </span>
                                </p>
                        </div>
                    </div>

                    <!-- Baris Aksi: Batalkan Pesanan & Hubungi Penjual -->
                    <div class="px-5 py-3 flex flex-wrap items-center justify-between gap-3">
                        <div id="cancel-action-wrap">
                            <?php if ($initialShipment['status_key'] === 'dibatalkan'): ?>
                                <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-red-600">
                                    <i class="ph-fill ph-x-circle text-sm" aria-hidden="true"></i>
                                    <span>Pesanan Dibatalkan</span>
                                </span>
                            <?php elseif (!$initialShipment['can_cancel']): ?>
                                <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700">
                                    <i class="ph-fill ph-check-circle text-sm" aria-hidden="true"></i>
                                    <span><?= $initialShipment['status_key'] === 'paket_diterima' ? 'Pesanan telah diterima' : 'Paket sudah tiba di lokasi tujuan' ?></span>
                                </span>
                            <?php else: ?>
                                <button type="button" id="btn-open-cancel-modal"
                                    class="min-h-[36px] py-1 text-xs font-semibold text-gray-500 hover:text-red-600 underline underline-offset-4 decoration-gray-300 hover:decoration-red-400 transition cursor-pointer">
                                    Batalkan Pesanan
                                </button>
                            <?php endif; ?>
                        </div>

                        <?php if (!$isSellerMode): ?>
                            <?php
                            $sellerChatQuery = [];
                            if (!empty($initialShipment['seller_id'])) {
                                $sellerChatQuery['seller_id'] = (int)$initialShipment['seller_id'];
                            }
                            if (!empty($initialShipment['product_id'])) {
                                $sellerChatQuery['product_id'] = (int)$initialShipment['product_id'];
                            }
                            $sellerChatHref = 'chat.php' . (!empty($sellerChatQuery) ? '?' . http_build_query($sellerChatQuery) : '');
                            ?>
                            <a href="<?= htmlspecialchars($sellerChatHref, ENT_QUOTES, 'UTF-8') ?>" id="btn-contact-seller"
                                class="inline-flex items-center justify-center gap-2 min-h-[40px] bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                <i class="ph-bold ph-chat-centered-text text-sm" aria-hidden="true"></i>
                                <span>Hubungi Penjual</span>
                            </a>
                        <?php endif; ?>
                    </div>
                </article>

                <!-- 2. Kartu Rute Pengiriman Logistik -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2.5 pb-4 border-b border-gray-100">
                        <h2 class="text-xs sm:text-[13px] font-bold text-[#272727]">
                            Rute Pengiriman Logistik
                        </h2>

                        <div class="inline-flex items-center gap-1.5 bg-[#F4F5F7] border border-gray-200/80 px-2.5 py-1 rounded-[2px] text-[11px]">
                            <i class="ph ph-truck text-xs text-gray-500" aria-hidden="true"></i>
                            <span class="text-gray-500">Nomor Resi:</span>
                            <strong id="track-resi-value" class="font-bold text-[#272727] tabular-nums">
                                <?= htmlspecialchars($initialShipment['resi'], ENT_QUOTES, 'UTF-8') ?>
                            </strong>
                            <button type="button" id="btn-copy-resi"
                                aria-label="Salin nomor resi"
                                title="Salin nomor resi"
                                class="ml-0.5 text-gray-500 hover:text-[#272727] transition cursor-pointer inline-flex items-center">
                                <i class="ph ph-copy text-xs" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="pt-4 relative">
                        <!-- Garis Penghubung Vertikal Asal -> Tujuan -->
                        <div class="absolute left-[4.5px] top-6 bottom-6 w-px border-l border-dashed border-gray-300" aria-hidden="true"></div>

                        <div class="space-y-5">
                            <!-- Titik Asal -->
                            <div class="relative pl-6">
                                <span class="absolute left-0 top-1 w-2.5 h-2.5 rounded-full bg-[#272727] ring-4 ring-white" aria-hidden="true"></span>
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-500">
                                    Alamat Asal Pengiriman
                                </p>
                                <p id="track-origin-title" class="text-xs sm:text-[13px] font-bold text-[#272727] mt-0.5 leading-snug">
                                    <?= htmlspecialchars($initialShipment['origin_title'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p id="track-origin-address" class="text-[11px] text-gray-500 mt-0.5 leading-relaxed">
                                    <?= htmlspecialchars($initialShipment['origin_address'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>

                            <!-- Titik Tujuan -->
                            <div class="relative pl-6">
                                <span class="absolute left-0 top-1 w-2.5 h-2.5 rounded-full bg-brand-yellow ring-4 ring-white" aria-hidden="true"></span>
                                <p class="text-[10px] font-bold uppercase tracking-wider text-[#9A7200]">
                                    Alamat Tujuan Penerima
                                </p>
                                <p id="track-dest-title" class="text-xs sm:text-[13px] font-bold text-[#272727] mt-0.5 leading-snug">
                                    <?= htmlspecialchars($initialShipment['dest_title'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p id="track-dest-address" class="text-[11px] text-gray-500 mt-0.5 leading-relaxed">
                                    <?= htmlspecialchars($initialShipment['dest_address'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                        </div>
                    </div>
                </article>

                <!-- 3. Kartu Status Tahapan Pengiriman -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-5">
                        <h2 class="text-xs sm:text-[13px] font-bold text-[#272727]">
                            Status Tahapan Pengiriman
                        </h2>

                        <span id="track-updated-badge"
                            class="inline-flex items-center bg-[#FFF8DC] border border-[#F5E09A] text-[#7A5900] text-[10px] font-bold px-2.5 py-1 rounded-[2px] tabular-nums">
                            Diperbarui: <?= htmlspecialchars($initialShipment['updated_time'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <!-- Banner Khusus Saat Pesanan Dibatalkan -->
                    <div id="track-cancelled-banner"
                        class="<?= $initialShipment['status_key'] === 'dibatalkan' ? '' : 'hidden ' ?>mb-4 bg-red-50 border border-red-200 px-3.5 py-3 rounded-[2px] flex items-start gap-2.5 text-xs text-red-900">
                        <i class="ph-fill ph-x-circle text-base text-red-600 shrink-0 mt-0.5" aria-hidden="true"></i>
                        <div class="leading-relaxed">
                            <p class="font-bold text-red-900">Pesanan Dibatalkan</p>
                            <p id="track-cancelled-reason" class="text-[11px] text-red-800 mt-0.5">
                                <?= $initialShipment['cancel_reason'] !== '' ? htmlspecialchars('Alasan pembatalan: ' . $initialShipment['cancel_reason'] . '.', ENT_QUOTES, 'UTF-8') : 'Pengiriman dihentikan karena pesanan telah dibatalkan oleh pembeli.' ?>
                            </p>
                        </div>
                    </div>

                    <!-- Stepper 4 Tahap Pengiriman -->
                    <div class="relative pt-1 pb-2" aria-label="Tahapan pengiriman paket">
                        <?php
                        $initCancelled = $initialShipment['status_key'] === 'dibatalkan';
                        $initProgress = $initCancelled ? 0 : min(100, max(0, (($initialShipment['active_step'] - 1) / 3) * 100));
                        ?>
                        <div class="hidden sm:block absolute top-[21px] left-[12.5%] right-[12.5%] h-[2px] bg-gray-200" aria-hidden="true">
                            <div id="stepper-progress-bar"
                                class="h-full <?= $initCancelled ? 'bg-red-400' : 'bg-[#272727]' ?> transition-all duration-300"
                                style="width: <?= number_format($initProgress, 4, '.', '') ?>%;"></div>
                        </div>

                        <ol id="track-stepper-list" class="relative z-10 grid grid-cols-2 sm:grid-cols-4 gap-y-5 gap-x-2 text-center">
                            <?php foreach ($initialShipment['steps'] as $idx => $step): ?>
                                <?php
                                $stepNum = $idx + 1;
                                $isDone = !$initCancelled && $stepNum < $initialShipment['active_step'];
                                $isActive = !$initCancelled && $stepNum === $initialShipment['active_step'];
                                if ($initCancelled) {
                                    $boxClass = $stepNum === 1
                                        ? 'bg-red-50 text-red-600 border border-red-200'
                                        : 'bg-[#F4F5F7] text-gray-300 border border-gray-200';
                                    $labelClass = $stepNum === 1 ? 'text-[11px] font-bold text-red-700' : 'text-[11px] font-medium text-gray-400';
                                    $timeClass = 'text-[10px] text-gray-400';
                                } elseif ($isDone) {
                                    $boxClass = 'bg-[#272727] text-white border border-[#272727]';
                                    $labelClass = 'text-[11px] font-bold text-[#272727]';
                                    $timeClass = 'text-[10px] text-gray-400';
                                } elseif ($isActive) {
                                    $isGreenStep = in_array($initialShipment['status_key'], ['tiba_di_tujuan', 'paket_diterima'], true);
                                    $boxClass = $isGreenStep
                                        ? 'bg-emerald-600 text-white border border-emerald-600 shadow-sm'
                                        : 'bg-brand-yellow text-[#272727] border border-brand-yellow shadow-sm';
                                    $labelClass = 'text-[11px] font-bold text-[#272727]';
                                    $timeClass = 'text-[10px] font-semibold text-[#272727]';
                                } else {
                                    $boxClass = 'bg-[#F4F5F7] text-gray-400 border border-gray-200';
                                    $labelClass = 'text-[11px] font-medium text-gray-400';
                                    $timeClass = 'text-[10px] text-gray-400';
                                }
                                ?>
                                <li class="flex flex-col items-center">
                                    <div class="w-9 h-9 rounded-lg flex items-center justify-center transition <?= $boxClass ?>">
                                        <i class="<?= htmlspecialchars($initCancelled && $stepNum === 1 ? 'ph-bold ph-x-circle' : $step['icon'], ENT_QUOTES, 'UTF-8') ?> text-base" aria-hidden="true"></i>
                                    </div>
                                    <p class="mt-2 leading-tight <?= $labelClass ?>">
                                        <?= htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                    <p class="mt-0.5 tabular-nums <?= $timeClass ?>">
                                        <?= htmlspecialchars($initCancelled && $stepNum > 1 ? '-' : $step['time'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </div>

                    <!-- 3 Kotak Ringkasan Waktu Pengiriman -->
                    <div class="mt-5 grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="bg-[#F8F9FA] border border-gray-200/70 px-3.5 py-3 rounded-[2px]">
                            <p class="text-[9px] font-bold uppercase tracking-wider text-gray-500">
                                Total Waktu Berjalan
                            </p>
                            <p id="track-metric-elapsed" class="mt-1 text-xs sm:text-[13px] font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars($initialShipment['metrics']['elapsed'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <div class="bg-[#F8F9FA] border border-gray-200/70 px-3.5 py-3 rounded-[2px]">
                            <p class="text-[9px] font-bold uppercase tracking-wider text-gray-500">
                                Waktu Berangkat
                            </p>
                            <p id="track-metric-departed" class="mt-1 text-xs sm:text-[13px] font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars($initialShipment['metrics']['departed'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <div id="track-metric-eta-card"
                            class="<?= $initCancelled ? 'bg-red-50 border border-red-200' : 'bg-[#FFF9E6] border border-[#F5E09A]/80' ?> px-3.5 py-3 rounded-[2px]">
                            <p id="track-metric-eta-label"
                                class="text-[9px] font-bold uppercase tracking-wider <?= $initCancelled ? 'text-red-700' : 'text-[#8F6900]' ?>">
                                <?= $initCancelled ? 'Status Akhir' : 'Estimasi Tiba' ?>
                            </p>
                            <p id="track-metric-eta" class="mt-1 text-xs sm:text-[13px] font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars($initialShipment['metrics']['eta'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>
                </article>

                <!-- 4. Banner Informasi Logistik Terkini -->
                <aside aria-label="Informasi logistik terkini"
                    class="bg-[#FFFBEB] border border-[#F3E2A2] px-4 py-3 rounded-[2px] flex items-start gap-2.5">
                    <i class="ph ph-info text-base text-[#272727] shrink-0 mt-0.5" aria-hidden="true"></i>
                    <p class="text-[11px] text-gray-700 leading-relaxed">
                        <strong class="font-bold text-[#272727]">Informasi Logistik Terkini:</strong>
                        Data diperbarui secara berkala berdasarkan checkpoint barcode scanner kurir ekspedisi
                        <span id="track-notice-courier"><?= htmlspecialchars($initialShipment['courier_full'], ENT_QUOTES, 'UTF-8') ?></span>.
                        Segala kendala pengiriman dilindungi oleh
                        <a href="help.php" class="font-bold text-[#272727] underline underline-offset-2 hover:text-[#926B00] transition">
                            Garansi Tepat Waktu Loot-E
                        </a>.
                    </p>
                </aside>

                <!-- 5. Kartu Riwayat Perjalanan Paket -->
                <article class="bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-5">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-4 border-b border-gray-100">
                        <h2 class="text-xs sm:text-[13px] font-bold text-[#272727]">
                            Riwayat Perjalanan Paket
                        </h2>
                        <span id="track-checkpoint-count" class="text-[11px] font-medium text-gray-500 tabular-nums">
                            <?= count($initialShipment['checkpoints']) ?> Checkpoint Tercatat
                        </span>
                    </div>

                    <ol id="track-checkpoint-list" class="mt-4 relative space-y-4">
                        <?php foreach ($initialShipment['checkpoints'] as $cpIdx => $cp): ?>
                            <?php
                            $isLatest = !empty($cp['latest']);
                            $isCancelledItem = !empty($cp['is_cancelled']);
                            ?>
                            <li class="relative pl-6">
                                <?php if ($cpIdx < count($initialShipment['checkpoints']) - 1): ?>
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
            </section>

            <!-- KOLOM KANAN: Peta Logistik Live -->
            <aside id="logistics-map-card"
                aria-label="Peta logistik live pengiriman"
                class="lg:col-span-5 bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] overflow-hidden flex flex-col lg:sticky lg:top-24">

                <!-- Area Canvas Peta -->
                <div id="logistics-map-canvas"
                    class="logistics-map-canvas relative w-full h-[520px] sm:h-[580px] lg:h-[630px] overflow-hidden select-none">

                    <!-- Bar Overlay Atas: Badge Live + Switch Map View / Satelit -->
                    <div class="absolute top-3.5 inset-x-3.5 z-20 flex items-center justify-between gap-2">
                        <div class="inline-flex items-center gap-2 bg-[#272727] text-white text-[11px] font-bold px-3 py-1.5 rounded-[3px] shadow-md">
                            <span id="map-live-dot" class="w-2 h-2 rounded-full bg-brand-yellow shrink-0" aria-hidden="true"></span>
                            <span id="map-header-label">
                                Peta Logistik Live (<?= htmlspecialchars($initialShipment['courier_short'], ENT_QUOTES, 'UTF-8') ?>)
                            </span>
                        </div>

                        <div role="group" aria-label="Mode tampilan peta"
                            class="inline-flex items-center bg-white/95 border border-gray-200/90 p-0.5 rounded-[3px] shadow-sm">
                            <button type="button" id="btn-map-standard" aria-pressed="true"
                                class="px-2.5 py-1 text-[10px] font-bold bg-[#272727] text-white rounded-[2px] transition cursor-pointer">
                                Map View
                            </button>
                            <button type="button" id="btn-map-satellite" aria-pressed="false"
                                class="px-2.5 py-1 text-[10px] font-semibold text-gray-600 hover:text-[#272727] rounded-[2px] transition cursor-pointer">
                                Satelit
                            </button>
                        </div>
                    </div>

                    <!-- Viewport Peta Vektor Interaktif (Mendukung Zoom & Recenter) -->
                    <div id="map-viewport-layer" class="map-viewport-layer absolute inset-0 w-full h-full">
                        <!-- Latar Jalan & Blok Kartografi -->
                        <svg viewBox="0 0 500 640" preserveAspectRatio="xMidYMid slice"
                            class="w-full h-full block" aria-hidden="true">
                            <rect class="map-block" x="18" y="30" width="95" height="72" rx="4" />
                            <rect class="map-block" x="135" y="24" width="110" height="82" rx="4" />
                            <rect class="map-block" x="270" y="34" width="90" height="68" rx="4" />
                            <rect class="map-block" x="385" y="28" width="95" height="90" rx="4" />
                            <rect class="map-park" x="285" y="128" width="84" height="64" rx="8" />
                            <rect class="map-block" x="22" y="130" width="88" height="95" rx="4" />
                            <rect class="map-block" x="138" y="135" width="118" height="86" rx="4" />
                            <rect class="map-block" x="390" y="142" width="90" height="88" rx="4" />
                            <rect class="map-block" x="26" y="255" width="96" height="92" rx="4" />
                            <rect class="map-block" x="148" y="252" width="108" height="96" rx="4" />
                            <rect class="map-block" x="282" y="254" width="94" height="90" rx="4" />
                            <rect class="map-block" x="398" y="260" width="82" height="96" rx="4" />
                            <rect class="map-park" x="26" y="378" width="98" height="86" rx="8" />
                            <rect class="map-block" x="148" y="376" width="112" height="92" rx="4" />
                            <rect class="map-block" x="286" y="374" width="90" height="96" rx="4" />
                            <rect class="map-block" x="396" y="382" width="86" height="84" rx="4" />
                            <rect class="map-block" x="24" y="492" width="102" height="106" rx="4" />
                            <rect class="map-block" x="150" y="496" width="110" height="98" rx="4" />
                            <rect class="map-block" x="286" y="494" width="92" height="102" rx="4" />
                            <rect class="map-block" x="398" y="494" width="84" height="106" rx="4" />

                            <!-- Jaringan Jalan Sekunder (Putih) -->
                            <g class="map-road-minor" fill="none" stroke-width="5" stroke-linecap="round">
                                <path d="M 0 116 L 500 124" />
                                <path d="M 0 238 L 500 246" />
                                <path d="M 0 362 L 500 356" />
                                <path d="M 0 480 L 500 486" />
                                <path d="M 124 0 L 136 640" />
                                <path d="M 264 0 L 274 640" />
                                <path d="M 380 0 L 388 640" />
                            </g>

                            <!-- Jalan Arteri Utama (Kuning Kartografi) -->
                            <g class="map-road-major" fill="none" stroke-width="8" stroke-linecap="round">
                                <path d="M -10 175 Q 180 188 510 154" />
                                <path d="M -10 424 Q 210 412 510 444" />
                                <path d="M 205 -10 Q 222 300 198 650" />
                                <path d="M 332 -10 Q 348 290 425 650" />
                            </g>
                        </svg>

                        <!-- Overlay Rute SVG Presisi Persentase -->
                        <svg viewBox="0 0 100 100" preserveAspectRatio="none"
                            class="absolute inset-0 w-full h-full pointer-events-none" aria-hidden="true">
                            <path id="map-route-done"
                                class="route-done-path"
                                d="M 22 22 Q 40 40 57 64"
                                fill="none"
                                stroke-width="3"
                                vector-effect="non-scaling-stroke"
                                stroke-linecap="round" />

                            <path id="map-route-remaining"
                                d="M 57 64 Q 67 42 73 20"
                                fill="none"
                                stroke="#FFC914"
                                stroke-width="3"
                                stroke-dasharray="7 6"
                                vector-effect="non-scaling-stroke"
                                stroke-linecap="round" />
                        </svg>

                        <!-- Marker Asal -->
                        <div class="absolute z-10 -translate-x-1/2 -translate-y-1/2"
                            style="left: 22%; top: 22%;">
                            <span id="map-origin-pin"
                                class="absolute bottom-full left-1/2 -translate-x-1/2 mb-1.5 bg-[#272727] text-white text-[10px] font-bold px-2 py-0.5 rounded-[2px] shadow-sm whitespace-nowrap max-w-[140px] truncate">
                                <?= htmlspecialchars($initialShipment['map']['origin_pin'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <div class="w-6 h-6 bg-[#272727] text-white rounded-[4px] border border-white/80 shadow flex items-center justify-center">
                                <i class="ph-bold ph-package text-xs" aria-hidden="true"></i>
                            </div>
                        </div>

                        <!-- Marker Tujuan -->
                        <div class="absolute z-10 -translate-x-1/2 -translate-y-1/2"
                            style="left: 73%; top: 20%;">
                            <span id="map-dest-pin"
                                class="absolute bottom-full left-1/2 -translate-x-1/2 mb-1.5 bg-[#272727] text-white text-[10px] font-bold px-2 py-0.5 rounded-[2px] shadow-sm whitespace-nowrap max-w-[150px] truncate">
                                <?= htmlspecialchars($initialShipment['map']['dest_pin'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <div class="w-7 h-7 bg-[#B91C1C] text-white rounded-full ring-2 ring-white shadow-md flex items-center justify-center">
                                <i class="ph-fill ph-map-pin text-sm" aria-hidden="true"></i>
                            </div>
                        </div>

                        <!-- Marker Posisi Truk & Popup Hub Aktif -->
                        <div id="map-truck-anchor"
                            class="absolute z-10 -translate-x-1/2 -translate-y-1/2"
                            style="left: <?= (int)$initialShipment['map']['truck_x'] ?>%; top: <?= (int)$initialShipment['map']['truck_y'] ?>%;">

                            <div id="map-hub-popup"
                                class="absolute bottom-full left-1/2 -translate-x-1/2 mb-3 w-[224px] sm:w-[244px] bg-[#272727]/95 text-white rounded-[4px] border border-white/10 shadow-xl p-3.5">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="flex items-start gap-2 min-w-0">
                                        <span id="map-hub-dot" class="w-2 h-2 rounded-full bg-brand-yellow shrink-0 mt-1" aria-hidden="true"></span>
                                        <h3 id="map-hub-title" class="text-xs font-bold text-white leading-snug">
                                            <?= htmlspecialchars($initialShipment['map']['hub_title'], ENT_QUOTES, 'UTF-8') ?>
                                        </h3>
                                    </div>
                                    <span id="map-hub-time" class="text-[10px] text-gray-400 shrink-0 tabular-nums leading-tight text-right">
                                        <?= htmlspecialchars($initialShipment['map']['hub_time'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>

                                <p id="map-hub-address" class="mt-1.5 text-[10px] text-gray-300 leading-relaxed line-clamp-2">
                                    <?= htmlspecialchars($initialShipment['map']['hub_address'], ENT_QUOTES, 'UTF-8') ?>
                                </p>

                                <div class="mt-2.5 pt-2.5 border-t border-white/10 flex items-center justify-between gap-2 text-[10px]">
                                    <span class="text-gray-400 shrink-0">Rute Lanjutan:</span>
                                    <span class="inline-flex items-center gap-1 font-bold text-brand-yellow text-right leading-tight">
                                        <span id="map-hub-next"><?= htmlspecialchars($initialShipment['map']['next_route'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <i class="ph-bold ph-arrow-right text-[11px] shrink-0" aria-hidden="true"></i>
                                    </span>
                                </div>

                                <span class="absolute left-1/2 -bottom-1.5 -translate-x-1/2 w-3 h-3 bg-[#272727] rotate-45 border-r border-b border-white/10" aria-hidden="true"></span>
                            </div>

                            <div id="map-truck-marker"
                                class="w-9 h-9 bg-brand-yellow text-[#272727] rounded-lg border-2 border-white shadow-lg flex items-center justify-center">
                                <i class="ph-bold ph-truck text-base" aria-hidden="true"></i>
                            </div>
                        </div>
                    </div>

                    <!-- Kontrol Peta (Pojok Kiri Bawah) -->
                    <div class="absolute bottom-4 left-3.5 z-20 flex flex-col gap-1.5" role="group" aria-label="Kontrol zoom peta">
                        <button type="button" id="btn-map-expand"
                            aria-label="Perbesar tampilan peta"
                            title="Perbesar tampilan peta"
                            class="w-8 h-8 bg-white hover:bg-gray-50 border border-gray-200/90 shadow-sm rounded-[2px] flex items-center justify-center text-[#272727] transition cursor-pointer">
                            <i id="icon-map-expand" class="ph ph-corners-out text-sm" aria-hidden="true"></i>
                        </button>
                        <button type="button" id="btn-map-zoom-in"
                            aria-label="Perbesar peta"
                            title="Perbesar peta"
                            class="w-8 h-8 bg-white hover:bg-gray-50 border border-gray-200/90 shadow-sm rounded-[2px] flex items-center justify-center text-[#272727] transition cursor-pointer">
                            <i class="ph-bold ph-plus text-xs" aria-hidden="true"></i>
                        </button>
                        <button type="button" id="btn-map-zoom-out"
                            aria-label="Perkecil peta"
                            title="Perkecil peta"
                            class="w-8 h-8 bg-white hover:bg-gray-50 border border-gray-200/90 shadow-sm rounded-[2px] flex items-center justify-center text-[#272727] transition cursor-pointer">
                            <i class="ph-bold ph-minus text-xs" aria-hidden="true"></i>
                        </button>
                        <button type="button" id="btn-map-recenter"
                            aria-label="Pusatkan ulang peta"
                            title="Pusatkan ulang peta"
                            class="w-8 h-8 bg-white hover:bg-gray-50 border border-gray-200/90 shadow-sm rounded-[2px] flex items-center justify-center text-[#272727] transition cursor-pointer">
                            <i class="ph ph-crosshair text-sm" aria-hidden="true"></i>
                        </button>
                    </div>

                    <!-- Kartu Keterangan Rute (Pojok Kanan Bawah) -->
                    <div class="absolute bottom-4 right-3.5 z-20 bg-white/95 border border-gray-200/90 shadow-md rounded-[3px] px-3.5 py-2.5 max-w-[232px]">
                        <p class="text-[10px] font-bold text-[#272727] mb-1.5">Keterangan Rute:</p>
                        <ul class="space-y-1 text-[10px] text-gray-600 leading-snug">
                            <li class="flex items-start gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-[#272727] shrink-0 mt-1" aria-hidden="true"></span>
                                <span id="map-legend-origin"><?= htmlspecialchars($initialShipment['map']['legend_origin'], ENT_QUOTES, 'UTF-8') ?></span>
                            </li>
                            <li class="flex items-start gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-brand-yellow shrink-0 mt-1" aria-hidden="true"></span>
                                <span id="map-legend-current"><?= htmlspecialchars($initialShipment['map']['legend_current'], ENT_QUOTES, 'UTF-8') ?></span>
                            </li>
                            <li class="flex items-start gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-[#B91C1C] shrink-0 mt-1" aria-hidden="true"></span>
                                <span id="map-legend-dest"><?= htmlspecialchars($initialShipment['map']['legend_dest'], ENT_QUOTES, 'UTF-8') ?></span>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Footer Metadata Peta -->
                <div class="bg-[#F8F9FA] border-t border-gray-200/80 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2 text-[10px] text-gray-500">
                    <span class="inline-flex items-center gap-1.5 tabular-nums">
                        <i class="ph ph-map-pin text-xs text-gray-400" aria-hidden="true"></i>
                        <span>Koordinat GPS: <strong id="map-gps-coords" class="font-medium text-gray-600"><?= htmlspecialchars($initialShipment['map']['gps'], ENT_QUOTES, 'UTF-8') ?></strong></span>
                    </span>
                    <span id="map-service-meta" class="text-right">
                        <?= htmlspecialchars($initialShipment['map']['service_meta'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
            </aside>
        </div>
    </main>

    <!-- Modal Dialog Konfirmasi Batalkan Pesanan -->
    <dialog id="modal-cancel-order"
        aria-labelledby="cancel-modal-title"
        aria-describedby="cancel-modal-desc"
        class="bg-white border border-gray-200 p-0 max-w-md w-[calc(100%-2rem)] shadow-2xl m-auto overflow-hidden">
        <div class="h-1 bg-red-600" aria-hidden="true"></div>
        <div class="p-5 sm:p-6">
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="w-11 h-11 rounded-full bg-red-50 border border-red-200 text-red-600 flex items-center justify-center shrink-0">
                        <i class="ph-bold ph-warning-circle text-xl" aria-hidden="true"></i>
                    </div>
                    <div class="min-w-0">
                        <h2 id="cancel-modal-title" class="text-base font-extrabold text-[#111827] leading-snug">
                            Batalkan Pesanan?
                        </h2>
                        <p id="cancel-modal-order-meta" class="text-xs font-semibold text-gray-500 mt-0.5 tabular-nums truncate">
                            Order ID: <?= htmlspecialchars($initialShipment['order_code'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                </div>

                <button type="button" id="btn-cancel-modal-close"
                    aria-label="Tutup dialog pembatalan"
                    class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition cursor-pointer shrink-0">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>

            <div id="cancel-modal-desc" class="mt-4 bg-red-50/70 border border-red-200/80 p-3.5 text-xs text-gray-700 leading-relaxed space-y-1.5">
                <p class="font-bold text-[#272727]" id="cancel-modal-shipment-label">
                    Pengiriman <?= htmlspecialchars($initialShipment['shipment_code'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($initialShipment['courier_badge'], ENT_QUOTES, 'UTF-8') ?>)
                </p>
                <p>
                    Tindakan ini akan membatalkan pesanan dan mengubah statusnya menjadi <strong class="font-bold text-red-700">Dibatalkan</strong>.
                </p>
                <p class="text-[11px] text-gray-600">
                    Stok barang akan dikembalikan dan dana Rekber Loot-E akan diproses kembali sesuai ketentuan pembatalan.
                </p>
            </div>

            <form method="POST" action="lacak_pesanan.php?id=<?= (int)$initialShipment['id'] ?>" id="form-cancel-order" class="mt-4 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="batalkan_pesanan" />
                <input type="hidden" name="order_id" id="cancel-modal-order-id" value="<?= (int)$initialShipment['id'] ?>" />

                <div>
                    <label for="cancel-reason-select" class="block text-xs font-semibold text-gray-700 mb-1.5">
                        Alasan Pembatalan
                    </label>
                    <select id="cancel-reason-select" name="alasan_batal" required
                        class="w-full h-10 px-3 bg-white border border-gray-300 rounded-[2px] text-xs sm:text-[13px] text-[#272727] focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition cursor-pointer">
                        <option value="Ingin mengubah alamat atau detail pengiriman">Ingin mengubah alamat atau detail pengiriman</option>
                        <option value="Pengiriman memakan waktu lebih lama dari perkiraan">Pengiriman memakan waktu lebih lama dari perkiraan</option>
                        <option value="Ingin mengganti produk atau penjual lain">Ingin mengganti produk atau penjual lain</option>
                        <option value="Berubah pikiran">Berubah pikiran</option>
                    </select>
                </div>

                <div class="pt-2 border-t border-gray-100 flex flex-col-reverse sm:flex-row gap-2.5">
                    <button type="button" id="btn-cancel-modal-back"
                        class="sm:w-28 min-h-[44px] border border-gray-300 hover:bg-gray-50 text-gray-700 font-semibold text-xs py-2.5 px-4 rounded-[2px] transition cursor-pointer">
                        Kembali
                    </button>
                    <button type="submit" id="btn-cancel-modal-confirm"
                        class="flex-1 min-h-[44px] bg-red-600 hover:bg-red-700 active:scale-[0.99] text-white font-bold text-xs sm:text-sm py-2.5 px-4 rounded-[2px] transition cursor-pointer">
                        Ya, Batalkan Pesanan
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Toast Notifikasi -->
    <div id="track-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <!-- Footer & Help FAB -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function () {
            let currentShipment = <?= json_encode($initialShipment, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const csrfToken = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;
            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            let mapZoom = 1;
            let isExpandedMap = false;
            let toastTimer = null;
            let demoShipTimer = null;
            let demoArriveTimer = null;

            const DEMO_SHIP_DELAY_MS = 12000;
            const DEMO_ARRIVE_DELAY_MS = 15000;

            const el = {
                shipmentCode: document.getElementById('track-shipment-code'),
                statusBadge: document.getElementById('track-status-badge'),
                courierBadge: document.getElementById('track-courier-badge'),
                shipDate: document.getElementById('track-ship-date'),
                orderIdBtn: document.getElementById('btn-copy-order-id'),
                cancelWrap: document.getElementById('cancel-action-wrap'),
                contactBtn: document.getElementById('btn-contact-seller'),
                resiVal: document.getElementById('track-resi-value'),
                copyResiBtn: document.getElementById('btn-copy-resi'),
                originTitle: document.getElementById('track-origin-title'),
                originAddress: document.getElementById('track-origin-address'),
                destTitle: document.getElementById('track-dest-title'),
                destAddress: document.getElementById('track-dest-address'),
                updatedBadge: document.getElementById('track-updated-badge'),
                cancelledBanner: document.getElementById('track-cancelled-banner'),
                cancelledReason: document.getElementById('track-cancelled-reason'),
                stepperProgress: document.getElementById('stepper-progress-bar'),
                stepperList: document.getElementById('track-stepper-list'),
                metricElapsed: document.getElementById('track-metric-elapsed'),
                metricDeparted: document.getElementById('track-metric-departed'),
                metricEtaCard: document.getElementById('track-metric-eta-card'),
                metricEtaLabel: document.getElementById('track-metric-eta-label'),
                metricEta: document.getElementById('track-metric-eta'),
                noticeCourier: document.getElementById('track-notice-courier'),
                checkpointCount: document.getElementById('track-checkpoint-count'),
                checkpointList: document.getElementById('track-checkpoint-list'),
                mapCanvas: document.getElementById('logistics-map-canvas'),
                mapViewport: document.getElementById('map-viewport-layer'),
                mapLiveDot: document.getElementById('map-live-dot'),
                mapHeaderLabel: document.getElementById('map-header-label'),
                btnMapStd: document.getElementById('btn-map-standard'),
                btnMapSat: document.getElementById('btn-map-satellite'),
                btnMapExpand: document.getElementById('btn-map-expand'),
                iconMapExpand: document.getElementById('icon-map-expand'),
                btnZoomIn: document.getElementById('btn-map-zoom-in'),
                btnZoomOut: document.getElementById('btn-map-zoom-out'),
                btnRecenter: document.getElementById('btn-map-recenter'),
                mapOriginPin: document.getElementById('map-origin-pin'),
                mapDestPin: document.getElementById('map-dest-pin'),
                mapTruckAnchor: document.getElementById('map-truck-anchor'),
                mapTruckMarker: document.getElementById('map-truck-marker'),
                mapHubDot: document.getElementById('map-hub-dot'),
                mapHubTitle: document.getElementById('map-hub-title'),
                mapHubTime: document.getElementById('map-hub-time'),
                mapHubAddress: document.getElementById('map-hub-address'),
                mapHubNext: document.getElementById('map-hub-next'),
                mapLegendOrigin: document.getElementById('map-legend-origin'),
                mapLegendCurrent: document.getElementById('map-legend-current'),
                mapLegendDest: document.getElementById('map-legend-dest'),
                mapGps: document.getElementById('map-gps-coords'),
                mapServiceMeta: document.getElementById('map-service-meta'),
                mapRouteDone: document.getElementById('map-route-done'),
                mapRouteRemaining: document.getElementById('map-route-remaining'),
                cancelModal: document.getElementById('modal-cancel-order'),
                cancelModalMeta: document.getElementById('cancel-modal-order-meta'),
                cancelModalShipLabel: document.getElementById('cancel-modal-shipment-label'),
                cancelForm: document.getElementById('form-cancel-order'),
                cancelCloseBtn: document.getElementById('btn-cancel-modal-close'),
                cancelBackBtn: document.getElementById('btn-cancel-modal-back'),
                toast: document.getElementById('track-toast')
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
                toastTimer = setTimeout(function () {
                    el.toast.classList.add('hidden');
                }, 4000);
            }

            function copyText(value, label) {
                if (!value) return;
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(value).then(function () {
                        showToast(label + ' ' + value + ' berhasil disalin.', 'info');
                    }).catch(function () {
                        showToast(label + ': ' + value, 'info');
                    });
                } else {
                    showToast(label + ': ' + value, 'info');
                }
            }

            function getStatusBadgeClass(statusKey) {
                if (statusKey === 'dibatalkan') {
                    return 'inline-flex items-center bg-red-100 text-red-700 border border-red-200 text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none';
                }
                if (statusKey === 'tiba_di_tujuan' || statusKey === 'paket_diterima') {
                    return 'inline-flex items-center bg-emerald-100 text-emerald-800 border border-emerald-200 text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none';
                }
                return 'inline-flex items-center bg-[#FFC914] text-[#272727] text-[10px] font-bold px-2.5 py-1 rounded-[3px] leading-none';
            }

            function renderCancelAction(shipment) {
                if (!el.cancelWrap) return;
                el.cancelWrap.innerHTML = '';

                if (shipment.status_key === 'dibatalkan') {
                    const span = document.createElement('span');
                    span.className = 'inline-flex items-center gap-1.5 text-xs font-semibold text-red-600';
                    span.innerHTML = '<i class="ph-fill ph-x-circle text-sm" aria-hidden="true"></i><span>Pesanan Dibatalkan</span>';
                    el.cancelWrap.appendChild(span);
                    return;
                }

                if (!shipment.can_cancel) {
                    const span = document.createElement('span');
                    span.className = 'inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700';
                    const text = shipment.status_key === 'paket_diterima'
                        ? 'Pesanan telah diterima'
                        : 'Paket sudah tiba di lokasi tujuan';
                    span.innerHTML = '<i class="ph-fill ph-check-circle text-sm" aria-hidden="true"></i><span></span>';
                    span.querySelector('span').textContent = text;
                    el.cancelWrap.appendChild(span);
                    return;
                }

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.id = 'btn-open-cancel-modal';
                btn.className = 'min-h-[36px] py-1 text-xs font-semibold text-gray-500 hover:text-red-600 underline underline-offset-4 decoration-gray-300 hover:decoration-red-400 transition cursor-pointer';
                btn.textContent = 'Batalkan Pesanan';
                btn.addEventListener('click', openCancelModal);
                el.cancelWrap.appendChild(btn);
            }

            function renderStepper(shipment) {
                if (!el.stepperList) return;
                const isCancelled = shipment.status_key === 'dibatalkan';
                const isGreenFinal = shipment.status_key === 'tiba_di_tujuan' || shipment.status_key === 'paket_diterima';
                const activeStep = Number(shipment.active_step || 1);
                const progressPct = isCancelled ? 0 : Math.min(100, Math.max(0, ((activeStep - 1) / 3) * 100));

                if (el.stepperProgress) {
                    el.stepperProgress.style.width = progressPct + '%';
                    el.stepperProgress.className = isCancelled
                        ? 'h-full bg-red-400 transition-all duration-300'
                        : 'h-full bg-[#272727] transition-all duration-300';
                }

                if (el.cancelledBanner) {
                    el.cancelledBanner.classList.toggle('hidden', !isCancelled);
                }
                if (el.cancelledReason && shipment.cancel_reason) {
                    el.cancelledReason.textContent = 'Alasan pembatalan: ' + shipment.cancel_reason + '.';
                }

                el.stepperList.innerHTML = '';
                shipment.steps.forEach(function (step, idx) {
                    const num = idx + 1;
                    const isDone = !isCancelled && num < activeStep;
                    const isActive = !isCancelled && num === activeStep;

                    const li = document.createElement('li');
                    li.className = 'flex flex-col items-center';

                    let boxClass = 'bg-[#F4F5F7] text-gray-400 border border-gray-200';
                    let labelClass = 'text-[11px] font-medium text-gray-400';
                    let timeClass = 'text-[10px] text-gray-400';

                    if (isCancelled) {
                        boxClass = num === 1
                            ? 'bg-red-50 text-red-600 border border-red-200'
                            : 'bg-[#F4F5F7] text-gray-300 border border-gray-200';
                        labelClass = num === 1
                            ? 'text-[11px] font-bold text-red-700'
                            : 'text-[11px] font-medium text-gray-400';
                    } else if (isDone) {
                        boxClass = 'bg-[#272727] text-white border border-[#272727]';
                        labelClass = 'text-[11px] font-bold text-[#272727]';
                    } else if (isActive) {
                        boxClass = isGreenFinal
                            ? 'bg-emerald-600 text-white border border-emerald-600 shadow-sm'
                            : 'bg-brand-yellow text-[#272727] border border-brand-yellow shadow-sm';
                        labelClass = 'text-[11px] font-bold text-[#272727]';
                        timeClass = 'text-[10px] font-semibold text-[#272727]';
                    }

                    const iconBox = document.createElement('div');
                    iconBox.className = 'w-9 h-9 rounded-lg flex items-center justify-center transition ' + boxClass;
                    const icon = document.createElement('i');
                    icon.className = (isCancelled && num === 1 ? 'ph-bold ph-x-circle' : step.icon) + ' text-base';
                    icon.setAttribute('aria-hidden', 'true');
                    iconBox.appendChild(icon);

                    const labelP = document.createElement('p');
                    labelP.className = 'mt-2 leading-tight ' + labelClass;
                    labelP.textContent = step.label;

                    const timeP = document.createElement('p');
                    timeP.className = 'mt-0.5 tabular-nums ' + timeClass;
                    timeP.textContent = isCancelled && num > 1 ? '-' : step.time;

                    li.appendChild(iconBox);
                    li.appendChild(labelP);
                    li.appendChild(timeP);
                    el.stepperList.appendChild(li);
                });
            }

            function renderCheckpoints(shipment) {
                if (!el.checkpointList) return;
                const list = shipment.checkpoints || [];
                if (el.checkpointCount) {
                    el.checkpointCount.textContent = list.length + ' Checkpoint Tercatat';
                }

                el.checkpointList.innerHTML = '';
                list.forEach(function (cp, idx) {
                    const isLatest = Boolean(cp.latest);
                    const isCancelledItem = Boolean(cp.is_cancelled);
                    const li = document.createElement('li');
                    li.className = 'relative pl-6';

                    if (idx < list.length - 1) {
                        const line = document.createElement('span');
                        line.className = 'absolute left-[4.5px] top-3 -bottom-5 w-px bg-gray-200';
                        line.setAttribute('aria-hidden', 'true');
                        li.appendChild(line);
                    }

                    const dot = document.createElement('span');
                    dot.setAttribute('aria-hidden', 'true');
                    if (isCancelledItem) {
                        dot.className = 'absolute left-0 top-3.5 bg-red-600 w-2.5 h-2.5 rounded-full ring-4 ring-white';
                    } else if (isLatest) {
                        dot.className = 'absolute left-0 top-3.5 bg-brand-yellow w-2.5 h-2.5 rounded-full ring-4 ring-white';
                    } else {
                        dot.className = 'absolute left-0 top-1.5 bg-[#272727] w-2.5 h-2.5 rounded-full ring-4 ring-white';
                    }
                    li.appendChild(dot);

                    if (isLatest) {
                        const box = document.createElement('div');
                        box.className = isCancelledItem
                            ? 'bg-red-50 border border-red-200 px-3.5 py-3 rounded-[2px]'
                            : 'bg-[#FFFBEB] border border-[#F5E09A]/80 px-3.5 py-3 rounded-[2px]';

                        const topRow = document.createElement('div');
                        topRow.className = 'flex flex-wrap items-center justify-between gap-2';

                        const leftWrap = document.createElement('div');
                        leftWrap.className = 'flex flex-wrap items-center gap-2';

                        const h3 = document.createElement('h3');
                        h3.className = isCancelledItem ? 'text-xs font-bold text-red-900' : 'text-xs font-bold text-[#272727]';
                        h3.textContent = cp.title;

                        const badge = document.createElement('span');
                        badge.className = isCancelledItem
                            ? 'bg-red-600 text-white text-[9px] font-extrabold uppercase tracking-wide px-1.5 py-0.5 rounded-[2px]'
                            : 'bg-brand-yellow text-[#272727] text-[9px] font-extrabold uppercase tracking-wide px-1.5 py-0.5 rounded-[2px]';
                        badge.textContent = isCancelledItem ? 'Dibatalkan' : 'Terbaru';

                        leftWrap.appendChild(h3);
                        leftWrap.appendChild(badge);

                        const timeEl = document.createElement('time');
                        timeEl.className = isCancelledItem
                            ? 'text-[10px] font-semibold text-red-700 tabular-nums'
                            : 'text-[10px] font-semibold text-[#8F6900] tabular-nums';
                        timeEl.textContent = cp.time;

                        topRow.appendChild(leftWrap);
                        topRow.appendChild(timeEl);

                        const descP = document.createElement('p');
                        descP.className = isCancelledItem
                            ? 'mt-1 text-[11px] text-red-800 leading-relaxed'
                            : 'mt-1 text-[11px] text-gray-600 leading-relaxed';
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

            function renderMap(shipment) {
                const m = shipment.map;
                const isCancelled = shipment.status_key === 'dibatalkan';
                const isDelivered = shipment.status_key === 'tiba_di_tujuan' || shipment.status_key === 'paket_diterima';

                if (el.mapHeaderLabel) {
                    el.mapHeaderLabel.textContent = 'Peta Logistik Live (' + shipment.courier_short + ')';
                }
                if (el.mapLiveDot) {
                    el.mapLiveDot.className = isCancelled
                        ? 'w-2 h-2 rounded-full bg-red-500 shrink-0'
                        : (isDelivered ? 'w-2 h-2 rounded-full bg-emerald-400 shrink-0' : 'w-2 h-2 rounded-full bg-brand-yellow shrink-0');
                }
                if (el.mapOriginPin) el.mapOriginPin.textContent = m.origin_pin;
                if (el.mapDestPin) el.mapDestPin.textContent = m.dest_pin;
                if (el.mapHubTitle) el.mapHubTitle.textContent = m.hub_title;
                if (el.mapHubTime) el.mapHubTime.textContent = m.hub_time;
                if (el.mapHubAddress) el.mapHubAddress.textContent = m.hub_address;
                if (el.mapHubNext) el.mapHubNext.textContent = m.next_route;
                if (el.mapHubDot) {
                    el.mapHubDot.className = isCancelled
                        ? 'w-2 h-2 rounded-full bg-red-500 shrink-0 mt-1'
                        : (isDelivered ? 'w-2 h-2 rounded-full bg-emerald-400 shrink-0 mt-1' : 'w-2 h-2 rounded-full bg-brand-yellow shrink-0 mt-1');
                }
                if (el.mapTruckAnchor) {
                    el.mapTruckAnchor.style.left = m.truck_x + '%';
                    el.mapTruckAnchor.style.top = m.truck_y + '%';
                }
                if (el.mapTruckMarker) {
                    el.mapTruckMarker.className = isCancelled
                        ? 'w-9 h-9 bg-red-600 text-white rounded-lg border-2 border-white shadow-lg flex items-center justify-center'
                        : (isDelivered
                            ? 'w-9 h-9 bg-emerald-600 text-white rounded-lg border-2 border-white shadow-lg flex items-center justify-center'
                            : 'w-9 h-9 bg-brand-yellow text-[#272727] rounded-lg border-2 border-white shadow-lg flex items-center justify-center');
                }
                if (el.mapLegendOrigin) el.mapLegendOrigin.textContent = m.legend_origin;
                if (el.mapLegendCurrent) el.mapLegendCurrent.textContent = m.legend_current;
                if (el.mapLegendDest) el.mapLegendDest.textContent = m.legend_dest;
                if (el.mapGps) el.mapGps.textContent = m.gps;
                if (el.mapServiceMeta) el.mapServiceMeta.textContent = m.service_meta;

                const tx = Number(m.truck_x);
                const ty = Number(m.truck_y);
                if (el.mapRouteDone) {
                    const cx1 = ((22 + tx) / 2 + 2).toFixed(1);
                    const cy1 = ((22 + ty) / 2 - 3).toFixed(1);
                    el.mapRouteDone.setAttribute('d', 'M 22 22 Q ' + cx1 + ' ' + cy1 + ' ' + tx + ' ' + ty);
                }
                if (el.mapRouteRemaining) {
                    const cx2 = ((tx + 73) / 2 + 2).toFixed(1);
                    const cy2 = ((ty + 20) / 2).toFixed(1);
                    el.mapRouteRemaining.setAttribute('d', 'M ' + tx + ' ' + ty + ' Q ' + cx2 + ' ' + cy2 + ' 73 20');
                    el.mapRouteRemaining.setAttribute('stroke', isCancelled ? '#DC2626' : (isDelivered ? '#16A34A' : '#FFC914'));
                }
            }

            function renderShipment(shipment) {
                if (!shipment) return;
                currentShipment = shipment;

                document.title = 'Lacak Pesanan ' + shipment.shipment_code + ' | Loot-E';

                if (el.shipmentCode) el.shipmentCode.textContent = shipment.shipment_code;
                if (el.statusBadge) {
                    el.statusBadge.textContent = shipment.status_label;
                    el.statusBadge.className = getStatusBadgeClass(shipment.status_key);
                }
                if (el.courierBadge) el.courierBadge.textContent = shipment.courier_badge;
                if (el.shipDate) el.shipDate.textContent = shipment.ship_date;
                if (el.orderIdBtn) el.orderIdBtn.textContent = shipment.order_code;
                if (el.resiVal) el.resiVal.textContent = shipment.resi;
                if (el.originTitle) el.originTitle.textContent = shipment.origin_title;
                if (el.originAddress) el.originAddress.textContent = shipment.origin_address;
                if (el.destTitle) el.destTitle.textContent = shipment.dest_title;
                if (el.destAddress) el.destAddress.textContent = shipment.dest_address;
                if (el.updatedBadge) {
                    el.updatedBadge.textContent = 'Diperbarui: ' + shipment.updated_time;
                }
                if (el.metricElapsed) el.metricElapsed.textContent = shipment.metrics.elapsed;
                if (el.metricDeparted) el.metricDeparted.textContent = shipment.metrics.departed;
                if (el.metricEta) {
                    el.metricEta.textContent = shipment.status_key === 'dibatalkan' ? 'Dibatalkan' : shipment.metrics.eta;
                }
                if (el.metricEtaCard && el.metricEtaLabel) {
                    if (shipment.status_key === 'dibatalkan') {
                        el.metricEtaCard.className = 'bg-red-50 border border-red-200 px-3.5 py-3 rounded-[2px]';
                        el.metricEtaLabel.className = 'text-[9px] font-bold uppercase tracking-wider text-red-700';
                        el.metricEtaLabel.textContent = 'Status Akhir';
                    } else {
                        el.metricEtaCard.className = 'bg-[#FFF9E6] border border-[#F5E09A]/80 px-3.5 py-3 rounded-[2px]';
                        el.metricEtaLabel.className = 'text-[9px] font-bold uppercase tracking-wider text-[#8F6900]';
                        el.metricEtaLabel.textContent = 'Estimasi Tiba';
                    }
                }
                if (el.noticeCourier) el.noticeCourier.textContent = shipment.courier_full;

                renderCancelAction(shipment);
                renderStepper(shipment);
                renderCheckpoints(shipment);
                renderMap(shipment);
            }

            // Sinkronisasi Demo Timer (Selaras dengan pesanan.php: 5 detik -> dikirim, 6 detik -> tiba di tujuan)
            function postDemoAction(actionName, orderId) {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', actionName);
                fd.append('order_id', String(orderId));
                return fetch('lacak_pesanan.php?id=' + encodeURIComponent(String(orderId)), {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: fd
                }).then(function (res) {
                    return res.json().catch(function () { return { success: false }; });
                }).catch(function () {
                    return { success: false };
                });
            }

            function scheduleDemoSync() {
                if (<?= $isSellerMode ? 'true' : 'false' ?>) return;
                clearDemoTimers();
                if (!currentShipment || !currentShipment.id) return;

                if (currentShipment.db_status === 'dibayar') {
                    demoShipTimer = setTimeout(function () {
                        if (!currentShipment || currentShipment.db_status !== 'dibayar') return;
                        postDemoAction('demo_ship_order', currentShipment.id).then(function (data) {
                            if (data && data.success && data.shipment) {
                                renderShipment(data.shipment);
                                showToast('Notifikasi Demo: Pesanan ' + data.shipment.order_code + ' telah diserahkan ke kurir dan sedang dalam perjalanan.', 'info');
                                scheduleDemoSync();
                            }
                        });
                    }, DEMO_SHIP_DELAY_MS);
                } else if (currentShipment.db_status === 'dikirim' && !currentShipment.is_arrived) {
                    demoArriveTimer = setTimeout(function () {
                        if (!currentShipment || currentShipment.db_status !== 'dikirim' || currentShipment.is_arrived) return;
                        postDemoAction('demo_arrive_order', currentShipment.id).then(function (data) {
                            if (data && data.success && data.shipment) {
                                closeCancelModal();
                                renderShipment(data.shipment);
                                showToast('Notifikasi Demo: Paket ' + data.shipment.order_code + ' telah tiba di tujuan! Kembali ke Pesanan Saya untuk konfirmasi terima pesanan.', 'success');
                            }
                        });
                    }, DEMO_ARRIVE_DELAY_MS);
                }
            }

            // Modal Dialog Batalkan Pesanan
            function openCancelModal() {
                if (!currentShipment || !currentShipment.can_cancel || !el.cancelModal) return;

                if (el.cancelModalMeta) {
                    el.cancelModalMeta.textContent = 'Order ID: ' + currentShipment.order_code;
                }
                if (el.cancelModalShipLabel) {
                    el.cancelModalShipLabel.textContent = 'Pengiriman ' + currentShipment.shipment_code + ' (' + currentShipment.courier_badge + ')';
                }
                if (typeof el.cancelModal.showModal === 'function' && !el.cancelModal.open) {
                    el.cancelModal.showModal();
                }
            }

            function closeCancelModal() {
                if (el.cancelModal && el.cancelModal.open) {
                    el.cancelModal.close();
                }
            }

            if (el.cancelCloseBtn) el.cancelCloseBtn.addEventListener('click', closeCancelModal);
            if (el.cancelBackBtn) el.cancelBackBtn.addEventListener('click', closeCancelModal);
            if (el.cancelModal) {
                el.cancelModal.addEventListener('click', function (e) {
                    if (e.target === el.cancelModal) closeCancelModal();
                });
            }
            if (el.cancelForm) {
                el.cancelForm.addEventListener('submit', function () {
                    // Hentikan timer demo agar tidak balapan saat submit pembatalan ke database
                    clearDemoTimers();
                });
            }

            // Aksi Salin Order ID & Resi
            if (el.orderIdBtn) {
                el.orderIdBtn.addEventListener('click', function () {
                    if (currentShipment) copyText(currentShipment.order_code, 'Order ID');
                });
            }

            if (el.copyResiBtn) {
                el.copyResiBtn.addEventListener('click', function () {
                    if (!currentShipment) return;
                    if (!currentShipment.has_resi) {
                        showToast('Nomor resi belum diterbitkan karena paket masih diproses penjual.', 'info');
                        return;
                    }
                    copyText(currentShipment.resi, 'Nomor Resi');
                });
            }

            // Kontrol Peta: Map View / Satelit, Zoom, Recenter, Expand
            function setMapMode(mode) {
                if (!el.mapCanvas || !el.btnMapStd || !el.btnMapSat) return;
                const isSat = mode === 'satellite';
                el.mapCanvas.classList.toggle('is-satellite', isSat);

                el.btnMapStd.setAttribute('aria-pressed', isSat ? 'false' : 'true');
                el.btnMapSat.setAttribute('aria-pressed', isSat ? 'true' : 'false');

                el.btnMapStd.className = isSat
                    ? 'px-2.5 py-1 text-[10px] font-semibold text-gray-600 hover:text-[#272727] rounded-[2px] transition cursor-pointer'
                    : 'px-2.5 py-1 text-[10px] font-bold bg-[#272727] text-white rounded-[2px] transition cursor-pointer';
                el.btnMapSat.className = isSat
                    ? 'px-2.5 py-1 text-[10px] font-bold bg-[#272727] text-white rounded-[2px] transition cursor-pointer'
                    : 'px-2.5 py-1 text-[10px] font-semibold text-gray-600 hover:text-[#272727] rounded-[2px] transition cursor-pointer';
            }

            function applyMapZoom() {
                if (el.mapViewport) {
                    el.mapViewport.style.transform = 'scale(' + mapZoom.toFixed(2) + ')';
                }
            }

            if (el.btnMapStd) {
                el.btnMapStd.addEventListener('click', function () {
                    setMapMode('standard');
                });
            }
            if (el.btnMapSat) {
                el.btnMapSat.addEventListener('click', function () {
                    setMapMode('satellite');
                });
            }
            if (el.btnZoomIn) {
                el.btnZoomIn.addEventListener('click', function () {
                    mapZoom = Math.min(1.45, mapZoom + 0.15);
                    applyMapZoom();
                });
            }
            if (el.btnZoomOut) {
                el.btnZoomOut.addEventListener('click', function () {
                    mapZoom = Math.max(0.85, mapZoom - 0.15);
                    applyMapZoom();
                });
            }
            if (el.btnRecenter) {
                el.btnRecenter.addEventListener('click', function () {
                    mapZoom = 1;
                    applyMapZoom();
                    showToast('Peta logistik dipusatkan ulang ke posisi kurir terkini.', 'info');
                });
            }
            if (el.btnMapExpand && el.mapCanvas && el.iconMapExpand) {
                el.btnMapExpand.addEventListener('click', function () {
                    isExpandedMap = !isExpandedMap;
                    el.mapCanvas.classList.toggle('h-[520px]', !isExpandedMap);
                    el.mapCanvas.classList.toggle('sm:h-[580px]', !isExpandedMap);
                    el.mapCanvas.classList.toggle('lg:h-[630px]', !isExpandedMap);
                    el.mapCanvas.classList.toggle('h-[74vh]', isExpandedMap);
                    el.iconMapExpand.className = isExpandedMap ? 'ph ph-corners-in text-sm' : 'ph ph-corners-out text-sm';
                    el.btnMapExpand.setAttribute('aria-label', isExpandedMap ? 'Kecilkan tampilan peta' : 'Perbesar tampilan peta');
                });
            }

            // Inisialisasi tampilan awal + jalankan sinkronisasi demo timer jika relevan
            renderShipment(currentShipment);
            scheduleDemoSync();

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }
        })();
    </script>
</body>

</html>
