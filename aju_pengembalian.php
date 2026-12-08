<?php
require_once "auth.php";

$requestedOrderId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!isLoggedIn()) {
    $redirectTarget = 'aju_pengembalian.php' . ($requestedOrderId > 0 ? '?id=' . $requestedOrderId : '');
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

$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

$currentUser = getCurrentUser();
$navActivePage = 'pesanan';

const ALLOWED_ALASAN_PENGEMBALIAN = [
    'Produk tidak berfungsi',
    'Produk tidak sesuai deskripsi',
    'Produk rusak saat diterima',
    'Kelengkapan produk tidak lengkap',
    'Barang yang diterima salah',
];
const MAX_RETURN_FILES = 5;
const MAX_RETURN_FILE_BYTES = 10 * 1024 * 1024;
const ALLOWED_RETURN_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'video/mp4'  => 'mp4',
];
const INSPECTION_WINDOW_SECONDS = 3600;

function ensurePengembalianTables(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS `pengembalian` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `id_pesanan` INT NOT NULL,
          `id_pembeli` INT NOT NULL,
          `alasan` VARCHAR(150) NOT NULL,
          `deskripsi` TEXT NOT NULL,
          `estimasi_dana` INT NOT NULL DEFAULT 0,
          `status` ENUM('menunggu_tinjauan', 'disetujui', 'ditolak', 'selesai') NOT NULL DEFAULT 'menunggu_tinjauan',
          `alasan_tolak` VARCHAR(255) DEFAULT NULL,
          `batas_pemeriksaan` DATETIME NOT NULL,
          `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_pengembalian_pesanan` (`id_pesanan`),
          KEY `idx_pengembalian_pembeli` (`id_pembeli`),
          CONSTRAINT `fk_pengembalian_pesanan` FOREIGN KEY (`id_pesanan`) REFERENCES `pesanan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_pengembalian_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS `pengembalian_bukti` (
          `id` INT NOT NULL AUTO_INCREMENT,
          `id_pengembalian` INT NOT NULL,
          `path_file` VARCHAR(255) NOT NULL,
          `nama_asli` VARCHAR(255) NOT NULL,
          `tipe_mime` VARCHAR(60) NOT NULL,
          `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_pengembalian_bukti_parent` (`id_pengembalian`),
          CONSTRAINT `fk_pengembalian_bukti_parent` FOREIGN KEY (`id_pengembalian`) REFERENCES `pengembalian` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
    ");

    $colCheck = $db->query("SHOW COLUMNS FROM `pengembalian` LIKE 'alasan_tolak'")->fetch();
    if (!$colCheck) {
        $db->exec("ALTER TABLE `pengembalian` ADD COLUMN `alasan_tolak` VARCHAR(255) DEFAULT NULL AFTER `status`");
    }
}

function formatRupiahRingkas(int $angka): string
{
    return 'Rp' . number_format($angka, 0, ',', '.');
}

function detectUploadedMime(string $tmpPath): ?string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = finfo_file($finfo, $tmpPath);
            finfo_close($finfo);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
    }
    return null;
}

function cleanupUploadedFiles(array $relativePaths): void
{
    $baseDir = realpath(__DIR__ . '/uploads/pengembalian');
    if ($baseDir === false) {
        return;
    }
    foreach ($relativePaths as $relPath) {
        $target = realpath(__DIR__ . '/' . ltrim((string)$relPath, '/\\'));
        if ($target !== false && str_starts_with($target, $baseDir . DIRECTORY_SEPARATOR) && is_file($target)) {
            @unlink($target);
        }
    }
}

try {
    ensurePengembalianTables($db);
} catch (PDOException $e) {
    $_SESSION['pesanan_flash'] = [
        'type'    => 'error',
        'message' => 'Gagal menyiapkan data pengembalian. Silakan coba lagi.',
    ];
    header("Location: pesanan.php");
    exit;
}

if (empty($_SESSION['csrf_pengembalian'])) {
    $_SESSION['csrf_pengembalian'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_pengembalian'];

if ($requestedOrderId > 0) {
    $stmtOrder = $db->prepare("
        SELECT id, id_pembeli, tipe_transaksi, biaya_pengiriman, biaya_layanan,
               biaya_proteksi, total_harga, status_pesanan, created_at
        FROM pesanan
        WHERE id = ? AND id_pembeli = ?
        LIMIT 1
    ");
    $stmtOrder->execute([$requestedOrderId, $userId]);
    $orderRow = $stmtOrder->fetch();
} else {
    $stmtOrder = $db->prepare("
        SELECT id, id_pembeli, tipe_transaksi, biaya_pengiriman, biaya_layanan,
               biaya_proteksi, total_harga, status_pesanan, created_at
        FROM pesanan
        WHERE id_pembeli = ? AND status_pesanan = 'dikirim'
        ORDER BY created_at DESC, id DESC
        LIMIT 1
    ");
    $stmtOrder->execute([$userId]);
    $orderRow = $stmtOrder->fetch();
}

if (!$orderRow) {
    $_SESSION['pesanan_flash'] = [
        'type'    => 'error',
        'message' => 'Pesanan tidak ditemukan atau belum tersedia untuk pengajuan pengembalian.',
    ];
    header("Location: pesanan.php");
    exit;
}

$orderId = (int)$orderRow['id'];
$createdTs = strtotime((string)$orderRow['created_at']) ?: time();
$orderCode = 'LE-' . date('Ymd', $createdTs) . '-' . str_pad((string)$orderId, 3, '0', STR_PAD_LEFT);
$detailPesananUrl = 'detail_pesanan.php?id=' . $orderId;

$stmtExisting = $db->prepare("
    SELECT id, alasan, deskripsi, estimasi_dana, status, alasan_tolak, batas_pemeriksaan, created_at
    FROM pengembalian
    WHERE id_pesanan = ? AND id_pembeli = ?
    LIMIT 1
");
$stmtExisting->execute([$orderId, $userId]);
$existingReturn = $stmtExisting->fetch() ?: null;

$existingEvidence = [];
if ($existingReturn) {
    $stmtEv = $db->prepare("
        SELECT id, path_file, nama_asli, tipe_mime
        FROM pengembalian_bukti
        WHERE id_pengembalian = ?
        ORDER BY id ASC
    ");
    $stmtEv->execute([(int)$existingReturn['id']]);
    $existingEvidence = $stmtEv->fetchAll();
}

// Opsi B: hanya pesanan berstatus dikirim yang sudah ditandai tiba di tujuan yang boleh mengajukan retur baru
$isArrived = ((string)$orderRow['status_pesanan'] === 'dikirim') && !empty($_SESSION['demo_arrived_orders'][$orderId]);
if (!$existingReturn && !$isArrived) {
    $_SESSION['detail_pesanan_flash'] = [
        'type'    => 'error',
        'message' => 'Pengajuan pengembalian hanya tersedia untuk pesanan yang berstatus tiba di tujuan sebelum dikonfirmasi selesai.',
    ];
    header("Location: " . $detailPesananUrl);
    exit;
}

$stmtItems = $db->prepare("
    SELECT dp.id_produk, dp.kuantitas, dp.harga_satuan,
           p.nama_produk, p.foto, p.kondisi,
           k.nama_kategori,
           u.nama AS nama_penjual
    FROM detail_pesanan dp
    JOIN produk p ON dp.id_produk = p.id
    JOIN kategori k ON p.id_kategori = k.id
    JOIN pengguna u ON p.id_penjual = u.id
    WHERE dp.id_pesanan = ?
    ORDER BY dp.id ASC
");
$stmtItems->execute([$orderId]);
$itemRows = $stmtItems->fetchAll();

$subtotalProduk = 0;
$totalQty = 0;
foreach ($itemRows as $row) {
    $qty = max(1, (int)$row['kuantitas']);
    $subtotalProduk += $qty * (int)$row['harga_satuan'];
    $totalQty += $qty;
}

$primaryItem = $itemRows[0] ?? [
    'nama_produk'   => 'Produk Pesanan Loot-E',
    'kondisi'       => 'Bekas',
    'nama_kategori' => 'Aksesoris',
    'nama_penjual'  => 'Penjual Loot-E',
    'kuantitas'     => 1,
    'harga_satuan'  => (int)$orderRow['total_harga'],
    'foto'          => '',
];

$primaryName = (string)$primaryItem['nama_produk'];
if (count($itemRows) > 1) {
    $primaryName .= ' (+' . (count($itemRows) - 1) . ' produk lainnya)';
}

$estimasiDana = $subtotalProduk > 0 ? $subtotalProduk : (int)$orderRow['total_harga'];

// Timer 1 jam fallback berbasis session per pesanan agar konsisten saat halaman di-refresh
if ($existingReturn) {
    $deadlineTs = strtotime((string)$existingReturn['batas_pemeriksaan']) ?: time();
    $remainingSeconds = 0;
} else {
    if (empty($_SESSION['demo_inspection_deadline'][$orderId])) {
        $_SESSION['demo_inspection_deadline'][$orderId] = time() + INSPECTION_WINDOW_SECONDS;
    }
    $deadlineTs = (int)$_SESSION['demo_inspection_deadline'][$orderId];
    $remainingSeconds = max(0, $deadlineTs - time());
}

$serverError = '';
$selectedAlasan = $existingReturn ? (string)$existingReturn['alasan'] : ALLOWED_ALASAN_PENGEMBALIAN[0];
$inputDeskripsi = $existingReturn ? (string)$existingReturn['deskripsi'] : '';

$flashSuccess = null;
if (!empty($_SESSION['pengembalian_flash']) && is_array($_SESSION['pengembalian_flash'])) {
    $flashSuccess = $_SESSION['pengembalian_flash'];
    unset($_SESSION['pengembalian_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$existingReturn) {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $selectedAlasan = trim((string)($_POST['alasan_pengembalian'] ?? ''));
    $inputDeskripsi = trim((string)($_POST['deskripsi_masalah'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $serverError = 'Sesi form tidak valid. Silakan muat ulang halaman dan coba lagi.';
    } elseif (time() > $deadlineTs) {
        $serverError = 'Masa pemeriksaan barang (1 jam) telah berakhir.';
    } elseif (!in_array($selectedAlasan, ALLOWED_ALASAN_PENGEMBALIAN, true)) {
        $serverError = 'Pilih alasan pengembalian yang valid.';
    } elseif (mb_strlen($inputDeskripsi) < 10 || mb_strlen($inputDeskripsi) > 500) {
        $serverError = 'Deskripsi masalah harus antara 10 hingga 500 karakter.';
    } else {
        $uploadedFiles = $_FILES['bukti_pendukung'] ?? null;
        $normalizedFiles = [];

        if (is_array($uploadedFiles) && isset($uploadedFiles['name']) && is_array($uploadedFiles['name'])) {
            $count = count($uploadedFiles['name']);
            for ($i = 0; $i < $count; $i++) {
                $errCode = (int)($uploadedFiles['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($errCode === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $normalizedFiles[] = [
                    'name'     => (string)($uploadedFiles['name'][$i] ?? ''),
                    'tmp_name' => (string)($uploadedFiles['tmp_name'][$i] ?? ''),
                    'size'     => (int)($uploadedFiles['size'][$i] ?? 0),
                    'error'    => $errCode,
                ];
            }
        }

        if (count($normalizedFiles) === 0) {
            $serverError = 'Unggah minimal 1 foto atau video sebagai bukti pendukung.';
        } elseif (count($normalizedFiles) > MAX_RETURN_FILES) {
            $serverError = 'Maksimal ' . MAX_RETURN_FILES . ' file bukti pendukung yang dapat diunggah.';
        } else {
            $validatedFiles = [];
            foreach ($normalizedFiles as $file) {
                if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                    $serverError = 'Salah satu file gagal diunggah. Silakan pilih ulang file.';
                    break;
                }
                if ($file['size'] <= 0 || $file['size'] > MAX_RETURN_FILE_BYTES) {
                    $serverError = 'Ukuran setiap file maksimal 10 MB.';
                    break;
                }
                $mime = detectUploadedMime($file['tmp_name']);
                if ($mime === null || !isset(ALLOWED_RETURN_MIMES[$mime])) {
                    $serverError = 'Format file harus JPG, PNG, atau MP4.';
                    break;
                }
                $validatedFiles[] = [
                    'tmp_name' => $file['tmp_name'],
                    'orig'     => basename($file['name']),
                    'mime'     => $mime,
                    'ext'      => ALLOWED_RETURN_MIMES[$mime],
                ];
            }

            if ($serverError === '') {
                $uploadDirAbs = __DIR__ . '/uploads/pengembalian';
                if (!is_dir($uploadDirAbs) && !@mkdir($uploadDirAbs, 0755, true) && !is_dir($uploadDirAbs)) {
                    $serverError = 'Gagal menyiapkan folder penyimpanan bukti.';
                } else {
                    $savedFiles = [];
                    $moveFailed = false;

                    foreach ($validatedFiles as $vf) {
                        $safeName = 'retur_' . $orderId . '_' . bin2hex(random_bytes(8)) . '.' . $vf['ext'];
                        $destAbs = $uploadDirAbs . DIRECTORY_SEPARATOR . $safeName;
                        $relPath = 'uploads/pengembalian/' . $safeName;
                        if (!@move_uploaded_file($vf['tmp_name'], $destAbs)) {
                            $moveFailed = true;
                            break;
                        }
                        $savedFiles[] = [
                            'path' => $relPath,
                            'orig' => mb_substr($vf['orig'], 0, 250),
                            'mime' => $vf['mime'],
                        ];
                    }

                    if ($moveFailed) {
                        cleanupUploadedFiles(array_column($savedFiles, 'path'));
                        $serverError = 'Gagal menyimpan file bukti ke server.';
                    } else {
                        try {
                            $db->beginTransaction();

                            $stmtInsert = $db->prepare("
                                INSERT INTO pengembalian
                                    (id_pesanan, id_pembeli, alasan, deskripsi, estimasi_dana, status, batas_pemeriksaan)
                                VALUES
                                    (?, ?, ?, ?, ?, 'menunggu_tinjauan', ?)
                            ");
                            $stmtInsert->execute([
                                $orderId,
                                $userId,
                                $selectedAlasan,
                                $inputDeskripsi,
                                $estimasiDana,
                                date('Y-m-d H:i:s', $deadlineTs),
                            ]);
                            $pengembalianId = (int)$db->lastInsertId();

                            $stmtInsertBukti = $db->prepare("
                                INSERT INTO pengembalian_bukti
                                    (id_pengembalian, path_file, nama_asli, tipe_mime)
                                VALUES
                                    (?, ?, ?, ?)
                            ");
                            foreach ($savedFiles as $sf) {
                                $stmtInsertBukti->execute([
                                    $pengembalianId,
                                    $sf['path'],
                                    $sf['orig'],
                                    $sf['mime'],
                                ]);
                            }

                            $db->commit();

                            $_SESSION['pengembalian_flash'] = [
                                'alasan'       => $selectedAlasan,
                                'jumlah_bukti' => count($savedFiles),
                            ];
                            header("Location: aju_pengembalian.php?id=" . $orderId);
                            exit;
                        } catch (PDOException $e) {
                            if ($db->inTransaction()) {
                                $db->rollBack();
                            }
                            cleanupUploadedFiles(array_column($savedFiles, 'path'));
                            $serverError = 'Pengajuan pengembalian gagal disimpan atau sudah pernah diajukan untuk pesanan ini.';
                        }
                    }
                }
            }
        }
    }
}

$isReadOnly = $existingReturn !== null;
$isExpired = !$isReadOnly && $remainingSeconds <= 0;
$statusLabelMap = [
    'menunggu_tinjauan' => 'Menunggu Tinjauan',
    'disetujui'         => 'Disetujui',
    'ditolak'           => 'Ditolak',
    'selesai'           => 'Selesai',
];
$existingStatusKey = $existingReturn ? (string)$existingReturn['status'] : '';
$existingStatusLabel = $existingReturn
    ? ($statusLabelMap[$existingStatusKey] ?? 'Menunggu Tinjauan')
    : '';
$existingAlasanTolak = $existingReturn ? trim((string)($existingReturn['alasan_tolak'] ?? '')) : '';

$bannerBoxClass = $isExpired ? 'bg-red-50 border-red-200' : 'bg-[#FFFCEB] border-[#F3E2A2]';
$bannerIconColor = $isExpired ? 'text-red-600' : 'text-[#C89600]';
$bannerIconName = 'ph-clock';
$bannerTitle = 'Masa pemeriksaan barang';
$bannerSubtitle = $isExpired
    ? 'Batas waktu pemeriksaan barang telah berakhir.'
    : 'Ajukan pengembalian sebelum batas waktu pemeriksaan berakhir.';

if ($isReadOnly) {
    if ($existingStatusKey === 'disetujui') {
        $bannerBoxClass = 'bg-emerald-50 border-emerald-200';
        $bannerIconColor = 'text-[#158055]';
        $bannerIconName = 'ph-check-circle';
        $bannerTitle = 'Pengajuan pengembalian disetujui';
        $bannerSubtitle = 'Penjual telah menyetujui permintaan retur kamu. Silakan kirim barang kembali sesuai instruksi.';
    } elseif ($existingStatusKey === 'ditolak') {
        $bannerBoxClass = 'bg-red-50 border-red-200';
        $bannerIconColor = 'text-[#B91C1C]';
        $bannerIconName = 'ph-x-circle';
        $bannerTitle = 'Pengajuan pengembalian ditolak';
        $bannerSubtitle = 'Penjual menolak permintaan pengembalian barang yang kamu ajukan.';
    } elseif ($existingStatusKey === 'selesai') {
        $bannerBoxClass = 'bg-emerald-50 border-emerald-200';
        $bannerIconColor = 'text-[#158055]';
        $bannerIconName = 'ph-check-circle';
        $bannerTitle = 'Pengembalian selesai';
        $bannerSubtitle = 'Barang retur telah dikonfirmasi dan dana pengembalian telah diproses.';
    } else {
        $bannerBoxClass = 'bg-[#FFFCEB] border-[#F3E2A2]';
        $bannerIconColor = 'text-[#9A4D10]';
        $bannerIconName = 'ph-clock';
        $bannerTitle = 'Pengajuan pengembalian telah dikirim';
        $bannerSubtitle = 'Menunggu tinjauan penjual atas alasan dan bukti pengembalian yang kamu kirim.';
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Ajukan Pengembalian <?= htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8') ?> | Loot-E</title>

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

        a[href],
        button:not(:disabled),
        select:not(:disabled),
        label[for] {
            cursor: pointer;
        }

        button:disabled,
        select:disabled,
        textarea:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            outline: 2px solid var(--brand-dark);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(39, 39, 39, 0.55);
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

<body class="bg-[#F4F5F7] font-sans text-[#1F2937] antialiased min-h-screen flex flex-col">

    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-8">

        <div class="bg-white border border-gray-200/80 rounded-lg px-2.5 py-1.5 shadow-2xs mb-5 flex flex-wrap items-center justify-between gap-2">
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
                        <a href="pesanan.php" class="px-2 py-1 rounded-md font-medium text-gray-600 hover:text-brand-dark hover:bg-gray-100 transition">
                            Pesanan Saya
                        </a>
                    </li>
                    <li aria-hidden="true" class="text-gray-300 flex items-center">
                        <i class="ph ph-caret-right text-[11px]"></i>
                    </li>
                    <li>
                        <a href="<?= htmlspecialchars($detailPesananUrl, ENT_QUOTES, 'UTF-8') ?>" class="px-2 py-1 rounded-md font-medium text-gray-600 hover:text-brand-dark hover:bg-gray-100 transition">
                            Detail Pesanan
                        </a>
                    </li>
                    <li aria-hidden="true" class="text-gray-300 flex items-center">
                        <i class="ph ph-caret-right text-[11px]"></i>
                    </li>
                    <li class="px-1.5 py-1 font-semibold text-gray-900" aria-current="page">
                        Ajukan Pengembalian
                    </li>
                </ol>
            </nav>
        </div>

        <header class="mb-5">
            <h1 class="text-xl sm:text-2xl font-extrabold text-[#111827] tracking-tight leading-tight">
                Ajukan Pengembalian
            </h1>
            <p class="text-xs sm:text-[13px] text-gray-600 mt-1">
                Ceritakan kendala pada produk yang kamu terima.
            </p>
        </header>

        <section aria-label="Status pengembalian barang"
            id="inspection-banner"
            class="<?= htmlspecialchars($bannerBoxClass, ENT_QUOTES, 'UTF-8') ?> border rounded-[4px] px-4 sm:px-5 py-3.5 sm:py-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="flex items-start sm:items-center gap-3">
                    <span class="mt-0.5 sm:mt-0 inline-flex items-center justify-center shrink-0 <?= htmlspecialchars($bannerIconColor, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true">
                        <i class="ph <?= htmlspecialchars($bannerIconName, ENT_QUOTES, 'UTF-8') ?> text-xl"></i>
                    </span>
                    <div>
                        <h2 class="text-xs sm:text-[13px] font-bold text-[#1F2937] leading-snug">
                            <?= htmlspecialchars($bannerTitle, ENT_QUOTES, 'UTF-8') ?>
                        </h2>
                        <p id="inspection-subtitle" class="text-[11px] sm:text-xs text-gray-600 mt-0.5">
                            <?= htmlspecialchars($bannerSubtitle, ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                </div>
                <div class="sm:text-right shrink-0 pl-8 sm:pl-0">
                    <p class="text-[11px] text-gray-600"><?= $isReadOnly ? 'Status pengajuan' : 'Waktu tersisa' ?></p>
                    <?php if ($isReadOnly): ?>
                        <p class="text-sm sm:text-base font-extrabold text-[#111827] leading-tight mt-0.5">
                            <?= htmlspecialchars($existingStatusLabel, ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    <?php else: ?>
                        <p id="inspection-countdown"
                            class="text-base sm:text-lg font-extrabold text-[#111827] tabular-nums tracking-tight leading-tight mt-0.5"
                            data-seconds="<?= (int)$remainingSeconds ?>"
                            aria-live="off">
                            <?= htmlspecialchars(gmdate('H:i:s', $remainingSeconds), ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($isReadOnly && $existingStatusKey === 'ditolak' && $existingAlasanTolak !== ''): ?>
                <div class="mt-3 pt-3 border-t border-red-200/80 pl-0 sm:pl-8">
                    <p class="text-[11px] font-bold text-[#991B1B]">Alasan Penolakan dari Penjual:</p>
                    <p class="text-xs text-[#7F1D1D] mt-0.5 leading-relaxed">
                        <?= htmlspecialchars($existingAlasanTolak, ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>
            <?php endif; ?>
        </section>

        <div class="mt-5 grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <div class="lg:col-span-8 space-y-5">

                <section aria-labelledby="heading-produk"
                    class="bg-white border border-gray-200/80 rounded-[4px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                    <div class="px-5 sm:px-6 py-4 border-b border-gray-100">
                        <h2 id="heading-produk" class="text-sm sm:text-[15px] font-bold text-[#1F2937]">
                            Produk yang dikembalikan
                        </h2>
                    </div>

                    <div class="px-5 sm:px-6 py-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div class="flex items-center gap-4 min-w-0">
                            <div class="w-[72px] h-[72px] shrink-0 bg-[#FAFAFA] border border-gray-200/80 rounded-[3px] flex items-center justify-center overflow-hidden">
                                <?php if (!empty($primaryItem['foto'])): ?>
                                    <img src="<?= htmlspecialchars((string)$primaryItem['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($primaryName, ENT_QUOTES, 'UTF-8') ?>"
                                        width="72"
                                        height="72"
                                        class="w-full h-full object-contain" />
                                <?php else: ?>
                                    <i class="ph <?= htmlspecialchars(kategoriIcon((string)$primaryItem['nama_kategori']), ENT_QUOTES, 'UTF-8') ?> text-2xl text-gray-400" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <div class="min-w-0">
                                <h3 class="text-sm font-bold text-[#111827] leading-snug">
                                    <?= htmlspecialchars($primaryName, ENT_QUOTES, 'UTF-8') ?>
                                </h3>
                                <p class="text-xs text-gray-500 mt-0.5">
                                    <?= htmlspecialchars((string)$primaryItem['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="inline-flex items-center gap-1.5 text-xs font-medium text-gray-700 mt-1.5">
                                    <i class="ph ph-storefront text-sm text-gray-500" aria-hidden="true"></i>
                                    <span><?= htmlspecialchars((string)$primaryItem['nama_penjual'], ENT_QUOTES, 'UTF-8') ?></span>
                                </p>
                            </div>
                        </div>

                        <div class="sm:text-right shrink-0 pl-[88px] sm:pl-0">
                            <p class="text-xs text-gray-500">
                                Jumlah: <?= max(1, $totalQty) ?> unit
                            </p>
                            <p class="text-base font-extrabold text-[#111827] mt-0.5 tabular-nums">
                                <?= htmlspecialchars(formatRupiahRingkas($estimasiDana), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>
                </section>

                <section aria-labelledby="heading-detail"
                    class="bg-white border border-gray-200/80 rounded-[4px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                    <div class="px-5 sm:px-6 py-4 border-b border-gray-100">
                        <h2 id="heading-detail" class="text-sm sm:text-[15px] font-bold text-[#1F2937]">
                            Detail Pengembalian
                        </h2>
                    </div>

                    <form id="form-pengembalian"
                        method="POST"
                        action="aju_pengembalian.php?id=<?= (int)$orderId ?>"
                        enctype="multipart/form-data"
                        class="px-5 sm:px-6 py-5 space-y-5"
                        novalidate>
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />

                        <div id="form-error-box"
                            role="alert"
                            class="<?= $serverError !== '' ? '' : 'hidden ' ?>bg-red-50 border border-red-200 text-red-700 rounded-[4px] px-4 py-3 text-xs flex items-start gap-2.5">
                            <i class="ph-fill ph-warning-circle text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span id="form-error-text"><?= htmlspecialchars($serverError, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>

                        <div>
                            <label for="alasan-pengembalian" class="block text-xs font-semibold text-[#1F2937] mb-2">
                                Alasan pengembalian <span class="text-red-600" aria-hidden="true">*</span>
                            </label>
                            <div class="relative">
                                <select id="alasan-pengembalian"
                                    name="alasan_pengembalian"
                                    required
                                    <?= ($isReadOnly || $isExpired) ? 'disabled' : '' ?>
                                    class="w-full appearance-none bg-white disabled:bg-gray-50 disabled:text-gray-600 border border-gray-300 hover:border-gray-400 focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 rounded-[4px] px-3.5 py-2.5 pr-10 text-xs sm:text-[13px] text-[#1F2937] transition">
                                    <?php foreach (ALLOWED_ALASAN_PENGEMBALIAN as $opsi): ?>
                                        <option value="<?= htmlspecialchars($opsi, ENT_QUOTES, 'UTF-8') ?>"
                                            <?= $opsi === $selectedAlasan ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($opsi, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-gray-500" aria-hidden="true">
                                    <i class="ph ph-caret-down text-base"></i>
                                </span>
                            </div>
                        </div>

                        <div>
                            <label for="deskripsi-masalah" class="block text-xs font-semibold text-[#1F2937] mb-2">
                                Deskripsi masalah <span class="text-red-600" aria-hidden="true">*</span>
                            </label>
                            <textarea id="deskripsi-masalah"
                                name="deskripsi_masalah"
                                rows="4"
                                maxlength="500"
                                required
                                <?= ($isReadOnly || $isExpired) ? 'disabled' : '' ?>
                                placeholder="Jelaskan kendala yang kamu alami pada produk ini secara rinci."
                                class="w-full bg-white disabled:bg-gray-50 disabled:text-gray-600 border border-gray-300 hover:border-gray-400 focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 rounded-[4px] px-3.5 py-2.5 text-xs sm:text-[13px] text-[#1F2937] leading-relaxed resize-y transition"><?= htmlspecialchars($inputDeskripsi, ENT_QUOTES, 'UTF-8') ?></textarea>
                            <div class="flex items-center justify-end mt-1.5">
                                <span id="deskripsi-counter" class="text-[11px] text-gray-500 tabular-nums">
                                    <?= mb_strlen($inputDeskripsi) ?>/500
                                </span>
                            </div>
                        </div>

                        <div>
                            <span id="label-bukti" class="block text-xs font-semibold text-[#1F2937]">
                                Bukti pendukung <span class="text-red-600" aria-hidden="true">*</span>
                            </span>
                            <p class="text-[11px] text-gray-500 mt-0.5 mb-3">
                                Unggah foto atau video yang menunjukkan kondisi dan masalah pada produk.
                            </p>

                            <?php if ($isReadOnly): ?>
                                <div class="flex flex-wrap items-center gap-3">
                                    <?php foreach ($existingEvidence as $ev): ?>
                                        <?php $isVideoEv = str_starts_with((string)$ev['tipe_mime'], 'video/'); ?>
                                        <a href="<?= htmlspecialchars((string)$ev['path_file'], ENT_QUOTES, 'UTF-8') ?>"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="relative w-[88px] h-[72px] rounded-[4px] bg-[#D1D5DB] border border-gray-200 overflow-hidden shrink-0 block">
                                            <?php if ($isVideoEv): ?>
                                                <div class="w-full h-full bg-[#272727] text-white flex flex-col items-center justify-center gap-0.5 px-1 text-center">
                                                    <i class="ph-fill ph-video-camera text-base text-brand-yellow" aria-hidden="true"></i>
                                                    <span class="text-[9px] font-medium truncate w-full"><?= htmlspecialchars((string)$ev['nama_asli'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </div>
                                            <?php else: ?>
                                                <img src="<?= htmlspecialchars((string)$ev['path_file'], ENT_QUOTES, 'UTF-8') ?>"
                                                    alt="Bukti <?= htmlspecialchars((string)$ev['nama_asli'], ENT_QUOTES, 'UTF-8') ?>"
                                                    width="88"
                                                    height="72"
                                                    class="w-full h-full object-cover" />
                                            <?php endif; ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <input type="file"
                                    id="input-bukti"
                                    name="bukti_pendukung[]"
                                    accept="image/jpeg,image/png,video/mp4"
                                    multiple
                                    <?= $isExpired ? 'disabled' : '' ?>
                                    class="sr-only"
                                    aria-labelledby="label-bukti" />

                                <div id="evidence-grid" class="flex flex-wrap items-center gap-3">
                                    <button type="button"
                                        id="btn-tambah-bukti"
                                        <?= $isExpired ? 'disabled' : '' ?>
                                        class="w-[88px] h-[72px] border border-dashed border-gray-300 hover:border-[#272727] hover:bg-[#FFFDF5] disabled:opacity-50 rounded-[4px] flex flex-col items-center justify-center gap-1 text-gray-600 hover:text-[#111827] transition">
                                        <i class="ph ph-plus text-base" aria-hidden="true"></i>
                                        <span class="text-[10px] font-semibold">Tambah bukti</span>
                                    </button>
                                </div>
                            <?php endif; ?>

                            <p id="evidence-helper" class="text-[11px] text-gray-500 mt-2.5">
                                JPG, PNG, atau MP4. Pastikan bukti terlihat jelas.
                            </p>
                        </div>

                    </form>
                </section>

            </div>

            <aside class="lg:col-span-4 space-y-4">

                <section aria-labelledby="heading-ringkasan"
                    class="bg-white border border-gray-200/80 border-t-[3px] border-t-brand-yellow rounded-[4px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                    <div class="p-5 sm:p-6">
                        <h2 id="heading-ringkasan" class="text-sm sm:text-[15px] font-bold text-[#1F2937] mb-4">
                            Ringkasan Pengajuan
                        </h2>

                        <dl class="space-y-2.5 text-xs">
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-gray-500">Nomor pesanan</dt>
                                <dd class="font-semibold text-[#1F2937] text-right tabular-nums">
                                    <?= htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8') ?>
                                </dd>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-gray-500">Penjual</dt>
                                <dd class="font-semibold text-[#1F2937] text-right">
                                    <?= htmlspecialchars((string)$primaryItem['nama_penjual'], ENT_QUOTES, 'UTF-8') ?>
                                </dd>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-gray-500">Jenis pengajuan</dt>
                                <dd class="font-semibold text-[#1F2937] text-right">
                                    Pengembalian barang &amp; dana
                                </dd>
                            </div>
                        </dl>

                        <hr class="border-gray-100 my-4" />

                        <div>
                            <p class="text-[11px] text-gray-500">Estimasi pengembalian dana</p>
                            <p class="text-lg sm:text-xl font-extrabold text-[#111827] mt-0.5 tabular-nums">
                                <?= htmlspecialchars(formatRupiahRingkas($estimasiDana), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                            <p class="text-[11px] text-gray-500 mt-0.5">
                                Jumlah akhir mengikuti hasil peninjauan.
                            </p>
                        </div>

                        <div class="mt-5 space-y-2.5">
                            <button type="submit"
                                form="form-pengembalian"
                                id="btn-submit-pengembalian"
                                <?= ($isReadOnly || $isExpired) ? 'disabled' : '' ?>
                                class="w-full min-h-[44px] bg-brand-yellow hover:bg-[#F0BC0F] active:scale-[0.99] disabled:opacity-50 disabled:active:scale-100 text-[#1F2937] text-xs sm:text-[13px] font-bold px-4 py-2.5 rounded-[4px] transition">
                                <?= $isReadOnly ? 'Pengembalian Sudah Diajukan' : 'Ajukan Pengembalian' ?>
                            </button>
                            <a href="<?= htmlspecialchars($detailPesananUrl, ENT_QUOTES, 'UTF-8') ?>"
                                id="btn-batal-pengembalian"
                                class="w-full min-h-[44px] bg-white hover:bg-gray-50 active:scale-[0.99] border border-gray-300 text-[#1F2937] text-xs sm:text-[13px] font-semibold px-4 py-2.5 rounded-[4px] flex items-center justify-center transition">
                                <?= $isReadOnly ? 'Kembali ke Detail Pesanan' : 'Batalkan' ?>
                            </a>
                        </div>
                    </div>

                    <div class="px-5 sm:px-6 py-4 border-t border-gray-100">
                        <h3 class="text-xs font-bold text-[#1F2937]">Butuh bantuan?</h3>
                        <p class="text-[11px] text-gray-500 mt-1 leading-relaxed">
                            Pelajari ketentuan pengembalian barang dan dana di Loot-E.
                        </p>
                        <button type="button"
                            id="btn-kebijakan"
                            class="inline-flex items-center gap-1.5 min-h-[36px] -ml-1 px-1 mt-2 text-xs font-bold text-[#1F2937] hover:text-[#9A7200] rounded-[3px] transition">
                            <span>Kebijakan Pengembalian</span>
                            <i class="ph ph-arrow-square-out text-sm" aria-hidden="true"></i>
                        </button>
                    </div>
                </section>

                <article class="bg-[#FFFBEB] border border-[#F3E2A2] p-4 sm:p-5 rounded-[4px]">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="inline-flex items-center gap-1.5 text-xs sm:text-[13px] font-bold text-[#1F2937]">
                            <i class="ph-bold ph-shield-check text-base text-[#1F2937]" aria-hidden="true"></i>
                            <span>Rekber Loot-E Protection</span>
                        </h2>
                        <span class="bg-brand-yellow text-[#1F2937] text-[10px] font-extrabold uppercase tracking-wide px-2 py-0.5 rounded-[3px]">
                            AMAN
                        </span>
                    </div>

                    <p class="mt-2 text-[11px] text-gray-600 leading-relaxed">
                        Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                    </p>

                    <div class="mt-3.5 grid grid-cols-2 gap-2">
                        <div class="bg-white border border-[#F3E2A2]/90 px-2.5 py-2 rounded-[3px] flex items-center gap-1.5 text-[10px] sm:text-[11px] font-semibold text-[#1F2937]">
                            <i class="ph ph-lock-simple text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                            <span class="leading-tight">Garansi Uang Kembali</span>
                        </div>
                        <div class="bg-white border border-[#F3E2A2]/90 px-2.5 py-2 rounded-[3px] flex items-center gap-1.5 text-[10px] sm:text-[11px] font-semibold text-[#1F2937]">
                            <i class="ph ph-shield-check text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                            <span class="leading-tight">Cek Fisik 2x24 Jam</span>
                        </div>
                    </div>
                </article>

            </aside>

        </div>
    </main>

    <dialog id="modal-pengajuan-sukses"
        aria-labelledby="modal-sukses-title"
        data-auto-open="<?= $flashSuccess !== null ? '1' : '0' ?>"
        class="bg-white border border-gray-200 rounded-[4px] p-0 max-w-md w-[calc(100%-2rem)] shadow-xl m-auto overflow-hidden">
        <div class="p-5 sm:p-6">
            <div class="flex items-start justify-between gap-3">
                <div class="inline-flex items-center justify-center w-10 h-10 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-700 shrink-0">
                    <i class="ph-fill ph-check-circle text-xl" aria-hidden="true"></i>
                </div>
                <button type="button"
                    data-close-dialog="modal-pengajuan-sukses"
                    aria-label="Tutup dialog"
                    class="w-9 h-9 inline-flex items-center justify-center text-gray-500 hover:text-[#111827] hover:bg-gray-100 rounded-[3px] transition">
                    <i class="ph ph-x text-base" aria-hidden="true"></i>
                </button>
            </div>
            <h2 id="modal-sukses-title" class="text-base font-bold text-[#111827] mt-3">
                Pengajuan Pengembalian Berhasil Dikirim
            </h2>
            <p class="text-xs text-gray-600 leading-relaxed mt-1">
                Pengajuan pengembalian kamu telah tercatat dan dana Rekber Loot-E tetap diamankan selama proses peninjauan.
            </p>
            <dl class="mt-4 bg-[#F4F5F7] rounded-[4px] p-3.5 space-y-2 text-xs">
                <div class="flex justify-between gap-2">
                    <dt class="text-gray-600">Nomor pesanan</dt>
                    <dd class="font-semibold text-[#111827]"><?= htmlspecialchars($orderCode, ENT_QUOTES, 'UTF-8') ?></dd>
                </div>
                <div class="flex justify-between gap-2">
                    <dt class="text-gray-600">Alasan</dt>
                    <dd id="summary-alasan" class="font-semibold text-[#111827] text-right">
                        <?= htmlspecialchars((string)($flashSuccess['alasan'] ?? $selectedAlasan), ENT_QUOTES, 'UTF-8') ?>
                    </dd>
                </div>
                <div class="flex justify-between gap-2">
                    <dt class="text-gray-600">Jumlah bukti</dt>
                    <dd id="summary-bukti" class="font-semibold text-[#111827]">
                        <?= (int)($flashSuccess['jumlah_bukti'] ?? count($existingEvidence)) ?> file
                    </dd>
                </div>
            </dl>
            <div class="mt-5 flex flex-col sm:flex-row gap-2.5">
                <a href="<?= htmlspecialchars($detailPesananUrl, ENT_QUOTES, 'UTF-8') ?>"
                    class="flex-1 min-h-[42px] bg-brand-yellow hover:bg-[#F0BC0F] text-[#1F2937] text-xs font-bold px-4 py-2 rounded-[4px] flex items-center justify-center transition">
                    Ke Detail Pesanan
                </a>
                <button type="button"
                    data-close-dialog="modal-pengajuan-sukses"
                    class="flex-1 min-h-[42px] bg-white hover:bg-gray-50 border border-gray-300 text-[#1F2937] text-xs font-semibold px-4 py-2 rounded-[4px] transition">
                    Tutup
                </button>
            </div>
        </div>
    </dialog>

    <dialog id="modal-kebijakan"
        aria-labelledby="modal-kebijakan-title"
        class="bg-white border border-gray-200 rounded-[4px] p-0 max-w-lg w-[calc(100%-2rem)] shadow-xl m-auto overflow-hidden">
        <div class="px-5 sm:px-6 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
            <h2 id="modal-kebijakan-title" class="text-sm sm:text-base font-bold text-[#111827]">
                Kebijakan Pengembalian Loot-E
            </h2>
            <button type="button"
                data-close-dialog="modal-kebijakan"
                aria-label="Tutup dialog"
                class="w-9 h-9 inline-flex items-center justify-center text-gray-500 hover:text-[#111827] hover:bg-gray-100 rounded-[3px] transition">
                <i class="ph ph-x text-base" aria-hidden="true"></i>
            </button>
        </div>
        <div class="px-5 sm:px-6 py-4 space-y-3 text-xs text-gray-600 leading-relaxed">
            <p>
                Pengajuan pengembalian barang dan dana dapat dilakukan selama masa pemeriksaan barang masih berlangsung.
            </p>
            <ul class="list-disc pl-4 space-y-1.5">
                <li>Sertakan foto atau video yang memperlihatkan kondisi produk serta kendala yang dialami secara jelas.</li>
                <li>Dana transaksi tetap ditahan oleh sistem Rekber Loot-E hingga proses peninjauan selesai.</li>
                <li>Jumlah akhir pengembalian dana mengikuti hasil verifikasi tim Loot-E.</li>
            </ul>
        </div>
        <div class="px-5 sm:px-6 py-3.5 bg-[#F8F9FA] border-t border-gray-100 flex items-center justify-between gap-3">
            <a href="help.php" class="text-xs font-bold text-[#1F2937] hover:text-[#9A7200] inline-flex items-center gap-1 transition">
                <span>Buka Pusat Bantuan</span>
                <i class="ph ph-arrow-right text-xs" aria-hidden="true"></i>
            </a>
            <button type="button"
                data-close-dialog="modal-kebijakan"
                class="min-h-[38px] bg-[#272727] hover:bg-black text-white text-xs font-semibold px-4 py-2 rounded-[4px] transition">
                Mengerti
            </button>
        </div>
    </dialog>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            var countdownEl = document.getElementById('inspection-countdown');
            var subtitleEl = document.getElementById('inspection-subtitle');
            var bannerEl = document.getElementById('inspection-banner');
            var submitBtn = document.getElementById('btn-submit-pengembalian');
            var formEl = document.getElementById('form-pengembalian');
            var alasanEl = document.getElementById('alasan-pengembalian');
            var deskripsiEl = document.getElementById('deskripsi-masalah');
            var counterEl = document.getElementById('deskripsi-counter');
            var errorBox = document.getElementById('form-error-box');
            var errorText = document.getElementById('form-error-text');
            var evidenceGrid = document.getElementById('evidence-grid');
            var addEvidenceBtn = document.getElementById('btn-tambah-bukti');
            var fileInput = document.getElementById('input-bukti');
            var modalSukses = document.getElementById('modal-pengajuan-sukses');
            var modalKebijakan = document.getElementById('modal-kebijakan');
            var btnKebijakan = document.getElementById('btn-kebijakan');

            var MAX_FILES = 5;
            var MAX_FILE_BYTES = 10 * 1024 * 1024;
            var ALLOWED_TYPES = ['image/jpeg', 'image/png', 'video/mp4'];
            var evidenceItems = [];

            function formatHMS(totalSeconds) {
                var sec = Math.max(0, totalSeconds);
                var h = Math.floor(sec / 3600);
                var m = Math.floor((sec % 3600) / 60);
                var s = sec % 60;
                return String(h).padStart(2, '0') + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
            }

            if (countdownEl) {
                var remaining = parseInt(countdownEl.getAttribute('data-seconds') || '0', 10);
                countdownEl.textContent = formatHMS(remaining);

                if (remaining > 0) {
                    var timerId = window.setInterval(function() {
                        remaining -= 1;
                        if (remaining <= 0) {
                            window.clearInterval(timerId);
                            countdownEl.textContent = '00:00:00';
                            if (subtitleEl) {
                                subtitleEl.textContent = 'Batas waktu pemeriksaan barang telah berakhir.';
                            }
                            if (bannerEl) {
                                bannerEl.classList.remove('bg-[#FFFCEB]', 'border-[#F3E2A2]');
                                bannerEl.classList.add('bg-red-50', 'border-red-200');
                            }
                            if (submitBtn) submitBtn.disabled = true;
                            if (alasanEl) alasanEl.disabled = true;
                            if (deskripsiEl) deskripsiEl.disabled = true;
                            if (addEvidenceBtn) addEvidenceBtn.disabled = true;
                            if (fileInput) fileInput.disabled = true;
                            return;
                        }
                        countdownEl.textContent = formatHMS(remaining);
                    }, 1000);
                }
            }

            function updateCounter() {
                if (!deskripsiEl || !counterEl) return;
                counterEl.textContent = deskripsiEl.value.length + '/500';
            }

            if (deskripsiEl) {
                deskripsiEl.addEventListener('input', function() {
                    updateCounter();
                    hideError();
                });
                updateCounter();
            }

            function showError(message) {
                if (!errorBox || !errorText) return;
                errorText.textContent = message;
                errorBox.classList.remove('hidden');
            }

            function hideError() {
                if (!errorBox) return;
                errorBox.classList.add('hidden');
            }

            function syncFileInput() {
                if (!fileInput || typeof DataTransfer === 'undefined') return;
                var dt = new DataTransfer();
                evidenceItems.forEach(function(item) {
                    if (item.file) {
                        dt.items.add(item.file);
                    }
                });
                fileInput.files = dt.files;
            }

            function renderEvidence() {
                if (!evidenceGrid || !addEvidenceBtn) return;

                evidenceGrid.querySelectorAll('[data-evidence-card]').forEach(function(node) {
                    node.remove();
                });

                evidenceItems.forEach(function(item) {
                    var card = document.createElement('div');
                    card.setAttribute('data-evidence-card', item.id);
                    card.className = 'relative w-[88px] h-[72px] rounded-[4px] bg-[#D1D5DB] border border-gray-200 overflow-hidden shrink-0';

                    if (item.type === 'image' && item.url) {
                        var img = document.createElement('img');
                        img.src = item.url;
                        img.alt = 'Preview bukti ' + item.name;
                        img.className = 'w-full h-full object-cover';
                        card.appendChild(img);
                    } else if (item.type === 'video') {
                        var vidWrap = document.createElement('div');
                        vidWrap.className = 'w-full h-full bg-[#272727] text-white flex flex-col items-center justify-center gap-0.5 px-1 text-center';
                        vidWrap.innerHTML = '<i class="ph-fill ph-video-camera text-base text-brand-yellow" aria-hidden="true"></i><span class="text-[9px] font-medium truncate w-full">' + item.name.replace(/</g, '&lt;') + '</span>';
                        card.appendChild(vidWrap);
                    }

                    var removeBtn = document.createElement('button');
                    removeBtn.type = 'button';
                    removeBtn.className = 'absolute top-1 right-1 w-5 h-5 rounded-full bg-[#374151] hover:bg-[#111827] text-white flex items-center justify-center transition';
                    removeBtn.setAttribute('aria-label', 'Hapus bukti ' + item.name);
                    removeBtn.innerHTML = '<i class="ph-bold ph-x text-[10px]" aria-hidden="true"></i>';
                    removeBtn.addEventListener('click', function() {
                        if (item.url && item.url.indexOf('blob:') === 0) {
                            URL.revokeObjectURL(item.url);
                        }
                        evidenceItems = evidenceItems.filter(function(entry) {
                            return entry.id !== item.id;
                        });
                        syncFileInput();
                        renderEvidence();
                    });

                    card.appendChild(removeBtn);
                    evidenceGrid.insertBefore(card, addEvidenceBtn);
                });

                if (evidenceItems.length >= MAX_FILES) {
                    addEvidenceBtn.classList.add('hidden');
                } else {
                    addEvidenceBtn.classList.remove('hidden');
                }
            }

            if (addEvidenceBtn && fileInput) {
                addEvidenceBtn.addEventListener('click', function() {
                    if (!addEvidenceBtn.disabled) {
                        fileInput.click();
                    }
                });

                fileInput.addEventListener('change', function() {
                    hideError();
                    var files = Array.prototype.slice.call(fileInput.files || []);
                    for (var i = 0; i < files.length; i++) {
                        if (evidenceItems.length >= MAX_FILES) {
                            showError('Maksimal ' + MAX_FILES + ' file bukti pendukung yang dapat diunggah.');
                            break;
                        }
                        var file = files[i];
                        if (ALLOWED_TYPES.indexOf(file.type) === -1) {
                            showError('Format file harus JPG, PNG, atau MP4.');
                            continue;
                        }
                        if (file.size > MAX_FILE_BYTES) {
                            showError('Ukuran setiap file maksimal 10 MB.');
                            continue;
                        }
                        var isVideo = file.type === 'video/mp4';
                        evidenceItems.push({
                            id: 'file-' + Date.now() + '-' + i,
                            name: file.name,
                            type: isVideo ? 'video' : 'image',
                            url: isVideo ? '' : URL.createObjectURL(file),
                            file: file
                        });
                    }
                    syncFileInput();
                    renderEvidence();
                });
            }

            if (formEl) {
                formEl.addEventListener('submit', function(e) {
                    hideError();

                    if (submitBtn && submitBtn.disabled) {
                        e.preventDefault();
                        showError('Pengajuan pengembalian tidak tersedia saat ini.');
                        return;
                    }

                    var alasan = alasanEl ? alasanEl.value.trim() : '';
                    var deskripsi = deskripsiEl ? deskripsiEl.value.trim() : '';

                    if (!alasan) {
                        e.preventDefault();
                        showError('Pilih alasan pengembalian terlebih dahulu.');
                        if (alasanEl) alasanEl.focus();
                        return;
                    }

                    if (deskripsi.length < 10) {
                        e.preventDefault();
                        showError('Deskripsi masalah minimal 10 karakter agar kendala jelas.');
                        if (deskripsiEl) deskripsiEl.focus();
                        return;
                    }

                    if (evidenceItems.length === 0) {
                        e.preventDefault();
                        showError('Unggah minimal 1 foto atau video sebagai bukti pendukung.');
                        if (addEvidenceBtn) addEvidenceBtn.focus();
                        return;
                    }

                    syncFileInput();
                });
            }

            if (modalSukses && modalSukses.getAttribute('data-auto-open') === '1' && typeof modalSukses.showModal === 'function') {
                modalSukses.showModal();
            }

            if (btnKebijakan && modalKebijakan && typeof modalKebijakan.showModal === 'function') {
                btnKebijakan.addEventListener('click', function() {
                    modalKebijakan.showModal();
                });
            }

            document.querySelectorAll('[data-close-dialog]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var targetId = btn.getAttribute('data-close-dialog');
                    var dlg = targetId ? document.getElementById(targetId) : null;
                    if (dlg && typeof dlg.close === 'function') {
                        dlg.close();
                    }
                });
            });

            [modalSukses, modalKebijakan].forEach(function(dlg) {
                if (!dlg) return;
                dlg.addEventListener('click', function(e) {
                    if (e.target === dlg) {
                        dlg.close();
                    }
                });
            });
        })();
    </script>

</body>

</html>