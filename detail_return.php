<?php
require_once "auth.php";
blockAdminAccess();
require_once "config/helpers.php";

$requestedId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!isLoggedIn()) {
    $redirectTarget = 'detail_return.php' . ($requestedId > 0 ? '?id=' . $requestedId : '');
    header("Location: login.php?redirect=" . urlencode($redirectTarget));
    exit;
}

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

// Guard BR-04: hanya seller terverifikasi yang dapat meninjau detail return toko.
if ((int)$userRow['is_verified'] !== 1) {
    $_SESSION['verifikasi_flash'] = [
        'type'    => 'error',
        'message' => 'Selesaikan verifikasi akun terlebih dahulu untuk mengakses Detail Pengajuan Return.',
    ];
    header("Location: verifikasi_akun.php");
    exit;
}

function ensureDetailReturnSchema(PDO $db): void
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

function formatRupiahDetailReturn(int $angka): string
{
    return 'Rp' . number_format($angka, 0, ',', '.');
}

function formatTanggalDetailReturn(?string $datetime): string
{
    if ($datetime === null || trim($datetime) === '') {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return (string)$datetime;
    }
    static $bulan = [
        1  => 'Januari',
        2  => 'Februari',
        3  => 'Maret',
        4  => 'April',
        5  => 'Mei',
        6  => 'Juni',
        7  => 'Juli',
        8  => 'Agustus',
        9  => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];
    return date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('F', $ts)) . ' ' . date('Y, H:i', $ts) . ' WIB';
}

function formatNomorPesananReturn(int $pesananId, string $tipeTransaksi): string
{
    $prefix = match ($tipeTransaksi) {
        'hasil_nego'   => '#NGS-',
        'hasil_barter' => '#BTR-',
        default        => '#ORD-',
    };
    return $prefix . str_pad((string)$pesananId, 4, '0', STR_PAD_LEFT);
}

ensureDetailReturnSchema($db);

