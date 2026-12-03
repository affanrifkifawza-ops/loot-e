<?php
// form_barter.php - Halaman Pengajuan Barter (Terintegrasi Database MySQL PDO)
require_once "auth.php";

$requestedId = isset($_GET['id']) && is_numeric($_GET['id'])
    ? (int)$_GET['id']
    : (isset($_POST['id_produk_diincar']) && is_numeric($_POST['id_produk_diincar']) ? (int)$_POST['id_produk_diincar'] : 0);

if (!isLoggedIn()) {
    $redirectTarget = 'form_barter.php' . ($requestedId > 0 ? '?id=' . $requestedId : '');
    header('Location: login.php?redirect=' . urlencode($redirectTarget));
    exit;
}

$db = getDbConnection();
$userId = (int)$_SESSION['user_id'];

// Sinkronkan data pengguna terbaru dari database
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
$navActivePage = 'barter';

// CSRF Token khusus form barter
if (empty($_SESSION['csrf_form_barter'])) {
    $_SESSION['csrf_form_barter'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_form_barter'];

// Ambil flash message & old input (PRG pattern)
$flash = null;
$oldInput = [];
if (!empty($_SESSION['form_barter_flash']) && is_array($_SESSION['form_barter_flash'])) {
    $flash = $_SESSION['form_barter_flash'];
    $oldInput = is_array($flash['old'] ?? null) ? $flash['old'] : [];
    unset($_SESSION['form_barter_flash']);
}

function ekstrakGaransiBarter(?string $rawDeskripsi, string $kondisi): string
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

function ekstrakKotaPenjual(?string $rawAlamat): string
{
    $parsed = parseAlamatPengguna($rawAlamat);
    if (is_array($parsed)) {
        $kota = trim((string)($parsed['kota'] ?? ''));
        if ($kota !== '') {
            return $kota;
        }
        $provinsi = trim((string)($parsed['provinsi'] ?? ''));
        if ($provinsi !== '') {
            return $provinsi;
        }
    }

    return 'Indonesia';
}

function ringkasNamaProduk(string $nama, int $maxLen = 34): string
{
    $clean = trim($nama);
    if (mb_strlen($clean) <= $maxLen) {
        return $clean;
    }
    return rtrim(mb_substr($clean, 0, $maxLen - 3)) . '...';
}

// POST Handler: Simpan Pengajuan Barter ke `barter` & `riwayat_barter`
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken     = (string)($_POST['csrf_token'] ?? '');
    $targetIdPost    = isset($_POST['id_produk_diincar']) && is_numeric($_POST['id_produk_diincar']) ? (int)$_POST['id_produk_diincar'] : 0;
    $offeredIdPost   = isset($_POST['id_produk_ditawarkan']) && is_numeric($_POST['id_produk_ditawarkan']) ? (int)$_POST['id_produk_ditawarkan'] : 0;
    $tipePenyesuaian = (string)($_POST['tipe_penyesuaian'] ?? 'murni');
    $nominalRaw      = preg_replace('/[^\d]/', '', (string)($_POST['nominal_tambahan'] ?? ''));
    $nominalTambahan = $tipePenyesuaian === 'tambah_uang' && $nominalRaw !== '' ? (int)$nominalRaw : 0;
    $catatanPenjual  = trim((string)($_POST['catatan_penjual'] ?? ''));

    $redirectSelf = 'form_barter.php' . ($targetIdPost > 0 ? '?id=' . $targetIdPost : '');
    $oldPayload = [
        'id_produk_ditawarkan' => $offeredIdPost,
        'tipe_penyesuaian'     => in_array($tipePenyesuaian, ['murni', 'tambah_uang'], true) ? $tipePenyesuaian : 'tambah_uang',
        'nominal_tambahan'     => $nominalTambahan,
        'catatan_penjual'      => mb_substr($catatanPenjual, 0, 300),
    ];

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    if ($targetIdPost <= 0) {
        header('Location: search.php?barter=1');
        exit;
    }

    if ($offeredIdPost <= 0) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Pilih minimal satu barang dari Katalog Saya sebelum mengirim permintaan barter.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    if (!in_array($tipePenyesuaian, ['murni', 'tambah_uang'], true)) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Opsi penyesuaian nilai barter tidak valid.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    if ($tipePenyesuaian === 'tambah_uang' && ($nominalTambahan < 1000 || $nominalTambahan > 2000000000)) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Nominal tambahan uang minimal Rp 1.000. Jika tidak ingin menambahkan uang, pilih opsi Hanya Tukar Barang.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    if (mb_strlen($catatanPenjual) > 300) {
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => 'Catatan untuk penjual maksimal 300 karakter.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }

    try {
        $db->beginTransaction();

        // Kunci dan validasi produk yang diincar
        $stmtTargetLock = $db->prepare("
            SELECT id, id_penjual, nama_produk, harga, stok, status_produk, bisa_barter
            FROM produk
            WHERE id = ?
            FOR UPDATE
        ");
        $stmtTargetLock->execute([$targetIdPost]);
        $targetLock = $stmtTargetLock->fetch();

        if (!$targetLock) {
            throw new RuntimeException('Produk yang ingin dibarter tidak ditemukan.');
        }

        // BR-01: Anti Self-Transaction
        if ((int)$targetLock['id_penjual'] === $userId) {
            throw new RuntimeException('Kamu tidak dapat mengajukan barter pada produk milik sendiri (BR-01).');
        }

        if ((int)$targetLock['bisa_barter'] !== 1) {
            throw new RuntimeException('Produk ini tidak mengaktifkan fitur barter.');
        }

        if ((string)$targetLock['status_produk'] !== 'tersedia' || (int)$targetLock['stok'] <= 0) {
            throw new RuntimeException('Produk yang diincar sedang tidak tersedia atau stok sudah habis.');
        }

        // Kunci dan validasi barang milik pembeli yang ditawarkan
        $stmtOfferLock = $db->prepare("
            SELECT id, id_penjual, nama_produk, harga, stok, status_produk
            FROM produk
            WHERE id = ?
            FOR UPDATE
        ");
        $stmtOfferLock->execute([$offeredIdPost]);
        $offerLock = $stmtOfferLock->fetch();

        if (!$offerLock || (int)$offerLock['id_penjual'] !== $userId) {
            throw new RuntimeException('Barang yang kamu tawarkan tidak ditemukan di Katalog Saya.');
        }

        if ((int)$offerLock['id'] === (int)$targetLock['id']) {
            throw new RuntimeException('Barang yang ditawarkan tidak boleh sama dengan produk yang diincar.');
        }

        if ((string)$offerLock['status_produk'] !== 'tersedia' || (int)$offerLock['stok'] <= 0) {
            throw new RuntimeException('Barang yang kamu tawarkan sedang tidak tersedia atau stoknya habis.');
        }

        // Cegah duplikasi sesi barter aktif untuk produk diincar yang sama
        $stmtActiveBarter = $db->prepare("
            SELECT id
            FROM barter
            WHERE id_pembeli = ?
              AND id_produk_diincar = ?
              AND status IN ('pending', 'counter_offer')
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmtActiveBarter->execute([$userId, $targetIdPost]);
        $existingActiveId = $stmtActiveBarter->fetchColumn();
        if ($existingActiveId) {
            $db->rollBack();
            header('Location: status_barter.php?id=' . (int)$existingActiveId);
            exit;
        }

        // Cek cooldown 30 menit & aturan kenaikan tawaran pasca 'ditolak' (PRD Bagian 5)
        // Hitung selisih waktu langsung di MySQL agar bebas perbedaan timezone PHP vs MySQL
        $stmtRejected = $db->prepare("
            SELECT TIMESTAMPDIFF(SECOND, b.updated_at, NOW()) AS elapsed_detik,
                   b.id_produk_ditawarkan,
                   (
                       SELECT rb.tambah_dana
                       FROM riwayat_barter rb
                       WHERE rb.id_barter = b.id AND rb.pengirim_tawaran = 'pembeli'
                       ORDER BY rb.waktu DESC, rb.id DESC
                       LIMIT 1
                   ) AS last_buyer_dana
            FROM barter b
            WHERE b.id_pembeli = ?
              AND b.id_produk_diincar = ?
              AND b.status = 'ditolak'
            ORDER BY b.updated_at DESC, b.id DESC
            LIMIT 1
        ");
        $stmtRejected->execute([$userId, $targetIdPost]);
        $rejectedRow = $stmtRejected->fetch();
        if ($rejectedRow) {
            $elapsedSec = max(0, (int)($rejectedRow['elapsed_detik'] ?? 1800));
            $sisaDetik  = min(1800, max(0, 1800 - $elapsedSec));
            if ($sisaDetik > 0) {
                $sisaMenit = max(1, min(30, (int)ceil($sisaDetik / 60)));
                throw new RuntimeException('Pengajuan barter sebelumnya baru ditolak. Tunggu ' . $sisaMenit . ' menit lagi sebelum mengajukan barter ulang.');
            }
            $lastBuyerDana = (int)($rejectedRow['last_buyer_dana'] ?? 0);
            if ((int)$rejectedRow['id_produk_ditawarkan'] === $offeredIdPost && $nominalTambahan <= $lastBuyerDana) {
                throw new RuntimeException('Penawaran barter ulang dengan barang yang sama wajib menaikkan tambahan uang di atas Rp ' . number_format($lastBuyerDana, 0, ',', '.') . ', atau ganti dengan barang tukaran lain.');
            }
        }

        // Simpan pengajuan barter baru (tanpa memotong stok sampai deal - BR-02)
        $stmtInsertBarter = $db->prepare("
            INSERT INTO barter (
                id_pembeli,
                id_produk_diincar,
                id_produk_ditawarkan,
                kuantitas_diincar,
                tambah_dana_deal,
                status,
                batas_waktu
            ) VALUES (?, ?, ?, 1, 0, 'pending', DATE_ADD(NOW(), INTERVAL 24 HOUR))
        ");
        $stmtInsertBarter->execute([$userId, $targetIdPost, $offeredIdPost]);
        $barterId = (int)$db->lastInsertId();

        $stmtInsertRiwayat = $db->prepare("
            INSERT INTO riwayat_barter (id_barter, pengirim_tawaran, tambah_dana)
            VALUES (?, 'pembeli', ?)
        ");
        $stmtInsertRiwayat->execute([$barterId, $nominalTambahan]);

        $db->commit();

        $_SESSION['barter_flash'] = ['message' => 'Pengajuan barter berhasil dikirim ke penjual.'];
        header('Location: status_barter.php?id=' . $barterId);
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['form_barter_flash'] = [
            'type'    => 'error',
            'message' => $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Gagal mengirim permintaan barter. Silakan coba lagi.',
            'old'     => $oldPayload,
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }
}

// Ambil produk target yang ingin didapatkan berdasarkan ?id=
if ($requestedId <= 0) {
    header('Location: search.php?barter=1');
    exit;
}

$stmtTarget = $db->prepare("
    SELECT p.id, p.id_penjual, p.nama_produk, p.foto, p.harga, p.stok, p.kondisi,
           p.deskripsi, p.bisa_barter, p.status_produk,
           k.nama_kategori,
           u.nama AS nama_penjual, u.alamat AS alamat_penjual,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS foto_galeri
    FROM produk p
    INNER JOIN kategori k ON k.id = p.id_kategori
    INNER JOIN pengguna u ON u.id = p.id_penjual
    WHERE p.id = ?
    LIMIT 1
");
$stmtTarget->execute([$requestedId]);
$targetRow = $stmtTarget->fetch();

if (!$targetRow) {
    $_SESSION['checkout_flash'] = ['message' => 'Produk yang ingin dibarter tidak ditemukan.'];
    header('Location: search.php?barter=1');
    exit;
}

$returnDetailUrl = 'detail_produk.php?id=' . (int)$targetRow['id'];

// Guard BR-01 & Ketersediaan Produk Target
if ((int)$targetRow['id_penjual'] === $userId) {
    $_SESSION['checkout_flash'] = ['message' => 'Anda tidak dapat mengajukan barter pada produk milik sendiri (BR-01).'];
    header('Location: ' . $returnDetailUrl);
    exit;
}

if ((int)$targetRow['bisa_barter'] !== 1) {
    $_SESSION['checkout_flash'] = ['message' => 'Produk ini tidak mengaktifkan fitur barter.'];
    header('Location: ' . $returnDetailUrl);
    exit;
}

if ((string)$targetRow['status_produk'] !== 'tersedia' || (int)$targetRow['stok'] <= 0) {
    $_SESSION['checkout_flash'] = ['message' => 'Produk sedang tidak tersedia atau stok habis.'];
    header('Location: ' . $returnDetailUrl);
    exit;
}

$targetFoto = !empty($targetRow['foto']) ? (string)$targetRow['foto'] : (string)($targetRow['foto_galeri'] ?? '');
$targetKondisi = (string)$targetRow['kondisi'];

$targetProduk = [
    'id'           => (int)$targetRow['id'],
    'kode_listing' => '#LT-' . str_pad((string)$targetRow['id'], 6, '0', STR_PAD_LEFT),
    'nama_produk'  => (string)$targetRow['nama_produk'],
    'nama_singkat' => ringkasNamaProduk((string)$targetRow['nama_produk']),
    'kategori'     => (string)$targetRow['nama_kategori'],
    'kondisi'      => $targetKondisi,
    'garansi'      => ekstrakGaransiBarter($targetRow['deskripsi'] ?? null, $targetKondisi),
    'toko'         => (string)$targetRow['nama_penjual'],
    'kota'         => ekstrakKotaPenjual($targetRow['alamat_penjual'] ?? null),
    'harga'        => (int)$targetRow['harga'],
    'foto'         => $targetFoto,
];

// Ambil daftar barang milik user yang tersedia di Katalog Saya
$stmtKatalog = $db->prepare("
    SELECT p.id, p.nama_produk, p.foto, p.harga, p.stok, p.kondisi,
           k.nama_kategori,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS foto_galeri
    FROM produk p
    INNER JOIN kategori k ON k.id = p.id_kategori
    WHERE p.id_penjual = ?
      AND p.status_produk = 'tersedia'
      AND p.stok > 0
      AND p.id <> ?
    ORDER BY p.created_at DESC, p.id DESC
");
$stmtKatalog->execute([$userId, $targetProduk['id']]);
$rawKatalog = $stmtKatalog->fetchAll();

$katalogSaya = [];
foreach ($rawKatalog as $row) {
    $fotoItem = !empty($row['foto']) ? (string)$row['foto'] : (string)($row['foto_galeri'] ?? '');
    $kondisiItem = (string)$row['kondisi'];
    $kategoriItem = (string)$row['nama_kategori'];
    $katalogSaya[] = [
        'id'              => (int)$row['id'],
        'nama_produk'     => (string)$row['nama_produk'],
        'nama_singkat'    => ringkasNamaProduk((string)$row['nama_produk']),
        'kategori'        => $kategoriItem,
        'icon'            => kategoriIcon($kategoriItem),
        'kondisi'         => $kondisiItem,
        'kondisi_classes' => kondisiBadgeClasses($kondisiItem),
        'status_label'    => 'Tersedia di Katalog',
        'estimasi'        => (int)$row['harga'],
        'foto'            => $fotoItem,
    ];
}

// Tentukan barang terpilih awal (utamakan old input bila ada setelah validasi error)
$selectedItem = $katalogSaya[0] ?? null;
if (!empty($oldInput['id_produk_ditawarkan'])) {
    foreach ($katalogSaya as $item) {
        if ((int)$item['id'] === (int)$oldInput['id_produk_ditawarkan']) {
            $selectedItem = $item;
            break;
        }
    }
}

$biayaLayananEscrow = 5000;
$selectedEstimasi = $selectedItem ? (int)$selectedItem['estimasi'] : 0;
$saranSelisihAwal = max(0, $targetProduk['harga'] - $selectedEstimasi);

$initialTipe = isset($oldInput['tipe_penyesuaian'])
    ? (string)$oldInput['tipe_penyesuaian']
    : ($saranSelisihAwal > 0 ? 'tambah_uang' : 'murni');

$initialNominal = array_key_exists('nominal_tambahan', $oldInput)
    ? (int)$oldInput['nominal_tambahan']
    : ($initialTipe === 'tambah_uang' ? $saranSelisihAwal : 0);

$defaultCatatan = isset($oldInput['catatan_penjual']) ? (string)$oldInput['catatan_penjual'] : '';
$totalPenawaranAwal = $selectedEstimasi + ($initialTipe === 'tambah_uang' ? $initialNominal : 0);

// Cek apakah pembeli sedang dalam masa jeda 30 menit pasca barter ditolak pada produk ini
$cooldownBarterMenit = 0;
$stmtCooldownInfo = $db->prepare("
    SELECT TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS elapsed_detik
    FROM barter
    WHERE id_pembeli = ?
      AND id_produk_diincar = ?
      AND status = 'ditolak'
    ORDER BY updated_at DESC, id DESC
    LIMIT 1
");
$stmtCooldownInfo->execute([$userId, $targetProduk['id']]);
$elapsedCol = $stmtCooldownInfo->fetchColumn();
if ($elapsedCol !== false) {
    $elapsedSec = max(0, (int)$elapsedCol);
    $sisaDetik  = min(1800, max(0, 1800 - $elapsedSec));
    if ($sisaDetik > 0) {
        $cooldownBarterMenit = max(1, min(30, (int)ceil($sisaDetik / 60)));
    }
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Ajukan Barter | Loot-E</title>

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
        button:not(:disabled),
        label[for],
        label:has(input[type="radio"]) {
            cursor: pointer;
        }

        button:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        textarea:focus-visible,
        label:has(input[type="radio"]:focus-visible) {
            outline: 2px solid var(--brand-dark);
            outline-offset: 2px;
        }

        dialog::backdrop {
            background: rgba(39, 39, 39, 0.56);
        }

        .barter-radio {
            appearance: none;
            -webkit-appearance: none;
            width: 18px;
            height: 18px;
            border-radius: 9999px;
            border: 1.5px solid #9CA3AF;
            background-color: #FFFFFF;
            display: inline-grid;
            place-content: center;
            flex-shrink: 0;
            transition: border-color 0.15s ease, background-color 0.15s ease;
        }

        .barter-radio::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 9999px;
            background-color: #FFFFFF;
            transform: scale(0);
            transition: transform 0.12s ease;
        }

        .barter-radio:checked {
            border-color: #272727;
            background-color: #272727;
        }

        .barter-radio:checked::before {
            transform: scale(1);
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

<body class="bg-[#F4F5F7] font-sans text-[#272727] antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-7 sm:py-9">

        <!-- Judul Halaman -->
        <header class="mb-6">
            <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-tight">
                Ajukan Barter
            </h1>
            <p class="text-xs sm:text-sm text-gray-600 mt-1.5">
                Tukarkan barang milikmu dengan produk yang kamu inginkan dengan jaminan escrow penuh.
            </p>
        </header>

        <?php if ($flash && !empty($flash['message'])): ?>
            <div role="alert" class="mb-5 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-sm text-xs sm:text-sm font-medium flex items-start gap-2.5">
                <i class="ph-fill ph-warning-circle text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                <span><?= htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php elseif ($cooldownBarterMenit > 0): ?>
            <div role="status" class="mb-5 bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded-sm text-xs sm:text-sm font-medium flex items-start gap-2.5">
                <i class="ph-fill ph-clock text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                <span>Pengajuan barter sebelumnya untuk produk ini baru ditolak. Tunggu <?= (int)$cooldownBarterMenit ?> menit lagi sebelum mengirim pengajuan barter baru.</span>
            </div>
        <?php endif; ?>

        <!-- Section 1: Barang yang Ingin Kamu Dapatkan -->
        <section aria-labelledby="heading-target-product" class="bg-white border border-gray-200/90 shadow-2xs mb-5">
            <div class="px-5 sm:px-6 py-3.5 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="w-4 h-4 rounded-full bg-[#FEF3C7] text-[#B45309] inline-flex items-center justify-center shrink-0" aria-hidden="true">
                        <i class="ph-fill ph-target text-xs"></i>
                    </span>
                    <h2 id="heading-target-product" class="text-[11px] font-bold uppercase tracking-wider text-gray-600">
                        Barang yang Ingin Kamu Dapatkan
                    </h2>
                </div>
                <span class="text-[11px] font-medium text-gray-600">
                    ID Listing: <strong class="font-semibold text-[#272727]"><?= htmlspecialchars($targetProduk['kode_listing'], ENT_QUOTES, 'UTF-8') ?></strong>
                </span>
            </div>

            <div class="px-5 sm:px-6 py-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="flex items-start sm:items-center gap-4 min-w-0">
                    <div class="w-20 h-20 sm:w-[88px] sm:h-[88px] bg-[#F1F2F4] border border-gray-300 rounded-sm shrink-0 flex items-center justify-center overflow-hidden">
                        <?php if ($targetProduk['foto'] !== ''): ?>
                            <img src="<?= htmlspecialchars($targetProduk['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                alt="<?= htmlspecialchars($targetProduk['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                width="88" height="88"
                                class="w-full h-full object-contain" />
                        <?php else: ?>
                            <i class="ph <?= htmlspecialchars(kategoriIcon($targetProduk['kategori']), ENT_QUOTES, 'UTF-8') ?> text-3xl text-gray-500" aria-hidden="true"></i>
                        <?php endif; ?>
                    </div>

                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses($targetProduk['kondisi']), ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($targetProduk['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-[3px] bg-[#272727] text-brand-yellow border border-[#272727] text-[10px] font-semibold leading-tight">
                                <i class="ph-fill ph-shield-check text-[11px] shrink-0" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($targetProduk['garansi'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                        </div>

                        <h3 class="text-sm sm:text-base font-bold text-[#272727] mt-1.5 leading-snug">
                            <?= htmlspecialchars($targetProduk['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                        </h3>

                        <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-600">
                            <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                                <i class="ph ph-storefront text-sm text-gray-600" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($targetProduk['toko'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                            <span class="text-gray-400" aria-hidden="true">&bull;</span>
                            <span class="inline-flex items-center gap-1 text-gray-600">
                                <i class="ph ph-map-pin text-sm text-gray-500" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($targetProduk['kota'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                        </div>

                        <div class="mt-1.5 inline-flex items-center gap-1.5 text-[11px] font-semibold text-[#272727]">
                            <i class="ph-fill ph-shield-check text-[#D97706] text-sm" aria-hidden="true"></i>
                            <span>Rekber Proteksi Loot-E</span>
                        </div>
                    </div>
                </div>

                <div class="sm:text-right shrink-0 border-t sm:border-t-0 border-gray-100 pt-3 sm:pt-0">
                    <p class="text-[11px] font-medium text-gray-600">Harga Asli Produk</p>
                    <p class="text-xl sm:text-[22px] font-extrabold text-[#272727] tracking-tight mt-0.5 tabular-nums">
                        <?= htmlspecialchars(formatRupiah($targetProduk['harga']), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-[11px] text-gray-600 mt-0.5">Belum termasuk ongkir</p>
                </div>
            </div>
        </section>

        <!-- Form Utama: 2 Kolom (Kiri 8 kolom, Kanan 4 kolom) -->
        <form id="form-ajukan-barter"
            method="POST"
            action="form_barter.php?id=<?= (int)$targetProduk['id'] ?>"
            novalidate
            class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="id_produk_diincar" value="<?= (int)$targetProduk['id'] ?>" />
            <input type="hidden" id="input-id-produk-ditawarkan" name="id_produk_ditawarkan" value="<?= $selectedItem ? (int)$selectedItem['id'] : '' ?>" />

            <!-- Kolom Kiri: Langkah 1, 2, 3 -->
            <div class="lg:col-span-8 space-y-5">

                <!-- Kartu 1: Barang yang Akan Kamu Tukarkan -->
                <section aria-labelledby="heading-step-1" class="bg-white border border-gray-200/90 p-5 sm:p-6 shadow-2xs">
                    <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <span class="w-5 h-5 rounded-full bg-[#272727] text-white text-[11px] font-bold inline-flex items-center justify-center shrink-0" aria-hidden="true">1</span>
                                <h2 id="heading-step-1" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Barang yang Akan Kamu Tukarkan
                                </h2>
                            </div>
                            <p class="text-xs text-gray-600 mt-1">
                                Pilih barang milikmu dari Katalog Saya untuk ditawarkan kepada penjual.
                            </p>
                        </div>

                        <span id="badge-selected-count" class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight bg-gray-100 text-gray-700 border border-gray-200/80 rounded-[3px] shrink-0">
                            <?= $selectedItem ? '1 Barang Dipilih' : 'Belum Dipilih' ?>
                        </span>
                    </div>

                    <!-- Pesan Error Validasi Barang (Hidden by default) -->
                    <div id="error-selected-item" role="alert" class="hidden mb-3 bg-red-50 border border-red-200 text-red-800 px-3.5 py-2.5 rounded-sm text-xs font-medium flex items-center gap-2">
                        <i class="ph-fill ph-warning-circle text-sm shrink-0" aria-hidden="true"></i>
                        <span>Pilih minimal satu barang dari katalogmu sebelum mengirim permintaan barter.</span>
                    </div>

                    <!-- State: Barang Terpilih -->
                    <div id="selected-item-card" class="<?= $selectedItem ? '' : 'hidden ' ?>border border-[#FACC15] bg-[#FFFDF2] p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div class="flex items-start sm:items-center gap-3.5 min-w-0">
                            <div id="selected-item-thumb" class="w-16 h-16 bg-white border border-gray-200 rounded-sm shrink-0 flex items-center justify-center overflow-hidden">
                                <?php if ($selectedItem && $selectedItem['foto'] !== ''): ?>
                                    <img src="<?= htmlspecialchars($selectedItem['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($selectedItem['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                        width="64" height="64"
                                        class="w-full h-full object-contain" />
                                <?php else: ?>
                                    <i class="ph <?= htmlspecialchars($selectedItem ? $selectedItem['icon'] : 'ph-package', ENT_QUOTES, 'UTF-8') ?> text-2xl text-gray-500" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>

                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span id="selected-item-kondisi" class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars($selectedItem ? $selectedItem['kondisi_classes'] : kondisiBadgeClasses('Bekas'), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($selectedItem ? $selectedItem['kondisi'] : '-', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span id="selected-item-status" class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight bg-[#FFF8E1] text-[#92400E] border border-amber-200/70">
                                        <?= htmlspecialchars($selectedItem ? $selectedItem['status_label'] : 'Tersedia di Katalog', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>

                                <h3 id="selected-item-name" class="text-sm font-bold text-[#272727] mt-1.5 leading-snug">
                                    <?= htmlspecialchars($selectedItem ? $selectedItem['nama_produk'] : '', ENT_QUOTES, 'UTF-8') ?>
                                </h3>

                                <p class="text-xs text-gray-600 mt-0.5">
                                    Estimasi Nilai Pasar:
                                    <strong id="selected-item-price" class="font-bold text-[#272727] tabular-nums">
                                        <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>
                                    </strong>
                                </p>
                            </div>
                        </div>

                        <div class="flex sm:flex-col items-center sm:items-end gap-2 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-amber-200/70">
                            <button type="button" id="btn-ganti-barang"
                                class="inline-flex items-center justify-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-[#272727] bg-white border border-gray-300 rounded-sm hover:bg-gray-50 active:scale-[0.98] transition min-h-[38px]">
                                <i class="ph ph-arrows-clockwise text-sm" aria-hidden="true"></i>
                                <span>Ganti Barang</span>
                            </button>

                            <button type="button" id="btn-kosongkan-barang"
                                class="inline-flex items-center justify-center gap-1 px-2 py-1 text-[11px] font-medium text-gray-600 hover:text-red-700 transition min-h-[32px]">
                                <i class="ph ph-trash text-xs" aria-hidden="true"></i>
                                <span>Kosongkan</span>
                            </button>
                        </div>
                    </div>

                    <!-- State: Empty (Belum Ada Barang Dipilih) -->
                    <div id="empty-item-card" class="<?= $selectedItem ? 'hidden ' : '' ?>border border-dashed border-gray-300 bg-[#FAFAFA] p-6 text-center">
                        <div class="w-10 h-10 mx-auto rounded-full bg-gray-100 text-gray-600 flex items-center justify-center mb-2.5" aria-hidden="true">
                            <i class="ph ph-package text-xl"></i>
                        </div>
                        <p class="text-sm font-bold text-[#272727]">
                            <?= empty($katalogSaya) ? 'Katalog produkmu masih kosong' : 'Belum ada barang yang dipilih' ?>
                        </p>
                        <p class="text-xs text-gray-600 mt-1 max-w-sm mx-auto">
                            <?php if (empty($katalogSaya)): ?>
                                <?= $currentUser['is_verified'] === 1
                                    ? 'Unggah minimal satu produk aktif ke Katalog Saya terlebih dahulu untuk mengajukan barter.'
                                    : 'Verifikasi akun sebagai seller dan unggah produk ke Katalog Saya terlebih dahulu untuk mengajukan barter.' ?>
                            <?php else: ?>
                                Pilih salah satu produk aktif dari Katalog Saya untuk ditawarkan dalam transaksi barter ini.
                            <?php endif; ?>
                        </p>
                        <?php if (empty($katalogSaya)): ?>
                            <a href="<?= $currentUser['is_verified'] === 1 ? 'upload_produk.php' : 'verifikasi_akun.php' ?>"
                                id="btn-pilih-dari-katalog"
                                class="mt-3.5 inline-flex items-center justify-center gap-1.5 px-4 py-2.5 text-xs font-bold text-[#272727] bg-brand-yellow hover:bg-[#eab308] active:scale-[0.98] rounded-sm transition min-h-[40px]">
                                <i class="ph-bold ph-plus text-sm" aria-hidden="true"></i>
                                <span><?= $currentUser['is_verified'] === 1 ? 'Upload Produk ke Katalog' : 'Verifikasi Akun Seller' ?></span>
                            </a>
                        <?php else: ?>
                            <button type="button" id="btn-pilih-dari-katalog"
                                class="mt-3.5 inline-flex items-center justify-center gap-1.5 px-4 py-2.5 text-xs font-bold text-[#272727] bg-brand-yellow hover:bg-[#eab308] active:scale-[0.98] rounded-sm transition min-h-[40px]">
                                <i class="ph-bold ph-plus text-sm" aria-hidden="true"></i>
                                <span>Pilih Barang dari Katalog</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Kartu 2: Penyesuaian Nilai Barter (Tambahan Uang) -->
                <section aria-labelledby="heading-step-2" class="bg-white border border-gray-200/90 p-5 sm:p-6 shadow-2xs">
                    <div class="mb-4">
                        <div class="flex items-center gap-2.5">
                            <span class="w-5 h-5 rounded-full bg-[#272727] text-white text-[11px] font-bold inline-flex items-center justify-center shrink-0" aria-hidden="true">2</span>
                            <h2 id="heading-step-2" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                Penyesuaian Nilai Barter (Tambahan Uang)
                            </h2>
                        </div>
                        <p class="text-xs text-gray-600 mt-1">
                            Jika nilai barang yang kamu tawarkan lebih rendah, kamu dapat menawarkan uang tambahan untuk menyamakan penawaran.
                        </p>
                    </div>

                    <fieldset class="space-y-3">
                        <legend class="sr-only">Pilihan penyesuaian nilai barter</legend>

                        <!-- Opsi 1: Hanya Tukar Barang -->
                        <div id="option-card-murni" class="border <?= $initialTipe === 'murni' ? 'border-[#FACC15] bg-[#FFFDF2]' : 'border-gray-200 bg-white' ?> p-4 transition-colors">
                            <label for="opsi-tukar-murni" class="flex items-start gap-3">
                                <input type="radio" id="opsi-tukar-murni" name="tipe_penyesuaian" value="murni" <?= $initialTipe === 'murni' ? 'checked' : '' ?> class="barter-radio mt-0.5" />
                                <span class="block">
                                    <span class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                                        Hanya Tukar Barang (Tanpa Tambahan Uang)
                                    </span>
                                    <span class="block text-xs text-gray-600 mt-0.5">
                                        Tukar murni 1:1 tanpa kompensasi saldo rupiah.
                                    </span>
                                </span>
                            </label>
                        </div>

                        <!-- Opsi 2: Saya Bersedia Menambahkan Uang -->
                        <div id="option-card-tambah" class="border <?= $initialTipe === 'tambah_uang' ? 'border-[#FACC15] bg-[#FFFDF2]' : 'border-gray-200 bg-white' ?> p-4 transition-colors">
                            <div class="flex items-start justify-between gap-3">
                                <label for="opsi-tambah-uang" class="flex items-start gap-3 flex-1">
                                    <input type="radio" id="opsi-tambah-uang" name="tipe_penyesuaian" value="tambah_uang" <?= $initialTipe === 'tambah_uang' ? 'checked' : '' ?> class="barter-radio mt-0.5" />
                                    <span class="block">
                                        <span class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                                            Saya Bersedia Menambahkan Uang
                                        </span>
                                        <span class="block text-xs text-gray-600 mt-0.5">
                                            Tambahkan saldo tunai via Rekber Proteksi Loot-E untuk menutup selisih harga.
                                        </span>
                                    </span>
                                </label>
                                <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight bg-[#FFF8E1] text-[#92400E] border border-amber-200/70 rounded-[3px] shrink-0">
                                    Rekomendasi
                                </span>
                            </div>

                            <!-- Input Nominal Tambahan -->
                            <div id="nominal-input-wrapper" class="<?= $initialTipe === 'tambah_uang' ? '' : 'hidden ' ?>pl-0 sm:pl-[30px] mt-3.5">
                                <label for="input-nominal-tambahan" class="block text-[11px] font-semibold text-gray-700 mb-1.5">
                                    Nominal Tambahan (Rp)
                                </label>
                                <div class="flex items-center max-w-sm bg-white border border-gray-300 rounded-sm focus-within:border-[#272727] focus-within:ring-2 focus-within:ring-brand-yellow/40 transition">
                                    <span class="pl-3 pr-2 text-xs font-bold text-gray-600 select-none" aria-hidden="true">Rp</span>
                                    <input type="text"
                                        id="input-nominal-tambahan"
                                        name="nominal_tambahan"
                                        inputmode="numeric"
                                        autocomplete="off"
                                        value="<?= $initialNominal > 0 ? number_format($initialNominal, 0, ',', '.') : '' ?>"
                                        aria-describedby="hint-saran-selisih"
                                        class="w-full py-2.5 pr-3 text-sm font-bold text-[#272727] bg-transparent focus:outline-none tabular-nums" />
                                </div>
                                <p id="error-nominal-tambahan" role="alert" class="hidden mt-1.5 text-[11px] font-semibold text-red-700">
                                    Masukkan nominal tambahan minimal Rp 1.000, atau pilih opsi Hanya Tukar Barang.
                                </p>
                                <p id="hint-saran-selisih" class="mt-2 flex flex-wrap items-center gap-1.5 text-[11px] text-gray-600">
                                    <i class="ph ph-info text-xs text-gray-600 shrink-0" aria-hidden="true"></i>
                                    <span>
                                        Saran selisih sistem:
                                        <button type="button" id="btn-terapkan-saran" class="font-bold text-[#272727] hover:underline">
                                            <?= htmlspecialchars(formatRupiah($saranSelisihAwal), ENT_QUOTES, 'UTF-8') ?>
                                        </button>
                                        <span id="hint-saran-detail">(Listing <?= htmlspecialchars(formatRupiah($targetProduk['harga']), ENT_QUOTES, 'UTF-8') ?> - <?= htmlspecialchars($selectedItem ? $selectedItem['kategori'] : 'Barang', ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>)</span>
                                    </span>
                                </p>
                            </div>
                        </div>
                    </fieldset>
                </section>

                <!-- Kartu 3: Catatan untuk Penjual (Opsional) -->
                <section aria-labelledby="heading-step-3" class="bg-white border border-gray-200/90 p-5 sm:p-6 shadow-2xs">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-3">
                        <div>
                            <div class="flex items-center gap-2.5">
                                <span class="w-5 h-5 rounded-full bg-[#272727] text-white text-[11px] font-bold inline-flex items-center justify-center shrink-0" aria-hidden="true">3</span>
                                <label id="heading-step-3" for="catatan-penjual" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Catatan untuk Penjual (Opsional)
                                </label>
                            </div>
                            <p class="text-xs text-gray-600 mt-1">
                                Jelaskan detail fisik barang milikmu, masa garansi sisa, atau waktu pengiriman yang kamu harapkan.
                            </p>
                        </div>

                        <span id="catatan-counter" class="text-[11px] font-medium text-gray-600 shrink-0 tabular-nums">
                            <?= mb_strlen($defaultCatatan) ?>/300 karakter
                        </span>
                    </div>

                    <textarea id="catatan-penjual"
                        name="catatan_penjual"
                        rows="4"
                        maxlength="300"
                        placeholder="Contoh: Barang mulus pemakaian pribadi, dus lengkap, siap kirim hari ini..."
                        class="w-full border border-gray-300 rounded-sm p-3.5 text-xs sm:text-[13px] text-[#272727] placeholder:text-gray-500 focus:border-[#272727] focus:ring-2 focus:ring-brand-yellow/40 resize-y leading-relaxed"><?= htmlspecialchars($defaultCatatan, ENT_QUOTES, 'UTF-8') ?></textarea>
                </section>
            </div>

            <!-- Kolom Kanan: Ringkasan Barter & Rekber Protection -->
            <aside aria-labelledby="heading-ringkasan" class="lg:col-span-4 lg:sticky lg:top-24">
                <div class="bg-white border border-gray-200/90 shadow-2xs overflow-hidden">
                    <div class="p-5 sm:p-6">
                        <h2 id="heading-ringkasan" class="text-base font-bold text-[#272727] pb-3.5 border-b border-gray-100">
                            Ringkasan Barter
                        </h2>

                        <!-- Perbandingan 2 Barang -->
                        <div class="mt-4">
                            <div class="bg-[#F4F5F7] p-3.5 rounded-sm">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-600">
                                    Barang yang Kamu Inginkan
                                </p>
                                <p class="text-xs font-bold text-[#272727] mt-1 leading-snug">
                                    <?= htmlspecialchars($targetProduk['nama_singkat'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <div class="mt-1.5 flex items-center justify-between gap-2 text-[11px]">
                                    <span class="text-gray-600">Nilai Listing:</span>
                                    <strong class="font-bold text-[#272727] tabular-nums">
                                        <?= htmlspecialchars(formatRupiah($targetProduk['harga']), ENT_QUOTES, 'UTF-8') ?>
                                    </strong>
                                </div>
                            </div>

                            <div class="my-2.5 flex justify-center" aria-hidden="true">
                                <span class="w-7 h-7 rounded-md bg-brand-yellow text-[#272727] inline-flex items-center justify-center shadow-2xs">
                                    <i class="ph-bold ph-arrows-down-up text-xs"></i>
                                </span>
                            </div>

                            <div class="bg-[#F4F5F7] p-3.5 rounded-sm">
                                <p class="text-[10px] font-bold uppercase tracking-wider text-gray-600">
                                    Barang yang Kamu Tawarkan
                                </p>
                                <p id="summary-offer-name" class="text-xs font-bold text-[#272727] mt-1 leading-snug">
                                    <?= htmlspecialchars($selectedItem ? $selectedItem['nama_singkat'] : 'Belum ada barang dipilih', ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <div class="mt-1.5 flex items-center justify-between gap-2 text-[11px]">
                                    <span class="text-gray-600">Estimasi Nilai:</span>
                                    <strong id="summary-offer-value" class="font-bold text-[#272727] tabular-nums">
                                        <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>
                                    </strong>
                                </div>
                            </div>
                        </div>

                        <!-- Rincian Nilai -->
                        <div class="mt-4 pt-4 border-t border-gray-100 space-y-2.5 text-xs">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-gray-600">Nilai Barang Tawaran</span>
                                <span id="summary-row-barang" class="font-bold text-[#272727] tabular-nums">
                                    <?= htmlspecialchars(formatRupiah($selectedEstimasi), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span class="text-gray-600">Tambahan Uang Ditawarkan</span>
                                <span id="summary-row-tambahan" class="<?= ($initialTipe === 'tambah_uang' && $initialNominal > 0) ? 'px-1.5 py-0.5 bg-[#FEF3C7] text-[#272727] font-bold rounded-sm tabular-nums' : 'font-bold text-[#272727] tabular-nums' ?>">
                                    <?= htmlspecialchars(formatRupiah($initialTipe === 'tambah_uang' ? $initialNominal : 0), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <div class="flex items-center justify-between gap-2">
                                <span class="text-gray-600">Biaya Layanan Escrow Barter</span>
                                <span class="font-bold text-[#272727] tabular-nums">
                                    <?= htmlspecialchars(formatRupiah($biayaLayananEscrow), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>
                        </div>

                        <!-- Total Nilai Penawaran -->
                        <div class="mt-4 pt-3.5 border-t border-gray-100 flex items-center justify-between gap-2">
                            <div>
                                <p class="text-xs font-bold text-[#272727]">Total Nilai Penawaran</p>
                                <p id="summary-total-sub" class="text-[11px] text-gray-600">
                                    <?= ($initialTipe === 'tambah_uang' && $initialNominal > 0) ? 'Kombinasi barang + tunai' : 'Tukar barang murni 1:1' ?>
                                </p>
                            </div>
                            <p id="summary-total-value" class="text-lg sm:text-xl font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiah($totalPenawaranAwal), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>

                        <!-- Status Keseimbangan Penawaran -->
                        <div id="summary-balance-box" aria-live="polite" class="mt-4 bg-[#F4F5F7] p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-gray-700 leading-relaxed">
                            <i id="summary-balance-icon" class="ph-fill ph-scales text-[#272727] text-base shrink-0 mt-0.5" aria-hidden="true"></i>
                            <p id="summary-balance-text">
                                Nilai penawaran <strong class="text-[#272727]">seimbang</strong> dengan harga listing penjual.
                            </p>
                        </div>

                        <!-- Tombol Aksi -->
                        <div class="mt-4 space-y-2.5">
                            <button type="submit" id="btn-submit-barter"
                                class="w-full py-3 px-4 bg-brand-yellow hover:bg-[#eab308] active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-bold rounded-sm inline-flex items-center justify-center gap-2 transition min-h-[44px]">
                                <i class="ph-fill ph-paper-plane-tilt text-sm" aria-hidden="true"></i>
                                <span id="btn-submit-label">Kirim Permintaan Barter</span>
                            </button>

                            <a href="<?= htmlspecialchars($returnDetailUrl, ENT_QUOTES, 'UTF-8') ?>"
                                class="w-full py-2.5 px-4 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-semibold border border-gray-300 rounded-sm inline-flex items-center justify-center transition min-h-[44px]">
                                Batal
                            </a>
                        </div>

                        <p class="mt-4 text-center text-[11px] text-gray-600 leading-relaxed flex items-start justify-center gap-1.5">
                            <i class="ph ph-clock text-xs text-gray-600 mt-0.5 shrink-0" aria-hidden="true"></i>
                            <span>
                                Setelah permintaan dikirim, penjual memiliki waktu <strong class="text-[#272727]">24 jam</strong> untuk merespons di Status Barter.
                            </span>
                        </p>
                    </div>

                    <!-- Blok Proteksi Rekber Loot-E -->
                    <div class="px-5 sm:px-6 py-4 bg-[#FEF9E7] border-t border-[#FDE68A]">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5">
                                <i class="ph-fill ph-shield-check text-[#272727] text-base shrink-0" aria-hidden="true"></i>
                                <h3 class="text-xs sm:text-[13px] font-bold text-[#272727]">Rekber Loot-E Protection</h3>
                            </div>
                            <span class="px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide bg-brand-yellow text-[#272727] rounded-[3px] shrink-0">
                                Aman
                            </span>
                        </div>

                        <p class="mt-2 text-[11px] text-gray-700 leading-relaxed">
                            Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                        </p>

                        <div class="mt-3 grid grid-cols-2 gap-2">
                            <div class="bg-white border border-amber-200/80 px-2.5 py-2 rounded-sm flex items-center gap-1.5 text-[10px] font-semibold text-[#272727]">
                                <i class="ph ph-lock-simple text-gray-700 text-xs shrink-0" aria-hidden="true"></i>
                                <span>Garansi Uang Kembali</span>
                            </div>
                            <div class="bg-white border border-amber-200/80 px-2.5 py-2 rounded-sm flex items-center gap-1.5 text-[10px] font-semibold text-[#272727]">
                                <i class="ph ph-calendar-check text-gray-700 text-xs shrink-0" aria-hidden="true"></i>
                                <span>Cek Fisik 2x24 Jam</span>
                            </div>
                        </div>
                    </div>
                </div>
            </aside>

        </form>
    </main>

    <!-- Modal Pilih / Ganti Barang dari Katalog Saya -->
    <dialog id="modal-pilih-barang" aria-labelledby="modal-pilih-title"
        class="w-[calc(100%-2rem)] max-w-lg bg-white border border-gray-200 p-0 shadow-xl rounded-sm">
        <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between gap-3">
            <div>
                <h2 id="modal-pilih-title" class="text-sm sm:text-base font-bold text-[#272727]">
                    Pilih Barang dari Katalog Saya
                </h2>
                <p class="text-xs text-gray-600 mt-0.5">
                    Pilih barang aktif yang ingin kamu tawarkan untuk barter ini.
                </p>
            </div>
            <button type="button" id="btn-close-modal" aria-label="Tutup dialog pilih barang"
                class="w-9 h-9 inline-flex items-center justify-center rounded-sm text-gray-600 hover:bg-gray-100 hover:text-[#272727] transition shrink-0">
                <i class="ph-bold ph-x text-base" aria-hidden="true"></i>
            </button>
        </div>

        <div class="p-5 space-y-3 max-h-[60vh] overflow-y-auto" id="modal-katalog-list">
            <?php if (empty($katalogSaya)): ?>
                <div class="text-center py-6">
                    <i class="ph ph-package text-3xl text-gray-400" aria-hidden="true"></i>
                    <p class="text-sm font-bold text-[#272727] mt-2">Belum ada produk tersedia di katalogmu</p>
                    <p class="text-xs text-gray-600 mt-1">
                        Pastikan kamu memiliki produk berstatus tersedia dengan stok lebih dari 0.
                    </p>
                </div>
            <?php else: ?>
                <?php foreach ($katalogSaya as $item): ?>
                    <button type="button"
                        data-item-id="<?= (int)$item['id'] ?>"
                        class="katalog-option w-full text-left border border-gray-200 hover:border-[#272727] bg-white p-3.5 rounded-sm flex items-center justify-between gap-3 transition">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="w-12 h-12 bg-[#F4F5F7] border border-gray-200 rounded-sm shrink-0 flex items-center justify-center overflow-hidden">
                                <?php if ($item['foto'] !== ''): ?>
                                    <img src="<?= htmlspecialchars($item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>"
                                        width="48" height="48"
                                        class="w-full h-full object-contain" />
                                <?php else: ?>
                                    <i class="ph <?= htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8') ?> text-xl text-gray-600" aria-hidden="true"></i>
                                <?php endif; ?>
                            </div>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight rounded-[3px] <?= htmlspecialchars($item['kondisi_classes'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($item['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-semibold leading-tight rounded-[3px] bg-[#FFF8E1] text-[#92400E] border border-amber-200/70">
                                        <?= htmlspecialchars($item['status_label'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>
                                <p class="text-xs sm:text-sm font-bold text-[#272727] mt-1 truncate">
                                    <?= htmlspecialchars($item['nama_produk'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <p class="text-[11px] text-gray-600 mt-0.5 tabular-nums">
                                    Estimasi Nilai: <strong class="text-[#272727]"><?= htmlspecialchars(formatRupiah($item['estimasi']), ENT_QUOTES, 'UTF-8') ?></strong>
                                </p>
                            </div>
                        </div>
                        <span class="katalog-check-icon text-xs font-bold text-[#272727] shrink-0">
                            Pilih
                        </span>
                    </button>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="px-5 py-3.5 border-t border-gray-100 bg-[#FAFAFA] flex justify-end">
            <button type="button" id="btn-cancel-modal"
                class="px-4 py-2 text-xs font-semibold text-[#272727] bg-white border border-gray-300 rounded-sm hover:bg-gray-50 transition min-h-[38px]">
                Tutup
            </button>
        </div>
    </dialog>

    <!-- Toast Notifikasi -->
    <div id="toast-barter" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden max-w-sm bg-[#272727] text-white border-l-4 border-brand-yellow px-4 py-3 rounded-sm text-xs font-medium shadow-lg">
    </div>

    <!-- Footer Global -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const TARGET_PRICE = <?= (int)$targetProduk['harga'] ?>;
            const CATALOG_ITEMS = <?= json_encode($katalogSaya, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
            const INITIAL_SELECTED_ID = <?= $selectedItem ? (int)$selectedItem['id'] : 'null' ?>;

            let currentItem = INITIAL_SELECTED_ID !== null
                ? (CATALOG_ITEMS.find(function(item) { return Number(item.id) === Number(INITIAL_SELECTED_ID); }) || null)
                : null;

            const form = document.getElementById('form-ajukan-barter');
            const hiddenOfferInput = document.getElementById('input-id-produk-ditawarkan');
            const badgeSelectedCount = document.getElementById('badge-selected-count');
            const errorSelectedItem = document.getElementById('error-selected-item');
            const selectedItemCard = document.getElementById('selected-item-card');
            const emptyItemCard = document.getElementById('empty-item-card');

            const selectedThumb = document.getElementById('selected-item-thumb');
            const selectedKondisi = document.getElementById('selected-item-kondisi');
            const selectedStatus = document.getElementById('selected-item-status');
            const selectedName = document.getElementById('selected-item-name');
            const selectedPrice = document.getElementById('selected-item-price');

            const btnGantiBarang = document.getElementById('btn-ganti-barang');
            const btnKosongkanBarang = document.getElementById('btn-kosongkan-barang');
            const btnPilihDariKatalog = document.getElementById('btn-pilih-dari-katalog');

            const radioMurni = document.getElementById('opsi-tukar-murni');
            const radioTambah = document.getElementById('opsi-tambah-uang');
            const optionCardMurni = document.getElementById('option-card-murni');
            const optionCardTambah = document.getElementById('option-card-tambah');
            const nominalWrapper = document.getElementById('nominal-input-wrapper');
            const inputNominal = document.getElementById('input-nominal-tambahan');
            const errorNominal = document.getElementById('error-nominal-tambahan');
            const btnTerapkanSaran = document.getElementById('btn-terapkan-saran');
            const hintSaranDetail = document.getElementById('hint-saran-detail');

            const textareaCatatan = document.getElementById('catatan-penjual');
            const catatanCounter = document.getElementById('catatan-counter');

            const summaryOfferName = document.getElementById('summary-offer-name');
            const summaryOfferValue = document.getElementById('summary-offer-value');
            const summaryRowBarang = document.getElementById('summary-row-barang');
            const summaryRowTambahan = document.getElementById('summary-row-tambahan');
            const summaryTotalSub = document.getElementById('summary-total-sub');
            const summaryTotalValue = document.getElementById('summary-total-value');
            const summaryBalanceBox = document.getElementById('summary-balance-box');
            const summaryBalanceIcon = document.getElementById('summary-balance-icon');
            const summaryBalanceText = document.getElementById('summary-balance-text');

            const btnSubmit = document.getElementById('btn-submit-barter');
            const btnSubmitLabel = document.getElementById('btn-submit-label');

            const modal = document.getElementById('modal-pilih-barang');
            const btnCloseModal = document.getElementById('btn-close-modal');
            const btnCancelModal = document.getElementById('btn-cancel-modal');
            const katalogButtons = document.querySelectorAll('.katalog-option');
            const toastEl = document.getElementById('toast-barter');

            let toastTimer = null;

            function formatRp(num) {
                const safe = Math.max(0, Math.round(Number(num) || 0));
                return 'Rp ' + safe.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function formatNumberDots(num) {
                const safe = Math.max(0, Math.round(Number(num) || 0));
                return safe.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function parseNominal(str) {
                const digits = String(str || '').replace(/[^\d]/g, '');
                return digits ? parseInt(digits, 10) : 0;
            }

            function showToast(msg) {
                if (!toastEl) return;
                toastEl.textContent = msg;
                toastEl.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 3800);
            }

            function getSuggestedDiff() {
                const itemVal = currentItem ? currentItem.estimasi : 0;
                return Math.max(0, TARGET_PRICE - itemVal);
            }

            function syncOptionCards() {
                const isTambah = radioTambah.checked;
                if (isTambah) {
                    optionCardTambah.classList.remove('border-gray-200', 'bg-white');
                    optionCardTambah.classList.add('border-[#FACC15]', 'bg-[#FFFDF2]');
                    optionCardMurni.classList.remove('border-[#FACC15]', 'bg-[#FFFDF2]');
                    optionCardMurni.classList.add('border-gray-200', 'bg-white');
                    nominalWrapper.classList.remove('hidden');
                } else {
                    optionCardMurni.classList.remove('border-gray-200', 'bg-white');
                    optionCardMurni.classList.add('border-[#FACC15]', 'bg-[#FFFDF2]');
                    optionCardTambah.classList.remove('border-[#FACC15]', 'bg-[#FFFDF2]');
                    optionCardTambah.classList.add('border-gray-200', 'bg-white');
                    nominalWrapper.classList.add('hidden');
                    if (errorNominal) errorNominal.classList.add('hidden');
                }
            }

            function syncSuggestionHint() {
                const diff = getSuggestedDiff();
                btnTerapkanSaran.textContent = formatRp(diff);
                if (currentItem) {
                    hintSaranDetail.textContent = '(Listing ' + formatRp(TARGET_PRICE) + ' - ' + currentItem.kategori + ' ' + formatRp(currentItem.estimasi) + ')';
                } else {
                    hintSaranDetail.textContent = '(Listing ' + formatRp(TARGET_PRICE) + ' - Belum ada barang dipilih)';
                }
            }

            function syncSummary() {
                const itemVal = currentItem ? currentItem.estimasi : 0;
                const tambahan = radioTambah.checked ? parseNominal(inputNominal.value) : 0;
                const total = itemVal + tambahan;

                summaryOfferName.textContent = currentItem ? currentItem.nama_singkat : 'Belum ada barang dipilih';
                summaryOfferValue.textContent = formatRp(itemVal);
                summaryRowBarang.textContent = formatRp(itemVal);
                summaryRowTambahan.textContent = formatRp(tambahan);
                summaryTotalSub.textContent = tambahan > 0 ? 'Kombinasi barang + tunai' : 'Tukar barang murni 1:1';
                summaryTotalValue.textContent = formatRp(total);

                if (tambahan > 0) {
                    summaryRowTambahan.className = 'px-1.5 py-0.5 bg-[#FEF3C7] text-[#272727] font-bold rounded-sm tabular-nums';
                } else {
                    summaryRowTambahan.className = 'font-bold text-[#272727] tabular-nums';
                }

                if (!currentItem) {
                    summaryBalanceBox.className = 'mt-4 bg-amber-50 border border-amber-200 p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-amber-900 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-warning-circle text-amber-700 text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Pilih <strong class="text-amber-950">barang tawaran</strong> terlebih dahulu agar estimasi keseimbangan dapat dihitung.';
                } else if (total === TARGET_PRICE) {
                    summaryBalanceBox.className = 'mt-4 bg-[#F4F5F7] p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-gray-700 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-scales text-[#272727] text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Nilai penawaran <strong class="text-[#272727]">seimbang</strong> dengan harga listing penjual.';
                } else if (total < TARGET_PRICE) {
                    const kurang = TARGET_PRICE - total;
                    summaryBalanceBox.className = 'mt-4 bg-amber-50 border border-amber-200 p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-amber-900 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-scales text-amber-800 text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Nilai penawaran masih <strong class="text-amber-950">' + formatRp(kurang) + ' di bawah</strong> harga listing penjual.';
                } else {
                    const lebih = total - TARGET_PRICE;
                    summaryBalanceBox.className = 'mt-4 bg-emerald-50 border border-emerald-200 p-3 rounded-sm flex items-start gap-2.5 text-[11px] text-emerald-900 leading-relaxed';
                    summaryBalanceIcon.className = 'ph-fill ph-scales text-emerald-700 text-base shrink-0 mt-0.5';
                    summaryBalanceText.innerHTML = 'Nilai penawaran <strong class="text-emerald-950">' + formatRp(lebih) + ' di atas</strong> harga listing penjual.';
                }
            }

            function renderSelectedThumb(item) {
                selectedThumb.innerHTML = '';
                if (item.foto) {
                    const img = document.createElement('img');
                    img.src = item.foto;
                    img.alt = item.nama_produk;
                    img.width = 64;
                    img.height = 64;
                    img.className = 'w-full h-full object-contain';
                    selectedThumb.appendChild(img);
                } else {
                    const icon = document.createElement('i');
                    icon.className = 'ph ' + (item.icon || 'ph-tag') + ' text-2xl text-gray-500';
                    icon.setAttribute('aria-hidden', 'true');
                    selectedThumb.appendChild(icon);
                }
            }

            function renderSelectedItem(autoApplySuggestion) {
                if (currentItem) {
                    hiddenOfferInput.value = String(currentItem.id);
                    selectedItemCard.classList.remove('hidden');
                    emptyItemCard.classList.add('hidden');
                    errorSelectedItem.classList.add('hidden');
                    badgeSelectedCount.textContent = '1 Barang Dipilih';

                    renderSelectedThumb(currentItem);
                    selectedKondisi.className = 'inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight ' + (currentItem.kondisi_classes || '');
                    selectedKondisi.textContent = currentItem.kondisi;
                    selectedStatus.textContent = currentItem.status_label;
                    selectedName.textContent = currentItem.nama_produk;
                    selectedPrice.textContent = formatRp(currentItem.estimasi);

                    if (autoApplySuggestion && radioTambah.checked) {
                        const diff = getSuggestedDiff();
                        inputNominal.value = diff > 0 ? formatNumberDots(diff) : '';
                    }
                } else {
                    hiddenOfferInput.value = '';
                    selectedItemCard.classList.add('hidden');
                    emptyItemCard.classList.remove('hidden');
                    badgeSelectedCount.textContent = 'Belum Dipilih';
                }

                katalogButtons.forEach(function(btn) {
                    const isCurrent = currentItem && Number(btn.dataset.itemId) === Number(currentItem.id);
                    const labelEl = btn.querySelector('.katalog-check-icon');
                    if (isCurrent) {
                        btn.classList.remove('border-gray-200', 'bg-white');
                        btn.classList.add('border-[#FACC15]', 'bg-[#FFFDF2]');
                        if (labelEl) labelEl.textContent = 'Terpilih';
                    } else {
                        btn.classList.remove('border-[#FACC15]', 'bg-[#FFFDF2]');
                        btn.classList.add('border-gray-200', 'bg-white');
                        if (labelEl) labelEl.textContent = 'Pilih';
                    }
                });

                syncSuggestionHint();
                syncSummary();
            }

            function openKatalogModal() {
                if (modal && typeof modal.showModal === 'function') {
                    modal.showModal();
                }
            }

            function closeKatalogModal() {
                if (modal && modal.open) {
                    modal.close();
                }
            }

            if (btnGantiBarang) {
                btnGantiBarang.addEventListener('click', openKatalogModal);
            }
            if (btnPilihDariKatalog && btnPilihDariKatalog.tagName === 'BUTTON') {
                btnPilihDariKatalog.addEventListener('click', openKatalogModal);
            }
            if (btnCloseModal) {
                btnCloseModal.addEventListener('click', closeKatalogModal);
            }
            if (btnCancelModal) {
                btnCancelModal.addEventListener('click', closeKatalogModal);
            }

            modal.addEventListener('click', function(e) {
                if (e.target === modal) {
                    closeKatalogModal();
                }
            });

            katalogButtons.forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = Number(btn.dataset.itemId);
                    const found = CATALOG_ITEMS.find(function(item) {
                        return Number(item.id) === id;
                    });
                    if (found) {
                        currentItem = found;
                        renderSelectedItem(true);
                        closeKatalogModal();
                        showToast('Barang tawaran diubah ke "' + found.nama_singkat + '".');
                    }
                });
            });

            if (btnKosongkanBarang) {
                btnKosongkanBarang.addEventListener('click', function() {
                    currentItem = null;
                    renderSelectedItem(false);
                });
            }

            radioMurni.addEventListener('change', function() {
                syncOptionCards();
                syncSummary();
            });

            radioTambah.addEventListener('change', function() {
                syncOptionCards();
                syncSummary();
            });

            inputNominal.addEventListener('input', function() {
                const val = parseNominal(inputNominal.value);
                inputNominal.value = val > 0 ? formatNumberDots(val) : '';
                if (errorNominal && val >= 1000) {
                    errorNominal.classList.add('hidden');
                }
                syncSummary();
            });

            btnTerapkanSaran.addEventListener('click', function() {
                const diff = getSuggestedDiff();
                inputNominal.value = diff > 0 ? formatNumberDots(diff) : '';
                if (errorNominal && diff >= 1000) {
                    errorNominal.classList.add('hidden');
                }
                syncSummary();
                inputNominal.focus();
            });

            textareaCatatan.addEventListener('input', function() {
                catatanCounter.textContent = textareaCatatan.value.length + '/300 karakter';
            });

            form.addEventListener('submit', function(e) {
                if (!currentItem) {
                    e.preventDefault();
                    errorSelectedItem.classList.remove('hidden');
                    if (btnPilihDariKatalog) btnPilihDariKatalog.focus();
                    return;
                }

                if (radioTambah.checked) {
                    const nominalVal = parseNominal(inputNominal.value);
                    if (nominalVal < 1000) {
                        e.preventDefault();
                        if (errorNominal) errorNominal.classList.remove('hidden');
                        inputNominal.focus();
                        return;
                    }
                }

                btnSubmit.disabled = true;
                btnSubmitLabel.textContent = 'Mengirim Permintaan...';
            });

            syncOptionCards();
            renderSelectedItem(false);
        })();
    </script>
</body>

</html>
