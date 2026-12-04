<?php
// status_barter.php - Halaman Status Barter (Terintegrasi Database MySQL PDO)
require_once "auth.php";

if (!isLoggedIn()) {
    $redirectUrl = "status_barter.php" . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header("Location: login.php?redirect=" . urlencode($redirectUrl));
    exit;
}

$db = getDbConnection();
$userId = (int)$_SESSION['user_id'];

// Sinkronkan data pengguna terbaru dari database
$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, alamat, is_verified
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

if (empty($_SESSION['csrf_barter'])) {
    $_SESSION['csrf_barter'] = bin2hex(random_bytes(32));
}
$csrfBarter = $_SESSION['csrf_barter'];

$barterFlashMessage = '';
if (!empty($_SESSION['barter_flash']) && is_array($_SESSION['barter_flash'])) {
    $barterFlashMessage = trim((string)($_SESSION['barter_flash']['message'] ?? ''));
    unset($_SESSION['barter_flash']);
}

function formatTanggalIndoBarter(string $dateStr, bool $withTime = false, bool $shortMonth = false): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    static $monthsFull = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    static $monthsShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $m = (int)date('n', $ts);
    $monthLabel = $shortMonth ? $monthsShort[$m] : $monthsFull[$m];
    $formatted = date('j', $ts) . ' ' . $monthLabel . ' ' . date('Y', $ts);
    if ($withTime) {
        $formatted .= ', ' . date('H:i', $ts) . ' WIB';
    }
    return $formatted;
}

function formatRingkasWaktuBarter(string $dateStr): string
{
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return $dateStr;
    }
    static $monthsShort = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $m = (int)date('n', $ts);
    return date('j', $ts) . ' ' . $monthsShort[$m] . ', ' . date('H:i', $ts) . ' WIB';
}

function ekstrakKotaBarter(?string $alamat): string
{
    $kota = formatAlamatRingkas($alamat, true);
    return $kota !== '' ? $kota : 'Indonesia';
}

function ringkasNamaProdukBarter(string $nama, int $maxLen = 32): string
{
    $clean = trim($nama);
    if (mb_strlen($clean) <= $maxLen) {
        return $clean;
    }
    return rtrim(mb_substr($clean, 0, $maxLen - 3)) . '...';
}

