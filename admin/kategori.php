<?php
// admin/kategori.php - Manajemen Master Kategori Elektronik Loot-E

require_once __DIR__ . '/includes/admin_bootstrap.php';
require_once __DIR__ . '/includes/admin_layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf   = (string)($_POST['csrf_token'] ?? '');
    $action = (string)($_POST['action'] ?? '');

    if (!verifyAdminCsrf($csrf)) {
        setAdminFlash('error', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        header('Location: kategori.php');
        exit;
    }

    try {
        if ($action === 'create') {
            $nama = trim((string)($_POST['nama_kategori'] ?? ''));
            if (mb_strlen($nama) < 2 || mb_strlen($nama) > 100) {
                setAdminFlash('error', 'Nama kategori harus terdiri dari 2 sampai 100 karakter.');
            } else {
                $stmtDup = $db->prepare("SELECT id FROM kategori WHERE LOWER(nama_kategori) = LOWER(?) LIMIT 1");
                $stmtDup->execute([$nama]);
                if ($stmtDup->fetch()) {
                    setAdminFlash('error', 'Kategori "' . $nama . '" sudah terdaftar.');
                } else {
                    $stmtIns = $db->prepare("INSERT INTO kategori (nama_kategori) VALUES (?)");
                    $stmtIns->execute([$nama]);
                    setAdminFlash('success', 'Kategori "' . $nama . '" berhasil ditambahkan.');
                }
            }
        } elseif ($action === 'update') {
            $katId = (int)($_POST['kategori_id'] ?? 0);
            $nama  = trim((string)($_POST['nama_kategori'] ?? ''));
            if ($katId <= 0 || mb_strlen($nama) < 2 || mb_strlen($nama) > 100) {
                setAdminFlash('error', 'Data perubahan kategori tidak valid (nama 2 sampai 100 karakter).');
            } else {
                $stmtDup = $db->prepare("SELECT id FROM kategori WHERE LOWER(nama_kategori) = LOWER(?) AND id != ? LIMIT 1");
                $stmtDup->execute([$nama, $katId]);
                if ($stmtDup->fetch()) {
                    setAdminFlash('error', 'Nama kategori "' . $nama . '" sudah digunakan kategori lain.');
                } else {
                    $stmtUpd = $db->prepare("UPDATE kategori SET nama_kategori = ? WHERE id = ?");
                    $stmtUpd->execute([$nama, $katId]);
                    setAdminFlash('success', 'Nama kategori berhasil diperbarui menjadi "' . $nama . '".');
                }
            }
        } elseif ($action === 'delete') {
            $katId = (int)($_POST['kategori_id'] ?? 0);
            if ($katId <= 0) {
                setAdminFlash('error', 'Kategori tidak valid.');
            } else {
                $stmtUsed = $db->prepare("SELECT COUNT(*) FROM produk WHERE id_kategori = ?");
                $stmtUsed->execute([$katId]);
                $usedCount = (int)$stmtUsed->fetchColumn();

                if ($usedCount > 0) {
                    setAdminFlash('error', "Kategori tidak dapat dihapus karena masih digunakan oleh {$usedCount} produk.");
                } else {
                    $stmtDel = $db->prepare("DELETE FROM kategori WHERE id = ?");
                    $stmtDel->execute([$katId]);
                    setAdminFlash('success', 'Kategori berhasil dihapus.');
                }
            }
        } else {
            setAdminFlash('error', 'Aksi kategori tidak dikenali.');
        }
    } catch (PDOException $e) {
        setAdminFlash('error', 'Gagal menyimpan perubahan kategori ke database.');
    }

    header('Location: kategori.php');
    exit;
}