if (empty($_SESSION['csrf_detail_return'])) {
    $_SESSION['csrf_detail_return'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_detail_return'];

$flash = null;
if (!empty($_SESSION['detail_return_flash']) && is_array($_SESSION['detail_return_flash'])) {
    $flash = $_SESSION['detail_return_flash'];
    unset($_SESSION['detail_return_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');
    $returnId    = (int)($_POST['return_id'] ?? $requestedId);
    $redirectUrl = $returnId > 0 ? 'detail_return.php?id=' . $returnId : 'kelola_return.php';

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['detail_return_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    if ($returnId <= 0 || !in_array($action, ['setujui_return', 'tolak_return'], true)) {
        $_SESSION['detail_return_flash'] = [
            'type'    => 'error',
            'message' => 'Permintaan aksi return tidak valid.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    try {
        $db->beginTransaction();

        $stmtLock = $db->prepare("
            SELECT pg.id, pg.id_pesanan, pg.id_pembeli, pg.status,
                   p.id_penjual, pb.nama AS nama_pembeli
            FROM pengembalian pg
            INNER JOIN pesanan ps ON ps.id = pg.id_pesanan
            INNER JOIN detail_pesanan dp ON dp.id = (
                SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
            )
            INNER JOIN produk p ON p.id = dp.id_produk
            INNER JOIN pengguna pb ON pb.id = pg.id_pembeli
            WHERE pg.id = ?
            FOR UPDATE
        ");
        $stmtLock->execute([$returnId]);
        $retRow = $stmtLock->fetch();

        if (!$retRow || (int)$retRow['id_penjual'] !== $userId) {
            throw new RuntimeException('Pengajuan return tidak ditemukan atau bukan milik tokomu.');
        }

        if ((int)$retRow['id_pembeli'] === $userId) {
            throw new RuntimeException('Tidak dapat memproses return pada pesanan milik sendiri (BR-01).');
        }

        if ((string)$retRow['status'] !== 'menunggu_tinjauan') {
            throw new RuntimeException('Pengajuan return ini sudah diproses sebelumnya.');
        }

        $kodeReturn = '#RET-' . str_pad((string)$returnId, 3, '0', STR_PAD_LEFT);

        if ($action === 'setujui_return') {
            $stmtApprove = $db->prepare("
                UPDATE pengembalian
                SET status = 'selesai'
                WHERE id = ?
            ");
            $stmtApprove->execute([$returnId]);

            $db->commit();
            $_SESSION['detail_return_flash'] = [
                'type'    => 'success',
                'message' => 'Pengajuan return ' . $kodeReturn . ' berhasil disetujui dan pengembalian selesai diproses.',
            ];
        } else {
            $alasanTolak = trim((string)($_POST['alasan_tolak'] ?? ''));
            if ($alasanTolak === '') {
                throw new RuntimeException('Alasan penolakan wajib diisi.');
            }
            $alasanTolak = mb_substr($alasanTolak, 0, 255);

            $stmtReject = $db->prepare("
                UPDATE pengembalian
                SET status = 'ditolak', alasan_tolak = ?
                WHERE id = ?
            ");
            $stmtReject->execute([$alasanTolak, $returnId]);

            $db->commit();
            $_SESSION['detail_return_flash'] = [
                'type'    => 'success',
                'message' => 'Pengajuan return ' . $kodeReturn . ' telah ditolak.',
            ];
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['detail_return_flash'] = [
            'type'    => 'error',
            'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses pengajuan return. Silakan coba lagi.',
        ];
    }

    header("Location: " . $redirectUrl);
    exit;
}

if ($requestedId <= 0) {
    $_SESSION['kelola_return_flash'] = [
        'type'    => 'error',
        'message' => 'ID pengajuan return tidak valid.',
    ];
    header("Location: kelola_return.php");
    exit;
}

$stmtDetail = $db->prepare("
    SELECT
        pg.id,
        pg.id_pesanan,
        pg.id_pembeli,
        pg.alasan,
        pg.deskripsi,
        pg.estimasi_dana,
        pg.status AS status_db,
        pg.alasan_tolak,
        pg.created_at,
        ps.tipe_transaksi,
        dp.kuantitas,
        dp.harga_satuan,
        p.id_penjual,
        p.nama_produk,
        p.kondisi,
        COALESCE(
            NULLIF(TRIM(p.foto), ''),
            (SELECT pf.path_foto FROM produk_foto pf WHERE pf.id_produk = p.id ORDER BY pf.urutan ASC, pf.id ASC LIMIT 1)
        ) AS foto_produk,
        k.nama_kategori,
        pb.nama AS pembeli_nama
    FROM pengembalian pg
    INNER JOIN pesanan ps ON ps.id = pg.id_pesanan
    INNER JOIN detail_pesanan dp ON dp.id = (
        SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
    )
    INNER JOIN produk p ON p.id = dp.id_produk
    INNER JOIN kategori k ON k.id = p.id_kategori
    INNER JOIN pengguna pb ON pb.id = pg.id_pembeli
    WHERE pg.id = ? AND p.id_penjual = ?
    LIMIT 1
");
$stmtDetail->execute([$requestedId, $userId]);
$detailRow = $stmtDetail->fetch();

if (!$detailRow) {
    $_SESSION['kelola_return_flash'] = [
        'type'    => 'error',
        'message' => 'Pengajuan return tidak ditemukan atau bukan milik tokomu.',
    ];
    header("Location: kelola_return.php");
    exit;
}

$stmtBukti = $db->prepare("
    SELECT id, path_file, nama_asli, tipe_mime
    FROM pengembalian_bukti
    WHERE id_pengembalian = ?
    ORDER BY id ASC
");
$stmtBukti->execute([$requestedId]);
$buktiList = $stmtBukti->fetchAll();

$statusDb  = (string)$detailRow['status_db'];
$statusKey = $statusDb === 'menunggu_tinjauan' ? 'menunggu_persetujuan' : $statusDb;
$alasanTolakDb = trim((string)($detailRow['alasan_tolak'] ?? ''));

$returnItem = [
    'id'            => (int)$detailRow['id'],
    'kode'          => '#RET-' . str_pad((string)$detailRow['id'], 3, '0', STR_PAD_LEFT),
    'nomor_pesanan' => formatNomorPesananReturn((int)$detailRow['id_pesanan'], (string)$detailRow['tipe_transaksi']),
    'tanggal_penuh' => formatTanggalDetailReturn((string)$detailRow['created_at']),
    'nama_produk'   => (string)$detailRow['nama_produk'],
    'nama_kategori' => (string)$detailRow['nama_kategori'],
    'kondisi'       => (string)$detailRow['kondisi'],
    'jumlah'        => max(1, (int)$detailRow['kuantitas']),
    'foto'          => !empty($detailRow['foto_produk']) ? (string)$detailRow['foto_produk'] : null,
    'pembeli_nama'  => (string)$detailRow['pembeli_nama'],
    'nominal'       => (int)$detailRow['estimasi_dana'],
    'alasan'        => (string)$detailRow['alasan'],
    'deskripsi'     => (string)$detailRow['deskripsi'],
    'alasan_tolak'  => $alasanTolakDb,
    'status'        => $statusKey,
];

$currentUser       = getCurrentUser();
$navActivePage     = 'kelola_return';
$accountActiveMenu = 'toko_return';
$accountSidebarUser = [
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'is_verified' => 1,
];

$rejectDesc = $alasanTolakDb !== ''
    ? 'Alasan penolakan: ' . $alasanTolakDb
    : 'Permintaan pengembalian ini telah ditolak dan alasan penolakan disampaikan kepada pembeli.';

$statusBadgeMap = [
    'menunggu_persetujuan' => [
        'label'       => 'Menunggu Persetujuan',
        'badgeClass'  => 'bg-[#FEF3C7] text-[#92400E]',
        'bannerClass' => 'bg-[#FEF6D8] border-[#FDE68A]/70',
        'iconClass'   => 'ph ph-clock text-[#92400E]',
        'bannerTitle' => 'Menunggu tanggapan Anda',
        'bannerDesc'  => 'Periksa alasan dan bukti pengembalian sebelum memberikan keputusan.',
    ],
    'disetujui' => [
        'label'       => 'Disetujui',
        'badgeClass'  => 'bg-emerald-50 text-[#158055]',
        'bannerClass' => 'bg-emerald-50/80 border-emerald-200/80',
        'iconClass'   => 'ph ph-check-circle text-[#158055]',
        'bannerTitle' => 'Pengajuan return telah disetujui',
        'bannerDesc'  => 'Menunggu pembeli mengirimkan barang retur ke alamat toko Anda.',
    ],
    'ditolak' => [
        'label'       => 'Ditolak',
        'badgeClass'  => 'bg-red-50 text-[#B91C1C]',
        'bannerClass' => 'bg-red-50/80 border-red-200/80',
        'iconClass'   => 'ph ph-x-circle text-[#B91C1C]',
        'bannerTitle' => 'Pengajuan return ditolak',
        'bannerDesc'  => $rejectDesc,
    ],
    'selesai' => [
        'label'       => 'Selesai',
        'badgeClass'  => 'bg-emerald-50 text-[#158055]',
        'bannerClass' => 'bg-emerald-50/80 border-emerald-200/80',
        'iconClass'   => 'ph ph-check-circle text-[#158055]',
        'bannerTitle' => 'Pengajuan return selesai',
        'bannerDesc'  => 'Barang retur telah dikonfirmasi dan dana rekber telah dikembalikan kepada pembeli.',
    ],
];

$statusMeta = $statusBadgeMap[$statusKey] ?? $statusBadgeMap['menunggu_persetujuan'];
$isPending  = $statusKey === 'menunggu_persetujuan';
$catIcon    = kategoriIcon((string)$returnItem['nama_kategori']);
$hasFoto    = !empty($returnItem['foto']) && is_string($returnItem['foto']) && file_exists($returnItem['foto']);
$buktiCount = count($buktiList);
$fotoCount  = 0;
foreach ($buktiList as $bItem) {
    if (str_starts_with((string)($bItem['tipe_mime'] ?? ''), 'image/')) {
        $fotoCount++;
    }
}
$buktiCountLabel = $buktiCount === 0
    ? '0 file'
    : ($fotoCount === $buktiCount ? $fotoCount . ' foto' : $buktiCount . ' file');
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Detail Pengajuan Return <?= htmlspecialchars($returnItem['kode'], ENT_QUOTES, 'UTF-8') ?> | Loot-E</title>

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

        #modal-setujui-return::backdrop,
        #modal-tolak-return::backdrop,
        #modal-lightbox-bukti::backdrop {
            background: rgba(24, 24, 27, 0.56);
            backdrop-filter: blur(2px);
        }

        #modal-setujui-return[open],
        #modal-tolak-return[open],
        #modal-lightbox-bukti[open] {
            animation: detailReturnDialogIn 160ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes detailReturnDialogIn {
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

            *,
            #modal-setujui-return[open],
            #modal-tolak-return[open],
            #modal-lightbox-bukti[open] {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body class="bg-[#F4F4F4] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-6 sm:py-8 md:py-10">
        <div class="flex flex-col lg:flex-row items-start gap-6">

            <?php require_once 'components/account_sidebar.php'; ?>

            <section class="flex-1 w-full min-w-0" aria-labelledby="heading-detail-return">
                <a href="kelola_return.php"
                    class="inline-flex items-center gap-1.5 min-h-[44px] sm:min-h-0 py-1 text-xs font-medium text-[#52525B] hover:text-[#272727] transition">
                    <i class="ph ph-arrow-left text-sm shrink-0" aria-hidden="true"></i>
                    <span>Kembali ke Kelola Return</span>
                </a>

                <header class="mt-1 sm:mt-2.5 flex flex-col sm:flex-row sm:items-start justify-between gap-2.5 sm:gap-4">
                    <div class="min-w-0">
                        <h1 id="heading-detail-return" class="text-xl sm:text-2xl md:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                            Detail Pengajuan Return
                        </h1>
                        <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                            Tinjau permintaan pengembalian barang dari pembeli.
                        </p>
                    </div>
                    <span id="detail-status-badge"
                        class="inline-flex items-center self-start px-3 py-1.5 rounded-[2px] text-xs font-semibold whitespace-nowrap shrink-0 <?= htmlspecialchars($statusMeta['badgeClass'], ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </header>

                <?php if ($flash !== null): ?>
                    <?php $isFlashError = ($flash['type'] ?? '') === 'error'; ?>
                    <div role="alert"
                        class="mt-4 px-4 py-3 rounded-[2px] border text-xs sm:text-[13px] font-medium flex items-center gap-2.5 <?= $isFlashError ? 'bg-red-50 border-red-200 text-red-700' : 'bg-emerald-50 border-emerald-200 text-emerald-800' ?>">
                        <i class="ph-bold <?= $isFlashError ? 'ph-warning-circle' : 'ph-check-circle' ?> text-base shrink-0" aria-hidden="true"></i>
                        <span><?= htmlspecialchars((string)($flash['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                <?php endif; ?>

                <div id="detail-status-banner"
                    class="mt-4 rounded-[2px] border px-4 py-3.5 flex items-start gap-3 <?= htmlspecialchars($statusMeta['bannerClass'], ENT_QUOTES, 'UTF-8') ?>">
                    <i id="detail-banner-icon" class="<?= htmlspecialchars($statusMeta['iconClass'], ENT_QUOTES, 'UTF-8') ?> text-[18px] shrink-0 mt-0.5" aria-hidden="true"></i>
                    <div class="min-w-0">
                        <p id="detail-banner-title" class="text-xs sm:text-[13px] font-bold text-[#272727] leading-snug">
                            <?= htmlspecialchars($statusMeta['bannerTitle'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                        <p id="detail-banner-desc" class="text-xs text-[#52525B] mt-0.5 leading-relaxed">
                            <?= htmlspecialchars($statusMeta['bannerDesc'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    </div>
                </div>

                <!-- Card 1: Informasi Pengajuan -->
                <div class="mt-4 bg-white rounded-[2px] border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-4 sm:p-5 md:p-6">
                    <h2 class="text-sm sm:text-[15px] font-bold text-[#272727]">
                        Informasi Pengajuan
                    </h2>

                    <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-3 sm:gap-4 pb-4 border-b border-gray-200/80">
                        <div class="min-w-0">
                            <p class="text-[11px] text-[#6B7280] font-medium">ID Pengajuan</p>
                            <p class="text-xs sm:text-[13px] font-bold text-[#272727] tabular-nums mt-0.5">
                                <?= htmlspecialchars((string)$returnItem['kode'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] text-[#6B7280] font-medium">Nomor Pesanan</p>
                            <p class="text-xs sm:text-[13px] font-bold text-[#272727] tabular-nums mt-0.5">
                                <?= htmlspecialchars((string)$returnItem['nomor_pesanan'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div class="min-w-0">
                            <p class="text-[11px] text-[#6B7280] font-medium">Tanggal Pengajuan</p>
                            <p class="text-xs sm:text-[13px] font-medium text-[#272727] mt-0.5">
                                <?= htmlspecialchars((string)$returnItem['tanggal_penuh'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div class="flex items-start sm:items-center gap-3.5 sm:gap-4 min-w-0 flex-1">
                            <div class="w-[92px] h-[68px] sm:w-[108px] sm:h-[78px] rounded-[6px] bg-[#F4F4F4] border border-[#E5E7EB] shrink-0 flex flex-col items-center justify-center overflow-hidden p-2">
                                <?php if ($hasFoto): ?>
                                    <img src="<?= htmlspecialchars((string)$returnItem['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars((string)$returnItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                        width="108" height="78"
                                        class="w-full h-full object-contain" />
                                <?php else: ?>
                                    <i class="ph <?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?> text-[26px] text-[#52525B]" aria-hidden="true"></i>
                                    <span class="text-[10px] font-semibold text-[#52525B] uppercase tracking-wider mt-1 truncate max-w-full">
                                        <?= htmlspecialchars((string)$returnItem['nama_kategori'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div class="min-w-0 flex-1">
                                <p class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                    <?= htmlspecialchars((string)$returnItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-xs text-[#6B7280] mt-1">
                                    Kondisi: <?= htmlspecialchars((string)$returnItem['kondisi'], ENT_QUOTES, 'UTF-8') ?> &bull; Jumlah: <?= (int)$returnItem['jumlah'] ?>
                                </p>
                                <p class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-1.5">
                                    <?= htmlspecialchars(formatRupiahDetailReturn((int)$returnItem['nominal']), ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                        </div>

                        <div class="pt-3 md:pt-0 border-t md:border-t-0 md:border-l border-gray-200 md:pl-6 md:w-[230px] lg:w-[250px] shrink-0">
                            <p class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#272727]">
                                <i class="ph ph-user text-sm text-[#52525B] shrink-0" aria-hidden="true"></i>
                                <span><?= htmlspecialchars((string)$returnItem['pembeli_nama'], ENT_QUOTES, 'UTF-8') ?></span>
                            </p>
                            <button type="button" id="btn-chat-pembeli"
                                class="mt-2.5 w-full min-h-[44px] sm:min-h-[38px] px-4 py-2 bg-[#FAFAFA] hover:bg-gray-100 active:scale-[0.99] text-[#272727] border border-gray-300 text-xs font-semibold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                <i class="ph ph-chat-circle-dots text-sm text-[#52525B] shrink-0" aria-hidden="true"></i>
                                <span>Chat Pembeli</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Card 2: Alasan & Bukti Pengembalian -->
                <div class="mt-4 bg-white rounded-[2px] border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-4 sm:p-5 md:p-6">
                    <h2 class="text-sm sm:text-[15px] font-bold text-[#272727]">
                        Alasan &amp; Bukti Pengembalian
                    </h2>

                    <div class="mt-4 space-y-4">
                        <div class="flex flex-col sm:flex-row sm:items-baseline gap-1 sm:gap-3">
                            <span class="sm:w-[178px] shrink-0 text-xs text-[#52525B] font-medium">Alasan Pengembalian</span>
                            <span class="hidden sm:inline text-xs text-[#52525B]" aria-hidden="true">:</span>
                            <p class="text-xs sm:text-[13px] font-medium text-[#272727] flex-1 min-w-0">
                                <?= htmlspecialchars((string)$returnItem['alasan'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <div class="flex flex-col sm:flex-row sm:items-baseline gap-1 sm:gap-3">
                            <span class="sm:w-[178px] shrink-0 text-xs text-[#52525B] font-medium">Deskripsi Permasalahan</span>
                            <span class="hidden sm:inline text-xs text-[#52525B]" aria-hidden="true">:</span>
                            <p class="text-xs sm:text-[13px] italic text-[#374151] leading-relaxed flex-1 min-w-0">
                                <?= htmlspecialchars((string)$returnItem['deskripsi'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <div class="flex flex-col sm:flex-row sm:items-start gap-2 sm:gap-3">
                            <span class="sm:w-[178px] shrink-0 text-xs text-[#52525B] font-medium sm:pt-0.5">
                                Bukti Pengembalian (<?= htmlspecialchars($buktiCountLabel, ENT_QUOTES, 'UTF-8') ?>)
                            </span>
                            <span class="hidden sm:inline text-xs text-[#52525B] sm:pt-0.5" aria-hidden="true">:</span>
                            <div class="flex-1 min-w-0">
                                <?php if (!empty($buktiList)): ?>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                        <?php foreach ($buktiList as $bIdx => $bukti): ?>
                                            <?php
                                            $srcPath    = (string)($bukti['path_file'] ?? '');
                                            $mimeType   = (string)($bukti['tipe_mime'] ?? '');
                                            $namaAsli   = trim((string)($bukti['nama_asli'] ?? ''));
                                            $altText    = $namaAsli !== '' ? $namaAsli : 'Bukti pengembalian ' . ($bIdx + 1);
                                            $fileExists = $srcPath !== '' && file_exists($srcPath);
                                            $isVideo    = str_starts_with($mimeType, 'video/');
                                            ?>
                                            <div class="relative aspect-[16/10] rounded-[4px] overflow-hidden bg-[#F4F4F4] border border-gray-200 group">
                                                <?php if ($fileExists && $isVideo): ?>
                                                    <video controls preload="metadata"
                                                        class="w-full h-full object-cover bg-black">
                                                        <source src="<?= htmlspecialchars($srcPath, ENT_QUOTES, 'UTF-8') ?>"
                                                            type="<?= htmlspecialchars($mimeType, ENT_QUOTES, 'UTF-8') ?>" />
                                                        Browser tidak mendukung pemutaran video.
                                                    </video>
                                                <?php elseif ($fileExists): ?>
                                                    <img src="<?= htmlspecialchars($srcPath, ENT_QUOTES, 'UTF-8') ?>"
                                                        alt="<?= htmlspecialchars($altText, ENT_QUOTES, 'UTF-8') ?>"
                                                        width="480" height="300"
                                                        class="w-full h-full object-cover" />
                                                    <button type="button"
                                                        data-lightbox-src="<?= htmlspecialchars($srcPath, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-lightbox-alt="<?= htmlspecialchars($altText, ENT_QUOTES, 'UTF-8') ?>"
                                                        aria-label="Perbesar <?= htmlspecialchars($altText, ENT_QUOTES, 'UTF-8') ?>"
                                                        class="absolute top-2.5 right-2.5 w-9 h-9 sm:w-8 sm:h-8 rounded-[4px] bg-black/60 hover:bg-black/80 text-white flex items-center justify-center transition">
                                                        <i class="ph-bold ph-corners-out text-sm" aria-hidden="true"></i>
                                                    </button>
                                                <?php else: ?>
                                                    <div class="w-full h-full flex flex-col items-center justify-center text-[#6B7280] p-4 text-center">
                                                        <i class="ph ph-image text-3xl" aria-hidden="true"></i>
                                                        <span class="text-xs mt-1.5">File bukti tidak ditemukan</span>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p class="text-xs text-[#6B7280]">Tidak ada foto atau video bukti yang dilampirkan.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Card 3: Rincian Pengembalian Dana -->
                <div class="mt-4 bg-white rounded-[2px] border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] p-4 sm:p-5 md:p-6">
                    <h2 class="text-sm sm:text-[15px] font-bold text-[#272727]">
                        Rincian Pengembalian Dana
                    </h2>

                    <div class="mt-3.5 pb-3.5 border-b border-gray-200/80 flex items-center justify-between gap-4 text-xs sm:text-[13px]">
                        <span class="text-[#52525B]">Harga Produk</span>
                        <span class="font-medium text-[#272727] tabular-nums">
                            <?= htmlspecialchars(formatRupiahDetailReturn((int)$returnItem['nominal']), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <div class="mt-3.5 flex items-center justify-between gap-4">
                        <span class="text-xs sm:text-sm font-bold text-[#272727]">Total Pengembalian Dana</span>
                        <span class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums">
                            <?= htmlspecialchars(formatRupiahDetailReturn((int)$returnItem['nominal']), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>

                    <p class="mt-1.5 text-[11px] text-[#6B7280]">
                        Dana dikembalikan setelah barang retur diterima dan dikonfirmasi.
                    </p>
                </div>

                <?php if ($isPending): ?>
                    <div id="detail-action-bar" class="mt-5 flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2.5 sm:gap-3">
                        <button type="button" id="btn-open-tolak"
                            class="w-full sm:w-auto sm:min-w-[156px] min-h-[44px] sm:min-h-[40px] px-6 py-2.5 bg-[#DC2626] hover:bg-[#B91C1C] active:scale-[0.99] text-white text-xs sm:text-[13px] font-bold rounded-[2px] transition">
                            Tolak Pengajuan
                        </button>
                        <button type="button" id="btn-open-setujui"
                            class="w-full sm:w-auto sm:min-w-[156px] min-h-[44px] sm:min-h-[40px] px-6 py-2.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-bold rounded-[2px] transition">
                            Terima Pengajuan
                        </button>
                    </div>
                <?php endif; ?>
            </section>

        </div>
    </main>

    <!-- Modal Setujui Pengajuan Return -->
    <dialog id="modal-setujui-return"
        aria-labelledby="setujui-return-title"
        class="p-0 bg-transparent max-w-[500px] w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white rounded-[2px] shadow-[0_12px_32px_rgba(0,0,0,0.14)] p-6 sm:p-7 text-left max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-4">
                <div class="min-w-0">
                    <h2 id="setujui-return-title" class="text-lg sm:text-[20px] font-bold text-[#272727] tracking-tight leading-snug">
                        Setujui Pengajuan Return?
                    </h2>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1.5 leading-relaxed">
                        Pastikan Anda telah memeriksa alasan dan bukti pengembalian.
                    </p>
                </div>
                <button type="button" data-close-setujui
                    aria-label="Tutup modal setujui return"
                    class="w-8 h-8 -mr-2 -mt-1 flex items-center justify-center text-[#52525B] hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition shrink-0">
                    <i class="ph ph-x text-lg" aria-hidden="true"></i>
                </button>
            </div>

            <div class="mt-4 border border-gray-200 rounded-[2px] p-3.5 sm:p-4 flex items-center gap-4">
                <div class="w-[96px] h-[70px] sm:w-[108px] sm:h-[78px] rounded-[6px] bg-[#F4F4F4] border border-[#E5E7EB] shrink-0 flex flex-col items-center justify-center overflow-hidden p-2">
                    <?php if ($hasFoto): ?>
                        <img src="<?= htmlspecialchars((string)$returnItem['foto'], ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars((string)$returnItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                            width="108" height="78"
                            class="w-full h-full object-contain" />
                    <?php else: ?>
                        <i class="ph <?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?> text-[24px] text-[#52525B]" aria-hidden="true"></i>
                        <span class="text-[10px] font-semibold text-[#52525B] uppercase tracking-wider mt-1 truncate max-w-full">
                            <?= htmlspecialchars((string)$returnItem['nama_kategori'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug line-clamp-2">
                        <?= htmlspecialchars((string)$returnItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-xs text-[#6B7280] mt-1 truncate">
                        <?= htmlspecialchars((string)$returnItem['kode'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string)$returnItem['pembeli_nama'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-1.5">
                        <?= htmlspecialchars(formatRupiahDetailReturn((int)$returnItem['nominal']), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>
            </div>

            <div class="mt-3.5 bg-[#FEF8E2] px-4 py-3.5 rounded-[2px] flex items-start gap-2.5">
                <i class="ph ph-info text-[18px] text-[#373737] shrink-0 mt-0.5" aria-hidden="true"></i>
                <p class="text-xs text-[#373737] leading-relaxed">
                    Pembeli dapat mengirimkan kembali barang setelah pengajuan disetujui. Dana belum dikembalikan pada tahap ini.
                </p>
            </div>

            <form method="POST" action="detail_return.php?id=<?= (int)$returnItem['id'] ?>" class="mt-6">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="setujui_return" />
                <input type="hidden" name="return_id" value="<?= (int)$returnItem['id'] ?>" />
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button type="button" data-close-setujui
                        class="w-full min-h-[44px] sm:min-h-[42px] py-2.5 px-4 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-[#52525B] hover:border-[#272727] text-xs sm:text-[13px] font-bold rounded-[2px] transition">
                        Batal
                    </button>
                    <button type="submit"
                        class="w-full min-h-[44px] sm:min-h-[42px] py-2.5 px-4 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-bold rounded-[2px] transition">
                        Setujui Pengajuan
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Tolak Pengajuan Return -->
    <dialog id="modal-tolak-return"
        aria-labelledby="tolak-return-title"
        class="p-0 bg-transparent max-w-[500px] w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white rounded-[2px] shadow-[0_12px_32px_rgba(0,0,0,0.14)] p-6 sm:p-7 text-left max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-4">
                <div class="min-w-0">
                    <h2 id="tolak-return-title" class="text-lg sm:text-[20px] font-bold text-[#272727] tracking-tight leading-snug">
                        Tolak Pengajuan Return?
                    </h2>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1.5 leading-relaxed">
                        Berikan alasan penolakan yang akan disampaikan kepada pembeli.
                    </p>
                </div>
                <button type="button" data-close-tolak
                    aria-label="Tutup modal tolak return"
                    class="w-8 h-8 -mr-2 -mt-1 flex items-center justify-center text-[#52525B] hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition shrink-0">
                    <i class="ph ph-x text-lg" aria-hidden="true"></i>
                </button>
            </div>

            <div class="mt-4 border border-gray-200 rounded-[2px] p-3.5 sm:p-4 flex items-center gap-4">
                <div class="w-[96px] h-[70px] sm:w-[108px] sm:h-[78px] rounded-[6px] bg-[#F4F4F4] border border-[#E5E7EB] shrink-0 flex flex-col items-center justify-center overflow-hidden p-2">
                    <?php if ($hasFoto): ?>
                        <img src="<?= htmlspecialchars((string)$returnItem['foto'], ENT_QUOTES, 'UTF-8') ?>"
                            alt="<?= htmlspecialchars((string)$returnItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                            width="108" height="78"
                            class="w-full h-full object-contain" />
                    <?php else: ?>
                        <i class="ph <?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?> text-[24px] text-[#52525B]" aria-hidden="true"></i>
                        <span class="text-[10px] font-semibold text-[#52525B] uppercase tracking-wider mt-1 truncate max-w-full">
                            <?= htmlspecialchars((string)$returnItem['nama_kategori'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug line-clamp-2">
                        <?= htmlspecialchars((string)$returnItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-xs text-[#6B7280] mt-1 truncate">
                        <?= htmlspecialchars((string)$returnItem['kode'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string)$returnItem['pembeli_nama'], ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-1.5">
                        <?= htmlspecialchars(formatRupiahDetailReturn((int)$returnItem['nominal']), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                </div>
            </div>

            <form id="form-tolak-return" method="POST" action="detail_return.php?id=<?= (int)$returnItem['id'] ?>" class="mt-4" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="tolak_return" />
                <input type="hidden" name="return_id" value="<?= (int)$returnItem['id'] ?>" />

                <div>
                    <label for="input-alasan-tolak" class="block text-xs font-bold text-[#272727] mb-2">
                        Alasan Penolakan <span class="text-[#DC2626]" aria-hidden="true">*</span>
                    </label>
                    <textarea id="input-alasan-tolak"
                        name="alasan_tolak"
                        rows="4"
                        maxlength="255"
                        required
                        aria-describedby="tolak-return-helper"
                        placeholder="Masukkan alasan penolakan..."
                        class="w-full bg-white border border-gray-300 rounded-[2px] px-3.5 py-3 text-xs sm:text-[13px] text-[#272727] placeholder-[#9CA3AF] focus:outline-none focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/35 transition resize-none"></textarea>
                    <p id="tolak-return-helper" class="mt-1.5 text-[11px] text-[#6B7280]">
                        Alasan penolakan wajib diisi.
                    </p>
                </div>

                <div class="mt-5 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button type="button" data-close-tolak
                        class="w-full min-h-[44px] sm:min-h-[42px] py-2.5 px-4 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-[#52525B] hover:border-[#272727] text-xs sm:text-[13px] font-bold rounded-[2px] transition">
                        Batal
                    </button>
                    <button type="submit"
                        class="w-full min-h-[44px] sm:min-h-[42px] py-2.5 px-4 bg-[#DC2626] hover:bg-[#B91C1C] active:scale-[0.99] text-white text-xs sm:text-[13px] font-bold rounded-[2px] transition">
                        Tolak Pengajuan
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Lightbox Preview Bukti Foto -->
    <dialog id="modal-lightbox-bukti"
        aria-label="Pratinjau foto bukti pengembalian"
        class="p-0 bg-transparent max-w-3xl w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-[#18181B] rounded-[4px] overflow-hidden shadow-2xl">
            <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-white/10">
                <p id="lightbox-caption" class="text-xs font-medium text-gray-200 truncate"></p>
                <button type="button" data-close-lightbox
                    aria-label="Tutup pratinjau foto"
                    class="w-8 h-8 flex items-center justify-center text-gray-300 hover:text-white hover:bg-white/10 rounded-[2px] transition shrink-0">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>
            <div class="p-3 sm:p-4 flex items-center justify-center bg-black/40">
                <img id="lightbox-img" src="" alt="" class="max-h-[72vh] max-w-full w-auto h-auto object-contain rounded-[2px]" />
            </div>
        </div>
    </dialog>

    <div id="detail-return-toast"
        role="status"
        aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-[#272727] text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const modalSetujui = document.getElementById('modal-setujui-return');
            const modalTolak = document.getElementById('modal-tolak-return');
            const modalLightbox = document.getElementById('modal-lightbox-bukti');
            const lightboxImg = document.getElementById('lightbox-img');
            const lightboxCaption = document.getElementById('lightbox-caption');

            const btnOpenSetujui = document.getElementById('btn-open-setujui');
            const btnOpenTolak = document.getElementById('btn-open-tolak');
            const btnChatPembeli = document.getElementById('btn-chat-pembeli');
            const formTolak = document.getElementById('form-tolak-return');
            const inputAlasanTolak = document.getElementById('input-alasan-tolak');
            const tolakHelper = document.getElementById('tolak-return-helper');
            const toastEl = document.getElementById('detail-return-toast');

            let toastTimer = null;

            function showToast(message) {
                if (!toastEl) return;
                toastEl.textContent = message;
                toastEl.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 3200);
            }

            function setTolakErrorState(hasError) {
                if (inputAlasanTolak) {
                    inputAlasanTolak.classList.toggle('border-[#DC2626]', hasError);
                    inputAlasanTolak.classList.toggle('border-gray-300', !hasError);
                    inputAlasanTolak.setAttribute('aria-invalid', hasError ? 'true' : 'false');
                }
                if (tolakHelper) {
                    tolakHelper.classList.toggle('text-[#DC2626]', hasError);
                    tolakHelper.classList.toggle('font-semibold', hasError);
                    tolakHelper.classList.toggle('text-[#6B7280]', !hasError);
                }
            }

            if (btnOpenSetujui && modalSetujui) {
                btnOpenSetujui.addEventListener('click', function() {
                    if (!modalSetujui.open) modalSetujui.showModal();
                });
            }

            if (btnOpenTolak && modalTolak) {
                btnOpenTolak.addEventListener('click', function() {
                    if (formTolak) formTolak.reset();
                    setTolakErrorState(false);
                    if (!modalTolak.open) modalTolak.showModal();
                });
            }

            if (inputAlasanTolak) {
                inputAlasanTolak.addEventListener('input', function() {
                    if (inputAlasanTolak.value.trim() !== '') {
                        setTolakErrorState(false);
                    }
                });
            }

            if (formTolak) {
                formTolak.addEventListener('submit', function(e) {
                    const alasan = inputAlasanTolak ? inputAlasanTolak.value.trim() : '';
                    if (alasan === '') {
                        e.preventDefault();
                        setTolakErrorState(true);
                        if (inputAlasanTolak) inputAlasanTolak.focus();
                    }
                });
            }

            if (btnChatPembeli) {
                btnChatPembeli.addEventListener('click', function() {
                    showToast('Fitur Chat Pembeli belum tersedia saat ini.');
                });
            }

            document.addEventListener('click', function(e) {
                const lbBtn = e.target.closest('[data-lightbox-src]');
                if (lbBtn && modalLightbox && lightboxImg) {
                    const src = lbBtn.getAttribute('data-lightbox-src') || '';
                    const alt = lbBtn.getAttribute('data-lightbox-alt') || 'Bukti pengembalian';
                    lightboxImg.src = src;
                    lightboxImg.alt = alt;
                    if (lightboxCaption) lightboxCaption.textContent = alt;
                    if (!modalLightbox.open) modalLightbox.showModal();
                    return;
                }

                if (e.target.closest('[data-close-setujui]') && modalSetujui && modalSetujui.open) {
                    modalSetujui.close();
                    return;
                }
                if (e.target.closest('[data-close-tolak]') && modalTolak && modalTolak.open) {
                    modalTolak.close();
                    return;
                }
                if (e.target.closest('[data-close-lightbox]') && modalLightbox && modalLightbox.open) {
                    modalLightbox.close();
                    return;
                }

                const demoBtn = e.target.closest('[data-demo-toast]');
                if (demoBtn) {
                    const msg = demoBtn.getAttribute('data-demo-toast');
                    if (msg) showToast(msg);
                }
            });

            [modalSetujui, modalTolak, modalLightbox].forEach(function(dlg) {
                if (!dlg) return;
                dlg.addEventListener('click', function(e) {
                    if (e.target === dlg) dlg.close();
                });
            });
        })();
    </script>
</body>

</html>