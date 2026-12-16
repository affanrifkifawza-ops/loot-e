<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";
require_once LOOTE_ROOT . "/includes/review_handler.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=pesanan.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
ensureAdminSchemaColumns($db);
ensureBarterSchemaColumns($db);
sinkronkanKadaluarsaBarter($db);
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

// Sinkronkan session dengan data terbaru dari database (termasuk is_verified / BR-04)
$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

// CSRF token untuk aksi pesanan (Batalkan Pesanan / Beli Lagi)
if (empty($_SESSION['csrf_pesanan'])) {
    $_SESSION['csrf_pesanan'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_pesanan'];

$flash = null;
if (!empty($_SESSION['pesanan_flash']) && is_array($_SESSION['pesanan_flash'])) {
    $flash = $_SESSION['pesanan_flash'];
    unset($_SESSION['pesanan_flash']);
}

// Proses aksi POST (Batalkan Pesanan, Beli Lagi, Terima Pesanan, Kirim Ulasan, & Simulasi Demo Pengiriman)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    $action      = (string)($_POST['action'] ?? '');

    if ($action === 'kirim_ulasan') {
        handleSubmitReviewRequest($db, $userId, $csrfToken);
    }

    $orderId     = (int)($_POST['order_id'] ?? 0);
    $isAjax      = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if (!hash_equals($csrfToken, $postedToken)) {
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sesi formulir tidak valid.']);
            exit;
        }
        $_SESSION['pesanan_flash'] = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        header("Location: pesanan.php");
        exit;
    }

    // Simulasi Demo: Transisi otomatis `dibayar` (Diproses) -> `dikirim` (Sedang Dikirim)
    if ($action === 'demo_ship_order' && $orderId > 0) {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $stmtCheck = $db->prepare("
                SELECT id, id_barter, status_pesanan, nomor_resi
                FROM pesanan
                WHERE id = ? AND id_pembeli = ?
                LIMIT 1
            ");
            $stmtCheck->execute([$orderId, $userId]);
            $row = $stmtCheck->fetch();

            if (!$row) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Pesanan tidak ditemukan.']);
                exit;
            }

            $barterIdOrder = isset($row['id_barter']) && $row['id_barter'] !== null ? (int)$row['id_barter'] : null;
            if ($barterIdOrder !== null && $barterIdOrder > 0) {
                sinkronkanKadaluarsaBarter($db, $barterIdOrder);
                $lockInfo = apakahPengirimanBarterTerkunci($db, $barterIdOrder);
                if ($lockInfo['locked']) {
                    echo json_encode([
                        'success'                => true,
                        'order_id'               => $orderId,
                        'status'                 => (string)$row['status_pesanan'],
                        'barter_waiting_partner' => true,
                        'nomor_resi'             => '',
                    ]);
                    exit;
                }
            }

            if ($row['status_pesanan'] === 'dibayar') {
                $resi = trim((string)($row['nomor_resi'] ?? ''));
                if ($resi === '') {
                    $resi = 'LTE' . date('Ymd') . str_pad((string)$orderId, 4, '0', STR_PAD_LEFT);
                }
                $stmtShip = $db->prepare("
                    UPDATE pesanan
                    SET status_pesanan = 'dikirim', nomor_resi = ?
                    WHERE id = ? AND id_pembeli = ? AND status_pesanan = 'dibayar'
                ");
                $stmtShip->execute([$resi, $orderId, $userId]);
                if (!isset($_SESSION['demo_shipped_at']) || !is_array($_SESSION['demo_shipped_at'])) {
                    $_SESSION['demo_shipped_at'] = [];
                }
                $_SESSION['demo_shipped_at'][$orderId] = time();
                echo json_encode(['success' => true, 'order_id' => $orderId, 'status' => 'dikirim', 'nomor_resi' => $resi]);
                exit;
            }

            echo json_encode([
                'success'    => true,
                'order_id'   => $orderId,
                'status'     => (string)$row['status_pesanan'],
                'nomor_resi' => trim((string)($row['nomor_resi'] ?? '')),
            ]);
            exit;
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memperbarui status pengiriman demo.']);
            exit;
        }
    }

    // Simulasi Demo: Tandai pesanan `dikirim` sudah tiba di lokasi tujuan (disimpan di session demo)
    if ($action === 'demo_arrive_order' && $orderId > 0) {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $stmtCheck = $db->prepare("
                SELECT id, status_pesanan
                FROM pesanan
                WHERE id = ? AND id_pembeli = ?
                LIMIT 1
            ");
            $stmtCheck->execute([$orderId, $userId]);
            $row = $stmtCheck->fetch();

            if (!$row || $row['status_pesanan'] !== 'dikirim') {
                echo json_encode(['success' => false, 'message' => 'Status pesanan tidak dalam tahap pengiriman.']);
                exit;
            }

            if (!isset($_SESSION['demo_arrived_orders']) || !is_array($_SESSION['demo_arrived_orders'])) {
                $_SESSION['demo_arrived_orders'] = [];
            }
            if (!isset($_SESSION['demo_arrived_at']) || !is_array($_SESSION['demo_arrived_at'])) {
                $_SESSION['demo_arrived_at'] = [];
            }
            $_SESSION['demo_arrived_orders'][$orderId] = true;
            $_SESSION['demo_arrived_at'][$orderId] = time();

            echo json_encode(['success' => true, 'order_id' => $orderId, 'arrived' => true]);
            exit;
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memproses notifikasi tiba.']);
            exit;
        }
    }

    // Konfirmasi Terima Pesanan (`dikirim` -> `selesai`)
    if ($action === 'terima_pesanan' && $orderId > 0) {
        try {
            $stmtOrder = $db->prepare("
                SELECT id, status_pesanan
                FROM pesanan
                WHERE id = ? AND id_pembeli = ?
                LIMIT 1
            ");
            $stmtOrder->execute([$orderId, $userId]);
            $targetOrder = $stmtOrder->fetch();

            if (!$targetOrder) {
                $_SESSION['pesanan_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan tidak ditemukan.',
                ];
            } elseif ($targetOrder['status_pesanan'] !== 'dikirim') {
                $_SESSION['pesanan_flash'] = [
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
                    $stmtRetGuard->execute([$orderId, $userId]);
                    $retGuardRow = $stmtRetGuard->fetch();
                    if ($retGuardRow && in_array((string)$retGuardRow['status'], ['menunggu_tinjauan', 'disetujui'], true)) {
                        $hasActiveReturn = true;
                    }
                } catch (Throwable $e) {
                    $hasActiveReturn = false;
                }

                if ($hasActiveReturn) {
                    $_SESSION['pesanan_flash'] = [
                        'type'    => 'error',
                        'message' => 'Pesanan tidak dapat diterima karena pengajuan pengembalian sedang diproses atau telah disetujui.',
                    ];
                } else {
                    $stmtDone = $db->prepare("
                        UPDATE pesanan
                        SET status_pesanan = 'selesai',
                            status_escrow = 'siap_dicairkan'
                        WHERE id = ? AND id_pembeli = ? AND status_pesanan = 'dikirim'
                    ");
                    $stmtDone->execute([$orderId, $userId]);

                    if (isset($_SESSION['demo_arrived_orders'][$orderId])) {
                        unset($_SESSION['demo_arrived_orders'][$orderId]);
                    }

                    $_SESSION['pesanan_flash'] = [
                        'type'    => 'success',
                        'message' => 'Pesanan berhasil diterima! Dana Rekber Loot-E telah diteruskan ke penjual.',
                    ];
                }
            }
        } catch (PDOException $e) {
            $_SESSION['pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Gagal mengonfirmasi penerimaan pesanan. Silakan coba lagi.',
            ];
        }

        header("Location: pesanan.php");
        exit;
    }

    if ($action === 'batalkan_pesanan' && $orderId > 0) {
        try {
            $db->beginTransaction();

            $stmtOrder = $db->prepare("
                SELECT id, status_pesanan
                FROM pesanan
                WHERE id = ? AND id_pembeli = ?
                FOR UPDATE
            ");
            $stmtOrder->execute([$orderId, $userId]);
            $targetOrder = $stmtOrder->fetch();

            if (!$targetOrder) {
                $db->rollBack();
                $_SESSION['pesanan_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan tidak ditemukan.',
                ];
            } elseif ($targetOrder['status_pesanan'] !== 'menunggu_pembayaran') {
                $db->rollBack();
                $_SESSION['pesanan_flash'] = [
                    'type'    => 'error',
                    'message' => 'Pesanan hanya dapat dibatalkan saat berstatus Menunggu Pembayaran.',
                ];
            } else {
                $stmtCancel = $db->prepare("
                    UPDATE pesanan
                    SET status_pesanan = 'dibatalkan',
                        status_escrow = 'dikembalikan'
                    WHERE id = ? AND id_pembeli = ?
                ");
                $stmtCancel->execute([$orderId, $userId]);

                // Kembalikan stok & aktifkan kembali produk jika sebelumnya habis terjual (BR-02)
                $stmtItems = $db->prepare("
                    SELECT id_produk, kuantitas
                    FROM detail_pesanan
                    WHERE id_pesanan = ?
                ");
                $stmtItems->execute([$orderId]);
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
                $_SESSION['pesanan_flash'] = [
                    'type'    => 'success',
                    'message' => 'Pesanan berhasil dibatalkan.',
                ];
            }
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $_SESSION['pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Gagal membatalkan pesanan. Silakan coba lagi.',
            ];
        }

        header("Location: pesanan.php");
        exit;
    }

    if ($action === 'beli_lagi' && $orderId > 0) {
        try {
            $stmtItems = $db->prepare("
                SELECT dp.id_produk, dp.kuantitas, p.id_penjual, p.stok, p.status_produk
                FROM detail_pesanan dp
                JOIN pesanan ps ON dp.id_pesanan = ps.id
                JOIN produk p ON dp.id_produk = p.id
                WHERE ps.id = ? AND ps.id_pembeli = ?
            ");
            $stmtItems->execute([$orderId, $userId]);
            $orderProducts = $stmtItems->fetchAll();

            $addedCount = 0;
            $stmtCart = $db->prepare("
                INSERT INTO keranjang (id_pembeli, id_produk, kuantitas)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE kuantitas = LEAST(kuantitas + VALUES(kuantitas), ?)
            ");

            foreach ($orderProducts as $prod) {
                $stok = (int)$prod['stok'];
                // BR-01: cegah pembelian produk milik sendiri; pastikan stok tersedia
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

            $_SESSION['pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Produk pada pesanan ini sudah tidak tersedia atau stok habis.',
            ];
        } catch (PDOException $e) {
            $_SESSION['pesanan_flash'] = [
                'type'    => 'error',
                'message' => 'Gagal menambahkan produk ke keranjang. Silakan coba lagi.',
            ];
        }

        header("Location: pesanan.php");
        exit;
    }
}

$currentUser = getCurrentUser();
$navActivePage = 'pesanan';

$accountActiveMenu = 'pesanan';
$accountSidebarUser = [
    'nama'  => (string)$userRow['nama'],
    'email' => (string)$userRow['email'],
];
$isVerified = (int)$userRow['is_verified'] === 1;

// Tab status pesanan
$statusTabs = [
    ['id' => 'semua',               'label' => 'Semua'],
    ['id' => 'menunggu_pembayaran', 'label' => 'Menunggu Pembayaran'],
    ['id' => 'diproses',            'label' => 'Diproses'],
    ['id' => 'dikirim',             'label' => 'Dikirim'],
    ['id' => 'pengembalian',        'label' => 'Pengembalian'],
    ['id' => 'selesai',             'label' => 'Selesai'],
    ['id' => 'dibatalkan',          'label' => 'Dibatalkan'],
];

function formatTanggalPesanan(string $datetime): string
{
    $ts = strtotime($datetime);
    if ($ts === false) {
        return $datetime;
    }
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
    return date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y, H:i', $ts);
}

$statusMetaMap = [
    'menunggu_pembayaran' => [
        'tab_key' => 'menunggu_pembayaran',
        'label'   => 'Menunggu Pembayaran',
        'icon'    => 'ph-clock',
        'class'   => 'text-[#C86A2B]',
    ],
    'dibayar' => [
        'tab_key' => 'diproses',
        'label'   => 'Sedang Diproses',
        'icon'    => 'ph-package',
        'class'   => 'text-[#B45309]',
    ],
    'dikirim' => [
        'tab_key' => 'dikirim',
        'label'   => 'Sedang Dikirim',
        'icon'    => 'ph-truck',
        'class'   => 'text-[#C86A2B]',
    ],
    'selesai' => [
        'tab_key' => 'selesai',
        'label'   => 'Selesai',
        'icon'    => 'ph-bold ph-check',
        'class'   => 'text-[#16A34A]',
    ],
    'dibatalkan' => [
        'tab_key' => 'dibatalkan',
        'label'   => 'Dibatalkan',
        'icon'    => 'ph-x-circle',
        'class'   => 'text-red-600',
    ],
];

// Ambil daftar pesanan user dari database (tanpa N+1 query)
$orders = [];
try {
    $stmtOrders = $db->prepare("
        SELECT id, id_barter, tipe_transaksi, biaya_layanan, total_harga, metode_bayar,
               alamat_kirim, nomor_resi, status_pesanan, created_at
        FROM pesanan
        WHERE id_pembeli = ?
        ORDER BY created_at DESC, id DESC
    ");
    $stmtOrders->execute([$userId]);
    $orderRows = $stmtOrders->fetchAll();

    if (!empty($orderRows)) {
        $orderIds = array_map(static fn(array $r): int => (int)$r['id'], $orderRows);
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));

        $stmtDetails = $db->prepare("
            SELECT dp.id_pesanan, dp.id_produk, dp.kuantitas, dp.harga_satuan,
                   p.nama_produk, p.foto, p.kondisi, p.harga AS harga_produk,
                   k.nama_kategori,
                   u.nama AS nama_penjual
            FROM detail_pesanan dp
            JOIN produk p ON dp.id_produk = p.id
            JOIN kategori k ON p.id_kategori = k.id
            JOIN pengguna u ON p.id_penjual = u.id
            WHERE dp.id_pesanan IN ($placeholders)
            ORDER BY dp.id ASC
        ");
        $stmtDetails->execute($orderIds);
        $detailRows = $stmtDetails->fetchAll();

        $itemsByOrder = [];
        foreach ($detailRows as $d) {
            $itemsByOrder[(int)$d['id_pesanan']][] = $d;
        }

        $returnByOrder = [];
        try {
            $stmtReturns = $db->prepare("
                SELECT pg.id, pg.id_pesanan, pg.alasan, pg.deskripsi, pg.estimasi_dana,
                       pg.status, pg.alasan_tolak, pg.created_at,
                       (SELECT COUNT(*) FROM pengembalian_bukti pb WHERE pb.id_pengembalian = pg.id) AS jumlah_bukti
                FROM pengembalian pg
                WHERE pg.id_pesanan IN ($placeholders) AND pg.id_pembeli = ?
            ");
            $stmtReturns->execute(array_merge($orderIds, [$userId]));
            foreach ($stmtReturns->fetchAll() as $rRow) {
                $rid = (int)$rRow['id'];
                $oidKey = (int)$rRow['id_pesanan'];
                $returnByOrder[$oidKey] = [
                    'id'            => $rid,
                    'order_id'      => $oidKey,
                    'kode'          => '#RET-' . str_pad((string)$rid, 3, '0', STR_PAD_LEFT),
                    'status'        => (string)$rRow['status'],
                    'alasan'        => (string)$rRow['alasan'],
                    'deskripsi'     => (string)$rRow['deskripsi'],
                    'alasan_tolak'  => trim((string)($rRow['alasan_tolak'] ?? '')),
                    'estimasi_dana' => formatRupiah((int)$rRow['estimasi_dana']),
                    'tanggal'       => formatTanggalPesanan((string)$rRow['created_at']),
                    'jumlah_bukti'  => (int)$rRow['jumlah_bukti'],
                ];
            }
        } catch (Throwable $e) {
            $returnByOrder = [];
        }

        $reviewByOrder = [];
        try {
            $stmtReviews = $db->prepare("
                SELECT id_pesanan, id_produk, rating
                FROM ulasan
                WHERE id_pesanan IN ($placeholders)
            ");
            $stmtReviews->execute($orderIds);
            foreach ($stmtReviews->fetchAll() as $revRow) {
                $revOid = (int)$revRow['id_pesanan'];
                $revPid = (int)$revRow['id_produk'];
                $reviewByOrder[$revOid][$revPid] = [
                    'id_produk' => $revPid,
                    'rating'    => (int)$revRow['rating'],
                ];
            }
        } catch (Throwable $e) {
            $reviewByOrder = [];
        }

        foreach ($orderRows as $row) {
            $oid = (int)$row['id'];
            $rawItems = $itemsByOrder[$oid] ?? [];
            $ts = strtotime((string)$row['created_at']) ?: time();
            $orderCode = 'LE-' . date('Ymd', $ts) . '-' . str_pad((string)$oid, 3, '0', STR_PAD_LEFT);

            $sellerNames = [];
            $formattedItems = [];
            foreach ($rawItems as $it) {
                $sellerName = trim((string)($it['nama_penjual'] ?? ''));
                if ($sellerName !== '' && !in_array($sellerName, $sellerNames, true)) {
                    $sellerNames[] = $sellerName;
                }
                $formattedItems[] = [
                    'id_produk'     => (int)$it['id_produk'],
                    'nama'          => (string)$it['nama_produk'],
                    'kategori'      => (string)($it['nama_kategori'] ?? 'Elektronik'),
                    'kondisi'       => (string)($it['kondisi'] ?? 'Bekas'),
                    'qty'           => (int)$it['kuantitas'],
                    'harga'         => (int)$it['harga_satuan'],
                    'harga_katalog' => (int)($it['harga_produk'] ?? 0),
                    'foto'          => $it['foto'] !== null && trim((string)$it['foto']) !== '' ? (string)$it['foto'] : null,
                ];
            }

            $tokoLabel = 'Penjual Loot-E';
            if (count($sellerNames) === 1) {
                $tokoLabel = $sellerNames[0];
            } elseif (count($sellerNames) > 1) {
                $tokoLabel = $sellerNames[0] . ' (+' . (count($sellerNames) - 1) . ' toko)';
            }

            $dbStatus = (string)$row['status_pesanan'];
            $meta = $statusMetaMap[$dbStatus] ?? $statusMetaMap['menunggu_pembayaran'];
            $isArrived = ($dbStatus === 'dikirim') && !empty($_SESSION['demo_arrived_orders'][$oid]);
            $returnData = $returnByOrder[$oid] ?? null;
            $returnStatus = $returnData !== null ? (string)$returnData['status'] : null;

            $barterIdOrder = isset($row['id_barter']) && $row['id_barter'] !== null ? (int)$row['id_barter'] : null;
            $barterLock    = ($dbStatus === 'dibayar' && $barterIdOrder !== null && $barterIdOrder > 0)
                ? apakahPengirimanBarterTerkunci($db, $barterIdOrder)
                : ['locked' => false];
            $isBarterLocked = !empty($barterLock['locked']);

            $statusTabKey = $meta['tab_key'];
            if ($returnData !== null) {
                $statusTabKey = 'pengembalian';
                if ($returnStatus === 'disetujui') {
                    $statusLabelDisplay = 'Pengembalian Disetujui';
                    $statusIconDisplay  = 'ph-check-circle';
                    $statusClassDisplay = 'text-[#0369A1]';
                } elseif ($returnStatus === 'ditolak') {
                    $statusLabelDisplay = 'Pengembalian Ditolak';
                    $statusIconDisplay  = 'ph-x-circle';
                    $statusClassDisplay = 'text-red-600';
                } elseif ($returnStatus === 'selesai') {
                    $statusLabelDisplay = 'Pengembalian Selesai';
                    $statusIconDisplay  = 'ph-check-circle';
                    $statusClassDisplay = 'text-[#16A34A]';
                } else {
                    $statusLabelDisplay = 'Pengembalian Diajukan';
                    $statusIconDisplay  = 'ph-clock-counter-clockwise';
                    $statusClassDisplay = 'text-[#B45309]';
                }
            } elseif ($isBarterLocked) {
                $statusLabelDisplay = 'Menunggu Lawan Barter Checkout';
                $statusIconDisplay  = 'ph-hourglass-medium';
                $statusClassDisplay = 'text-[#B45309]';
            } else {
                $statusLabelDisplay = $isArrived ? 'Tiba di Tujuan' : $meta['label'];
                $statusIconDisplay  = $isArrived ? 'ph-map-pin-line' : $meta['icon'];
                $statusClassDisplay = $isArrived ? 'text-emerald-700' : $meta['class'];
            }

            $orders[] = [
                'id'             => $oid,
                'order_code'     => $orderCode,
                'tipe_transaksi' => (string)($row['tipe_transaksi'] ?? 'beli_langsung'),
                'tanggal'        => formatTanggalPesanan((string)$row['created_at']),
                'timestamp'     => $ts,
                'toko'          => $tokoLabel,
                'db_status'     => $dbStatus,
                'barter_locked' => $isBarterLocked,
                'is_arrived'    => $isArrived,
                'has_return'    => $returnData !== null,
                'return_data'   => $returnData,
                'review_summary' => summarizeOrderReviews($formattedItems, $reviewByOrder[$oid] ?? []),
                'status_key'    => $statusTabKey,
                'status_label'  => $statusLabelDisplay,
                'status_icon'   => $statusIconDisplay,
                'status_class'  => $statusClassDisplay,
                'total'         => (int)$row['total_harga'],
                'nomor_resi'    => trim((string)($row['nomor_resi'] ?? '')),
                'items'         => $formattedItems,
            ];
        }
    }
} catch (PDOException $e) {
    $orders = [];
    if ($flash === null) {
        $flash = ['type' => 'error', 'message' => 'Gagal memuat daftar pesanan. Silakan muat ulang halaman.'];
    }
}

$hasAnyOrders = !empty($orders);
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Pesanan Saya | Loot-E</title>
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

        a:focus-visible,
        button:focus-visible,
        input:focus-visible,
        select:focus-visible,
        .order-card:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        .order-card {
            position: relative;
            cursor: pointer;
            transition: transform 200ms cubic-bezier(0.22, 1, 0.36, 1),
                box-shadow 200ms ease-out,
                border-color 200ms ease-out;
        }

        .order-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: var(--brand-yellow);
            transform: scaleX(0);
            transform-origin: left;
            transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
            pointer-events: none;
        }

        .order-card:hover {
            transform: translateY(-2px);
            border-color: #D1D5DB;
            box-shadow: 0 10px 22px -10px rgba(39, 39, 39, 0.12);
        }

        .order-card:hover::before {
            transform: scaleX(1);
        }

        .order-card .order-hover-hint {
            opacity: 0;
            transform: translateY(6px);
            transition: opacity 180ms ease-out, transform 180ms ease-out;
        }

        .order-card:hover .order-hover-hint,
        .order-card:focus-visible .order-hover-hint {
            opacity: 1;
            transform: translateY(0);
        }

        @media (prefers-reduced-motion: reduce) {

            *,
            .order-card,
            .order-card::before,
            .order-card .order-hover-hint {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }

            .order-card:hover {
                transform: none;
            }

            .order-card .order-hover-hint {
                transform: none;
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

            <?php require_once 'components/account_sidebar.php'; ?>

            <!-- Area Konten Utama Pesanan -->
            <section class="flex-1 w-full min-w-0">
                <!-- Judul Halaman -->
                <header>
                    <h1 class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Pesanan Saya
                    </h1>
                    <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                        Kelola dan pantau semua pesananmu di Loot-E
                    </p>
                </header>

                <!-- Banner Peringatan Belum Terverifikasi -->
                <?php if (!$isVerified): ?>
                    <div id="banner-verifikasi"
                        class="mt-5 bg-[#F5EFD9] px-5 py-4 sm:px-6 sm:py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div class="flex items-center gap-3.5 min-w-0">
                            <div class="w-11 h-11 rounded-full bg-brand-yellow flex items-center justify-center shrink-0">
                                <i class="ph-bold ph-shield-check text-[22px] text-[#854D0E]" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0">
                                <h2 class="text-sm font-bold text-[#272727] leading-snug">
                                    Belum Terverifikasi
                                </h2>
                                <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                    Selesaikan verifikasi akun terlebih dahulu untuk mulai menjual produk di Loot-E.
                                </p>
                            </div>
                        </div>
                        <a href="verifikasi_akun.php"
                            class="inline-flex items-center justify-center gap-2 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] font-bold text-xs sm:text-[13px] px-5 py-2.5 rounded-[2px] transition shrink-0 cursor-pointer self-start sm:self-center">
                            <span>Verifikasi Sekarang</span>
                            <i class="ph ph-arrow-right text-sm font-bold" aria-hidden="true"></i>
                        </a>
                    </div>
                <?php endif; ?>

                <!-- Filter Tab Status Pesanan -->
                <div role="tablist" aria-label="Filter status pesanan"
                    class="mt-5 flex flex-wrap items-center gap-2">
                    <?php foreach ($statusTabs as $index => $tab): ?>
                        <?php $isDefaultActive = $index === 0; ?>
                        <button type="button"
                            role="tab"
                            aria-selected="<?= $isDefaultActive ? 'true' : 'false' ?>"
                            data-status-tab="<?= htmlspecialchars($tab['id'], ENT_QUOTES, 'UTF-8') ?>"
                            class="order-status-tab px-4 py-2 text-xs sm:text-[13px] rounded-[2px] border transition cursor-pointer <?= $isDefaultActive ? 'bg-brand-yellow border-brand-yellow text-[#272727] font-semibold' : 'bg-white border-gray-200 text-[#374151] hover:border-gray-300 hover:bg-gray-50 font-medium' ?>">
                            <?= htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- Bar Pencarian & Urutkan -->
                <div class="mt-4 flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5">
                    <div class="relative flex-1">
                        <i class="ph ph-magnifying-glass text-base text-gray-400 pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2" aria-hidden="true"></i>
                        <label for="order-search-input" class="sr-only">Cari produk dalam pesanan</label>
                        <input type="search" id="order-search-input"
                            placeholder="Cari produk dalam pesanan..."
                            class="w-full h-10 pl-10 pr-4 bg-white border border-gray-200/90 rounded-[2px] text-xs sm:text-[13px] text-[#272727] placeholder-gray-400 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition" />
                    </div>

                    <div class="relative w-full sm:w-[152px] shrink-0">
                        <label for="order-sort-select" class="sr-only">Urutkan pesanan</label>
                        <select id="order-sort-select"
                            class="w-full h-10 pl-3.5 pr-9 bg-white border border-gray-200/90 rounded-[2px] text-xs sm:text-[13px] font-medium text-[#272727] appearance-none cursor-pointer focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition">
                            <option value="terbaru" selected>Terbaru</option>
                            <option value="terlama">Terlama</option>
                            <option value="total_desc">Total Tertinggi</option>
                            <option value="total_asc">Total Terendah</option>
                        </select>
                        <i class="ph ph-caret-down text-xs text-gray-600 pointer-events-none absolute right-3 top-1/2 -translate-y-1/2" aria-hidden="true"></i>
                    </div>
                </div>

                <?php if ($hasAnyOrders): ?>
                    <!-- Daftar Kartu Pesanan -->
                    <div id="orders-list" class="mt-4 space-y-4">
                        <?php foreach ($orders as $order): ?>
                            <?php
                            $searchParts = [$order['order_code'], $order['toko'], $order['status_label']];
                            foreach ($order['items'] as $orderItem) {
                                $searchParts[] = $orderItem['nama'];
                                $searchParts[] = $orderItem['kategori'];
                                $searchParts[] = $orderItem['kondisi'];
                            }
                            $searchIndex = strtolower(implode(' ', $searchParts));
                            $primaryProductName = !empty($order['items'][0]['nama']) ? (string)$order['items'][0]['nama'] : 'Pesanan Loot-E';
                            if (count($order['items']) > 1) {
                                $primaryProductName .= ' (+' . (count($order['items']) - 1) . ' produk lainnya)';
                            }
                            ?>
                            <article class="order-card bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)]"
                                tabindex="0"
                                title="Klik kartu untuk melihat detail pesanan <?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>"
                                data-order-id="<?= (int)$order['id'] ?>"
                                data-order-code="<?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>"
                                data-db-status="<?= htmlspecialchars($order['db_status'], ENT_QUOTES, 'UTF-8') ?>"
                                data-barter-locked="<?= !empty($order['barter_locked']) ? '1' : '0' ?>"
                                data-arrived="<?= $order['is_arrived'] ? '1' : '0' ?>"
                                data-has-return="<?= !empty($order['has_return']) ? '1' : '0' ?>"
                                data-resi="<?= htmlspecialchars($order['nomor_resi'], ENT_QUOTES, 'UTF-8') ?>"
                                data-primary-product="<?= htmlspecialchars($primaryProductName, ENT_QUOTES, 'UTF-8') ?>"
                                data-status="<?= htmlspecialchars($order['status_key'], ENT_QUOTES, 'UTF-8') ?>"
                                data-timestamp="<?= (int)$order['timestamp'] ?>"
                                data-total="<?= (int)$order['total'] ?>"
                                data-search="<?= htmlspecialchars($searchIndex, ENT_QUOTES, 'UTF-8') ?>">

                                <!-- Header Kartu Pesanan -->
                                <div class="px-5 py-3.5 border-b border-gray-200/80 flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-xs">
                                        <div class="inline-flex items-center gap-1.5">
                                            <span class="font-bold text-[#272727]">
                                                Order ID: <?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <button type="button"
                                                data-copy-order="<?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>"
                                                aria-label="Salin Order ID <?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>"
                                                title="Salin Order ID"
                                                class="text-gray-400 hover:text-[#272727] transition cursor-pointer inline-flex items-center">
                                                <i class="ph ph-copy text-sm" aria-hidden="true"></i>
                                            </button>
                                        </div>
                                        <span aria-hidden="true" class="text-gray-300">|</span>
                                        <span class="text-gray-500">
                                            <?= htmlspecialchars($order['tanggal'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <span aria-hidden="true" class="text-gray-300">|</span>
                                        <span class="inline-flex items-center gap-1.5 font-semibold text-[#272727]">
                                            <i class="ph ph-storefront text-sm text-gray-500" aria-hidden="true"></i>
                                            <span><?= htmlspecialchars($order['toko'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </span>
                                    </div>

                                    <div class="order-status-badge inline-flex items-center gap-1.5 text-xs font-semibold <?= htmlspecialchars($order['status_class'], ENT_QUOTES, 'UTF-8') ?>">
                                        <?php if ($order['status_icon'] !== ''): ?>
                                            <i class="ph <?= htmlspecialchars($order['status_icon'], ENT_QUOTES, 'UTF-8') ?> text-sm" aria-hidden="true"></i>
                                        <?php endif; ?>
                                        <span><?= htmlspecialchars($order['status_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                </div>

                                <!-- Daftar Produk dalam Pesanan -->
                                <div class="px-5 divide-y divide-gray-200/70">
                                    <?php $totalOrderItems = count($order['items']); ?>
                                    <?php foreach ($order['items'] as $itemIdx => $item): ?>
                                        <?php
                                        $isLastOrderItem = ($itemIdx === $totalOrderItems - 1);
                                        $isBaru = strtolower(trim($item['kondisi'])) === 'baru';
                                        // Selaras dengan warna tag kondisi di display (search.php & detail_produk.php), lembut dan mudah dibaca
                                        $kondisiClasses = $isBaru
                                            ? 'bg-emerald-50 text-emerald-700 border border-emerald-200/70'
                                            : 'bg-[#FFF8E1] text-[#92400E] border border-amber-200/70';
                                        $itemSubtotal = (int)$item['harga'] * (int)$item['qty'];
                                        $catIcon = kategoriIcon($item['kategori']);
                                        $detailHref = 'detail_produk.php?id=' . (int)$item['id_produk'];
                                        ?>
                                        <div class="py-4 flex items-start justify-between gap-3 sm:gap-4">
                                            <div class="flex items-center gap-3.5 min-w-0">
                                                <!-- Thumbnail Produk (Fallback Ikon Kategori) -->
                                                <a href="<?= htmlspecialchars($detailHref, ENT_QUOTES, 'UTF-8') ?>"
                                                    aria-label="Lihat detail <?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                                    class="w-16 h-16 shrink-0 bg-[#F7F7F8] border border-gray-200/80 rounded-[2px] flex flex-col items-center justify-center p-1.5 overflow-hidden hover:border-gray-300 transition">
                                                    <?php if (!empty($item['foto'])): ?>
                                                        <img src="<?= htmlspecialchars($item['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                            alt="<?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>"
                                                            width="64" height="64"
                                                            class="w-full h-full object-contain" />
                                                    <?php else: ?>
                                                        <i class="ph <?= htmlspecialchars($catIcon, ENT_QUOTES, 'UTF-8') ?> text-2xl text-gray-600" aria-hidden="true"></i>
                                                        <span class="text-[9px] font-semibold text-gray-500 uppercase tracking-wide mt-0.5 leading-none truncate max-w-full">
                                                            <?= htmlspecialchars($item['kategori'], ENT_QUOTES, 'UTF-8') ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </a>

                                                <!-- Detail Produk -->
                                                <div class="min-w-0">
                                                    <span class="inline-block text-[10px] font-semibold px-2 py-0.5 rounded-[3px] leading-tight <?= $kondisiClasses ?>">
                                                        <?= htmlspecialchars($item['kondisi'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <h3 class="mt-1 text-sm font-bold text-[#272727] leading-snug">
                                                        <a href="<?= htmlspecialchars($detailHref, ENT_QUOTES, 'UTF-8') ?>" class="hover:underline">
                                                            <?= htmlspecialchars($item['nama'], ENT_QUOTES, 'UTF-8') ?>
                                                        </a>
                                                    </h3>
                                                    <p class="mt-0.5 text-xs text-gray-500 tabular-nums">
                                                        <?= (int)$item['qty'] ?> barang x <?= htmlspecialchars(formatRupiah((int)$item['harga']), ENT_QUOTES, 'UTF-8') ?>
                                                    </p>
                                                </div>
                                            </div>

                                            <!-- Harga Item & Hint Hover Lihat Detail -->
                                            <div class="text-right shrink-0 flex flex-col items-end justify-between self-stretch gap-2">
                                                <span class="text-sm font-bold text-[#272727] tabular-nums">
                                                    <?= htmlspecialchars(formatRupiah($itemSubtotal), ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                                <?php if ($isLastOrderItem): ?>
                                                    <span aria-hidden="true"
                                                        class="order-hover-hint pointer-events-none hidden sm:inline-flex items-center gap-1 bg-brand-yellow text-[#272727] text-[10px] font-semibold px-2.5 py-1 rounded-[2px] shadow-2xs">
                                                        <span>Lihat Detail</span>
                                                        <i class="ph ph-arrow-up-right text-[10px]" aria-hidden="true"></i>
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <!-- Banner Status Pengembalian / Notifikasi Tiba di Lokasi -->
                                <?php if (!empty($order['return_data'])): ?>
                                    <?php
                                    $retInfo = $order['return_data'];
                                    $retSt   = (string)$retInfo['status'];
                                    if ($retSt === 'disetujui') {
                                        $retBannerCls = 'bg-sky-50 border-sky-200/80 text-sky-900';
                                        $retIconCls   = 'ph-fill ph-check-circle text-sky-600';
                                        $retTitle     = 'Pengembalian ' . $retInfo['kode'] . ' disetujui penjual.';
                                        $retBody      = 'Estimasi pengembalian dana ' . $retInfo['estimasi_dana'] . ' sedang diproses sesuai instruksi retur.';
                                    } elseif ($retSt === 'ditolak') {
                                        $retBannerCls = 'bg-red-50 border-red-200/80 text-red-900';
                                        $retIconCls   = 'ph-fill ph-x-circle text-red-600';
                                        $retTitle     = 'Pengajuan pengembalian ' . $retInfo['kode'] . ' ditolak penjual.';
                                        $retBody      = $retInfo['alasan_tolak'] !== '' ? 'Alasan: ' . $retInfo['alasan_tolak'] : 'Kamu dapat melihat rincian atau mengonfirmasi penerimaan pesanan.';
                                    } elseif ($retSt === 'selesai') {
                                        $retBannerCls = 'bg-emerald-50 border-emerald-200/80 text-emerald-900';
                                        $retIconCls   = 'ph-fill ph-check-circle text-emerald-600';
                                        $retTitle     = 'Pengembalian ' . $retInfo['kode'] . ' selesai.';
                                        $retBody      = 'Dana sebesar ' . $retInfo['estimasi_dana'] . ' telah dikembalikan.';
                                    } else {
                                        $retBannerCls = 'bg-[#FEF6D8] border-[#FDE68A] text-[#92400E]';
                                        $retIconCls   = 'ph-fill ph-clock text-[#B45309]';
                                        $retTitle     = 'Pengajuan pengembalian ' . $retInfo['kode'] . ' sedang ditinjau penjual.';
                                        $retBody      = 'Dana Rekber Loot-E tetap aman ditahan selama proses peninjauan.';
                                    }
                                    ?>
                                    <div class="px-5 py-2.5 border-t flex flex-wrap items-center justify-between gap-2 text-xs <?= $retBannerCls ?>">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <i class="<?= $retIconCls ?> text-base shrink-0" aria-hidden="true"></i>
                                            <span class="leading-snug">
                                                <strong><?= htmlspecialchars($retTitle, ENT_QUOTES, 'UTF-8') ?></strong>
                                                <?= htmlspecialchars($retBody, ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div class="order-arrival-notice <?= $order['is_arrived'] ? '' : 'hidden ' ?>px-5 py-2.5 bg-emerald-50 border-t border-emerald-200/80 flex flex-wrap items-center justify-between gap-2 text-xs text-emerald-900">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <i class="ph-fill ph-check-circle text-emerald-600 text-base shrink-0" aria-hidden="true"></i>
                                            <span class="leading-snug">
                                                <strong>Pesanan telah tiba di lokasi tujuan.</strong> Pastikan kamu sudah memeriksa kondisi barang sebelum menerima pesanan.
                                            </span>
                                        </div>
                                        <button type="button"
                                            data-demo-toast="Demo: Halaman Notifikasi rincian pengiriman <?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?> belum tersedia saat ini."
                                            class="text-[11px] font-bold text-emerald-800 hover:underline shrink-0 cursor-pointer">
                                            Lihat Notifikasi
                                        </button>
                                    </div>
                                <?php endif; ?>

                                <!-- Footer Kartu: Total Pembayaran & Tombol Aksi -->
                                <div class="px-5 py-3.5 border-t border-gray-200/80 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                    <div class="flex items-baseline gap-2.5">
                                        <span class="text-xs text-gray-500">Total Pembayaran</span>
                                        <span class="text-base font-extrabold text-[#272727] tabular-nums">
                                            <?= htmlspecialchars(formatRupiah((int)$order['total']), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </div>

                                    <div class="order-actions-wrap flex flex-wrap items-center gap-2.5">
                                        <?php if (!empty($order['return_data'])): ?>
                                            <?php $retStatusAction = (string)$order['return_data']['status']; ?>
                                            <?php if ($retStatusAction === 'ditolak' && $order['db_status'] === 'dikirim'): ?>
                                                <button type="button"
                                                    data-open-receive-modal
                                                    data-order-id="<?= (int)$order['id'] ?>"
                                                    data-order-code="<?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>"
                                                    data-product-name="<?= htmlspecialchars($primaryProductName, ENT_QUOTES, 'UTF-8') ?>"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph-bold ph-check-circle text-sm" aria-hidden="true"></i>
                                                    <span>Terima Pesanan</span>
                                                </button>
                                            <?php endif; ?>
                                            <button type="button"
                                                data-open-return-status
                                                data-order-id="<?= (int)$order['id'] ?>"
                                                class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 text-[#272727] font-bold active:scale-[0.99] text-xs px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                <i class="ph ph-clock-counter-clockwise text-sm" aria-hidden="true"></i>
                                                <span>Lihat Status Pengembalian</span>
                                            </button>
                                            <?php if ($retStatusAction === 'selesai'): ?>
                                                <form method="POST" action="pesanan.php" class="inline-block">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                                    <input type="hidden" name="action" value="beli_lagi" />
                                                    <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>" />
                                                    <button type="submit"
                                                        class="inline-flex items-center justify-center gap-1.5 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-300 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                        <i class="ph ph-shopping-cart-simple text-sm" aria-hidden="true"></i>
                                                        <span>Beli Lagi</span>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        <?php elseif ($order['db_status'] === 'dikirim'): ?>
                                            <?php if ($order['is_arrived']): ?>
                                                <button type="button"
                                                    data-open-receive-modal
                                                    data-order-id="<?= (int)$order['id'] ?>"
                                                    data-order-code="<?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>"
                                                    data-product-name="<?= htmlspecialchars($primaryProductName, ENT_QUOTES, 'UTF-8') ?>"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph-bold ph-check-circle text-sm" aria-hidden="true"></i>
                                                    <span>Terima Pesanan</span>
                                                </button>
                                                <a href="aju_pengembalian.php?id=<?= (int)$order['id'] ?>"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-white hover:bg-red-50 active:scale-[0.99] text-red-700 border border-red-200 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph ph-arrow-u-up-left text-sm" aria-hidden="true"></i>
                                                    <span>Ajukan Pengembalian</span>
                                                </a>
                                                <a href="lacak_pesanan.php?id=<?= (int)$order['id'] ?>"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-300 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph ph-truck text-sm" aria-hidden="true"></i>
                                                    <span>Lacak Pengiriman</span>
                                                </a>
                                            <?php else: ?>
                                                <a href="lacak_pesanan.php?id=<?= (int)$order['id'] ?>"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph ph-truck text-sm" aria-hidden="true"></i>
                                                    <span>Lacak Pengiriman</span>
                                                </a>
                                            <?php endif; ?>
                                        <?php elseif ($order['db_status'] === 'menunggu_pembayaran'): ?>
                                            <button type="button"
                                                data-demo-toast="Demo: Halaman pembayaran untuk <?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?> belum tersedia saat ini."
                                                class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                <i class="ph ph-credit-card text-sm" aria-hidden="true"></i>
                                                <span>Bayar Sekarang</span>
                                            </button>
                                            <form method="POST" action="pesanan.php" class="inline-block"
                                                onsubmit="return confirm('Batalkan pesanan <?= htmlspecialchars($order['order_code'], ENT_QUOTES, 'UTF-8') ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                                <input type="hidden" name="action" value="batalkan_pesanan" />
                                                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>" />
                                                <button type="submit"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-300 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph ph-x-circle text-sm" aria-hidden="true"></i>
                                                    <span>Batalkan Pesanan</span>
                                                </button>
                                            </form>
                                        <?php elseif ($order['db_status'] === 'dibayar'): ?>
                                            <a href="lacak_pesanan.php?id=<?= (int)$order['id'] ?>"
                                                class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                <i class="ph ph-truck text-sm" aria-hidden="true"></i>
                                                <span>Lacak Pengiriman</span>
                                            </a>
                                        <?php elseif ($order['db_status'] === 'selesai'): ?>
                                            <?php $revSummary = $order['review_summary']; ?>
                                            <?php if (!empty($revSummary['all_reviewed'])): ?>
                                                <span data-review-badge
                                                    class="inline-flex items-center justify-center gap-1.5 bg-[#FFFBEB] border border-amber-200 text-[#92400E] text-xs font-bold px-3.5 py-2 rounded-[2px]">
                                                    <i class="ph-fill ph-star text-[#FFC914] text-sm" aria-hidden="true"></i>
                                                    <span><?= htmlspecialchars((string)$revSummary['badge_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </span>
                                            <?php else: ?>
                                                <button type="button"
                                                    data-open-review-modal
                                                    data-order-id="<?= (int)$order['id'] ?>"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph-bold ph-star text-sm" aria-hidden="true"></i>
                                                    <span data-review-btn-label><?= htmlspecialchars((string)$revSummary['button_label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </button>
                                            <?php endif; ?>
                                            <form method="POST" action="pesanan.php" class="inline-block">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                                <input type="hidden" name="action" value="beli_lagi" />
                                                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>" />
                                                <button type="submit"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-300 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph ph-shopping-cart-simple text-sm" aria-hidden="true"></i>
                                                    <span>Beli Lagi</span>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <form method="POST" action="pesanan.php" class="inline-block">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                                                <input type="hidden" name="action" value="beli_lagi" />
                                                <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>" />
                                                <button type="submit"
                                                    class="inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                                                    <i class="ph ph-shopping-cart-simple text-sm" aria-hidden="true"></i>
                                                    <span>Beli Lagi</span>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>

                    <!-- Empty State Filter / Pencarian -->
                    <div id="orders-empty-state"
                        class="hidden mt-4 bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] px-6 py-12 text-center">
                        <div class="w-12 h-12 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-gray-500">
                            <i class="ph ph-package text-2xl" aria-hidden="true"></i>
                        </div>
                        <h2 id="orders-empty-title" class="mt-3 text-sm font-bold text-[#272727]">
                            Belum ada pesanan ditemukan
                        </h2>
                        <p id="orders-empty-desc" class="mt-1 text-xs text-gray-500 max-w-sm mx-auto leading-relaxed">
                            Tidak ada pesanan yang cocok dengan filter atau kata kunci pencarian saat ini.
                        </p>
                        <button type="button" id="orders-reset-filter"
                            class="mt-4 inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer">
                            <span>Tampilkan Semua Pesanan</span>
                        </button>
                    </div>
                <?php else: ?>
                    <!-- Empty State Awal (User belum memiliki pesanan sama sekali) -->
                    <div id="orders-empty-initial"
                        class="mt-4 bg-white border border-gray-200/80 shadow-[0_1px_2px_rgba(0,0,0,0.03)] px-6 py-14 text-center">
                        <div class="w-14 h-14 mx-auto rounded-full bg-[#F4F4F4] flex items-center justify-center text-gray-500">
                            <i class="ph ph-package text-3xl" aria-hidden="true"></i>
                        </div>
                        <h2 class="mt-3.5 text-sm sm:text-base font-bold text-[#272727]">
                            Belum ada pesanan
                        </h2>
                        <p class="mt-1 text-xs sm:text-[13px] text-gray-500 max-w-sm mx-auto leading-relaxed">
                            Pesanan dari produk yang kamu beli atau checkout akan muncul di sini.
                        </p>
                        <a href="search.php"
                            class="mt-5 inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-5 py-2.5 rounded-[2px] transition">
                            <i class="ph ph-magnifying-glass text-sm font-bold" aria-hidden="true"></i>
                            <span>Cari Produk Sekarang</span>
                        </a>
                    </div>
                <?php endif; ?>
            </section>

        </div>
    </main>

    <!-- Modal Konfirmasi Terima Pesanan -->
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
                        <p id="receive-modal-order-code" class="text-xs font-semibold text-gray-500 mt-0.5 tabular-nums">
                            Order ID: -
                        </p>
                    </div>
                </div>
                <button type="button"
                    id="btn-receive-close-x"
                    aria-label="Tutup dialog konfirmasi"
                    class="w-8 h-8 flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition cursor-pointer">
                    <i class="ph-bold ph-x text-sm" aria-hidden="true"></i>
                </button>
            </div>

            <div class="mt-4 bg-[#FFFDF5] border border-amber-200/80 p-3.5 text-xs text-gray-700 leading-relaxed space-y-1.5">
                <p class="font-bold text-[#272727]" id="receive-modal-product-name">-</p>
                <p>
                    Pastikan kamu sudah menerima paket dan memeriksa kondisi fisik serta fungsi barang secara menyeluruh (disarankan disertai video unboxing).
                </p>
                <p class="text-amber-900 font-medium">
                    Setelah pesanan diterima, dana Rekber Loot-E akan diteruskan ke penjual dan pengajuan pengembalian tidak dapat dilakukan lagi.
                </p>
            </div>

            <form method="POST" action="pesanan.php" id="form-confirm-receive" class="mt-4">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="action" value="terima_pesanan" />
                <input type="hidden" name="order_id" id="receive-modal-order-id" value="" />

                <label class="flex items-start gap-2.5 text-xs text-gray-700 cursor-pointer select-none py-1">
                    <input type="checkbox"
                        id="receive-check-confirm"
                        class="mt-0.5 w-4 h-4 accent-[#FFC914] border-gray-300 cursor-pointer shrink-0" />
                    <span class="leading-relaxed">
                        Saya sudah menerima paket dan memastikan barang dalam kondisi sesuai pesanan.
                    </span>
                </label>

                <div class="mt-5 flex flex-col-reverse sm:flex-row gap-2.5">
                    <button type="button"
                        id="btn-receive-cancel"
                        class="sm:w-28 min-h-[44px] border border-gray-300 hover:bg-gray-50 text-gray-700 font-semibold text-xs py-2.5 px-4 transition cursor-pointer">
                        Batal
                    </button>
                    <button type="submit"
                        id="btn-receive-submit"
                        disabled
                        class="flex-1 min-h-[44px] bg-brand-yellow hover:bg-yellow-400 active:bg-yellow-500 disabled:opacity-50 disabled:cursor-not-allowed text-[#272727] font-bold text-xs sm:text-sm py-2.5 px-4 transition shadow-2xs cursor-pointer">
                        Ya, Terima Pesanan
                    </button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Status Pengembalian -->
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
                        <span id="pesanan-ret-badge" class="inline-flex items-center px-2.5 py-0.5 rounded-[2px] text-[11px] font-semibold"></span>
                    </div>
                    <p id="pesanan-ret-meta" class="text-xs text-[#6B7280] mt-1"></p>
                </div>
                <button type="button" data-close-return-status
                    aria-label="Tutup modal status pengembalian"
                    class="w-8 h-8 -mr-2 -mt-1 flex items-center justify-center text-[#52525B] hover:text-[#272727] hover:bg-gray-100 rounded-[2px] transition shrink-0 cursor-pointer">
                    <i class="ph ph-x text-lg" aria-hidden="true"></i>
                </button>
            </div>

            <div id="pesanan-ret-banner" class="mt-4 rounded-[2px] border px-4 py-3.5">
                <div class="flex items-start gap-2.5">
                    <i id="pesanan-ret-icon" class="text-lg shrink-0 mt-0.5" aria-hidden="true"></i>
                    <div class="min-w-0">
                        <p id="pesanan-ret-title" class="text-xs sm:text-[13px] font-bold text-[#272727] leading-snug"></p>
                        <p id="pesanan-ret-desc" class="text-xs text-[#52525B] mt-0.5 leading-relaxed"></p>
                    </div>
                </div>

                <div id="pesanan-ret-reject-box" class="hidden mt-3 pt-3 border-t border-red-200/80 pl-7">
                    <p class="text-[11px] font-bold text-[#991B1B]">Alasan Penolakan dari Penjual:</p>
                    <p id="pesanan-ret-reject-text" class="text-xs text-[#7F1D1D] mt-0.5 leading-relaxed"></p>
                </div>
            </div>

            <div class="mt-4 border border-gray-200 rounded-[2px] p-4 space-y-3 text-xs">
                <div class="flex items-center justify-between gap-3 pb-2.5 border-b border-gray-100">
                    <span class="text-[#6B7280]">Estimasi Pengembalian Dana</span>
                    <span id="pesanan-ret-dana" class="text-sm font-extrabold text-[#272727] tabular-nums"></span>
                </div>
                <div>
                    <span class="block text-[11px] text-[#6B7280]">Alasan Pengembalian</span>
                    <span id="pesanan-ret-alasan" class="block font-semibold text-[#272727] mt-0.5"></span>
                </div>
                <div>
                    <span class="block text-[11px] text-[#6B7280]">Deskripsi Keluhan</span>
                    <p id="pesanan-ret-deskripsi" class="text-[#374151] mt-0.5 leading-relaxed"></p>
                </div>
                <div class="pt-2 border-t border-gray-100 flex items-center justify-between text-[11px] text-[#6B7280]">
                    <span class="inline-flex items-center gap-1.5">
                        <i class="ph ph-image text-sm text-[#52525B]" aria-hidden="true"></i>
                        <span id="pesanan-ret-bukti"></span>
                    </span>
                    <a id="pesanan-ret-detail-link" href="aju_pengembalian.php"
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

    <?php require_once 'components/modal_ulasan.php'; ?>

    <!-- Toast Notifikasi -->
    <div id="order-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <!-- Footer & Help FAB -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const tabs = Array.from(document.querySelectorAll('.order-status-tab'));
            const searchInput = document.getElementById('order-search-input');
            const sortSelect = document.getElementById('order-sort-select');
            const ordersList = document.getElementById('orders-list');
            const emptyState = document.getElementById('orders-empty-state');
            const emptyTitle = document.getElementById('orders-empty-title');
            const emptyDesc = document.getElementById('orders-empty-desc');
            const resetBtn = document.getElementById('orders-reset-filter');
            const toast = document.getElementById('order-toast');
            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const ACTIVE_CLASSES = ['bg-brand-yellow', 'border-brand-yellow', 'text-[#272727]', 'font-semibold'];
            const INACTIVE_CLASSES = ['bg-white', 'border-gray-200', 'text-[#374151]', 'hover:border-gray-300', 'hover:bg-gray-50', 'font-medium'];

            let activeStatus = 'semua';
            let toastTimer = null;

            function showToast(message, type) {
                if (!toast || !message) return;
                toast.textContent = message;
                toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500');
                toast.classList.add(type === 'error' ? 'border-red-500' : 'border-brand-yellow');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toast.classList.add('hidden');
                }, 3500);
            }

            function getOrderCards() {
                return ordersList ? Array.from(ordersList.querySelectorAll('.order-card')) : [];
            }

            function sortCards(cards, mode) {
                if (!ordersList) return;
                cards.sort(function(a, b) {
                    const timeA = Number(a.dataset.timestamp || 0);
                    const timeB = Number(b.dataset.timestamp || 0);
                    const totalA = Number(a.dataset.total || 0);
                    const totalB = Number(b.dataset.total || 0);

                    if (mode === 'terlama') return timeA - timeB;
                    if (mode === 'total_desc') return totalB - totalA;
                    if (mode === 'total_asc') return totalA - totalB;
                    return timeB - timeA;
                });

                cards.forEach(function(card) {
                    ordersList.appendChild(card);
                });
            }

            function applyFilters() {
                const cards = getOrderCards();
                if (cards.length === 0) return;

                const query = searchInput ? searchInput.value.trim().toLowerCase() : '';
                const sortMode = sortSelect ? sortSelect.value : 'terbaru';

                sortCards(cards, sortMode);

                let visibleCount = 0;
                cards.forEach(function(card) {
                    const statusMatch = activeStatus === 'semua' || card.dataset.status === activeStatus;
                    const searchMatch = query === '' || (card.dataset.search || '').includes(query);
                    const shouldShow = statusMatch && searchMatch;

                    card.classList.toggle('hidden', !shouldShow);
                    if (shouldShow) visibleCount++;
                });

                if (emptyState) {
                    const isEmpty = visibleCount === 0;
                    emptyState.classList.toggle('hidden', !isEmpty);
                    if (isEmpty && emptyTitle && emptyDesc) {
                        if (query !== '') {
                            emptyTitle.textContent = 'Pesanan tidak ditemukan';
                            emptyDesc.textContent = 'Tidak ada pesanan yang cocok dengan kata kunci "' + searchInput.value.trim() + '".';
                        } else {
                            emptyTitle.textContent = 'Belum ada pesanan pada status ini';
                            emptyDesc.textContent = 'Pesanan yang sesuai dengan status terpilih akan muncul di sini.';
                        }
                    }
                }
            }

            function setActiveTab(statusId) {
                activeStatus = statusId;
                tabs.forEach(function(tab) {
                    const isSelected = tab.dataset.statusTab === statusId;
                    tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                    if (isSelected) {
                        tab.classList.remove.apply(tab.classList, INACTIVE_CLASSES);
                        tab.classList.add.apply(tab.classList, ACTIVE_CLASSES);
                    } else {
                        tab.classList.remove.apply(tab.classList, ACTIVE_CLASSES);
                        tab.classList.add.apply(tab.classList, INACTIVE_CLASSES);
                    }
                });
                applyFilters();
            }

            tabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    setActiveTab(tab.dataset.statusTab || 'semua');
                });
            });

            if (searchInput) {
                searchInput.addEventListener('input', applyFilters);
            }

            if (sortSelect) {
                sortSelect.addEventListener('change', applyFilters);
            }

            if (resetBtn) {
                resetBtn.addEventListener('click', function() {
                    if (searchInput) searchInput.value = '';
                    if (sortSelect) sortSelect.value = 'terbaru';
                    setActiveTab('semua');
                });
            }

            document.querySelectorAll('[data-copy-order]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const code = btn.getAttribute('data-copy-order') || '';
                    if (!code) return;
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(code).then(function() {
                            showToast('Order ID ' + code + ' berhasil disalin.', 'info');
                        }).catch(function() {
                            showToast('Order ID: ' + code, 'info');
                        });
                    } else {
                        showToast('Order ID: ' + code, 'info');
                    }
                });
            });

            const csrfToken = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;
            const orderReturnsMap = <?= json_encode($returnByOrder ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const orderReviewMap = <?= json_encode(
                                        array_reduce($orders, function ($acc, $o) {
                                            $acc[(string)$o['id']] = [
                                                'orderId' => (int)$o['id'],
                                                'orderCode' => (string)$o['order_code'],
                                                'tipeTransaksi' => (string)($o['tipe_transaksi'] ?? 'beli_langsung'),
                                                'toko' => (string)$o['toko'],
                                                'items' => array_map(function ($it) {
                                                    return [
                                                        'id_produk' => (int)$it['id_produk'],
                                                        'nama' => (string)$it['nama'],
                                                        'foto' => (string)$it['foto'],
                                                        'qty' => (int)$it['qty'],
                                                        'harga' => (int)$it['harga'],
                                                        'harga_katalog' => (int)($it['harga_katalog'] ?? 0),
                                                    ];
                                                }, $o['items']),
                                                'reviews' => (object)($o['review_summary']['reviews'] ?? []),
                                            ];
                                            return $acc;
                                        }, []),
                                        JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                                    ) ?>;
            const receiveModal = document.getElementById('confirm-receive-modal');
            const receiveOrderIdInput = document.getElementById('receive-modal-order-id');
            const receiveOrderCodeEl = document.getElementById('receive-modal-order-code');
            const receiveProductNameEl = document.getElementById('receive-modal-product-name');
            const receiveCheckbox = document.getElementById('receive-check-confirm');
            const receiveSubmitBtn = document.getElementById('btn-receive-submit');
            const receiveCancelBtn = document.getElementById('btn-receive-cancel');
            const receiveCloseXBtn = document.getElementById('btn-receive-close-x');

            function openReceiveModal(orderId, orderCode, productName) {
                if (!receiveModal) return;
                if (receiveOrderIdInput) receiveOrderIdInput.value = String(orderId || '');
                if (receiveOrderCodeEl) receiveOrderCodeEl.textContent = 'Order ID: ' + (orderCode || '-');
                if (receiveProductNameEl) receiveProductNameEl.textContent = productName || 'Pesanan Loot-E';
                if (receiveCheckbox) receiveCheckbox.checked = false;
                if (receiveSubmitBtn) receiveSubmitBtn.disabled = true;

                if (typeof receiveModal.showModal === 'function' && !receiveModal.open) {
                    receiveModal.showModal();
                }
            }

            function closeReceiveModal() {
                if (receiveModal && receiveModal.open) {
                    receiveModal.close();
                }
            }

            if (receiveCheckbox && receiveSubmitBtn) {
                receiveCheckbox.addEventListener('change', function() {
                    receiveSubmitBtn.disabled = !receiveCheckbox.checked;
                });
            }
            if (receiveCancelBtn) receiveCancelBtn.addEventListener('click', closeReceiveModal);
            if (receiveCloseXBtn) receiveCloseXBtn.addEventListener('click', closeReceiveModal);
            if (receiveModal) {
                receiveModal.addEventListener('click', function(e) {
                    if (e.target === receiveModal) closeReceiveModal();
                });
            }

            // Delegasi klik untuk demo toast, modal terima pesanan, dan klik kartu untuk Lihat Detail Pesanan
            document.addEventListener('click', function(e) {
                const toastTrigger = e.target.closest('[data-demo-toast]');
                if (toastTrigger) {
                    const msg = toastTrigger.getAttribute('data-demo-toast');
                    if (msg) showToast(msg, 'info');
                    return;
                }

                const receiveTrigger = e.target.closest('[data-open-receive-modal]');
                if (receiveTrigger) {
                    openReceiveModal(
                        receiveTrigger.getAttribute('data-order-id'),
                        receiveTrigger.getAttribute('data-order-code'),
                        receiveTrigger.getAttribute('data-product-name')
                    );
                    return;
                }

                const reviewTrigger = e.target.closest('[data-open-review-modal]');
                if (reviewTrigger) {
                    const orderId = String(reviewTrigger.getAttribute('data-order-id') || '');
                    const payload = orderReviewMap[orderId];
                    if (payload && typeof window.openReviewModal === 'function') {
                        if (!payload.reviews || Array.isArray(payload.reviews)) {
                            payload.reviews = {};
                        }
                        const reviewedProductIds = Object.keys(payload.reviews).map(function(k) {
                            return Number(k);
                        }).filter(function(id) {
                            return id > 0;
                        });
                        window.openReviewModal({
                            orderId: payload.orderId,
                            orderCode: payload.orderCode,
                            tipeTransaksi: payload.tipeTransaksi || 'beli_langsung',
                            toko: payload.toko,
                            items: payload.items,
                            reviewedProductIds: reviewedProductIds,
                            submitUrl: 'pesanan.php',
                            csrfToken: csrfToken,
                            onSuccess: function(res) {
                                const pid = Number(res.productId) || 0;
                                const ratingVal = Number(res.rating) || 0;
                                if (pid > 0) {
                                    payload.reviews[String(pid)] = {
                                        id_produk: pid,
                                        rating: ratingVal
                                    };
                                }

                                const uniqueIds = [];
                                (payload.items || []).forEach(function(it) {
                                    const id = Number(it && it.id_produk ? it.id_produk : 0);
                                    if (id > 0 && uniqueIds.indexOf(id) === -1) uniqueIds.push(id);
                                });
                                const totalItems = uniqueIds.length;
                                let reviewedCount = 0;
                                let ratingSum = 0;
                                let firstRating = 0;
                                uniqueIds.forEach(function(id) {
                                    const entry = payload.reviews[String(id)];
                                    if (entry) {
                                        const r = Number(entry.rating) || 0;
                                        reviewedCount++;
                                        ratingSum += r;
                                        if (firstRating === 0) firstRating = r;
                                    }
                                });

                                const remainingCount = Math.max(0, totalItems - reviewedCount);
                                if (totalItems > 0 && remainingCount === 0) {
                                    const avg = reviewedCount > 0 ? Math.round((ratingSum / reviewedCount) * 10) / 10 : 0;
                                    const avgText = Number.isInteger(avg) ? String(avg) : avg.toFixed(1);
                                    const badgeText = totalItems > 1
                                        ? ('Sudah Diulas (' + reviewedCount + '/' + totalItems + ' · ' + avgText + '/5)')
                                        : ('Sudah Diulas (' + firstRating + '/5)');
                                    const badge = document.createElement('span');
                                    badge.setAttribute('data-review-badge', '');
                                    badge.className = 'inline-flex items-center justify-center gap-1.5 bg-[#FFFBEB] border border-amber-200 text-[#92400E] text-xs font-bold px-3.5 py-2 rounded-[2px]';
                                    badge.innerHTML = '<i class="ph-fill ph-star text-[#FFC914] text-sm" aria-hidden="true"></i><span>' + badgeText + '</span>';
                                    if (reviewTrigger.parentNode) {
                                        reviewTrigger.parentNode.replaceChild(badge, reviewTrigger);
                                    }
                                    showToast(res.serverMessage || 'Terima kasih! Penilaian Anda berhasil disimpan.', 'success');
                                } else {
                                    const labelEl = reviewTrigger.querySelector('[data-review-btn-label]') || reviewTrigger.querySelector('span');
                                    if (labelEl && totalItems > 1) {
                                        labelEl.textContent = 'Beri Ulasan (' + reviewedCount + '/' + totalItems + ')';
                                    }
                                    showToast('Penilaian disimpan (' + reviewedCount + '/' + totalItems + '). Masih ada ' + remainingCount + ' produk lagi yang belum diulas.', 'success');
                                }
                            }
                        });
                    }
                    return;
                }

                // Klik area kartu pesanan (bukan tombol/tautan di dalamnya) -> Buka Detail Pesanan
                const orderCard = e.target.closest('.order-card');
                if (orderCard && !e.target.closest('a, button, form, input, select, label')) {
                    const orderId = orderCard.dataset.orderId || '';
                    if (orderId) {
                        window.location.href = 'detail_pesanan.php?id=' + encodeURIComponent(orderId);
                    }
                }
            });

            document.addEventListener('keydown', function(e) {
                if ((e.key === 'Enter' || e.key === ' ') && e.target && e.target.classList && e.target.classList.contains('order-card')) {
                    e.preventDefault();
                    const orderId = e.target.dataset.orderId || '';
                    if (orderId) {
                        window.location.href = 'detail_pesanan.php?id=' + encodeURIComponent(orderId);
                    }
                }
            });

            function createActionButton(classes, iconClass, label, attrs) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = classes;
                Object.keys(attrs || {}).forEach(function(k) {
                    btn.setAttribute(k, attrs[k]);
                });

                const icon = document.createElement('i');
                icon.className = iconClass;
                icon.setAttribute('aria-hidden', 'true');

                const text = document.createElement('span');
                text.textContent = label;

                btn.appendChild(icon);
                btn.appendChild(text);
                return btn;
            }

            function createActionLink(href, classes, iconClass, label) {
                const link = document.createElement('a');
                link.href = href;
                link.className = classes;

                const icon = document.createElement('i');
                icon.className = iconClass;
                icon.setAttribute('aria-hidden', 'true');

                const text = document.createElement('span');
                text.textContent = label;

                link.appendChild(icon);
                link.appendChild(text);
                return link;
            }

            function transitionCardToShipped(card, nomorResi) {
                const orderId = card.dataset.orderId || '';
                const orderCode = card.dataset.orderCode || '';
                card.dataset.dbStatus = 'dikirim';
                card.dataset.status = 'dikirim';
                card.dataset.resi = nomorResi || '';
                card.dataset.search = (card.dataset.search || '') + ' sedang dikirim';

                const badge = card.querySelector('.order-status-badge');
                if (badge) {
                    badge.className = 'order-status-badge inline-flex items-center gap-1.5 text-xs font-semibold text-[#C86A2B]';
                    badge.innerHTML = '<i class="ph ph-truck text-sm" aria-hidden="true"></i><span>Sedang Dikirim</span>';
                }

                const actionsWrap = card.querySelector('.order-actions-wrap');
                if (actionsWrap) {
                    actionsWrap.innerHTML = '';
                    actionsWrap.appendChild(createActionLink(
                        'lacak_pesanan.php?id=' + encodeURIComponent(orderId),
                        'inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer',
                        'ph ph-truck text-sm',
                        'Lacak Pengiriman'
                    ));
                }

                applyFilters();
                showToast('Notifikasi Demo: Pesanan ' + orderCode + ' sedang dikirim oleh penjual.', 'info');
            }

            function transitionCardToArrived(card) {
                if (card.getAttribute('data-has-return') === '1') return;
                const orderId = card.dataset.orderId || '';
                const orderCode = card.dataset.orderCode || '';
                const primaryProduct = card.dataset.primaryProduct || 'Pesanan Loot-E';
                card.dataset.arrived = '1';
                card.dataset.search = (card.dataset.search || '') + ' tiba di tujuan';

                const badge = card.querySelector('.order-status-badge');
                if (badge) {
                    badge.className = 'order-status-badge inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700';
                    badge.innerHTML = '<i class="ph ph-map-pin-line text-sm" aria-hidden="true"></i><span>Tiba di Tujuan</span>';
                }

                const arrivalNotice = card.querySelector('.order-arrival-notice');
                if (arrivalNotice) {
                    arrivalNotice.classList.remove('hidden');
                }

                const actionsWrap = card.querySelector('.order-actions-wrap');
                if (actionsWrap) {
                    actionsWrap.innerHTML = '';
                    actionsWrap.appendChild(createActionButton(
                        'inline-flex items-center justify-center gap-1.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs font-bold px-4 py-2 rounded-[2px] transition cursor-pointer',
                        'ph-bold ph-check-circle text-sm',
                        'Terima Pesanan', {
                            'data-open-receive-modal': '',
                            'data-order-id': orderId,
                            'data-order-code': orderCode,
                            'data-product-name': primaryProduct
                        }
                    ));
                    const hasReturn = card.getAttribute('data-has-return') === '1';
                    if (hasReturn) {
                        actionsWrap.appendChild(createActionButton(
                            'inline-flex items-center justify-center gap-1.5 bg-[#272727] hover:bg-black active:scale-[0.99] text-white text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer',
                            'ph ph-clock-counter-clockwise text-sm',
                            'Lihat Status Pengembalian', {
                                'data-open-return-status': '',
                                'data-order-id': orderId
                            }
                        ));
                    } else {
                        actionsWrap.appendChild(createActionLink(
                            'aju_pengembalian.php?id=' + encodeURIComponent(orderId),
                            'inline-flex items-center justify-center gap-1.5 bg-white hover:bg-red-50 active:scale-[0.99] text-red-700 border border-red-200 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer',
                            'ph ph-arrow-u-up-left text-sm',
                            'Ajukan Pengembalian'
                        ));
                    }
                    actionsWrap.appendChild(createActionLink(
                        'lacak_pesanan.php?id=' + encodeURIComponent(orderId),
                        'inline-flex items-center justify-center gap-1.5 bg-white hover:bg-gray-50 active:scale-[0.99] text-[#272727] border border-gray-300 text-xs font-semibold px-4 py-2 rounded-[2px] transition cursor-pointer',
                        'ph ph-truck text-sm',
                        'Lacak Pengiriman'
                    ));
                }

                showToast('Notifikasi Demo: Pesanan ' + orderCode + ' telah tiba di lokasi tujuan!', 'success');
            }

            function postDemoAction(actionName, orderId) {
                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', actionName);
                fd.append('order_id', String(orderId));
                return fetch('pesanan.php', {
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

            // Timer latar belakang (tidak terlihat) untuk simulasi alur demo pengiriman
            const DEMO_SHIP_DELAY_MS = 12000;
            const DEMO_ARRIVE_DELAY_MS = 15000;

            function scheduleArriveDemo(card) {
                const orderId = card.dataset.orderId;
                if (!orderId || card.dataset.arrived === '1' || card.dataset.dbStatus !== 'dikirim' || card.getAttribute('data-has-return') === '1') return;

                setTimeout(function() {
                    if (card.dataset.dbStatus !== 'dikirim' || card.dataset.arrived === '1' || card.getAttribute('data-has-return') === '1') return;
                    postDemoAction('demo_arrive_order', orderId).then(function(data) {
                        if (data && data.success) {
                            transitionCardToArrived(card);
                        }
                    });
                }, DEMO_ARRIVE_DELAY_MS);
            }

            getOrderCards().forEach(function(card) {
                const orderId = card.dataset.orderId;
                const dbStatus = card.dataset.dbStatus;
                if (!orderId) return;

                if (dbStatus === 'dibayar' && card.dataset.barterLocked !== '1') {
                    setTimeout(function() {
                        if (card.dataset.dbStatus !== 'dibayar' || card.dataset.barterLocked === '1') return;
                        postDemoAction('demo_ship_order', orderId).then(function(data) {
                            if (data && data.success && data.status === 'dikirim') {
                                transitionCardToShipped(card, data.nomor_resi || '');
                                scheduleArriveDemo(card);
                            }
                        });
                    }, DEMO_SHIP_DELAY_MS);
                } else if (dbStatus === 'dikirim' && card.dataset.arrived !== '1') {
                    scheduleArriveDemo(card);
                }
            });

            const returnStatusModal = document.getElementById('modal-status-pengembalian');
            const retStatusUiMap = {
                menunggu_tinjauan: {
                    label: 'Menunggu Tinjauan',
                    badgeClass: 'bg-[#FEF3C7] text-[#92400E]',
                    bannerClass: 'mt-4 rounded-[2px] border px-4 py-3.5 bg-[#FEF6D8] border-[#FDE68A]',
                    iconClass: 'ph ph-clock text-[#92400E] text-lg shrink-0 mt-0.5',
                    title: 'Menunggu tanggapan penjual',
                    desc: 'Penjual sedang memeriksa alasan dan bukti pengembalian yang kamu kirim.'
                },
                disetujui: {
                    label: 'Disetujui',
                    badgeClass: 'bg-emerald-50 text-[#158055]',
                    bannerClass: 'mt-4 rounded-[2px] border px-4 py-3.5 bg-emerald-50 border-emerald-200',
                    iconClass: 'ph ph-check-circle text-[#158055] text-lg shrink-0 mt-0.5',
                    title: 'Pengajuan pengembalian disetujui',
                    desc: 'Penjual telah menyetujui pengajuan retur kamu. Silakan kirim barang retur sesuai instruksi.'
                },
                ditolak: {
                    label: 'Ditolak',
                    badgeClass: 'bg-red-50 text-[#B91C1C]',
                    bannerClass: 'mt-4 rounded-[2px] border px-4 py-3.5 bg-red-50 border-red-200',
                    iconClass: 'ph ph-x-circle text-[#B91C1C] text-lg shrink-0 mt-0.5',
                    title: 'Pengajuan pengembalian ditolak',
                    desc: 'Penjual menolak permintaan pengembalian barang yang kamu ajukan.'
                },
                selesai: {
                    label: 'Selesai',
                    badgeClass: 'bg-emerald-50 text-[#158055]',
                    bannerClass: 'mt-4 rounded-[2px] border px-4 py-3.5 bg-emerald-50 border-emerald-200',
                    iconClass: 'ph ph-check-circle text-[#158055] text-lg shrink-0 mt-0.5',
                    title: 'Pengembalian selesai',
                    desc: 'Barang retur telah diterima penjual dan dana pengembalian telah diproses.'
                }
            };

            function openReturnStatusModal(orderId) {
                const ret = orderReturnsMap[orderId] || orderReturnsMap[String(orderId)];
                if (!returnStatusModal || !ret) return;

                const ui = retStatusUiMap[ret.status] || retStatusUiMap.menunggu_tinjauan;
                const badgeEl = document.getElementById('pesanan-ret-badge');
                const metaEl = document.getElementById('pesanan-ret-meta');
                const bannerEl = document.getElementById('pesanan-ret-banner');
                const iconEl = document.getElementById('pesanan-ret-icon');
                const titleEl = document.getElementById('pesanan-ret-title');
                const descEl = document.getElementById('pesanan-ret-desc');
                const rejectBox = document.getElementById('pesanan-ret-reject-box');
                const rejectText = document.getElementById('pesanan-ret-reject-text');
                const danaEl = document.getElementById('pesanan-ret-dana');
                const alasanEl = document.getElementById('pesanan-ret-alasan');
                const deskripsiEl = document.getElementById('pesanan-ret-deskripsi');
                const buktiEl = document.getElementById('pesanan-ret-bukti');
                const detailLink = document.getElementById('pesanan-ret-detail-link');

                if (badgeEl) {
                    badgeEl.textContent = ui.label;
                    badgeEl.className = 'inline-flex items-center px-2.5 py-0.5 rounded-[2px] text-[11px] font-semibold ' + ui.badgeClass;
                }
                if (metaEl) metaEl.textContent = ret.kode + ' • Diajukan ' + ret.tanggal;
                if (bannerEl) bannerEl.className = ui.bannerClass;
                if (iconEl) iconEl.className = ui.iconClass;
                if (titleEl) titleEl.textContent = ui.title;
                if (descEl) descEl.textContent = ui.desc;
                if (rejectBox && rejectText) {
                    if (ret.status === 'ditolak' && ret.alasan_tolak) {
                        rejectText.textContent = ret.alasan_tolak;
                        rejectBox.classList.remove('hidden');
                    } else {
                        rejectBox.classList.add('hidden');
                    }
                }
                if (danaEl) danaEl.textContent = ret.estimasi_dana;
                if (alasanEl) alasanEl.textContent = ret.alasan;
                if (deskripsiEl) deskripsiEl.textContent = ret.deskripsi;
                if (buktiEl) buktiEl.textContent = String(ret.jumlah_bukti) + ' file bukti terlampir';
                if (detailLink) detailLink.href = 'aju_pengembalian.php?id=' + encodeURIComponent(String(ret.order_id));

                if (!returnStatusModal.open) returnStatusModal.showModal();
            }

            document.addEventListener('click', function(e) {
                const openRetBtn = e.target.closest('[data-open-return-status]');
                if (openRetBtn) {
                    openReturnStatusModal(openRetBtn.getAttribute('data-order-id'));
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
            }

            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }
        })();
    </script>
</body>

</html>