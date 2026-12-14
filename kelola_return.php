<?php
require_once "auth.php";
require_once "config/helpers.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=kelola_return.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
ensureAdminSchemaColumns($db);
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

// Guard BR-04: hanya seller terverifikasi yang dapat mengelola pengajuan return toko.
if ((int)$userRow['is_verified'] !== 1) {
    $_SESSION['verifikasi_flash'] = [
        'type'    => 'error',
        'message' => 'Selesaikan verifikasi akun terlebih dahulu untuk mengakses Kelola Return.',
    ];
    header("Location: verifikasi_akun.php");
    exit;
}

function ensureKelolaReturnSchema(PDO $db): void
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

function formatRupiahReturn(int $angka): string
{
    return 'Rp' . number_format($angka, 0, ',', '.');
}

function formatTanggalReturnRingkas(?string $datetime): string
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
    return date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('M', $ts)) . ' ' . date('Y', $ts);
}

function mapStatusDbToUi(string $dbStatus): string
{
    return $dbStatus === 'menunggu_tinjauan' ? 'menunggu_persetujuan' : $dbStatus;
}

ensureKelolaReturnSchema($db);

if (empty($_SESSION['csrf_kelola_return'])) {
    $_SESSION['csrf_kelola_return'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_kelola_return'];

$flash = null;
if (!empty($_SESSION['kelola_return_flash']) && is_array($_SESSION['kelola_return_flash'])) {
    $flash = $_SESSION['kelola_return_flash'];
    unset($_SESSION['kelola_return_flash']);
}

$validTabs  = ['semua', 'menunggu_persetujuan', 'disetujui', 'ditolak', 'selesai'];
$initialTab = in_array($_GET['tab'] ?? '', $validTabs, true) ? (string)$_GET['tab'] : 'semua';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');
    $returnId    = (int)($_POST['return_id'] ?? 0);
    $returnTab   = in_array($_POST['return_tab'] ?? '', $validTabs, true) ? (string)$_POST['return_tab'] : 'semua';
    $redirectUrl = $returnTab !== 'semua' ? 'kelola_return.php?tab=' . urlencode($returnTab) : 'kelola_return.php';

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['kelola_return_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    if ($returnId <= 0 || !in_array($action, ['setujui_return', 'tolak_return'], true)) {
        $_SESSION['kelola_return_flash'] = [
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
                   p.id_penjual, p.nama_produk, pb.nama AS nama_pembeli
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

            $stmtEscrowRefund = $db->prepare("
                UPDATE pesanan
                SET status_escrow = 'dikembalikan'
                WHERE id = ?
            ");
            $stmtEscrowRefund->execute([(int)$retRow['id_pesanan']]);

            $db->commit();
            $_SESSION['kelola_return_flash'] = [
                'type'    => 'success',
                'message' => 'Pengajuan return ' . $kodeReturn . ' dari ' . (string)$retRow['nama_pembeli'] . ' berhasil disetujui dan pengembalian selesai diproses.',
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
            $_SESSION['kelola_return_flash'] = [
                'type'    => 'success',
                'message' => 'Pengajuan return ' . $kodeReturn . ' dari ' . (string)$retRow['nama_pembeli'] . ' telah ditolak.',
            ];
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['kelola_return_flash'] = [
            'type'    => 'error',
            'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses pengajuan return. Silakan coba lagi.',
        ];
    }

    header("Location: " . $redirectUrl);
    exit;
}

$returnList = [];
try {
    $stmtList = $db->prepare("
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
            p.nama_produk,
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
        WHERE p.id_penjual = ?
        ORDER BY pg.created_at DESC, pg.id DESC
    ");
    $stmtList->execute([$userId]);
    $rawRows = $stmtList->fetchAll();

    $buktiCountByReturn = [];
    if (!empty($rawRows)) {
        $retIds = array_map(static fn($r) => (int)$r['id'], $rawRows);
        $placeholders = implode(',', array_fill(0, count($retIds), '?'));
        $stmtBukti = $db->prepare("
            SELECT id_pengembalian,
                   COUNT(*) AS total_bukti,
                   SUM(CASE WHEN tipe_mime LIKE 'image/%' THEN 1 ELSE 0 END) AS total_foto
            FROM pengembalian_bukti
            WHERE id_pengembalian IN ($placeholders)
            GROUP BY id_pengembalian
        ");
        $stmtBukti->execute($retIds);
        foreach ($stmtBukti->fetchAll() as $bRow) {
            $buktiCountByReturn[(int)$bRow['id_pengembalian']] = [
                'total' => (int)$bRow['total_bukti'],
                'foto'  => (int)$bRow['total_foto'],
            ];
        }
    }

    foreach ($rawRows as $row) {
        $rid          = (int)$row['id'];
        $statusUi     = mapStatusDbToUi((string)$row['status_db']);
        $buktiStat    = $buktiCountByReturn[$rid] ?? ['total' => 0, 'foto' => 0];
        $totalBukti   = $buktiStat['total'];
        $totalFoto    = $buktiStat['foto'];

        if ($statusUi === 'menunggu_persetujuan') {
            $metaIcon = 'ph ph-image';
            if ($totalBukti === 0) {
                $metaText = 'Belum ada bukti terlampir';
            } elseif ($totalFoto === $totalBukti) {
                $metaText = $totalFoto . ' foto bukti terlampir';
            } else {
                $metaText = $totalBukti . ' file bukti terlampir';
            }
        } elseif ($statusUi === 'disetujui') {
            $metaIcon = 'ph ph-truck';
            $metaText = 'Menunggu barang dikirim';
        } elseif ($statusUi === 'selesai') {
            $metaIcon = 'ph ph-wallet';
            $metaText = 'Dana telah dikembalikan';
        } else {
            $metaIcon = 'ph ph-x-circle';
            $metaText = 'Permintaan pengembalian ditolak';
        }

        $returnList[] = [
            'id'            => $rid,
            'kode'          => '#RET-' . str_pad((string)$rid, 3, '0', STR_PAD_LEFT),
            'nama_produk'   => (string)$row['nama_produk'],
            'nama_kategori' => (string)$row['nama_kategori'],
            'foto'          => !empty($row['foto_produk']) ? (string)$row['foto_produk'] : null,
            'pembeli_nama'  => (string)$row['pembeli_nama'],
            'tanggal'       => formatTanggalReturnRingkas((string)$row['created_at']),
            'nominal'       => (int)$row['estimasi_dana'],
            'alasan'        => (string)$row['alasan'],
            'meta_icon'     => $metaIcon,
            'meta_text'     => $metaText,
            'jumlah_bukti'  => $totalBukti,
            'status'        => $statusUi,
            'deskripsi'     => (string)$row['deskripsi'],
        ];
    }
} catch (PDOException $e) {
    $returnList = [];
    if ($flash === null) {
        $flash = [
            'type'    => 'error',
            'message' => 'Gagal memuat daftar pengajuan return. Silakan muat ulang halaman.',
        ];
    }
}

$currentUser       = getCurrentUser();
$navActivePage     = 'kelola_return';
$accountActiveMenu = 'toko_return';
$accountSidebarUser = [
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'is_verified' => 1,
];

$filterTabs = [
    ['key' => 'semua',                'label' => 'Semua'],
    ['key' => 'menunggu_persetujuan', 'label' => 'Menunggu Persetujuan'],
    ['key' => 'disetujui',            'label' => 'Disetujui'],
    ['key' => 'ditolak',              'label' => 'Ditolak'],
    ['key' => 'selesai',              'label' => 'Selesai'],
];

$statusMetaMap = [
    'menunggu_persetujuan' => [
        'label'     => 'Menunggu Persetujuan',
        'icon'      => 'ph-bold ph-clock',
        'textClass' => 'text-[#9A4D10]',
    ],
    'disetujui' => [
        'label'     => 'Disetujui',
        'icon'      => 'ph-bold ph-check',
        'textClass' => 'text-[#158055]',
    ],
    'ditolak' => [
        'label'     => 'Ditolak',
        'icon'      => 'ph-bold ph-x-circle',
        'textClass' => 'text-[#B91C1C]',
    ],
    'selesai' => [
        'label'     => 'Selesai',
        'icon'      => 'ph-bold ph-check',
        'textClass' => 'text-[#16A34A]',
    ],
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Kelola Return | Loot-E</title>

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
        #modal-tolak-return::backdrop {
            background: rgba(24, 24, 27, 0.48);
            backdrop-filter: blur(2px);
        }

        #modal-setujui-return[open],
        #modal-tolak-return[open] {
            animation: returnDialogIn 160ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes returnDialogIn {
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
            #modal-tolak-return[open] {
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

            <section class="flex-1 w-full min-w-0" aria-labelledby="heading-kelola-return">
                <header>
                    <h1 id="heading-kelola-return" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Kelola Return
                    </h1>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                        Kelola permintaan pengembalian barang dari pembeli.
                    </p>
                </header>

                <?php if ($flash !== null): ?>
                    <?php $isFlashError = ($flash['type'] ?? '') === 'error'; ?>
                    <div role="alert"
                        class="mt-4 px-4 py-3 rounded-[2px] border text-xs sm:text-[13px] font-medium flex items-center gap-2.5 <?= $isFlashError ? 'bg-red-50 border-red-200 text-red-700' : 'bg-emerald-50 border-emerald-200 text-emerald-800' ?>">
                        <i class="ph-bold <?= $isFlashError ? 'ph-warning-circle' : 'ph-check-circle' ?> text-base shrink-0" aria-hidden="true"></i>
                        <span><?= htmlspecialchars((string)($flash['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                <?php endif; ?>

                <div class="mt-5 flex flex-wrap items-center gap-2" role="tablist" aria-label="Filter status pengembalian">
                    <?php foreach ($filterTabs as $tab): ?>
                        <?php $isActiveTab = $tab['key'] === $initialTab; ?>
                        <button type="button"
                            role="tab"
                            data-return-tab="<?= htmlspecialchars($tab['key'], ENT_QUOTES, 'UTF-8') ?>"
                            aria-selected="<?= $isActiveTab ? 'true' : 'false' ?>"
                            class="return-tab px-4 py-1.5 text-xs sm:text-[13px] rounded-[2px] border transition cursor-pointer <?= $isActiveTab ? 'bg-brand-yellow text-[#272727] font-semibold border-brand-yellow' : 'bg-white text-[#272727] font-medium border-gray-200/90 hover:bg-gray-50' ?>">
                            <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <div class="mt-4 bg-[#EAEAEA] p-4 sm:p-5">
                    <?php if (!empty($returnList)): ?>
                        <div id="return-cards-list" class="space-y-4">
                            <?php foreach ($returnList as $item): ?>
                                <?php
                                $retId        = (int)$item['id'];
                                $kode         = (string)$item['kode'];
                                $namaProduk   = (string)$item['nama_produk'];
                                $namaKategori = (string)$item['nama_kategori'];
                                $catIcon      = kategoriIcon($namaKategori);
                                $pembeliNama  = (string)$item['pembeli_nama'];
                                $tanggal      = (string)$item['tanggal'];
                                $nominal      = (int)$item['nominal'];
                                $alasan       = (string)$item['alasan'];
                                $metaIcon     = (string)$item['meta_icon'];
                                $metaText     = (string)$item['meta_text'];
                                $jumlahBukti  = (int)$item['jumlah_bukti'];
                                $statusKey    = (string)$item['status'];
                                $statusMeta   = $statusMetaMap[$statusKey] ?? $statusMetaMap['menunggu_persetujuan'];
                                $deskripsi    = (string)$item['deskripsi'];
                                $hasFoto      = !empty($item['foto']) && is_string($item['foto']) && file_exists($item['foto']);
                                $isPending    = $statusKey === 'menunggu_persetujuan';
                                ?>
                                <article data-return-card
                                    data-return-id="<?= $retId ?>"
                                    data-kode="<?= htmlspecialchars($kode, ENT_QUOTES, 'UTF-8') ?>"
                                    data-status="<?= htmlspecialchars($statusKey, ENT_QUOTES, 'UTF-8') ?>"
                                    data-nama-produk="<?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>"
                                    data-kategori="<?= htmlspecialchars($namaKategori, ENT_QUOTES, 'UTF-8') ?>"
                                    data-cat-icon="<?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?>"
                                    data-foto="<?= $hasFoto ? htmlspecialchars((string)$item['foto'], ENT_QUOTES, 'UTF-8') : '' ?>"
                                    data-pembeli-nama="<?= htmlspecialchars($pembeliNama, ENT_QUOTES, 'UTF-8') ?>"
                                    data-tanggal="<?= htmlspecialchars($tanggal, ENT_QUOTES, 'UTF-8') ?>"
                                    data-nominal="<?= $nominal ?>"
                                    data-alasan="<?= htmlspecialchars($alasan, ENT_QUOTES, 'UTF-8') ?>"
                                    data-meta-text="<?= htmlspecialchars($metaText, ENT_QUOTES, 'UTF-8') ?>"
                                    data-jumlah-bukti="<?= $jumlahBukti ?>"
                                    data-deskripsi="<?= htmlspecialchars($deskripsi, ENT_QUOTES, 'UTF-8') ?>"
                                    class="bg-white p-4 sm:p-5 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">

                                    <div class="flex flex-col md:flex-row md:items-stretch justify-between gap-4">
                                        <div class="flex items-start gap-3.5 sm:gap-4 min-w-0 flex-1">
                                            <div class="w-[96px] h-[72px] sm:w-[112px] sm:h-[82px] rounded-[6px] bg-[#F4F4F4] border border-[#E5E7EB] shrink-0 flex flex-col items-center justify-center overflow-hidden p-2">
                                                <?php if ($hasFoto): ?>
                                                    <img src="<?= htmlspecialchars((string)$item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                        alt="<?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>"
                                                        width="112" height="82"
                                                        class="w-full h-full object-contain" />
                                                <?php else: ?>
                                                    <i class="ph <?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?> text-[26px] text-[#52525B]" aria-hidden="true"></i>
                                                    <span class="text-[10px] font-semibold text-[#52525B] uppercase tracking-wider mt-1 truncate max-w-full">
                                                        <?= htmlspecialchars($namaKategori, ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>

                                            <div class="min-w-0 flex-1 py-0.5">
                                                <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug line-clamp-2">
                                                    <?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>
                                                </h2>

                                                <div class="mt-1.5 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-[11.5px] sm:text-xs text-[#52525B]">
                                                    <span class="inline-flex items-center gap-1.5">
                                                        <i class="ph-fill ph-user text-[12px] text-[#3F3F46] shrink-0" aria-hidden="true"></i>
                                                        <span>Pembeli: <?= htmlspecialchars($pembeliNama, ENT_QUOTES, 'UTF-8') ?></span>
                                                    </span>
                                                    <span aria-hidden="true" class="text-[#71717A]">&bull;</span>
                                                    <span><?= htmlspecialchars($kode, ENT_QUOTES, 'UTF-8') ?></span>
                                                </div>

                                                <p class="mt-1 flex items-center gap-1.5 text-[11.5px] sm:text-xs text-[#6B7280]">
                                                    <i class="ph ph-calendar-blank text-[13px] text-[#52525B] shrink-0" aria-hidden="true"></i>
                                                    <span>Diajukan: <?= htmlspecialchars($tanggal, ENT_QUOTES, 'UTF-8') ?></span>
                                                </p>
                                            </div>
                                        </div>

                                        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3 sm:gap-4 pt-3 md:pt-0 border-t md:border-t-0 md:border-l border-gray-200 md:pl-5 md:w-[310px] lg:w-[325px] xl:w-[356px] shrink-0">
                                            <div class="min-w-0 flex-1">
                                                <p class="text-[11px] text-[#6B7280] font-medium leading-tight">
                                                    Nominal Pengembalian
                                                </p>
                                                <p class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-0.5">
                                                    <?= htmlspecialchars(formatRupiahReturn($nominal), ENT_QUOTES, 'UTF-8') ?>
                                                </p>

                                                <p class="text-[11px] text-[#6B7280] font-medium leading-tight mt-2.5">
                                                    Alasan Pengembalian
                                                </p>
                                                <p class="text-xs font-semibold text-[#272727] mt-0.5 leading-snug">
                                                    <?= htmlspecialchars($alasan, ENT_QUOTES, 'UTF-8') ?>
                                                </p>

                                                <p data-meta-row class="mt-1.5 flex items-center gap-1.5 text-[11px] text-[#6B7280]">
                                                    <i data-meta-icon class="<?= htmlspecialchars($metaIcon, ENT_QUOTES, 'UTF-8') ?> text-[13px] text-[#52525B] shrink-0" aria-hidden="true"></i>
                                                    <span data-meta-text><?= htmlspecialchars($metaText, ENT_QUOTES, 'UTF-8') ?></span>
                                                </p>
                                            </div>

                                            <div data-status-badge class="inline-flex items-center gap-1 text-[11.5px] sm:text-xs font-bold whitespace-nowrap shrink-0 <?= htmlspecialchars($statusMeta['textClass'], ENT_QUOTES, 'UTF-8') ?>">
                                                <i data-status-icon class="<?= htmlspecialchars($statusMeta['icon'], ENT_QUOTES, 'UTF-8') ?> text-[13px] shrink-0" aria-hidden="true"></i>
                                                <span data-status-text><?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        </div>
                                    </div>

                                    <div data-action-bar class="mt-4 <?= $isPending ? 'grid grid-cols-1 sm:grid-cols-3 gap-2.5' : '' ?>">
                                        <?php if ($isPending): ?>
                                            <button type="button"
                                                data-action="setujui"
                                                class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-3 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                                <i class="ph-bold ph-check text-xs shrink-0" aria-hidden="true"></i>
                                                <span>Setujui</span>
                                            </button>

                                            <button type="button"
                                                data-action="tolak"
                                                class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-3 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-[#52525B] hover:border-[#272727] text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                                <i class="ph-bold ph-x text-xs shrink-0" aria-hidden="true"></i>
                                                <span>Tolak</span>
                                            </button>

                                            <a href="detail_return.php?id=<?= $retId ?>"
                                                class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-3 bg-[#333333] hover:bg-[#1F1F1F] active:scale-[0.99] text-white text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                                <i class="ph ph-eye text-sm shrink-0" aria-hidden="true"></i>
                                                <span>Lihat Detail</span>
                                            </a>
                                        <?php else: ?>
                                            <a href="detail_return.php?id=<?= $retId ?>"
                                                class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-3 bg-[#333333] hover:bg-[#1F1F1F] active:scale-[0.99] text-white text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                                <i class="ph ph-eye text-sm shrink-0" aria-hidden="true"></i>
                                                <span>Lihat Detail</span>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <div id="return-empty-state" class="hidden bg-white px-6 py-12 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-12 h-12 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-package text-2xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3 text-sm font-bold text-[#272727]">
                                Belum ada permintaan return pada status ini
                            </h2>
                            <p class="mt-1 text-xs text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Permintaan pengembalian barang dari pembeli dengan status yang dipilih akan tampil di sini.
                            </p>
                            <button type="button" id="return-reset-filter"
                                class="mt-4 min-h-[40px] inline-flex items-center justify-center bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition">
                                Tampilkan Semua Return
                            </button>
                        </div>
                    <?php else: ?>
                        <div class="bg-white px-6 py-14 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-14 h-14 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-package text-3xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3.5 text-sm sm:text-base font-bold text-[#272727]">
                                Belum ada permintaan return dari pembeli
                            </h2>
                            <p class="mt-1 text-xs sm:text-[13px] text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Permintaan pengembalian barang yang diajukan pembeli untuk pesanan di tokomu akan muncul di sini.
                            </p>
                            <a href="dashboard_seller.php"
                                class="mt-5 inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-5 py-2.5 rounded-[2px] transition">
                                <i class="ph ph-storefront text-sm" aria-hidden="true"></i>
                                <span>Kembali ke Dashboard Toko</span>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($returnList)): ?>
                    <nav id="return-pagination" aria-label="Navigasi halaman kelola return"
                        class="flex items-center justify-center gap-1.5 sm:gap-3 mt-8 mb-4 select-none">
                    </nav>
                <?php endif; ?>
            </section>

        </div>
    </main>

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
                <div id="setujui-thumb-wrap"
                    class="w-[96px] h-[70px] sm:w-[108px] sm:h-[78px] rounded-[6px] bg-[#F4F4F4] border border-[#E5E7EB] shrink-0 flex flex-col items-center justify-center overflow-hidden p-2">
                </div>
                <div class="min-w-0 flex-1">
                    <p id="setujui-produk-nama" class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug line-clamp-2"></p>
                    <p id="setujui-kode-pembeli" class="text-xs text-[#6B7280] mt-1 truncate"></p>
                    <p id="setujui-nominal" class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-1.5"></p>
                </div>
            </div>

            <div class="mt-3.5">
                <a id="setujui-detail-link" href="detail_return.php?id=1"
                    class="inline-block text-xs font-semibold text-[#272727] underline underline-offset-2 hover:text-black transition">
                    Lihat Detail Pengajuan
                </a>
            </div>

            <div class="mt-3.5 bg-[#FEF8E2] px-4 py-3.5 rounded-[2px] flex items-start gap-2.5">
                <i class="ph ph-info text-[18px] text-[#373737] shrink-0 mt-0.5" aria-hidden="true"></i>
                <p class="text-xs text-[#373737] leading-relaxed">
                    Pembeli dapat mengirimkan kembali barang setelah pengajuan disetujui. Dana belum dikembalikan pada tahap ini.
                </p>
            </div>

            <form id="form-setujui-return" method="POST" action="kelola_return.php" class="mt-6">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="setujui_return" />
                <input type="hidden" name="return_id" id="input-return-id-setujui" value="" />
                <input type="hidden" name="return_tab" value="<?= htmlspecialchars($initialTab, ENT_QUOTES, 'UTF-8') ?>" class="return-tab-input" />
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
                <div id="tolak-thumb-wrap"
                    class="w-[96px] h-[70px] sm:w-[108px] sm:h-[78px] rounded-[6px] bg-[#F4F4F4] border border-[#E5E7EB] shrink-0 flex flex-col items-center justify-center overflow-hidden p-2">
                </div>
                <div class="min-w-0 flex-1">
                    <p id="tolak-produk-nama" class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug line-clamp-2"></p>
                    <p id="tolak-kode-pembeli" class="text-xs text-[#6B7280] mt-1 truncate"></p>
                    <p id="tolak-nominal" class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-1.5"></p>
                </div>
            </div>

            <div class="mt-3.5">
                <a id="tolak-detail-link" href="detail_return.php?id=1"
                    class="inline-block text-xs font-semibold text-[#272727] underline underline-offset-2 hover:text-black transition">
                    Lihat Detail Pengajuan
                </a>
            </div>

            <form id="form-tolak-return" method="POST" action="kelola_return.php" class="mt-4" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="tolak_return" />
                <input type="hidden" name="return_id" id="input-return-id-tolak" value="" />
                <input type="hidden" name="return_tab" value="<?= htmlspecialchars($initialTab, ENT_QUOTES, 'UTF-8') ?>" class="return-tab-input" />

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

    <div id="return-toast"
        role="status"
        aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-[#272727] text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const PER_PAGE = 4;
            const cards = Array.from(document.querySelectorAll('[data-return-card]'));
            const tabs = Array.from(document.querySelectorAll('.return-tab'));
            const returnTabInputs = Array.from(document.querySelectorAll('.return-tab-input'));
            const emptyState = document.getElementById('return-empty-state');
            const resetFilterBtn = document.getElementById('return-reset-filter');
            const paginationNav = document.getElementById('return-pagination');
            const toastEl = document.getElementById('return-toast');

            const modalSetujui = document.getElementById('modal-setujui-return');
            const setujuiThumbWrap = document.getElementById('setujui-thumb-wrap');
            const setujuiProdukNama = document.getElementById('setujui-produk-nama');
            const setujuiKodePembeli = document.getElementById('setujui-kode-pembeli');
            const setujuiNominal = document.getElementById('setujui-nominal');
            const setujuiDetailLink = document.getElementById('setujui-detail-link');
            const inputReturnIdSetujui = document.getElementById('input-return-id-setujui');

            const modalTolak = document.getElementById('modal-tolak-return');
            const tolakThumbWrap = document.getElementById('tolak-thumb-wrap');
            const tolakProdukNama = document.getElementById('tolak-produk-nama');
            const tolakKodePembeli = document.getElementById('tolak-kode-pembeli');
            const tolakNominal = document.getElementById('tolak-nominal');
            const tolakDetailLink = document.getElementById('tolak-detail-link');
            const inputReturnIdTolak = document.getElementById('input-return-id-tolak');
            const formTolak = document.getElementById('form-tolak-return');
            const inputAlasanTolak = document.getElementById('input-alasan-tolak');
            const tolakHelper = document.getElementById('tolak-return-helper');

            let activeTab = <?= json_encode($initialTab, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let currentPage = 1;
            let toastTimer = null;

            function formatRupiahJS(angka) {
                return 'Rp' + Math.max(0, parseInt(angka || 0, 10)).toLocaleString('id-ID');
            }

            function showToast(message) {
                if (!toastEl) return;
                toastEl.textContent = message;
                toastEl.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 3200);
            }

            function renderModalThumb(container, card) {
                if (!container || !card) return;
                container.innerHTML = '';
                const foto = card.getAttribute('data-foto') || '';
                const namaProduk = card.getAttribute('data-nama-produk') || '';
                const kategori = card.getAttribute('data-kategori') || '';
                const catIcon = card.getAttribute('data-cat-icon') || 'ph-tag';

                if (foto) {
                    const img = document.createElement('img');
                    img.src = foto;
                    img.alt = namaProduk;
                    img.width = 108;
                    img.height = 78;
                    img.className = 'w-full h-full object-contain';
                    container.appendChild(img);
                } else {
                    const icon = document.createElement('i');
                    icon.className = 'ph ' + catIcon + ' text-[24px] text-[#52525B]';
                    icon.setAttribute('aria-hidden', 'true');
                    const label = document.createElement('span');
                    label.className = 'text-[10px] font-semibold text-[#52525B] uppercase tracking-wider mt-1 truncate max-w-full';
                    label.textContent = kategori;
                    container.appendChild(icon);
                    container.appendChild(label);
                }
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
                    const isSelected = tab.getAttribute('data-return-tab') === tabKey;
                    tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                    tab.classList.toggle('bg-brand-yellow', isSelected);
                    tab.classList.toggle('border-brand-yellow', isSelected);
                    tab.classList.toggle('font-semibold', isSelected);
                    tab.classList.toggle('bg-white', !isSelected);
                    tab.classList.toggle('border-gray-200/90', !isSelected);
                    tab.classList.toggle('font-medium', !isSelected);
                    tab.classList.toggle('hover:bg-gray-50', !isSelected);
                });
                returnTabInputs.forEach(function(inp) {
                    inp.value = tabKey;
                });
                renderList();
            }

            function openSetujuiModal(card) {
                if (!modalSetujui || !card) return;
                const rawId = card.getAttribute('data-return-id') || '';
                const kode = card.getAttribute('data-kode') || '';
                const namaProduk = card.getAttribute('data-nama-produk') || '';
                const pembeli = card.getAttribute('data-pembeli-nama') || '';
                const nominal = card.getAttribute('data-nominal') || '0';

                renderModalThumb(setujuiThumbWrap, card);
                if (setujuiProdukNama) setujuiProdukNama.textContent = namaProduk;
                if (setujuiKodePembeli) setujuiKodePembeli.textContent = kode + ' • ' + pembeli;
                if (setujuiNominal) setujuiNominal.textContent = formatRupiahJS(nominal);
                if (setujuiDetailLink) setujuiDetailLink.href = 'detail_return.php?id=' + encodeURIComponent(rawId);
                if (inputReturnIdSetujui) inputReturnIdSetujui.value = rawId;
                if (!modalSetujui.open) modalSetujui.showModal();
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

            function openTolakModal(card) {
                if (!modalTolak || !card) return;
                const rawId = card.getAttribute('data-return-id') || '';
                const kode = card.getAttribute('data-kode') || '';
                const namaProduk = card.getAttribute('data-nama-produk') || '';
                const pembeli = card.getAttribute('data-pembeli-nama') || '';
                const nominal = card.getAttribute('data-nominal') || '0';

                renderModalThumb(tolakThumbWrap, card);
                if (tolakProdukNama) tolakProdukNama.textContent = namaProduk;
                if (tolakKodePembeli) tolakKodePembeli.textContent = kode + ' • ' + pembeli;
                if (tolakNominal) tolakNominal.textContent = formatRupiahJS(nominal);
                if (tolakDetailLink) tolakDetailLink.href = 'detail_return.php?id=' + encodeURIComponent(rawId);
                if (formTolak) formTolak.reset();
                if (inputReturnIdTolak) inputReturnIdTolak.value = rawId;
                returnTabInputs.forEach(function(inp) {
                    inp.value = activeTab;
                });
                setTolakErrorState(false);
                if (!modalTolak.open) modalTolak.showModal();
            }

            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    const key = tab.getAttribute('data-return-tab') || 'semua';
                    setActiveTab(key);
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
                const actionBtn = e.target.closest('[data-return-card] button[data-action]');
                if (actionBtn) {
                    const card = actionBtn.closest('[data-return-card]');
                    const action = actionBtn.getAttribute('data-action');
                    if (!card) return;

                    if (action === 'tolak') {
                        openTolakModal(card);
                    } else if (action === 'setujui') {
                        openSetujuiModal(card);
                    }
                    return;
                }

                if (e.target.closest('[data-close-setujui]') && modalSetujui && modalSetujui.open) {
                    modalSetujui.close();
                    return;
                }

                if (e.target.closest('[data-close-tolak]') && modalTolak && modalTolak.open) {
                    modalTolak.close();
                }
            });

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

            if (modalSetujui) {
                modalSetujui.addEventListener('click', function(e) {
                    if (e.target === modalSetujui) modalSetujui.close();
                });
            }

            if (modalTolak) {
                modalTolak.addEventListener('click', function(e) {
                    if (e.target === modalTolak) modalTolak.close();
                });
            }

            document.addEventListener('click', function(e) {
                const demoBtn = e.target.closest('[data-demo-toast]');
                if (!demoBtn) return;
                const msg = demoBtn.getAttribute('data-demo-toast');
                if (msg) showToast(msg);
            });

            renderList();
        })();
    </script>
</body>

</html>