$categories = [];
try {
    $categories = $db->query("
        SELECT k.id, k.nama_kategori,
               COUNT(p.id) AS total_produk,
               SUM(CASE WHEN p.status_produk = 'tersedia' THEN 1 ELSE 0 END) AS produk_tayang
        FROM kategori k
        LEFT JOIN produk p ON p.id_kategori = k.id
        GROUP BY k.id, k.nama_kategori
        ORDER BY k.id ASC
    ")->fetchAll();
} catch (PDOException $e) {
    $categories = [];
}

renderAdminHeader('Master Kategori', 'kategori', 'Kelola daftar kategori produk elektronik yang tampil di etalase dan formulir upload seller.');
?>

<div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
    <!-- Form Tambah Kategori -->
    <section class="lg:col-span-4 bg-white border border-gray-200 rounded-xl p-5">
        <h2 class="text-sm sm:text-base font-bold text-[#272727]">Tambah Kategori Baru</h2>
        <p class="text-xs text-gray-600 mt-1">Kategori baru langsung tersedia di filter etalase dan form upload produk penjual.</p>

        <form method="POST" action="kategori.php" class="mt-4 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
            <input type="hidden" name="action" value="create" />
            <div>
                <label for="nama_kategori_baru" class="block text-xs font-bold text-[#272727] mb-1.5">Nama Kategori</label>
                <input type="text" id="nama_kategori_baru" name="nama_kategori" required minlength="2" maxlength="100"
                    placeholder="Contoh: Motherboard, PSU, Storage"
                    class="w-full min-h-[44px] px-3.5 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
            </div>
            <button type="submit"
                class="w-full min-h-[44px] py-2.5 px-4 rounded-lg bg-brand-yellow text-[#272727] text-sm font-bold hover:brightness-95 transition">
                Simpan Kategori
            </button>
        </form>
    </section>

    <!-- Daftar Kategori -->
    <section class="lg:col-span-8 bg-white border border-gray-200 rounded-xl overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <div>
                <h2 class="text-sm sm:text-base font-bold text-[#272727]">Daftar Kategori (<?= count($categories) ?>)</h2>
                <p class="text-xs text-gray-600 mt-0.5">Kategori yang masih memiliki produk tidak dapat dihapus demi menjaga integritas data.</p>
            </div>
        </div>

        <?php if (empty($categories)): ?>
            <div class="p-8 text-center">
                <p class="text-sm font-bold text-[#272727]">Belum ada kategori tersimpan</p>
                <p class="text-xs text-gray-600 mt-1">Gunakan formulir di samping untuk menambahkan kategori pertama.</p>
            </div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="bg-gray-50 border-b border-gray-200 text-xs font-semibold text-gray-600">
                            <th class="px-5 py-3">Kategori</th>
                            <th class="px-4 py-3 text-center">Produk Tayang</th>
                            <th class="px-4 py-3 text-center">Total Produk</th>
                            <th class="px-5 py-3 text-right">Tindakan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php foreach ($categories as $kat):
                            $kid        = (int)$kat['id'];
                            $totalProd  = (int)$kat['total_produk'];
                            $tayangProd = (int)$kat['produk_tayang'];
                            $iconCls    = kategoriIcon((string)$kat['nama_kategori']);
                        ?>
                            <tr class="hover:bg-gray-50/70">
                                <td class="px-5 py-3.5">
                                    <div class="flex items-center gap-3">
                                        <span class="w-9 h-9 rounded-lg bg-gray-100 border border-gray-200 inline-flex items-center justify-center text-[#272727] shrink-0">
                                            <i class="ph <?= adminEsc($iconCls) ?> text-lg" aria-hidden="true"></i>
                                        </span>
                                        <div>
                                            <p class="font-bold text-[#272727]"><?= adminEsc($kat['nama_kategori']) ?></p>
                                            <p class="text-[11px] text-gray-500">ID #<?= $kid ?></p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4 py-3.5 text-center font-semibold text-emerald-700 tabular-nums">
                                    <?= $tayangProd ?>
                                </td>
                                <td class="px-4 py-3.5 text-center font-semibold text-[#272727] tabular-nums">
                                    <a href="produk.php?kategori=<?= $kid ?>" class="hover:underline">
                                        <?= $totalProd ?>
                                    </a>
                                </td>
                                <td class="px-5 py-3.5 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button"
                                            onclick="openEditKatModal(<?= $kid ?>, '<?= adminEsc($kat['nama_kategori']) ?>')"
                                            class="px-3 py-1.5 min-h-[36px] rounded-lg border border-gray-300 text-xs font-semibold text-[#272727] hover:bg-gray-50">
                                            Ubah
                                        </button>
                                        <?php if ($totalProd === 0): ?>
                                            <form method="POST" action="kategori.php" class="inline"
                                                onsubmit="return confirm('Hapus kategori <?= adminEsc($kat['nama_kategori']) ?>?')">
                                                <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
                                                <input type="hidden" name="action" value="delete" />
                                                <input type="hidden" name="kategori_id" value="<?= $kid ?>" />
                                                <button type="submit"
                                                    class="px-3 py-1.5 min-h-[36px] rounded-lg border border-red-300 text-red-700 text-xs font-semibold hover:bg-red-50">
                                                    Hapus
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button type="button" disabled
                                                title="Tidak dapat dihapus karena masih digunakan oleh <?= $totalProd ?> produk"
                                                class="px-3 py-1.5 min-h-[36px] rounded-lg border border-gray-200 text-gray-400 text-xs font-semibold">
                                                Hapus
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
</div>

<!-- Modal Edit Kategori -->
<div id="modal-edit-kat" data-admin-modal role="dialog" aria-modal="true" aria-labelledby="modal-edit-kat-title"
    class="hidden fixed inset-0 z-50 bg-black/50 p-4 flex items-center justify-center">
    <div class="bg-white rounded-xl max-w-md w-full border border-gray-200 overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
            <h2 id="modal-edit-kat-title" class="text-base font-bold text-[#272727]">Ubah Nama Kategori</h2>
            <button type="button" onclick="closeAdminModal('modal-edit-kat')" aria-label="Tutup modal"
                class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100">
                <i class="ph ph-x text-lg" aria-hidden="true"></i>
            </button>
        </div>
        <form method="POST" action="kategori.php" class="p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= adminEsc(adminCsrfToken()) ?>" />
            <input type="hidden" name="action" value="update" />
            <input type="hidden" name="kategori_id" id="edit-kat-id" value="0" />
            <div>
                <label for="edit-kat-nama" class="block text-xs font-bold text-[#272727] mb-1.5">Nama Kategori</label>
                <input type="text" id="edit-kat-nama" name="nama_kategori" required minlength="2" maxlength="100"
                    class="w-full min-h-[44px] px-3.5 py-2 rounded-lg border border-gray-300 text-sm text-[#272727] focus:border-[#272727] focus:outline-none" />
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeAdminModal('modal-edit-kat')"
                    class="px-4 py-2 min-h-[40px] rounded-lg border border-gray-300 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                    Batal
                </button>
                <button type="submit"
                    class="px-4 py-2 min-h-[40px] rounded-lg bg-[#272727] text-white text-xs font-bold hover:bg-black">
                    Simpan Perubahan
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    function openEditKatModal(id, nama) {
        document.getElementById('edit-kat-id').value = id;
        document.getElementById('edit-kat-nama').value = nama;
        openAdminModal('modal-edit-kat');
    }
</script>

<?php renderAdminFooter(); ?>
