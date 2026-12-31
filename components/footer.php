<?php

/**
 * components/footer.php - Komponen Footer Loot-E
 */
$_footerUser    = $currentUser ?? (isset($_SESSION['user_id']) ? true : false);
$_footerUserId  = is_array($_footerUser) ? (int)($_footerUser['id'] ?? 0) : (int)($_SESSION['user_id'] ?? 0);
$_footerIsAdmin = (is_array($_footerUser) && (($_footerUser['peran'] ?? 'user') === 'admin'))
    || (($_SESSION['peran'] ?? 'user') === 'admin');
$_fActive       = $navActivePage ?? '';
$_fScriptName   = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$_fOnLand       = ($_fActive === 'landing') || ($_fScriptName === 'landingpage.php');
$_fHome         = $_footerUser ? ($_fActive === 'home' ? '#' : 'index.php') : ($_fOnLand ? '#' : 'landingpage.php');
$_fProd         = $_fOnLand ? '#products' : 'landingpage.php#products';
$_fAbout        = $_fOnLand ? '#why-loote' : 'landingpage.php#why-loote';

$_chatUnreadCount = 0;
if ($_footerUserId > 0 && !$_footerIsAdmin && $_fActive !== 'chat' && function_exists('getDbConnection')) {
    try {
        $_fabDb = getDbConnection();
        if ($_fabDb instanceof PDO) {
            $_stmtUnread = $_fabDb->prepare("
                SELECT COUNT(*)
                FROM pesan m
                INNER JOIN percakapan c ON c.id = m.id_percakapan
                WHERE (c.id_pembeli = ? OR c.id_penjual = ?)
                  AND m.id_pengirim != ?
                  AND m.dibaca_at IS NULL
            ");
            $_stmtUnread->execute([$_footerUserId, $_footerUserId, $_footerUserId]);
            $_chatUnreadCount = (int)$_stmtUnread->fetchColumn();
        }
    } catch (Throwable $e) {
        $_chatUnreadCount = 0;
    }
}
?>
<footer class="bg-[#272727] text-gray-300 py-12 px-6 md:px-12">
    <div
        class="max-w-7xl mx-auto flex flex-col md:flex-row items-center justify-between gap-8 mb-8 border-b border-gray-700 pb-8">
        <div class="text-center md:text-left">
            <div class="flex items-center justify-center md:justify-start gap-2 mb-2">
                <img src="assets/logo.png" alt="Logo Loot-E" class="h-10 w-10 rounded-full object-cover shadow-sm" />
                <span class="font-bold text-2xl text-white tracking-wide">LOOT-<span
                        class="text-brand-yellow">E</span></span>
            </div>
            <p class="text-xs">Find Better, Trade Smarter.</p>
        </div>
        <div class="flex flex-wrap justify-center gap-6 text-sm">
            <a href="<?= $_fHome ?>" class="hover:text-brand-yellow transition">Home</a>
            <?php if ($_footerUser): ?>
                <a href="categories.php" class="hover:text-brand-yellow transition">Categories</a>
                <a href="search.php" class="hover:text-brand-yellow transition">Cari Produk</a>
            <?php else: ?>
                <a href="<?= $_fProd ?>" class="hover:text-brand-yellow transition">Products</a>
                <a href="<?= $_fAbout ?>" class="hover:text-brand-yellow transition">About</a>
            <?php endif; ?>
            <a href="help.php" class="hover:text-brand-yellow transition">Help</a>
        </div>
        <div class="flex gap-4">
            <a href="https://youtu.be/Aq5WXmQQooo" class="hover:text-white transition" aria-label="YouTube"><i class="ph-fill ph-youtube-logo text-2xl"></i></a>
            <a href="https://www.facebook.com/share/r/1DnJHjRP6z/" class="hover:text-white transition" aria-label="Facebook"><i class="ph-fill ph-facebook-logo text-2xl"></i></a>
            <a href="https://www.instagram.com/p/CGh4a0iASGS/" class="hover:text-white transition" aria-label="Instagram"><i class="ph-fill ph-instagram-logo text-2xl"></i></a>
            <a href="#" class="hover:text-white transition" aria-label="Discord"><i class="ph-fill ph-discord-logo text-2xl"></i></a>
        </div>
    </div>
    <div class="max-w-7xl mx-auto flex flex-col md:flex-row items-center justify-between text-xs">
        <p>&copy; <?= date('Y') ?> Loot-E. All rights reserved.</p>
        <div class="flex gap-4 mt-4 md:mt-0">
            <button type="button" data-open-legal-modal="privacy" class="hover:text-white transition cursor-pointer">Privacy</button>
            <button type="button" data-open-legal-modal="terms" class="hover:text-white transition cursor-pointer">Terms</button>
        </div>
    </div>
</footer>

<?php require_once __DIR__ . '/modal_kebijakan.php'; ?>

<!-- Floating Action Buttons (FAB): Back to Top, Chat & Pusat Bantuan -->
<aside aria-label="Aksi Cepat" class="fixed bottom-6 right-6 z-50 flex flex-col items-center gap-3 pointer-events-none">
    <?php if ($_fActive === 'home'): ?>
        <button type="button" id="btn-back-to-top" aria-label="Kembali ke atas halaman"
            class="w-11 h-11 rounded-full bg-[#272727] text-white border border-gray-600 shadow-lg hover:border-brand-yellow hover:text-brand-yellow flex items-center justify-center transition-all duration-200 opacity-0 pointer-events-none translate-y-2 cursor-pointer">
            <i class="ph-bold ph-arrow-up text-base" aria-hidden="true"></i>
        </button>
    <?php endif; ?>

    <?php if ($_footerUserId > 0 && !$_footerIsAdmin && !$_fOnLand && $_fActive !== 'chat'): ?>
        <a href="chat.php"
            id="loote-chat-fab"
            class="pointer-events-auto relative flex items-center justify-center w-12 h-12 sm:w-14 sm:h-14 rounded-full bg-[#272727] text-brand-yellow shadow-xl hover:shadow-2xl hover:scale-110 active:scale-95 transition-all duration-200 focus:outline-none focus:ring-4 focus:ring-brand-yellow/40 group"
            title="Pesan / Chat Penjual"
            aria-label="Buka Halaman Chat<?= $_chatUnreadCount > 0 ? ' (' . $_chatUnreadCount . ' pesan belum dibaca)' : '' ?>">
            <i class="ph-fill ph-chat-circle-dots text-2xl sm:text-[26px] pointer-events-none select-none transition-transform group-hover:-rotate-6" aria-hidden="true"></i>
            <?php if ($_chatUnreadCount > 0): ?>
                <span class="absolute -top-1 -right-1 min-w-[20px] h-[20px] px-1 rounded-full bg-brand-yellow text-[#272727] border-2 border-[#272727] text-[10px] font-extrabold leading-none flex items-center justify-center pointer-events-none">
                    <?= $_chatUnreadCount > 99 ? '99+' : $_chatUnreadCount ?>
                </span>
            <?php endif; ?>
        </a>
    <?php endif; ?>

    <a href="help.php"
        id="loote-help-fab"
        class="pointer-events-auto flex items-center justify-center w-12 h-12 sm:w-14 sm:h-14 rounded-full drop-shadow-xl hover:drop-shadow-2xl hover:scale-110 active:scale-95 transition-all duration-200 focus:outline-none focus:ring-4 focus:ring-brand-yellow/40 group"
        title="Pusat Bantuan Loot-E"
        aria-label="Buka Pusat Bantuan">
        <img src="assets/help.png" alt="Help" class="w-full h-full object-contain pointer-events-none select-none transition-transform group-hover:rotate-6" width="56" height="56" />
    </a>
</aside>

<script>
    (function() {
        if (window.location.pathname.endsWith('help.php')) {
            var fab = document.getElementById('loote-help-fab');
            if (fab) {
                fab.addEventListener('click', function(e) {
                    var openBtn = document.getElementById('open-support-dialog');
                    if (openBtn) {
                        e.preventDefault();
                        openBtn.click();
                    }
                });
            }
        }
    })();
</script>