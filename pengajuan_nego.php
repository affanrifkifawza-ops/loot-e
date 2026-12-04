<?php
// pengajuan_nego.php - Manajemen Pengajuan Nego Pembeli untuk Seller (Terintegrasi Database MySQL PDO)
require_once "auth.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=pengajuan_nego.php");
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

// Sinkronkan session dengan data terbaru dari database (BR-04)
$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

// Guard BR-04: hanya seller terverifikasi yang dapat mengelola pengajuan nego toko
if ((int)$userRow['is_verified'] !== 1) {
    $_SESSION['verifikasi_flash'] = [
        'type'    => 'error',
        'message' => 'Selesaikan verifikasi akun terlebih dahulu untuk mengakses Pengajuan Nego Toko.',
    ];
    header("Location: verifikasi_akun.php");
    exit;
}

if (empty($_SESSION['csrf_pengajuan_nego'])) {
    $_SESSION['csrf_pengajuan_nego'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_pengajuan_nego'];

$flash = null;
if (!empty($_SESSION['pengajuan_nego_flash']) && is_array($_SESSION['pengajuan_nego_flash'])) {
    $flash = $_SESSION['pengajuan_nego_flash'];
    unset($_SESSION['pengajuan_nego_flash']);
}

$validTabs = ['semua', 'tersedia', 'draft', 'habis', 'nonaktif'];
$initialTab = in_array($_GET['tab'] ?? '', $validTabs, true) ? (string)$_GET['tab'] : 'semua';

function formatTanggalPengajuanNego(?string $datetime): string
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
    return date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('M', $ts)) . ' ' . date('Y, H:i', $ts) . ' WIB';
}

function ekstrakGaransiProduk(?string $rawDeskripsi, string $kondisi): string
{
    $parsed = parseDeskripsiProduk($rawDeskripsi);
    if (!empty($parsed['spesifikasi']) && is_array($parsed['spesifikasi'])) {
        foreach ($parsed['spesifikasi'] as $spec) {
            $label = strtolower(trim((string)($spec['label'] ?? '')));
            $nilai = trim((string)($spec['nilai'] ?? ''));
            if ($nilai !== '' && str_contains($label, 'garansi')) {
                return mb_strlen($nilai) > 32 ? mb_substr($nilai, 0, 29) . '...' : $nilai;
            }
        }
    }

    return stripos($kondisi, 'Baru') !== false ? 'Garansi Resmi 1 Tahun' : 'Garansi Toko 7 Hari';
}

