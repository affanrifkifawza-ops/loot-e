<?php
// Navbar utama untuk halaman aplikasi (setelah login)
// Desktop (>= 768px): Floating Pill melayang di tengah, mengecil jadi kapsul logo saat scroll, melebar saat hover/fokus.
// Mobile (< 768px): Sticky penuh agar nyaman tanpa hover.
// Halaman dengan hero full-bleed (index.php, categories.php) dapat mengatur $navOverlayHero = true sebelum require_once.
$_navUser        = $currentUser ?? null;
$_navIsAdmin     = $_navUser && (($_navUser['peran'] ?? 'user') === 'admin');
$_navSearchValue = htmlspecialchars($navSearchQuery ?? '', ENT_QUOTES, 'UTF-8');
$_navInitials    = $_navUser ? htmlspecialchars(strtoupper(substr($_navUser['nama'], 0, 2)), ENT_QUOTES, 'UTF-8') : '';
$_navName        = $_navUser ? htmlspecialchars($_navUser['nama'], ENT_QUOTES, 'UTF-8') : '';
$_navFotoProfil  = ($_navUser && function_exists('resolveFotoProfil'))
    ? resolveFotoProfil($_navUser['foto_profil'] ?? ($_SESSION['foto_profil'] ?? null))
    : null;
$_navOverlayHero = !empty($navOverlayHero);

// Data Pop-up Notifikasi (terpadu dari DB, selaras dengan notifikasi_page.php)
$_navNotifItems       = [];
$_navNotifUnreadCount = 0;
$_navNotifTotal       = 0;

if ($_navUser && !$_navIsAdmin && function_exists('getDbConnection') && function_exists('ambilDaftarNotifikasiUser')) {
    try {
        $_navNotifDb = getDbConnection();
        if ($_navNotifDb instanceof PDO) {
            $_allNavNotifs = ambilDaftarNotifikasiUser($_navNotifDb, $_navUser, 10);
            $_navNotifTotal = count($_allNavNotifs);
            foreach ($_allNavNotifs as $_nItem) {
                if (!empty($_nItem['is_unread'])) {
                    $_navNotifUnreadCount++;
                }
            }
            $_navNotifItems = array_slice($_allNavNotifs, 0, 8);
        }
    } catch (Throwable $e) {
    }
}
$_navNotifInitialIds = array_map(static fn(array $n): string => (string)$n['id'], $_navNotifItems);
$_navNotifLatestTs   = !empty($_navNotifItems) ? max(array_map(static fn(array $n): int => (int)($n['sort_ts'] ?? 0), $_navNotifItems)) : 0;
?>
<style>
    .loote-scroll-progress {
        transform-origin: left center;
        transform: scaleX(0);
        will-change: transform;
    }

    @media (min-width: 768px) {
        .loote-floating-pill {
            width: min(calc(100vw - 2rem), 820px);
            padding: 6px 14px;
            transition: width 360ms cubic-bezier(0.22, 1, 0.36, 1),
                padding 320ms cubic-bezier(0.22, 1, 0.36, 1),
                border-color 260ms ease,
                box-shadow 260ms ease;
        }

        .loote-nav-collapsible {
            max-width: 700px;
            opacity: 1;
            margin-left: 18px;
            overflow: hidden;
            transition: max-width 340ms cubic-bezier(0.22, 1, 0.36, 1),
                opacity 220ms ease 90ms,
                margin-left 300ms ease;
        }

        .loote-floating-pill.is-compact {
            width: 146px;
            padding: 6px 14px;
            border-color: rgba(255, 201, 20, 0.38);
            box-shadow: 0 12px 28px -8px rgba(0, 0, 0, 0.5);
        }

        .loote-floating-pill.is-compact .loote-nav-collapsible {
            max-width: 0;
            opacity: 0;
            margin-left: 0;
            pointer-events: none;
            transition: max-width 300ms cubic-bezier(0.22, 1, 0.36, 1),
                opacity 110ms ease,
                margin-left 260ms ease;
        }

        .loote-floating-pill.is-compact:hover,
        .loote-floating-pill.is-compact:focus-within,
        .loote-floating-pill.is-compact.is-menu-open {
            width: min(calc(100vw - 2rem), 820px);
            padding: 6px 14px;
            border-color: rgba(255, 255, 255, 0.22);
        }

        .loote-floating-pill.is-compact:hover .loote-nav-collapsible,
        .loote-floating-pill.is-compact:focus-within .loote-nav-collapsible,
        .loote-floating-pill.is-compact.is-menu-open .loote-nav-collapsible {
            max-width: 700px;
            opacity: 1;
            margin-left: 18px;
            pointer-events: auto;
            transition: max-width 360ms cubic-bezier(0.22, 1, 0.36, 1),
                opacity 220ms ease 100ms,
                margin-left 300ms ease;
        }
    }

    @keyframes loote-bell-ring {

        0%,
        100% {
            transform: rotate(0deg);
        }

        18% {
            transform: rotate(15deg);
        }

        36% {
            transform: rotate(-13deg);
        }

        54% {
            transform: rotate(9deg);
        }

        72% {
            transform: rotate(-6deg);
        }

        88% {
            transform: rotate(3deg);
        }
    }

    @keyframes loote-badge-pop {
        0% {
            transform: scale(0.65);
        }

        55% {
            transform: scale(1.22);
        }

        100% {
            transform: scale(1);
        }
    }

    .loote-bell-ringing {
        animation: loote-bell-ring 560ms ease-in-out 1;
        transform-origin: top center;
    }

    .loote-badge-popping {
        animation: loote-badge-pop 380ms cubic-bezier(0.22, 1, 0.36, 1) 1;
    }

    @media (prefers-reduced-motion: reduce) {

        .loote-floating-pill,
        .loote-nav-collapsible,
        .loote-scroll-progress {
            transition-duration: 0.01ms !important;
        }

        .loote-bell-ringing,
        .loote-badge-popping {
            animation: none !important;
        }
    }

    #loote-floating-nav [data-nav-tip]:focus-visible {
        outline: 2px solid #facc15;
        outline-offset: -2px
    }

    #loote-floating-nav [data-nav-tip]:is(:hover, [aria-current="page"]) {
        color: #facc15
    }

    #loote-nav-tip {
        position: fixed;
        z-index: 65;
        top: 0;
        left: 0;
        padding: 5px 9px;
        border-radius: 4px;
        background: #373737;
        color: #fffdfb;
        font: 600 12px/1.4 "Plus Jakarta Sans", sans-serif;
        white-space: nowrap;
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        transform: translate(-50%, -3px);
        transition: opacity .16s ease, transform .16s ease, visibility 0s .16s
    }

    #loote-nav-tip[aria-hidden=false] {
        opacity: 1;
        visibility: visible;
        transform: translate(-50%, 0);
        pointer-events: auto;
        transition-delay: 0s
    }

    #loote-nav-tip::before {
        content: "";
        position: absolute;
        bottom: 100%;
        left: 0;
        right: 0;
        height: 8px
    }

    #loote-nav-tip::after {
        content: "";
        position: absolute;
        bottom: 100%;
        left: 50%;
        border: 4px solid transparent;
        border-bottom-color: #373737;
        margin-left: -4px
    }

    @media(prefers-reduced-motion:reduce) {
        #loote-nav-tip {
            transition: none;
            transform: translateX(-50%)
        }
    }
