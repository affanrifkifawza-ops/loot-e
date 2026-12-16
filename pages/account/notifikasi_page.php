<?php
require_once dirname(__DIR__, 2) . "/includes/auth.php";

$isJsonRequest = isset($_GET['format']) && $_GET['format'] === 'json';

if (isLoggedIn() && hasRole('admin')) {
    if ($isJsonRequest) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Halaman notifikasi ini khusus pengguna biasa.']);
        exit;
    }
    header("Location: admin/index.php");
    exit;
}

// Pastikan pengguna sudah login
if (!isLoggedIn()) {
    if ($isJsonRequest) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Silakan login terlebih dahulu.']);
        exit;
    }
    header("Location: login.php?redirect=notifikasi_page.php");
    exit;
}

$db = getDbConnection();
$userId = (int)($_SESSION['user_id'] ?? 0);

// Sinkronkan data user terbaru dari database
$stmtUser = $db->prepare("
    SELECT id, nama, email, peran, is_verified, created_at
    FROM pengguna
    WHERE id = ?
    LIMIT 1
");
$stmtUser->execute([$userId]);
$userRow = $stmtUser->fetch();

if (!$userRow) {
    if ($isJsonRequest) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Akun tidak ditemukan.']);
        exit;
    }
    header("Location: auth.php?action=logout");
    exit;
}

$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

if ($isJsonRequest) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $maxItems = isset($_GET['limit']) ? max(1, min(30, (int)$_GET['limit'])) : 10;
    try {
        $allNotifs = ambilDaftarNotifikasiUser($db, $userRow, 15);
        $unreadCount = 0;
        foreach ($allNotifs as $n) {
            if (!empty($n['is_unread'])) {
                $unreadCount++;
            }
        }
        $slice = array_slice($allNotifs, 0, $maxItems);
        $items = array_map(static function (array $n): array {
            return [
                'id'             => (string)$n['id'],
                'sort_ts'        => (int)$n['sort_ts'],
                'is_unread'      => !empty($n['is_unread']),
                'badge_label'    => (string)$n['badge_label'],
                'badge_variant'  => (string)$n['badge_variant'],
                'subtitle'       => (string)$n['subtitle'],
                'title'          => (string)$n['title'],
                'meta_icon'      => (string)$n['meta_icon'],
                'meta_prefix'    => (string)$n['meta_prefix'],
                'meta_highlight' => (string)$n['meta_highlight'],
                'desc'           => (string)$n['desc'],
                'time'           => (string)$n['time'],
                'foto'           => (string)$n['foto'],
                'thumb_icon'     => (string)$n['thumb_icon'],
                'detail_href'    => (string)$n['detail_href'],
            ];
        }, $slice);

        echo json_encode([
            'ok'           => true,
            'unread_count' => $unreadCount,
            'total'        => count($allNotifs),
            'items'        => $items,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'Gagal memuat notifikasi.']);
    }
    exit;
}

$currentUser = [
    'id'          => (int)$userRow['id'],
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'peran'       => (string)$userRow['peran'],
    'is_verified' => (int)$userRow['is_verified'],
];
$isVerified = $currentUser['is_verified'] === 1;

$accountActiveMenu = 'notifikasi';
$accountSidebarUser = [
    'nama'        => $currentUser['nama'],
    'email'       => $currentUser['email'],
    'is_verified' => $currentUser['is_verified'],
];

// CSRF token untuk aksi terima/tolak negosiasi & barter
if (empty($_SESSION['csrf_notif'])) {
    $_SESSION['csrf_notif'] = bin2hex(random_bytes(32));
}
$csrfNotif = $_SESSION['csrf_notif'];

// Flash message (PRG)
$flash = null;
if (!empty($_SESSION['notif_flash']) && is_array($_SESSION['notif_flash'])) {
    $flash = $_SESSION['notif_flash'];
    unset($_SESSION['notif_flash']);
}

