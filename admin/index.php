<?php
// admin/index.php - Dashboard Ringkasan Admin Panel Loot-E

require_once __DIR__ . '/includes/admin_bootstrap.php';
require_once __DIR__ . '/includes/admin_layout.php';

$allowedDays = [7, 14, 30];
$periodDays  = (int)($_GET['days'] ?? 14);
if (!in_array($periodDays, $allowedDays, true)) {
    $periodDays = 14;
}

$stats = [
    'total_user'         => 0,
    'verified_seller'    => 0,
    'verifikasi_pending' => 0,
    'akun_suspend'       => 0,
    'produk_tayang'      => 0,
    'produk_total'       => 0,
    'produk_takedown'    => 0,
    'pesanan_total'      => 0,
    'pesanan_aktif'      => 0,
    'pesanan_selesai'    => 0,
    'gmv_total'          => 0,
    'pendapatan_layanan' => 0,
    'pendapatan_proteksi'=> 0,
    'escrow_siap_count'  => 0,
    'escrow_siap_dana'   => 0,
    'escrow_ditahan_dana'=> 0,
    'escrow_dicairkan'   => 0,
];

$pendingVerifList  = [];
$pendingEscrowList = [];
$recentOrders      = [];
$dailySeries       = [];
$dbError           = '';

