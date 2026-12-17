<?php
// admin/pengguna.php - Manajemen Pengguna, Persetujuan Verifikasi Seller & Suspend Akun

require_once __DIR__ . '/includes/admin_bootstrap.php';
require_once __DIR__ . '/includes/admin_layout.php';

$validTabs = ['semua', 'menunggu', 'verified', 'regular', 'suspend', 'admin'];
$activeTab = (string)($_GET['tab'] ?? 'semua');
if (!in_array($activeTab, $validTabs, true)) {
    $activeTab = 'semua';
}
$searchQ = trim((string)($_GET['q'] ?? ''));

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf       = (string)($_POST['csrf_token'] ?? '');
    $action     = (string)($_POST['action'] ?? '');
    $targetId   = (int)($_POST['user_id'] ?? 0);
    $returnTab  = in_array((string)($_POST['return_tab'] ?? ''), $validTabs, true) ? (string)$_POST['return_tab'] : 'semua';
    $returnQ    = trim((string)($_POST['return_q'] ?? ''));
    $redirectQs = 'pengguna.php?tab=' . urlencode($returnTab) . ($returnQ !== '' ? '&q=' . urlencode($returnQ) : '');

    if (!verifyAdminCsrf($csrf)) {
        setAdminFlash('error', 'Token keamanan tidak valid. Silakan muat ulang halaman dan coba lagi.');
        header('Location: ' . $redirectQs);
        exit;
    }

    if ($targetId <= 0) {
        setAdminFlash('error', 'Target pengguna tidak valid.');
        header('Location: ' . $redirectQs);
        exit;
    }

    try {
        $stmtTarget = $db->prepare("
            SELECT id, nama, email, peran, nik, info_rekening, is_verified, status_verifikasi, status_akun
            FROM pengguna
            WHERE id = ?
            LIMIT 1
        ");
        $stmtTarget->execute([$targetId]);
        $target = $stmtTarget->fetch();

        if (!$target) {
            setAdminFlash('error', 'Akun pengguna tidak ditemukan.');
            header('Location: ' . $redirectQs);
            exit;
        }

        if ($action === 'approve_verif') {
            if ($target['peran'] !== 'user') {
                setAdminFlash('error', 'Hanya akun pengguna biasa yang dapat diverifikasi sebagai penjual.');
            } elseif (trim((string)($target['nik'] ?? '')) === '' || trim((string)($target['info_rekening'] ?? '')) === '') {
                setAdminFlash('error', 'Pengguna belum melengkapi NIK atau informasi rekening pencairan.');
            } else {
                $stmt = $db->prepare("
                    UPDATE pengguna
                    SET is_verified = 1, status_verifikasi = 'disetujui', catatan_verifikasi = NULL
                    WHERE id = ?
                ");
                $stmt->execute([$targetId]);
                setAdminFlash('success', 'Verifikasi seller untuk "' . $target['nama'] . '" berhasil disetujui.');
            }
        } elseif ($action === 'reject_verif' || $action === 'revoke_verif') {
            $alasan = trim((string)($_POST['catatan_verifikasi'] ?? ''));
            if ($target['peran'] !== 'user') {
                setAdminFlash('error', 'Aksi ini hanya berlaku untuk akun pengguna biasa.');
            } elseif (mb_strlen($alasan) < 5 || mb_strlen($alasan) > 255) {
                setAdminFlash('error', 'Alasan penolakan atau pencabutan wajib diisi (5 sampai 255 karakter).');
            } else {
                $stmt = $db->prepare("
                    UPDATE pengguna
                    SET is_verified = 0, status_verifikasi = 'ditolak', catatan_verifikasi = ?
                    WHERE id = ?
                ");
                $stmt->execute([$alasan, $targetId]);
                $verb = $action === 'revoke_verif' ? 'dicabut' : 'ditolak';
                setAdminFlash('success', 'Verifikasi seller untuk "' . $target['nama'] . '" telah ' . $verb . '.');
            }
        } elseif ($action === 'suspend_user') {
            $alasan = trim((string)($_POST['alasan_suspend'] ?? ''));
            $hideProducts = !empty($_POST['nonaktifkan_produk']);

            if ($targetId === $adminId) {
                setAdminFlash('error', 'Anda tidak dapat menonaktifkan akun admin yang sedang digunakan.');
            } elseif ($target['peran'] === 'admin') {
                setAdminFlash('error', 'Akun dengan peran admin tidak dapat disuspend dari halaman ini.');
            } elseif (mb_strlen($alasan) < 5 || mb_strlen($alasan) > 255) {
                setAdminFlash('error', 'Alasan penonaktifan akun wajib diisi (5 sampai 255 karakter).');
            } else {
                $db->beginTransaction();
                $stmt = $db->prepare("
                    UPDATE pengguna
                    SET status_akun = 'nonaktif', alasan_suspend = ?
                    WHERE id = ?
                ");
                $stmt->execute([$alasan, $targetId]);

                $deactivatedCount = 0;
                $closedOffers = 0;
                if ($hideProducts) {
                    $stmtProds = $db->prepare("
                        SELECT id FROM produk
                        WHERE id_penjual = ? AND status_produk IN ('tersedia', 'habis')
                    ");
                    $stmtProds->execute([$targetId]);
                    $prodIds = $stmtProds->fetchAll(PDO::FETCH_COLUMN);

                    if (!empty($prodIds)) {
                        $stmtHide = $db->prepare("
                            UPDATE produk
                            SET status_produk = 'nonaktif',
                                dinonaktifkan_admin = 1,
                                alasan_moderasi = ?
                            WHERE id = ?
                        ");
                        $modNote = 'Akun penjual dinonaktifkan admin: ' . $alasan;
                        if (mb_strlen($modNote) > 255) {
                            $modNote = mb_substr($modNote, 0, 252) . '...';
                        }
                        foreach ($prodIds as $pid) {
                            $stmtHide->execute([$modNote, (int)$pid]);
                            $deactivatedCount++;
                            $closedOffers += tutupPenawaranAktifProduk($db, (int)$pid);
                        }
                    }
                }
                $db->commit();

                $extra = '';
                if ($deactivatedCount > 0) {
                    $extra = " ({$deactivatedCount} produk dinonaktifkan" . ($closedOffers > 0 ? ", {$closedOffers} tawaran aktif ditutup" : '') . ')';
                }
                setAdminFlash('success', 'Akun "' . $target['nama'] . '" berhasil disuspend' . $extra . '.');
            }
        } elseif ($action === 'unsuspend_user') {
            $stmt = $db->prepare("
                UPDATE pengguna
                SET status_akun = 'aktif', alasan_suspend = NULL
                WHERE id = ?
            ");
            $stmt->execute([$targetId]);
            setAdminFlash('success', 'Akun "' . $target['nama'] . '" berhasil diaktifkan kembali.');
        } else {
            setAdminFlash('error', 'Aksi tidak dikenali.');
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        setAdminFlash('error', 'Gagal memproses perubahan data pengguna. Silakan coba lagi.');
    }

    header('Location: ' . $redirectQs);
    exit;
}

// Hitung jumlah per tab
$tabCounts = [
    'semua'    => 0,
    'menunggu' => 0,
    'verified' => 0,
    'regular'  => 0,
    'suspend'  => 0,
    'admin'    => 0,
];
$users = [];

try {
    $cRow = $db->query("
        SELECT
            COUNT(*) AS semua,
            SUM(CASE WHEN peran = 'user' AND status_verifikasi = 'menunggu' THEN 1 ELSE 0 END) AS menunggu,
            SUM(CASE WHEN peran = 'user' AND is_verified = 1 THEN 1 ELSE 0 END) AS verified,
            SUM(CASE WHEN peran = 'user' AND is_verified = 0 THEN 1 ELSE 0 END) AS regular,
            SUM(CASE WHEN status_akun = 'nonaktif' THEN 1 ELSE 0 END) AS suspend,
            SUM(CASE WHEN peran = 'admin' THEN 1 ELSE 0 END) AS admin
        FROM pengguna
    ")->fetch() ?: [];

    foreach ($tabCounts as $k => $_) {
        $tabCounts[$k] = (int)($cRow[$k] ?? 0);
    }

    $where  = [];
    $params = [];

    if ($activeTab === 'menunggu') {
        $where[] = "u.peran = 'user' AND u.status_verifikasi = 'menunggu'";
    } elseif ($activeTab === 'verified') {
        $where[] = "u.peran = 'user' AND u.is_verified = 1";
    } elseif ($activeTab === 'regular') {
        $where[] = "u.peran = 'user' AND u.is_verified = 0";
    } elseif ($activeTab === 'suspend') {
        $where[] = "u.status_akun = 'nonaktif'";
    } elseif ($activeTab === 'admin') {
        $where[] = "u.peran = 'admin'";
    }

    if ($searchQ !== '') {
        $where[]  = "(u.nama LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!' OR COALESCE(u.nik, '') LIKE ? ESCAPE '!')";
        $likeVal  = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchQ) . '%';
        $params[] = $likeVal;
        $params[] = $likeVal;
        $params[] = $likeVal;
    }

    $sqlWhere = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $stmtUsers = $db->prepare("
        SELECT u.*,
               (SELECT COUNT(*) FROM produk pr WHERE pr.id_penjual = u.id) AS jumlah_produk,
               (SELECT COUNT(*) FROM pesanan ps WHERE ps.id_pembeli = u.id) AS jumlah_pesanan
        FROM pengguna u
        {$sqlWhere}
        ORDER BY
            CASE WHEN u.status_verifikasi = 'menunggu' THEN 0 ELSE 1 END ASC,
            u.created_at DESC, u.id DESC
    ");
    $stmtUsers->execute($params);
    $users = $stmtUsers->fetchAll();
} catch (PDOException $e) {
    $users = [];
}

$tabsMeta = [
    'semua'    => 'Semua',
    'menunggu' => 'Antrean Verifikasi',
    'verified' => 'Seller Terverifikasi',
    'regular'  => 'Pengguna Biasa',
    'suspend'  => 'Disuspend',
    'admin'    => 'Admin',
];

renderAdminHeader('Pengguna & Verifikasi Seller', 'pengguna', 'Tinjau pengajuan NIK dan rekening seller serta kelola status akun pengguna.');
?>

<!-- Filter Tab & Pencarian -->
<div class="bg-white border border-gray-200 rounded-xl p-4 mb-6 space-y-4">
    <div class="flex flex-wrap items-center gap-2" role="tablist" aria-label="Filter kategori pengguna">
        <?php foreach ($tabsMeta as $tabKey => $tabLabel):
            $isActive = ($activeTab === $tabKey);
            $href = 'pengguna.php?tab=' . $tabKey . ($searchQ !== '' ? '&q=' . urlencode($searchQ) : '');
        ?>
            <a href="<?= adminEsc($href) ?>" role="tab" aria-selected="<?= $isActive ? 'true' : 'false' ?>"
                class="inline-flex items-center gap-2 px-3.5 py-2 min-h-[40px] rounded-lg text-xs sm:text-sm font-semibold border transition <?= $isActive ? 'bg-[#272727] text-white border-[#272727]' : 'bg-white text-gray-700 border-gray-200 hover:bg-gray-50' ?>">
                <span><?= adminEsc($tabLabel) ?></span>
                <span class="px-1.5 py-0.5 rounded text-[11px] font-bold tabular-nums <?= $isActive ? 'bg-brand-yellow text-[#272727]' : ($tabKey === 'menunggu' && $tabCounts[$tabKey] > 0 ? 'bg-amber-100 text-amber-900' : 'bg-gray-100 text-gray-700') ?>">
                    <?= (int)$tabCounts[$tabKey] ?>
                </span>
            </a>
        <?php endforeach; ?>
    </div>

    <form method="GET" action="pengguna.php" class="flex flex-col sm:flex-row gap-2.5">
        <input type="hidden" name="tab" value="<?= adminEsc($activeTab) ?>" />
        <div class="relative flex-1">
            <i class="ph ph-magnifying-glass absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none" aria-hidden="true"></i>
            <label for="search-users" class="sr-only">Cari nama, email, atau NIK pengguna</label>
            <input type="search" id="search-users" name="q" value="<?= adminEsc($searchQ) ?>"
                placeholder="Cari berdasarkan nama, email, atau 16 digit NIK..."
                class="w-full min-h-[44px] pl-10 pr-4 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
        </div>
        <button type="submit"
            class="px-5 py-2.5 min-h-[44px] rounded-lg bg-[#272727] text-white text-sm font-semibold hover:bg-black transition">
            Cari
        </button>
        <?php if ($searchQ !== ''): ?>
            <a href="pengguna.php?tab=<?= adminEsc($activeTab) ?>"
                class="px-4 py-2.5 min-h-[44px] inline-flex items-center justify-center rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                Reset
            </a>
        <?php endif; ?>
    </form>
</div>

<!-- Tabel Pengguna -->
<section class="bg-white border border-gray-200 rounded-xl overflow-hidden">
    <?php if (empty($users)): ?>
        <div class="p-10 text-center">
            <i class="ph ph-users text-3xl text-gray-400 mb-2" aria-hidden="true"></i>
            <p class="text-sm font-bold text-[#272727]">Tidak ada pengguna yang cocok dengan filter ini</p>
            <p class="text-xs text-gray-600 mt-1">
                <?= $searchQ !== '' ? 'Coba ubah kata kunci pencarian atau pilih tab Semua.' : 'Data pengguna pada kategori ini masih kosong.' ?>
            </p>
        </div>
    <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-sm">
                <thead>
                    <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                        <th class="px-5 py-3">Pengguna</th>
                        <th class="px-4 py-3">Data Verifikasi (NIK & Rekening)</th>
                        <th class="px-4 py-3">Status Seller</th>
                        <th class="px-4 py-3">Status Akun</th>
                        <th class="px-4 py-3 text-center">Aktivitas</th>
                        <th class="px-5 py-3 text-right">Tindakan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php foreach ($users as $u):
                        $uid         = (int)$u['id'];
                        $isAdminRow  = ($u['peran'] === 'admin');
                        $statusVerif = (string)($u['status_verifikasi'] ?? ((int)$u['is_verified'] === 1 ? 'disetujui' : 'belum'));
                        $statusAkun  = (string)($u['status_akun'] ?? 'aktif');
                        $rek         = parseRekeningPengguna($u['info_rekening'] ?? null);
                        $alamatRingk = formatAlamatRingkas($u['alamat'] ?? null);

                        $detailPayload = json_encode([
                            'id'                => $uid,
                            'nama'              => (string)$u['nama'],
                            'email'             => (string)$u['email'],
                            'peran'             => (string)$u['peran'],
                            'no_hp'             => (string)($u['no_hp'] ?: '-'),
                            'alamat'            => $alamatRingk !== '' ? $alamatRingk : '-',
                            'nik'               => (string)($u['nik'] ?: '-'),
                            'bank'              => $rek !== null ? ($rek['nama_bank'] . ' - ' . $rek['nomor_rekening'] . ($rek['nama_pemilik'] !== '' ? ' (a.n. ' . $rek['nama_pemilik'] . ')' : '')) : '-',
                            'status_verifikasi' => $statusVerif,
                            'catatan_verif'     => (string)($u['catatan_verifikasi'] ?? ''),
                            'diajukan_at'       => formatTanggalAdmin($u['verifikasi_diajukan_at'] ?? null),
                            'status_akun'       => $statusAkun,
                            'alasan_suspend'    => (string)($u['alasan_suspend'] ?? ''),
                            'created_at'        => formatTanggalAdmin($u['created_at'] ?? null),
                            'jumlah_produk'     => (int)$u['jumlah_produk'],
                            'jumlah_pesanan'    => (int)$u['jumlah_pesanan'],
                        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
                    ?>
                        <tr class="hover:bg-gray-50/70 align-top">
                            <td class="px-5 py-4 min-w-[210px]">
                                <div class="flex items-start gap-3">
                                    <div class="w-9 h-9 rounded-full bg-gray-100 border border-gray-200 flex items-center justify-center font-bold text-xs text-[#272727] shrink-0">
                                        <?= adminEsc(strtoupper(mb_substr((string)$u['nama'], 0, 1))) ?>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <p class="font-bold text-[#272727] truncate"><?= adminEsc($u['nama']) ?></p>
                                            <?php if ($isAdminRow): ?>
                                                <span class="px-1.5 py-0.5 rounded bg-[#272727] text-brand-yellow text-[10px] font-bold">Admin</span>
                                            <?php endif; ?>
                                        </div>
                                        <p class="text-xs text-gray-600 truncate"><?= adminEsc($u['email']) ?></p>
                                        <p class="text-[11px] text-gray-500 mt-0.5">Daftar <?= adminEsc(formatTanggalAdmin($u['created_at'], false)) ?></p>
                                    </div>
                                </div>
                            </td>

                            <td class="px-4 py-4 min-w-[210px] text-xs">
                                <?php if (!empty($u['nik'])): ?>
                                    <p class="font-semibold text-[#272727] tabular-nums">NIK: <?= adminEsc($u['nik']) ?></p>
                                    <p class="text-gray-600 mt-0.5">
                                        <?= $rek !== null ? adminEsc(trim($rek['nama_bank'] . ' ' . $rek['nomor_rekening'])) : 'Rekening belum diisi' ?>
                                    </p>
                                    <?php if ($rek !== null && $rek['nama_pemilik'] !== ''): ?>
                                        <p class="text-[11px] text-gray-500">a.n. <?= adminEsc($rek['nama_pemilik']) ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-gray-500">Belum mengajukan data seller</span>
                                <?php endif; ?>
                            </td>

                            <td class="px-4 py-4 whitespace-nowrap">
                                <?php if ($isAdminRow): ?>
                                    <span class="text-xs text-gray-500">Pengelola Sistem</span>
                                <?php elseif ($statusVerif === 'menunggu'): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-amber-100 text-amber-900 text-xs font-bold">
                                        Menunggu Persetujuan
                                    </span>
                                    <?php if (!empty($u['verifikasi_diajukan_at'])): ?>
                                        <span class="block text-[11px] text-gray-500 mt-1"><?= adminEsc(formatTanggalAdmin($u['verifikasi_diajukan_at'])) ?></span>
                                    <?php endif; ?>
                                <?php elseif ((int)$u['is_verified'] === 1): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold">
                                        Seller Terverifikasi
                                    </span>
                                <?php elseif ($statusVerif === 'ditolak'): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-red-50 border border-red-200 text-red-700 text-xs font-semibold">
                                        Verifikasi Ditolak
                                    </span>
                                    <?php if (!empty($u['catatan_verifikasi'])): ?>
                                        <p class="text-[11px] text-red-700 mt-1 max-w-[180px] whitespace-normal"><?= adminEsc($u['catatan_verifikasi']) ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-gray-100 text-gray-700 text-xs font-medium">
                                        Belum Verifikasi
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="px-4 py-4 whitespace-nowrap">
                                <?php if ($statusAkun === 'nonaktif'): ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-red-100 text-red-800 text-xs font-bold">
                                        Disuspend
                                    </span>
                                    <?php if (!empty($u['alasan_suspend'])): ?>
                                        <p class="text-[11px] text-red-700 mt-1 max-w-[180px] whitespace-normal"><?= adminEsc($u['alasan_suspend']) ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-md bg-emerald-50 text-emerald-800 text-xs font-semibold">
                                        Aktif
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td class="px-4 py-4 text-center whitespace-nowrap text-xs tabular-nums">
                                <span class="block font-semibold text-[#272727]"><?= (int)$u['jumlah_produk'] ?> produk</span>
                                <span class="text-gray-600"><?= (int)$u['jumlah_pesanan'] ?> pesanan</span>
                            </td>

                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <div class="inline-flex flex-wrap justify-end gap-1.5">
                                    <button type="button"
                                        onclick='openUserDetailModal(<?= $detailPayload ?>)'
                                        class="px-2.5 py-1.5 min-h-[34px] rounded-lg border border-gray-300 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                                        Detail
                                    </button>

                                    <?php if (!$isAdminRow && $statusVerif === 'menunggu'): ?>
                                        <form method="POST" action="pengguna.php" class="inline"
                                            onsubmit="return confirm('Setujui verifikasi seller untuk <?= adminEsc($u['nama']) ?>?')">
                                            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
                                            <input type="hidden" name="action" value="approve_verif" />
                                            <input type="hidden" name="user_id" value="<?= $uid ?>" />
                                            <input type="hidden" name="return_tab" value="<?= adminEsc($activeTab) ?>" />
                                            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
                                            <button type="submit"
                                                class="px-2.5 py-1.5 min-h-[34px] rounded-lg bg-brand-yellow text-[#272727] text-xs font-bold hover:brightness-95">
                                                Setujui
                                            </button>
                                        </form>
                                        <button type="button"
                                            onclick="openRejectVerifModal(<?= $uid ?>, '<?= adminEsc($u['nama']) ?>', 'reject_verif')"
                                            class="px-2.5 py-1.5 min-h-[34px] rounded-lg border border-red-300 text-red-700 text-xs font-semibold hover:bg-red-50">
                                            Tolak
                                        </button>
                                    <?php elseif (!$isAdminRow && (int)$u['is_verified'] === 1): ?>
                                        <button type="button"
                                            onclick="openRejectVerifModal(<?= $uid ?>, '<?= adminEsc($u['nama']) ?>', 'revoke_verif')"
                                            class="px-2.5 py-1.5 min-h-[34px] rounded-lg border border-amber-300 text-amber-900 text-xs font-semibold hover:bg-amber-50">
                                            Cabut Verif
                                        </button>
                                    <?php endif; ?>

                                    <?php if (!$isAdminRow): ?>
                                        <?php if ($statusAkun === 'aktif'): ?>
                                            <button type="button"
                                                onclick="openSuspendModal(<?= $uid ?>, '<?= adminEsc($u['nama']) ?>')"
                                                class="px-2.5 py-1.5 min-h-[34px] rounded-lg bg-red-600 text-white text-xs font-semibold hover:bg-red-700">
                                                Suspend
                                            </button>
                                        <?php else: ?>
                                            <form method="POST" action="pengguna.php" class="inline"
                                                onsubmit="return confirm('Aktifkan kembali akun <?= adminEsc($u['nama']) ?>?')">
                                                <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
                                                <input type="hidden" name="action" value="unsuspend_user" />
                                                <input type="hidden" name="user_id" value="<?= $uid ?>" />
                                                <input type="hidden" name="return_tab" value="<?= adminEsc($activeTab) ?>" />
                                                <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
                                                <button type="submit"
                                                    class="px-2.5 py-1.5 min-h-[34px] rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700">
                                                    Aktifkan
                                                </button>
                                            </form>
                                        <?php endif; ?>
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

<!-- Modal Detail Pengguna -->
<div id="modal-user-detail" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-user-detail-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-lg w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-user-detail-title" class="text-base font-bold text-[#272727]">Detail Pengguna</h2>
            <button type="button" onclick="closeAdminModal('modal-user-detail')" aria-label="Tutup detail"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <div id="modal-user-detail-body" class="p-5 space-y-3 text-sm max-h-[70vh] overflow-y-auto"></div>
        <div class="px-5 py-3.5 bg-gray-50 border-t border-gray-200 flex items-center justify-between gap-2">
            <a id="modal-user-public-link" href="../profile_publik.php" target="_blank" rel="noopener"
                class="text-xs font-bold text-[#9A6B00] hover:text-[#272727] inline-flex items-center gap-1">
                <span>Buka Profil Publik</span>
                <i class="ph ph-arrow-square-out text-sm" aria-hidden="true"></i>
            </a>
            <button type="button" onclick="closeAdminModal('modal-user-detail')"
                class="px-4 py-2 rounded-lg bg-[#272727] text-white text-xs font-semibold hover:bg-black">
                Tutup
            </button>
        </div>
    </div>
</div>

<!-- Modal Tolak / Cabut Verifikasi -->
<div id="modal-reject-verif" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-reject-verif-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-md w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-reject-verif-title" class="text-base font-bold text-[#272727]">Tolak Verifikasi Seller</h2>
            <button type="button" onclick="closeAdminModal('modal-reject-verif')" aria-label="Tutup modal"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form method="POST" action="pengguna.php" class="p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
            <input type="hidden" name="action" id="reject-verif-action" value="reject_verif" />
            <input type="hidden" name="user_id" id="reject-verif-uid" value="0" />
            <input type="hidden" name="return_tab" value="<?= adminEsc($activeTab) ?>" />
            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
            <p class="text-xs text-gray-700">
                Akun: <strong id="reject-verif-name" class="text-[#272727]">-</strong>. Catatan ini akan ditampilkan langsung kepada pengguna di halaman verifikasi.
            </p>
            <div>
                <label for="catatan_verifikasi" class="block text-xs font-bold text-[#272727] mb-1.5">Alasan / Catatan</label>
                <textarea id="catatan_verifikasi" name="catatan_verifikasi" rows="3" required minlength="5" maxlength="255"
                    placeholder="Contoh: Nomor rekening tidak sesuai nama pemilik atau NIK tidak valid."
                    class="w-full rounded-lg border border-gray-300 p-3 text-sm text-[#272727] focus:border-[#272727] focus:outline-none"></textarea>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeAdminModal('modal-reject-verif')"
                    class="px-4 py-2 min-h-[40px] rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    Batal
                </button>
                <button type="submit"
                    class="px-4 py-2 min-h-[40px] rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700">
                    Simpan Keputusan
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Suspend Akun -->
<div id="modal-suspend-user" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-suspend-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-md w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-suspend-title" class="text-base font-bold text-[#272727]">Suspend Akun Pengguna</h2>
            <button type="button" onclick="closeAdminModal('modal-suspend-user')" aria-label="Tutup modal"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form method="POST" action="pengguna.php" class="p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
            <input type="hidden" name="action" value="suspend_user" />
            <input type="hidden" name="user_id" id="suspend-uid" value="0" />
            <input type="hidden" name="return_tab" value="<?= adminEsc($activeTab) ?>" />
            <input type="hidden" name="return_q" value="<?= adminEsc($searchQ) ?>" />
            <p class="text-xs text-gray-700">
                Pengguna <strong id="suspend-name" class="text-[#272727]">-</strong> akan langsung keluar dari sesi aktif dan tidak dapat login sampai diaktifkan kembali.
            </p>
            <div>
                <label for="alasan_suspend" class="block text-xs font-bold text-[#272727] mb-1.5">Alasan Suspend</label>
                <textarea id="alasan_suspend" name="alasan_suspend" rows="3" required minlength="5" maxlength="255"
                    placeholder="Contoh: Terindikasi penipuan atau pelanggaran aturan transaksi Loot-E."
                    class="w-full rounded-lg border border-gray-300 p-3 text-sm text-[#272727] focus:border-[#272727] focus:outline-none"></textarea>
            </div>
            <label class="flex items-start gap-2.5 text-xs text-gray-700 select-none">
                <input type="checkbox" name="nonaktifkan_produk" value="1" checked
                    class="mt-0.5 rounded border-gray-300 text-[#272727] focus:ring-brand-yellow" />
                <span>Sekaligus nonaktifkan seluruh produk aktif milik akun ini dan tutup tawaran nego/barter yang berjalan (BR-03).</span>
            </label>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeAdminModal('modal-suspend-user')"
                    class="px-4 py-2 min-h-[40px] rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    Batal
                </button>
                <button type="submit"
                    class="px-4 py-2 min-h-[40px] rounded-lg bg-red-600 text-white text-xs font-bold hover:bg-red-700">
                    Konfirmasi Suspend
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function escHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]));
    }

    function openUserDetailModal(data) {
        const body = document.getElementById('modal-user-detail-body');
        const link = document.getElementById('modal-user-public-link');
        if (link) {
            link.href = '../profile_publik.php?id=' + encodeURIComponent(data.id);
            link.classList.toggle('hidden', data.peran === 'admin');
        }
        const rows = [
            ['Nama Lengkap', data.nama],
            ['Email', data.email],
            ['Peran', data.peran],
            ['No. HP', data.no_hp],
            ['Alamat', data.alamat],
            ['NIK KTP', data.nik],
            ['Info Rekening Escrow', data.bank],
            ['Status Verifikasi', data.status_verifikasi + (data.catatan_verif ? ' (' + data.catatan_verif + ')' : '')],
            ['Diajukan Pada', data.diajukan_at],
            ['Status Akun', data.status_akun + (data.alasan_suspend ? ' (' + data.alasan_suspend + ')' : '')],
            ['Total Produk / Pesanan', data.jumlah_produk + ' produk, ' + data.jumlah_pesanan + ' pesanan'],
            ['Tanggal Daftar', data.created_at],
        ];
        body.innerHTML = '<dl class="divide-y divide-gray-100">' + rows.map(([k, v]) => `
            <div class="py-2 grid grid-cols-3 gap-3">
                <dt class="text-xs font-semibold text-gray-600">${escHtml(k)}</dt>
                <dd class="col-span-2 text-xs text-[#272727] font-medium break-words">${escHtml(v)}</dd>
            </div>
        `).join('') + '</dl>';
        openAdminModal('modal-user-detail');
    }

    function openRejectVerifModal(uid, nama, actionType) {
        document.getElementById('reject-verif-uid').value = uid;
        document.getElementById('reject-verif-action').value = actionType;
        document.getElementById('reject-verif-name').textContent = nama;
        document.getElementById('modal-reject-verif-title').textContent =
            actionType === 'revoke_verif' ? 'Cabut Status Seller Terverifikasi' : 'Tolak Pengajuan Verifikasi';
        document.getElementById('catatan_verifikasi').value = '';
        openAdminModal('modal-reject-verif');
    }

    function openSuspendModal(uid, nama) {
        document.getElementById('suspend-uid').value = uid;
        document.getElementById('suspend-name').textContent = nama;
        document.getElementById('alasan_suspend').value = '';
        openAdminModal('modal-suspend-user');
    }
</script>

<?php renderAdminFooter(); ?>