// Kumpulkan seluruh notifikasi dari database (tanpa data fallback/mock)
$notifications = ambilDaftarNotifikasiUser($db, $userRow, 20);
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Notifikasi | Loot-E</title>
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

        a[href],
        button:not(:disabled) {
            cursor: pointer;
        }

        a:focus-visible,
        button:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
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

            <!-- Sidebar Navigasi Akun -->
            <?php require_once 'components/account_sidebar.php'; ?>

            <!-- Area Konten Utama Notifikasi -->
            <section class="flex-1 w-full min-w-0" aria-labelledby="notif-page-heading">

                <!-- Judul Halaman -->
                <header>
                    <h1 id="notif-page-heading" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        Notifikasi
                    </h1>
                    <p class="text-xs sm:text-[13px] text-gray-500 mt-1">
                        Pantau pembaruan negosiasi, barter, transaksi, dan pengiriman di Loot-E
                    </p>
                </header>

                <!-- Kontainer Daftar Notifikasi -->
                <div class="mt-5 bg-[#E6E6E6] p-3 sm:p-4 space-y-3">
                    <?php if (empty($notifications)): ?>
                        <div class="bg-white px-6 py-12 text-center">
                            <div class="w-14 h-14 rounded-full bg-[#F4F4F4] flex items-center justify-center mx-auto mb-3.5">
                                <i class="ph ph-bell-slash text-2xl text-[#374151]" aria-hidden="true"></i>
                            </div>
                            <h2 class="text-base font-bold text-[#272727]">Belum Ada Notifikasi</h2>
                            <p class="text-xs text-gray-500 mt-1 max-w-sm mx-auto leading-relaxed">
                                Semua pembaruan negosiasi, barter, transaksi, dan pengiriman akan muncul di halaman ini.
                            </p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($notifications as $notif): ?>
                            <?php
                            $isUnread = !empty($notif['is_unread']);
                            $cardBg   = $isUnread ? 'bg-[#FEF9E7]' : 'bg-white';
                            $badgeCls = ($notif['badge_variant'] ?? 'neutral') === 'amber'
                                ? 'bg-[#FEF3C7] text-[#B45309]'
                                : 'bg-[#F3F4F6] text-[#4B5563]';
                            $iconClass = !empty($notif['thumb_icon'])
                                ? $notif['thumb_icon']
                                : (function_exists('kategoriIcon') && !empty($notif['kategori'])
                                    ? kategoriIcon($notif['kategori'])
                                    : 'ph-package');
                            $hasFoto = !empty($notif['foto']) && file_exists($notif['foto']);
                            ?>
                            <article class="notif-card <?= $cardBg ?> px-4 py-4 sm:px-5 sm:py-4 flex flex-col md:flex-row md:items-center justify-between gap-4 transition-colors"
                                data-notif-id="<?= htmlspecialchars((string)$notif['id'], ENT_QUOTES, 'UTF-8') ?>">

                                <!-- Kiri: Indikator Unread + Thumbnail + Konten -->
                                <div class="flex items-start gap-3 sm:gap-3.5 min-w-0 flex-1">
                                    <?php if ($isUnread): ?>
                                        <span class="notif-unread-dot w-2 h-2 rounded-full bg-[#FFC914] shrink-0 self-center" aria-label="Belum dibaca"></span>
                                    <?php endif; ?>

                                    <!-- Thumbnail Produk / Ikon Sistem -->
                                    <div class="w-14 h-14 sm:w-16 sm:h-16 bg-[#F4F4F4] border border-gray-200/70 shrink-0 overflow-hidden flex items-center justify-center">
                                        <?php if ($hasFoto): ?>
                                            <img src="<?= htmlspecialchars($notif['foto'], ENT_QUOTES, 'UTF-8') ?>"
                                                alt="<?= htmlspecialchars($notif['title'], ENT_QUOTES, 'UTF-8') ?>"
                                                class="w-full h-full object-cover" />
                                        <?php else: ?>
                                            <i class="ph <?= htmlspecialchars($iconClass, ENT_QUOTES, 'UTF-8') ?> text-2xl text-[#374151]" aria-hidden="true"></i>
                                        <?php endif; ?>
                                    </div>

                                    <!-- Detail Teks Notifikasi -->
                                    <div class="min-w-0 flex-1">
                                        <!-- Badge Kategori & Subjudul -->
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="<?= $badgeCls ?> text-[11px] font-semibold px-2 py-0.5 rounded-[3px] leading-tight">
                                                <?= htmlspecialchars($notif['badge_label'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span class="text-xs text-gray-500 font-medium">
                                                <?= htmlspecialchars($notif['subtitle'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </div>

                                        <!-- Judul Notifikasi -->
                                        <h2 class="text-[13px] sm:text-sm font-bold text-[#272727] mt-1.5 leading-snug">
                                            <?= htmlspecialchars($notif['title'], ENT_QUOTES, 'UTF-8') ?>
                                        </h2>

                                        <!-- Keterangan / Penawaran Awal -->
                                        <?php if (!empty($notif['meta_highlight'])): ?>
                                            <p class="text-xs text-gray-500 mt-1 flex items-center gap-1.5 flex-wrap leading-relaxed">
                                                <?php if (!empty($notif['meta_icon'])): ?>
                                                    <i class="ph <?= htmlspecialchars($notif['meta_icon'], ENT_QUOTES, 'UTF-8') ?> text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                                <?php endif; ?>
                                                <span><?= htmlspecialchars($notif['meta_prefix'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <strong class="font-bold text-[#272727]"><?= htmlspecialchars($notif['meta_highlight'], ENT_QUOTES, 'UTF-8') ?></strong>
                                            </p>
                                        <?php elseif (!empty($notif['desc'])): ?>
                                            <p class="text-xs text-gray-500 mt-1 flex items-start gap-1.5 leading-relaxed">
                                                <?php if (!empty($notif['meta_icon'])): ?>
                                                    <i class="ph <?= htmlspecialchars($notif['meta_icon'], ENT_QUOTES, 'UTF-8') ?> text-xs text-gray-500 shrink-0 mt-0.5" aria-hidden="true"></i>
                                                <?php endif; ?>
                                                <span><?= htmlspecialchars($notif['desc'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </p>
                                        <?php endif; ?>

                                        <!-- Waktu -->
                                        <p class="text-[11px] text-gray-500 mt-1.5 flex items-center gap-1.5">
                                            <i class="ph ph-clock text-xs text-gray-500 shrink-0" aria-hidden="true"></i>
                                            <span><?= htmlspecialchars($notif['time'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </p>
                                    </div>
                                </div>

                                <!-- Kanan: Tombol Aksi -->
                                <?php if (!empty($notif['actions'])): ?>
                                    <div class="flex flex-wrap items-center gap-2 shrink-0 md:pl-3">
                                        <?php foreach ($notif['actions'] as $action): ?>
                                            <?php
                                            $btnClass = match ($action['style'] ?? 'outline') {
                                                'yellow' => 'bg-[#FFC914] hover:brightness-95 text-[#272727] font-bold',
                                                'dark'   => 'bg-[#272727] hover:bg-black text-white font-semibold',
                                                default  => 'bg-white border border-gray-300 hover:bg-gray-50 text-[#272727] font-semibold',
                                            };
                                            ?>
                                            <?php if (($action['type'] ?? 'link') === 'post'): ?>
                                                <form method="POST" action="notifikasi_page.php" class="inline">
                                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfNotif, ENT_QUOTES, 'UTF-8') ?>" />
                                                    <input type="hidden" name="action_type" value="<?= htmlspecialchars($action['action_type'], ENT_QUOTES, 'UTF-8') ?>" />
                                                    <input type="hidden" name="target_id" value="<?= (int)$notif['target_id'] ?>" />
                                                    <button type="submit"
                                                        class="<?= $btnClass ?> text-xs px-4 min-h-[44px] sm:min-h-0 sm:py-2 rounded-[2px] inline-flex items-center justify-center gap-1.5 transition active:scale-[0.99] whitespace-nowrap">
                                                        <?php if (!empty($action['icon'])): ?>
                                                            <i class="ph <?= htmlspecialchars($action['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm shrink-0" aria-hidden="true"></i>
                                                        <?php endif; ?>
                                                        <span><?= htmlspecialchars($action['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <a href="<?= htmlspecialchars((string)$action['href'], ENT_QUOTES, 'UTF-8') ?>"
                                                    class="<?= $btnClass ?> text-xs px-4 min-h-[44px] sm:min-h-0 sm:py-2 rounded-[2px] inline-flex items-center justify-center gap-1.5 transition active:scale-[0.99] whitespace-nowrap">
                                                    <?php if (!empty($action['icon'])): ?>
                                                        <i class="ph <?= htmlspecialchars($action['icon'], ENT_QUOTES, 'UTF-8') ?> text-sm shrink-0" aria-hidden="true"></i>
                                                    <?php endif; ?>
                                                    <span><?= htmlspecialchars($action['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                                </a>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>

                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

            </section>
        </div>
    </main>

    <!-- Toast Notifikasi Standar Loot-E -->
    <div id="notif-page-toast"
        role="status"
        aria-live="polite"
        class="fixed bottom-6 left-6 z-50 <?= $flash ? '' : 'hidden ' ?>bg-[#272727] text-white border-l-4 <?= ($flash['type'] ?? '') === 'error' ? 'border-red-500' : 'border-[#FFC914]' ?> px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
        <?= $flash ? htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8') : '' ?>
    </div>

    <!-- Footer Global -->
    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const toastEl = document.getElementById('notif-page-toast');
            if (toastEl && !toastEl.classList.contains('hidden')) {
                setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 4000);
            }
        })();
    </script>
</body>

</html>
