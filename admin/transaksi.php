<?php
// admin/transaksi.php - Monitoring Transaksi, Pencairan Dana Escrow, Nego/Barter & Laporan Pendapatan

require_once __DIR__ . '/includes/admin_bootstrap.php';
require_once __DIR__ . '/includes/admin_layout.php';

$validTabs = ['pesanan', 'tawaran', 'laporan'];
$activeTab = (string)($_GET['tab'] ?? 'pesanan');
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'pesanan';
}

$statusFilter = (string)($_GET['status'] ?? 'semua');
$escrowFilter = (string)($_GET['escrow'] ?? 'semua');
$tipeFilter   = (string)($_GET['tipe'] ?? 'semua');
$searchQ      = trim((string)($_GET['q'] ?? ''));

$dateFrom = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime('-29 days'))));
$dateTo   = trim((string)($_GET['to'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = date('Y-m-d', strtotime('-29 days'));
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = date('Y-m-d');
}

// Handle CSV Export Laporan Pendapatan
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $allTime = !empty($_GET['all']);
    $sqlExp = "
        SELECT ps.id, ps.created_at, ps.tipe_transaksi, ps.status_pesanan, ps.status_escrow,
               ps.biaya_pengiriman, ps.biaya_layanan, ps.biaya_proteksi, ps.total_harga,
               ps.metode_bayar, ps.escrow_dicairkan_at,
               pb.nama AS nama_pembeli,
               pj.nama AS nama_penjual
        FROM pesanan ps
        JOIN pengguna pb ON pb.id = ps.id_pembeli
        LEFT JOIN detail_pesanan dp ON dp.id = (
            SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
        )
        LEFT JOIN produk pr ON pr.id = dp.id_produk
        LEFT JOIN pengguna pj ON pj.id = pr.id_penjual
        WHERE ps.status_pesanan <> 'dibatalkan'
    ";
    $expParams = [];
    if (!$allTime) {
        $sqlExp .= " AND DATE(ps.created_at) BETWEEN ? AND ?";
        $expParams[] = $dateFrom;
        $expParams[] = $dateTo;
    }
    $sqlExp .= " ORDER BY ps.created_at DESC, ps.id DESC";

    $stmtExp = $db->prepare($sqlExp);
    $stmtExp->execute($expParams);
    $rowsExp = $stmtExp->fetchAll();

    $filename = 'laporan-pendapatan-loote-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";

    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Kode Invoice',
        'Tanggal',
        'Jalur Transaksi',
        'Pembeli',
        'Penjual',
        'Metode Bayar',
        'Status Pesanan',
        'Status Escrow',
        'Biaya Pengiriman',
        'Biaya Layanan',
        'Biaya Proteksi',
        'Pendapatan Platform',
        'Total Harga (GMV)',
        'Dana Escrow Penjual',
        'Dicairkan Pada',
    ]);
    foreach ($rowsExp as $r) {
        $pendPlatform = (int)$r['biaya_layanan'] + (int)$r['biaya_proteksi'];
        $danaPenjual  = hitungNominalEscrowPenjual($r);
        fputcsv($out, [
            formatKodePesananAdmin((int)$r['id'], $r['created_at']),
            (string)$r['created_at'],
            (string)$r['tipe_transaksi'],
            (string)$r['nama_pembeli'],
            (string)($r['nama_penjual'] ?: '-'),
            (string)$r['metode_bayar'],
            (string)$r['status_pesanan'],
            (string)$r['status_escrow'],
            (int)$r['biaya_pengiriman'],
            (int)$r['biaya_layanan'],
            (int)$r['biaya_proteksi'],
            $pendPlatform,
            (int)$r['total_harga'],
            $danaPenjual,
            (string)($r['escrow_dicairkan_at'] ?? ''),
        ]);
    }
    fclose($out);
    exit;
}