</style>

<header class="sticky top-0 z-50 md:fixed md:top-3.5 md:left-0 md:right-0 md:flex md:justify-center md:px-4 md:pointer-events-none">
    <nav id="loote-floating-nav" aria-label="Navigasi Utama"
        class="loote-floating-pill relative bg-brand-dark text-white shadow-md md:pointer-events-auto md:bg-[#272727]/95 md:backdrop-blur-md md:rounded-full md:border md:border-white/15 md:shadow-[0_14px_34px_-10px_rgba(0,0,0,0.45)]">
        <div class="py-2.5 px-4 sm:px-6 md:p-0 flex items-center justify-between md:min-h-[40px]">
            <!-- Logo (selalu tampil, menjadi isi utama kapsul saat scroll di desktop) -->
            <a href="<?= $_navUser ? 'index.php' : 'landingpage.php' ?>" class="flex items-center gap-2 shrink-0 py-0.5">
                <img src="assets/logo.png" alt="Logo Loot-E" width="32" height="32" class="h-8 w-8 rounded-full object-cover shadow-sm shrink-0" />
                <span class="font-bold text-lg sm:text-xl md:text-lg tracking-wide whitespace-nowrap">Loot-<span class="text-brand-yellow">E</span></span>
            </a>

            <!-- Konten Tengah & Kanan (menyusut saat scroll di desktop, melebar saat hover/fokus) -->
            <div class="loote-nav-collapsible flex items-center justify-end md:gap-3 flex-1 min-w-0">
                <!-- Search Bar (Desktop) -->
                <form action="search.php" method="GET"
                    onsubmit="if(!this.q.value.trim()){ this.q.focus(); return false; }"
                    class="hidden md:block relative flex-1 max-w-[490px] md:mx-auto">
                    <label for="navbar-search-desktop" class="sr-only">Cari barang atau kategori</label>
                    <input type="text" id="navbar-search-desktop" name="q" required value="<?= $_navSearchValue ?>"
                        placeholder="Cari barang atau kategori..."
                        class="w-full bg-white/95 border border-gray-300 rounded-full pl-4 pr-10 py-1.5 text-xs sm:text-sm text-gray-800 placeholder-gray-500 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/40 transition" />
                    <button type="submit"
                        class="absolute right-1 top-1/2 -translate-y-1/2 w-7 h-7 rounded-full bg-brand-yellow text-[#272727] flex items-center justify-center hover:brightness-95 transition shadow-xs cursor-pointer"
                        aria-label="Cari produk">
                        <i class="ph-bold ph-arrow-right text-xs" aria-hidden="true"></i>
                    </button>
                </form>

                <!-- Aksi Kanan: Ikon + Trigger Profil -->
                <div class="flex items-center gap-1 sm:gap-1.5 md:gap-1 shrink-0">
                    <?php if ($_navUser && $_navIsAdmin): ?>
                        <a href="admin/index.php"
                            class="inline-flex items-center gap-1.5 text-xs bg-brand-yellow text-[#272727] px-3.5 py-2 rounded-full font-bold hover:brightness-95 transition shadow-sm whitespace-nowrap">
                            <i class="ph-bold ph-shield-check text-sm" aria-hidden="true"></i>
                            <span>Panel Admin</span>
                        </a>
                        <!-- Trigger Dropdown Profil Admin -->
                        <div class="md:border-l md:border-gray-600/80 md:pl-2 md:ml-1 shrink-0" id="navbar-profile-wrapper">
                            <button type="button" id="navbar-profile-toggle" data-nav-tip="Akun Admin" aria-label="Akun Admin"
                                class="flex items-center gap-1 text-gray-300 rounded-full p-0.5 md:px-1.5 md:py-1 hover:bg-white/10 transition focus:outline-none cursor-pointer"
                                aria-expanded="false" aria-haspopup="true" aria-controls="navbar-profile-menu">
                                <div class="w-8 h-8 rounded-full bg-brand-yellow text-brand-dark flex items-center justify-center font-semibold text-xs uppercase shadow-sm shrink-0 overflow-hidden">
                                    <?= $_navInitials ?>
                                </div>
                                <i id="navbar-profile-caret" class="ph ph-caret-down text-xs text-current transition-transform duration-150" aria-hidden="true"></i>
                            </button>
                        </div>
                    <?php elseif ($_navUser): ?>
                        <!-- Trigger Pop-up Notifikasi -->
                        <div class="shrink-0" id="navbar-notif-wrapper">
                            <button type="button" id="navbar-notif-toggle"
                                class="relative flex items-center justify-center w-10 h-10 md:w-9 md:h-9 rounded-full hover:bg-white/10 text-gray-300 hover:text-brand-yellow transition cursor-pointer shrink-0"
                                data-nav-tip="Notifikasi" aria-label="Notifikasi<?= $_navNotifUnreadCount > 0 ? ' (' . $_navNotifUnreadCount . ' belum dibaca)' : '' ?>" aria-expanded="false" aria-haspopup="true" aria-controls="navbar-notif-menu">
                                <i id="navbar-notif-bell-icon" class="ph ph-bell text-xl md:text-[19px]" aria-hidden="true"></i>
                                <span id="navbar-notif-badge"
                                    class="<?= $_navNotifUnreadCount > 0 ? '' : 'hidden ' ?>absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-brand-yellow text-[#272727] border-2 border-[#272727] text-[10px] font-extrabold leading-none inline-flex items-center justify-center pointer-events-none">
                                    <?= $_navNotifUnreadCount > 99 ? '99+' : $_navNotifUnreadCount ?>
                                </span>
                            </button>
                            <span id="navbar-notif-live-region" class="sr-only" aria-live="polite"></span>
                        </div>
                        <a href="pc-checker.php" aria-label="Anti-Bottleneck" data-nav-tip="Anti-Bottleneck" <?= ($navActivePage ?? '') === 'pc-checker' ? 'aria-current="page"' : '' ?>
                            class="flex items-center justify-center w-10 h-10 md:w-9 md:h-9 shrink-0 transition rounded-full hover:bg-white/10 hover:text-brand-yellow <?= ($navActivePage ?? '') === 'pc-checker' ? 'text-brand-yellow' : 'text-gray-300' ?>">
                            <i class="ph ph-cpu text-xl md:text-[19px]" aria-hidden="true"></i>
                        </a>
                        <a href="cart.php"
                            class="flex items-center justify-center w-10 h-10 md:w-9 md:h-9 rounded-full hover:bg-white/10 <?= ($navActivePage ?? '') === 'cart' ? 'text-brand-yellow' : 'text-gray-300 hover:text-brand-yellow' ?> transition shrink-0"
                            data-nav-tip="Keranjang" aria-label="Keranjang belanja">
                            <i class="ph ph-shopping-cart text-xl md:text-[19px]" aria-hidden="true"></i>
                        </a>

                        <!-- Trigger Dropdown Profil User -->
                        <div class="md:border-l md:border-gray-600/80 md:pl-2 md:ml-1 shrink-0" id="navbar-profile-wrapper">
                            <button type="button" id="navbar-profile-toggle" data-nav-tip="Profil Saya" aria-label="Profil Saya"
                                class="flex items-center gap-1 text-gray-300 rounded-full p-0.5 md:px-1.5 md:py-1 hover:bg-white/10 transition focus:outline-none cursor-pointer"
                                aria-expanded="false" aria-haspopup="true" aria-controls="navbar-profile-menu">
                                <div class="w-8 h-8 rounded-full bg-brand-yellow text-brand-dark flex items-center justify-center font-semibold text-xs uppercase shadow-sm shrink-0 overflow-hidden">
                                    <?php if ($_navFotoProfil !== null): ?>
                                        <img src="<?= htmlspecialchars($_navFotoProfil, ENT_QUOTES, 'UTF-8') ?>"
                                            alt="Foto profil <?= $_navName ?>"
                                            class="w-full h-full object-cover" />
                                    <?php else: ?>
                                        <?= $_navInitials ?>
                                    <?php endif; ?>
                                </div>
                                <i id="navbar-profile-caret" class="ph ph-caret-down text-xs text-current transition-transform duration-150" aria-hidden="true"></i>
                            </button>
                        </div>
                    <?php else: ?>
                        <a href="login.php"
                            class="text-xs bg-brand-yellow text-brand-dark px-3.5 py-2 rounded-full font-semibold hover:brightness-95 transition shadow-sm whitespace-nowrap">
                            Login
                        </a>
                        <a href="register.php"
                            class="text-xs border border-gray-500 text-gray-200 hover:border-brand-yellow hover:text-brand-yellow px-3.5 py-2 rounded-full font-medium transition whitespace-nowrap">
                            Register
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Search Bar Baris Kedua (Mobile < 768px) -->
        <div class="md:hidden px-4 pb-3">
            <form action="search.php" method="GET"
                onsubmit="if(!this.q.value.trim()){ this.q.focus(); return false; }"
                class="relative w-full">
                <label for="navbar-search-mobile" class="sr-only">Cari barang atau kategori</label>
                <input type="text" id="navbar-search-mobile" name="q" required value="<?= $_navSearchValue ?>"
                    placeholder="Cari barang atau kategori..."
                    class="w-full bg-white border border-gray-300 rounded-full pl-4 pr-12 py-2 text-sm text-gray-800 placeholder-gray-500 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/40 transition" />
                <button type="submit"
                    class="absolute right-1 top-1/2 -translate-y-1/2 w-8 h-8 rounded-full bg-brand-yellow text-[#272727] flex items-center justify-center hover:brightness-95 transition shadow-xs cursor-pointer"
                    aria-label="Cari produk">
                    <i class="ph-bold ph-arrow-right text-xs" aria-hidden="true"></i>
                </button>
            </form>
        </div>

        <?php if ($_navUser): ?>
            <!-- Pop-up Notifikasi (clean, selaras dengan notifikasi_page.php) -->
            <div id="navbar-notif-menu"
                data-user-id="<?= (int)$_navUser['id'] ?>"
                data-initial-unread="<?= (int)$_navNotifUnreadCount ?>"
                data-initial-latest-ts="<?= (int)$_navNotifLatestTs ?>"
                data-initial-ids="<?= htmlspecialchars(json_encode($_navNotifInitialIds), ENT_QUOTES, 'UTF-8') ?>"
                class="hidden fixed inset-x-3 top-16 sm:inset-auto sm:absolute sm:right-4 md:right-3 sm:top-full sm:mt-2 sm:w-[420px] bg-white text-gray-800 rounded-lg shadow-2xl border border-gray-200 overflow-hidden z-50"
                role="dialog" aria-label="Daftar Notifikasi">

                <!-- Header Modal -->
                <div class="px-4 py-3.5 bg-white border-b border-gray-200 flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2 min-w-0">
                        <h2 class="text-base font-extrabold text-[#272727] tracking-tight">Notifikasi</h2>
                        <span id="navbar-notif-header-count"
                            class="<?= $_navNotifUnreadCount > 0 ? '' : 'hidden ' ?>bg-[#FEF3C7] text-[#B45309] text-[11px] font-bold px-2 py-0.5 rounded-[3px] leading-tight whitespace-nowrap">
                            <?= $_navNotifUnreadCount ?> baru
                        </span>
                    </div>
                    <a href="notifikasi_page.php"
                        class="text-xs font-bold text-[#272727] hover:text-[#B45309] underline-offset-2 hover:underline transition whitespace-nowrap shrink-0">
                        Lihat Semua
                    </a>
                </div>

                <!-- Isi Scrollable Modal -->
                <div id="navbar-notif-body" class="max-h-[68vh] overflow-y-auto bg-[#E6E6E6] p-2.5">
                    <!-- State: Loading -->
                    <div id="navbar-notif-loading" class="hidden bg-white px-5 py-10 text-center">
                        <div class="w-10 h-10 rounded-full bg-[#F4F4F4] flex items-center justify-center mx-auto mb-2.5">
                            <i class="ph ph-spinner-gap text-xl text-[#272727] animate-spin" aria-hidden="true"></i>
                        </div>
                        <p class="text-xs font-semibold text-[#272727]">Memuat notifikasi...</p>
                    </div>

                    <!-- State: Error -->
                    <div id="navbar-notif-error" class="hidden bg-white px-5 py-8 text-center">
                        <div class="w-11 h-11 rounded-full bg-red-50 flex items-center justify-center mx-auto mb-2.5">
                            <i class="ph ph-warning-circle text-xl text-red-600" aria-hidden="true"></i>
                        </div>
                        <p class="text-xs font-bold text-[#272727]">Gagal memuat pembaruan notifikasi</p>
                        <p class="text-[11px] text-gray-500 mt-1">Periksa koneksi kamu lalu coba muat ulang.</p>
                        <button type="button" id="navbar-notif-retry"
                            class="mt-3 bg-[#272727] hover:bg-black text-white text-xs font-semibold px-3.5 py-2 rounded-[2px] transition cursor-pointer">
                            Coba Lagi
                        </button>
                    </div>

                    <!-- Daftar Kartu Notifikasi -->
                    <div id="navbar-notif-list" class="space-y-2">
                        <?php if (empty($_navNotifItems)): ?>
                            <div class="bg-white px-5 py-10 text-center">
                                <div class="w-12 h-12 rounded-full bg-[#F4F4F4] flex items-center justify-center mx-auto mb-3">
                                    <i class="ph ph-bell-slash text-xl text-[#374151]" aria-hidden="true"></i>
                                </div>
                                <h3 class="text-sm font-bold text-[#272727]">Belum Ada Notifikasi</h3>
                                <p class="text-xs text-gray-500 mt-1 max-w-[260px] mx-auto leading-relaxed">
                                    Pembaruan negosiasi, barter, transaksi, dan pengiriman kamu akan tampil di sini.
                                </p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($_navNotifItems as $_notif): ?>
                                <?php
                                $_isUnread = !empty($_notif['is_unread']);
                                $_cardBg   = $_isUnread ? 'bg-[#FEF9E7]' : 'bg-white';
                                $_badgeCls = ($_notif['badge_variant'] ?? 'neutral') === 'amber'
                                    ? 'bg-[#FEF3C7] text-[#B45309]'
                                    : 'bg-[#F3F4F6] text-[#4B5563]';
                                $_iconCls  = !empty($_notif['thumb_icon']) ? $_notif['thumb_icon'] : 'ph-package';
                                $_hasFoto  = !empty($_notif['foto']);
                                $_href     = (string)($_notif['detail_href'] ?? 'notifikasi_page.php');
                                ?>
                                <article class="<?= $_cardBg ?> px-3.5 py-3 transition-colors"
                                    data-notif-id="<?= htmlspecialchars((string)$_notif['id'], ENT_QUOTES, 'UTF-8') ?>">
                                    <div class="flex items-start gap-2.5 min-w-0">
                                        <?php if ($_isUnread): ?>
                                            <span class="w-2 h-2 rounded-full bg-[#FFC914] shrink-0 mt-2" aria-label="Belum dibaca"></span>
                                        <?php endif; ?>

                                        <!-- Thumbnail Produk / Ikon -->
                                        <div class="w-12 h-12 bg-[#F4F4F4] border border-gray-200/70 shrink-0 overflow-hidden flex items-center justify-center">
                                            <?php if ($_hasFoto): ?>
                                                <img src="<?= htmlspecialchars($_notif['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                    alt="<?= htmlspecialchars($_notif['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                    width="48" height="48"
                                                    class="w-full h-full object-cover" />
                                            <?php else: ?>
                                                <i class="ph <?= htmlspecialchars($_iconCls, ENT_QUOTES, 'UTF-8') ?> text-xl text-[#374151]" aria-hidden="true"></i>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Detail Informasi -->
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center gap-1.5">
                                                <span class="<?= $_badgeCls ?> text-[11px] font-semibold px-2 py-0.5 rounded-[3px] leading-tight">
                                                    <?= htmlspecialchars($_notif['badge_label'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                                <span class="text-[11px] text-gray-500 font-medium">
                                                    <?= htmlspecialchars($_notif['subtitle'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                            </div>

                                            <h3 class="text-[13px] font-bold text-[#272727] mt-1 leading-snug">
                                                <?= htmlspecialchars($_notif['title'], ENT_QUOTES, 'UTF-8') ?>
                                            </h3>

                                            <?php if (!empty($_notif['meta_highlight'])): ?>
                                                <p class="text-xs text-gray-600 mt-1 flex items-center gap-1 flex-wrap leading-relaxed">
                                                    <?php if (!empty($_notif['meta_icon'])): ?>
                                                        <i class="ph <?= htmlspecialchars($_notif['meta_icon'], ENT_QUOTES, 'UTF-8') ?> text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                                    <?php endif; ?>
                                                    <span><?= htmlspecialchars($_notif['meta_prefix'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    <strong class="font-bold text-[#272727]"><?= htmlspecialchars($_notif['meta_highlight'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                </p>
                                            <?php endif; ?>

                                            <?php if (!empty($_notif['desc'])): ?>
                                                <p class="text-xs text-gray-600 mt-1 leading-relaxed">
                                                    <?= htmlspecialchars($_notif['desc'], ENT_QUOTES, 'UTF-8') ?>
                                                </p>
                                            <?php endif; ?>

                                            <div class="mt-2 pt-2 border-t border-black/5 flex items-center justify-between gap-2">
                                                <p class="text-[11px] text-gray-500 flex items-center gap-1 min-w-0 truncate">
                                                    <i class="ph ph-clock text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                                    <span class="truncate"><?= htmlspecialchars($_notif['time'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </p>
                                                <a href="<?= htmlspecialchars($_href, ENT_QUOTES, 'UTF-8') ?>"
                                                    class="inline-flex items-center gap-1 text-xs font-bold text-[#272727] hover:text-[#B45309] transition whitespace-nowrap shrink-0 py-0.5">
                                                    <span>Lihat Detail</span>
                                                    <i class="ph ph-caret-right text-xs" aria-hidden="true"></i>
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Footer Modal -->
                <div id="navbar-notif-footer" class="<?= empty($_navNotifItems) ? 'hidden ' : '' ?>px-4 py-2.5 bg-white border-t border-gray-200 text-center">
                    <a href="notifikasi_page.php"
                        class="inline-flex items-center justify-center gap-1.5 w-full py-1.5 text-xs font-bold text-[#272727] hover:text-[#B45309] transition">
                        <span>Buka Halaman Notifikasi</span>
                        <i class="ph ph-arrow-right text-xs" aria-hidden="true"></i>
                    </a>
                </div>
            </div>

            <!-- Menu Dropdown Profil (berada di luar .loote-nav-collapsible agar tidak terpotong overflow) -->
            <div id="navbar-profile-menu"
                class="hidden absolute right-4 md:right-3 top-full mt-2 w-56 bg-white text-gray-800 rounded-xl shadow-xl border border-gray-100 p-1.5 z-50"
                role="menu" aria-labelledby="navbar-profile-toggle">
                <?php if ($_navIsAdmin): ?>
                    <div class="px-2.5 py-2">
                        <p class="text-xs font-bold text-gray-900 truncate"><?= $_navName ?></p>
                        <p class="text-[11px] text-gray-500">Administrator Loot-E</p>
                    </div>
                    <div class="border-t border-gray-100 my-1.5"></div>
                    <a href="admin/index.php" role="menuitem"
                        class="w-full text-left px-2.5 py-2 rounded-lg text-xs font-semibold text-gray-800 hover:bg-gray-50 flex items-center gap-2.5 transition">
                        <i class="ph ph-squares-four text-base text-gray-600" aria-hidden="true"></i>
                        Buka Panel Admin
                    </a>
                    <div class="border-t border-gray-100 my-1.5"></div>
                    <a href="auth.php?action=logout" role="menuitem"
                        class="w-full px-2.5 py-2 rounded-lg text-xs font-semibold text-red-600 hover:bg-red-50 flex items-center gap-2.5 transition">
                        <i class="ph ph-sign-out text-base" aria-hidden="true"></i>
                        Keluar
                    </a>
                <?php else: ?>
                    <a href="profile.php" role="menuitem"
                        class="w-full flex items-center gap-2.5 px-2.5 py-2 rounded-lg hover:bg-gray-50 transition text-left group">
                        <div class="w-8 h-8 rounded-full bg-brand-yellow text-brand-dark flex items-center justify-center font-semibold text-xs uppercase shrink-0 overflow-hidden">
                            <?php if ($_navFotoProfil !== null): ?>
                                <img src="<?= htmlspecialchars($_navFotoProfil, ENT_QUOTES, 'UTF-8') ?>"
                                    alt="Foto profil <?= $_navName ?>"
                                    class="w-full h-full object-cover" />
                            <?php else: ?>
                                <?= $_navInitials ?>
                            <?php endif; ?>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-semibold text-gray-900 truncate"><?= $_navName ?></p>
                            <p class="text-[11px] text-gray-500 group-hover:text-gray-700 transition">Lihat profil</p>
                        </div>
                        <i class="ph ph-caret-right text-xs text-gray-400 group-hover:text-gray-700 group-hover:translate-x-0.5 transition shrink-0" aria-hidden="true"></i>
                    </a>

                    <div class="border-t border-gray-100 my-1.5"></div>

                    <a href="dashboard_seller.php" role="menuitem"
                        class="w-full text-left px-2.5 py-2 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-50 flex items-center gap-2.5 transition">
                        <i class="ph ph-storefront text-base text-gray-500" aria-hidden="true"></i>
                        Toko Saya
                    </a>
                    <a href="pesanan.php" role="menuitem"
                        class="w-full text-left px-2.5 py-2 rounded-lg text-xs font-medium text-gray-700 hover:bg-gray-50 flex items-center gap-2.5 transition">
                        <i class="ph ph-receipt text-base text-gray-500" aria-hidden="true"></i>
                        Pesanan Saya
                    </a>

                    <div class="border-t border-gray-100 my-1.5"></div>

                    <a href="auth.php?action=logout" role="menuitem"
                        class="w-full px-2.5 py-2 rounded-lg text-xs font-semibold text-red-600 hover:bg-red-50 flex items-center gap-2.5 transition">
                        <i class="ph ph-sign-out text-base" aria-hidden="true"></i>
                        Keluar
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Garis Progress Scroll Tipis -->
        <div class="pointer-events-none absolute bottom-0 left-0 right-0 md:left-6 md:right-6 h-[2px] bg-white/10 overflow-hidden md:rounded-full" aria-hidden="true">
            <div id="loote-scroll-progress-bar" class="loote-scroll-progress h-full w-full bg-brand-yellow"></div>
        </div>
    </nav>
</header>

<?php if (!$_navOverlayHero): ?>
    <!-- Spacer otomatis pada desktop agar konten halaman non-hero tidak tertutup floating pill -->
    <div class="hidden md:block h-[76px] shrink-0" aria-hidden="true"></div>
<?php endif; ?>

<script>
    (function() {
        const nav = document.getElementById('loote-floating-nav');
        const progressBar = document.getElementById('loote-scroll-progress-bar');
        const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        const profileToggle = document.getElementById('navbar-profile-toggle');
        const profileMenu = document.getElementById('navbar-profile-menu');
        const profileCaret = document.getElementById('navbar-profile-caret');

        const notifToggle = document.getElementById('navbar-notif-toggle');
        const notifMenu = document.getElementById('navbar-notif-menu');
        const notifBellIcon = document.getElementById('navbar-notif-bell-icon');
        const notifBadge = document.getElementById('navbar-notif-badge');
        const notifHeaderCount = document.getElementById('navbar-notif-header-count');
        const notifLiveRegion = document.getElementById('navbar-notif-live-region');
        const notifList = document.getElementById('navbar-notif-list');
        const notifLoading = document.getElementById('navbar-notif-loading');
        const notifError = document.getElementById('navbar-notif-error');
        const notifRetryBtn = document.getElementById('navbar-notif-retry');
        const notifFooter = document.getElementById('navbar-notif-footer');

        function syncMenuOpenState() {
            if (!nav) return;
            const profileOpen = Boolean(profileMenu && !profileMenu.classList.contains('hidden'));
            const notifOpen = Boolean(notifMenu && !notifMenu.classList.contains('hidden'));
            nav.classList.toggle('is-menu-open', profileOpen || notifOpen);
        }

        function closeProfileMenu() {
            if (!profileMenu || !profileToggle) return;
            profileMenu.classList.add('hidden');
            profileToggle.setAttribute('aria-expanded', 'false');
            if (profileCaret) profileCaret.classList.remove('rotate-180');
            syncMenuOpenState();
        }

        function closeNotifMenu() {
            if (!notifMenu || !notifToggle) return;
            notifMenu.classList.add('hidden');
            notifToggle.setAttribute('aria-expanded', 'false');
            notifToggle.classList.remove('text-brand-yellow');
            notifToggle.classList.add('text-gray-300');
            syncMenuOpenState();
        }

        function escapeHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function safeIconClass(icon) {
            return /^ph-[a-z0-9-]+$/i.test(String(icon || '')) ? String(icon) : 'ph-package';
        }

        const notifState = {
            userId: notifMenu ? Number(notifMenu.dataset.userId || 0) : 0,
            unreadCount: notifMenu ? Number(notifMenu.dataset.initialUnread || 0) : 0,
            latestTs: notifMenu ? Number(notifMenu.dataset.initialLatestTs || 0) : 0,
            knownIds: new Set(),
            sessionNewIds: new Set(),
            fetching: false
        };

        const seenStorageKey = notifState.userId > 0 ? ('loote_notif_seen_ts_' + notifState.userId) : '';

        function readLastSeenTs() {
            if (!seenStorageKey) return notifState.latestTs;
            try {
                const raw = localStorage.getItem(seenStorageKey);
                if (raw === null) {
                    localStorage.setItem(seenStorageKey, String(notifState.latestTs));
                    return notifState.latestTs;
                }
                const parsed = Number(raw);
                return Number.isFinite(parsed) ? parsed : notifState.latestTs;
            } catch (e) {
                return notifState.latestTs;
            }
        }

        function writeLastSeenTs(ts) {
            if (!seenStorageKey) return;
            try {
                localStorage.setItem(seenStorageKey, String(Math.max(0, Number(ts) || 0)));
            } catch (e) {}
        }
        let lastSeenTs = readLastSeenTs();

        if (notifMenu && notifMenu.dataset.initialIds) {
            try {
                const parsed = JSON.parse(notifMenu.dataset.initialIds);
                if (Array.isArray(parsed)) {
                    parsed.forEach(function(id) {
                        notifState.knownIds.add(String(id));
                    });
                }
            } catch (e) {}
        }

        // Jika ada notifikasi baru yang masuk saat pindah halaman (sort_ts > lastSeenTs), tampilkan di lencana
        if (notifState.latestTs > lastSeenTs) {
            setBadgeCount(Math.max(notifState.unreadCount, 1), true);
        }

        function setBadgeCount(count, animateArrival) {
            const safeCount = Math.max(0, Number(count) || 0);
            if (notifBadge) {
                if (safeCount > 0) {
                    notifBadge.textContent = safeCount > 99 ? '99+' : String(safeCount);
                    notifBadge.classList.remove('hidden');
                } else {
                    notifBadge.textContent = '0';
                    notifBadge.classList.add('hidden');
                }
            }
            if (notifHeaderCount) {
                if (safeCount > 0) {
                    notifHeaderCount.textContent = safeCount + ' baru';
                    notifHeaderCount.classList.remove('hidden');
                } else {
                    notifHeaderCount.classList.add('hidden');
                }
            }
            if (notifToggle) {
                notifToggle.setAttribute(
                    'aria-label',
                    safeCount > 0 ? ('Notifikasi (' + safeCount + ' belum dibaca)') : 'Notifikasi'
                );
            }
            if (animateArrival && !reducedMotion) {
                if (notifBellIcon) {
                    notifBellIcon.classList.remove('loote-bell-ringing');
                    void notifBellIcon.offsetWidth;
                    notifBellIcon.classList.add('loote-bell-ringing');
                }
                if (notifBadge && safeCount > 0) {
                    notifBadge.classList.remove('loote-badge-popping');
                    void notifBadge.offsetWidth;
                    notifBadge.classList.add('loote-badge-popping');
                }
            }
        }

        function setNotifPanelState(mode) {
            if (notifLoading) notifLoading.classList.toggle('hidden', mode !== 'loading');
            if (notifError) notifError.classList.toggle('hidden', mode !== 'error');
            if (notifList) notifList.classList.toggle('hidden', mode !== 'ready');
        }

        function renderNotifItems(items) {
            if (!notifList) return;
            if (!Array.isArray(items) || items.length === 0) {
                notifList.innerHTML =
                    '<div class="bg-white px-5 py-10 text-center">' +
                    '<div class="w-12 h-12 rounded-full bg-[#F4F4F4] flex items-center justify-center mx-auto mb-3">' +
                    '<i class="ph ph-bell-slash text-xl text-[#374151]" aria-hidden="true"></i>' +
                    '</div>' +
                    '<h3 class="text-sm font-bold text-[#272727]">Belum Ada Notifikasi</h3>' +
                    '<p class="text-xs text-gray-500 mt-1 max-w-[260px] mx-auto leading-relaxed">' +
                    'Pembaruan negosiasi, barter, transaksi, dan pengiriman kamu akan tampil di sini.' +
                    '</p>' +
                    '</div>';
                if (notifFooter) notifFooter.classList.add('hidden');
                return;
            }

            const html = items.map(function(item) {
                const isUnread = Boolean(item.is_unread);
                const isFresh = notifState.sessionNewIds.has(String(item.id));
                const cardBg = (isUnread || isFresh) ? 'bg-[#FEF9E7]' : 'bg-white';
                const badgeCls = item.badge_variant === 'amber' ?
                    'bg-[#FEF3C7] text-[#B45309]' :
                    'bg-[#F3F4F6] text-[#4B5563]';
                const thumbHtml = item.foto ?
                    '<img src="' + escapeHtml(item.foto) + '" alt="' + escapeHtml(item.title) + '" width="48" height="48" class="w-full h-full object-cover" />' :
                    '<i class="ph ' + safeIconClass(item.thumb_icon) + ' text-xl text-[#374151]" aria-hidden="true"></i>';
                const dotHtml = (isUnread || isFresh) ?
                    '<span class="w-2 h-2 rounded-full bg-[#FFC914] shrink-0 mt-2" aria-label="Belum dibaca"></span>' :
                    '';
                const freshTag = isFresh ?
                    '<span class="bg-[#FFC914] text-[#272727] text-[10px] font-extrabold px-1.5 py-0.5 rounded-[3px] leading-tight">Baru</span>' :
                    '';
                const metaHtml = item.meta_highlight ?
                    '<p class="text-xs text-gray-600 mt-1 flex items-center gap-1 flex-wrap leading-relaxed">' +
                    (item.meta_icon ? '<i class="ph ' + safeIconClass(item.meta_icon) + ' text-xs text-gray-500 shrink-0" aria-hidden="true"></i>' : '') +
                    '<span>' + escapeHtml(item.meta_prefix) + '</span>' +
                    '<strong class="font-bold text-[#272727]">' + escapeHtml(item.meta_highlight) + '</strong>' +
                    '</p>' :
                    '';
                const descHtml = item.desc ?
                    '<p class="text-xs text-gray-600 mt-1 leading-relaxed">' + escapeHtml(item.desc) + '</p>' :
                    '';

                return (
                    '<article class="' + cardBg + ' px-3.5 py-3 transition-colors" data-notif-id="' + escapeHtml(item.id) + '">' +
                    '<div class="flex items-start gap-2.5 min-w-0">' +
                    dotHtml +
                    '<div class="w-12 h-12 bg-[#F4F4F4] border border-gray-200/70 shrink-0 overflow-hidden flex items-center justify-center">' +
                    thumbHtml +
                    '</div>' +
                    '<div class="min-w-0 flex-1">' +
                    '<div class="flex flex-wrap items-center gap-1.5">' +
                    '<span class="' + badgeCls + ' text-[11px] font-semibold px-2 py-0.5 rounded-[3px] leading-tight">' + escapeHtml(item.badge_label) + '</span>' +
                    freshTag +
                    '<span class="text-[11px] text-gray-500 font-medium">' + escapeHtml(item.subtitle) + '</span>' +
                    '</div>' +
                    '<h3 class="text-[13px] font-bold text-[#272727] mt-1 leading-snug">' + escapeHtml(item.title) + '</h3>' +
                    metaHtml +
                    descHtml +
                    '<div class="mt-2 pt-2 border-t border-black/5 flex items-center justify-between gap-2">' +
                    '<p class="text-[11px] text-gray-500 flex items-center gap-1 min-w-0 truncate">' +
                    '<i class="ph ph-clock text-xs text-gray-500 shrink-0" aria-hidden="true"></i>' +
                    '<span class="truncate">' + escapeHtml(item.time) + '</span>' +
                    '</p>' +
                    '<a href="' + escapeHtml(item.detail_href || 'notifikasi_page.php') + '" class="inline-flex items-center gap-1 text-xs font-bold text-[#272727] hover:text-[#B45309] transition whitespace-nowrap shrink-0 py-0.5">' +
                    '<span>Lihat Detail</span>' +
                    '<i class="ph ph-caret-right text-xs" aria-hidden="true"></i>' +
                    '</a>' +
                    '</div>' +
                    '</div>' +
                    '</div>' +
                    '</article>'
                );
            }).join('');

            notifList.innerHTML = html;
            if (notifFooter) notifFooter.classList.remove('hidden');
        }

        function fetchLatestNotifications(options) {
            if (!notifMenu || notifState.fetching) return;
            const opts = options || {};
            notifState.fetching = true;
            if (opts.showLoading) {
                setNotifPanelState('loading');
            }

            fetch('notifikasi_page.php?format=json&limit=8', {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json'
                    }
                })
                .then(function(res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.json();
                })
                .then(function(data) {
                    if (!data || !data.ok || !Array.isArray(data.items)) {
                        throw new Error('Format respons tidak valid');
                    }
                    const items = data.items;
                    const newUnread = Number(data.unread_count || 0);
                    let arrivedCount = 0;

                    items.forEach(function(item) {
                        const id = String(item.id);
                        const ts = Number(item.sort_ts || 0);
                        if (!notifState.knownIds.has(id) || ts > notifState.latestTs) {
                            if (notifState.knownIds.size > 0 || notifState.latestTs > 0) {
                                arrivedCount++;
                                notifState.sessionNewIds.add(id);
                            }
                        }
                        notifState.knownIds.add(id);
                        if (ts > notifState.latestTs) {
                            notifState.latestTs = ts;
                        }
                    });

                    const isModalOpen = !notifMenu.classList.contains('hidden');
                    if (isModalOpen) {
                        notifState.sessionNewIds.clear();
                        lastSeenTs = Math.max(lastSeenTs, notifState.latestTs);
                        writeLastSeenTs(lastSeenTs);
                    }

                    const extraFreshCount = items.reduce(function(acc, item) {
                        const isNewerThanSeen = Number(item.sort_ts || 0) > lastSeenTs;
                        const isFresh = isNewerThanSeen || notifState.sessionNewIds.has(String(item.id));
                        return acc + (!item.is_unread && isFresh ? 1 : 0);
                    }, 0);
                    const displayCount = isModalOpen ? newUnread : (newUnread + extraFreshCount);
                    const shouldAnimate = arrivedCount > 0 || newUnread > notifState.unreadCount;
                    notifState.unreadCount = newUnread;

                    renderNotifItems(items);
                    setNotifPanelState('ready');
                    setBadgeCount(displayCount, shouldAnimate);

                    if (shouldAnimate && notifLiveRegion) {
                        notifLiveRegion.textContent = 'Notifikasi baru masuk (' + displayCount + ' belum dibaca).';
                    }
                })
                .catch(function() {
                    if (opts.showLoading || (notifMenu && !notifMenu.classList.contains('hidden') && opts.showError)) {
                        setNotifPanelState('error');
                    }
                })
                .finally(function() {
                    notifState.fetching = false;
                });
        }

        if (profileToggle && profileMenu) {
            profileToggle.addEventListener('click', function(e) {
                e.stopPropagation();
                closeNotifMenu();
                const isHidden = profileMenu.classList.toggle('hidden');
                profileToggle.setAttribute('aria-expanded', isHidden ? 'false' : 'true');
                if (profileCaret) profileCaret.classList.toggle('rotate-180', !isHidden);
                if (isHidden && e.detail > 0) profileToggle.blur();
                syncMenuOpenState();
            });
        }

        function openNotifModalInternal() {
            if (!notifMenu || !notifToggle) return;
            closeProfileMenu();
            notifMenu.classList.remove('hidden');
            notifToggle.setAttribute('aria-expanded', 'true');
            notifToggle.classList.add('text-brand-yellow');
            notifToggle.classList.remove('text-gray-300');
            notifState.sessionNewIds.clear();
            lastSeenTs = Math.max(lastSeenTs, notifState.latestTs);
            writeLastSeenTs(lastSeenTs);
            setBadgeCount(notifState.unreadCount, false);
            syncMenuOpenState();
            fetchLatestNotifications({
                showLoading: false,
                showError: false
            });
        }

        if (notifToggle && notifMenu) {
            notifToggle.addEventListener('click', function(e) {
                e.stopPropagation();
                const willOpen = notifMenu.classList.contains('hidden');
                if (willOpen) {
                    openNotifModalInternal();
                } else {
                    closeNotifMenu();
                    if (e.detail > 0) notifToggle.blur();
                }
            });

            window.openLooteNotifModal = function(e) {
                if (e && typeof e.stopPropagation === 'function') {
                    e.stopPropagation();
                }
                openNotifModalInternal();
            };

            if (notifRetryBtn) {
                notifRetryBtn.addEventListener('click', function() {
                    fetchLatestNotifications({
                        showLoading: true,
                        showError: true
                    });
                });
            }

            // Polling ringan setiap 20 detik agar lencana & daftar notifikasi tetap aktif
            setInterval(function() {
                if (!document.hidden) {
                    fetchLatestNotifications({
                        showLoading: false,
                        showError: false
                    });
                }
            }, 20000);

            document.addEventListener('visibilitychange', function() {
                if (!document.hidden) {
                    fetchLatestNotifications({
                        showLoading: false,
                        showError: false
                    });
                }
            });
        }

        document.addEventListener('click', function(e) {
            if (profileMenu && profileToggle && !profileMenu.contains(e.target) && !profileToggle.contains(e.target)) {
                closeProfileMenu();
            }
            if (notifMenu && notifToggle && !notifMenu.contains(e.target) && !notifToggle.contains(e.target)) {
                closeNotifMenu();
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeProfileMenu();
                closeNotifMenu();
                if (document.activeElement === profileToggle || document.activeElement === notifToggle) {
                    document.activeElement.blur();
                }
            }
        });

        // State compact floating pill (desktop) + scroll progress hairline
        let scrollTicking = false;

        function syncNavOnScroll() {
            scrollTicking = false;
            const y = window.scrollY || window.pageYOffset || 0;
            if (nav) {
                nav.classList.toggle('is-compact', y > 80);
            }
            if (progressBar && !reducedMotion) {
                const maxScroll = Math.max(1, document.documentElement.scrollHeight - (window.innerHeight || 800));
                const progress = Math.min(1, Math.max(0, y / maxScroll));
                progressBar.style.transform = 'scaleX(' + progress.toFixed(4) + ')';
            }
        }

        function requestNavSync() {
            if (!scrollTicking) {
                scrollTicking = true;
                requestAnimationFrame(syncNavOnScroll);
            }
        }

        window.addEventListener('scroll', requestNavSync, {
            passive: true
        });
        window.addEventListener('resize', requestNavSync, {
            passive: true
        });
        syncNavOnScroll();
    })();
</script>

<span id="loote-nav-tip" role="tooltip" aria-hidden="true"></span>
<script defer src="assets/nav-tooltip.js"></script>