// ==========================================================
// POST HANDLER: Ajukan Barter Baru | Terima Barter | Batalkan | Tolak Penawaran
// ==========================================================
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['ajukan_barter_baru', 'terima_barter', 'batalkan_penawaran', 'tolak_penawaran'], true)
) {
    $action       = (string)$_POST['action'];
    $postedToken  = (string)($_POST['csrf_token'] ?? '');
    $reqBarterId  = isset($_POST['barter_id']) && is_numeric($_POST['barter_id']) ? (int)$_POST['barter_id'] : 0;
    $redirectSelf = 'status_barter.php' . ($reqBarterId > 0 ? '?id=' . $reqBarterId : '');

    if (!hash_equals($csrfBarter, $postedToken)) {
        $_SESSION['barter_flash'] = ['message' => 'Sesi form tidak valid. Silakan muat ulang halaman.'];
        header('Location: ' . $redirectSelf);
        exit;
    }

    try {
        $db->beginTransaction();

        // Kunci baris barter + produk diincar + produk ditawarkan (cegah race condition)
        $stmtLock = $db->prepare("
            SELECT b.*,
                   TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_batas_detik,
                   p_inc.id_penjual AS penjual_diincar,
                   p_inc.harga AS harga_diincar,
                   p_inc.stok AS stok_diincar,
                   p_inc.status_produk AS status_diincar,
                   p_inc.bisa_barter AS bisa_barter_diincar,
                   p_taw.id_penjual AS pemilik_tawar,
                   p_taw.stok AS stok_tawar,
                   p_taw.status_produk AS status_tawar
            FROM barter b
            JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
            WHERE b.id = ? AND b.id_pembeli = ?
            FOR UPDATE
        ");
        $stmtLock->execute([$reqBarterId, $userId]);
        $targetBarter = $stmtLock->fetch();

        if (!$targetBarter) {
            $db->rollBack();
            $_SESSION['barter_flash'] = ['message' => 'Data barter tidak ditemukan.'];
            header('Location: barter_buyer.php');
            exit;
        }

        $curStatus = (string)$targetBarter['status'];
        $qtyIncar  = max(1, (int)$targetBarter['kuantitas_diincar']);

        // Cek batas waktu kedaluwarsa sebelum memproses aksi aktif
        if (in_array($curStatus, ['pending', 'counter_offer'], true) && (int)$targetBarter['sisa_batas_detik'] <= 0) {
            $stmtExp = $db->prepare("UPDATE barter SET status = 'expired' WHERE id = ? AND id_pembeli = ?");
            $stmtExp->execute([$reqBarterId, $userId]);
            $db->commit();
            $_SESSION['barter_flash'] = ['message' => 'Batas waktu sesi barter ini telah berakhir.'];
            header('Location: ' . $redirectSelf);
            exit;
        }

        if ($action === 'ajukan_barter_baru') {
            if ($curStatus !== 'counter_offer') {
                throw new RuntimeException('Barter baru hanya dapat diajukan saat ada penawaran balik dari penjual.');
            }
            // BR-01: Anti Self-Transaction
            if ((int)$targetBarter['penjual_diincar'] === $userId) {
                throw new RuntimeException('Kamu tidak dapat mengajukan barter pada produk milik sendiri (BR-01).');
            }
            if ((int)$targetBarter['bisa_barter_diincar'] !== 1 || (string)$targetBarter['status_diincar'] !== 'tersedia' || (int)$targetBarter['stok_diincar'] < $qtyIncar) {
                throw new RuntimeException('Produk yang diincar sudah tidak tersedia atau stok tidak mencukupi.');
            }

            $newOfferedId = isset($_POST['id_produk_ditawarkan']) && is_numeric($_POST['id_produk_ditawarkan'])
                ? (int)$_POST['id_produk_ditawarkan']
                : (int)$targetBarter['id_produk_ditawarkan'];

            $rawTambahan = preg_replace('/[^\d]/', '', (string)($_POST['tambah_dana'] ?? '0'));
            $tambahDana  = $rawTambahan !== '' ? (int)$rawTambahan : 0;

            if ($tambahDana < 0 || $tambahDana > 2000000000) {
                throw new RuntimeException('Nominal tambahan uang tidak valid.');
            }

            // Kunci & validasi produk milik pembeli yang dipilih
            $stmtOffer = $db->prepare("
                SELECT id, id_penjual, stok, status_produk
                FROM produk
                WHERE id = ?
                FOR UPDATE
            ");
            $stmtOffer->execute([$newOfferedId]);
            $offerRow = $stmtOffer->fetch();

            if (!$offerRow || (int)$offerRow['id_penjual'] !== $userId) {
                throw new RuntimeException('Barang yang kamu pilih tidak ditemukan di Katalog Saya.');
            }
            if ((int)$offerRow['id'] === (int)$targetBarter['id_produk_diincar']) {
                throw new RuntimeException('Barang yang ditawarkan tidak boleh sama dengan produk yang diincar.');
            }
            if ((string)$offerRow['status_produk'] !== 'tersedia' || (int)$offerRow['stok'] <= 0) {
                throw new RuntimeException('Barang yang kamu pilih sedang tidak tersedia atau stok habis.');
            }

            $stmtUpd = $db->prepare("
                UPDATE barter
                SET id_produk_ditawarkan = ?,
                    status = 'pending',
                    batas_waktu = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                WHERE id = ? AND id_pembeli = ?
            ");
            $stmtUpd->execute([$newOfferedId, $reqBarterId, $userId]);

            $stmtInsRw = $db->prepare("
                INSERT INTO riwayat_barter (id_barter, pengirim_tawaran, tambah_dana)
                VALUES (?, 'pembeli', ?)
            ");
            $stmtInsRw->execute([$reqBarterId, $tambahDana]);

            $db->commit();
            $_SESSION['barter_flash'] = ['message' => 'Penawaran barter baru berhasil dikirim ke penjual.'];
            header('Location: ' . $redirectSelf);
            exit;
        }

        if ($action === 'terima_barter') {
            if ($curStatus !== 'counter_offer') {
                throw new RuntimeException('Penawaran barter hanya dapat diterima saat status Penawaran Balik.');
            }
            // BR-01: Anti Self-Transaction
            if ((int)$targetBarter['penjual_diincar'] === $userId) {
                throw new RuntimeException('Anda tidak dapat melakukan barter dengan produk milik sendiri (BR-01).');
            }
            if ((string)$targetBarter['status_diincar'] !== 'tersedia' || (int)$targetBarter['stok_diincar'] < $qtyIncar) {
                throw new RuntimeException('Stok produk yang diincar tidak mencukupi untuk melanjutkan barter.');
            }
            if ((int)$targetBarter['pemilik_tawar'] !== $userId || (string)$targetBarter['status_tawar'] !== 'tersedia' || (int)$targetBarter['stok_tawar'] < 1) {
                throw new RuntimeException('Produk milik Anda yang ditawarkan untuk barter sudah tidak tersedia.');
            }

            // Ambil nominal tambahan uang terakhir dari penjual
            $stmtLastSeller = $db->prepare("
                SELECT tambah_dana
                FROM riwayat_barter
                WHERE id_barter = ? AND pengirim_tawaran = 'penjual'
                ORDER BY waktu DESC, id DESC
                LIMIT 1
            ");
            $stmtLastSeller->execute([$reqBarterId]);
            $sellerDanaCol = $stmtLastSeller->fetchColumn();

            if ($sellerDanaCol === false) {
                $stmtAny = $db->prepare("
                    SELECT tambah_dana
                    FROM riwayat_barter
                    WHERE id_barter = ?
                    ORDER BY waktu DESC, id DESC
                    LIMIT 1
                ");
                $stmtAny->execute([$reqBarterId]);
                $sellerDanaCol = $stmtAny->fetchColumn();
            }

            $tambahDanaDeal = $sellerDanaCol !== false
                ? max(0, (int)$sellerDanaCol)
                : max(0, (int)$targetBarter['tambah_dana_deal']);

            $stmtAccept = $db->prepare("
                UPDATE barter
                SET status = 'diterima', tambah_dana_deal = ?
                WHERE id = ? AND id_pembeli = ?
            ");
            $stmtAccept->execute([$tambahDanaDeal, $reqBarterId, $userId]);

            $db->commit();

            // Arahkan langsung ke checkout.php menggunakan kontrak source = 'barter'
            $_SESSION['checkout_intent'] = [
                'source'     => 'barter',
                'barter_id'  => $reqBarterId,
                'created_at' => time(),
            ];
            header('Location: checkout.php');
            exit;
        }

        if ($action === 'batalkan_penawaran') {
            if ($curStatus !== 'pending') {
                throw new RuntimeException('Penawaran barter tidak dapat dibatalkan karena penjual sudah merespons atau sesi sudah berakhir.');
            }

            $targetProdukId = (int)$targetBarter['id_produk_diincar'];
            $stmtCancel = $db->prepare("
                DELETE FROM barter
                WHERE id = ? AND id_pembeli = ? AND status = 'pending'
            ");
            $stmtCancel->execute([$reqBarterId, $userId]);

            $db->commit();
            $_SESSION['checkout_flash'] = ['message' => 'Penawaran barter berhasil dibatalkan. Kamu dapat langsung mengajukan barter baru.'];
            header('Location: detail_produk.php?id=' . $targetProdukId);
            exit;
        }

        if ($action === 'tolak_penawaran') {
            if ($curStatus !== 'counter_offer') {
                throw new RuntimeException('Penawaran barter hanya dapat ditolak saat ada penawaran balik dari penjual.');
            }

            $stmtReject = $db->prepare("
                UPDATE barter
                SET status = 'ditolak'
                WHERE id = ? AND id_pembeli = ?
            ");
            $stmtReject->execute([$reqBarterId, $userId]);

            $db->commit();
            $_SESSION['barter_flash'] = ['message' => 'Penawaran barter telah ditolak.'];
            header('Location: ' . $redirectSelf);
            exit;
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $_SESSION['barter_flash'] = [
            'message' => $e instanceof RuntimeException
                ? $e->getMessage()
                : 'Gagal memproses aksi barter. Silakan coba lagi.',
        ];
        header('Location: ' . $redirectSelf);
        exit;
    }
}

// ==========================================================
// MUAT DATA BARTER DARI DATABASE
// ==========================================================
$barterIdParam = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : null;

$sqlBarterSelect = "
    SELECT b.*,
           TIMESTAMPDIFF(SECOND, NOW(), b.batas_waktu) AS sisa_batas_detik,
           TIMESTAMPDIFF(SECOND, b.updated_at, NOW()) AS elapsed_since_update_detik,
           p_inc.id AS inc_id,
           p_inc.id_penjual AS inc_id_penjual,
           p_inc.nama_produk AS inc_nama,
           p_inc.foto AS inc_foto,
           p_inc.harga AS inc_harga,
           p_inc.stok AS inc_stok,
           p_inc.kondisi AS inc_kondisi,
           p_inc.deskripsi AS inc_deskripsi,
           p_inc.status_produk AS inc_status_produk,
           k_inc.nama_kategori AS inc_kategori,
           u_penj.nama AS penjual_nama,
           u_penj.alamat AS penjual_alamat,
           u_penj.is_verified AS penjual_verified,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p_inc.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS inc_foto_galeri,
           p_taw.id AS taw_id,
           p_taw.nama_produk AS taw_nama,
           p_taw.foto AS taw_foto,
           p_taw.harga AS taw_harga,
           p_taw.stok AS taw_stok,
           p_taw.kondisi AS taw_kondisi,
           p_taw.status_produk AS taw_status_produk,
           k_taw.nama_kategori AS taw_kategori,
           u_pemb.nama AS pembeli_nama,
           u_pemb.alamat AS pembeli_alamat,
           (
               SELECT pf.path_foto
               FROM produk_foto pf
               WHERE pf.id_produk = p_taw.id
               ORDER BY pf.urutan ASC, pf.id ASC
               LIMIT 1
           ) AS taw_foto_galeri
    FROM barter b
    JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
    JOIN kategori k_inc ON k_inc.id = p_inc.id_kategori
    JOIN pengguna u_penj ON u_penj.id = p_inc.id_penjual
    JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
    JOIN kategori k_taw ON k_taw.id = p_taw.id_kategori
    JOIN pengguna u_pemb ON u_pemb.id = b.id_pembeli
";

$barterRow   = null;
$riwayatRows = [];
$katalogSaya = [];
$sellerStats = [
    'rating_toko'       => null,
    'total_ulasan_toko' => 0,
    'transaksi_selesai' => 0,
    'total_transaksi'   => 0,
];

try {
    if ($barterIdParam !== null) {
        $stmtBarter = $db->prepare($sqlBarterSelect . " WHERE b.id = ? AND (b.id_pembeli = ? OR ? = 'admin') LIMIT 1");
        $stmtBarter->execute([$barterIdParam, $userId, $currentUser['peran']]);
        $barterRow = $stmtBarter->fetch() ?: null;
    } else {
        $stmtBarter = $db->prepare($sqlBarterSelect . " WHERE b.id_pembeli = ? ORDER BY b.updated_at DESC, b.id DESC LIMIT 1");
        $stmtBarter->execute([$userId]);
        $barterRow = $stmtBarter->fetch() ?: null;
    }

    if (!$barterRow) {
        header("Location: barter_buyer.php");
        exit;
    }

    // Auto-expire jika status masih aktif namun batas_waktu sudah terlewati
    if (in_array((string)$barterRow['status'], ['pending', 'counter_offer'], true) && (int)$barterRow['sisa_batas_detik'] <= 0) {
        $stmtAutoExp = $db->prepare("UPDATE barter SET status = 'expired' WHERE id = ?");
        $stmtAutoExp->execute([(int)$barterRow['id']]);
        $barterRow['status'] = 'expired';
    }

    // Muat riwayat barter dari DB
    $stmtRiwayat = $db->prepare("
        SELECT id, pengirim_tawaran, tambah_dana, waktu
        FROM riwayat_barter
        WHERE id_barter = ?
        ORDER BY waktu DESC, id DESC
    ");
    $stmtRiwayat->execute([(int)$barterRow['id']]);
    $riwayatRows = $stmtRiwayat->fetchAll();

    // Muat statistik penjual dari DB
    $idPenjual = (int)$barterRow['inc_id_penjual'];
    $stmtSeller = $db->prepare("
        SELECT
            (SELECT AVG(ul.rating)
             FROM ulasan ul
             JOIN produk pr ON ul.id_produk = pr.id
             WHERE pr.id_penjual = ?) AS rating_toko,
            (SELECT COUNT(ul.id)
             FROM ulasan ul
             JOIN produk pr ON ul.id_produk = pr.id
             WHERE pr.id_penjual = ?) AS total_ulasan_toko,
            (SELECT COUNT(DISTINCT ps.id)
             FROM detail_pesanan dp
             JOIN pesanan ps ON dp.id_pesanan = ps.id
             JOIN produk pr ON dp.id_produk = pr.id
             WHERE pr.id_penjual = ? AND ps.status_pesanan = 'selesai') AS transaksi_selesai,
            (SELECT COUNT(DISTINCT ps.id)
             FROM detail_pesanan dp
             JOIN pesanan ps ON dp.id_pesanan = ps.id
             JOIN produk pr ON dp.id_produk = pr.id
             WHERE pr.id_penjual = ?) AS total_transaksi
    ");
    $stmtSeller->execute([$idPenjual, $idPenjual, $idPenjual, $idPenjual]);
    $sellerStats = $stmtSeller->fetch() ?: $sellerStats;

    // Muat Katalog Saya untuk modal Ajukan Barter Baru
    $stmtKatalog = $db->prepare("
        SELECT id, nama_produk, harga
        FROM produk
        WHERE id_penjual = ?
          AND status_produk = 'tersedia'
          AND stok > 0
          AND id <> ?
        ORDER BY created_at DESC, id DESC
    ");
    $stmtKatalog->execute([$userId, (int)$barterRow['inc_id']]);
    $katalogSaya = $stmtKatalog->fetchAll();
} catch (PDOException $e) {
    header("Location: barter_buyer.php");
    exit;
}

// ==========================================================
// MAPPING DATA TAMPILAN
// ==========================================================
$barterId     = (int)$barterRow['id'];
$statusKey    = (string)$barterRow['status'];
$qtyIncar     = max(1, (int)$barterRow['kuantitas_diincar']);
$stokIncar    = (int)$barterRow['inc_stok'];
$statusProduk = (string)$barterRow['inc_status_produk'];

$nilaiBarangKamu   = (int)$barterRow['taw_harga'];
$nilaiProdukTujuan = (int)$barterRow['inc_harga'];
$biayaEscrowBarter = 5000;

$danaTerakhirPembeli = null;
$danaTerakhirPenjual = null;
$waktuPembeli        = null;
$waktuPenjual        = null;

foreach ($riwayatRows as $rw) {
    if ($rw['pengirim_tawaran'] === 'pembeli' && $danaTerakhirPembeli === null) {
        $danaTerakhirPembeli = (int)$rw['tambah_dana'];
        $waktuPembeli        = (string)$rw['waktu'];
    }
    if ($rw['pengirim_tawaran'] === 'penjual' && $danaTerakhirPenjual === null) {
        $danaTerakhirPenjual = (int)$rw['tambah_dana'];
        $waktuPenjual        = (string)$rw['waktu'];
    }
}

if ($statusKey === 'diterima') {
    $tambahanUangAktif = max(0, (int)$barterRow['tambah_dana_deal']);
} elseif ($danaTerakhirPenjual !== null) {
    $tambahanUangAktif = max(0, $danaTerakhirPenjual);
} elseif ($danaTerakhirPembeli !== null) {
    $tambahanUangAktif = max(0, $danaTerakhirPembeli);
} else {
    $tambahanUangAktif = max(0, (int)$barterRow['tambah_dana_deal']);
}

$totalNilaiPenawaran = $nilaiBarangKamu + $tambahanUangAktif;

// Bedakan feedback status 'gagal' sesuai kondisi aktual produk & sisa stok (ADR-0002 / BR-03)
if ($statusProduk === 'habis' || $stokIncar <= 0) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Produk Habis)',
        'judul'     => 'Produk Tujuan Sudah Habis Terjual',
        'deskripsi' => 'Sesi barter ditutup otomatis karena produk tujuan sudah habis terjual.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'nonaktif') {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Produk Nonaktif)',
        'judul'     => 'Produk Tujuan Dinonaktifkan Penjual',
        'deskripsi' => 'Penjual sedang menonaktifkan produk tujuan untuk sementara sehingga sesi barter ditutup.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} elseif ($statusProduk === 'tersedia' && $stokIncar < $qtyIncar) {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Stok Tidak Cukup)',
        'judul'     => 'Sisa Stok Tidak Mencukupi',
        'deskripsi' => 'Sisa stok produk tujuan (' . $stokIncar . ' unit) tidak lagi mencukupi permintaan barter kamu. Kamu dapat mengajukan barter baru sesuai stok tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
} else {
    $gagalMeta = [
        'badge'     => 'Gagal',
        'label'     => 'Barter Gagal (Stok Kembali Tersedia)',
        'judul'     => 'Sesi Sebelumnya Gagal, Produk Kembali Tersedia',
        'deskripsi' => 'Sesi barter sebelumnya gagal saat stok sempat habis, namun saat ini produk tersedia kembali. Kamu dapat mengajukan barter baru.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ];
}

$statusMap = [
    'pending' => [
        'badge'     => 'Menunggu Penjual',
        'label'     => 'Menunggu Tinjauan Penjual',
        'judul'     => 'Menunggu Respons dari Penjual',
        'deskripsi' => 'Pengajuan barter kamu telah dikirim ke penjual. Pantau halaman ini untuk melihat persetujuan atau penawaran balik dari penjual.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'counter_offer' => [
        'badge'     => 'Penawaran Balik',
        'label'     => 'Penawaran Balik dari Penjual',
        'judul'     => 'Penjual Memberikan Penawaran Balik',
        'deskripsi' => 'Penjual meninjau barang barter kamu dan memberikan penawaran balik. Kamu dapat menerima, mengajukan barter baru, atau menolak penawaran ini.',
        'step2'     => 'active',
        'step3'     => 'pending',
    ],
    'diterima' => [
        'badge'     => 'Disetujui',
        'label'     => 'Barter Disetujui Penjual',
        'judul'     => 'Kesepakatan Barter Tercapai',
        'deskripsi' => 'Penjual telah menyetujui kesepakatan barter. Segera lanjutkan ke checkout via Rekber Loot-E untuk mengonfirmasi transaksi.',
        'step2'     => 'done',
        'step3'     => 'done',
    ],
    'ditolak' => [
        'badge'     => 'Ditolak',
        'label'     => 'Penawaran Barter Ditolak',
        'judul'     => 'Penawaran Barter Belum Disepakati',
        'deskripsi' => 'Penawaran barter pada sesi ini ditolak. Kamu masih dapat mengajukan barter baru yang lebih tinggi (menaikkan tambahan dana atau mengganti barang tukaran) setelah masa jeda 30 menit selama produk tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'expired' => [
        'badge'     => 'Kedaluwarsa',
        'label'     => 'Batas Waktu Barter Habis',
        'judul'     => 'Sesi Barter Telah Berakhir',
        'deskripsi' => 'Batas waktu konfirmasi barter telah habis. Silakan ajukan barter baru jika produk tujuan masih tersedia.',
        'step2'     => 'done',
        'step3'     => 'pending',
    ],
    'gagal' => $gagalMeta,
];
$statusMeta = $statusMap[$statusKey] ?? $statusMap['pending'];

// Hitung countdown dari batas_waktu DB (untuk aktif) atau masa jeda 30 menit pasca 'ditolak'
// Gunakan selisih waktu langsung dari MySQL (TIMESTAMPDIFF) agar bebas selisih timezone PHP vs MySQL
$cooldownDetik = 0;
if ($statusKey === 'ditolak' && isset($barterRow['elapsed_since_update_detik'])) {
    $elapsedSec = max(0, (int)$barterRow['elapsed_since_update_detik']);
    $cooldownDetik = min(1800, max(0, 1800 - $elapsedSec));
}

$countdownLabel = 'Berakhir dalam:';
$countdownStr   = '00:00:00';
if (in_array($statusKey, ['pending', 'counter_offer'], true) && isset($barterRow['sisa_batas_detik'])) {
    $sisaDetik = max(0, (int)$barterRow['sisa_batas_detik']);
    $h = str_pad((string)floor($sisaDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($sisaDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($sisaDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
} elseif ($statusKey === 'ditolak' && $cooldownDetik > 0) {
    $countdownLabel = 'Dapat ajukan lagi dalam:';
    $h = str_pad((string)floor($cooldownDetik / 3600), 2, '0', STR_PAD_LEFT);
    $m = str_pad((string)floor(($cooldownDetik % 3600) / 60), 2, '0', STR_PAD_LEFT);
    $s = str_pad((string)($cooldownDetik % 60), 2, '0', STR_PAD_LEFT);
    $countdownStr = "{$h}:{$m}:{$s}";
}

$createdBase  = (string)$barterRow['created_at'];
$tanggalMulai = formatTanggalIndoBarter($createdBase, false, false);
$waktuStep1   = $waktuPembeli ? formatRingkasWaktuBarter($waktuPembeli) : formatRingkasWaktuBarter($createdBase);
$waktuStep2   = $waktuPenjual ? formatRingkasWaktuBarter($waktuPenjual) : ($statusKey === 'pending' ? 'Sedang ditinjau' : formatRingkasWaktuBarter((string)$barterRow['updated_at']));
$waktuStep3   = $statusKey === 'diterima' ? 'Kesepakatan disetujui' : 'Menunggu konfirmasi';

// Susun riwayat tampil dari tabel `riwayat_barter`
$riwayatTampil = [];
foreach ($riwayatRows as $idx => $rw) {
    $isPenjual = $rw['pengirim_tawaran'] === 'penjual';
    $danaItem  = max(0, (int)$rw['tambah_dana']);

    if ($isPenjual) {
        $detailLabel = 'Tambahan uang diminta:';
        $detailValue = formatRupiah($danaItem);
        $pesanItem   = $danaItem > 0
            ? 'Barang barter kamu sesuai, namun untuk menyamakan nilai saya minta tambahan dana sebesar ' . formatRupiah($danaItem) . '.'
            : 'Barang barter kamu sesuai, saya setuju tukar murni tanpa tambahan dana.';
    } else {
        $detailLabel = 'Menawarkan:';
        $detailValue = ringkasNamaProdukBarter((string)$barterRow['taw_nama'], 36);
        $pesanItem   = $danaItem > 0
            ? 'Saya menawarkan ' . (string)$barterRow['taw_nama'] . ' ditambah dana sebesar ' . formatRupiah($danaItem) . ' via Rekber Loot-E.'
            : 'Saya menawarkan tukar murni dengan ' . (string)$barterRow['taw_nama'] . '. Siap proses via Rekber Loot-E.';
    }

    $riwayatTampil[] = [
        'aktor'        => $isPenjual ? 'penjual' : 'pembeli',
        'judul'        => $isPenjual ? 'Penjual memberikan penawaran balik' : 'Kamu mengajukan barter',
        'status'       => $isPenjual ? 'Penawaran Balik' : 'Terkirim',
        'is_badge'     => $isPenjual && $idx === 0,
        'detail_label' => $detailLabel,
        'detail_value' => $detailValue,
        'waktu'        => formatTanggalIndoBarter((string)$rw['waktu'], true, true),
        'pesan'        => $pesanItem,
    ];
}

if (empty($riwayatTampil)) {
    $riwayatTampil[] = [
        'aktor'        => 'pembeli',
        'judul'        => 'Kamu mengajukan barter',
        'status'       => 'Terkirim',
        'is_badge'     => false,
        'detail_label' => 'Menawarkan:',
        'detail_value' => ringkasNamaProdukBarter((string)$barterRow['taw_nama'], 36),
        'waktu'        => formatTanggalIndoBarter($createdBase, true, true),
        'pesan'        => 'Pengajuan barter untuk ' . (string)$barterRow['inc_nama'] . ' telah dikirim ke penjual.',
    ];
}

// Statistik penjual
$totalUlasanToko  = (int)($sellerStats['total_ulasan_toko'] ?? 0);
$ratingTokoText   = $totalUlasanToko > 0
    ? number_format((float)$sellerStats['rating_toko'], 1) . ' / 5.0'
    : '0.0 / 5.0';
$ulasanTokoLabel  = $totalUlasanToko > 0
    ? $totalUlasanToko . ' Ulasan Toko'
    : 'Belum ada ulasan';

$totalTransaksi   = (int)($sellerStats['total_transaksi'] ?? 0);
$transaksiSelesai = (int)($sellerStats['transaksi_selesai'] ?? 0);
$persenSukses     = $totalTransaksi > 0
    ? (int)round(($transaksiSelesai / $totalTransaksi) * 100) . '%'
    : '100%';

$catSlug  = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$barterRow['inc_kategori']), 0, 5) ?: 'ITEM');
$idKode   = '#BAR-' . $catSlug . '-' . str_pad((string)$barterId, 4, '0', STR_PAD_LEFT);

$namaPenjual    = (string)$barterRow['penjual_nama'];
$inisialPenjual = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $namaPenjual), 0, 1) ?: 'L');
$kotaPenjual    = ekstrakKotaBarter($barterRow['penjual_alamat'] ?? null);
$kotaPembeli    = ekstrakKotaBarter($barterRow['pembeli_alamat'] ?? null);

$fotoIncar = !empty($barterRow['inc_foto']) ? (string)$barterRow['inc_foto'] : (string)($barterRow['inc_foto_galeri'] ?? '');
$fotoTawar = !empty($barterRow['taw_foto']) ? (string)$barterRow['taw_foto'] : (string)($barterRow['taw_foto_galeri'] ?? '');

$barangPembeli = [
    'id'            => (int)$barterRow['taw_id'],
    'nama'          => (string)$barterRow['taw_nama'],
    'nama_ringkas'  => ringkasNamaProdukBarter((string)$barterRow['taw_nama']),
    'kategori'      => (string)$barterRow['taw_kategori'],
    'kondisi_badge' => (string)$barterRow['taw_kondisi'],
    'pemilik'       => (string)$barterRow['pembeli_nama'],
    'kota'          => $kotaPembeli,
    'estimasi'      => $nilaiBarangKamu,
    'foto'          => $fotoTawar,
];

$produkTujuan = [
    'id'            => (int)$barterRow['inc_id'],
    'nama'          => (string)$barterRow['inc_nama'],
    'nama_ringkas'  => ringkasNamaProdukBarter((string)$barterRow['inc_nama']),
    'kategori'      => (string)$barterRow['inc_kategori'],
    'kondisi_badge' => (string)$barterRow['inc_kondisi'],
    'toko'          => $namaPenjual,
    'kota'          => $kotaPenjual,
    'harga_asli'    => $nilaiProdukTujuan,
    'proteksi'      => 'Rekber Proteksi Loot-E',
    'foto'          => $fotoIncar,
];

$penawaran = [
    'nilai_barang_kamu'     => $nilaiBarangKamu,
    'nilai_produk_tujuan'   => $nilaiProdukTujuan,
    'tambahan_uang_diminta' => $tambahanUangAktif,
    'biaya_escrow_barter'   => $biayaEscrowBarter,
    'total_nilai_penawaran' => $totalNilaiPenawaran,
    'catatan_penjual'       => $riwayatTampil[0]['pesan'],
];

$penjual = [
    'nama'             => $namaPenjual,
    'inisial'          => $inisialPenjual,
    'kota'             => $kotaPenjual,
    'online_terakhir'  => (int)($barterRow['penjual_verified'] ?? 0) === 1 ? 'Penjual Terverifikasi' : 'Penjual Loot-E',
    'verified'         => (int)($barterRow['penjual_verified'] ?? 0) === 1,
    'rating'           => $ratingTokoText,
    'total_ulasan'     => $ulasanTokoLabel,
    'transaksi_sukses' => $persenSukses,
    'garansi_toko'     => '7 hari pergantian unit apabila barang cacat pabrik atau tidak sesuai deskripsi.',
    'loote_guard'      => 'Uang tertahan di Rekber sampai Anda menekan konfirmasi terima barang.',
];

$tahapan = [
    [
        'label' => "Penawaran\nDikirim",
        'waktu' => $waktuStep1,
        'state' => 'done',
        'icon'  => 'ph-bold ph-check',
    ],
    [
        'label' => 'Ditinjau Penjual',
        'waktu' => $waktuStep2,
        'state' => $statusMeta['step2'],
        'icon'  => $statusMeta['step2'] === 'done' ? 'ph-bold ph-check' : 'ph-bold ph-arrows-clockwise',
    ],
    [
        'label' => "Keputusan\nPenjual",
        'waktu' => $waktuStep3,
        'state' => $statusMeta['step3'],
        'icon'  => $statusMeta['step3'] === 'done' ? 'ph-bold ph-check' : 'ph ph-scales',
    ],
];
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Status Barter - <?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?> | Loot-E</title>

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

<body class="bg-[#F4F5F7] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-10 py-8 sm:py-10 space-y-5">

        <!-- Judul Halaman -->
        <header class="pb-1">
            <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-tight">
                Status Barter
            </h1>
            <p class="text-xs sm:text-[13px] text-[#52525B] mt-1">
                Pantau perkembangan pertukaran barang milikmu dengan produk yang kamu inginkan.
            </p>
        </header>

        <!-- Kartu Perbandingan Barang Barter -->
        <section aria-label="Ringkasan produk barter" class="bg-white border border-gray-200/90 p-5 sm:p-6">
            <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-5">

                <!-- Dua Barang + Ikon Pertukaran -->
                <div class="flex flex-col md:flex-row md:items-center gap-4 lg:gap-6 flex-1 min-w-0">

                    <!-- Barang Milik Pembeli -->
                    <div class="flex items-start sm:items-center gap-4 min-w-0 flex-1">
                        <a href="detail_produk.php?id=<?= (int)$barangPembeli['id'] ?>" class="w-20 h-20 sm:w-[88px] sm:h-[88px] shrink-0 rounded-[4px] bg-[#F3F4F6] border border-gray-400/70 flex items-center justify-center overflow-hidden hover:border-brand-yellow transition">
                            <?php if ($barangPembeli['foto'] !== ''): ?>
                                <img src="<?= htmlspecialchars($barangPembeli['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="<?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                    width="88" height="88"
                                    class="w-full h-full object-contain" />
                            <?php else: ?>
                                <i class="ph <?= htmlspecialchars(kategoriIcon($barangPembeli['kategori']), ENT_QUOTES, 'UTF-8') ?> text-3xl text-gray-400" aria-hidden="true"></i>
                                <span class="sr-only">Foto <?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </a>

                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses($barangPembeli['kondisi_badge']), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($barangPembeli['kondisi_badge'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <h2 id="summary-buyer-item-name" class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                <a href="detail_produk.php?id=<?= (int)$barangPembeli['id'] ?>" class="hover:underline">
                                    <?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </h2>

                            <div class="flex flex-wrap items-center gap-1.5 text-xs text-[#52525B]">
                                <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                                    <i class="ph ph-storefront text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($barangPembeli['pemilik'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="text-gray-400" aria-hidden="true">&bull;</span>
                                <span class="inline-flex items-center gap-1 text-[#52525B]">
                                    <i class="ph ph-map-pin text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($barangPembeli['kota'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <p class="text-[11px] text-[#52525B] pt-0.5">
                                Estimasi Nilai:
                                <strong id="summary-buyer-item-price" class="text-xs font-extrabold text-[#272727] tabular-nums">
                                    Rp<?= number_format((int)$barangPembeli['estimasi'], 0, ',', '.') ?>
                                </strong>
                            </p>
                        </div>
                    </div>

                    <!-- Ikon Panah Tukar -->
                    <div class="flex items-center justify-center shrink-0 py-1 md:py-0 md:px-1" aria-hidden="true">
                        <i class="ph ph-arrows-left-right text-2xl text-[#272727]"></i>
                    </div>

                    <!-- Produk Tujuan Penjual -->
                    <div class="flex items-start sm:items-center gap-4 min-w-0 flex-[1.25]">
                        <a href="detail_produk.php?id=<?= (int)$produkTujuan['id'] ?>" class="w-20 h-20 sm:w-[88px] sm:h-[88px] shrink-0 rounded-[4px] bg-[#F3F4F6] border border-gray-400/70 flex items-center justify-center overflow-hidden hover:border-brand-yellow transition">
                            <?php if ($produkTujuan['foto'] !== ''): ?>
                                <img src="<?= htmlspecialchars($produkTujuan['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                    alt="<?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                    width="88" height="88"
                                    class="w-full h-full object-contain" />
                            <?php else: ?>
                                <i class="ph <?= htmlspecialchars(kategoriIcon($produkTujuan['kategori']), ENT_QUOTES, 'UTF-8') ?> text-3xl text-gray-400" aria-hidden="true"></i>
                                <span class="sr-only">Foto <?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </a>

                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-[3px] text-[10px] font-semibold leading-tight <?= htmlspecialchars(kondisiBadgeClasses($produkTujuan['kondisi_badge']), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($produkTujuan['kondisi_badge'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                <a href="detail_produk.php?id=<?= (int)$produkTujuan['id'] ?>" class="hover:underline">
                                    <?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?>
                                </a>
                            </h2>

                            <div class="flex flex-wrap items-center gap-1.5 text-xs text-[#52525B]">
                                <span class="inline-flex items-center gap-1 font-semibold text-[#272727]">
                                    <i class="ph ph-storefront text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($produkTujuan['toko'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="text-gray-400" aria-hidden="true">&bull;</span>
                                <span class="inline-flex items-center gap-1 text-[#52525B]">
                                    <i class="ph ph-map-pin text-[#52525B] text-xs" aria-hidden="true"></i>
                                    <?= htmlspecialchars($produkTujuan['kota'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </div>

                            <div class="flex items-center gap-1.5 text-[11px] font-medium text-[#272727] pt-0.5">
                                <i class="ph-fill ph-shield-check text-[#D97706] text-sm" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($produkTujuan['proteksi'], ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- Harga Asli Produk -->
                <div class="xl:text-right shrink-0 border-t xl:border-t-0 border-gray-100 pt-3 xl:pt-0 xl:pl-4">
                    <p class="text-[11px] text-[#52525B] font-medium">Harga Asli Produk</p>
                    <p class="text-lg sm:text-[22px] font-extrabold text-[#272727] tracking-tight leading-tight mt-0.5 tabular-nums">
                        <?= htmlspecialchars(formatRupiah((int)$produkTujuan['harga_asli']), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="text-[10px] text-[#52525B] mt-0.5">Belum termasuk ongkir</p>
                </div>

            </div>
        </section>

        <!-- Konten Utama 2 Kolom -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

            <!-- Kolom Kiri (8 Kolom): Perkembangan Barter & Riwayat Barter -->
            <div class="lg:col-span-8 space-y-5">

                <!-- Kartu 1: Perkembangan Barter -->
                <section aria-labelledby="heading-perkembangan-barter" class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <!-- Header Kartu -->
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-6">
                        <h2 id="heading-perkembangan-barter" class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-trend-up text-base text-[#272727]" aria-hidden="true"></i>
                            Perkembangan Barter
                        </h2>
                        <p class="text-[11px] text-[#52525B]">
                            ID Barter: <span class="font-bold text-[#272727]"><?= htmlspecialchars($idKode, ENT_QUOTES, 'UTF-8') ?></span>
                        </p>
                    </div>

                    <!-- Stepper 3 Tahap -->
                    <div class="px-2 sm:px-6 pt-1 pb-2">
                        <div class="relative">
                            <!-- Garis Penghubung Horizontal -->
                            <div class="grid grid-cols-2 absolute top-[17px] left-[16.666%] right-[16.666%] z-0" aria-hidden="true">
                                <div class="h-[2px] bg-brand-yellow"></div>
                                <div id="stepper-line-2" class="h-[2px] <?= $statusMeta['step3'] === 'done' ? 'bg-brand-yellow' : 'bg-gray-200' ?>"></div>
                            </div>

                            <ol class="relative z-10 grid grid-cols-3 gap-2 sm:gap-4 text-center">
                                <?php foreach ($tahapan as $idx => $step): ?>
                                    <?php
                                    $boxClass   = 'bg-[#F3F4F6] text-[#52525B]';
                                    $titleClass = 'font-semibold text-[#52525B]';
                                    if ($step['state'] === 'done') {
                                        $boxClass   = 'bg-[#272727] text-brand-yellow';
                                        $titleClass = 'font-bold text-[#272727]';
                                    } elseif ($step['state'] === 'active') {
                                        $boxClass   = 'bg-brand-yellow text-[#272727]';
                                        $titleClass = 'font-bold text-[#272727]';
                                    }
                                    ?>
                                    <li class="flex flex-col items-center">
                                        <div data-step-box="<?= (int)$idx ?>" class="w-9 h-9 rounded-lg flex items-center justify-center <?= $boxClass ?>">
                                            <i class="<?= htmlspecialchars($step['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm" aria-hidden="true"></i>
                                        </div>
                                        <p data-step-title="<?= (int)$idx ?>" class="text-[11px] sm:text-xs <?= $titleClass ?> mt-2.5 leading-snug whitespace-pre-line"><?= htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8') ?></p>
                                        <p data-step-time="<?= (int)$idx ?>" class="text-[10px] text-[#52525B] mt-1"><?= htmlspecialchars($step['waktu'], ENT_QUOTES, 'UTF-8') ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </div>
                    </div>

                    <hr class="border-gray-100 my-5" />

                    <!-- Badge Status & Countdown -->
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-2.5">
                        <span id="status-pill" class="bg-brand-yellow text-[#272727] text-[11px] font-bold px-2.5 py-0.5 rounded-[2px] inline-flex items-center gap-1.5">
                            <span class="w-1.5 h-1.5 rounded-full bg-[#272727]" aria-hidden="true"></span>
                            <span id="status-pill-text"><?= htmlspecialchars($statusMeta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                        <p class="text-[11px] text-[#52525B]">
                            <?= htmlspecialchars($countdownLabel, ENT_QUOTES, 'UTF-8') ?>
                            <span id="barter-countdown" class="font-bold text-[#DC2626] tabular-nums"><?= htmlspecialchars($countdownStr, ENT_QUOTES, 'UTF-8') ?></span>
                        </p>
                    </div>

                    <!-- Judul & Deskripsi Status -->
                    <h3 id="status-heading" class="text-base sm:text-[17px] font-bold text-[#272727] leading-snug">
                        <?= htmlspecialchars($statusMeta['judul'], ENT_QUOTES, 'UTF-8') ?>
                    </h3>
                    <p id="status-description" class="text-xs text-[#52525B] leading-relaxed mt-1">
                        <?= htmlspecialchars($statusMeta['deskripsi'], ENT_QUOTES, 'UTF-8') ?>
                    </p>

                    <!-- Perbandingan 3 Nilai Barter -->
                    <div class="bg-[#F4F5F7] p-4 sm:p-5 mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4 sm:gap-5">
                        <div>
                            <p class="text-[11px] text-[#52525B] font-medium">Nilai Barang Kamu:</p>
                            <p id="compare-buyer-value" class="text-lg sm:text-[20px] font-extrabold text-[#272727] leading-tight mt-1 tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['nilai_barang_kamu']), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p class="text-[11px] text-[#52525B] font-medium">Nilai Produk Tujuan:</p>
                            <p class="text-lg sm:text-[20px] font-extrabold text-[#272727] leading-tight mt-1 tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['nilai_produk_tujuan']), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p class="text-[11px] text-[#272727] font-semibold">Tambahan Uang Diminta:</p>
                            <p id="compare-cash-value" class="text-lg sm:text-[20px] font-extrabold text-[#272727] leading-tight mt-1 tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['tambahan_uang_diminta']), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                            <p class="text-[11px] text-[#52525B] mt-0.5">
                                <?= (int)$penawaran['tambahan_uang_diminta'] > 0 ? 'Untuk menyamakan nilai barter' : 'Tukar murni tanpa tambahan dana' ?>
                            </p>
                        </div>
                    </div>

                    <!-- Catatan Penjual -->
                    <blockquote id="seller-quote" class="border-l-2 border-brand-yellow pl-3.5 py-1 mt-4 text-xs italic text-[#52525B] leading-relaxed">
                        &ldquo;<?= htmlspecialchars($penawaran['catatan_penjual'], ENT_QUOTES, 'UTF-8') ?>&rdquo;
                    </blockquote>

                    <!-- Tombol Aksi Utama -->
                    <div id="barter-actions" class="flex flex-col sm:flex-row sm:items-center gap-3 mt-5">
                        <?php if ($statusKey === 'gagal'): ?>
                            <?php if ($statusProduk === 'tersedia' && $stokIncar > 0): ?>
                                <a href="form_barter.php?id=<?= (int)$produkTujuan['id'] ?>"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                    <span>Ajukan Barter Baru (Sisa Stok: <?= (int)$stokIncar ?>)</span>
                                </a>
                            <?php endif; ?>
                            <a href="search.php?barter=1"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <i class="ph ph-magnifying-glass text-sm" aria-hidden="true"></i>
                                <span>Cari Produk Serupa</span>
                            </a>
                        <?php elseif ($statusKey === 'pending'): ?>
                            <span class="bg-amber-50 border border-amber-200 text-amber-900 text-xs font-semibold px-4 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2">
                                <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                <span>Menunggu Respons Penjual</span>
                            </span>
                            <button type="button" id="btn-batalkan-penawaran"
                                class="bg-[#DC2626] hover:bg-[#B91C1C] text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center transition active:scale-[0.99]">
                                Batalkan Penawaran
                            </button>
                        <?php elseif ($statusKey === 'diterima'): ?>
                            <?php
                            if (empty($_SESSION['csrf_checkout'])) {
                                $_SESSION['csrf_checkout'] = bin2hex(random_bytes(32));
                            }
                            ?>
                            <form method="POST" action="checkout.php" class="flex-1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_checkout'], ENT_QUOTES, 'UTF-8') ?>" />
                                <input type="hidden" name="action" value="init_checkout" />
                                <input type="hidden" name="source" value="barter" />
                                <input type="hidden" name="barter_id" value="<?= (int)$barterId ?>" />
                                <button type="submit"
                                    class="w-full bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                    <span>Lanjut ke Checkout (<?= htmlspecialchars(formatRupiah((int)$penawaran['tambahan_uang_diminta']), ENT_QUOTES, 'UTF-8') ?>)</span>
                                </button>
                            </form>
                        <?php elseif (in_array($statusKey, ['ditolak', 'expired'], true)): ?>
                            <?php if ($statusKey === 'ditolak' && $cooldownDetik > 0): ?>
                                <button type="button" id="btn-ajukan-cooldown" disabled
                                    data-reoffer-url="form_barter.php?id=<?= (int)$produkTujuan['id'] ?>"
                                    class="bg-gray-200 text-[#52525B] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 opacity-80">
                                    <i class="ph ph-clock text-sm" aria-hidden="true"></i>
                                    <span>Tunggu Masa Jeda (<span id="cooldown-btn-timer" class="tabular-nums"><?= htmlspecialchars(substr($countdownStr, 3), ENT_QUOTES, 'UTF-8') ?></span>)</span>
                                </button>
                            <?php else: ?>
                                <a href="form_barter.php?id=<?= (int)$produkTujuan['id'] ?>"
                                    class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                    <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                    <span>Ajukan Barter Baru</span>
                                </a>
                            <?php endif; ?>
                            <a href="barter_buyer.php"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <span>Kembali ke Daftar Barter</span>
                            </a>
                        <?php else: ?>
                            <button type="button" id="btn-ajukan-barter-baru"
                                class="bg-[#272727] hover:bg-black text-white text-xs font-bold px-4 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <i class="ph ph-tag text-sm" aria-hidden="true"></i>
                                <span>Ajukan Barter Baru</span>
                            </button>
                            <button type="button" id="btn-terima-checkout"
                                class="bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]">
                                <i class="ph ph-shopping-bag text-sm" aria-hidden="true"></i>
                                <span id="btn-terima-label">Terima &amp; Checkout (<?= htmlspecialchars(formatRupiah((int)$penawaran['tambahan_uang_diminta']), ENT_QUOTES, 'UTF-8') ?>)</span>
                            </button>
                            <button type="button" id="btn-tolak-penawaran"
                                class="bg-[#DC2626] hover:bg-[#B91C1C] text-white text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] inline-flex items-center justify-center transition active:scale-[0.99]">
                                Tolak Penawaran
                            </button>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Kartu 2: Riwayat Barter -->
                <section aria-labelledby="heading-riwayat-barter" class="bg-white border border-gray-200/90 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                        <h2 id="heading-riwayat-barter" class="text-sm sm:text-[15px] font-bold text-[#272727] inline-flex items-center gap-2">
                            <i class="ph ph-clock-counter-clockwise text-base text-[#272727]" aria-hidden="true"></i>
                            Riwayat Barter
                        </h2>
                        <span class="text-[11px] text-[#52525B]">Catatan resmi barter</span>
                    </div>

                    <div id="riwayat-barter-list" class="space-y-3.5">
                        <?php foreach ($riwayatTampil as $item): ?>
                            <article class="bg-[#F4F5F7] border border-gray-200/70 p-4">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="text-xs font-bold text-[#272727] inline-flex items-center gap-2">
                                        <i class="ph <?= $item['aktor'] === 'penjual' ? 'ph-storefront' : 'ph-user' ?> text-sm text-[#272727]" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($item['judul'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </p>
                                    <?php if ($item['is_badge']): ?>
                                        <span class="bg-brand-yellow text-[#272727] text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                            <?= htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-[11px] text-[#52525B] font-medium">
                                            <?= htmlspecialchars($item['status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <div class="flex flex-wrap items-baseline justify-between gap-2 mt-2.5">
                                    <p class="text-sm font-bold text-[#272727]">
                                        <span><?= htmlspecialchars($item['detail_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="font-semibold text-[#272727]"><?= htmlspecialchars($item['detail_value'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </p>
                                    <time class="text-[11px] text-[#52525B]">
                                        <?= htmlspecialchars($item['waktu'], ENT_QUOTES, 'UTF-8') ?>
                                    </time>
                                </div>

                                <div class="bg-white border border-gray-200/80 px-3 py-2.5 mt-2.5 text-xs text-[#52525B] leading-relaxed">
                                    &ldquo;<?= htmlspecialchars($item['pesan'], ENT_QUOTES, 'UTF-8') ?>&rdquo;
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>

            </div>

            <!-- Kolom Kanan (4 Kolom): Ringkasan Barter, Informasi Penjual, Bantuan, Proteksi -->
            <aside class="lg:col-span-4 space-y-4">

                <!-- Kartu 1: Ringkasan Barter -->
                <section aria-labelledby="heading-ringkasan-barter" class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 id="heading-ringkasan-barter" class="text-sm font-bold text-[#272727]">Ringkasan Barter</h2>
                        <i class="ph ph-receipt text-[#52525B] text-base" aria-hidden="true"></i>
                    </div>

                    <dl class="divide-y divide-gray-100 text-xs">
                        <div class="flex items-start justify-between gap-3 py-2.5">
                            <dt class="text-[#52525B] leading-snug">
                                <span class="block text-[11px]">Barang yang kamu inginkan</span>
                                <span class="block font-bold text-[#272727] mt-0.5"><?= htmlspecialchars($produkTujuan['nama_ringkas'], ENT_QUOTES, 'UTF-8') ?></span>
                            </dt>
                            <dd class="font-bold text-[#272727] shrink-0 tabular-nums mt-0.5">
                                <?= htmlspecialchars(formatRupiah((int)$produkTujuan['harga_asli']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-start justify-between gap-3 py-2.5">
                            <dt class="text-[#52525B] leading-snug">
                                <span class="block text-[11px]">Barang yang kamu tawarkan</span>
                                <span id="ringkasan-buyer-item" class="block font-bold text-[#272727] mt-0.5"><?= htmlspecialchars($barangPembeli['nama_ringkas'], ENT_QUOTES, 'UTF-8') ?></span>
                            </dt>
                            <dd id="ringkasan-buyer-price" class="font-bold text-[#272727] shrink-0 tabular-nums mt-0.5">
                                <?= htmlspecialchars(formatRupiah((int)$barangPembeli['estimasi']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Tambahan Uang</dt>
                            <dd id="ringkasan-cash" class="font-bold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['tambahan_uang_diminta']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Biaya Layanan Escrow Barter</dt>
                            <dd class="font-bold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['biaya_escrow_barter']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-3">
                            <dt class="font-bold text-[#272727]">Total Nilai Penawaran</dt>
                            <dd id="ringkasan-total" class="text-base font-extrabold text-[#272727] tabular-nums">
                                <?= htmlspecialchars(formatRupiah((int)$penawaran['total_nilai_penawaran']), ENT_QUOTES, 'UTF-8') ?>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Status Negosiasi</dt>
                            <dd>
                                <span id="ringkasan-status-badge" class="bg-brand-yellow text-[#272727] text-[10px] font-bold px-2.5 py-0.5 rounded-[2px]">
                                    <?= htmlspecialchars($statusMeta['badge'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 py-2.5">
                            <dt class="text-[#52525B]">Metode Transaksi</dt>
                            <dd class="font-bold text-[#272727] inline-flex items-center gap-1">
                                <i class="ph ph-lock-simple text-xs text-[#272727]" aria-hidden="true"></i>
                                Rekber Loot-E Escrow
                            </dd>
                        </div>

                        <div class="flex items-center justify-between gap-2 pt-2.5">
                            <dt class="text-[#52525B]">Tanggal Mulai</dt>
                            <dd class="font-medium text-[#272727]"><?= htmlspecialchars($tanggalMulai, ENT_QUOTES, 'UTF-8') ?></dd>
                        </div>
                    </dl>
                </section>

                <!-- Kartu 2: Informasi Penjual -->
                <section aria-labelledby="heading-info-penjual" class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-center justify-between pb-3.5 border-b border-gray-100">
                        <h2 id="heading-info-penjual" class="text-sm font-bold text-[#272727]">Informasi Penjual</h2>
                        <i class="ph ph-storefront text-[#52525B] text-base" aria-hidden="true"></i>
                    </div>

                    <div class="flex items-center gap-3 mt-4">
                        <div class="w-10 h-10 rounded-full bg-[#272727] text-white flex items-center justify-center font-bold text-sm shrink-0" aria-hidden="true">
                            <?= htmlspecialchars($penjual['inisial'], ENT_QUOTES, 'UTF-8') ?>
                        </div>
                        <div class="min-w-0">
                            <p class="text-sm font-bold text-[#272727] inline-flex items-center gap-1.5">
                                <span class="truncate"><?= htmlspecialchars($penjual['nama'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ($penjual['verified']): ?>
                                    <i class="ph-fill ph-seal-check text-brand-yellow text-sm shrink-0" title="Verified Seller" aria-hidden="true"></i>
                                <?php endif; ?>
                            </p>
                            <p class="text-[11px] text-[#52525B] mt-0.5">
                                <?= htmlspecialchars($penjual['kota'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars($penjual['online_terakhir'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <!-- Statistik Toko -->
                    <div class="grid grid-cols-2 gap-2.5 mt-4">
                        <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                            <p class="text-xs sm:text-[13px] font-extrabold text-[#272727] inline-flex items-center justify-center gap-1">
                                <i class="ph-fill ph-star text-[#D97706] text-xs" aria-hidden="true"></i>
                                <?= htmlspecialchars($penjual['rating'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                            <p class="text-[10px] text-[#52525B] mt-0.5"><?= htmlspecialchars($penjual['total_ulasan'], ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <div class="bg-[#F4F5F7] py-3 px-2 text-center">
                            <p class="text-xs sm:text-[13px] font-extrabold text-[#272727]">
                                <?= htmlspecialchars($penjual['transaksi_sukses'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                            <p class="text-[10px] text-[#52525B] mt-0.5">Transaksi Sukses</p>
                        </div>
                    </div>

                    <!-- Garansi & Loot-E Guard -->
                    <ul class="space-y-2.5 mt-4 pt-4 border-t border-gray-100 text-[11px] text-[#52525B] leading-relaxed">
                        <li class="flex items-start gap-2">
                            <i class="ph ph-shield-check text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span>
                                <strong class="text-[#272727] font-semibold">Garansi Toko:</strong>
                                <?= htmlspecialchars($penjual['garansi_toko'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </li>
                        <li class="flex items-start gap-2">
                            <i class="ph ph-lock-key text-[#272727] text-sm shrink-0 mt-0.5" aria-hidden="true"></i>
                            <span>
                                <strong class="text-[#272727] font-semibold">Loot-E Guard:</strong>
                                <?= htmlspecialchars($penjual['loote_guard'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </li>
                    </ul>
                </section>

                <!-- Kartu 3: Butuh Bantuan Barter? -->
                <section aria-labelledby="heading-bantuan-barter" class="bg-white border border-gray-200/90 p-5">
                    <div class="flex items-start gap-3">
                        <i class="ph ph-question text-[#52525B] text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                        <div class="min-w-0">
                            <h2 id="heading-bantuan-barter" class="text-xs font-bold text-[#272727]">Butuh Bantuan Barter?</h2>
                            <p class="text-[11px] text-[#52525B] leading-relaxed mt-1">
                                Punya pertanyaan seputar kesepakatan harga atau perlindungan garansi? Tim CS Loot-E siap melayani 24/7.
                            </p>
                            <a href="help.php" class="inline-flex items-center gap-1 text-[11px] font-bold text-[#272727] hover:underline transition mt-2.5">
                                Hubungi Bantuan Loot-E
                                <span aria-hidden="true">&rarr;</span>
                            </a>
                        </div>
                    </div>
                </section>

                <!-- Kartu 4: Rekber Loot-E Protection -->
                <section aria-labelledby="heading-rekber-protection" class="bg-gradient-to-br from-[#FFFDF2] via-[#FEF6D6] to-[#FDEEA8] border border-[#F5E08E] p-5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 id="heading-rekber-protection" class="text-xs font-bold text-[#272727] inline-flex items-center gap-1.5">
                            <i class="ph ph-shield-check text-[#272727] text-base" aria-hidden="true"></i>
                            Rekber Loot-E Protection
                        </h2>
                        <span class="bg-brand-yellow text-[#272727] text-[9px] font-extrabold uppercase tracking-wider px-2 py-0.5 rounded-[2px]">
                            AMAN
                        </span>
                    </div>
                    <p class="text-[11px] text-[#374151] leading-relaxed mt-2">
                        Transaksi menggunakan sistem perlindungan Loot-E untuk membantu menjaga keamanan proses jual beli.
                    </p>
                    <div class="grid grid-cols-2 gap-2 mt-3.5">
                        <div class="bg-white border border-[#F3E5AB] px-2.5 py-2 flex items-center gap-1.5">
                            <i class="ph ph-lock-simple text-[#272727] text-xs shrink-0" aria-hidden="true"></i>
                            <span class="text-[10px] font-bold text-[#272727] leading-tight">Garansi Uang Kembali</span>
                        </div>
                        <div class="bg-white border border-[#F3E5AB] px-2.5 py-2 flex items-center gap-1.5">
                            <i class="ph ph-clock-countdown text-[#272727] text-xs shrink-0" aria-hidden="true"></i>
                            <span class="text-[10px] font-bold text-[#272727] leading-tight">Cek Fisik 2x24 Jam</span>
                        </div>
                    </div>
                </section>

            </aside>
        </div>

    </main>

    <!-- Dialog Modal: Ajukan Barter Baru -->
    <dialog id="modal-barter-baru" aria-labelledby="modal-barter-title" class="p-6 bg-white rounded-md border border-gray-300 shadow-2xl w-[calc(100%-2rem)] max-w-md backdrop:bg-black/40">
        <form id="form-barter-baru" method="POST" action="status_barter.php?id=<?= (int)$barterId ?>" novalidate class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfBarter, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="action" value="ajukan_barter_baru" />
            <input type="hidden" name="barter_id" value="<?= (int)$barterId ?>" />

            <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
                <h3 id="modal-barter-title" class="text-base font-bold text-[#272727]">Ajukan Barter Baru</h3>
                <button type="button" data-close-dialog="modal-barter-baru" class="text-[#52525B] hover:text-[#272727] p-1 font-bold text-lg" aria-label="Tutup dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <p class="text-xs text-[#52525B] leading-relaxed">
                Sesuaikan barang dari katalogmu atau nominal tambahan uang untuk penawaran barter baru terhadap <strong class="text-[#272727]"><?= htmlspecialchars($produkTujuan['nama'], ENT_QUOTES, 'UTF-8') ?></strong>.
            </p>

            <div id="error-barter-baru" role="alert" class="hidden bg-red-50 border border-red-200 text-red-800 px-3 py-2 text-xs font-medium rounded-sm"></div>

            <div>
                <label for="select-barang-barter" class="block text-xs font-semibold text-[#272727] mb-1">Barang dari Katalog Saya</label>
                <select id="select-barang-barter" name="id_produk_ditawarkan"
                    class="w-full border border-gray-300 rounded-sm p-2.5 text-xs sm:text-sm text-[#272727] bg-white focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30">
                    <?php if (!empty($katalogSaya)): ?>
                        <?php foreach ($katalogSaya as $kat): ?>
                            <option value="<?= (int)$kat['id'] ?>" <?= (int)$kat['id'] === (int)$barangPembeli['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$kat['nama_produk'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(formatRupiah((int)$kat['harga']), ENT_QUOTES, 'UTF-8') ?>)
                            </option>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <option value="<?= (int)$barangPembeli['id'] ?>" selected>
                            <?= htmlspecialchars($barangPembeli['nama'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(formatRupiah((int)$barangPembeli['estimasi']), ENT_QUOTES, 'UTF-8') ?>)
                        </option>
                    <?php endif; ?>
                </select>
            </div>

            <div>
                <label for="input-tambahan-baru" class="block text-xs font-semibold text-[#272727] mb-1">Nominal Tambahan Uang (Rp)</label>
                <input
                    type="number"
                    id="input-tambahan-baru"
                    name="tambah_dana"
                    value="<?= (int)$penawaran['tambahan_uang_diminta'] ?>"
                    min="0"
                    max="2000000000"
                    step="1000"
                    class="w-full border border-gray-300 rounded-sm p-2.5 text-sm text-[#272727] focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30" />
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-dialog="modal-barter-baru" class="px-4 py-2 min-h-[40px] border border-gray-300 rounded-sm text-xs font-bold text-[#272727] hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="submit" id="submit-barter-baru" class="px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition">
                    Kirim Barter Baru
                </button>
            </div>
        </form>
    </dialog>

    <!-- Dialog Modal: Konfirmasi Terima / Tolak -->
    <dialog id="modal-konfirmasi-aksi" aria-labelledby="modal-konfirmasi-title" class="p-6 bg-white rounded-md border border-gray-300 shadow-2xl w-[calc(100%-2rem)] max-w-sm backdrop:bg-black/40">
        <div class="space-y-4">
            <div class="flex items-center justify-between border-b border-gray-200 pb-2.5">
                <h3 id="modal-konfirmasi-title" class="text-base font-bold text-[#272727]">Konfirmasi Aksi</h3>
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="text-[#52525B] hover:text-[#272727] p-1 font-bold text-lg" aria-label="Tutup dialog">
                    <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>
            <p id="modal-konfirmasi-desc" class="text-xs text-[#52525B] leading-relaxed"></p>
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" data-close-dialog="modal-konfirmasi-aksi" class="px-4 py-2 min-h-[40px] border border-gray-300 rounded-sm text-xs font-bold text-[#272727] hover:bg-gray-100 transition">
                    Batal
                </button>
                <button type="button" id="btn-konfirmasi-ya" class="px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition">
                    Ya, Lanjutkan
                </button>
            </div>
        </div>
    </dialog>

    <!-- Notifikasi Toast Interaktif -->
    <div id="toast-msg" class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm" role="status" aria-live="polite">
        <div class="flex items-center gap-2">
            <i class="ph ph-check-circle text-brand-yellow text-base shrink-0" aria-hidden="true"></i>
            <span id="toast-text">Status diperbarui</span>
        </div>
    </div>

    <!-- Footer Standar Loot-E -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const barterId = <?= (int)$barterId ?>;
            const csrfToken = <?= json_encode($csrfBarter, JSON_UNESCAPED_UNICODE) ?>;
            const penjualNama = <?= json_encode($penjual['nama'], JSON_UNESCAPED_UNICODE) ?>;

            // Countdown timer (berlaku untuk batas_waktu aktif maupun masa jeda 30 menit pasca ditolak)
            const countdownEl = document.getElementById('barter-countdown');
            const cooldownBtn = document.getElementById('btn-ajukan-cooldown');
            const cooldownBtnTimer = document.getElementById('cooldown-btn-timer');
            if (countdownEl) {
                const parts = countdownEl.textContent.trim().split(':').map(Number);
                if (parts.length === 3 && parts.every(function(n) { return !isNaN(n); })) {
                    let remaining = parts[0] * 3600 + parts[1] * 60 + parts[2];
                    if (remaining > 0) {
                        const timerHandle = setInterval(function() {
                            if (remaining <= 0) {
                                clearInterval(timerHandle);
                                return;
                            }
                            remaining -= 1;
                            const h = String(Math.floor(remaining / 3600)).padStart(2, '0');
                            const m = String(Math.floor((remaining % 3600) / 60)).padStart(2, '0');
                            const s = String(remaining % 60).padStart(2, '0');
                            countdownEl.textContent = h + ':' + m + ':' + s;
                            if (cooldownBtnTimer) {
                                cooldownBtnTimer.textContent = m + ':' + s;
                            }
                            if (remaining === 0 && cooldownBtn) {
                                const link = document.createElement('a');
                                link.href = cooldownBtn.getAttribute('data-reoffer-url') || 'barter_buyer.php';
                                link.className = 'bg-brand-yellow hover:brightness-95 text-[#272727] text-xs font-bold px-5 py-2.5 min-h-[44px] sm:min-h-[40px] flex-1 inline-flex items-center justify-center gap-2 transition active:scale-[0.99]';
                                link.innerHTML = '<i class="ph ph-tag text-sm" aria-hidden="true"></i><span>Ajukan Barter Baru</span>';
                                cooldownBtn.replaceWith(link);
                            }
                        }, 1000);
                    }
                }
            }

            const modalBarterBaru = document.getElementById('modal-barter-baru');
            const formBarterBaru = document.getElementById('form-barter-baru');
            const inputTambahan = document.getElementById('input-tambahan-baru');
            const errorBarter = document.getElementById('error-barter-baru');
            const submitBarterBtn = document.getElementById('submit-barter-baru');

            const modalKonfirmasi = document.getElementById('modal-konfirmasi-aksi');
            const modalKonfirmasiTitle = document.getElementById('modal-konfirmasi-title');
            const modalKonfirmasiDesc = document.getElementById('modal-konfirmasi-desc');
            const btnKonfirmasiYa = document.getElementById('btn-konfirmasi-ya');

            const btnAjukanBaru = document.getElementById('btn-ajukan-barter-baru');
            const btnTerima = document.getElementById('btn-terima-checkout');
            const btnBatalkan = document.getElementById('btn-batalkan-penawaran');
            const btnTolak = document.getElementById('btn-tolak-penawaran');

            const toast = document.getElementById('toast-msg');
            const toastText = document.getElementById('toast-text');
            let toastTimer = null;
            let pendingConfirmAction = null;

            function showToast(message) {
                if (!toast || !toastText || !message) return;
                toastText.textContent = message;
                toast.classList.remove('hidden');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 4000);
            }

            function submitBarterAction(action) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = 'status_barter.php?id=' + barterId;
                form.className = 'hidden';

                const fields = {
                    csrf_token: csrfToken,
                    action: action,
                    barter_id: String(barterId)
                };

                Object.keys(fields).forEach(function(key) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = key;
                    input.value = fields[key];
                    form.appendChild(input);
                });

                document.body.appendChild(form);
                form.submit();
            }

            // Tutup modal via tombol close atau klik backdrop
            document.querySelectorAll('[data-close-dialog]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const targetId = this.getAttribute('data-close-dialog');
                    const dlg = targetId ? document.getElementById(targetId) : null;
                    if (dlg && dlg.open) dlg.close();
                });
            });

            [modalBarterBaru, modalKonfirmasi].forEach(function(dlg) {
                if (!dlg) return;
                dlg.addEventListener('click', function(e) {
                    const rect = dlg.getBoundingClientRect();
                    const outside = e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom;
                    if (outside) dlg.close();
                });
            });

            if (btnAjukanBaru && modalBarterBaru) {
                btnAjukanBaru.addEventListener('click', function() {
                    if (errorBarter) errorBarter.classList.add('hidden');
                    modalBarterBaru.showModal();
                });
            }

            if (formBarterBaru) {
                formBarterBaru.addEventListener('submit', function(e) {
                    const tambahan = inputTambahan ? parseInt(inputTambahan.value || '0', 10) : 0;
                    if (isNaN(tambahan) || tambahan < 0) {
                        e.preventDefault();
                        if (errorBarter) {
                            errorBarter.textContent = 'Masukkan nominal tambahan uang yang valid (minimal Rp 0).';
                            errorBarter.classList.remove('hidden');
                        }
                        return;
                    }
                    if (submitBarterBtn) submitBarterBtn.disabled = true;
                });
            }

            if (btnTerima && modalKonfirmasi) {
                btnTerima.addEventListener('click', function() {
                    pendingConfirmAction = 'terima_barter';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Terima & Lanjut Checkout';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Kamu akan menyetujui penawaran balik barter dari ' + penjualNama + ' dan melanjutkan ke tahap checkout via Rekber Loot-E.';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Terima & Checkout';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-brand-yellow rounded-sm text-[#272727] text-xs font-bold hover:brightness-95 transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnBatalkan && modalKonfirmasi) {
                btnBatalkan.addEventListener('click', function() {
                    pendingConfirmAction = 'batalkan_penawaran';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Batalkan Penawaran Barter';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Yakin ingin membatalkan penawaran barter ini? Kamu dapat langsung mengajukan barter baru setelahnya tanpa masa jeda.';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Batalkan Penawaran';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-[#DC2626] rounded-sm text-white text-xs font-bold hover:bg-[#B91C1C] transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnTolak && modalKonfirmasi) {
                btnTolak.addEventListener('click', function() {
                    pendingConfirmAction = 'tolak_penawaran';
                    if (modalKonfirmasiTitle) modalKonfirmasiTitle.textContent = 'Tolak Penawaran Barter';
                    if (modalKonfirmasiDesc) modalKonfirmasiDesc.textContent = 'Yakin ingin menolak penawaran balik barter dari penjual ini?';
                    if (btnKonfirmasiYa) {
                        btnKonfirmasiYa.textContent = 'Ya, Tolak Penawaran';
                        btnKonfirmasiYa.className = 'px-4 py-2 min-h-[40px] bg-[#DC2626] rounded-sm text-white text-xs font-bold hover:bg-[#B91C1C] transition';
                    }
                    modalKonfirmasi.showModal();
                });
            }

            if (btnKonfirmasiYa && modalKonfirmasi) {
                btnKonfirmasiYa.addEventListener('click', function() {
                    if (!pendingConfirmAction) return;
                    btnKonfirmasiYa.disabled = true;
                    modalKonfirmasi.close();
                    submitBarterAction(pendingConfirmAction);
                });
            }

            const initialFlash = <?= json_encode($barterFlashMessage, JSON_UNESCAPED_UNICODE) ?>;
            if (initialFlash) {
                showToast(initialFlash);
            }
        })();
    </script>
</body>

</html>