try {
    $uRow = $db->query("
        SELECT
            SUM(CASE WHEN peran = 'user' THEN 1 ELSE 0 END) AS total_user,
            SUM(CASE WHEN peran = 'user' AND is_verified = 1 THEN 1 ELSE 0 END) AS verified_seller,
            SUM(CASE WHEN peran = 'user' AND status_verifikasi = 'menunggu' THEN 1 ELSE 0 END) AS verifikasi_pending,
            SUM(CASE WHEN peran = 'user' AND status_akun = 'nonaktif' THEN 1 ELSE 0 END) AS akun_suspend
        FROM pengguna
    ")->fetch() ?: [];

    $stats['total_user']         = (int)($uRow['total_user'] ?? 0);
    $stats['verified_seller']    = (int)($uRow['verified_seller'] ?? 0);
    $stats['verifikasi_pending'] = (int)($uRow['verifikasi_pending'] ?? 0);
    $stats['akun_suspend']       = (int)($uRow['akun_suspend'] ?? 0);

    $pRow = $db->query("
        SELECT
            COUNT(*) AS produk_total,
            SUM(CASE WHEN status_produk = 'tersedia' THEN 1 ELSE 0 END) AS produk_tayang,
            SUM(CASE WHEN dinonaktifkan_admin = 1 THEN 1 ELSE 0 END) AS produk_takedown
        FROM produk
    ")->fetch() ?: [];

    $stats['produk_total']    = (int)($pRow['produk_total'] ?? 0);
    $stats['produk_tayang']   = (int)($pRow['produk_tayang'] ?? 0);
    $stats['produk_takedown'] = (int)($pRow['produk_takedown'] ?? 0);

    $oRow = $db->query("
        SELECT
            COUNT(*) AS pesanan_total,
            SUM(CASE WHEN status_pesanan IN ('menunggu_pembayaran', 'dibayar', 'dikirim') THEN 1 ELSE 0 END) AS pesanan_aktif,
            SUM(CASE WHEN status_pesanan = 'selesai' THEN 1 ELSE 0 END) AS pesanan_selesai,
            COALESCE(SUM(CASE WHEN status_pesanan <> 'dibatalkan' THEN total_harga ELSE 0 END), 0) AS gmv_total,
            COALESCE(SUM(CASE WHEN status_pesanan <> 'dibatalkan' THEN biaya_layanan ELSE 0 END), 0) AS pendapatan_layanan,
            COALESCE(SUM(CASE WHEN status_pesanan <> 'dibatalkan' THEN biaya_proteksi ELSE 0 END), 0) AS pendapatan_proteksi,
            SUM(CASE WHEN status_pesanan = 'selesai' AND status_escrow = 'siap_dicairkan' THEN 1 ELSE 0 END) AS escrow_siap_count,
            COALESCE(SUM(CASE WHEN status_pesanan = 'selesai' AND status_escrow = 'siap_dicairkan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS escrow_siap_dana,
            COALESCE(SUM(CASE WHEN status_pesanan IN ('dibayar', 'dikirim') AND status_escrow = 'ditahan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS escrow_ditahan_dana,
            COALESCE(SUM(CASE WHEN status_escrow = 'dicairkan' THEN GREATEST(0, total_harga - biaya_layanan - biaya_proteksi) ELSE 0 END), 0) AS escrow_dicairkan
        FROM pesanan
    ")->fetch() ?: [];

    foreach (['pesanan_total', 'pesanan_aktif', 'pesanan_selesai', 'gmv_total', 'pendapatan_layanan', 'pendapatan_proteksi', 'escrow_siap_count', 'escrow_siap_dana', 'escrow_ditahan_dana', 'escrow_dicairkan'] as $k) {
        $stats[$k] = (int)($oRow[$k] ?? 0);
    }

    // Antrean verifikasi seller menunggu approval
    $pendingVerifList = $db->query("
        SELECT id, nama, email, nik, info_rekening, verifikasi_diajukan_at, created_at
        FROM pengguna
        WHERE peran = 'user' AND status_verifikasi = 'menunggu'
        ORDER BY COALESCE(verifikasi_diajukan_at, created_at) ASC
        LIMIT 5
    ")->fetchAll();

    // Antrean pencairan escrow (pesanan selesai & siap dicairkan)
    $pendingEscrowList = $db->query("
        SELECT ps.id, ps.tipe_transaksi, ps.total_harga, ps.biaya_layanan, ps.biaya_proteksi, ps.created_at,
               pb.nama AS nama_pembeli,
               pj.nama AS nama_penjual, pj.info_rekening AS rekening_penjual,
               pr.nama_produk
        FROM pesanan ps
        JOIN pengguna pb ON pb.id = ps.id_pembeli
        LEFT JOIN detail_pesanan dp ON dp.id = (
            SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
        )
        LEFT JOIN produk pr ON pr.id = dp.id_produk
        LEFT JOIN pengguna pj ON pj.id = pr.id_penjual
        WHERE ps.status_pesanan = 'selesai' AND ps.status_escrow = 'siap_dicairkan'
        ORDER BY ps.created_at ASC
        LIMIT 5
    ")->fetchAll();

    // Seri harian transaksi & pendapatan platform
    $startDate = date('Y-m-d', strtotime('-' . ($periodDays - 1) . ' days'));
    $stmtSeries = $db->prepare("
        SELECT DATE(created_at) AS tgl,
               COUNT(*) AS jumlah_pesanan,
               COALESCE(SUM(biaya_layanan + biaya_proteksi), 0) AS pendapatan,
               COALESCE(SUM(total_harga), 0) AS gmv
        FROM pesanan
        WHERE status_pesanan <> 'dibatalkan'
          AND DATE(created_at) >= ?
        GROUP BY DATE(created_at)
        ORDER BY tgl ASC
    ");
    $stmtSeries->execute([$startDate]);
    $rawSeries = [];
    foreach ($stmtSeries->fetchAll() as $sr) {
        $rawSeries[(string)$sr['tgl']] = [
            'jumlah_pesanan' => (int)$sr['jumlah_pesanan'],
            'pendapatan'     => (int)$sr['pendapatan'],
            'gmv'            => (int)$sr['gmv'],
        ];
    }

    for ($i = $periodDays - 1; $i >= 0; $i--) {
        $dKey = date('Y-m-d', strtotime("-{$i} days"));
        $dLbl = date('d/m', strtotime($dKey));
        $dailySeries[] = [
            'tgl'            => $dKey,
            'label'          => $dLbl,
            'jumlah_pesanan' => $rawSeries[$dKey]['jumlah_pesanan'] ?? 0,
            'pendapatan'     => $rawSeries[$dKey]['pendapatan'] ?? 0,
            'gmv'            => $rawSeries[$dKey]['gmv'] ?? 0,
        ];
    }

    // 5 Pesanan terbaru
    $recentOrders = $db->query("
        SELECT ps.id, ps.tipe_transaksi, ps.total_harga, ps.biaya_layanan, ps.biaya_proteksi,
               ps.status_pesanan, ps.status_escrow, ps.created_at,
               pb.nama AS nama_pembeli,
               pj.nama AS nama_penjual,
               pr.nama_produk
        FROM pesanan ps
        JOIN pengguna pb ON pb.id = ps.id_pembeli
        LEFT JOIN detail_pesanan dp ON dp.id = (
            SELECT MIN(dp2.id) FROM detail_pesanan dp2 WHERE dp2.id_pesanan = ps.id
        )
        LEFT JOIN produk pr ON pr.id = dp.id_produk
        LEFT JOIN pengguna pj ON pj.id = pr.id_penjual
        ORDER BY ps.created_at DESC, ps.id DESC
        LIMIT 6
    ")->fetchAll();
} catch (PDOException $e) {
    $dbError = 'Gagal memuat statistik dashboard dari database. Silakan muat ulang halaman.';
}

$totalPendapatanPlatform = $stats['pendapatan_layanan'] + $stats['pendapatan_proteksi'];
$periodPendapatan = array_sum(array_column($dailySeries, 'pendapatan'));
$periodPesanan    = array_sum(array_column($dailySeries, 'jumlah_pesanan'));
$maxBarValue      = max(1, ...array_map(static fn($r) => (int)$r['pendapatan'], $dailySeries));
$hasUrgentQueue   = ($stats['verifikasi_pending'] > 0 || $stats['escrow_siap_count'] > 0);

$statusPesananBadge = [
    'menunggu_pembayaran' => ['Menunggu Bayar', 'bg-amber-50 text-amber-800 border-amber-200'],
    'dibayar'             => ['Dibayar', 'bg-sky-50 text-sky-800 border-sky-200'],
    'dikirim'             => ['Dikirim', 'bg-indigo-50 text-indigo-800 border-indigo-200'],
    'selesai'             => ['Selesai', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'dibatalkan'          => ['Dibatalkan', 'bg-red-50 text-red-700 border-red-200'],
];

$statusEscrowBadge = [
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

renderAdminHeader('Dashboard', 'dashboard', 'Pantau antrean persetujuan, pencairan Escrow, dan kinerja transaksi Loot-E.');
?>

<?php if ($dbError !== ''): ?>
    <div role="alert" class="mb-6 p-4 rounded-lg bg-red-50 border border-red-200 text-red-800 text-sm font-medium">
        <?= adminEsc($dbError) ?>
    </div>
<?php endif; ?>

<!-- Strip Prioritas Antrean Tindakan -->
<?php if ($hasUrgentQueue): ?>
    <section aria-label="Antrean butuh tindakan" class="mb-6 bg-[#272727] text-white rounded-xl p-4 sm:p-5 flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-lg bg-brand-yellow text-[#272727] flex items-center justify-center shrink-0">
                <i class="ph ph-bell-ringing text-xl" aria-hidden="true"></i>
            </div>
            <div>
                <h2 class="text-sm sm:text-base font-bold text-white">Ada antrean yang menunggu tindakan admin</h2>
                <p class="text-xs sm:text-sm text-gray-300 mt-0.5">
                    <?php if ($stats['verifikasi_pending'] > 0): ?>
                        <strong class="text-brand-yellow"><?= $stats['verifikasi_pending'] ?> pengajuan verifikasi seller</strong> menunggu persetujuan.
                    <?php endif; ?>
                    <?php if ($stats['escrow_siap_count'] > 0): ?>
                        <strong class="text-brand-yellow"><?= $stats['escrow_siap_count'] ?> pesanan selesai</strong> siap dicairkan dana Escrow-nya (<?= formatRupiah($stats['escrow_siap_dana']) ?>).
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <?php if ($stats['verifikasi_pending'] > 0): ?>
                <a href="pengguna.php?tab=menunggu"
                    class="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg bg-brand-yellow text-[#272727] text-xs sm:text-sm font-bold hover:brightness-95 transition">
                    <i class="ph ph-user-check text-base" aria-hidden="true"></i>
                    <span>Tinjau Verifikasi</span>
                </a>
            <?php endif; ?>
            <?php if ($stats['escrow_siap_count'] > 0): ?>
                <a href="transaksi.php?tab=pesanan&escrow=siap_dicairkan"
                    class="inline-flex items-center gap-2 px-4 py-2.5 min-h-[44px] rounded-lg bg-white/10 hover:bg-white/20 text-white text-xs sm:text-sm font-semibold transition">
                    <i class="ph ph-wallet text-base" aria-hidden="true"></i>
                    <span>Proses Escrow</span>
                </a>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<!-- Ringkasan Metrik Utama (Hierarki Asimetris: Finansial dominan + Operasional ringkas) -->
<section aria-label="Ringkasan metrik utama" class="grid grid-cols-1 lg:grid-cols-12 gap-4 mb-6">
    <!-- Sorotan Pendapatan Platform & GMV -->
    <div class="lg:col-span-5 bg-white border border-gray-200 rounded-xl p-5 flex flex-col justify-between">
        <div>
            <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold text-gray-600">Pendapatan Platform (Biaya Layanan + Proteksi)</span>
                <a href="transaksi.php?tab=laporan" class="text-xs font-bold text-[#9A6B00] hover:text-[#272727] underline underline-offset-2">
                    Laporan
                </a>
            </div>
            <p class="text-2xl sm:text-3xl font-extrabold text-[#272727] tabular-nums mt-2">
                <?= formatRupiah($totalPendapatanPlatform) ?>
            </p>
            <div class="mt-3 pt-3 border-t border-gray-100 grid grid-cols-2 gap-3 text-xs">
                <div>
                    <span class="text-gray-600 block">Biaya Layanan</span>
                    <span class="font-bold text-[#272727] tabular-nums"><?= formatRupiah($stats['pendapatan_layanan']) ?></span>
                </div>
                <div>
                    <span class="text-gray-600 block">Biaya Proteksi</span>
                    <span class="font-bold text-[#272727] tabular-nums"><?= formatRupiah($stats['pendapatan_proteksi']) ?></span>
                </div>
            </div>
        </div>
        <div class="mt-4 pt-3 border-t border-gray-100 flex items-center justify-between text-xs">
            <span class="text-gray-600">Total Nilai Transaksi (GMV)</span>
            <span class="font-bold text-[#272727] tabular-nums"><?= formatRupiah($stats['gmv_total']) ?></span>
        </div>
    </div>

    <!-- Metrik Operasional -->
    <div class="lg:col-span-7 grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white border border-gray-200 rounded-xl p-5 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-gray-600">Dana Escrow</span>
                    <i class="ph ph-vault text-lg text-gray-500" aria-hidden="true"></i>
                </div>
                <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-2">
                    <?= formatRupiah($stats['escrow_siap_dana']) ?>
                </p>
                <p class="text-xs font-semibold mt-1 <?= $stats['escrow_siap_count'] > 0 ? 'text-amber-800' : 'text-gray-600' ?>">
                    <?= $stats['escrow_siap_count'] ?> pesanan siap dicairkan
                </p>
            </div>
            <div class="mt-4 pt-3 border-t border-gray-100 text-xs text-gray-600 space-y-1">
                <div class="flex justify-between">
                    <span>Ditahan</span>
                    <span class="font-semibold text-[#272727] tabular-nums"><?= formatRupiah($stats['escrow_ditahan_dana']) ?></span>
                </div>
                <div class="flex justify-between">
                    <span>Sudah Cair</span>
                    <span class="font-semibold text-emerald-700 tabular-nums"><?= formatRupiah($stats['escrow_dicairkan']) ?></span>
                </div>
            </div>
        </div>

        <div class="bg-white border border-gray-200 rounded-xl p-5 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-gray-600">Pengguna & Seller</span>
                    <i class="ph ph-users text-lg text-gray-500" aria-hidden="true"></i>
                </div>
                <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-2">
                    <?= number_format($stats['total_user'], 0, ',', '.') ?>
                </p>
                <p class="text-xs text-gray-600 mt-1">
                    <span class="font-semibold text-emerald-700"><?= $stats['verified_seller'] ?></span> seller terverifikasi
                </p>
            </div>
            <div class="mt-4 pt-3 border-t border-gray-100 text-xs text-gray-600 space-y-1">
                <div class="flex justify-between">
                    <span>Antrean Verif</span>
                    <span class="font-semibold tabular-nums <?= $stats['verifikasi_pending'] > 0 ? 'text-amber-800' : 'text-[#272727]' ?>"><?= $stats['verifikasi_pending'] ?></span>
                </div>
                <div class="flex justify-between">
                    <span>Disuspend</span>
                    <span class="font-semibold tabular-nums <?= $stats['akun_suspend'] > 0 ? 'text-red-700' : 'text-[#272727]' ?>"><?= $stats['akun_suspend'] ?></span>
                </div>
            </div>
        </div>

        <div class="bg-white border border-gray-200 rounded-xl p-5 flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-gray-600">Katalog & Pesanan</span>
                    <i class="ph ph-package text-lg text-gray-500" aria-hidden="true"></i>
                </div>
                <p class="text-xl font-extrabold text-[#272727] tabular-nums mt-2">
                    <?= number_format($stats['produk_tayang'], 0, ',', '.') ?>
                    <span class="text-xs font-semibold text-gray-500">/ <?= $stats['produk_total'] ?> produk</span>
                </p>
                <p class="text-xs text-gray-600 mt-1">
                    <?= $stats['produk_takedown'] ?> produk di-takedown admin
                </p>
            </div>
            <div class="mt-4 pt-3 border-t border-gray-100 text-xs text-gray-600 space-y-1">
                <div class="flex justify-between">
                    <span>Pesanan Aktif</span>
                    <span class="font-semibold text-[#272727] tabular-nums"><?= $stats['pesanan_aktif'] ?></span>
                </div>
                <div class="flex justify-between">
                    <span>Pesanan Selesai</span>
                    <span class="font-semibold text-emerald-700 tabular-nums"><?= $stats['pesanan_selesai'] ?></span>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Grafik Pendapatan Harian + Antrean Operasional -->
<div class="grid grid-cols-1 xl:grid-cols-12 gap-6 mb-6">
    <!-- Grafik Pendapatan Platform -->
    <section class="xl:col-span-7 bg-white border border-gray-200 rounded-xl p-5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
            <div>
                <h2 class="text-sm sm:text-base font-bold text-[#272727]">
                    Pendapatan Platform, <?= $periodDays ?> Hari Terakhir
                </h2>
                <p class="text-xs text-gray-600 mt-0.5 tabular-nums">
                    Total periode ini: <strong class="text-[#272727]"><?= formatRupiah($periodPendapatan) ?></strong> dari <?= $periodPesanan ?> pesanan sah
                </p>
            </div>
            <div class="inline-flex rounded-lg border border-gray-200 p-0.5 bg-gray-50 self-start">
                <?php foreach ($allowedDays as $d): ?>
                    <a href="index.php?days=<?= $d ?>"
                        class="px-3 py-1.5 text-xs font-semibold rounded-md transition <?= $periodDays === $d ? 'bg-[#272727] text-white' : 'text-gray-700 hover:text-[#272727]' ?>">
                        <?= $d ?>H
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($periodPesanan === 0): ?>
            <div class="h-52 rounded-lg border border-dashed border-gray-300 bg-gray-50 flex flex-col items-center justify-center text-center px-4">
                <i class="ph ph-chart-bar text-3xl text-gray-400 mb-2" aria-hidden="true"></i>
                <p class="text-sm font-semibold text-[#272727]">Belum ada transaksi sah pada <?= $periodDays ?> hari terakhir</p>
                <p class="text-xs text-gray-600 mt-1 max-w-md">
                    Grafik otomatis terisi segera setelah pembeli menyelesaikan checkout di etalase Loot-E.
                </p>
            </div>
        <?php else: ?>
            <div class="h-52 flex items-end gap-1.5 sm:gap-2 pt-4 pb-1 px-1 overflow-x-auto" role="img"
                aria-label="Grafik batang pendapatan platform <?= $periodDays ?> hari terakhir">
                <?php foreach ($dailySeries as $pt):
                    $pct = $pt['pendapatan'] > 0 ? max(8, (int)round(($pt['pendapatan'] / $maxBarValue) * 100)) : 2;
                    $barColor = $pt['pendapatan'] > 0 ? 'bg-[#272727] hover:bg-brand-yellow' : 'bg-gray-200';
                ?>
                    <div class="flex-1 min-w-[20px] flex flex-col items-center h-full justify-end group"
                        title="<?= adminEsc($pt['tgl']) ?>: <?= formatRupiah($pt['pendapatan']) ?> (<?= $pt['jumlah_pesanan'] ?> pesanan)">
                        <div class="w-full max-w-[32px] rounded-t transition-colors <?= $barColor ?>"
                            style="height: <?= $pct ?>%;"></div>
                        <span class="text-[10px] text-gray-600 mt-2 tabular-nums select-none">
                            <?= $periodDays === 30 && ((int)substr($pt['tgl'], -2) % 3 !== 0) ? '' : adminEsc($pt['label']) ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- Antrean Verifikasi & Escrow -->
    <section class="xl:col-span-5 space-y-6">
        <!-- Antrean Verifikasi Seller -->
        <div class="bg-white border border-gray-200 rounded-xl p-5">
            <div class="flex items-center justify-between gap-2 mb-3">
                <h2 class="text-sm font-bold text-[#272727]">Antrean Verifikasi Seller</h2>
                <a href="pengguna.php?tab=menunggu" class="text-xs font-bold text-[#9A6B00] hover:text-[#272727]">
                    Lihat semua
                </a>
            </div>
            <?php if (empty($pendingVerifList)): ?>
                <div class="py-5 text-center rounded-lg bg-gray-50 border border-dashed border-gray-200 px-3">
                    <p class="text-xs font-semibold text-gray-700">Tidak ada pengajuan verifikasi menunggu</p>
                    <p class="text-[11px] text-gray-600 mt-0.5">Pengguna yang mengirim NIK dan rekening akan muncul di sini.</p>
                </div>
            <?php else: ?>
                <ul class="divide-y divide-gray-100">
                    <?php foreach ($pendingVerifList as $pv):
                        $rek = parseRekeningPengguna($pv['info_rekening'] ?? null);
                    ?>
                        <li class="py-2.5 flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-bold text-[#272727] truncate"><?= adminEsc($pv['nama']) ?></p>
                                <p class="text-xs text-gray-600 truncate">
                                    NIK: <?= adminEsc($pv['nik'] ?: '-') ?> &middot; <?= adminEsc(($rek !== null && $rek['nama_bank'] !== '') ? $rek['nama_bank'] : 'Bank belum terbaca') ?>
                                </p>
                            </div>
                            <a href="pengguna.php?tab=menunggu&q=<?= urlencode((string)$pv['email']) ?>"
                                class="px-3 py-1.5 min-h-[36px] inline-flex items-center rounded-lg bg-brand-yellow text-[#272727] text-xs font-bold hover:brightness-95 shrink-0">
                                Tinjau
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <!-- Antrean Pencairan Escrow -->
        <div class="bg-white border border-gray-200 rounded-xl p-5">
            <div class="flex items-center justify-between gap-2 mb-3">
                <h2 class="text-sm font-bold text-[#272727]">Escrow Siap Dicairkan</h2>
                <a href="transaksi.php?tab=pesanan&escrow=siap_dicairkan" class="text-xs font-bold text-[#9A6B00] hover:text-[#272727]">
                    Lihat semua
                </a>
            </div>
            <?php if (empty($pendingEscrowList)): ?>
                <div class="py-5 text-center rounded-lg bg-gray-50 border border-dashed border-gray-200 px-3">
                    <p class="text-xs font-semibold text-gray-700">Semua dana Escrow pesanan selesai sudah diproses</p>
                    <p class="text-[11px] text-gray-600 mt-0.5">Pesanan yang dikonfirmasi selesai oleh pembeli akan masuk antrean ini.</p>
                </div>
            <?php else: ?>
                <ul class="divide-y divide-gray-100">
                    <?php foreach ($pendingEscrowList as $pe):
                        $nominalCair = hitungNominalEscrowPenjual($pe);
                    ?>
                        <li class="py-2.5 flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-bold text-[#272727] truncate">
                                    <?= adminEsc($pe['nama_penjual'] ?: 'Penjual') ?>
                                    <span class="text-xs font-normal text-gray-600">(<?= adminEsc(formatKodePesananAdmin((int)$pe['id'], $pe['created_at'])) ?>)</span>
                                </p>
                                <p class="text-xs font-semibold text-emerald-700 tabular-nums">
                                    Cairkan <?= formatRupiah($nominalCair) ?>
                                </p>
                            </div>
                            <a href="transaksi.php?tab=pesanan&escrow=siap_dicairkan&q=<?= (int)$pe['id'] ?>"
                                class="px-3 py-1.5 min-h-[36px] inline-flex items-center rounded-lg bg-[#272727] text-white text-xs font-semibold hover:bg-black shrink-0">
                                Proses
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- Pesanan Terbaru -->
<section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
    <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between gap-3">
        <div>
            <h2 class="text-sm sm:text-base font-bold text-[#272727]">Transaksi Terbaru</h2>
            <p class="text-xs text-gray-600 mt-0.5">6 pesanan terakhir yang masuk ke sistem rekber Loot-E.</p>
        </div>
        <a href="transaksi.php" class="text-xs font-bold text-[#9A6B00] hover:text-[#272727]">
            Kelola Transaksi
        </a>
    </div>

    <?php if (empty($recentOrders)): ?>
        <div class="p-8 text-center">
            <p class="text-sm font-semibold text-[#272727]">Belum ada pesanan masuk</p>
            <p class="text-xs text-gray-600 mt-1">Pesanan dari jalur Beli Langsung, Negosiasi, dan Barter akan tampil di tabel ini.</p>
        </div>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-sm">
                <thead>
                    <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                        <th class="px-5 py-3">Invoice</th>
                        <th class="px-4 py-3">Produk & Pihak</th>
                        <th class="px-4 py-3">Jalur</th>
                        <th class="px-4 py-3 text-right">Total</th>
                        <th class="px-4 py-3">Status Pesanan</th>
                        <th class="px-5 py-3">Escrow</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($recentOrders as $ord):
                        $stOrder  = $statusPesananBadge[(string)$ord['status_pesanan']] ?? [$ord['status_pesanan'], 'bg-gray-100 text-gray-700 border-gray-200'];
                        $stEscrow = $statusEscrowBadge[(string)$ord['status_escrow']] ?? [$ord['status_escrow'], 'bg-gray-100 text-gray-700'];
                    ?>
                        <tr class="hover:bg-gray-50/70">
                            <td class="px-5 py-3.5 whitespace-nowrap">
                                <a href="transaksi.php?tab=pesanan&q=<?= (int)$ord['id'] ?>" class="font-bold text-[#272727] hover:underline tabular-nums">
                                    <?= adminEsc(formatKodePesananAdmin((int)$ord['id'], $ord['created_at'])) ?>
                                </a>
                                <span class="block text-[11px] text-gray-600"><?= adminEsc(formatTanggalAdmin($ord['created_at'])) ?></span>
                            </td>
                            <td class="px-4 py-3.5 max-w-[260px]">
                                <p class="font-semibold text-[#272727] truncate"><?= adminEsc($ord['nama_produk'] ?: 'Item Pesanan') ?></p>
                                <p class="text-xs text-gray-600 truncate">
                                    Pembeli: <?= adminEsc($ord['nama_pembeli']) ?> &middot; Penjual: <?= adminEsc($ord['nama_penjual'] ?: '-') ?>
                                </p>
                            </td>
                            <td class="px-4 py-3.5 whitespace-nowrap text-xs font-semibold text-gray-700">
                                <?= adminEsc($tipeLabelMap[(string)$ord['tipe_transaksi']] ?? $ord['tipe_transaksi']) ?>
                            </td>
                            <td class="px-4 py-3.5 whitespace-nowrap text-right font-bold text-[#272727] tabular-nums">
                                <?= formatRupiah((int)$ord['total_harga']) ?>
                            </td>
                            <td class="px-4 py-3.5 whitespace-nowrap">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-md border text-xs font-semibold <?= $stOrder[1] ?>">
                                    <?= adminEsc($stOrder[0]) ?>
                                </span>
                            </td>
                            <td class="px-5 py-3.5 whitespace-nowrap">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-md text-xs font-semibold <?= $stEscrow[1] ?>">
                                    <?= adminEsc($stEscrow[0]) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php renderAdminFooter(); ?>
