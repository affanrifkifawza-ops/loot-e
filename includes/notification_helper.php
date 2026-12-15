<?php
// includes/notification_helper.php - Agregator notifikasi terpadu pengguna Loot-E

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
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y, H:i', $ts) . ' WIB';
}

/**
 * Mengambil daftar notifikasi terpadu milik user (Negosiasi, Barter, Transaksi/Pengiriman, Sistem).
 * Dipakai bersama oleh notifikasi_page.php dan modal notifikasi di components/navbar.php.
 */
function ambilDaftarNotifikasiUser(PDO $db, array $user, int $limitPerType = 20, ?int $maxTotal = null): array
{
    $userId     = (int)($user['id'] ?? 0);
    $isVerified = (int)($user['is_verified'] ?? 0) === 1;
    $createdAt  = (string)($user['created_at'] ?? '');

    if ($userId <= 0) {
        return [];
    }

    ensureBarterSchemaColumns($db);
    sinkronkanKadaluarsaBarter($db);

    $limit = max(1, min(50, $limitPerType));
    $notifications = [];

    // 1. Notifikasi Negosiasi
    $stmtNego = $db->prepare("
        SELECT n.id, n.id_pembeli, n.id_produk, n.harga_deal, n.status, n.ditolak_oleh, n.alasan_tolak, n.created_at, n.updated_at,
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
        LIMIT {$limit}
    ");
    $stmtNego->execute([$userId, $userId]);
    foreach ($stmtNego->fetchAll() as $row) {
        $isSeller   = (int)$row['id_penjual'] === $userId;
        $status     = (string)$row['status'];
        $eventTime  = (string)($row['updated_at'] ?: $row['created_at']);
        $hargaTawar = (int)($row['harga_deal'] ?: $row['tawaran_terakhir'] ?: 0);
        $detailHref = 'status_negosiasi.php?id=' . (int)$row['id'];

        $isActionNeeded = ($isSeller && $status === 'pending')
            || (!$isSeller && in_array($status, ['counter_offer', 'diterima'], true));

        $metaIcon      = '';
        $metaPrefix    = '';
        $metaHighlight = '';
        $desc          = '';

        if ($isSeller && $status === 'pending') {
            $subtitle      = 'Menunggu Respon Kamu';
            $title         = $row['nama_pembeli'] . ' mengajukan penawaran untuk ' . $row['nama_produk'] . '.';
            $metaIcon      = 'ph-tag';
            $metaPrefix    = 'Penawaran pembeli:';
            $metaHighlight = $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '';
        } elseif (!$isSeller && $status === 'counter_offer') {
            $subtitle      = 'Penawaran Balik';
            $title         = 'Penjual mengirim penawaran balik untuk ' . $row['nama_produk'] . '.';
            $metaIcon      = 'ph-tag';
            $metaPrefix    = 'Tawaran balik penjual:';
            $metaHighlight = $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '';
        } elseif ($status === 'diterima') {
            $subtitle      = 'Negosiasi Disetujui';
            $title         = 'Kesepakatan harga tercapai untuk ' . $row['nama_produk'] . '.';
            $metaIcon      = 'ph-check-circle';
            $metaPrefix    = 'Harga kesepakatan:';
            $metaHighlight = $hargaTawar > 0 ? ('Rp' . number_format($hargaTawar, 0, ',', '.')) : '';
        } else {
            $subtitleMap = [
                'pending'       => 'Menunggu Tinjauan Penjual',
                'counter_offer' => 'Menunggu Respons Pembeli',
                'ditolak'       => 'Negosiasi Ditolak',
                'expired'       => 'Negosiasi Kedaluwarsa',
                'gagal'         => 'Negosiasi Ditutup',
            ];
            $descMap = [
                'pending'       => 'Penawaran harga sedang menunggu respons dari penjual.',
                'counter_offer' => 'Penawaran balik sudah dikirim. Menunggu keputusan pembeli.',
                'ditolak'       => !empty($row['alasan_tolak'])
                    ? ('Ditolak. Alasan: ' . $row['alasan_tolak'])
                    : 'Penawaran negosiasi belum mencapai kesepakatan.',
                'expired'       => 'Batas waktu negosiasi telah habis.',
                'gagal'         => 'Negosiasi ditutup otomatis karena stok tidak mencukupi atau produk nonaktif.',
            ];
            $subtitle = $subtitleMap[$status] ?? 'Pembaruan Negosiasi';
            $title    = 'Negosiasi ' . $row['nama_produk'] . '.';
            $desc     = $descMap[$status] ?? 'Status negosiasi diperbarui.';
        }

        $kategori = (string)($row['nama_kategori'] ?? '');
        $foto     = (string)($row['foto'] ?? '');
        $notifications[] = [
            'id'             => 'nego-' . (int)$row['id'],
            'target_id'      => (int)$row['id'],
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => $isActionNeeded,
            'badge_label'    => 'Negosiasi',
            'badge_variant'  => $isActionNeeded ? 'amber' : 'neutral',
            'subtitle'       => $subtitle,
            'title'          => $title,
            'meta_icon'      => $metaIcon,
            'meta_prefix'    => $metaPrefix,
            'meta_highlight' => $metaHighlight,
            'desc'           => $desc,
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => $kategori,
            'foto'           => ($foto !== '' && file_exists(__DIR__ . '/../' . $foto)) ? $foto : '',
            'thumb_icon'     => $kategori !== '' ? kategoriIcon($kategori) : 'ph-package',
            'detail_href'    => $detailHref,
            'actions'        => [
                [
                    'type'  => 'link',
                    'href'  => $detailHref,
                    'label' => 'Lihat Detail',
                    'style' => $isActionNeeded ? 'yellow' : 'dark',
                    'icon'  => 'ph-eye',
                ],
            ],
        ];
    }

    // 2. Notifikasi Barter
    $stmtBarter = $db->prepare("
        SELECT b.id, b.id_pembeli, b.id_produk_diincar, b.tambah_dana_deal, b.penanggung_dana_deal,
               b.status, b.ditolak_oleh, b.alasan_tolak, b.created_at, b.updated_at,
               pr.id_penjual, pr.nama_produk AS nama_produk_diincar, pr.foto, kt.nama_kategori,
               pr_tawar.nama_produk AS nama_produk_ditawarkan,
               pembeli.nama AS nama_pembeli,
               (
                   SELECT rb.tambah_dana
                   FROM riwayat_barter rb
                   WHERE rb.id_barter = b.id
                   ORDER BY rb.waktu DESC, rb.id DESC
                   LIMIT 1
               ) AS dana_terakhir,
               (
                   SELECT rb.penanggung_dana
                   FROM riwayat_barter rb
                   WHERE rb.id_barter = b.id
                   ORDER BY rb.waktu DESC, rb.id DESC
                   LIMIT 1
               ) AS pihak_terakhir,
               EXISTS (
                   SELECT 1 FROM pesanan ps
                   WHERE ps.id_barter = b.id
                     AND ps.id_pembeli = b.id_pembeli
                     AND ps.status_pesanan <> 'dibatalkan'
               ) AS buyer_paid,
               EXISTS (
                   SELECT 1 FROM pesanan ps
                   WHERE ps.id_barter = b.id
                     AND ps.id_pembeli = pr.id_penjual
                     AND ps.status_pesanan <> 'dibatalkan'
               ) AS seller_paid
        FROM barter b
        JOIN produk pr ON pr.id = b.id_produk_diincar
        JOIN produk pr_tawar ON pr_tawar.id = b.id_produk_ditawarkan
        LEFT JOIN kategori kt ON kt.id = pr.id_kategori
        JOIN pengguna pembeli ON pembeli.id = b.id_pembeli
        WHERE b.id_pembeli = ? OR pr.id_penjual = ?
        ORDER BY b.updated_at DESC, b.id DESC
        LIMIT {$limit}
    ");
    $stmtBarter->execute([$userId, $userId]);
    $notifBarterRows = $stmtBarter->fetchAll();
    $notifBarterIds  = array_map(static fn(array $r): int => (int)$r['id'], $notifBarterRows);
    $notifBundles    = !empty($notifBarterIds) ? ambilItemBarterBatch($db, $notifBarterIds) : [];

    foreach ($notifBarterRows as $row) {
        $bidNotif   = (int)$row['id'];
        $bNotif     = $notifBundles[$bidNotif] ?? null;
        $incLabel   = ($bNotif && !empty($bNotif['diincar']))
            ? formatRingkasanBundleBarter($bNotif['diincar'], 40)
            : (string)$row['nama_produk_diincar'];
        $tawLabel   = ($bNotif && !empty($bNotif['ditawarkan']))
            ? formatRingkasanBundleBarter($bNotif['ditawarkan'], 40)
            : (string)$row['nama_produk_ditawarkan'];
        $isSeller   = (int)$row['id_penjual'] === $userId;
        $status     = (string)$row['status'];
        $eventTime  = (string)($row['updated_at'] ?: $row['created_at']);
        $viewerRole = $isSeller ? 'penjual' : 'pembeli';
        $detailHref = $isSeller ? 'pengajuan_barter.php' : ('status_barter.php?id=' . $bidNotif);

        $activeDana  = $status === 'diterima' ? (int)$row['tambah_dana_deal'] : (int)($row['dana_terakhir'] ?? 0);
        $activePihak = $status === 'diterima'
            ? (string)($row['penanggung_dana_deal'] ?? 'tidak_ada')
            : (string)($row['pihak_terakhir'] ?? 'tidak_ada');
        $badgeMeta   = formatBadgePenyesuaianBarter($activePihak, $activeDana, $viewerRole);

        $buyerPaid  = !empty($row['buyer_paid']);
        $sellerPaid = !empty($row['seller_paid']);
        $mySidePaid = $isSeller ? $sellerPaid : $buyerPaid;

        $isActionNeeded = ($isSeller && $status === 'pending')
            || (!$isSeller && $status === 'counter_offer')
            || ($status === 'diterima' && !$mySidePaid);

        $metaIcon      = 'ph-arrows-left-right';
        $metaPrefix    = 'Penyesuaian:';
        $metaHighlight = $badgeMeta['label'];
        $desc          = 'Bundle ditawarkan: ' . $tawLabel . '.';

        if ($isSeller && $status === 'pending') {
            $subtitle = 'Menunggu Respon Kamu';
            $title    = $row['nama_pembeli'] . ' mengajukan barter untuk ' . $incLabel . '.';
        } elseif (!$isSeller && $status === 'counter_offer') {
            $subtitle = 'Penawaran Balik Barter';
            $title    = 'Penjual mengirim tawar balik untuk barter ' . $incLabel . '.';
        } elseif ($status === 'diterima') {
            if ($buyerPaid && $sellerPaid) {
                $subtitle = 'Dual-Checkout Barter Lunas';
                $title    = 'Kedua pihak telah melunasi pembayaran Rekber untuk ' . $incLabel . '.';
            } elseif (!$mySidePaid) {
                $subtitle = 'Segera Selesaikan Checkout Barter';
                $title    = 'Kesepakatan barter tercapai untuk ' . $incLabel . '. Selesaikan bagian checkoutmu dalam 1 jam.';
            } else {
                $subtitle = 'Menunggu Lawan Barter Checkout';
                $title    = 'Pembayaran Rekbermu sudah diterima. Menunggu lawan barter menyelesaikan checkout.';
            }
        } else {
            $subtitleMap = [
                'pending'       => 'Menunggu Tinjauan Penjual',
                'counter_offer' => 'Menunggu Respons Pembeli',
                'ditolak'       => 'Barter Ditolak',
                'expired'       => 'Barter Kedaluwarsa',
                'gagal'         => 'Barter Ditutup',
            ];
            if ($status === 'ditolak' && !empty($row['alasan_tolak'])) {
                $desc = 'Ditolak. Alasan: ' . $row['alasan_tolak'];
            } elseif ($status === 'expired') {
                $desc = 'Batas waktu respons 30 menit atau batas Dual-Checkout 1 jam telah berakhir.';
            } elseif ($status === 'gagal') {
                $desc = 'Barter ditutup otomatis karena stok tidak mencukupi atau produk dinonaktifkan.';
            }
            $subtitle = $subtitleMap[$status] ?? 'Pembaruan Barter';
            $title    = 'Barter ' . $row['nama_produk_diincar'] . '.';
        }

        $kategori = (string)($row['nama_kategori'] ?? '');
        $foto     = (string)($row['foto'] ?? '');
        $notifications[] = [
            'id'             => 'barter-' . $bidNotif,
            'target_id'      => $bidNotif,
            'sort_ts'        => strtotime($eventTime) ?: 0,
            'is_unread'      => $isActionNeeded,
            'badge_label'    => 'Barter',
            'badge_variant'  => $isActionNeeded ? 'amber' : 'neutral',
            'subtitle'       => $subtitle,
            'title'          => $title,
            'meta_icon'      => $metaIcon,
            'meta_prefix'    => $metaPrefix,
            'meta_highlight' => $metaHighlight,
            'desc'           => $desc,
            'time'           => formatTanggalNotif($eventTime),
            'kategori'       => $kategori,
            'foto'           => ($foto !== '' && file_exists(__DIR__ . '/../' . $foto)) ? $foto : '',
            'thumb_icon'     => $kategori !== '' ? kategoriIcon($kategori) : 'ph-package',
            'detail_href'    => $detailHref,
            'actions'        => [
                [
                    'type'  => 'link',
                    'href'  => $detailHref,
                    'label' => $status === 'diterima' && !$mySidePaid ? 'Lanjut Checkout' : 'Lihat Detail',
                    'style' => $isActionNeeded ? 'yellow' : 'dark',
                    'icon'  => $status === 'diterima' && !$mySidePaid ? 'ph-shopping-bag' : 'ph-eye',
                ],
            ],
        ];
    }

    // 3. Notifikasi Transaksi & Pengiriman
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
        LIMIT {$limit}
    ");
    $stmtOrders->execute([$userId, $userId]);
    foreach ($stmtOrders->fetchAll() as $row) {
        $isSeller   = (int)($row['id_penjual'] ?? 0) === $userId;
        $status     = (string)$row['status_pesanan'];
        $namaProduk = (string)($row['nama_produk'] ?? 'Komponen Elektronik');
        $detailLink = 'detail_pesanan.php?id=' . (int)$row['id'];
        $kategori   = (string)($row['nama_kategori'] ?? '');
        $foto       = (string)($row['foto'] ?? '');
        $validFoto  = ($foto !== '' && file_exists(__DIR__ . '/../' . $foto)) ? $foto : '';
        $thumbIcon  = $kategori !== '' ? kategoriIcon($kategori) : 'ph-package';

        if ($isSeller && $status === 'dibayar') {
            $notifications[] = [
                'id'             => 'order-' . (int)$row['id'],
                'target_id'      => (int)$row['id'],
                'sort_ts'        => strtotime((string)$row['created_at']) ?: 0,
                'is_unread'      => true,
                'badge_label'    => 'Pengiriman',
                'badge_variant'  => 'amber',
                'subtitle'       => 'Pesanan Siap Dikirim',
                'title'          => 'Pesanan siap dikirim.',
                'meta_icon'      => '',
                'meta_prefix'    => '',
                'meta_highlight' => '',
                'desc'           => 'Pesanan ' . $namaProduk . ' sudah dibayar dan siap untuk kamu kirim.',
                'time'           => formatTanggalNotif((string)$row['created_at']),
                'kategori'       => $kategori,
                'foto'           => $validFoto,
                'thumb_icon'     => $thumbIcon,
                'detail_href'    => $detailLink,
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
                'kategori'       => $kategori,
                'foto'           => $validFoto,
                'thumb_icon'     => $thumbIcon,
                'detail_href'    => $detailLink,
                'actions'        => [
                    ['type' => 'link', 'href' => $detailLink, 'label' => 'Lihat Detail', 'style' => 'dark', 'icon' => 'ph-eye'],
                ],
            ];
        }
    }

    // 4. Notifikasi Sistem (Verifikasi Akun & Moderasi Admin)
    ensureAdminSchemaColumns($db);
    $stmtUserMeta = $db->prepare("
        SELECT is_verified, status_verifikasi, catatan_verifikasi, verifikasi_diajukan_at, created_at
        FROM pengguna
        WHERE id = ?
        LIMIT 1
    ");
    $stmtUserMeta->execute([$userId]);
    $userMeta = $stmtUserMeta->fetch() ?: [];

    $statusVerif = (string)($userMeta['status_verifikasi'] ?? ($isVerified ? 'disetujui' : 'belum'));
    $catatanVerif = trim((string)($userMeta['catatan_verifikasi'] ?? ''));
    $verifTime = (string)($userMeta['verifikasi_diajukan_at'] ?: $userMeta['created_at'] ?: $createdAt);

    if ($statusVerif === 'menunggu') {
        $notifications[] = [
            'id'             => 'sys-verif-pending',
            'target_id'      => 0,
            'sort_ts'        => strtotime($verifTime) ?: time(),
            'is_unread'      => false,
            'badge_label'    => 'Sistem',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Verifikasi Sedang Ditinjau',
            'title'          => 'Pengajuan verifikasi penjual sedang diperiksa admin.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => 'Data NIK dan rekening pencairan kamu sudah diterima. Fitur jual produk akan aktif setelah disetujui admin.',
            'time'           => formatTanggalNotif($verifTime),
            'kategori'       => '',
            'foto'           => '',
            'thumb_icon'     => 'ph-clock-countdown',
            'detail_href'    => 'verifikasi_akun.php',
            'actions'        => [
                ['type' => 'link', 'href' => 'verifikasi_akun.php', 'label' => 'Cek Status', 'style' => 'outline', 'icon' => 'ph-eye'],
            ],
        ];
    } elseif ($statusVerif === 'ditolak') {
        $notifications[] = [
            'id'             => 'sys-verif-rejected',
            'target_id'      => 0,
            'sort_ts'        => strtotime($verifTime) ?: time(),
            'is_unread'      => true,
            'badge_label'    => 'Sistem',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Verifikasi Ditolak',
            'title'          => 'Pengajuan verifikasi penjual perlu diperbaiki.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $catatanVerif !== ''
                ? ('Alasan penolakan: ' . $catatanVerif . '. Silakan perbaiki data dan ajukan ulang.')
                : 'Pengajuan verifikasi kamu belum dapat disetujui. Silakan periksa kembali NIK dan info rekening lalu ajukan ulang.',
            'time'           => formatTanggalNotif($verifTime),
            'kategori'       => '',
            'foto'           => '',
            'thumb_icon'     => 'ph-warning-circle',
            'detail_href'    => 'verifikasi_akun.php?state=form',
            'actions'        => [
                ['type' => 'link', 'href' => 'verifikasi_akun.php?state=form', 'label' => 'Ajukan Ulang', 'style' => 'yellow', 'icon' => 'ph-pencil-simple'],
            ],
        ];
    } elseif ($isVerified || $statusVerif === 'disetujui') {
        $notifications[] = [
            'id'             => 'sys-verified',
            'target_id'      => 0,
            'sort_ts'        => strtotime($verifTime) ?: 0,
            'is_unread'      => false,
            'badge_label'    => 'Sistem',
            'badge_variant'  => 'neutral',
            'subtitle'       => 'Akun Terverifikasi',
            'title'          => 'Verifikasi akun berhasil.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => 'Akun Loot-E kamu telah diverifikasi admin. Kini kamu dapat berjualan, bernegosiasi, dan menerima pencairan dana Escrow.',
            'time'           => formatTanggalNotif($verifTime),
            'kategori'       => '',
            'foto'           => '',
            'thumb_icon'     => 'ph-shield-check',
            'detail_href'    => 'verifikasi_akun.php',
            'actions'        => [
                ['type' => 'link', 'href' => 'verifikasi_akun.php', 'label' => 'Lihat', 'style' => 'outline', 'icon' => 'ph-eye'],
            ],
        ];
    }

    // 5. Notifikasi Moderasi Produk oleh Admin (khusus seller)
    $stmtModProd = $db->prepare("
        SELECT pr.id, pr.nama_produk, pr.foto, pr.alasan_moderasi, pr.created_at, kt.nama_kategori
        FROM produk pr
        LEFT JOIN kategori kt ON kt.id = pr.id_kategori
        WHERE pr.id_penjual = ? AND pr.dinonaktifkan_admin = 1
        ORDER BY pr.id DESC
        LIMIT 5
    ");
    $stmtModProd->execute([$userId]);
    foreach ($stmtModProd->fetchAll() as $mp) {
        $fotoMp = (string)($mp['foto'] ?? '');
        $katMp = (string)($mp['nama_kategori'] ?? '');
        $alasanMp = trim((string)($mp['alasan_moderasi'] ?? ''));
        $notifications[] = [
            'id'             => 'mod-prod-' . (int)$mp['id'],
            'target_id'      => (int)$mp['id'],
            'sort_ts'        => strtotime((string)$mp['created_at']) ?: 0,
            'is_unread'      => true,
            'badge_label'    => 'Moderasi',
            'badge_variant'  => 'amber',
            'subtitle'       => 'Produk Dinonaktifkan Admin',
            'title'          => 'Produk ' . $mp['nama_produk'] . ' dinonaktifkan oleh admin.',
            'meta_icon'      => '',
            'meta_prefix'    => '',
            'meta_highlight' => '',
            'desc'           => $alasanMp !== ''
                ? ('Alasan moderasi: ' . $alasanMp . '.')
                : 'Produk ini disembunyikan dari etalase oleh admin Loot-E.',
            'time'           => formatTanggalNotif((string)$mp['created_at']),
            'kategori'       => $katMp,
            'foto'           => ($fotoMp !== '' && file_exists(__DIR__ . '/../' . $fotoMp)) ? $fotoMp : '',
            'thumb_icon'     => 'ph-shield-warning',
            'detail_href'    => 'katalog.php?tab=nonaktif',
            'actions'        => [
                ['type' => 'link', 'href' => 'katalog.php?tab=nonaktif', 'label' => 'Lihat Katalog', 'style' => 'dark', 'icon' => 'ph-package'],
            ],
        ];
    }

    usort($notifications, static function (array $a, array $b): int {
        if ($a['is_unread'] !== $b['is_unread']) {
            return $a['is_unread'] ? -1 : 1;
        }
        return $b['sort_ts'] <=> $a['sort_ts'];
    });

    if ($maxTotal !== null && $maxTotal > 0 && count($notifications) > $maxTotal) {
        return array_slice($notifications, 0, $maxTotal);
    }

    return $notifications;
}
