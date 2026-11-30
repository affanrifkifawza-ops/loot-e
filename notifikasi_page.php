<?php
require_once "auth.php";

// Pastikan pengguna sudah login
if (!isLoggedIn()) {
    header("Location: login.php?redirect=notifikasi_page.php");
    exit;
}

$db = getDbConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

// Sinkronkan data user terbaru dari database
$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, is_verified, created_at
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
$isVerified = $currentUser['is_verified'] === 1;

$accountActiveMenu = 'notifikasi';
$accountSidebarUser = [
    'nama'        => $currentUser['nama'],
    'email'       => $currentUser['email'],
    'is_verified' => $currentUser['is_verified'],
];

// CSRF token untuk aksi terima/tolak negosiasi & barter
if (empty($_SESSION['csrf_notif'])) {
    $_SESSION['csrf_notif'] = bin2hex(random_bytes(32));
}
$csrfNotif = $_SESSION['csrf_notif'];

// Flash message (PRG)
$flash = null;
if (!empty($_SESSION['notif_flash']) && is_array($_SESSION['notif_flash'])) {
    $flash = $_SESSION['notif_flash'];
    unset($_SESSION['notif_flash']);
}

/**
 * Format tanggal notifikasi (contoh: 14 Okt 2025, 10:15 WIB).
 */
