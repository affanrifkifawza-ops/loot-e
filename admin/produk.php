<?php
// admin/produk.php - Moderasi Produk & Takedown Admin (dengan auto-fail BR-03)

require_once __DIR__ . '/includes/admin_bootstrap.php';
require_once __DIR__ . '/includes/admin_layout.php';

$validTabs   = ['semua', 'tersedia', 'takedown', 'nonaktif', 'habis', 'draft'];
$activeTab   = (string)($_GET['tab'] ?? 'semua');
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'semua';
}
$katFilter = (int)($_GET['kategori'] ?? 0);
$searchQ   = trim((string)($_GET['q'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf       = (string)($_POST['csrf_token'] ?? '');
    $action     = (string)($_POST['action'] ?? '');
    $produkId   = (int)($_POST['produk_id'] ?? 0);
    $returnTab  = in_array((string)($_POST['return_tab'] ?? ''), $validTabs, true) ? (string)$_POST['return_tab'] : 'semua';
    $returnKat  = (int)($_POST['return_kat'] ?? 0);
    $returnQ    = trim((string)($_POST['return_q'] ?? ''));

    $qsParts = ['tab=' . urlencode($returnTab)];
    if ($returnKat > 0) $qsParts[] = 'kategori=' . $returnKat;
    if ($returnQ !== '') $qsParts[] = 'q=' . urlencode($returnQ);
    $redirectUrl = 'produk.php?' . implode('&', $qsParts);

    if (!verifyAdminCsrf($csrf)) {
        setAdminFlash('error', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($produkId <= 0) {
        setAdminFlash('error', 'Produk target tidak valid.');
        header('Location: ' . $redirectUrl);
        exit;
    }

    try {
        $db->beginTransaction();

        $stmtProd = $db->prepare("
            SELECT id, nama_produk, stok, status_produk, dinonaktifkan_admin
            FROM produk
            WHERE id = ?
            FOR UPDATE
        ");
        $stmtProd->execute([$produkId]);
        $prod = $stmtProd->fetch();

        if (!$prod) {
            $db->rollBack();
            setAdminFlash('error', 'Produk tidak ditemukan.');
        } elseif ($action === 'takedown') {
            $alasan = trim((string)($_POST['alasan_moderasi'] ?? ''));
            if (mb_strlen($alasan) < 5 || mb_strlen($alasan) > 255) {
                $db->rollBack();
                setAdminFlash('error', 'Alasan moderasi wajib diisi (5 sampai 255 karakter).');
            } else {
                $stmtUpd = $db->prepare("
                    UPDATE produk
                    SET status_produk = 'nonaktif',
                        dinonaktifkan_admin = 1,
                        alasan_moderasi = ?
                    WHERE id = ?
                ");
                $stmtUpd->execute([$alasan, $produkId]);

                // BR-03: tutup seluruh sesi negosiasi dan barter aktif pada produk ini
                $closedOffers = tutupPenawaranAktifProduk($db, $produkId);
                $db->commit();

                $extra = $closedOffers > 0 ? " ({$closedOffers} penawaran nego/barter aktif otomatis ditutup)" : '';
                setAdminFlash('success', 'Produk "' . $prod['nama_produk'] . '" berhasil di-takedown dan dikunci dari etalase' . $extra . '.');
            }
        } elseif ($action === 'restore') {
            $nextStatus = ((int)$prod['stok'] > 0) ? 'tersedia' : 'habis';
            $stmtUpd = $db->prepare("
                UPDATE produk
                SET status_produk = ?,
                    dinonaktifkan_admin = 0,
                    alasan_moderasi = NULL
                WHERE id = ?
            ");
            $stmtUpd->execute([$nextStatus, $produkId]);
            $db->commit();
            setAdminFlash('success', 'Produk "' . $prod['nama_produk'] . '" berhasil dipulihkan (status: ' . $nextStatus . ').');
        } else {
            $db->rollBack();
            setAdminFlash('error', 'Aksi moderasi tidak dikenali.');
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setAdminFlash('error', 'Gagal memproses moderasi produk. Silakan coba lagi.');
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$tabCounts = [
    'semua'    => 0,
    'tersedia' => 0,
    'takedown' => 0,
    'nonaktif' => 0,
    'habis'    => 0,
    'draft'    => 0,
];
$categories = [];
$products   = [];

try {
    $categories = $db->query("SELECT id, nama_kategori FROM kategori ORDER BY nama_kategori ASC")->fetchAll();

    $cRow = $db->query("
        SELECT
            COUNT(*) AS semua,
            SUM(CASE WHEN status_produk = 'tersedia' THEN 1 ELSE 0 END) AS tersedia,
            SUM(CASE WHEN dinonaktifkan_admin = 1 THEN 1 ELSE 0 END) AS takedown,
            SUM(CASE WHEN status_produk = 'nonaktif' AND dinonaktifkan_admin = 0 THEN 1 ELSE 0 END) AS nonaktif,
            SUM(CASE WHEN status_produk = 'habis' THEN 1 ELSE 0 END) AS habis,
            SUM(CASE WHEN status_produk = 'draft' THEN 1 ELSE 0 END) AS draft
        FROM produk
    ")->fetch() ?: [];

    foreach ($tabCounts as $k => $_) {
        $tabCounts[$k] = (int)($cRow[$k] ?? 0);
    }

    $where  = [];
    $params = [];

    if ($activeTab === 'tersedia') {
        $where[] = "pr.status_produk = 'tersedia'";
    } elseif ($activeTab === 'takedown') {
        $where[] = "pr.dinonaktifkan_admin = 1";
    } elseif ($activeTab === 'nonaktif') {
        $where[] = "pr.status_produk = 'nonaktif' AND pr.dinonaktifkan_admin = 0";
    } elseif ($activeTab === 'habis') {
        $where[] = "pr.status_produk = 'habis'";
    } elseif ($activeTab === 'draft') {
        $where[] = "pr.status_produk = 'draft'";
    }

    if ($katFilter > 0) {
        $where[]  = "pr.id_kategori = ?";
        $params[] = $katFilter;
    }

    if ($searchQ !== '') {
        $where[]  = "(pr.nama_produk LIKE ? ESCAPE '!' OR u.nama LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!')";
        $likeVal  = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchQ) . '%';
        $params[] = $likeVal;
        $params[] = $likeVal;
        $params[] = $likeVal;
    }

    $sqlWhere = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmtList = $db->prepare("
        SELECT pr.*, k.nama_kategori, u.nama AS nama_penjual, u.email AS email_penjual, u.status_akun AS status_penjual,
               (SELECT COUNT(*) FROM negosiasi n WHERE n.id_produk = pr.id AND n.status IN ('pending', 'counter_offer')) AS nego_aktif
        FROM produk pr
        JOIN kategori k ON k.id = pr.id_kategori
        JOIN pengguna u ON u.id = pr.id_penjual
        {$sqlWhere}
        ORDER BY pr.dinonaktifkan_admin DESC, pr.created_at DESC, pr.id DESC
    ");
    $stmtList->execute($params);
    $products = $stmtList->fetchAll();
} catch (PDOException $e) {
    $products = [];
}

$tabsMeta = [
    'semua'    => 'Semua',
    'tersedia' => 'Sedang Tayang',
    'takedown' => 'Takedown Admin',
    'nonaktif' => 'Nonaktif Seller',
    'habis'    => 'Terjual Habis',
    'draft'    => 'Draft',
];

renderAdminHeader('Moderasi Produk', 'produk', 'Pantau seluruh listing lintas toko dan lakukan takedown produk bermasalah beserta penutupan tawaran aktif (BR-03).');
?>

<!-- Filter Bar -->
<div class="bg-white border border-gray-200 rounded-xl p-4 mb-6 space-y-4">
    <div class="flex flex-wrap items-center gap-2" role="tablist" aria-label="Filter status produk">
        <?php foreach ($tabsMeta as $tabKey => $tabLabel):
            $isActive = ($activeTab === $tabKey);
            $href = 'produk.php?tab=' . $tabKey
                . ($katFilter > 0 ? '&kategori=' . $katFilter : '')
                . ($searchQ !== '' ? '&q=' . urlencode($searchQ) : '');
        ?>
            <a href="<?= adminEsc($href) ?>" role="tab" aria-selected="<?= $isActive ? 'true' : 'false' ?>"
                class="inline-flex items-center gap-2 px-3.5 py-2 min-h-[40px] rounded-lg text-xs sm:text-sm font-semibold border transition <?= $isActive ? 'bg-[#272727] text-white border-[#272727]' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50' ?>">
                <span><?= adminEsc($tabLabel) ?></span>
                <span class="px-1.5 py-0.5 rounded text-[11px] font-bold tabular-nums <?= $isActive ? 'bg-brand-yellow text-[#272727]' : ($tabKey === 'takedown' && $tabCounts[$tabKey] > 0 ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-700') ?>">
                    <?= (int)$tabCounts[$tabKey] ?>
                </span>
            </a>
        <?php endforeach; ?>
    </div>

    <form method="GET" action="produk.php" class="grid grid-cols-1 sm:grid-cols-12 gap-2.5">
        <input type="hidden" name="tab" value="<?= adminEsc($activeTab) ?>" />
        <div class="sm:col-span-6 relative">
            <i class="ph ph-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none" aria-hidden="true"></i>
            <label for="search-prod" class="sr-only">Cari nama produk atau penjual</label>
            <input type="search" id="search-prod" name="q" value="<?= adminEsc($searchQ) ?>"
                placeholder="Cari nama produk atau nama penjual..."
                class="w-full min-h-[44px] pl-10 pr-4 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
        </div>
        <div class="sm:col-span-3">
            <label for="filter-kat" class="sr-only">Filter kategori</label>
            <select id="filter-kat" name="kategori"
                class="w-full min-h-[44px] px-3 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] bg-white focus:border-[#272727] focus:outline-none">
                <option value="0">Semua Kategori</option>
                <?php foreach ($categories as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $katFilter === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= adminEsc($c['nama_kategori']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="sm:col-span-3 flex gap-2">
            <button type="submit"
                class="flex-1 min-h-[44px] px-4 py-2 rounded-lg bg-[#272727] text-white text-sm font-semibold hover:bg-black transition">
                Terapkan
            </button>
            <?php if ($searchQ !== '' || $katFilter > 0): ?>
                <a href="produk.php?tab=<?= adminEsc($activeTab) ?>"
                    class="min-h-[44px] px-3.5 py-2 inline-flex items-center justify-center rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                    Reset
                </a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Tabel Produk -->
<section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
    <?php if (empty($products)): ?>
        <div class="p-10 text-center">
            <i class="ph ph-package text-3xl text-gray-400 mb-2" aria-hidden="true"></i>
            <p class="text-sm font-bold text-[#272727]">Tidak ada produk pada filter ini</p>
            <p class="text-xs text-gray-600 mt-1">Ubah filter status, kategori, atau kata kunci pencarian untuk melihat katalog lainnya.</p>
        </div>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-sm">
                <thead>
                    <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                        <th class="px-5 py-3">Produk</th>
                        <th class="px-4 py-3">Penjual</th>
                        <th class="px-4 py-3 text-right">Harga & Stok</th>
                        <th class="px-4 py-3">Opsi</th>
                        <th class="px-4 py-3">Status</th>
                        <th class="px-5 py-3 text-right">Tindakan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($products as $p):
                        $pid        = (int)$p['id'];
                        $isTakedown = ((int)$p['dinonaktifkan_admin'] === 1);
                        $fotoPath   = (string)($p['foto'] ?? '');
                        $hasFoto    = $fotoPath !== '' && is_file(__DIR__ . '/../' . $fotoPath);
                        $statusKey  = (string)$p['status_produk'];
                    ?>
                        <tr class="hover:bg-gray-50/70 align-top">
                            <td class="px-5 py-3.5 min-w-[260px] max-w-[340px]">
                                <div class="flex items-start gap-3">
                                    <?php if ($hasFoto): ?>
                                        <img src="../<?= adminEsc($fotoPath) ?>" alt="<?= adminEsc($p['nama_produk']) ?>"
                                            width="48" height="48"
                                            class="w-12 h-12 rounded-lg object-cover border border-gray-200 shrink-0 bg-gray-100" />
                                    <?php else: ?>
                                        <div class="w-12 h-12 rounded-lg border border-gray-200 bg-gray-100 flex items-center justify-center text-gray-500 shrink-0">
                                            <i class="ph <?= adminEsc(kategoriIcon((string)$p['nama_kategori'])) ?> text-xl" aria-hidden="true"></i>
                                        </div>
                                    <?php endif; ?>
                                    <div class="min-w-0">
                                        <p class="font-bold text-[#272727] leading-snug line-clamp-2"><?= adminEsc($p['nama_produk']) ?></p>
                                        <p class="text-xs text-gray-600 mt-0.5">
                                            <?= adminEsc($p['nama_kategori']) ?> &middot; <?= adminEsc($p['kondisi']) ?>
                                        </p>
                                    </div>
                                </div>
                            </td>

                            <td class="px-4 py-3.5 whitespace-nowrap">
                                <a href="pengguna.php?q=<?= urlencode((string)$p['email_penjual']) ?>"
                                    class="font-semibold text-[#272727] hover:underline">
                                    <?= adminEsc($p['nama_penjual']) ?>
                                </a>
                                <span class="block text-xs text-gray-600"><?= adminEsc($p['email_penjual']) ?></span>
                                <?php if (($p['status_penjual'] ?? 'aktif') === 'nonaktif'): ?>
                                    <span class="inline-block mt-1 px-1.5 py-0.5 rounded bg-red-100 text-red-700 text-[10px] font-bold">Penjual Disuspend</span>
                                <?php endif; ?>
                            </td>

                            <td class="px-4 py-3.5 whitespace-nowrap text-right tabular-nums">
                                <span class="block font-bold text-[#272727]"><?= formatRupiah((int)$p['harga']) ?></span>
                                <span class="text-xs text-gray-600">Stok: <?= (int)$p['stok'] ?></span>
                            </td>

                            <td class="px-4 py-3.5 whitespace-nowrap text-xs">
                                <div class="flex flex-wrap gap-1">
                                    <?php if ((int)$p['bisa_nego'] === 1): ?>
                                        <span class="px-2 py-0.5 rounded bg-gray-100 text-gray-800 font-semibold">Nego</span>
                                    <?php endif; ?>
                                    <?php if ((int)$p['bisa_barter'] === 1): ?>
                                        <span class="px-2 py-0.5 rounded bg-gray-100 text-gray-800 font-semibold">Barter</span>
                                    <?php endif; ?>
                                    <?php if ((int)$p['bisa_nego'] === 0 && (int)$p['bisa_barter'] === 0): ?>
                                        <span class="text-gray-500">Harga Pas</span>
                                    <?php endif; ?>
                                </div>
                            </td>

                            <td class="px-4 py-3.5">
                                <?php if ($isTakedown): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-red-100 text-red-800 text-xs font-bold whitespace-nowrap">
                                        Takedown Admin
                                    </span>
                                    <?php if (!empty($p['alasan_moderasi'])): ?>
                                        <p class="text-[11px] text-red-700 mt-1 max-w-[190px]"><?= adminEsc($p['alasan_moderasi']) ?></p>
                                    <?php endif; ?>
                                <?php elseif ($statusKey === 'tersedia'): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">
                                        Tayang
                                    </span>
                                <?php elseif ($statusKey === 'habis'): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-gray-100 text-gray-700 text-xs font-semibold">
                                        Terjual Habis
                                    </span>
                                <?php elseif ($statusKey === 'draft'): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-amber-50 border border-amber-200 text-amber-800 text-xs font-semibold">
                                        Draft
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-gray-100 text-gray-700 text-xs font-semibold">
                                        Nonaktif Seller
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <a href="../detail_produk.php?id=<?= $pid ?>" target="_blank" rel="noopener"
                                        class="px-2.5 py-1.5 min-h-[34px] inline-flex items-center rounded-lg border border-gray-300 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                                        Inspeksi
                                    </a>

                                    <?php if ($isTakedown): ?>
                                        <form method="POST" action="produk.php" class="inline"
                                            onsubmit="return confirm('Pulihkan produk <?= adminEsc($p['nama_produk']) ?> agar bisa tayang kembali?')">
                                            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
                                            <input type="hidden" name="action" value="restore" />
                                            <input type="hidden" name="produk_id" value="<?= $pid ?>" />
                                            <input type="hidden" name="return_tab" value="<?= adminEsc($activeTab) ?>" />
                                            <input type="hidden" name="return_kat" value="<?= $katFilter ?>" />
                                            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
                                            <button type="submit"
                                                class="px-2.5 py-1.5 min-h-[34px] rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700">
                                                Pulihkan
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <button type="button"
                                            onclick="openTakedownModal(<?= $pid ?>, '<?= adminEsc($p['nama_produk']) ?>')"
                                            class="px-2.5 py-1.5 min-h-[34px] rounded-lg bg-red-600 text-white text-xs font-semibold hover:bg-red-700">
                                            Takedown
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

<!-- Modal Takedown Produk -->
<div id="modal-takedown" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-takedown-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-md w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-takedown-title" class="text-base font-bold text-[#272727]">Takedown Produk</h2>
            <button type="button" onclick="closeAdminModal('modal-takedown')" aria-label="Tutup modal"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form method="POST" action="produk.php" class="p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
            <input type="hidden" name="action" value="takedown" />
            <input type="hidden" name="produk_id" id="takedown-pid" value="0" />
            <input type="hidden" name="return_tab" value="<?= adminEsc($activeTab) ?>" />
            <input type="hidden" name="return_kat" value="<?= $katFilter ?>" />
            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
            <p class="text-xs text-gray-700 leading-relaxed">
                Produk <strong id="takedown-name" class="text-[#272727]">-</strong> akan disembunyikan dari etalase, dikunci dari pengaktifan sepihak oleh penjual, dan semua sesi negosiasi/barter aktif akan otomatis ditutup (BR-03).
            </p>
            <div>
                <label for="alasan_moderasi" class="block text-xs font-bold text-[#272727] mb-1.5">Alasan Takedown</label>
                <textarea id="alasan_moderasi" name="alasan_moderasi" rows="3" required minlength="5" maxlength="255"
                    placeholder="Contoh: Spesifikasi tidak sesuai foto atau melanggar ketentuan barang elektronik Loot-E."
                    class="w-full rounded-lg border border-gray-300 p-3 text-sm text-[#272727] focus:border-[#272727] focus:outline-none"></textarea>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeAdminModal('modal-takedown')"
                    class="px-4 py-2 min-h-[40px] rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    Batal
                </button>
                <button type="submit"
                    class="px-4 py-2 min-h-[40px] rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700">
                    Konfirmasi Takedown
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function openTakedownModal(pid, nama) {
        document.getElementById('takedown-pid').value = pid;
        document.getElementById('takedown-name').textContent = nama;
        document.getElementById('alasan_moderasi').value = '';
        openAdminModal('modal-takedown');
    }
</script>

<?php renderAdminFooter(); ?>
