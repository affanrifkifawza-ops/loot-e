<?php
// admin/ulasan.php - Moderasi Ulasan Pembeli Loot-E

require_once __DIR__ . '/includes/admin_bootstrap.php';
require_once __DIR__ . '/includes/admin_layout.php';

$ratingFilter = (int)($_GET['rating'] ?? 0);
if ($ratingFilter < 0 || $ratingFilter > 5) {
    $ratingFilter = 0;
}
$searchQ = trim((string)($_GET['q'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf     = (string)($_POST['csrf_token'] ?? '');
    $action   = (string)($_POST['action'] ?? '');
    $ulasanId = (int)($_POST['ulasan_id'] ?? 0);

    $qs = [];
    if (!empty($_POST['return_rating'])) $qs[] = 'rating=' . (int)$_POST['return_rating'];
    if (!empty($_POST['return_q'])) $qs[] = 'q=' . urlencode((string)$_POST['return_q']);
    $redirectUrl = 'ulasan.php' . (!empty($qs) ? ('?' . implode('&', $qs)) : '');

    if (!verifyAdminCsrf($csrf)) {
        setAdminFlash('error', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'delete_ulasan' && $ulasanId > 0) {
        try {
            $stmtGet = $db->prepare("SELECT id, foto_ulasan FROM ulasan WHERE id = ? LIMIT 1");
            $stmtGet->execute([$ulasanId]);
            $row = $stmtGet->fetch();

            if (!$row) {
                setAdminFlash('error', 'Ulasan tidak ditemukan.');
            } else {
                $stmtDel = $db->prepare("DELETE FROM ulasan WHERE id = ?");
                $stmtDel->execute([$ulasanId]);

                // Bersihkan foto ulasan di disk bila ada
                if (!empty($row['foto_ulasan'])) {
                    $decoded = json_decode((string)$row['foto_ulasan'], true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $fp) {
                            $rel = str_replace('\\', '/', trim((string)$fp));
                            if (str_starts_with($rel, 'uploads/ulasan/') && !str_contains($rel, '..')) {
                                $abs = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                                if (is_file($abs)) {
                                    @unlink($abs);
                                }
                            }
                        }
                    }
                }
                setAdminFlash('success', 'Ulasan #' . $ulasanId . ' berhasil dihapus dari sistem.');
            }
        } catch (PDOException $e) {
            setAdminFlash('error', 'Gagal menghapus ulasan dari database.');
        }
    }

    header('Location: ' . $redirectUrl);
    exit;
}

$reviews    = [];
$totalCount = 0;
$avgRating  = 0.0;

try {
    $statRow = $db->query("SELECT COUNT(*) AS total, COALESCE(AVG(rating), 0) AS avg_rating FROM ulasan")->fetch() ?: [];
    $totalCount = (int)($statRow['total'] ?? 0);
    $avgRating  = (float)($statRow['avg_rating'] ?? 0);

    $where  = [];
    $params = [];

    if ($ratingFilter >= 1 && $ratingFilter <= 5) {
        $where[]  = "u.rating = ?";
        $params[] = $ratingFilter;
    }
    if ($searchQ !== '') {
        $where[]  = "(COALESCE(u.komentar, '') LIKE ? ESCAPE '!' OR pr.nama_produk LIKE ? ESCAPE '!' OR pb.nama LIKE ? ESCAPE '!' OR pj.nama LIKE ? ESCAPE '!')";
        $likeVal  = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchQ) . '%';
        $params[] = $likeVal;
        $params[] = $likeVal;
        $params[] = $likeVal;
        $params[] = $likeVal;
    }

    $sqlWhere = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmtList = $db->prepare("
        SELECT u.*,
               pr.nama_produk,
               ps.created_at AS tanggal_pesanan,
               pb.nama AS nama_pembeli, pb.email AS email_pembeli,
               pj.nama AS nama_penjual
        FROM ulasan u
        JOIN produk pr ON pr.id = u.id_produk
        JOIN pesanan ps ON ps.id = u.id_pesanan
        JOIN pengguna pb ON pb.id = ps.id_pembeli
        JOIN pengguna pj ON pj.id = pr.id_penjual
        {$sqlWhere}
        ORDER BY u.created_at DESC, u.id DESC
        LIMIT 100
    ");
    $stmtList->execute($params);
    $reviews = $stmtList->fetchAll();
} catch (PDOException $e) {
    $reviews = [];
}

renderAdminHeader('Moderasi Ulasan', 'ulasan', 'Tinjau ulasan pembeli pada produk dan hapus konten spam atau melanggar ketentuan.');
?>

<!-- Filter & Ringkasan -->
<div class="bg-white border border-gray-200 rounded-xl p-4 mb-6 space-y-4">
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-1.5" role="tablist" aria-label="Filter rating ulasan">
            <a href="ulasan.php<?= $searchQ !== '' ? '?q=' . urlencode($searchQ) : '' ?>"
                class="px-3.5 py-2 min-h-[38px] inline-flex items-center rounded-lg text-xs font-semibold border transition <?= $ratingFilter === 0 ? 'bg-[#272727] text-white border-[#272727]' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50' ?>">
                Semua (<?= $totalCount ?>)
            </a>
            <?php for ($r = 5; $r >= 1; $r--):
                $href = 'ulasan.php?rating=' . $r . ($searchQ !== '' ? '&q=' . urlencode($searchQ) : '');
            ?>
                <a href="<?= adminEsc($href) ?>"
                    class="px-3 py-2 min-h-[38px] inline-flex items-center gap-1 rounded-lg text-xs font-semibold border transition <?= $ratingFilter === $r ? 'bg-[#272727] text-white border-[#272727]' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50' ?>">
                    <i class="ph-fill ph-star text-brand-yellow text-sm" aria-hidden="true"></i>
                    <span><?= $r ?></span>
                </a>
            <?php endfor; ?>
        </div>
        <?php if ($totalCount > 0): ?>
            <p class="text-xs font-semibold text-gray-600 tabular-nums">
                Rata-rata platform: <strong class="text-[#272727]"><?= number_format($avgRating, 2, ',', '.') ?> / 5,00</strong>
            </p>
        <?php endif; ?>
    </div>

    <form method="GET" action="ulasan.php" class="flex flex-col sm:flex-row gap-2.5">
        <?php if ($ratingFilter > 0): ?>
            <input type="hidden" name="rating" value="<?= $ratingFilter ?>" />
        <?php endif; ?>
        <div class="relative flex-1">
            <i class="ph ph-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none" aria-hidden="true"></i>
            <label for="search-ulasan" class="sr-only">Cari komentar, produk, atau nama pengulas</label>
            <input type="search" id="search-ulasan" name="q" value="<?= adminEsc($searchQ) ?>"
                placeholder="Cari isi ulasan, nama produk, pembeli, atau penjual..."
                class="w-full min-h-[44px] pl-10 pr-4 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
        </div>
        <button type="submit" class="px-5 py-2.5 min-h-[44px] rounded-lg bg-[#272727] text-white text-sm font-semibold hover:bg-black">
            Cari
        </button>
        <?php if ($searchQ !== '' || $ratingFilter > 0): ?>
            <a href="ulasan.php" class="px-4 py-2.5 min-h-[44px] inline-flex items-center justify-center rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                Reset
            </a>
        <?php endif; ?>
    </form>
</div>

<!-- Daftar Ulasan -->
<section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
    <?php if (empty($reviews)): ?>
        <div class="p-10 text-center">
            <i class="ph ph-chat-centered-text text-3xl text-gray-400 mb-2" aria-hidden="true"></i>
            <p class="text-sm font-bold text-[#272727]">Belum ada ulasan yang tampil</p>
            <p class="text-xs text-gray-600 mt-1">
                <?= ($searchQ !== '' || $ratingFilter > 0) ? 'Coba hapus filter pencarian untuk melihat seluruh ulasan.' : 'Ulasan akan muncul di sini setelah pembeli menyelesaikan pesanan dan mengirim rating.' ?>
            </p>
        </div>
    <?php else: ?>
        <div class="divide-y divide-gray-200">
            <?php foreach ($reviews as $rev):
                $rid     = (int)$rev['id'];
                $rating  = max(1, min(5, (int)$rev['rating']));
                $fotos   = [];
                if (!empty($rev['foto_ulasan'])) {
                    $dec = json_decode((string)$rev['foto_ulasan'], true);
                    if (is_array($dec)) {
                        foreach ($dec as $fp) {
                            $rel = str_replace('\\', '/', trim((string)$fp));
                            if (str_starts_with($rel, 'uploads/ulasan/') && is_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel))) {
                                $fotos[] = $rel;
                            }
                        }
                    }
                }
            ?>
                <article class="p-5 flex flex-col md:flex-row md:items-start justify-between gap-4 hover:bg-gray-50/60">
                    <div class="space-y-2 min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <div class="inline-flex items-center gap-0.5 text-brand-yellow" aria-label="Rating <?= $rating ?> dari 5">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="<?= $i <= $rating ? 'ph-fill ph-star' : 'ph ph-star text-gray-300' ?> text-sm" aria-hidden="true"></i>
                                <?php endfor; ?>
                            </div>
                            <span class="font-bold text-[#272727]"><?= adminEsc($rev['nama_pembeli']) ?></span>
                            <span class="text-gray-500">&middot;</span>
                            <span class="text-gray-600"><?= adminEsc(formatTanggalAdmin($rev['created_at'])) ?></span>
                            <span class="text-gray-500">&middot;</span>
                            <span class="text-gray-600 tabular-nums"><?= adminEsc(formatKodePesananAdmin((int)$rev['id_pesanan'], $rev['tanggal_pesanan'])) ?></span>
                        </div>

                        <p class="text-xs text-gray-600">
                            Produk:
                            <a href="../detail_produk.php?id=<?= (int)$rev['id_produk'] ?>" target="_blank" rel="noopener"
                                class="font-bold text-[#272727] hover:underline">
                                <?= adminEsc($rev['nama_produk']) ?>
                            </a>
                            <span>(Toko: <?= adminEsc($rev['nama_penjual']) ?>)</span>
                        </p>

                        <?php if (trim((string)($rev['komentar'] ?? '')) !== ''): ?>
                            <p class="text-sm text-[#272727] leading-relaxed"><?= nl2br(adminEsc($rev['komentar'])) ?></p>
                        <?php else: ?>
                            <p class="text-xs italic text-gray-500">Pembeli tidak menyertakan komentar teks.</p>
                        <?php endif; ?>

                        <?php if (!empty($fotos)): ?>
                            <div class="flex flex-wrap gap-2 pt-1">
                                <?php foreach ($fotos as $fRel): ?>
                                    <a href="../<?= adminEsc($fRel) ?>" target="_blank" rel="noopener" class="block">
                                        <img src="../<?= adminEsc($fRel) ?>" alt="Foto ulasan" width="64" height="64"
                                            class="w-16 h-16 rounded-lg object-cover border border-gray-200 hover:opacity-90" />
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="shrink-0">
                        <form method="POST" action="ulasan.php"
                            onsubmit="return confirm('Hapus ulasan ini secara permanen? Tindakan ini tidak dapat dibatalkan.')">
                            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
                            <input type="hidden" name="action" value="delete_ulasan" />
                            <input type="hidden" name="ulasan_id" value="<?= $rid ?>" />
                            <input type="hidden" name="return_rating" value="<?= $ratingFilter ?>" />
                            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
                            <button type="submit"
                                class="px-3.5 py-2 min-h-[38px] rounded-lg border border-red-300 text-red-700 text-xs font-semibold hover:bg-red-50 transition">
                                Hapus Ulasan
                            </button>
                        </form>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php renderAdminFooter(); ?>