function formatTanggalNotif(?string $datetime): string
{
    if (empty($datetime)) {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return (string)$datetime;
    }
    static $bulan = [
        1  => 'Jan', 2  => 'Feb', 3  => 'Mar', 4  => 'Apr',
        5  => 'Mei', 6  => 'Jun', 7  => 'Jul', 8  => 'Agu',
        9  => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y, H:i', $ts) . ' WIB';
}

// Proses aksi POST (Terima / Tolak pengajuan negosiasi atau barter oleh penjual)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $actionType  = (string)($_POST['action_type'] ?? '');
    $targetId    = (int)($_POST['target_id'] ?? 0);

    if (!hash_equals($csrfNotif, $postedToken)) {
        $_SESSION['notif_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: notifikasi_page.php");
        exit;
    }

    if ($targetId > 0 && in_array($actionType, ['accept_nego', 'reject_nego', 'accept_barter', 'reject_barter'], true)) {
        try {
            $db->beginTransaction();

            if ($actionType === 'accept_nego' || $actionType === 'reject_nego') {
                $stmtLock = $db->prepare("
                    SELECT n.id, n.id_pembeli, n.id_produk, n.kuantitas, n.status,
                           pr.id_penjual, pr.nama_produk, pr.harga AS harga_produk, pr.stok, pr.status_produk
                    FROM negosiasi n
                    JOIN produk pr ON pr.id = n.id_produk
                    WHERE n.id = ?
                    FOR UPDATE
                ");
                $stmtLock->execute([$targetId]);
                $negoRow = $stmtLock->fetch();

                if (!$negoRow || (int)$negoRow['id_penjual'] !== $userId) {
                    throw new RuntimeException('Pengajuan negosiasi tidak ditemukan atau bukan milik tokomu.');
                }
                if (!in_array($negoRow['status'], ['pending', 'counter_offer'], true)) {
                    throw new RuntimeException('Pengajuan negosiasi ini sudah diproses sebelumnya.');
                }

                if ($actionType === 'accept_nego') {
                    if ($negoRow['status_produk'] !== 'tersedia' || (int)$negoRow['stok'] < (int)$negoRow['kuantitas']) {
                        throw new RuntimeException('Stok produk tidak mencukupi untuk menerima negosiasi.');
                    }

                    $stmtLatest = $db->prepare("
                        SELECT harga
                        FROM riwayat_negosiasi
                        WHERE id_negosiasi = ?
                        ORDER BY waktu DESC, id DESC
                        LIMIT 1
                    ");
                    $stmtLatest->execute([$targetId]);
                    $latestPrice = (int)($stmtLatest->fetchColumn() ?: $negoRow['harga_produk']);

                    $stmtUpd = $db->prepare("
                        UPDATE negosiasi
                        SET status = 'diterima', harga_deal = ?
                        WHERE id = ?
                    ");
                    $stmtUpd->execute([$latestPrice, $targetId]);
                    $msg = 'Penawaran negosiasi untuk ' . $negoRow['nama_produk'] . ' berhasil diterima.';
                } else {
                    $stmtUpd = $db->prepare("
                        UPDATE negosiasi
                        SET status = 'ditolak'
                        WHERE id = ?
                    ");
                    $stmtUpd->execute([$targetId]);
                    $msg = 'Penawaran negosiasi untuk ' . $negoRow['nama_produk'] . ' telah ditolak.';
                }
            } else {
                $stmtLock = $db->prepare("
                    SELECT b.id, b.id_pembeli, b.id_produk_diincar, b.kuantitas_diincar, b.status,
                           pr.id_penjual, pr.nama_produk, pr.stok, pr.status_produk
                    FROM barter b
                    JOIN produk pr ON pr.id = b.id_produk_diincar
                    WHERE b.id = ?
                    FOR UPDATE
                ");
                $stmtLock->execute([$targetId]);
                $barterRow = $stmtLock->fetch();

                if (!$barterRow || (int)$barterRow['id_penjual'] !== $userId) {
                    throw new RuntimeException('Pengajuan barter tidak ditemukan atau bukan milik tokomu.');
                }
                if (!in_array($barterRow['status'], ['pending', 'counter_offer'], true)) {
                    throw new RuntimeException('Pengajuan barter ini sudah diproses sebelumnya.');
                }

                if ($actionType === 'accept_barter') {
                    if ($barterRow['status_produk'] !== 'tersedia' || (int)$barterRow['stok'] < (int)$barterRow['kuantitas_diincar']) {
                        throw new RuntimeException('Stok produk tidak mencukupi untuk menerima barter.');
                    }

                    $stmtLatest = $db->prepare("
                        SELECT tambah_dana
                        FROM riwayat_barter
                        WHERE id_barter = ?
                        ORDER BY waktu DESC, id DESC
                        LIMIT 1
                    ");
                    $stmtLatest->execute([$targetId]);
                    $latestDana = (int)($stmtLatest->fetchColumn() ?: 0);

                    $stmtUpd = $db->prepare("
                        UPDATE barter
                        SET status = 'diterima', tambah_dana_deal = ?
                        WHERE id = ?
                    ");
                    $stmtUpd->execute([$latestDana, $targetId]);
                    $msg = 'Pengajuan barter untuk ' . $barterRow['nama_produk'] . ' berhasil diterima.';
                } else {
                    $stmtUpd = $db->prepare("
                        UPDATE barter
                        SET status = 'ditolak'
                        WHERE id = ?
                    ");
                    $stmtUpd->execute([$targetId]);
                    $msg = 'Pengajuan barter untuk ' . $barterRow['nama_produk'] . ' telah ditolak.';
                }
            }

            $db->commit();
            $_SESSION['notif_flash'] = ['type' => 'success', 'message' => $msg];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $_SESSION['notif_flash'] = [
                'type'    => 'error',
                'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memproses notifikasi. Silakan coba lagi.',
            ];
        }
    }

    header("Location: notifikasi_page.php");
    exit;
}

// Kumpulkan seluruh notifikasi dari database (tanpa data fallback/mock)
$notifications = [];

// 1. Notifikasi Negosiasi (sebagai penjual maupun pembeli)
$stmtNego = $db->prepare("
    SELECT n.id, n.id_pembeli, n.id_produk, n.harga_deal, n.status, n.created_at, n.updated_at,
           pr.id_penjual, pr.nama_produk, pr.foto, kt.nama_kategori,
           pembeli.nama AS nama_pembeli,
           (
               SELECT rn.harga
               FROM riwayat_negosiasi rn
               WHERE rn.id_negosiasi = n.id
               ORDER BY rn.waktu DESC, rn.id DESC
               LIMIT 1
           ) AS tawaran_terakhir
    FROM negosiasi n
    JOIN produk pr ON pr.id = n.id_produk
    LEFT JOIN kategori kt ON kt.id = pr.id_kategori
    JOIN pengguna pembeli ON pembeli.id = n.id_pembeli
    WHERE n.id_pembeli = ? OR pr.id_penjual = ?
    ORDER BY n.updated_at DESC, n.id DESC
    LIMIT 20
");
$stmtNego->execute([$userId, $userId]);
foreach ($stmtNego->fetchAll() as $row) {
    $isSeller   = (int)$row['id_penjual'] === $userId;
    $status     = (string)$row['status'];
    $eventTime  = (string)($row['updated_at'] ?: $row['created_at']);
    $hargaTawar = (int)($row['harga_deal'] ?: $row['tawaran_terakhir'] ?: 0);

    if ($isSeller && in_array($status, ['pending', 'counter_offer'], true)) {
        $notifications[] = [
            'id'             => 'nego-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => true,
            'badge_label'    => 'Negosiasi',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Undangan Negosiasi',
            'title'          => $row['nama_pembeli'] . ' mengajakmu bernegosiasi untuk ' . $row['nama_produk'] . '.',
            'meta_icon'      => 'ph-tag',
            'meta_prefix'    => $status === 'counter_offer' ? 'Penawaran terbaru:' : 'Penawaran awal:',
            'meta_highlight' => $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '',
            'desc'           => '',
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => (string)($row['nama_kategori'] ?? ''),
            'foto'           => (string)($row['foto'] ?? ''),
            'thumb_icon'     => '',
            'actions'        => [
                ['type' => 'post', 'action_type' => 'reject_nego', 'label' => 'Tolak', 'style' => 'outline', 'icon' => ''],
                ['type' => 'post', 'action_type' => 'accept_nego', 'label' => 'Terima Negosiasi', 'style' => 'yellow', 'icon' => ''],
            ],
        ];
    } else {
        $subtitleMap = [
            'pending'       => 'Menunggu Tinjauan Penjual',
            'counter_offer' => 'Penawaran Balik',
            'diterima'      => 'Negosiasi Disetujui',
            'ditolak'       => 'Negosiasi Ditolak',
            'expired'       => 'Negosiasi Kedaluwarsa',
            'gagal'         => 'Negosiasi Ditutup',
        ];
        $descMap = [
            'pending'       => 'Penawaran harga sedang menunggu respons penjual.',
            'counter_offer' => 'Penjual mengirimkan penawaran balik. Segera tinjau penawaran ini.',
            'diterima'      => 'Harga negosiasi disepakati. Pembeli dapat melanjutkan ke proses checkout.',
            'ditolak'       => 'Penawaran negosiasi belum disepakati.',
            'expired'       => 'Batas waktu negosiasi telah habis.',
            'gagal'         => 'Negosiasi ditutup otomatis karena stok tidak mencukupi atau produk nonaktif.',
        ];
        $isUnreadBuyer = !$isSeller && $status === 'counter_offer';
        $detailHref    = !$isSeller
            ? ('status_negosiasi.php?id=' . (int)$row['id'])
            : ('detail_produk.php?id=' . (int)$row['id_produk']);

        $notifications[] = [
            'id'             => 'nego-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => $isUnreadBuyer,
            'badge_label'    => 'Negosiasi',
            'badge_variant'  => $isUnreadBuyer ? 'amber' : 'neutral',
            'subtitle'       => $subtitleMap[$status] ?? 'Pembaruan Negosiasi',
            'title'          => 'Negosiasi ' . $row['nama_produk'] . '.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $descMap[$status] ?? 'Status negosiasi diperbarui.',
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => (string)($row['nama_kategori'] ?? ''),
            'foto'           => (string)($row['foto'] ?? ''),
            'thumb_icon'     => '',
            'actions'        => [
                ['type' => 'link', 'href' => $detailHref, 'label' => 'Lihat Detail', 'style' => 'dark', 'icon' => 'ph-eye'],
            ],
        ];
    }
}

// 2. Notifikasi Barter (sebagai penjual maupun pembeli)
$stmtBarter = $db->prepare("
    SELECT b.id, b.id_pembeli, b.id_produk_diincar, b.status, b.created_at, b.updated_at,
           pr.id_penjual, pr.nama_produk AS nama_produk_diincar, pr.foto, kt.nama_kategori,
           pr_tawar.nama_produk AS nama_produk_ditawarkan,
           pembeli.nama AS nama_pembeli
    FROM barter b
    JOIN produk pr ON pr.id = b.id_produk_diincar
    JOIN produk pr_tawar ON pr_tawar.id = b.id_produk_ditawarkan
    LEFT JOIN kategori kt ON kt.id = pr.id_kategori
    JOIN pengguna pembeli ON pembeli.id = b.id_pembeli
    WHERE b.id_pembeli = ? OR pr.id_penjual = ?
    ORDER BY b.updated_at DESC, b.id DESC
    LIMIT 20
");
$stmtBarter->execute([$userId, $userId]);
foreach ($stmtBarter->fetchAll() as $row) {
    $isSeller  = (int)$row['id_penjual'] === $userId;
    $status    = (string)$row['status'];
    $eventTime = (string)($row['updated_at'] ?: $row['created_at']);

    if ($isSeller && in_array($status, ['pending', 'counter_offer'], true)) {
        $notifications[] = [
            'id'             => 'barter-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => true,
            'badge_label'    => 'Barter',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Pengajuan Barter',
            'title'          => $row['nama_pembeli'] . ' mengajukan barter untuk ' . $row['nama_produk_diincar'] . '.',
            'meta_icon'      => 'ph-tag',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => 'Barang ditawarkan: ' . $row['nama_produk_ditawarkan'] . '.',
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => (string)($row['nama_kategori'] ?? ''),
            'foto'           => (string)($row['foto'] ?? ''),
            'thumb_icon'     => '',
            'actions'        => [
                ['type' => 'post', 'action_type' => 'reject_barter', 'label' => 'Tolak', 'style' => 'outline', 'icon' => ''],
                ['type' => 'post', 'action_type' => 'accept_barter', 'label' => 'Terima Barter', 'style' => 'yellow', 'icon' => ''],
            ],
        ];
    } else {
        $subtitleMap = [
            'pending'       => 'Menunggu Tinjauan Penjual',
            'counter_offer' => 'Penawaran Balik Barter',
            'diterima'      => 'Barter Disetujui',
            'ditolak'       => 'Barter Ditolak',
            'expired'       => 'Barter Kedaluwarsa',
            'gagal'         => 'Barter Ditutup',
        ];
        $descMap = [
            'pending'       => 'Pengajuan barter sedang menunggu respons pemilik produk.',
            'counter_offer' => 'Ada penawaran balik tambah dana untuk pengajuan barter ini.',
            'diterima'      => 'Pengajuan barter disepakati. Silakan lanjutkan ke tahap berikutnya.',
            'ditolak'       => 'Pengajuan barter belum disepakati.',
            'expired'       => 'Batas waktu pengajuan barter telah habis.',
            'gagal'         => 'Pengajuan barter ditutup otomatis karena stok tidak mencukupi atau produk nonaktif.',
        ];
        $isUnreadBuyer = !$isSeller && $status === 'counter_offer';
        $detailHref    = !$isSeller ? 'barter_buyer.php' : 'dashboard_seller.php';

        $notifications[] = [
            'id'             => 'barter-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => $isUnreadBuyer,
            'badge_label'    => 'Barter',
            'badge_variant'  => $isUnreadBuyer ? 'amber' : 'neutral',
            'subtitle'       => $subtitleMap[$status] ?? 'Pembaruan Barter',
            'title'          => 'Barter ' . $row['nama_produk_diincar'] . '.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $descMap[$status] ?? 'Status barter diperbarui.',
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => (string)($row['nama_kategori'] ?? ''),
            'foto'           => (string)($row['foto'] ?? ''),
            'thumb_icon'     => '',
            'actions'        => [
                ['type' => 'link', 'href' => $detailHref, 'label' => 'Lihat Detail', 'style' => 'dark', 'icon' => 'ph-eye'],
            ],
        ];
    }
}

// 3. Notifikasi Transaksi & Pengiriman (Pesanan pembeli maupun pesanan masuk penjual)
$stmtOrders = $db->prepare("
    SELECT ps.id, ps.id_pembeli, ps.status_pesanan, ps.created_at,
           pr.id_penjual, pr.nama_produk, pr.foto, kt.nama_kategori
    FROM pesanan ps
    LEFT JOIN detail_pesanan dp ON dp.id = (
        SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
    )
    LEFT JOIN produk pr ON pr.id = dp.id_produk
    LEFT JOIN kategori kt ON kt.id = pr.id_kategori
    WHERE ps.id_pembeli = ? OR pr.id_penjual = ?
    ORDER BY ps.created_at DESC, ps.id DESC
    LIMIT 20
");
$stmtOrders->execute([$userId, $userId]);
foreach ($stmtOrders->fetchAll() as $row) {
    $isSeller   = (int)($row['id_penjual'] ?? 0) === $userId;
    $status     = (string)$row['status_pesanan'];
    $namaProduk = (string)($row['nama_produk'] ?? 'Komponen Elektronik');
    $detailLink = 'detail_pesanan.php?id=' . (int)$row['id'];

    if ($isSeller && $status === 'dibayar') {
        $notifications[] = [
            'id'             => 'order-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime((string)$row['created_at']) ?: 0,
            'is_unread'      => false,
            'badge_label'    => 'Pengiriman',
            'badge_variant'  => 'neutral',
            'subtitle'       => 'Pesanan Siap Dikirim',
            'title'          => 'Pesanan siap dikirim.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => 'Pesanan ' . $namaProduk . ' sudah dibayar dan siap untuk kamu kirim.',
            'time'           => formatTanggalNotif((string)$row['created_at']),
            'kategori'       => (string)($row['nama_kategori'] ?? ''),
            'foto'           => (string)($row['foto'] ?? ''),
            'thumb_icon'     => '',
            'actions'        => [
                ['type' => 'link', 'href' => $detailLink, 'label' => 'Proses Pengiriman', 'style' => 'yellow', 'icon' => 'ph-truck'],
            ],
        ];
    } else {
        $badgeLabel = $status === 'dikirim' ? 'Pengiriman' : 'Transaksi';
        $subtitleMap = [
            'menunggu_pembayaran' => 'Menunggu Pembayaran',
            'dibayar'             => 'Pembayaran Terverifikasi',
            'dikirim'             => 'Pesanan Dalam Pengiriman',
            'selesai'             => 'Pesanan Selesai',
            'dibatalkan'          => 'Pesanan Dibatalkan',
        ];
        $titleMap = [
            'menunggu_pembayaran' => 'Pesanan menunggu pembayaran.',
            'dibayar'             => $isSeller ? 'Pembayaran pembeli telah terverifikasi.' : 'Pembayaran pesanan telah terverifikasi.',
            'dikirim'             => 'Pesanan sedang dalam pengiriman.',
            'selesai'             => 'Pesanan telah selesai.',
            'dibatalkan'          => 'Pesanan dibatalkan.',
        ];
        $descMap = [
            'menunggu_pembayaran' => 'Segera selesaikan pembayaran untuk pesanan ' . $namaProduk . '.',
            'dibayar'             => 'Pembayaran untuk pesanan ' . $namaProduk . ' sudah berhasil diverifikasi. Silakan lanjutkan proses selanjutnya.',
            'dikirim'             => 'Pesanan ' . $namaProduk . ' sedang dalam perjalanan ke alamat tujuan.',
            'selesai'             => 'Transaksi untuk pesanan ' . $namaProduk . ' telah selesai.',
            'dibatalkan'          => 'Pesanan ' . $namaProduk . ' telah dibatalkan.',
        ];

        $notifications[] = [
            'id'             => 'order-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime((string)$row['created_at']) ?: 0,
            'is_unread'      => false,
            'badge_label'    => $badgeLabel,
            'badge_variant'  => 'neutral',
            'subtitle'       => $subtitleMap[$status] ?? 'Pembaruan Pesanan',
            'title'          => $titleMap[$status] ?? 'Pembaruan status pesanan.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $descMap[$status] ?? ('Pembaruan untuk pesanan ' . $namaProduk . '.'),
            'time'           => formatTanggalNotif((string)$row['created_at']),
            'kategori'       => (string)($row['nama_kategori'] ?? ''),
            'foto'           => (string)($row['foto'] ?? ''),
            'thumb_icon'     => '',
            'actions'        => [
                ['type' => 'link', 'href' => $detailLink, 'label' => 'Lihat Detail', 'style' => 'dark', 'icon' => 'ph-eye'],
            ],
        ];
    }
}

// 4. Notifikasi Sistem (Verifikasi Akun)
if ($isVerified) {
    $notifications[] = [
        'id'             => 'sys-verified',
        'target_id'      => 0,
        'sort_ts'        => strtotime((string)($userRow['created_at'] ?? '')) ?: 0,
        'is_unread'      => false,
        'badge_label'    => 'Sistem',
        'badge_variant'  => 'neutral',
        'subtitle'       => 'Akun Terverifikasi',
        'title'          => 'Verifikasi akun berhasil.',
        'meta_icon'      => '',
        'meta_prefix'    => '',
        'meta_highlight' => '',
        'desc'           => 'Akun Loot-E kamu telah berhasil diverifikasi. Kini kamu dapat bertransaksi, bernegosiasi, dan menggunakan seluruh fitur Loot-E.',
        'time'           => formatTanggalNotif((string)($userRow['created_at'] ?? '')),
        'kategori'       => '',
        'foto'           => '',
        'thumb_icon'     => 'ph-shield-check',
        'actions'        => [
            ['type' => 'link', 'href' => 'verifikasi_akun.php', 'label' => 'Lihat', 'style' => 'outline', 'icon' => 'ph-eye'],
        ],
    ];
}

usort($notifications, static function (array $a, array $b): int {
    if ($a['is_unread'] !== $b['is_unread']) {
        return $a['is_unread'] ? -1 : 1;
    }
    return $b['sort_ts'] <=> $a['sort_ts'];
});
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Notifikasi | Loot-E</title>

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
        button:not(:disabled) {
            cursor: pointer;
        }

        a:focus-visible,
        button:focus-visible {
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

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <!-- Konten Utama -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-8 md:py-10">
        <div class="flex flex-col lg:flex-row items-start gap-6">

            <!-- Sidebar Navigasi Akun -->
            <?php require_once 'components/account_sidebar.php'; ?>

            <!-- Area Konten Utama Notifikasi -->
            <section class="flex-1 w-full min-w-0" aria-labelledby="notif-page-heading">

                <!-- Judul Halaman -->
                <header>
                    <h1 id="notif-page-heading" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Notifikasi
                    </h1>
                    <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                        Kelola hasil pengajuan nego dari pembeli di Loot-E
                    </p>
                </header>

                <!-- Kontainer Daftar Notifikasi -->
                <div class="mt-5 bg-[#E6E6E6] p-3 sm:p-4 space-y-3">
                    <?php if (empty($notifications)): ?>
                        <div class="bg-white px-6 py-12 text-center">
                            <div class="w-14 h-14 rounded-full bg-[#F4F4F4] flex items-center justify-center mx-auto mb-3.5">
                                <i class="ph ph-bell-slash text-2xl text-[#374151]" aria-hidden="true"></i>
                            </div>
                            <h2 class="text-base font-bold text-[#272727]">Belum Ada Notifikasi</h2>
                            <p class="text-xs text-gray-500 mt-1 max-w-sm mx-auto leading-relaxed">
                                Semua pembaruan negosiasi, barter, transaksi, dan pengiriman akan muncul di halaman ini.
                            </p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($notifications as $notif): ?>
                            <?php
                            $isUnread = !empty($notif['is_unread']);
                            $cardBg   = $isUnread ? 'bg-[#FEF9E7]' : 'bg-white';
                            $badgeCls = ($notif['badge_variant'] ?? 'neutral') === 'amber'
                                ? 'bg-[#FEF3C7] text-[#B45309]'
                                : 'bg-[#F3F4F6] text-[#4B5563]';
                            $iconClass = !empty($notif['thumb_icon'])
                                ? $notif['thumb_icon']
                                : (function_exists('kategoriIcon') && !empty($notif['kategori'])
                                    ? kategoriIcon($notif['kategori'])
                                    : 'ph-package');
                            $hasFoto = !empty($notif['foto']) && file_exists($notif['foto']);
                            ?>
                            <article class="notif-card <?= $cardBg ?> px-4 py-4 sm:px-5 sm:py-4 flex flex-col md:flex-row md:items-center justify-between gap-4 transition-colors"
                                data-notif-id="<?= htmlspecialchars((string)$notif['id'], ENT_QUOTES, 'UTF-8') ?>">

                                <!-- Kiri: Indikator Unread + Thumbnail + Konten -->
                                <div class="flex items-start gap-3 sm:gap-3.5 min-w-0 flex-1">
                                    <?php if ($isUnread): ?>
                                        <span class="notif-unread-dot w-2 h-2 rounded-full bg-[#FFC914] shrink-0 self-center" aria-label="Belum dibaca"></span>
                                    <?php endif; ?>

                                    <!-- Thumbnail Produk / Ikon Sistem -->
                                    <div class="w-14 h-14 sm:w-16 sm:h-16 bg-[#F4F4F4] border border-gray-200/70 shrink-0 overflow-hidden flex items-center justify-center">
                                        <?php if ($hasFoto): ?>
                                            <img src="<?= htmlspecialchars($notif['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                alt="<?= htmlspecialchars($notif['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                class="w-full h-full object-cover" />
                                        <?php else: ?>
                                            <i class="ph <?= htmlspecialchars($iconClass, ENT_QUOTES, 'UTF-8') ?> text-2xl text-[#374151]" aria-hidden="true"></i>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Detail Teks Notifikasi -->
                                    <div class="min-w-0 flex-1">
                                        <!-- Badge Kategori & Subjudul -->
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="<?= $badgeCls ?> text-[11px] font-semibold px-2 py-0.5 rounded-[3px] leading-tight">
                                                <?= htmlspecialchars($notif['badge_label'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span class="text-xs text-gray-500 font-medium">
                                                <?= htmlspecialchars($notif['subtitle'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </div>

                                        <!-- Judul Notifikasi -->
                                        <h2 class="text-[13px] sm:text-sm font-bold text-[#272727] mt-1.5 leading-snug">
                                            <?= htmlspecialchars($notif['title'], ENT_QUOTES, 'UTF-8') ?>
                                        </h2>

                                        <!-- Keterangan / Penawaran Awal -->
                                        <?php if (!empty($notif['meta_highlight'])): ?>
                                            <p class="text-xs text-gray-500 mt-1 flex items-center gap-1.5 flex-wrap leading-relaxed">
                                                <?php if (!empty($notif['meta_icon'])): ?>
                                                    <i class="ph <?= htmlspecialchars($notif['meta_icon'], ENT_QUOTES, 'UTF-8') ?> text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                                <?php endif; ?>
                                                <span><?= htmlspecialchars($notif['meta_prefix'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <strong class="font-bold text-[#272727]"><?= htmlspecialchars($notif['meta_highlight'], ENT_QUOTES, 'UTF-8') ?></strong>
                                            </p>
                                        <?php elseif (!empty($notif['desc'])): ?>
                                            <p class="text-xs text-gray-500 mt-1 flex items-start gap-1.5 leading-relaxed">
                                                <?php if (!empty($notif['meta_icon'])): ?>
                                                    <i class="ph <?= htmlspecialchars($notif['meta_icon'], ENT_QUOTES, 'UTF-8') ?> text-xs text-gray-500 shrink-0 mt-0.5" aria-hidden="true"></i>
                                                <?php endif; ?>
                                                <span><?= htmlspecialchars($notif['desc'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </p>
                                        <?php endif; ?>

                                        <!-- Waktu -->
                                        <p class="text-[11px] text-gray-500 mt-1.5 flex items-center gap-1.5">
                                            <i class="ph ph-clock text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                            <span><?= htmlspecialchars($notif['time'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </p>
                                    </div>
                                </div>

                                <!-- Kanan: Tombol Aksi -->
                                <?php if (!empty($notif['actions'])): ?>
                                    <div class="flex flex-wrap items-center gap-2 shrink-0 md:pl-3">
                                        <?php foreach ($notif['actions'] as $action): ?>
                                            <?php
                                            $btnClass = match ($action['style'] ?? 'outline') {
                                                'yellow' => 'bg-[#FFC914] hover:brightness-95 text-[#272727] font-bold',
                                                'dark'   => 'bg-[#272727] hover:bg-black text-white font-semibold',
                                                default  => 'bg-white border border-gray-300 hover:bg-gray-50 text-[#272727] font-semibold',
                                            };
                                            ?>
                                            <?php if (($action['type'] ?? 'link') === 'post'): ?>
                                                <form method="POST" action="notifikasi_page.php" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfNotif, ENT_QUOTES, 'UTF-8') ?>" />
                                                    <input type="hidden" name="action_type" value="<?= htmlspecialchars($action['action_type'], ENT_QUOTES, 'UTF-8') ?>" />
                                                    <input type="hidden" name="target_id" value="<?= (int)$notif['target_id'] ?>" />
                                                    <button type="submit"
                                                        class="<?= $btnClass ?> text-xs px-4 min-h-[44px] sm:min-h-0 sm:py-2 rounded-[2px] inline-flex items-center justify-center gap-1.5 transition active:scale-[0.99] whitespace-nowrap">
                                                        <?php if (!empty($action['icon'])): ?>
                                                            <i class="ph <?= htmlspecialchars($action['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm shrink-0" aria-hidden="true"></i>
                                                        <?php endif; ?>
                                                        <span><?= htmlspecialchars($action['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <a href="<?= htmlspecialchars((string)$action['href'], ENT_QUOTES, 'UTF-8') ?>"
                                                    class="<?= $btnClass ?> text-xs px-4 min-h-[44px] sm:min-h-0 sm:py-2 rounded-[2px] inline-flex items-center justify-center gap-1.5 transition active:scale-[0.99] whitespace-nowrap">
                                                    <?php if (!empty($action['icon'])): ?>
                                                        <i class="ph <?= htmlspecialchars($action['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm shrink-0" aria-hidden="true"></i>
                                                    <?php endif; ?>
                                                    <span><?= htmlspecialchars($action['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </a>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>

                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

            </section>
        </div>
    </main>

    <!-- Toast Notifikasi Standar Loot-E -->
    <div id="notif-page-toast"
        role="status"
        aria-live="polite"
        class="fixed bottom-6 left-6 z-50 <?= $flash ? '' : 'hidden ' ?>bg-[#272727] text-white border-l-4 <?= ($flash['type'] ?? '') === 'error' ? 'border-red-500' : 'border-[#FFC914]' ?> px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
        <?= $flash ? htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8') : '' ?>
    </div>

    <!-- Footer Global -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const toastEl = document.getElementById('notif-page-toast');
            if (toastEl && !toastEl.classList.contains('hidden')) {
                setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 4000);
            }
        })();
    </script>
</body>

</html>
