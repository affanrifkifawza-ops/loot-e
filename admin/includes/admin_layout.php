<?php
// admin/includes/admin_layout.php - Layout wrapper (sidebar, topbar, toast, modal konfirmasi) Admin Panel Loot-E

function renderAdminHeader(string $pageTitle, string $activeNav, string $pageSubtitle = ''): void
{
    global $adminUser, $adminSidebarCounts;

    $navItems = [
        [
            'key'   => 'dashboard',
            'label' => 'Dashboard',
            'href'  => 'index.php',
            'icon'  => 'ph-squares-four',
            'badge' => 0,
        ],
        [
            'key'   => 'pengguna',
            'label' => 'Pengguna & Verifikasi',
            'href'  => 'pengguna.php',
            'icon'  => 'ph-users',
            'badge' => (int)($adminSidebarCounts['verifikasi_pending'] ?? 0),
        ],
        [
            'key'   => 'kategori',
            'label' => 'Kategori',
            'href'  => 'kategori.php',
            'icon'  => 'ph-tag',
            'badge' => 0,
        ],
        [
            'key'   => 'produk',
            'label' => 'Moderasi Produk',
            'href'  => 'produk.php',
            'icon'  => 'ph-package',
            'badge' => 0,
        ],
        [
            'key'   => 'transaksi',
            'label' => 'Transaksi & Escrow',
            'href'  => 'transaksi.php',
            'icon'  => 'ph-wallet',
            'badge' => (int)($adminSidebarCounts['escrow_siap'] ?? 0),
        ],
        [
            'key'   => 'ulasan',
            'label' => 'Moderasi Ulasan',
            'href'  => 'ulasan.php',
            'icon'  => 'ph-chat-centered-text',
            'badge' => 0,
        ],
    ];

    $flash = popAdminFlash();
    $adminInitial = strtoupper(mb_substr((string)($adminUser['nama'] ?? 'A'), 0, 1));
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= adminEsc($pageTitle) ?> | Admin Loot-E</title>
    <link rel="icon" type="image/png" href="../assets/logo.png" />
    <link rel="apple-touch-icon" href="../assets/logo.png" />
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
    <script src="https://unpkg.com/@phosphor-icons/web" defer></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'sans-serif'],
                    },
                    colors: {
                        brand: {
                            yellow: '#FFC914',
                            dark: '#272727',
                            bg: '#F8F9FA',
                        },
                    },
                },
            },
        };
    </script>
    <style>
        a[href], button:not(:disabled), select:not(:disabled), summary, label[for] { cursor: pointer; }
        button:disabled, select:disabled { cursor: not-allowed; }
        :focus-visible { outline: 2px solid #FFC914; outline-offset: 2px; }
        .tabular-nums { font-variant-numeric: tabular-nums; }
    </style>
</head>
<body class="bg-[#F8F9FA] text-[#272727] font-sans antialiased min-h-screen">
    <!-- Backdrop Drawer Mobile -->
    <div id="admin-sidebar-backdrop"
        class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden"
        aria-hidden="true"></div>

    <div class="min-h-screen flex">
        <!-- Sidebar Admin -->
        <aside id="admin-sidebar"
            aria-label="Navigasi Panel Admin"
            class="fixed inset-y-0 left-0 z-50 w-64 bg-[#272727] text-white flex flex-col -translate-x-full lg:translate-x-0 lg:sticky lg:top-0 lg:h-screen transition-transform duration-200 shrink-0">
            <!-- Brand Header -->
            <div class="h-16 px-5 flex items-center justify-between border-b border-white/10">
                <a href="index.php" class="flex items-center gap-2.5 min-h-[44px]">
                    <img src="../assets/logo.png" alt="Logo Loot-E" width="32" height="32"
                        class="w-8 h-8 rounded-full object-cover border border-white/20 shrink-0" />
                    <div class="leading-tight">
                        <span class="font-extrabold text-base tracking-tight text-white">Loot-<span class="text-brand-yellow">E</span></span>
                        <span class="block text-[11px] font-semibold text-gray-300">Panel Admin</span>
                    </div>
                </a>
                <button type="button" id="admin-sidebar-close"
                    aria-label="Tutup menu navigasi"
                    class="lg:hidden w-10 h-10 inline-flex items-center justify-center rounded-lg text-gray-300 hover:bg-white/10 hover:text-white">
                    <i class="ph ph-x text-xl" aria-hidden="true"></i>
                </button>
            </div>

            <!-- Menu Utama -->
            <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-1">
                <?php foreach ($navItems as $item):
                    $isActive = ($activeNav === $item['key']);
                    $cls = $isActive
                        ? 'bg-brand-yellow text-[#272727] font-bold'
                        : 'text-gray-200 hover:bg-white/10 hover:text-white font-medium';
                ?>
                    <a href="<?= adminEsc($item['href']) ?>"
                        <?= $isActive ? 'aria-current="page"' : '' ?>
                        class="flex items-center justify-between gap-3 px-3.5 py-2.5 min-h-[44px] rounded-lg text-sm transition <?= $cls ?>">
                        <span class="flex items-center gap-3 min-w-0">
                            <i class="ph <?= adminEsc($item['icon']) ?> text-lg shrink-0" aria-hidden="true"></i>
                            <span class="truncate"><?= adminEsc($item['label']) ?></span>
                        </span>
                        <?php if ($item['badge'] > 0): ?>
                            <span class="px-2 py-0.5 text-[11px] font-bold rounded-full tabular-nums shrink-0 <?= $isActive ? 'bg-[#272727] text-brand-yellow' : 'bg-brand-yellow text-[#272727]' ?>">
                                <?= (int)$item['badge'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <!-- Footer Sidebar -->
            <div class="p-3 border-t border-white/10 space-y-1">
                <a href="../index.php"
                    class="flex items-center gap-3 px-3.5 py-2.5 min-h-[44px] rounded-lg text-sm font-medium text-gray-300 hover:bg-white/10 hover:text-white transition">
                    <i class="ph ph-storefront text-lg shrink-0" aria-hidden="true"></i>
                    <span>Lihat Etalase Publik</span>
                </a>
                <a href="../auth.php?action=logout"
                    class="flex items-center gap-3 px-3.5 py-2.5 min-h-[44px] rounded-lg text-sm font-medium text-red-300 hover:bg-red-500/15 hover:text-red-200 transition">
                    <i class="ph ph-sign-out text-lg shrink-0" aria-hidden="true"></i>
                    <span>Keluar</span>
                </a>
            </div>
        </aside>

        <!-- Konten Utama -->
        <div class="flex-1 min-w-0 flex flex-col">
            <!-- Topbar -->
            <header class="sticky top-0 z-30 bg-white border-b border-gray-200 px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
                <div class="flex items-center gap-3 min-w-0">
                    <button type="button" id="admin-sidebar-open"
                        aria-label="Buka menu navigasi"
                        aria-controls="admin-sidebar"
                        aria-expanded="false"
                        class="lg:hidden w-11 h-11 inline-flex items-center justify-center rounded-lg border border-gray-200 text-[#272727] hover:bg-gray-50 shrink-0">
                        <i class="ph ph-list text-xl" aria-hidden="true"></i>
                    </button>
                    <div class="min-w-0">
                        <h1 class="text-base sm:text-lg font-extrabold text-[#272727] tracking-tight truncate">
                            <?= adminEsc($pageTitle) ?>
                        </h1>
                        <?php if ($pageSubtitle !== ''): ?>
                            <p class="hidden sm:block text-xs text-gray-600 truncate"><?= adminEsc($pageSubtitle) ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="flex items-center gap-3 shrink-0">
                    <div class="hidden sm:block text-right leading-tight">
                        <p class="text-xs font-bold text-[#272727]"><?= adminEsc($adminUser['nama'] ?? 'Admin') ?></p>
                        <p class="text-[11px] text-gray-600"><?= adminEsc($adminUser['email'] ?? '') ?></p>
                    </div>
                    <div class="w-9 h-9 rounded-full bg-[#272727] text-brand-yellow font-bold text-sm flex items-center justify-center shrink-0"
                        aria-hidden="true">
                        <?= adminEsc($adminInitial) ?>
                    </div>
                </div>
            </header>

            <main class="flex-1 p-4 sm:p-6 lg:p-8 max-w-[1440px] w-full mx-auto">
                <?php if ($flash):
                    $isErr = ($flash['type'] ?? '') === 'error';
                    $bannerCls = $isErr
                        ? 'bg-red-50 border-red-200 text-red-800'
                        : 'bg-emerald-50 border-emerald-200 text-emerald-900';
                    $bannerIcon = $isErr ? 'ph-warning-circle text-red-600' : 'ph-check-circle text-emerald-600';
                ?>
                    <div role="alert" class="mb-6 px-4 py-3.5 rounded-lg border flex items-start justify-between gap-3 text-sm <?= $bannerCls ?>">
                        <div class="flex items-start gap-2.5 min-w-0">
                            <i class="ph <?= $bannerIcon ?> text-lg mt-0.5 shrink-0" aria-hidden="true"></i>
                            <p class="font-medium leading-relaxed"><?= adminEsc($flash['message'] ?? '') ?></p>
                        </div>
                        <button type="button" onclick="this.closest('[role=alert]').remove()"
                            aria-label="Tutup pemberitahuan"
                            class="w-7 h-7 inline-flex items-center justify-center rounded hover:bg-black/5 shrink-0">
                            <i class="ph ph-x text-base" aria-hidden="true"></i>
                        </button>
                    </div>
                <?php endif; ?>
    <?php
}

function renderAdminFooter(): void
{
    ?>
            </main>
            <footer class="px-4 sm:px-6 lg:px-8 py-4 border-t border-gray-200 bg-white text-xs text-gray-600 flex flex-col sm:flex-row items-center justify-between gap-2">
                <span>&copy; <?= date('Y') ?> Loot-E Electronics Marketplace. Panel Administrasi.</span>
                <span>Semua data tampil langsung dari database lokal.</span>
            </footer>
        </div>
    </div>

    <script>
        (() => {
            const sidebar = document.getElementById('admin-sidebar');
            const backdrop = document.getElementById('admin-sidebar-backdrop');
            const openBtn = document.getElementById('admin-sidebar-open');
            const closeBtn = document.getElementById('admin-sidebar-close');

            function setDrawer(open) {
                if (!sidebar || !backdrop) return;
                sidebar.classList.toggle('-translate-x-full', !open);
                backdrop.classList.toggle('hidden', !open);
                if (openBtn) openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            }

            if (openBtn) openBtn.addEventListener('click', () => setDrawer(true));
            if (closeBtn) closeBtn.addEventListener('click', () => setDrawer(false));
            if (backdrop) backdrop.addEventListener('click', () => setDrawer(false));

            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    setDrawer(false);
                    document.querySelectorAll('[data-admin-modal]:not(.hidden)').forEach((modal) => {
                        modal.classList.add('hidden');
                        document.body.classList.remove('overflow-hidden');
                    });
                }
            });
        })();

        function openAdminModal(id) {
            const el = document.getElementById(id);
            if (!el) return;
            el.classList.remove('hidden');
            document.body.classList.add('overflow-hidden');
            const firstInput = el.querySelector('input:not([type=hidden]), textarea, select, button[type=submit]');
            if (firstInput) setTimeout(() => firstInput.focus(), 30);
        }

        function closeAdminModal(id) {
            const el = document.getElementById(id);
            if (!el) return;
            el.classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
        }
    </script>
</body>
</html>
    <?php
}