// Handle POST: Konfirmasi Pencairan Dana Escrow
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf    = (string)($_POST['csrf_token'] ?? '');
    $action  = (string)($_POST['action'] ?? '');
    $orderId = (int)($_POST['order_id'] ?? 0);

    $qs = [];
    $qs[] = 'tab=pesanan';
    if (!empty($_POST['return_status'])) $qs[] = 'status=' . urlencode((string)$_POST['return_status']);
    if (!empty($_POST['return_escrow'])) $qs[] = 'escrow=' . urlencode((string)$_POST['return_escrow']);
    if (!empty($_POST['return_tipe'])) $qs[] = 'tipe=' . urlencode((string)$_POST['return_tipe']);
    if (!empty($_POST['return_q'])) $qs[] = 'q=' . urlencode((string)$_POST['return_q']);
    $redirectUrl = 'transaksi.php?' . implode('&', $qs);

    if (!verifyAdminCsrf($csrf)) {
        setAdminFlash('error', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'cairkan_escrow' && $orderId > 0) {
        $catatan = trim((string)($_POST['escrow_catatan'] ?? ''));
        if (mb_strlen($catatan) > 255) {
            setAdminFlash('error', 'Catatan pencairan maksimal 255 karakter.');
            header('Location: ' . $redirectUrl);
            exit;
        }

        try {
            $db->beginTransaction();

            $stmtLock = $db->prepare("
                SELECT id, status_pesanan, status_escrow, total_harga, biaya_layanan, biaya_proteksi, created_at
                FROM pesanan
                WHERE id = ?
                FOR UPDATE
            ");
            $stmtLock->execute([$orderId]);
            $ord = $stmtLock->fetch();

            if (!$ord) {
                $db->rollBack();
                setAdminFlash('error', 'Pesanan tidak ditemukan.');
            } elseif ($ord['status_pesanan'] !== 'selesai') {
                $db->rollBack();
                setAdminFlash('error', 'Dana Escrow hanya dapat dicairkan untuk pesanan yang sudah berstatus selesai.');
            } elseif ($ord['status_escrow'] === 'dicairkan') {
                $db->rollBack();
                setAdminFlash('error', 'Dana Escrow untuk pesanan ini sudah dicairkan sebelumnya.');
            } elseif ($ord['status_escrow'] === 'dikembalikan') {
                $db->rollBack();
                setAdminFlash('error', 'Dana pesanan ini sudah berstatus dikembalikan ke pembeli.');
            } else {
                // Pastikan tidak ada pengembalian aktif/selesai pada pesanan ini
                $stmtRet = $db->prepare("SELECT status FROM pengembalian WHERE id_pesanan = ? LIMIT 1");
                $stmtRet->execute([$orderId]);
                $retStatus = (string)($stmtRet->fetchColumn() ?: '');

                if (in_array($retStatus, ['menunggu_tinjauan', 'disetujui', 'selesai'], true)) {
                    $db->rollBack();
                    setAdminFlash('error', 'Pencairan ditunda karena pesanan memiliki pengajuan return berstatus "' . $retStatus . '".');
                } else {
                    $stmtUpd = $db->prepare("
                        UPDATE pesanan
                        SET status_escrow = 'dicairkan',
                            escrow_dicairkan_at = NOW(),
                            escrow_dicairkan_oleh = ?,
                            escrow_catatan = ?
                        WHERE id = ?
                    ");
                    $stmtUpd->execute([$adminId, $catatan !== '' ? $catatan : null, $orderId]);
                    $db->commit();

                    $kode = formatKodePesananAdmin($orderId, $ord['created_at']);
                    $dana = formatRupiah(hitungNominalEscrowPenjual($ord));
                    setAdminFlash('success', "Pencairan Escrow {$kode} sebesar {$dana} berhasil dikonfirmasi.");
                }
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            setAdminFlash('error', 'Gagal memproses pencairan Escrow. Silakan coba lagi.');
        }
    }

    header('Location: ' . $redirectUrl);
    exit;
}

// Data Tab 1: Pesanan & Escrow
$orders     = [];
$itemsByOrd = [];
$escrowSummary = [
    'siap_count'   => 0,
    'siap_dana'    => 0,
    'ditahan_dana' => 0,
    'cair_dana'    => 0,
];

// Data Tab 2: Nego & Barter
$negoList   = [];
$barterList = [];

// Data Tab 3: Laporan Pendapatan
$allTimeReport = !empty($_GET['all']);
$reportSummary = [
    'jumlah_pesanan' => 0,
    'gmv'            => 0,
    'layanan'        => 0,
    'proteksi'       => 0,
    'escrow_cair'    => 0,
];
$reportByType  = [];
$reportDaily   = [];

try {
    // Sinkronkan pesanan selesai yang masih ditahan -> siap_dicairkan (jaga konsistensi data lama)
    $db->exec("
        UPDATE pesanan ps
        LEFT JOIN pengembalian pg ON pg.id_pesanan = ps.id
        SET ps.status_escrow = 'siap_dicairkan'
        WHERE ps.status_pesanan = 'selesai'
          AND ps.status_escrow = 'ditahan'
          AND (pg.id IS NULL OR pg.status = 'ditolak')
    ");

    if ($activeTab === 'pesanan') {
        $eSum = $db->query("
            SELECT
                SUM(CASE WHEN status_pesanan = 'selesai' AND status_escrow = 'siap_dicairkan' THEN 1 ELSE 0 END) AS siap_count,
                COALESCE(SUM(CASE WHEN status_pesanan = 'selesai' AND status_escrow = 'siap_dicairkan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS siap_dana,
                COALESCE(SUM(CASE WHEN status_pesanan IN ('dibayar', 'dikirim') AND status_escrow = 'ditahan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS ditahan_dana,
                COALESCE(SUM(CASE WHEN status_escrow = 'dicairkan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS cair_dana
            FROM pesanan
        ")->fetch() ?: [];
        foreach ($escrowSummary as $k => $_) {
            $escrowSummary[$k] = (int)($eSum[$k] ?? 0);
        }

        $where  = [];
        $params = [];

        if (in_array($statusFilter, ['menunggu_pembayaran', 'dibayar', 'dikirim', 'selesai', 'dibatalkan'], true)) {
            $where[]  = "ps.status_pesanan = ?";
            $params[] = $statusFilter;
        }
        if (in_array($escrowFilter, ['ditahan', 'siap_dicairkan', 'dicairkan', 'dikembalikan'], true)) {
            $where[]  = "ps.status_escrow = ?";
            $params[] = $escrowFilter;
        }
        if (in_array($tipeFilter, ['beli_langsung', 'hasil_nego', 'hasil_barter'], true)) {
            $where[]  = "ps.tipe_transaksi = ?";
            $params[] = $tipeFilter;
        }
        if ($searchQ !== '') {
            $cleanId = preg_replace('/\D+/', '', $searchQ);
            $likeVal = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchQ) . '%';
            if ($cleanId !== '' && ctype_digit($searchQ)) {
                $where[]  = "(ps.id = ? OR pb.nama LIKE ? ESCAPE '!' OR COALESCE(pj.nama, '') LIKE ? ESCAPE '!' OR COALESCE(ps.nomor_resi, '') LIKE ? ESCAPE '!')";
                $params[] = (int)$cleanId;
                $params[] = $likeVal;
                $params[] = $likeVal;
                $params[] = $likeVal;
            } else {
                $where[]  = "(pb.nama LIKE ? ESCAPE '!' OR COALESCE(pj.nama, '') LIKE ? ESCAPE '!' OR COALESCE(pr.nama_produk, '') LIKE ? ESCAPE '!' OR COALESCE(ps.nomor_resi, '') LIKE ? ESCAPE '!')";
                $params[] = $likeVal;
                $params[] = $likeVal;
                $params[] = $likeVal;
                $params[] = $likeVal;
            }
        }

        $sqlWhere = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
        $stmtOrd = $db->prepare("
            SELECT ps.*,
                   pb.nama AS nama_pembeli, pb.email AS email_pembeli,
                   pj.id AS id_penjual, pj.nama AS nama_penjual, pj.email AS email_penjual, pj.info_rekening AS rekening_penjual,
                   pr.nama_produk AS produk_utama,
                   adm.nama AS nama_admin_escrow,
                   pg.status AS status_return, pg.alasan AS alasan_return
            FROM pesanan ps
            JOIN pengguna pb ON pb.id = ps.id_pembeli
            LEFT JOIN detail_pesanan dp ON dp.id = (
                SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
            )
            LEFT JOIN produk pr ON pr.id = dp.id_produk
            LEFT JOIN pengguna pj ON pj.id = pr.id_penjual
            LEFT JOIN pengguna adm ON adm.id = ps.escrow_dicairkan_oleh
            LEFT JOIN pengembalian pg ON pg.id_pesanan = ps.id
            {$sqlWhere}
            ORDER BY
                CASE WHEN ps.status_pesanan = 'selesai' AND ps.status_escrow = 'siap_dicairkan' THEN 0 ELSE 1 END ASC,
                ps.created_at DESC, ps.id DESC
            LIMIT 100
        ");
        $stmtOrd->execute($params);
        $orders = $stmtOrd->fetchAll();

        if (!empty($orders)) {
            $ordIds = array_map(static fn($r) => (int)$r['id'], $orders);
            $placeholders = implode(',', array_fill(0, count($ordIds), '?'));
            $stmtItems = $db->prepare("
                SELECT dp.id_pesanan, dp.kuantitas, dp.harga_satuan, pr.nama_produk
                FROM detail_pesanan dp
                JOIN produk pr ON pr.id = dp.id_produk
                WHERE dp.id_pesanan IN ({$placeholders})
                ORDER BY dp.id ASC
            ");
            $stmtItems->execute($ordIds);
            foreach ($stmtItems->fetchAll() as $it) {
                $itemsByOrd[(int)$it['id_pesanan']][] = $it;
            }
        }
    } elseif ($activeTab === 'tawaran') {
        $negoList = $db->query("
            SELECT n.id, n.kuantitas, n.harga_deal, n.status, n.batas_waktu, n.updated_at,
                   pr.nama_produk, pr.harga AS harga_awal,
                   pb.nama AS nama_pembeli, pj.nama AS nama_penjual,
                   (SELECT rn.harga FROM riwayat_negosiasi rn WHERE rn.id_negosiasi = n.id ORDER BY rn.waktu DESC, rn.id DESC LIMIT 1) AS tawaran_terakhir
            FROM negosiasi n
            JOIN produk pr ON pr.id = n.id_produk
            JOIN pengguna pb ON pb.id = n.id_pembeli
            JOIN pengguna pj ON pj.id = pr.id_penjual
            ORDER BY n.updated_at DESC, n.id DESC
            LIMIT 30
        ")->fetchAll();

        $barterList = $db->query("
            SELECT b.id, b.tambah_dana_deal, b.penanggung_dana_deal, b.status, b.batas_waktu, b.updated_at,
                   p_inc.nama_produk AS produk_diincar,
                   p_taw.nama_produk AS produk_ditawarkan,
                   pb.nama AS nama_pembeli, pj.nama AS nama_penjual
            FROM barter b
            JOIN produk p_inc ON p_inc.id = b.id_produk_diincar
            JOIN produk p_taw ON p_taw.id = b.id_produk_ditawarkan
            JOIN pengguna pb ON pb.id = b.id_pembeli
            JOIN pengguna pj ON pj.id = p_inc.id_penjual
            ORDER BY b.updated_at DESC, b.id DESC
            LIMIT 30
        ")->fetchAll();
    } elseif ($activeTab === 'laporan') {
        $whereRep  = ["status_pesanan <> 'dibatalkan'"];
        $paramsRep = [];
        if (!$allTimeReport) {
            $whereRep[]  = "DATE(created_at) BETWEEN ? AND ?";
            $paramsRep[] = $dateFrom;
            $paramsRep[] = $dateTo;
        }
        $sqlRepWhere = 'WHERE ' . implode(' AND ', $whereRep);

        $stmtRepSum = $db->prepare("
            SELECT
                COUNT(*) AS jumlah_pesanan,
                COALESCE(SUM(total_harga), 0) AS gmv,
                COALESCE(SUM(biaya_layanan), 0) AS layanan,
                COALESCE(SUM(biaya_proteksi), 0) AS proteksi,
                COALESCE(SUM(CASE WHEN status_escrow = 'dicairkan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS escrow_cair
            FROM pesanan
            {$sqlRepWhere}
        ");
        $stmtRepSum->execute($paramsRep);
        $rSum = $stmtRepSum->fetch() ?: [];
        foreach ($reportSummary as $k => $_) {
            $reportSummary[$k] = (int)($rSum[$k] ?? 0);
        }

        $stmtRepType = $db->prepare("
            SELECT tipe_transaksi,
                   COUNT(*) AS jumlah,
                   COALESCE(SUM(total_harga), 0) AS gmv,
                   COALESCE(SUM(biaya_layanan), 0) AS layanan,
                   COALESCE(SUM(biaya_proteksi), 0) AS proteksi
            FROM pesanan
            {$sqlRepWhere}
            GROUP BY tipe_transaksi
            ORDER BY jumlah DESC
        ");
        $stmtRepType->execute($paramsRep);
        $reportByType = $stmtRepType->fetchAll();

        $stmtRepDay = $db->prepare("
            SELECT DATE(created_at) AS tgl,
                   COUNT(*) AS jumlah,
                   COALESCE(SUM(total_harga), 0) AS gmv,
                   COALESCE(SUM(biaya_layanan), 0) AS layanan,
                   COALESCE(SUM(biaya_proteksi), 0) AS proteksi
            FROM pesanan
            {$sqlRepWhere}
            GROUP BY DATE(created_at)
            ORDER BY tgl DESC
            LIMIT 60
        ");
        $stmtRepDay->execute($paramsRep);
        $reportDaily = $stmtRepDay->fetchAll();
    }
} catch (PDOException $e) {
    // fallback kosong
}

$statusPesananMeta = [
    'menunggu_pembayaran' => ['Menunggu Bayar', 'bg-amber-50 text-amber-800 border-amber-200'],
    'dibayar'             => ['Dibayar', 'bg-sky-50 text-sky-800 border-sky-200'],
    'dikirim'             => ['Dikirim', 'bg-indigo-50 text-indigo-800 border-indigo-200'],
    'selesai'             => ['Selesai', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'dibatalkan'          => ['Dibatalkan', 'bg-red-50 text-red-700 border-red-200'],
];

$statusEscrowMeta = [
    'ditahan'        => ['Ditahan', 'bg-gray-100 text-gray-700'],
    'siap_dicairkan' => ['Siap Dicairkan', 'bg-amber-100 text-amber-900'],
    'dicairkan'      => ['Dicairkan', 'bg-emerald-100 text-emerald-800'],
    'dikembalikan'   => ['Dikembalikan', 'bg-red-100 text-red-700'],
];

$tipeLabelMap = [
    'beli_langsung' => 'Beli Langsung',
    'hasil_nego'    => 'Negosiasi',
    'hasil_barter'  => 'Barter',
];

$offerStatusBadge = [
    'pending'       => 'bg-amber-100 text-amber-900',
    'counter_offer' => 'bg-sky-100 text-sky-900',
    'diterima'      => 'bg-emerald-100 text-emerald-800',
    'ditolak'       => 'bg-red-100 text-red-700',
    'expired'       => 'bg-gray-100 text-gray-700',
    'gagal'         => 'bg-gray-100 text-gray-700',
];

renderAdminHeader('Transaksi, Escrow & Laporan', 'transaksi', 'Pantau pesanan lintas jalur transaksi, konfirmasi pencairan dana Escrow, dan unduh laporan pendapatan.');
?>

<!-- Sub-Navigasi 3 Tab Utama -->
<div class="mb-6 border-b border-gray-200 flex flex-wrap gap-1" role="tablist" aria-label="Menu modul transaksi">
    <?php
    $mainTabs = [
        'pesanan' => ['label' => 'Pesanan & Escrow', 'icon' => 'ph-wallet'],
        'tawaran' => ['label' => 'Monitoring Nego & Barter', 'icon' => 'ph-arrows-left-right'],
        'laporan' => ['label' => 'Laporan Pendapatan', 'icon' => 'ph-chart-line-up'],
    ];
    foreach ($mainTabs as $tk => $tm):
        $isAct = ($activeTab === $tk);
    ?>
        <a href="transaksi.php?tab=<?= $tk ?>" role="tab" aria-selected="<?= $isAct ? 'true' : 'false' ?>"
            class="inline-flex items-center gap-2 px-4 py-3 text-sm font-bold border-b-2 transition <?= $isAct ? 'border-[#272727] text-[#272727]' : 'border-transparent text-gray-600 hover:text-[#272727]' ?>">
            <i class="ph <?= $tm['icon'] ?> text-base" aria-hidden="true"></i>
            <span><?= adminEsc($tm['label']) ?></span>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($activeTab === 'pesanan'): ?>
    <!-- Ringkasan Dana Escrow -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-6">
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Siap Dicairkan ke Penjual</p>
            <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-1"><?= formatRupiah($escrowSummary['siap_dana']) ?></p>
            <p class="text-xs font-semibold mt-0.5 <?= $escrowSummary['siap_count'] > 0 ? 'text-amber-800' : 'text-gray-600' ?>">
                <?= $escrowSummary['siap_count'] ?> pesanan menunggu pencairan
            </p>
        </div>
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Masih Ditahan (Pesanan Berjalan)</p>
            <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-1"><?= formatRupiah($escrowSummary['ditahan_dana']) ?></p>
            <p class="text-xs text-gray-600 mt-0.5">Menunggu konfirmasi penerimaan pembeli</p>
        </div>
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Total Sudah Dicairkan</p>
            <p class="text-xl font-extrabold text-emerald-700 tabular-nums mt-1"><?= formatRupiah($escrowSummary['cair_dana']) ?></p>
            <p class="text-xs text-gray-600 mt-0.5">Dikonfirmasi transfer ke rekening penjual</p>
        </div>
    </div>

    <!-- Filter Pesanan -->
    <form method="GET" action="transaksi.php" class="bg-white border border-gray-200 rounded-xl p-4 mb-6 grid grid-cols-1 sm:grid-cols-12 gap-2.5">
        <input type="hidden" name="tab" value="pesanan" />
        <div class="sm:col-span-4 relative">
            <i class="ph ph-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none" aria-hidden="true"></i>
            <label for="search-ord" class="sr-only">Cari ID pesanan, pembeli, penjual, atau resi</label>
            <input type="search" id="search-ord" name="q" value="<?= adminEsc($searchQ) ?>"
                placeholder="Cari ID pesanan, pembeli, penjual, produk, resi..."
                class="w-full min-h-[44px] pl-10 pr-3 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
        </div>
        <div class="sm:col-span-2">
            <label for="filter-status" class="sr-only">Status Pesanan</label>
            <select id="filter-status" name="status" class="w-full min-h-[44px] px-3 py-2 rounded-lg border border-gray-300 text-sm bg-white">
                <option value="semua">Semua Pesanan</option>
                <option value="menunggu_pembayaran" <?= $statusFilter === 'menunggu_pembayaran' ? 'selected' : '' ?>>Menunggu Bayar</option>
                <option value="dibayar" <?= $statusFilter === 'dibayar' ? 'selected' : '' ?>>Dibayar</option>
                <option value="dikirim" <?= $statusFilter === 'dikirim' ? 'selected' : '' ?>>Dikirim</option>
                <option value="selesai" <?= $statusFilter === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                <option value="dibatalkan" <?= $statusFilter === 'dibatalkan' ? 'selected' : '' ?>>Dibatalkan</option>
            </select>
        </div>
        <div class="sm:col-span-2">
            <label for="filter-escrow" class="sr-only">Status Escrow</label>
            <select id="filter-escrow" name="escrow" class="w-full min-h-[44px] px-3 py-2 rounded-lg border border-gray-300 text-sm bg-white">
                <option value="semua">Semua Escrow</option>
                <option value="siap_dicairkan" <?= $escrowFilter === 'siap_dicairkan' ? 'selected' : '' ?>>Siap Dicairkan</option>
                <option value="ditahan" <?= $escrowFilter === 'ditahan' ? 'selected' : '' ?>>Ditahan</option>
                <option value="dicairkan" <?= $escrowFilter === 'dicairkan' ? 'selected' : '' ?>>Dicairkan</option>
                <option value="dikembalikan" <?= $escrowFilter === 'dikembalikan' ? 'selected' : '' ?>>Dikembalikan</option>
            </select>
        </div>
        <div class="sm:col-span-2">
            <label for="filter-tipe" class="sr-only">Jalur Transaksi</label>
            <select id="filter-tipe" name="tipe" class="w-full min-h-[44px] px-3 py-2 rounded-lg border border-gray-300 text-sm bg-white">
                <option value="semua">Semua Jalur</option>
                <option value="beli_langsung" <?= $tipeFilter === 'beli_langsung' ? 'selected' : '' ?>>Beli Langsung</option>
                <option value="hasil_nego" <?= $tipeFilter === 'hasil_nego' ? 'selected' : '' ?>>Negosiasi</option>
                <option value="hasil_barter" <?= $tipeFilter === 'hasil_barter' ? 'selected' : '' ?>>Barter</option>
            </select>
        </div>
        <div class="sm:col-span-2 flex gap-2">
            <button type="submit" class="flex-1 min-h-[44px] px-4 py-2 rounded-lg bg-[#272727] text-white text-sm font-semibold hover:bg-black">
                Filter
            </button>
            <?php if ($statusFilter !== 'semua' || $escrowFilter !== 'semua' || $tipeFilter !== 'semua' || $searchQ !== ''): ?>
                <a href="transaksi.php?tab=pesanan" class="min-h-[44px] px-3 inline-flex items-center justify-center rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                    Reset
                </a>
            <?php endif; ?>
        </div>
    </form>

    <!-- Tabel Pesanan -->
    <section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
        <?php if (empty($orders)): ?>
            <div class="p-10 text-center">
                <i class="ph ph-receipt text-3xl text-gray-400 mb-2" aria-hidden="true"></i>
                <p class="text-sm font-bold text-[#272727]">Belum ada pesanan yang sesuai filter</p>
                <p class="text-xs text-gray-600 mt-1">Ubah kriteria filter atau tunggu transaksi baru dari etalase.</p>
            </div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                            <th class="px-5 py-3">Invoice & Tanggal</th>
                            <th class="px-4 py-3">Pembeli & Penjual</th>
                            <th class="px-4 py-3 text-right">Total / Escrow Penjual</th>
                            <th class="px-4 py-3">Status Pesanan</th>
                            <th class="px-4 py-3">Status Escrow</th>
                            <th class="px-5 py-3 text-right">Tindakan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php foreach ($orders as $ord):
                            $oid          = (int)$ord['id'];
                            $kodeInv      = formatKodePesananAdmin($oid, $ord['created_at']);
                            $stOrder      = $statusPesananMeta[(string)$ord['status_pesanan']] ?? [$ord['status_pesanan'], 'bg-gray-100 text-gray-700 border-gray-200'];
                            $stEscrow     = $statusEscrowMeta[(string)$ord['status_escrow']] ?? [$ord['status_escrow'], 'bg-gray-100 text-gray-700'];
                            $danaPenjual  = hitungNominalEscrowPenjual($ord);
                            $rekPenjual   = parseRekeningPengguna($ord['rekening_penjual'] ?? null);
                            $rekText      = $rekPenjual !== null
                                ? trim($rekPenjual['nama_bank'] . ' ' . $rekPenjual['nomor_rekening'] . ($rekPenjual['nama_pemilik'] !== '' ? ' a.n. ' . $rekPenjual['nama_pemilik'] : ''))
                                : 'Rekening penjual belum tercatat';
                            $retStatus    = (string)($ord['status_return'] ?? '');
                            $canDisburse  = ($ord['status_pesanan'] === 'selesai'
                                && $ord['status_escrow'] === 'siap_dicairkan'
                                && !in_array($retStatus, ['menunggu_tinjauan', 'disetujui', 'selesai'], true));

                            $detailPayload = json_encode([
                                'kode'            => $kodeInv,
                                'tanggal'         => formatTanggalAdmin($ord['created_at']),
                                'tipe'            => $tipeLabelMap[(string)$ord['tipe_transaksi']] ?? $ord['tipe_transaksi'],
                                'pembeli'         => (string)$ord['nama_pembeli'] . ' (' . (string)$ord['email_pembeli'] . ')',
                                'penjual'         => (string)($ord['nama_penjual'] ?: '-') . (!empty($ord['email_penjual']) ? ' (' . $ord['email_penjual'] . ')' : ''),
                                'rekening'        => $rekText,
                                'kurir'           => (string)($ord['kurir'] ?: '-'),
                                'resi'            => (string)($ord['nomor_resi'] ?: '-'),
                                'metode'          => strtoupper((string)$ord['metode_bayar']) . (!empty($ord['provider_bayar']) ? ' - ' . $ord['provider_bayar'] : ''),
                                'alamat'          => formatAlamatRingkas($ord['alamat_kirim'] ?? null) ?: (string)$ord['alamat_kirim'],
                                'ongkir'          => formatRupiah((int)$ord['biaya_pengiriman']),
                                'layanan'         => formatRupiah((int)$ord['biaya_layanan']),
                                'proteksi'        => formatRupiah((int)$ord['biaya_proteksi']),
                                'total'           => formatRupiah((int)$ord['total_harga']),
                                'dana_penjual'    => formatRupiah($danaPenjual),
                                'status_pesanan'  => $stOrder[0],
                                'status_escrow'   => $stEscrow[0],
                                'escrow_at'       => formatTanggalAdmin($ord['escrow_dicairkan_at'] ?? null),
                                'escrow_admin'    => (string)($ord['nama_admin_escrow'] ?: '-'),
                                'escrow_catatan'  => (string)($ord['escrow_catatan'] ?: '-'),
                                'status_return'   => $retStatus !== '' ? ($retStatus . (!empty($ord['alasan_return']) ? ' (' . $ord['alasan_return'] . ')' : '')) : '-',
                                'items'           => array_map(static fn($i) => [
                                    'nama'  => (string)$i['nama_produk'],
                                    'qty'   => (int)$i['kuantitas'],
                                    'harga' => formatRupiah((int)$i['harga_satuan']),
                                ], $itemsByOrd[$oid] ?? []),
                            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                        ?>
                            <tr class="hover:bg-gray-50/70 align-top">
                                <td class="px-5 py-3.5 whitespace-nowrap">
                                    <p class="font-bold text-[#272727] tabular-nums"><?= adminEsc($kodeInv) ?></p>
                                    <p class="text-[11px] text-gray-600"><?= adminEsc(formatTanggalAdmin($ord['created_at'])) ?></p>
                                    <span class="inline-block mt-1 px-2 py-0.5 rounded bg-gray-100 text-gray-700 text-[11px] font-semibold">
                                        <?= adminEsc($tipeLabelMap[(string)$ord['tipe_transaksi']] ?? $ord['tipe_transaksi']) ?>
                                    </span>
                                </td>
                                <td class="px-4 py-3.5 max-w-[260px]">
                                    <p class="font-semibold text-[#272727] truncate"><?= adminEsc($ord['produk_utama'] ?: 'Item Pesanan') ?></p>
                                    <p class="text-xs text-gray-600 truncate">Pembeli: <?= adminEsc($ord['nama_pembeli']) ?></p>
                                    <p class="text-xs text-gray-600 truncate">Penjual: <?= adminEsc($ord['nama_penjual'] ?: '-') ?></p>
                                    <?php if ($retStatus !== ''): ?>
                                        <span class="inline-block mt-1 px-2 py-0.5 rounded bg-amber-50 border border-amber-200 text-amber-900 text-[10px] font-bold">
                                            Return: <?= adminEsc($retStatus) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap text-right tabular-nums">
                                    <p class="font-bold text-[#272727]"><?= formatRupiah((int)$ord['total_harga']) ?></p>
                                    <p class="text-xs text-emerald-700 font-semibold">Penjual: <?= formatRupiah($danaPenjual) ?></p>
                                    <p class="text-[11px] text-gray-500">Fee: <?= formatRupiah((int)$ord['biaya_layanan'] + (int)$ord['biaya_proteksi']) ?></p>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md border text-xs font-semibold <?= $stOrder[1] ?>">
                                        <?= adminEsc($stOrder[0]) ?>
                                    </span>
                                    <?php if (!empty($ord['nomor_resi'])): ?>
                                        <span class="block text-[11px] text-gray-600 mt-1 tabular-nums">Resi: <?= adminEsc($ord['nomor_resi']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md text-xs font-semibold <?= $stEscrow[1] ?>">
                                        <?= adminEsc($stEscrow[0]) ?>
                                    </span>
                                    <?php if (!empty($ord['escrow_dicairkan_at'])): ?>
                                        <span class="block text-[11px] text-gray-600 mt-1"><?= adminEsc(formatTanggalAdmin($ord['escrow_dicairkan_at'], false)) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button"
                                            onclick='openOrderDetailModal(<?= $detailPayload ?>)'
                                            class="px-2.5 py-1.5 min-h-[34px] rounded-lg border border-gray-300 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                                            Detail
                                        </button>
                                        <?php if ($canDisburse): ?>
                                            <button type="button"
                                                onclick="openEscrowModal(<?= $oid ?>, '<?= adminEsc($kodeInv) ?>', '<?= adminEsc($ord['nama_penjual'] ?: 'Penjual') ?>', '<?= adminEsc(formatRupiah($danaPenjual)) ?>', '<?= adminEsc($rekText) ?>')"
                                                class="px-2.5 py-1.5 min-h-[34px] rounded-lg bg-brand-yellow text-[#272727] text-xs font-bold hover:brightness-95">
                                                Cairkan Escrow
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

<?php elseif ($activeTab === 'tawaran'): ?>
    <!-- Monitoring Negosiasi & Barter (Read-only) -->
    <div class="space-y-6">
        <section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-sm sm:text-base font-bold text-[#272727]">Sesi Negosiasi Terbaru (<?= count($negoList) ?>)</h2>
                <p class="text-xs text-gray-600 mt-0.5">Pemantauan read-only seluruh sesi tawar harga antara pembeli dan penjual.</p>
            </div>
            <?php if (empty($negoList)): ?>
                <div class="p-8 text-center text-xs text-gray-600">Belum ada sesi negosiasi yang tercatat.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-sm">
                        <thead>
                            <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                                <th class="px-5 py-3">Produk & Pihak</th>
                                <th class="px-4 py-3 text-right">Harga Listing</th>
                                <th class="px-4 py-3 text-right">Tawaran / Deal</th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-5 py-3 text-right">Inspeksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php foreach ($negoList as $ng):
                                $stCls = $offerStatusBadge[(string)$ng['status']] ?? 'bg-gray-100 text-gray-700';
                                $nominal = (int)($ng['harga_deal'] ?: $ng['tawaran_terakhir'] ?: 0);
                            ?>
                                <tr class="hover:bg-gray-50/70">
                                    <td class="px-5 py-3">
                                        <p class="font-bold text-[#272727]"><?= adminEsc($ng['nama_produk']) ?> (x<?= (int)$ng['kuantitas'] ?>)</p>
                                        <p class="text-xs text-gray-600">Pembeli: <?= adminEsc($ng['nama_pembeli']) ?> &middot; Penjual: <?= adminEsc($ng['nama_penjual']) ?></p>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums text-xs text-gray-600"><?= formatRupiah((int)$ng['harga_awal']) ?></td>
                                    <td class="px-4 py-3 text-right tabular-nums font-bold text-[#272727]"><?= $nominal > 0 ? formatRupiah($nominal) : '-' ?></td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="px-2.5 py-0.5 rounded-md text-xs font-semibold <?= $stCls ?>"><?= adminEsc($ng['status']) ?></span>
                                    </td>
                                    <td class="px-5 py-3 text-right whitespace-nowrap">
                                        <a href="../status_negosiasi.php?id=<?= (int)$ng['id'] ?>" target="_blank" rel="noopener"
                                            class="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                                            Lihat Sesi
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-sm sm:text-base font-bold text-[#272727]">Sesi Barter Terbaru (<?= count($barterList) ?>)</h2>
                <p class="text-xs text-gray-600 mt-0.5">Pemantauan read-only seluruh sesi tukar tambah barang antar pengguna.</p>
            </div>
            <?php if (empty($barterList)): ?>
                <div class="p-8 text-center text-xs text-gray-600">Belum ada sesi barter yang tercatat.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-sm">
                        <thead>
                            <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                                <th class="px-5 py-3">Barang Diincar & Ditawarkan</th>
                                <th class="px-4 py-3">Pihak</th>
                                <th class="px-4 py-3 text-right">Tambah Dana Deal</th>
                                <th class="px-4 py-3">Status</th>
                                <th class="px-5 py-3 text-right">Inspeksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php foreach ($barterList as $bt):
                                $stCls = $offerStatusBadge[(string)$bt['status']] ?? 'bg-gray-100 text-gray-700';
                            ?>
                                <tr class="hover:bg-gray-50/70">
                                    <td class="px-5 py-3">
                                        <p class="font-bold text-[#272727]">Diincar: <?= adminEsc($bt['produk_diincar']) ?></p>
                                        <p class="text-xs text-gray-600">Ditawarkan: <?= adminEsc($bt['produk_ditawarkan']) ?></p>
                                    </td>
                                    <td class="px-4 py-3 text-xs text-gray-700">
                                        <span class="block">Pengaju: <?= adminEsc($bt['nama_pembeli']) ?></span>
                                        <span class="block text-gray-600">Pemilik: <?= adminEsc($bt['nama_penjual']) ?></span>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums text-xs">
                                        <span class="font-bold text-[#272727]"><?= formatRupiah((int)$bt['tambah_dana_deal']) ?></span>
                                        <span class="block text-gray-500"><?= adminEsc($bt['penanggung_dana_deal']) ?></span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap">
                                        <span class="px-2.5 py-0.5 rounded-md text-xs font-semibold <?= $stCls ?>"><?= adminEsc($bt['status']) ?></span>
                                    </td>
                                    <td class="px-5 py-3 text-right whitespace-nowrap">
                                        <a href="../status_barter.php?id=<?= (int)$bt['id'] ?>" target="_blank" rel="noopener"
                                            class="px-3 py-1.5 rounded-lg border border-gray-300 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                                            Lihat Sesi
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>

<?php else: ?>
    <!-- Laporan Pendapatan Platform -->
    <div class="bg-white border border-gray-200 rounded-xl p-4 mb-6 flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <form method="GET" action="transaksi.php" class="flex flex-wrap items-end gap-3">
            <input type="hidden" name="tab" value="laporan" />
            <div>
                <label for="rep-from" class="block text-xs font-bold text-[#272727] mb-1">Dari Tanggal</label>
                <input type="date" id="rep-from" name="from" value="<?= adminEsc($dateFrom) ?>"
                    class="min-h-[42px] px-3 py-2 rounded-lg border border-gray-300 text-sm" />
            </div>
            <div>
                <label for="rep-to" class="block text-xs font-bold text-[#272727] mb-1">Sampai Tanggal</label>
                <input type="date" id="rep-to" name="to" value="<?= adminEsc($dateTo) ?>"
                    class="min-h-[42px] px-3 py-2 rounded-lg border border-gray-300 text-sm" />
            </div>
            <button type="submit" class="min-h-[42px] px-4 py-2 rounded-lg bg-[#272727] text-white text-sm font-semibold hover:bg-black">
                Tampilkan
            </button>
            <a href="transaksi.php?tab=laporan&all=1"
                class="min-h-[42px] px-4 py-2 inline-flex items-center rounded-lg border text-sm font-semibold <?= $allTimeReport ? 'bg-gray-100 border-[#272727] text-[#272727]' : 'border-gray-300 text-gray-700 hover:bg-gray-50' ?>">
                Semua Waktu
            </a>
        </form>

        <a href="transaksi.php?export=csv<?= $allTimeReport ? '&all=1' : ('&from=' . urlencode($dateFrom) . '&to=' . urlencode($dateTo)) ?>"
            class="min-h-[42px] px-4 py-2 inline-flex items-center justify-center gap-2 rounded-lg bg-brand-yellow text-[#272727] text-sm font-bold hover:brightness-95 self-start lg:self-end">
            <i class="ph ph-download-simple text-base" aria-hidden="true"></i>
            <span>Unduh Laporan CSV</span>
        </a>
    </div>

    <?php $repPlatformTotal = $reportSummary['layanan'] + $reportSummary['proteksi']; ?>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Total Pendapatan Platform</p>
            <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-1"><?= formatRupiah($repPlatformTotal) ?></p>
            <p class="text-xs text-gray-600 mt-0.5"><?= $reportSummary['jumlah_pesanan'] ?> pesanan non-batal</p>
        </div>
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Biaya Layanan Rekber</p>
            <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-1"><?= formatRupiah($reportSummary['layanan']) ?></p>
            <p class="text-xs text-gray-600 mt-0.5">Kontribusi fee layanan platform</p>
        </div>
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Biaya Asuransi & Proteksi</p>
            <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-1"><?= formatRupiah($reportSummary['proteksi']) ?></p>
            <p class="text-xs text-gray-600 mt-0.5">Kontribusi proteksi pengiriman</p>
        </div>
        <div class="bg-white border border-gray-200 rounded-xl p-4">
            <p class="text-xs font-semibold text-gray-600">Total GMV Periode</p>
            <p class="text-xl font-extrabold text-emerald-700 tabular-nums mt-1"><?= formatRupiah($reportSummary['gmv']) ?></p>
            <p class="text-xs text-gray-600 mt-0.5">Escrow cair: <?= formatRupiah($reportSummary['escrow_cair']) ?></p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <section class="lg:col-span-5 bg-white border border-gray-200 rounded-xl overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-sm font-bold text-[#272727]">Rincian per Jalur Transaksi</h2>
            </div>
            <?php if (empty($reportByType)): ?>
                <div class="p-6 text-center text-xs text-gray-600">Belum ada transaksi sah pada periode ini.</div>
            <?php else: ?>
                <table class="w-full text-left border-collapse text-xs sm:text-sm">
                    <thead>
                        <tr class="bg-gray-50 border-b border-gray-200 text-xs text-gray-600">
                            <th class="px-4 py-2.5">Jalur</th>
                            <th class="px-3 py-2.5 text-center">Order</th>
                            <th class="px-4 py-2.5 text-right">Pendapatan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php foreach ($reportByType as $rt): ?>
                            <tr>
                                <td class="px-4 py-3 font-semibold text-[#272727]">
                                    <?= adminEsc($tipeLabelMap[(string)$rt['tipe_transaksi']] ?? $rt['tipe_transaksi']) ?>
                                </td>
                                <td class="px-3 py-3 text-center tabular-nums"><?= (int)$rt['jumlah'] ?></td>
                                <td class="px-4 py-3 text-right font-bold tabular-nums"><?= formatRupiah((int)$rt['layanan'] + (int)$rt['proteksi']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>

        <section class="lg:col-span-7 bg-white border border-gray-200 rounded-xl overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-sm font-bold text-[#272727]">Rekap Harian</h2>
            </div>
            <?php if (empty($reportDaily)): ?>
                <div class="p-6 text-center text-xs text-gray-600">Tidak ada rekap harian pada rentang tanggal yang dipilih.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs sm:text-sm">
                        <thead>
                            <tr class="bg-gray-50 border-b border-gray-200 text-xs text-gray-600">
                                <th class="px-4 py-2.5">Tanggal</th>
                                <th class="px-3 py-2.5 text-center">Pesanan</th>
                                <th class="px-4 py-2.5 text-right">GMV</th>
                                <th class="px-4 py-2.5 text-right">Pendapatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php foreach ($reportDaily as $rd): ?>
                                <tr>
                                    <td class="px-4 py-3 font-medium tabular-nums"><?= adminEsc(formatTanggalAdmin($rd['tgl'], false)) ?></td>
                                    <td class="px-3 py-3 text-center tabular-nums"><?= (int)$rd['jumlah'] ?></td>
                                    <td class="px-4 py-3 text-right tabular-nums"><?= formatRupiah((int)$rd['gmv']) ?></td>
                                    <td class="px-4 py-3 text-right font-bold tabular-nums"><?= formatRupiah((int)$rd['layanan'] + (int)$rd['proteksi']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>

<!-- Modal Detail Pesanan -->
<div id="modal-order-detail" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-order-detail-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-xl w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-order-detail-title" class="text-base font-bold text-[#272727]">Detail Transaksi</h2>
            <button type="button" onclick="closeAdminModal('modal-order-detail')" aria-label="Tutup modal"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <div id="modal-order-detail-body" class="p-5 max-h-[72vh] overflow-y-auto space-y-4 text-xs"></div>
        <div class="px-5 py-3.5 bg-gray-50 border-t border-gray-200 flex justify-end">
            <button type="button" onclick="closeAdminModal('modal-order-detail')"
                class="px-4 py-2 rounded-lg bg-[#272727] text-white text-xs font-semibold hover:bg-black">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- Modal Konfirmasi Pencairan Escrow -->
<div id="modal-escrow" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-escrow-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-md w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-escrow-title" class="text-base font-bold text-[#272727]">Konfirmasi Pencairan Escrow</h2>
            <button type="button" onclick="closeAdminModal('modal-escrow')" aria-label="Tutup modal"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form method="POST" action="transaksi.php" class="p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
            <input type="hidden" name="action" value="cairkan_escrow" />
            <input type="hidden" name="order_id" id="escrow-order-id" value="0" />
            <input type="hidden" name="return_status" value="<?= adminEsc($statusFilter) ?>" />
            <input type="hidden" name="return_escrow" value="<?= adminEsc($escrowFilter) ?>" />
            <input type="hidden" name="return_tipe" value="<?= adminEsc($tipeFilter) ?>" />
            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />

            <div class="rounded-lg bg-gray-50 border border-gray-200 p-3.5 text-xs space-y-1.5">
                <p class="flex justify-between"><span class="text-gray-600">Invoice</span><strong id="escrow-kode" class="text-[#272727]">-</strong></p>
                <p class="flex justify-between"><span class="text-gray-600">Penjual</span><strong id="escrow-penjual" class="text-[#272727]">-</strong></p>
                <p class="flex justify-between"><span class="text-gray-600">Nominal Cair</span><strong id="escrow-nominal" class="text-emerald-700 text-sm">-</strong></p>
                <p class="pt-1.5 border-t border-gray-200 text-gray-700">
                    <span class="block text-[11px] text-gray-500">Rekening Tujuan:</span>
                    <strong id="escrow-rekening" class="text-[#272727]">-</strong>
                </p>
            </div>

            <div>
                <label for="escrow_catatan" class="block text-xs font-bold text-[#272727] mb-1.5">Catatan / Nomor Referensi Transfer (Opsional)</label>
                <input type="text" id="escrow_catatan" name="escrow_catatan" maxlength="255"
                    placeholder="Contoh: TRF-BCA-20261214-001"
                    class="w-full min-h-[42px] px-3.5 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
            </div>

            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeAdminModal('modal-escrow')"
                    class="px-4 py-2 min-h-[40px] rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    Batal
                </button>
                <button type="submit"
                    class="px-4 py-2 min-h-[40px] rounded-lg bg-brand-yellow text-[#272727] text-xs font-bold hover:brightness-95">
                    Konfirmasi Sudah Dicairkan
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function escTxt(s) {
        return String(s ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }

    function openOrderDetailModal(d) {
        const body = document.getElementById('modal-order-detail-body');
        const itemsHtml = (d.items || []).map((it) => `
            <li class="flex justify-between gap-2 py-1.5">
                <span class="text-[#272727] font-medium">${escTxt(it.nama)} &times; ${escTxt(it.qty)}</span>
                <span class="font-semibold tabular-nums">${escTxt(it.harga)}</span>
            </li>
        `).join('');

        const metaRows = [
            ['Invoice', d.kode + ' (' + d.tanggal + ')'],
            ['Jalur & Metode', d.tipe + ' / ' + d.metode],
            ['Pembeli', d.pembeli],
            ['Penjual', d.penjual],
            ['Rekening Seller', d.rekening],
            ['Kurir & Resi', d.kurir + ' / ' + d.resi],
            ['Alamat Kirim', d.alamat],
            ['Status Pesanan', d.status_pesanan],
            ['Status Return', d.status_return],
            ['Status Escrow', d.status_escrow + (d.escrow_at && d.escrow_at !== '-' ? ' pada ' + d.escrow_at + ' oleh ' + d.escrow_admin : '')],
            ['Catatan Escrow', d.escrow_catatan],
        ];

        body.innerHTML = `
            <div class="rounded-lg bg-gray-50 border border-gray-200 p-3.5">
                <p class="font-bold text-[#272727] mb-1.5">Item Pesanan</p>
                <ul class="divide-y divide-gray-200">${itemsHtml || '<li class="text-gray-500">Tidak ada rincian item.</li>'}</ul>
                <div class="mt-3 pt-2.5 border-t border-gray-200 space-y-1 tabular-nums">
                    <p class="flex justify-between"><span class="text-gray-600">Ongkos Kirim</span><span>${escTxt(d.ongkir)}</span></p>
                    <p class="flex justify-between"><span class="text-gray-600">Biaya Layanan</span><span>${escTxt(d.layanan)}</span></p>
                    <p class="flex justify-between"><span class="text-gray-600">Biaya Proteksi</span><span>${escTxt(d.proteksi)}</span></p>
                    <p class="flex justify-between font-bold text-[#272727] pt-1 border-t border-gray-200"><span>Total Bayar Pembeli</span><span>${escTxt(d.total)}</span></p>
                    <p class="flex justify-between font-bold text-emerald-700"><span>Dana Bersih ke Penjual</span><span>${escTxt(d.dana_penjual)}</span></p>
                </div>
            </div>
            <dl class="divide-y divide-gray-100">
                ${metaRows.map(([k, v]) => `
                    <div class="py-2 grid grid-cols-3 gap-3">
                        <dt class="font-semibold text-gray-600">${escTxt(k)}</dt>
                        <dd class="col-span-2 text-[#272727] break-words">${escTxt(v)}</dd>
                    </div>
                `).join('')}
            </dl>
        `;
        openAdminModal('modal-order-detail');
    }

    function openEscrowModal(orderId, kode, penjual, nominal, rekening) {
        document.getElementById('escrow-order-id').value = orderId;
        document.getElementById('escrow-kode').textContent = kode;
        document.getElementById('escrow-penjual').textContent = penjual;
        document.getElementById('escrow-nominal').textContent = nominal;
        document.getElementById('escrow-rekening').textContent = rekening;
        document.getElementById('escrow_catatan').value = '';
        openAdminModal('modal-escrow');
    }
</script>

<?php renderAdminFooter(); ?>