// Proses aksi POST: Terima Penawaran atau Kirim Tawar Balik
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');
    $negoId      = (int)($_POST['nego_id'] ?? 0);
    $returnTab   = in_array($_POST['return_tab'] ?? '', $validTabs, true) ? (string)$_POST['return_tab'] : 'semua';
    $redirectUrl = $returnTab !== 'semua' ? 'pengajuan_nego.php?tab=' . urlencode($returnTab) : 'pengajuan_nego.php';

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['pengajuan_nego_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    if ($negoId <= 0 || !in_array($action, ['terima_nego', 'tawar_balik'], true)) {
        $_SESSION['pengajuan_nego_flash'] = [
            'type'    => 'error',
            'message' => 'Permintaan aksi negosiasi tidak valid.',
        ];
        header("Location: " . $redirectUrl);
        exit;
    }

    try {
        $db->beginTransaction();

        // Kunci baris negosiasi & produk milik seller (ownership guard + cegah race condition)
        $stmtLock = $db->prepare("
            SELECT n.id, n.id_pembeli, n.id_produk, n.kuantitas, n.harga_deal, n.status,
                   p.id_penjual, p.nama_produk, p.harga AS harga_produk, p.stok, p.status_produk, p.bisa_nego,
                   pb.nama AS nama_pembeli
            FROM negosiasi n
            INNER JOIN produk p ON p.id = n.id_produk
            INNER JOIN pengguna pb ON pb.id = n.id_pembeli
            WHERE n.id = ?
            FOR UPDATE
        ");
        $stmtLock->execute([$negoId]);
        $negoRow = $stmtLock->fetch();

        if (!$negoRow || (int)$negoRow['id_penjual'] !== $userId) {
            throw new RuntimeException('Pengajuan negosiasi tidak ditemukan atau bukan milik tokomu.');
        }

        // BR-01: larangan transaksi dengan produk sendiri
        if ((int)$negoRow['id_pembeli'] === $userId) {
            throw new RuntimeException('Tidak dapat memproses penawaran pada produk milik sendiri (BR-01).');
        }

        if (!in_array((string)$negoRow['status'], ['pending', 'counter_offer'], true)) {
            throw new RuntimeException('Pengajuan negosiasi ini sudah diproses atau tidak lagi aktif.');
        }

        $qtyNego    = max(1, (int)$negoRow['kuantitas']);
        $stokProduk = (int)$negoRow['stok'];
        $hargaAsli  = (int)$negoRow['harga_produk'];
        $namaProduk = (string)$negoRow['nama_produk'];
        $pembeliNm  = (string)$negoRow['nama_pembeli'];

        if ((string)$negoRow['status_produk'] !== 'tersedia' || $stokProduk < $qtyNego) {
            throw new RuntimeException('Stok produk tidak mencukupi atau produk sedang tidak tayang.');
        }

        // Ambil penawaran terakhir dari pembeli
        $stmtLastBuyer = $db->prepare("
            SELECT harga
            FROM riwayat_negosiasi
            WHERE id_negosiasi = ? AND pengirim_tawaran = 'pembeli'
            ORDER BY waktu DESC, id DESC
            LIMIT 1
        ");
        $stmtLastBuyer->execute([$negoId]);
        $buyerOfferCol = $stmtLastBuyer->fetchColumn();

        if ($buyerOfferCol === false) {
            $stmtAnyOffer = $db->prepare("
                SELECT harga
                FROM riwayat_negosiasi
                WHERE id_negosiasi = ?
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtAnyOffer->execute([$negoId]);
            $buyerOfferCol = $stmtAnyOffer->fetchColumn();
        }

        $buyerOffer = $buyerOfferCol !== false ? (int)$buyerOfferCol : 0;
        if ($buyerOffer <= 0) {
            throw new RuntimeException('Data nominal penawaran pembeli tidak ditemukan.');
        }

        if ($action === 'terima_nego') {
            $stmtAccept = $db->prepare("
                UPDATE negosiasi
                SET status = 'diterima', harga_deal = ?
                WHERE id = ?
            ");
            $stmtAccept->execute([$buyerOffer, $negoId]);

            $db->commit();
            $_SESSION['pengajuan_nego_flash'] = [
                'type'    => 'success',
                'message' => 'Penawaran ' . formatRupiah($buyerOffer) . ' dari ' . $pembeliNm . ' untuk "' . $namaProduk . '" berhasil disetujui.',
            ];
        } elseif ($action === 'tawar_balik') {
            $nominalRaw = preg_replace('/[^0-9]/', '', (string)($_POST['nominal_tawar_balik'] ?? ''));
            $nominal    = $nominalRaw !== '' ? (int)$nominalRaw : 0;

            $stmtLastSeller = $db->prepare("
                SELECT harga
                FROM riwayat_negosiasi
                WHERE id_negosiasi = ? AND pengirim_tawaran = 'penjual'
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtLastSeller->execute([$negoId]);
            $lastSellerOffer = (int)($stmtLastSeller->fetchColumn() ?: 0);

            $sellerRules = hitungAturanCounterNego($hargaAsli, $buyerOffer, $lastSellerOffer, 'penjual');
            $counterStep = (int)$sellerRules['step'];
            $minCounter  = (int)$sellerRules['min_allowed'];
            $maxCounter  = (int)$sellerRules['max_allowed'];

            if (!$sellerRules['can_counter']) {
                throw new RuntimeException(
                    'Selisih tawaran sudah sangat dekat. Silakan langsung setujui penawaran pembeli.'
                );
            }
            if ($nominal <= 0 || $nominal % $counterStep !== 0) {
                throw new RuntimeException(
                    'Nominal tawar balik harus kelipatan ' . formatRupiah($counterStep) . ' (tidak diperbolehkan angka perak).'
                );
            }
            if ($nominal < $minCounter || $nominal > $maxCounter || $nominal > 2000000000) {
                throw new RuntimeException(
                    'Nominal tawar balik harus antara ' . formatRupiah($minCounter) . ' hingga maksimal ' . formatRupiah($maxCounter) . '.'
                );
            }

            // Reset timer 30 menit saat counter_offer sesuai kontrak tabel negosiasi
            $stmtCounter = $db->prepare("
                UPDATE negosiasi
                SET status = 'counter_offer',
                    batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                WHERE id = ?
            ");
            $stmtCounter->execute([$negoId]);

            $stmtInsRiwayat = $db->prepare("
                INSERT INTO riwayat_negosiasi (id_negosiasi, pengirim_tawaran, harga)
                VALUES (?, 'penjual', ?)
            ");
            $stmtInsRiwayat->execute([$negoId, $nominal]);

            $db->commit();
            $_SESSION['pengajuan_nego_flash'] = [
                'type'    => 'success',
                'message' => 'Tawar balik ' . formatRupiah($nominal) . ' berhasil dikirim kepada ' . $pembeliNm . '.',
            ];
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['pengajuan_nego_flash'] = [
            'type'    => 'error',
            'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses pengajuan negosiasi. Silakan coba lagi.',
        ];
    }

    header("Location: " . $redirectUrl);
    exit;
}

// Ambil seluruh pengajuan negosiasi pada produk milik seller yang sedang login
$pengajuanNegoList = [];
try {
    $stmtList = $db->prepare("
        SELECT
            n.id,
            n.id_pembeli,
            n.id_produk,
            n.kuantitas,
            n.harga_deal,
            n.status AS status_nego,
            n.batas_waktu,
            n.created_at,
            n.updated_at,
            p.nama_produk,
            COALESCE(
                NULLIF(TRIM(p.foto), ''),
                (SELECT pf.path_foto FROM produk_foto pf WHERE pf.id_produk = p.id ORDER BY pf.urutan ASC, pf.id ASC LIMIT 1)
            ) AS foto_produk,
            p.harga AS harga_asli,
            p.stok,
            p.kondisi,
            p.deskripsi,
            p.status_produk,
            k.nama_kategori,
            pb.nama AS pembeli_nama,
            pb.alamat AS pembeli_alamat,
            pb.is_verified AS pembeli_verified,
            EXISTS (
                SELECT 1
                FROM pesanan ps
                INNER JOIN detail_pesanan dp ON dp.id_pesanan = ps.id
                WHERE ps.id_pembeli = n.id_pembeli
                  AND dp.id_produk = n.id_produk
                  AND ps.tipe_transaksi = 'hasil_nego'
                  AND ps.status_pesanan <> 'dibatalkan'
                  AND ps.created_at >= n.created_at
            ) AS sudah_checkout
        FROM negosiasi n
        INNER JOIN produk p ON p.id = n.id_produk
        INNER JOIN kategori k ON k.id = p.id_kategori
        INNER JOIN pengguna pb ON pb.id = n.id_pembeli
        WHERE p.id_penjual = ?
        ORDER BY n.updated_at DESC, n.id DESC
    ");
    $stmtList->execute([$userId]);
    $rawNegoRows = $stmtList->fetchAll();

    if (!empty($rawNegoRows)) {
        $negoIds = array_map(static fn($r) => (int)$r['id'], $rawNegoRows);
        $placeholders = implode(',', array_fill(0, count($negoIds), '?'));

        $stmtHistory = $db->prepare("
            SELECT id_negosiasi, pengirim_tawaran, harga, waktu
            FROM riwayat_negosiasi
            WHERE id_negosiasi IN ($placeholders)
            ORDER BY waktu DESC, id DESC
        ");
        $stmtHistory->execute($negoIds);

        $historyByNego = [];
        foreach ($stmtHistory->fetchAll() as $hRow) {
            $nid = (int)$hRow['id_negosiasi'];
            $historyByNego[$nid][] = [
                'pengirim' => (string)$hRow['pengirim_tawaran'],
                'harga'    => (int)$hRow['harga'],
                'waktu'    => formatTanggalPengajuanNego((string)$hRow['waktu']),
            ];
        }

        foreach ($rawNegoRows as $row) {
            $nid            = (int)$row['id'];
            $riwayat        = $historyByNego[$nid] ?? [];
            $hargaAsli      = (int)$row['harga_asli'];
            $statusNego     = (string)$row['status_nego'];
            $statusProdukDb = (string)$row['status_produk'];
            $stokProduk     = (int)$row['stok'];
            $qtyNego        = max(1, (int)$row['kuantitas']);

            $lastBuyerOffer  = null;
            $lastSellerOffer = null;
            $buyerOfferCount = 0;

            foreach ($riwayat as $rw) {
                if ($rw['pengirim'] === 'pembeli') {
                    $buyerOfferCount++;
                    if ($lastBuyerOffer === null) {
                        $lastBuyerOffer = $rw['harga'];
                    }
                } elseif ($rw['pengirim'] === 'penjual' && $lastSellerOffer === null) {
                    $lastSellerOffer = $rw['harga'];
                }
            }

            if ($lastBuyerOffer === null) {
                $lastBuyerOffer = !empty($row['harga_deal']) ? (int)$row['harga_deal'] : $hargaAsli;
            }

            $penawaranTampil = ($statusNego === 'diterima' && !empty($row['harga_deal']))
                ? (int)$row['harga_deal']
                : $lastBuyerOffer;

            // Kelompok tab mengikuti status produk aktual (selaras dengan katalog.php & ADR-0002)
            if ($statusProdukDb === 'tersedia' && $stokProduk <= 0) {
                $tabGroup = 'habis';
            } else {
                $tabGroup = $statusProdukDb;
            }

            // Kutipan ringkas kontekstual berdasarkan status & riwayat (tanpa ubah skema riwayat_negosiasi)
            if ($statusNego === 'pending') {
                if ($buyerOfferCount > 1 || $lastSellerOffer !== null) {
                    $pesanKontekstual = 'Baik, kalau di ' . formatRupiah($lastBuyerOffer) . ' bisa ya mas? Saya tunggu konfirmasinya.';
                } else {
                    $pesanKontekstual = 'Halo mas, apa masih bisa di harga ' . formatRupiah($lastBuyerOffer) . '? Kalau bisa, saya siap checkout hari ini.';
                }
            } elseif ($statusNego === 'counter_offer') {
                $nominalCounter = $lastSellerOffer ?? $lastBuyerOffer;
                $pesanKontekstual = 'Menunggu konfirmasi pembeli atas penawaran balik tokomu sebesar ' . formatRupiah($nominalCounter) . '.';
            } elseif ($statusNego === 'diterima') {
                if (!empty($row['sudah_checkout'])) {
                    $pesanKontekstual = 'Pembeli telah melanjutkan pembayaran pesanan dengan harga kesepakatan ' . formatRupiah($penawaranTampil) . '.';
                } else {
                    $pesanKontekstual = 'Oke, terima kasih mas. Saya lanjut pembayaran sekarang ya.';
                }
            } elseif ($statusNego === 'ditolak') {
                $pesanKontekstual = 'Penawaran sebesar ' . formatRupiah($lastBuyerOffer) . ' tidak mencapai kesepakatan.';
            } elseif ($statusNego === 'expired') {
                $pesanKontekstual = 'Batas waktu respons negosiasi untuk penawaran ' . formatRupiah($lastBuyerOffer) . ' telah berakhir.';
            } else {
                $pesanKontekstual = 'Sesi negosiasi ditutup otomatis karena stok tidak mencukupi atau status produk berubah.';
            }

            $kotaPembeli = formatAlamatRingkas($row['pembeli_alamat'] ?? '', true);
            if ($kotaPembeli === '') {
                $kotaPembeli = 'Indonesia';
            }

            $kondisi = (string)$row['kondisi'];
            $canAct  = in_array($statusNego, ['pending', 'counter_offer'], true)
                && $statusProdukDb === 'tersedia'
                && $stokProduk >= $qtyNego;

            $pengajuanNegoList[] = [
                'id'                => $nid,
                'produk_id'         => (int)$row['id_produk'],
                'kuantitas'         => $qtyNego,
                'nama_produk'       => (string)$row['nama_produk'],
                'nama_kategori'     => (string)$row['nama_kategori'],
                'foto'              => !empty($row['foto_produk']) ? (string)$row['foto_produk'] : null,
                'kondisi'           => $kondisi,
                'garansi'           => ekstrakGaransiProduk($row['deskripsi'] ?? null, $kondisi),
                'pembeli_nama'      => (string)$row['pembeli_nama'],
                'pembeli_tipe'      => (int)($row['pembeli_verified'] ?? 0) === 1 ? 'store' : 'user',
                'pembeli_kota'      => $kotaPembeli,
                'waktu_ajukan'      => formatTanggalPengajuanNego((string)$row['created_at']),
                'harga_asli'        => $hargaAsli,
                'penawaran_pembeli' => $lastBuyerOffer,
                'penawaran_tampil'  => $penawaranTampil,
                'tawaran_balik'     => $lastSellerOffer,
                'status_nego'       => $statusNego,
                'status_produk_tab' => $tabGroup,
                'pesan_pembeli'     => $pesanKontekstual,
                'can_act'           => $canAct,
                'riwayat'           => $riwayat,
            ];
        }
    }
} catch (PDOException $e) {
    $pengajuanNegoList = [];
    if ($flash === null) {
        $flash = [
            'type'    => 'error',
            'message' => 'Gagal memuat daftar pengajuan nego. Silakan muat ulang halaman.',
        ];
    }
}

$currentUser = getCurrentUser();
$navActivePage = 'pengajuan_nego';

$accountActiveMenu = 'toko_nego';
$accountSidebarUser = [
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'is_verified' => 1,
];

$filterTabs = [
    ['key' => 'semua',    'label' => 'Semua'],
    ['key' => 'tersedia', 'label' => 'Sedang Tayang'],
    ['key' => 'draft',    'label' => 'Draft'],
    ['key' => 'habis',    'label' => 'Terjual'],
    ['key' => 'nonaktif', 'label' => 'Nonaktif'],
];

$statusMetaMap = [
    'pending' => [
        'label'     => 'Menunggu Respon',
        'icon'      => 'ph-bold ph-clock',
        'textClass' => 'text-[#8C3D19]',
    ],
    'counter_offer' => [
        'label'     => 'Penawaran Balik',
        'icon'      => 'ph-bold ph-arrows-left-right',
        'textClass' => 'text-[#8C3D19]',
    ],
    'diterima' => [
        'label'     => 'Disetujui',
        'icon'      => 'ph-bold ph-check',
        'textClass' => 'text-[#158055]',
    ],
    'ditolak' => [
        'label'     => 'Ditolak',
        'icon'      => 'ph-bold ph-prohibit',
        'textClass' => 'text-gray-500',
    ],
    'expired' => [
        'label'     => 'Kedaluwarsa',
        'icon'      => 'ph-bold ph-clock',
        'textClass' => 'text-gray-500',
    ],
    'gagal' => [
        'label'     => 'Gagal',
        'icon'      => 'ph-bold ph-warning-circle',
        'textClass' => 'text-red-600',
    ],
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Pengajuan Nego | Loot-E</title>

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

        #modal-tawar-balik::backdrop,
        #modal-detail-nego::backdrop {
            background: rgba(39, 39, 39, 0.55);
            backdrop-filter: blur(2px);
        }

        #modal-tawar-balik[open],
        #modal-detail-nego[open] {
            animation: negoDialogIn 180ms cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes negoDialogIn {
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
            #modal-tawar-balik[open],
            #modal-detail-nego[open] {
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

            <!-- Sidebar Navigasi Akun -->
            <?php require_once 'components/account_sidebar.php'; ?>

            <!-- Area Konten Utama Pengajuan Nego -->
            <section class="flex-1 w-full min-w-0" aria-labelledby="heading-pengajuan-nego">

                <!-- Header Halaman -->
                <header>
                    <h1 id="heading-pengajuan-nego" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Pengajuan Nego
                    </h1>
                    <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                        Kelola hasil pengajuan nego dari pembeli di Loot-E
                    </p>
                </header>

                <!-- Filter Tabs -->
                <div class="mt-5 flex flex-wrap items-center gap-2" role="tablist" aria-label="Filter pengajuan nego">
                    <?php foreach ($filterTabs as $tab): ?>
                        <?php $isActiveTab = $tab['key'] === $initialTab; ?>
                        <button type="button"
                            role="tab"
                            data-nego-tab="<?= htmlspecialchars($tab['key'], ENT_QUOTES, 'UTF-8') ?>"
                            aria-selected="<?= $isActiveTab ? 'true' : 'false' ?>"
                            class="nego-tab px-4 py-1.5 text-xs sm:text-[13px] rounded-[2px] border transition cursor-pointer <?= $isActiveTab ? 'bg-brand-yellow text-[#272727] font-semibold border-brand-yellow' : 'bg-white text-[#272727] font-medium border-gray-200/90 hover:bg-gray-50' ?>">
                            <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- Kontainer Abu-abu Daftar Kartu Pengajuan Nego -->
                <div class="mt-4 bg-[#EAEAEA] p-4 sm:p-5">
                    <?php if (!empty($pengajuanNegoList)): ?>
                        <div id="nego-cards-list" class="space-y-4">
                            <?php foreach ($pengajuanNegoList as $item): ?>
                                <?php
                                $negoId           = (int)$item['id'];
                                $produkId         = (int)$item['produk_id'];
                                $qtyNego          = (int)$item['kuantitas'];
                                $namaProduk       = (string)$item['nama_produk'];
                                $namaKategori     = (string)$item['nama_kategori'];
                                $catIcon          = kategoriIcon($namaKategori);
                                $kondisi          = (string)$item['kondisi'];
                                $garansi          = (string)$item['garansi'];
                                $pembeliNama      = (string)$item['pembeli_nama'];
                                $pembeliIcon      = $item['pembeli_tipe'] === 'store' ? 'ph-bold ph-storefront' : 'ph-fill ph-user-circle';
                                $pembeliKota      = (string)$item['pembeli_kota'];
                                $waktuAjukan      = (string)$item['waktu_ajukan'];
                                $hargaAsli        = (int)$item['harga_asli'];
                                $penawaranPembeli = (int)$item['penawaran_pembeli'];
                                $penawaranTampil  = (int)$item['penawaran_tampil'];
                                $tawaranBalik     = $item['tawaran_balik'] !== null ? (int)$item['tawaran_balik'] : '';
                                $statusKey        = (string)$item['status_nego'];
                                $statusMeta       = $statusMetaMap[$statusKey] ?? $statusMetaMap['pending'];
                                $pesanPembeli     = (string)$item['pesan_pembeli'];
                                $tabGroup         = (string)$item['status_produk_tab'];
                                $canAct           = !empty($item['can_act']);
                                $hasFoto          = !empty($item['foto']) && is_string($item['foto']) && file_exists($item['foto']);
                                $riwayatJson      = json_encode($item['riwayat'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                                $confirmTerimaMsg = 'Setujui penawaran ' . formatRupiah($penawaranPembeli) . ' dari ' . $pembeliNama . ' untuk "' . $namaProduk . '"?';
                                ?>
                                <article data-nego-card
                                    data-nego-id="<?= $negoId ?>"
                                    data-produk-id="<?= $produkId ?>"
                                    data-kuantitas="<?= $qtyNego ?>"
                                    data-can-act="<?= $canAct ? '1' : '0' ?>"
                                    data-tab-group="<?= htmlspecialchars($tabGroup, ENT_QUOTES, 'UTF-8') ?>"
                                    data-status-nego="<?= htmlspecialchars($statusKey, ENT_QUOTES, 'UTF-8') ?>"
                                    data-nama-produk="<?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>"
                                    data-kondisi="<?= htmlspecialchars($kondisi, ENT_QUOTES, 'UTF-8') ?>"
                                    data-garansi="<?= htmlspecialchars($garansi, ENT_QUOTES, 'UTF-8') ?>"
                                    data-pembeli-nama="<?= htmlspecialchars($pembeliNama, ENT_QUOTES, 'UTF-8') ?>"
                                    data-pembeli-kota="<?= htmlspecialchars($pembeliKota, ENT_QUOTES, 'UTF-8') ?>"
                                    data-waktu="<?= htmlspecialchars($waktuAjukan, ENT_QUOTES, 'UTF-8') ?>"
                                    data-harga-asli="<?= $hargaAsli ?>"
                                    data-penawaran="<?= $penawaranPembeli ?>"
                                    data-penawaran-tampil="<?= $penawaranTampil ?>"
                                    data-tawaran-balik="<?= htmlspecialchars((string)$tawaranBalik, ENT_QUOTES, 'UTF-8') ?>"
                                    data-pesan="<?= htmlspecialchars($pesanPembeli, ENT_QUOTES, 'UTF-8') ?>"
                                    data-riwayat="<?= htmlspecialchars((string)$riwayatJson, ENT_QUOTES, 'UTF-8') ?>"
                                    class="bg-white p-4 sm:p-5 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">

                                    <!-- Baris Atas Kartu: Produk & Pembeli | Harga | Status & Kutipan Pesan -->
                                    <div class="flex flex-col md:flex-row md:items-stretch justify-between gap-4">

                                        <!-- Kiri: Thumbnail + Detail Produk & Info Pembeli -->
                                        <div class="flex items-start sm:items-center gap-3.5 sm:gap-4 min-w-0 flex-1">
                                            <!-- Kotak Thumbnail Produk -->
                                            <div class="w-[88px] h-[88px] sm:w-[96px] sm:h-[96px] rounded-[8px] bg-[#F4F4F4] border border-[#E0E0E0] p-2 shrink-0 flex flex-col items-center justify-center overflow-hidden">
                                                <?php if ($hasFoto): ?>
                                                    <img src="<?= htmlspecialchars((string)$item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                        alt="<?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>"
                                                        width="96" height="96"
                                                        class="w-full h-full object-contain" />
                                                <?php else: ?>
                                                    <i class="ph <?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?> text-3xl text-[#52525B]" aria-hidden="true"></i>
                                                    <span class="text-[10px] font-semibold text-[#71717A] uppercase tracking-wider mt-1 truncate max-w-full">
                                                        <?= htmlspecialchars($namaKategori, ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                <?php endif; ?>
                                            </div>

                                            <!-- Informasi Produk & Meta Pembeli -->
                                            <div class="min-w-0 flex-1 py-0.5">
                                                <!-- Badge Kondisi & Garansi -->
                                                <?php $kondisiClasses = kondisiBadgeClasses($kondisi); ?>
                                                <div class="flex flex-wrap items-center gap-1.5">
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars($kondisiClasses, ENT_QUOTES, 'UTF-8') ?>">
                                                        <?= htmlspecialchars($kondisi, ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-[3px] bg-[#272727] text-brand-yellow border border-[#272727] text-[10px] font-semibold leading-tight">
                                                        <i class="ph-fill ph-shield-check text-[11px] shrink-0" aria-hidden="true"></i>
                                                        <span><?= htmlspecialchars($garansi, ENT_QUOTES, 'UTF-8') ?></span>
                                                    </span>
                                                </div>

                                                <!-- Judul Produk -->
                                                <h2 class="mt-2 text-sm sm:text-[15px] font-bold text-[#272727] leading-snug line-clamp-2">
                                                    <?= htmlspecialchars($namaProduk, ENT_QUOTES, 'UTF-8') ?>
                                                </h2>

                                                <!-- Nama Pembeli & Kota -->
                                                <div class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-[11.5px] sm:text-xs text-[#6B7280]">
                                                    <span class="inline-flex items-center gap-1.5">
                                                        <i class="<?= htmlspecialchars($pembeliIcon, ENT_QUOTES, 'UTF-8') ?> text-[13px] text-[#6B7280] shrink-0" aria-hidden="true"></i>
                                                        <span><?= htmlspecialchars($pembeliNama, ENT_QUOTES, 'UTF-8') ?></span>
                                                    </span>
                                                    <span aria-hidden="true" class="text-[#71717A]">&bull;</span>
                                                    <span class="inline-flex items-center gap-1">
                                                        <i class="ph-fill ph-map-pin text-[13px] text-[#6B7280] shrink-0" aria-hidden="true"></i>
                                                        <span><?= htmlspecialchars($pembeliKota, ENT_QUOTES, 'UTF-8') ?></span>
                                                    </span>
                                                </div>

                                                <!-- Waktu Pengajuan -->
                                                <p class="mt-1.5 flex items-center gap-1.5 text-[11px] sm:text-[11.5px] text-[#71717A]">
                                                    <i class="ph ph-calendar-blank text-[13px] text-[#6B7280] shrink-0" aria-hidden="true"></i>
                                                    <span>Diajukan: <?= htmlspecialchars($waktuAjukan, ENT_QUOTES, 'UTF-8') ?></span>
                                                </p>
                                            </div>
                                        </div>

                                        <!-- Kanan: Kolom Harga + Kolom Status & Kutipan Pesan -->
                                        <div class="flex flex-col sm:flex-row sm:items-stretch justify-between md:justify-end gap-4 pt-3 md:pt-0 border-t md:border-t-0 border-gray-100 shrink-0">

                                            <!-- Kolom Harga Asli & Penawaran Pembeli -->
                                            <div class="md:border-l md:border-gray-200 md:pl-4 xl:pl-5 xl:pr-2 min-w-[126px] xl:min-w-[144px] flex flex-col justify-start py-0.5">
                                                <p class="text-[11px] text-[#8E8E93] font-medium leading-tight">
                                                    Harga Asli
                                                </p>
                                                <p class="text-xs font-bold text-[#373737] line-through tabular-nums mt-0.5">
                                                    <?= htmlspecialchars(formatRupiah($hargaAsli), ENT_QUOTES, 'UTF-8') ?>
                                                </p>

                                                <p class="text-[11px] text-[#8E8E93] font-medium leading-tight mt-2.5" data-offer-label>
                                                    Penawaran Pembeli
                                                </p>
                                                <p class="text-sm sm:text-[15px] font-extrabold text-[#272727] tabular-nums mt-0.5" data-offer-price>
                                                    <?= htmlspecialchars(formatRupiah($penawaranTampil), ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            </div>

                                            <!-- Kolom Status & Kotak Pesan Pembeli -->
                                            <div class="flex flex-col sm:items-end justify-between w-full sm:w-[204px] xl:w-[236px] shrink-0">
                                                <div data-status-badge class="inline-flex items-center gap-1.5 text-[11.5px] sm:text-xs font-bold <?= htmlspecialchars($statusMeta['textClass'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <i data-status-icon class="<?= htmlspecialchars($statusMeta['icon'], ENT_QUOTES, 'UTF-8') ?> text-[13px] shrink-0" aria-hidden="true"></i>
                                                    <span data-status-text><?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </div>

                                                <div class="mt-2 w-full rounded-[8px] bg-[#F4F4F4] border border-[#A1A1AA] px-3.5 py-2.5">
                                                    <p data-quote-text class="text-left sm:text-right italic text-[11px] leading-[1.45] text-[#6B7280] line-clamp-3">
                                                        &ldquo;<?= htmlspecialchars($pesanPembeli, ENT_QUOTES, 'UTF-8') ?>&rdquo;
                                                    </p>
                                                </div>
                                            </div>

                                        </div>
                                    </div>

                                    <!-- Baris Bawah Kartu: 3 Tombol Aksi -->
                                    <div class="mt-4 pt-3.5 border-t border-gray-200/80 grid grid-cols-1 sm:grid-cols-3 gap-3">
                                        <?php if ($canAct): ?>
                                            <form method="POST" action="pengajuan_nego.php" class="w-full"
                                                data-confirm-title="Terima Penawaran Pembeli"
                                                data-confirm-message="<?= htmlspecialchars($confirmTerimaMsg, ENT_QUOTES, 'UTF-8') ?>"
                                                data-confirm-btn="Ya, Terima Penawaran"
                                                data-confirm-variant="warning">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                                <input type="hidden" name="action" value="terima_nego" />
                                                <input type="hidden" name="nego_id" value="<?= $negoId ?>" />
                                                <input type="hidden" name="return_tab" value="<?= htmlspecialchars($initialTab, ENT_QUOTES, 'UTF-8') ?>" class="nego-return-tab" />
                                                <button type="submit"
                                                    class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-4 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                                    <i class="ph-bold ph-check text-xs shrink-0" aria-hidden="true"></i>
                                                    <span>Terima</span>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button type="button" disabled
                                                class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-4 bg-brand-yellow text-[#272727] text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 opacity-50">
                                                <i class="ph-bold ph-check text-xs shrink-0" aria-hidden="true"></i>
                                                <span>Terima</span>
                                            </button>
                                        <?php endif; ?>

                                        <button type="button"
                                            data-action="tawar-balik"
                                            <?= $canAct ? '' : 'disabled' ?>
                                            class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-4 bg-white text-[#272727] border border-[#52525B] text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition <?= $canAct ? 'hover:bg-gray-50 active:scale-[0.99]' : 'opacity-50' ?>">
                                            <i class="ph-bold ph-arrows-clockwise text-xs shrink-0" aria-hidden="true"></i>
                                            <span>Tawar Balik</span>
                                        </button>

                                        <button type="button"
                                            data-action="lihat-detail"
                                            class="w-full min-h-[44px] sm:min-h-[38px] py-2 px-4 bg-[#373737] hover:bg-[#272727] active:scale-[0.99] text-white text-xs font-bold rounded-[2px] inline-flex items-center justify-center gap-1.5 transition">
                                            <i class="ph-bold ph-eye text-sm shrink-0" aria-hidden="true"></i>
                                            <span>Lihat Detail</span>
                                        </button>
                                    </div>

                                </article>
                            <?php endforeach; ?>
                        </div>

                        <!-- Empty State saat Tab Filter Tidak Memiliki Pengajuan -->
                        <div id="nego-empty-state" class="hidden bg-white px-6 py-12 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-12 h-12 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-chat-circle-dots text-2xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3 text-sm font-bold text-[#272727]">
                                Belum ada pengajuan nego pada status produk ini
                            </h2>
                            <p class="mt-1 text-xs text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Pengajuan negosiasi harga dari pembeli untuk status produk yang dipilih akan tampil di sini.
                            </p>
                            <button type="button" id="nego-reset-filter"
                                class="mt-4 inline-flex items-center justify-center bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition">
                                Tampilkan Semua Pengajuan
                            </button>
                        </div>
                    <?php else: ?>
                        <!-- Empty State Awal (Belum ada pengajuan negosiasi sama sekali di toko seller) -->
                        <div class="bg-white px-6 py-14 text-center rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.04)]">
                            <div class="w-14 h-14 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-[#52525B]">
                                <i class="ph ph-chat-circle-dots text-3xl" aria-hidden="true"></i>
                            </div>
                            <h2 class="mt-3.5 text-sm sm:text-base font-bold text-[#272727]">
                                Belum ada pengajuan nego dari pembeli
                            </h2>
                            <p class="mt-1 text-xs sm:text-[13px] text-[#6B7280] max-w-sm mx-auto leading-relaxed">
                                Aktifkan opsi Bisa Nego pada produk di katalog tokomu agar pembeli dapat mengajukan penawaran harga.
                            </p>
                            <a href="katalog.php"
                                class="mt-5 inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-5 py-2.5 rounded-[2px] transition">
                                <i class="ph ph-storefront text-sm" aria-hidden="true"></i>
                                <span>Lihat Katalog Toko</span>
                            </a>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($pengajuanNegoList)): ?>
                    <!-- Pagination Tengah Bawah -->
                    <nav id="nego-pagination" aria-label="Navigasi halaman pengajuan nego"
                        class="flex items-center justify-center gap-1.5 sm:gap-3 mt-8 mb-4 select-none">
                    </nav>
                <?php endif; ?>

            </section>

        </div>
    </main>

    <!-- Modal Dialog: Tawar Balik -->
    <dialog id="modal-tawar-balik"
        aria-labelledby="tawar-balik-title"
        class="p-0 bg-transparent max-w-md w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white border border-gray-200/90 shadow-xl p-5 sm:p-6 text-left rounded-[2px]">
            <div class="flex items-start justify-between gap-3 border-b border-gray-200 pb-3.5">
                <div class="min-w-0">
                    <h2 id="tawar-balik-title" class="text-base sm:text-[17px] font-extrabold text-[#272727] tracking-tight">
                        Ajukan Tawar Balik
                    </h2>
                    <p class="text-xs text-[#6B7280] mt-0.5">
                        Kirim nominal penawaran balik kepada pembeli
                    </p>
                </div>
                <button type="button" data-close-tawar-balik
                    aria-label="Tutup modal tawar balik"
                    class="w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition shrink-0">
                    <i class="ph-bold ph-x text-base" aria-hidden="true"></i>
                </button>
            </div>

            <form id="form-tawar-balik" method="POST" action="pengajuan_nego.php" class="mt-4 space-y-4" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="tawar_balik" />
                <input type="hidden" name="nego_id" id="input-nego-id-tb" value="" />
                <input type="hidden" name="return_tab" value="<?= htmlspecialchars($initialTab, ENT_QUOTES, 'UTF-8') ?>" class="nego-return-tab" />

                <!-- Ringkasan Produk & Harga -->
                <div class="bg-[#F4F4F4] border border-gray-200/80 p-3.5 rounded-[4px] space-y-2">
                    <p id="tb-produk-nama" class="text-xs sm:text-[13px] font-bold text-[#272727] leading-snug line-clamp-2"></p>
                    <p id="tb-pembeli-info" class="text-[11px] text-[#6B7280]"></p>
                    <div class="pt-2 border-t border-gray-200/80 grid grid-cols-2 gap-3">
                        <div>
                            <span class="block text-[10.5px] text-[#71717A]">Harga Asli</span>
                            <span id="tb-harga-asli" class="block text-xs font-bold text-[#373737] line-through tabular-nums mt-0.5"></span>
                        </div>
                        <div>
                            <span class="block text-[10.5px] text-[#71717A]">Penawaran Pembeli</span>
                            <span id="tb-penawaran-pembeli" class="block text-xs sm:text-sm font-extrabold text-[#272727] tabular-nums mt-0.5"></span>
                        </div>
                    </div>
                </div>

                <!-- Input Nominal Tawar Balik -->
                <div class="space-y-2">
                    <label for="input-nominal-tawar-balik" class="block text-xs font-bold text-[#272727]">
                        Nominal Tawar Balik (Rp)
                    </label>
                    <div class="relative">
                        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs font-bold text-[#6B7280]">Rp</span>
                        <input type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            id="input-nominal-tawar-balik"
                            name="nominal_tawar_balik"
                            required
                            placeholder="Masukkan harga tawar balik"
                            class="w-full bg-white border border-gray-300 rounded-[2px] pl-9 pr-3.5 py-2.5 text-sm font-extrabold text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition tabular-nums" />
                    </div>
                    <p id="tb-hint-range" class="text-[11px] text-[#6B7280] tabular-nums leading-relaxed"></p>
                    <div id="tb-error-wrap" class="hidden rounded-[4px] bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-800 space-y-1.5" role="alert">
                        <p id="tb-error-msg" class="text-[11px] font-semibold leading-snug"></p>
                        <button type="button" id="btn-tb-round-thousand"
                            class="hidden inline-flex items-center gap-1 px-2.5 py-1 rounded bg-white border border-rose-300 text-rose-800 hover:bg-rose-100 text-[11px] font-bold transition cursor-pointer">
                            Bulatkan ke Rp 0
                        </button>
                    </div>
                    <div class="flex items-center justify-between gap-2 pt-0.5">
                        <span class="text-[11px] text-[#71717A] shrink-0">Isi cepat</span>
                        <div class="flex flex-wrap justify-end gap-1.5">
                            <button type="button" data-tb-preset="mid"
                                class="min-h-[30px] px-2.5 py-1 rounded-[2px] border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-[#272727] transition cursor-pointer tabular-nums">
                                Titik Tengah
                            </button>
                            <button type="button" data-tb-bump="-10000"
                                class="min-h-[30px] px-2.5 py-1 rounded-[2px] border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-[#272727] transition cursor-pointer tabular-nums">
                                -10rb
                            </button>
                            <button type="button" data-tb-bump="-25000"
                                class="min-h-[30px] px-2.5 py-1 rounded-[2px] border border-gray-200 bg-white hover:border-gray-400 text-[11px] font-semibold text-[#272727] transition cursor-pointer tabular-nums">
                                -25rb
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Input Pesan Balasan (Opsional) -->
                <div>
                    <label for="input-pesan-tawar-balik" class="block text-xs font-bold text-[#272727] mb-1.5">
                        Pesan untuk Pembeli <span class="font-normal text-[#71717A]">(Opsional)</span>
                    </label>
                    <textarea id="input-pesan-tawar-balik"
                        name="pesan_tawar_balik"
                        rows="2"
                        maxlength="200"
                        placeholder="Contoh: Naik sedikit ke harga ini ya kak, barang mulus siap kirim hari ini."
                        class="w-full bg-white border border-gray-300 rounded-[2px] px-3.5 py-2 text-xs sm:text-[13px] text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition resize-y"></textarea>
                </div>

                <!-- Tombol Aksi Modal -->
                <div class="pt-3 border-t border-gray-200 flex items-center justify-end gap-2.5">
                    <button type="button" data-close-tawar-balik
                        class="px-4 py-2 text-xs sm:text-[13px] font-bold text-[#272727] bg-white hover:bg-gray-100 border border-gray-300 rounded-[2px] transition">
                        Batal
                    </button>
                    <button type="submit" id="submit-tawar-balik"
                        class="px-5 py-2 text-xs sm:text-[13px] font-bold text-[#272727] bg-brand-yellow hover:brightness-95 active:scale-[0.99] rounded-[2px] inline-flex items-center gap-1.5 transition">
                        <i class="ph-bold ph-arrows-clockwise text-xs" aria-hidden="true"></i>
                        <span>Kirim Tawar Balik</span>
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Dialog: Lihat Detail Pengajuan Nego -->
    <dialog id="modal-detail-nego"
        aria-labelledby="detail-nego-title"
        class="p-0 bg-transparent max-w-lg w-[calc(100%-2rem)] m-auto overflow-visible">
        <div class="bg-white border border-gray-200/90 shadow-xl p-5 sm:p-6 text-left rounded-[2px]">
            <div class="flex items-start justify-between gap-3 border-b border-gray-200 pb-3.5">
                <div class="min-w-0">
                    <h2 id="detail-nego-title" class="text-base sm:text-[17px] font-extrabold text-[#272727] tracking-tight">
                        Detail Pengajuan Nego
                    </h2>
                    <p id="detail-nego-waktu" class="text-xs text-[#6B7280] mt-0.5"></p>
                </div>
                <button type="button" data-close-detail-nego
                    aria-label="Tutup modal detail pengajuan nego"
                    class="w-8 h-8 -mr-1.5 -mt-1 flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition shrink-0">
                    <i class="ph-bold ph-x text-base" aria-hidden="true"></i>
                </button>
            </div>

            <div class="mt-4 space-y-4 max-h-[75vh] overflow-y-auto pr-0.5">
                <div>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span id="detail-nego-kondisi" class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight"></span>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-[3px] bg-[#272727] text-brand-yellow border border-[#272727] text-[10px] font-semibold leading-tight">
                                <i class="ph-fill ph-shield-check text-[11px]" aria-hidden="true"></i>
                                <span id="detail-nego-garansi"></span>
                            </span>
                        </div>
                        <span id="detail-nego-status" class="inline-flex items-center gap-1 text-xs font-bold"></span>
                    </div>
                    <h3 id="detail-nego-produk" class="mt-2.5 text-sm sm:text-base font-bold text-[#272727] leading-snug"></h3>
                    <p id="detail-nego-pembeli" class="mt-1 text-xs text-[#6B7280]"></p>
                </div>

                <div class="bg-[#F4F4F4] border border-gray-200/80 rounded-[4px] p-3.5 grid grid-cols-2 gap-3">
                    <div>
                        <span class="block text-[11px] text-[#71717A]">Harga Asli</span>
                        <span id="detail-nego-harga-asli" class="block text-xs sm:text-sm font-bold text-[#373737] line-through tabular-nums mt-0.5"></span>
                    </div>
                    <div>
                        <span class="block text-[11px] text-[#71717A]">Penawaran Pembeli</span>
                        <span id="detail-nego-penawaran" class="block text-sm sm:text-base font-extrabold text-[#272727] tabular-nums mt-0.5"></span>
                    </div>
                </div>

                <div id="detail-nego-counter-box" class="hidden bg-[#FFFBEB] border border-[#FDE68A] rounded-[4px] px-3.5 py-2.5">
                    <span class="block text-[11px] font-semibold text-[#92400E]">Tawaran Balik Terakhir Kamu</span>
                    <span id="detail-nego-counter-val" class="block text-sm font-extrabold text-[#272727] tabular-nums mt-0.5"></span>
                </div>

                <div>
                    <span class="block text-xs font-bold text-[#272727] mb-1.5">Pesan / Ringkasan Status</span>
                    <div class="rounded-[8px] bg-[#F4F4F4] border border-[#A1A1AA] px-3.5 py-2.5">
                        <p id="detail-nego-pesan" class="italic text-xs leading-relaxed text-[#6B7280]"></p>
                    </div>
                </div>

                <div id="detail-riwayat-section" class="hidden">
                    <span class="block text-xs font-bold text-[#272727] mb-2">Riwayat Penawaran</span>
                    <ul id="detail-riwayat-list" class="space-y-2 border border-gray-200/80 rounded-[4px] p-3 bg-[#FAFAFA] max-h-40 overflow-y-auto">
                    </ul>
                </div>

                <div class="pt-3 border-t border-gray-200 flex flex-wrap items-center justify-between gap-2.5">
                    <a id="detail-nego-produk-link" href="detail_produk.php?id=1"
                        class="text-xs font-bold text-[#52525B] hover:text-[#272727] underline underline-offset-2 transition">
                        Lihat Halaman Produk
                    </a>
                    <div class="flex items-center gap-2">
                        <button type="button" data-close-detail-nego
                            class="px-4 py-2 text-xs font-bold text-[#272727] bg-white hover:bg-gray-100 border border-gray-300 rounded-[2px] transition">
                            Tutup
                        </button>
                        <button type="button" id="detail-trigger-tawar-balik"
                            class="px-4 py-2 text-xs font-bold text-[#272727] bg-brand-yellow hover:brightness-95 rounded-[2px] inline-flex items-center gap-1.5 transition">
                            <i class="ph-bold ph-arrows-clockwise text-xs" aria-hidden="true"></i>
                            <span>Tawar Balik</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </dialog>

    <!-- Modal Konfirmasi Reusable -->
    <?php require_once 'components/confirm_modal.php'; ?>

    <!-- Toast Notifikasi -->
    <div id="nego-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <!-- Footer & Help FAB -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const PER_PAGE = 3;
            const cards = Array.from(document.querySelectorAll('[data-nego-card]'));
            const tabs = Array.from(document.querySelectorAll('[data-nego-tab]'));
            const returnTabInputs = Array.from(document.querySelectorAll('.nego-return-tab'));
            const emptyState = document.getElementById('nego-empty-state');
            const resetFilterBtn = document.getElementById('nego-reset-filter');
            const paginationNav = document.getElementById('nego-pagination');
            const toast = document.getElementById('nego-toast');
            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const modalTawarBalik = document.getElementById('modal-tawar-balik');
            const formTawarBalik = document.getElementById('form-tawar-balik');
            const inputNegoIdTB = document.getElementById('input-nego-id-tb');
            const inputNominalTB = document.getElementById('input-nominal-tawar-balik');
            const inputPesanTB = document.getElementById('input-pesan-tawar-balik');
            const submitBtnTB = document.getElementById('submit-tawar-balik');
            const tbProdukNama = document.getElementById('tb-produk-nama');
            const tbPembeliInfo = document.getElementById('tb-pembeli-info');
            const tbHargaAsli = document.getElementById('tb-harga-asli');
            const tbPenawaranPembeli = document.getElementById('tb-penawaran-pembeli');
            const tbHintRange = document.getElementById('tb-hint-range');
            const tbErrorWrap = document.getElementById('tb-error-wrap');
            const tbErrorMsg = document.getElementById('tb-error-msg');
            const btnTBRound = document.getElementById('btn-tb-round-thousand');
            let activeTBBounds = { step: 1000, minAllowed: 0, maxAllowed: 0, suggested: 0, canCounter: false, penawaran: 0, existingTB: 0 };

            const modalDetail = document.getElementById('modal-detail-nego');
            const detailWaktu = document.getElementById('detail-nego-waktu');
            const detailKondisi = document.getElementById('detail-nego-kondisi');
            const detailGaransi = document.getElementById('detail-nego-garansi');
            const detailStatus = document.getElementById('detail-nego-status');
            const detailProduk = document.getElementById('detail-nego-produk');
            const detailPembeli = document.getElementById('detail-nego-pembeli');
            const detailHargaAsli = document.getElementById('detail-nego-harga-asli');
            const detailPenawaran = document.getElementById('detail-nego-penawaran');
            const detailCounterBox = document.getElementById('detail-nego-counter-box');
            const detailCounterVal = document.getElementById('detail-nego-counter-val');
            const detailPesan = document.getElementById('detail-nego-pesan');
            const detailRiwayatSection = document.getElementById('detail-riwayat-section');
            const detailRiwayatList = document.getElementById('detail-riwayat-list');
            const detailProdukLink = document.getElementById('detail-nego-produk-link');
            const detailTriggerTB = document.getElementById('detail-trigger-tawar-balik');

            let activeTab = <?= json_encode($initialTab, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            let currentPage = 1;
            let activeCardEl = null;
            let toastTimer = null;

            const statusMeta = {
                pending: {
                    label: 'Menunggu Respon',
                    icon: 'ph-bold ph-clock',
                    textClass: 'text-[#8C3D19]'
                },
                counter_offer: {
                    label: 'Penawaran Balik',
                    icon: 'ph-bold ph-arrows-left-right',
                    textClass: 'text-[#8C3D19]'
                },
                diterima: {
                    label: 'Disetujui',
                    icon: 'ph-bold ph-check',
                    textClass: 'text-[#158055]'
                },
                ditolak: {
                    label: 'Ditolak',
                    icon: 'ph-bold ph-prohibit',
                    textClass: 'text-gray-500'
                },
                expired: {
                    label: 'Kedaluwarsa',
                    icon: 'ph-bold ph-clock',
                    textClass: 'text-gray-500'
                },
                gagal: {
                    label: 'Gagal',
                    icon: 'ph-bold ph-warning-circle',
                    textClass: 'text-red-600'
                }
            };

            function formatRupiahJS(num) {
                const n = Math.max(0, Math.round(Number(num) || 0));
                return 'Rp ' + n.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function showToast(message, type) {
                if (!toast || !message) return;
                toast.textContent = message;
                toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500');
                toast.classList.add(type === 'error' ? 'border-red-500' : 'border-brand-yellow');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 4000);
            }

            function getFilteredCards() {
                if (activeTab === 'semua') return cards;
                return cards.filter(function(card) {
                    return card.getAttribute('data-tab-group') === activeTab;
                });
            }

            function renderPagination(totalItems) {
                if (!paginationNav) return;
                if (totalItems === 0) {
                    paginationNav.innerHTML = '';
                    paginationNav.classList.add('hidden');
                    return;
                }
                paginationNav.classList.remove('hidden');

                const totalPages = Math.max(1, Math.ceil(totalItems / PER_PAGE));
                if (currentPage > totalPages) currentPage = totalPages;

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

            function render() {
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
                    const isSelected = tab.getAttribute('data-nego-tab') === tabKey;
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
                render();
            }

            function parseNominalDigitsTB(str) {
                const digits = String(str || '').replace(/[^0-9]/g, '');
                return digits ? parseInt(digits, 10) : 0;
            }

            function formatAngkaTB(num) {
                return Math.max(0, Math.round(num)).toLocaleString('id-ID');
            }

            function validateSellerCounterTB(showErrors) {
                if (!inputNominalTB) return { valid: false, nominal: 0 };
                const b = activeTBBounds;
                const nominal = parseNominalDigitsTB(inputNominalTB.value);
                let err = '';
                let roundSuggestion = 0;

                if (!b.canCounter) {
                    err = 'Selisih tawaran sudah terlalu dekat. Silakan langsung setujui penawaran pembeli.';
                } else if (!nominal) {
                    err = 'Masukkan nominal tawar balik.';
                } else if (nominal % b.step !== 0) {
                    roundSuggestion = Math.min(b.maxAllowed, Math.max(b.minAllowed, Math.round(nominal / b.step) * b.step));
                    err = 'Nominal tidak boleh mengandung angka perak (wajib kelipatan Rp 1.000).';
                } else if (nominal < b.minAllowed) {
                    err = 'Nominal tawar balik harus di atas penawaran pembeli (' + formatRupiahJS(b.penawaran) + '), minimal ' + formatRupiahJS(b.minAllowed) + '.';
                } else if (nominal > b.maxAllowed) {
                    err = b.existingTB > 0 && b.existingTB < b.hargaAsli
                        ? 'Tawar balik baru harus lebih rendah dari tawar balik sebelummu (' + formatRupiahJS(b.existingTB) + '), maksimal ' + formatRupiahJS(b.maxAllowed) + '.'
                        : 'Nominal tawar balik maksimal ' + formatRupiahJS(b.maxAllowed) + '.';
                }

                if (tbErrorWrap && tbErrorMsg) {
                    if (showErrors && err) {
                        tbErrorMsg.textContent = err;
                        tbErrorWrap.classList.remove('hidden');
                        if (btnTBRound) {
                            if (roundSuggestion > 0) {
                                btnTBRound.textContent = 'Bulatkan ke ' + formatRupiahJS(roundSuggestion);
                                btnTBRound.dataset.target = String(roundSuggestion);
                                btnTBRound.classList.remove('hidden');
                            } else {
                                btnTBRound.classList.add('hidden');
                            }
                        }
                    } else {
                        tbErrorWrap.classList.add('hidden');
                        if (btnTBRound) btnTBRound.classList.add('hidden');
                    }
                }
                return { valid: !err, nominal: nominal };
            }

            function openTawarBalikModal(card) {
                if (!modalTawarBalik || !card) return;
                if (card.getAttribute('data-can-act') !== '1') return;

                activeCardEl = card;

                const negoId = card.getAttribute('data-nego-id') || '';
                const namaProduk = card.getAttribute('data-nama-produk') || '';
                const pembeliNama = card.getAttribute('data-pembeli-nama') || '';
                const pembeliKota = card.getAttribute('data-pembeli-kota') || '';
                const qtyNego = parseInt(card.getAttribute('data-kuantitas') || '1', 10);
                const hargaAsli = parseInt(card.getAttribute('data-harga-asli') || '0', 10);
                const penawaran = parseInt(card.getAttribute('data-penawaran') || '0', 10);
                const existingTB = parseInt(card.getAttribute('data-tawaran-balik') || '0', 10);

                const step = 1000;
                const minAllowed = Math.ceil((penawaran + 1) / step) * step;
                const maxAllowed = (existingTB > 0 && existingTB < hargaAsli)
                    ? Math.floor((existingTB - 1) / step) * step
                    : Math.floor(hargaAsli / step) * step;
                const canCounter = minAllowed <= maxAllowed;
                const midRaw = Math.round(((minAllowed + maxAllowed) / 2) / step) * step;
                const suggested = canCounter ? Math.min(maxAllowed, Math.max(minAllowed, midRaw)) : minAllowed;

                activeTBBounds = { step, minAllowed, maxAllowed, suggested, canCounter, penawaran, existingTB, hargaAsli };

                if (inputNegoIdTB) inputNegoIdTB.value = negoId;
                if (tbProdukNama) tbProdukNama.textContent = namaProduk;
                if (tbPembeliInfo) {
                    tbPembeliInfo.textContent = 'Pembeli: ' + pembeliNama + ' • ' + pembeliKota + (qtyNego > 1 ? ' (' + qtyNego + ' unit)' : '');
                }
                if (tbHargaAsli) tbHargaAsli.textContent = formatRupiahJS(hargaAsli);
                if (tbPenawaranPembeli) tbPenawaranPembeli.textContent = formatRupiahJS(penawaran);
                if (tbHintRange) {
                    tbHintRange.textContent = canCounter
                        ? 'Rentang valid: ' + formatRupiahJS(minAllowed) + ' s/d ' + formatRupiahJS(maxAllowed) + ' (kelipatan Rp 1.000, tanpa angka perak).'
                        : 'Selisih tawaran sudah sangat dekat. Silakan langsung terima penawaran pembeli.';
                }
                if (tbErrorWrap) tbErrorWrap.classList.add('hidden');
                if (btnTBRound) btnTBRound.classList.add('hidden');
                if (submitBtnTB) {
                    submitBtnTB.disabled = !canCounter;
                }
                if (inputNominalTB) {
                    inputNominalTB.disabled = !canCounter;
                    inputNominalTB.value = canCounter ? formatAngkaTB(suggested) : '';
                }
                if (inputPesanTB) {
                    inputPesanTB.value = '';
                }

                if (!modalTawarBalik.open) {
                    modalTawarBalik.showModal();
                }
                if (inputNominalTB && canCounter) {
                    inputNominalTB.focus();
                    inputNominalTB.select();
                }
            }

            function closeTawarBalikModal() {
                if (modalTawarBalik && modalTawarBalik.open) {
                    modalTawarBalik.close();
                }
            }

            function openDetailModal(card) {
                if (!modalDetail || !card) return;
                activeCardEl = card;

                const produkId = card.getAttribute('data-produk-id') || '1';
                const canAct = card.getAttribute('data-can-act') === '1';
                const qtyNego = parseInt(card.getAttribute('data-kuantitas') || '1', 10);
                const namaProduk = card.getAttribute('data-nama-produk') || '';
                const kondisi = card.getAttribute('data-kondisi') || '';
                const garansi = card.getAttribute('data-garansi') || '';
                const pembeliNama = card.getAttribute('data-pembeli-nama') || '';
                const pembeliKota = card.getAttribute('data-pembeli-kota') || '';
                const waktu = card.getAttribute('data-waktu') || '';
                const hargaAsli = parseInt(card.getAttribute('data-harga-asli') || '0', 10);
                const penawaranTampil = parseInt(card.getAttribute('data-penawaran-tampil') || '0', 10);
                const tawaranBalik = parseInt(card.getAttribute('data-tawaran-balik') || '0', 10);
                const pesan = card.getAttribute('data-pesan') || '';
                const statusKey = card.getAttribute('data-status-nego') || 'pending';
                const meta = statusMeta[statusKey] || statusMeta.pending;

                if (detailWaktu) detailWaktu.textContent = 'Diajukan pada ' + waktu;
                if (detailKondisi) {
                    const isBaru = kondisi.trim().toLowerCase() === 'baru';
                    detailKondisi.textContent = kondisi;
                    detailKondisi.className = 'inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight ' +
                        (isBaru ?
                            'bg-emerald-50 text-emerald-700 border border-emerald-200/70' :
                            'bg-[#FFF8E1] text-[#92400E] border border-amber-200/70');
                }
                if (detailGaransi) detailGaransi.textContent = garansi;
                if (detailProduk) detailProduk.textContent = namaProduk;
                if (detailPembeli) {
                    detailPembeli.textContent = pembeliNama + ' • ' + pembeliKota + ' • Jumlah: ' + qtyNego + ' unit';
                }
                if (detailHargaAsli) detailHargaAsli.textContent = formatRupiahJS(hargaAsli);
                if (detailPenawaran) detailPenawaran.textContent = formatRupiahJS(penawaranTampil);
                if (detailPesan) detailPesan.textContent = '“' + pesan + '”';
                if (detailProdukLink) detailProdukLink.href = 'detail_produk.php?id=' + encodeURIComponent(produkId);

                if (detailStatus) {
                    detailStatus.className = 'inline-flex items-center gap-1.5 text-xs font-bold ' + meta.textClass;
                    detailStatus.textContent = '';
                    const iconNode = document.createElement('i');
                    iconNode.className = meta.icon + ' text-xs';
                    iconNode.setAttribute('aria-hidden', 'true');
                    const labelNode = document.createElement('span');
                    labelNode.textContent = meta.label;
                    detailStatus.appendChild(iconNode);
                    detailStatus.appendChild(labelNode);
                }

                if (detailCounterBox && detailCounterVal) {
                    if (tawaranBalik > 0) {
                        detailCounterVal.textContent = formatRupiahJS(tawaranBalik);
                        detailCounterBox.classList.remove('hidden');
                    } else {
                        detailCounterBox.classList.add('hidden');
                    }
                }

                if (detailRiwayatSection && detailRiwayatList) {
                    detailRiwayatList.textContent = '';
                    let riwayatArr = [];
                    try {
                        riwayatArr = JSON.parse(card.getAttribute('data-riwayat') || '[]');
                    } catch (err) {
                        riwayatArr = [];
                    }

                    if (Array.isArray(riwayatArr) && riwayatArr.length > 0) {
                        riwayatArr.forEach(function(rw) {
                            const li = document.createElement('li');
                            li.className = 'flex items-center justify-between gap-2 text-xs';

                            const leftSpan = document.createElement('span');
                            leftSpan.className = 'text-[#52525B]';
                            leftSpan.textContent = (rw.pengirim === 'penjual' ? 'Penjual (Tawar Balik)' : 'Pembeli') + ' • ' + (rw.waktu || '-');

                            const rightSpan = document.createElement('span');
                            rightSpan.className = 'font-bold text-[#272727] tabular-nums shrink-0';
                            rightSpan.textContent = formatRupiahJS(rw.harga || 0);

                            li.appendChild(leftSpan);
                            li.appendChild(rightSpan);
                            detailRiwayatList.appendChild(li);
                        });
                        detailRiwayatSection.classList.remove('hidden');
                    } else {
                        detailRiwayatSection.classList.add('hidden');
                    }
                }

                if (detailTriggerTB) {
                    detailTriggerTB.classList.toggle('hidden', !canAct);
                }

                if (!modalDetail.open) {
                    modalDetail.showModal();
                }
            }

            function closeDetailModal() {
                if (modalDetail && modalDetail.open) {
                    modalDetail.close();
                }
            }

            // Event: Klik Tab Filter
            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    setActiveTab(tab.getAttribute('data-nego-tab') || 'semua');
                });
            });

            if (resetFilterBtn) {
                resetFilterBtn.addEventListener('click', function() {
                    setActiveTab('semua');
                });
            }

            // Event: Klik Pagination
            if (paginationNav) {
                paginationNav.addEventListener('click', function(e) {
                    const btn = e.target.closest('button[data-page]');
                    if (!btn || btn.disabled) return;
                    const targetPage = parseInt(btn.getAttribute('data-page') || '1', 10);
                    if (!isNaN(targetPage) && targetPage >= 1) {
                        currentPage = targetPage;
                        render();
                    }
                });
            }

            // Event: Tombol Tawar Balik & Lihat Detail pada Kartu
            document.addEventListener('click', function(e) {
                const actionBtn = e.target.closest('[data-action]');
                if (!actionBtn || actionBtn.disabled) return;

                const card = actionBtn.closest('[data-nego-card]');
                if (!card) return;

                const action = actionBtn.getAttribute('data-action');
                if (action === 'tawar-balik') {
                    openTawarBalikModal(card);
                } else if (action === 'lihat-detail') {
                    openDetailModal(card);
                }
            });

            if (inputNominalTB) {
                inputNominalTB.addEventListener('input', function() {
                    const num = parseNominalDigitsTB(this.value);
                    this.value = num > 0 ? formatAngkaTB(num) : '';
                    validateSellerCounterTB(true);
                });
            }

            if (btnTBRound) {
                btnTBRound.addEventListener('click', function() {
                    const target = parseInt(this.dataset.target || '0', 10);
                    if (target > 0 && inputNominalTB) {
                        inputNominalTB.value = formatAngkaTB(target);
                        validateSellerCounterTB(true);
                    }
                });
            }

            document.querySelectorAll('[data-tb-preset="mid"]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    if (!activeTBBounds.canCounter || !inputNominalTB) return;
                    inputNominalTB.value = formatAngkaTB(activeTBBounds.suggested);
                    validateSellerCounterTB(true);
                });
            });

            document.querySelectorAll('[data-tb-bump]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    if (!activeTBBounds.canCounter || !inputNominalTB) return;
                    const bump = parseInt(this.getAttribute('data-tb-bump') || '0', 10);
                    const base = parseNominalDigitsTB(inputNominalTB.value) || activeTBBounds.maxAllowed;
                    const snapped = Math.round((base + bump) / activeTBBounds.step) * activeTBBounds.step;
                    const clamped = Math.min(activeTBBounds.maxAllowed, Math.max(activeTBBounds.minAllowed, snapped));
                    inputNominalTB.value = formatAngkaTB(clamped);
                    validateSellerCounterTB(true);
                });
            });

            // Validasi Client-side sebelum Submit Form Tawar Balik ke Backend PHP
            if (formTawarBalik) {
                formTawarBalik.addEventListener('submit', function(e) {
                    if (!activeCardEl || !inputNominalTB) {
                        e.preventDefault();
                        return;
                    }

                    const check = validateSellerCounterTB(true);
                    if (!check.valid) {
                        e.preventDefault();
                        inputNominalTB.focus();
                        return;
                    }

                    inputNominalTB.value = String(check.nominal);
                    if (submitBtnTB) {
                        submitBtnTB.disabled = true;
                    }
                });
            }

            // Tutup Modal Tawar Balik & Detail (Tombol & Backdrop)
            document.querySelectorAll('[data-close-tawar-balik]').forEach(function(btn) {
                btn.addEventListener('click', closeTawarBalikModal);
            });

            document.querySelectorAll('[data-close-detail-nego]').forEach(function(btn) {
                btn.addEventListener('click', closeDetailModal);
            });

            if (detailTriggerTB) {
                detailTriggerTB.addEventListener('click', function() {
                    const targetCard = activeCardEl;
                    closeDetailModal();
                    if (targetCard) openTawarBalikModal(targetCard);
                });
            }

            if (modalTawarBalik) {
                modalTawarBalik.addEventListener('click', function(e) {
                    if (e.target === modalTawarBalik) closeTawarBalikModal();
                });
            }

            if (modalDetail) {
                modalDetail.addEventListener('click', function(e) {
                    if (e.target === modalDetail) closeDetailModal();
                });
            }

            document.querySelectorAll('[data-demo-toast]').forEach(function(el) {
                el.addEventListener('click', function() {
                    const msg = el.getAttribute('data-demo-toast');
                    if (msg) showToast(msg, 'info');
                });
            });

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }

            if (cards.length > 0) {
                render();
            }
        })();
    </script>
</body>

</html>