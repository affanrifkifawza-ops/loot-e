<?php
// chat.php - Halaman Pesan / Percakapan Buyer & Seller Real-Time Loot-E
require_once dirname(__DIR__, 2) . "/includes/auth.php";
require_once LOOTE_ROOT . "/includes/chat_helper.php";

if (!isLoggedIn()) {
    $reqUri = (string)($_SERVER['REQUEST_URI'] ?? 'chat.php');
    $redirectTarget = basename($reqUri) ?: 'chat.php';
    header("Location: login.php?redirect=" . rawurlencode($redirectTarget));
    exit;
}
blockAdminAccess();

$currentUser   = getCurrentUser();
$userId        = (int)$currentUser['id'];
$navActivePage = 'chat';
$csrfToken     = getChatCsrfToken();

$db = getDbConnection();
ensureChatSchema($db);
chatTouchPresence($db, $userId);

$chatNotice      = null;
$requestedConvId = (int)($_GET['id'] ?? 0);
$reqSellerId     = (int)($_GET['seller_id'] ?? 0);
$reqProductId    = (int)($_GET['product_id'] ?? 0);
$reqFromStore    = (($_GET['from'] ?? '') === 'store') && $reqProductId <= 0;

// Dukung buka langsung chat dari produk (detail_produk.php) atau profil toko (profile_publik.php)
if ($reqSellerId > 0 || $reqProductId > 0) {
    if ($reqSellerId <= 0 && $reqProductId > 0) {
        $stmtProd = $db->prepare("SELECT id_penjual FROM produk WHERE id = ? LIMIT 1");
        $stmtProd->execute([$reqProductId]);
        $prodRow = $stmtProd->fetch();
        if ($prodRow) {
            $reqSellerId = (int)$prodRow['id_penjual'];
        }
    }

    if ($reqSellerId > 0) {
        $startRes = chatGetOrCreateConversation($db, $userId, $reqSellerId, $reqProductId > 0 ? $reqProductId : null, $reqFromStore);
        if ($startRes['ok']) {
            $requestedConvId = (int)$startRes['id'];
        } else {
            $chatNotice = (string)$startRes['error'];
        }
    }
}

$conversations = chatFetchConversations($db, $userId);

// Tentukan percakapan aktif
$activeConv = null;
if ($requestedConvId > 0) {
    foreach ($conversations as $conv) {
        if ((int)$conv['id'] === $requestedConvId) {
            $activeConv = $conv;
            break;
        }
    }
}
if ($activeConv === null && !empty($conversations)) {
    $activeConv = $conversations[0];
}

$initialMessages = [];
if ($activeConv !== null) {
    chatMarkAsRead($db, (int)$activeConv['id'], $userId);
    $activeConv['unread'] = 0;
    foreach ($conversations as &$cItem) {
        if ((int)$cItem['id'] === (int)$activeConv['id']) {
            $cItem['unread'] = 0;
            break;
        }
    }
    unset($cItem);
    $initialMessages = chatFetchMessages($db, (int)$activeConv['id'], $userId, 0);
}

$quickRepliesProduct = [
    'Apakah masih tersedia?',
    'Bagaimana kondisinya?',
    'Apakah ada garansi?',
];

$quickRepliesStore = [
    'Jam operasional toko kapan kak?',
    'Bisa kirim hari ini?',
    'Apakah terima nego / barter?',
];

$quickReplies = ($activeConv !== null && !empty($activeConv['product']))
    ? $quickRepliesProduct
    : $quickRepliesStore;

$lastInitialMsgId = 0;
if (!empty($initialMessages)) {
    $lastInitialMsgId = (int)$initialMessages[count($initialMessages) - 1]['id'];
}
?>
<!doctype html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Loot-E | Pesan</title>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <link rel="apple-touch-icon" href="assets/logo.png">
    <meta name="description"
        content="Terhubung langsung dengan penjual di Loot-E untuk mengetahui informasi produk dan pesananmu." />
    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet" />
    <script src="https://unpkg.com/@phosphor-icons/web"></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                        hd: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                    },
                    colors: {
                        ye: '#FFC914',
                        ch: '#272727',
                        brand: {
                            yellow: '#FFC914',
                            dark: '#272727',
                            footer: '#272727',
                            bg: '#F4F5F7',
                        },
                    },
                },
            },
        };
    </script>
    <style>
        :focus-visible {
            outline: 2px solid #FFC914;
            outline-offset: 2px;
        }

        .chat-scroll::-webkit-scrollbar {
            width: 5px;
        }

        .chat-scroll::-webkit-scrollbar-track {
            background: transparent;
        }

        .chat-scroll::-webkit-scrollbar-thumb {
            background: #D1D5DB;
            border-radius: 9999px;
        }

        .chat-scroll::-webkit-scrollbar-thumb:hover {
            background: #9CA3AF;
        }
    </style>
</head>

<body class="bg-[#F4F5F7] font-sans text-[#272727] antialiased min-h-screen flex flex-col">

    <?php require_once 'components/navbar.php'; ?>

    <main class="flex-1 w-full px-4 sm:px-6 lg:px-8 pt-2 pb-6 flex flex-col">
        <!-- Navigasi Balik -->
        <div class="mb-3">
            <a href="index.php"
                onclick="if (window.history.length > 1) { event.preventDefault(); window.history.back(); }"
                class="inline-flex items-center gap-1.5 text-xs font-semibold text-gray-500 hover:text-[#272727] transition">
                <i class="ph ph-arrow-left text-sm" aria-hidden="true"></i>
                <span>Kembali</span>
            </a>
        </div>

        <?php if ($chatNotice !== null): ?>
            <div class="mb-3 bg-amber-50 border border-amber-200 text-amber-900 rounded-md px-4 py-3 text-xs font-medium flex items-center gap-2" role="alert">
                <i class="ph-fill ph-warning-circle text-amber-600 text-base shrink-0" aria-hidden="true"></i>
                <span><?= htmlspecialchars($chatNotice, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <!-- Kontainer Utama Chat (2 Kolom Full Width, Scroll Internal ala WhatsApp) -->
        <section aria-label="Area Percakapan"
            class="w-full bg-white border border-gray-200 flex flex-col lg:flex-row h-[calc(100vh-150px)] min-h-[540px] overflow-hidden">

            <!-- Sidebar Kiri: Daftar Percakapan -->
            <aside id="chat-sidebar"
                class="w-full lg:w-[340px] xl:w-[360px] shrink-0 max-h-[240px] lg:max-h-none lg:h-full min-h-0 border-b lg:border-b-0 lg:border-r border-gray-200 flex flex-col bg-white overflow-hidden">
                <!-- Judul Sidebar -->
                <div class="px-5 pt-5 pb-3 flex items-center justify-between">
                    <h2 class="text-[15px] font-bold text-[#272727]">Percakapan</h2>
                    <button type="button" id="chat-refresh-btn" aria-label="Segarkan percakapan" title="Segarkan percakapan"
                        class="w-7 h-7 rounded-md flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition cursor-pointer">
                        <i class="ph-bold ph-dots-three text-lg" aria-hidden="true"></i>
                    </button>
                </div>

                <!-- Input Cari Percakapan -->
                <div class="px-5 pb-3">
                    <div class="relative">
                        <i class="ph ph-magnifying-glass text-gray-400 text-[15px] absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"
                            aria-hidden="true"></i>
                        <label for="chat-search-input" class="sr-only">Cari percakapan</label>
                        <input type="text" id="chat-search-input" placeholder="Cari percakapan..."
                            class="w-full border border-gray-300 rounded-md pl-9 pr-3 py-2 text-xs text-[#272727] placeholder-gray-400 bg-white focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition" />
                    </div>
                </div>

                <!-- Tab Filter Percakapan -->
                <div class="px-5 border-b border-gray-200 flex items-center gap-5" role="tablist"
                    aria-label="Filter percakapan">
                    <button type="button" role="tab" aria-selected="true" data-filter="all"
                        class="chat-filter-tab pb-2.5 -mb-px text-xs font-bold text-[#272727] border-b-2 border-[#FFC914] transition cursor-pointer">
                        Semua
                    </button>
                    <button type="button" role="tab" aria-selected="false" data-filter="unread"
                        class="chat-filter-tab pb-2.5 -mb-px text-xs font-medium text-gray-500 hover:text-[#272727] border-b-2 border-transparent transition cursor-pointer">
                        Belum dibaca
                    </button>
                </div>

                <!-- Daftar Item Percakapan -->
                <div id="chat-conversation-list" class="flex-1 min-h-0 overflow-y-auto chat-scroll divide-y divide-gray-100"
                    role="listbox" aria-label="Daftar percakapan">
                    <?php foreach ($conversations as $conv): ?>
                        <?php $isActive = $activeConv !== null && (int)$conv['id'] === (int)$activeConv['id']; ?>
                        <button type="button" role="option" aria-selected="<?= $isActive ? 'true' : 'false' ?>"
                            data-conv-id="<?= (int)$conv['id'] ?>"
                            class="chat-conv-item relative w-full text-left px-5 py-3.5 flex items-center gap-3 transition cursor-pointer <?= $isActive ? 'bg-[#FEFBF0]' : 'bg-white hover:bg-gray-50' ?>">
                            <span
                                class="chat-active-bar absolute left-0 top-0 bottom-0 w-[3px] bg-[#FFC914] <?= $isActive ? '' : 'hidden' ?>"
                                aria-hidden="true"></span>

                            <div class="w-10 h-10 rounded-full text-white text-xs font-bold flex items-center justify-center shrink-0 select-none overflow-hidden"
                                style="background-color: <?= htmlspecialchars($conv['avatar_bg'], ENT_QUOTES, 'UTF-8') ?>;">
                                <?php if (!empty($conv['avatar_img'])): ?>
                                    <img src="<?= htmlspecialchars($conv['avatar_img'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($conv['store_name'], ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-full h-full object-cover" />
                                <?php else: ?>
                                    <?= htmlspecialchars($conv['initials'], ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </div>

                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-[13px] font-bold text-[#272727] truncate">
                                        <?= htmlspecialchars($conv['store_name'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <span class="chat-item-time text-[11px] text-gray-400 shrink-0">
                                        <?= htmlspecialchars($conv['last_time'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>
                                <div class="flex items-center justify-between gap-2 mt-0.5">
                                    <p class="chat-item-preview text-xs text-gray-500 truncate">
                                        <?= htmlspecialchars($conv['last_message'], ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                    <?php if ((int)$conv['unread'] > 0): ?>
                                        <span
                                            class="chat-unread-badge min-w-[18px] h-[18px] px-1 rounded-full bg-[#FFC914] text-[#272727] text-[10px] font-extrabold flex items-center justify-center shrink-0">
                                            <?= (int)$conv['unread'] > 99 ? '99+' : (int)$conv['unread'] ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="chat-unread-badge hidden min-w-[18px] h-[18px] px-1 rounded-full bg-[#FFC914] text-[#272727] text-[10px] font-extrabold items-center justify-center shrink-0">0</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </button>
                    <?php endforeach; ?>
                </div>

                <!-- Empty State Daftar Percakapan -->
                <div id="chat-list-empty" class="<?= empty($conversations) ? '' : 'hidden ' ?>flex-1 px-6 py-10 text-center">
                    <i class="ph ph-chat-circle-dots text-3xl text-gray-300" aria-hidden="true"></i>
                    <p class="text-xs font-semibold text-gray-600 mt-2">Belum ada percakapan</p>
                    <p class="text-[11px] text-gray-400 mt-1">Percakapan dengan penjual atau pembeli akan tampil di sini.</p>
                </div>
            </aside>

            <!-- Panel Kanan: Ruang Percakapan Aktif -->
            <div id="chat-room" class="flex-1 flex flex-col min-w-0 min-h-0 h-full bg-white overflow-hidden">
                <!-- Empty State Saat Belum Ada Percakapan Dipilih -->
                <div id="chat-room-empty" class="<?= $activeConv === null ? 'flex' : 'hidden' ?> flex-1 flex-col items-center justify-center px-6 py-16 text-center">
                    <div class="w-14 h-14 rounded-full bg-[#F4F5F7] flex items-center justify-center mb-3">
                        <i class="ph ph-chats-circle text-2xl text-gray-400" aria-hidden="true"></i>
                    </div>
                    <h2 class="text-sm font-bold text-[#272727]">Belum Ada Percakapan Aktif</h2>
                    <p class="text-xs text-gray-500 mt-1 max-w-xs leading-relaxed">
                        Mulai percakapan dari halaman produk untuk menanyakan kondisi, ketersediaan, atau garansi langsung kepada penjual.
                    </p>
                    <a href="search.php"
                        class="mt-4 inline-flex items-center gap-1.5 px-4 py-2 rounded-md bg-[#FFC914] hover:brightness-95 text-[#272727] text-xs font-bold transition">
                        <span>Jelajahi Produk</span>
                        <i class="ph-bold ph-arrow-right text-xs" aria-hidden="true"></i>
                    </a>
                </div>

                <!-- Konten Ruang Chat Aktif -->
                <div id="chat-room-active" class="<?= $activeConv !== null ? 'flex' : 'hidden' ?> flex-1 flex-col min-h-0">
                    <!-- Header Ruang Chat -->
                    <div class="px-5 sm:px-6 py-3.5 border-b border-gray-200 flex items-center justify-between gap-3 shrink-0">
                        <div class="flex items-center gap-3 min-w-0">
                            <div id="chat-header-avatar"
                                class="w-10 h-10 rounded-full text-white text-xs font-bold flex items-center justify-center shrink-0 select-none overflow-hidden"
                                style="background-color: <?= htmlspecialchars($activeConv['avatar_bg'] ?? '#333333', ENT_QUOTES, 'UTF-8') ?>;">
                                <?php if (!empty($activeConv['avatar_img'])): ?>
                                    <img src="<?= htmlspecialchars($activeConv['avatar_img'], ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($activeConv['store_name'], ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-full h-full object-cover" />
                                <?php else: ?>
                                    <?= htmlspecialchars($activeConv['initials'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </div>
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <h2 id="chat-header-name" class="text-sm font-bold text-[#272727] truncate">
                                        <?= htmlspecialchars($activeConv['store_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                    </h2>
                                    <i id="chat-header-verified"
                                        class="ph-fill ph-check-circle text-[#16A34A] text-[15px] shrink-0 <?= !empty($activeConv['verified']) ? '' : 'hidden' ?>"
                                        aria-label="Penjual terverifikasi"></i>
                                </div>
                                <div class="flex items-center gap-1.5 mt-0.5">
                                    <span id="chat-header-dot"
                                        class="w-2 h-2 rounded-full shrink-0 <?= !empty($activeConv['online']) ? 'bg-[#22C55E]' : 'bg-gray-300' ?>"
                                        aria-hidden="true"></span>
                                    <span id="chat-header-status" class="text-[11px] font-medium text-gray-500">
                                        <?= htmlspecialchars($activeConv['status_text'] ?? 'Offline', ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            <a id="chat-header-store-btn"
                                href="<?= htmlspecialchars($activeConv['store_url'] ?? '#', ENT_QUOTES, 'UTF-8') ?>"
                                class="inline-flex items-center gap-1.5 px-3 sm:px-3.5 py-1.5 rounded-md border border-gray-300 bg-white text-xs font-semibold text-[#272727] hover:bg-gray-50 transition">
                                <i class="ph ph-storefront text-sm text-gray-600" aria-hidden="true"></i>
                                <span>Lihat Toko</span>
                            </a>
                            <button type="button" aria-label="Menu percakapan"
                                class="w-8 h-8 rounded-md flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition cursor-pointer">
                                <i class="ph-bold ph-dots-three-vertical text-base" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Banner Produk yang Dibicarakan -->
                    <div id="chat-product-banner"
                        class="px-5 sm:px-6 pt-3.5 shrink-0 <?= !empty($activeConv['product']) ? '' : 'hidden' ?>">
                        <div class="bg-[#FEFCE8] px-4 py-3 flex items-center justify-between gap-4">
                            <div class="flex items-center gap-3.5 min-w-0">
                                <div
                                    class="w-16 h-12 rounded-md border border-gray-300 bg-white p-1 flex items-center justify-center overflow-hidden shrink-0">
                                    <img id="chat-product-img"
                                        src="<?= htmlspecialchars($activeConv['product']['image'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                        alt="<?= htmlspecialchars($activeConv['product']['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                        class="w-full h-full object-contain <?= !empty($activeConv['product']['image']) ? '' : 'hidden' ?>" />
                                    <i id="chat-product-fallback"
                                        class="ph <?= htmlspecialchars($activeConv['product']['icon'] ?? 'ph-package', ENT_QUOTES, 'UTF-8') ?> text-xl text-gray-500 <?= empty($activeConv['product']['image']) ? '' : 'hidden' ?>"
                                        aria-hidden="true"></i>
                                </div>
                                <div class="min-w-0">
                                    <p class="text-[11px] font-medium text-gray-500 leading-tight">Produk yang dibicarakan</p>
                                    <p id="chat-product-name"
                                        class="text-[13px] font-bold text-[#272727] truncate leading-snug mt-0.5">
                                        <?= htmlspecialchars($activeConv['product']['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                    <p id="chat-product-price"
                                        class="text-[13px] font-extrabold text-[#272727] leading-snug mt-0.5">
                                        <?= htmlspecialchars($activeConv['product']['price'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                    </p>
                                </div>
                            </div>

                            <a id="chat-product-link"
                                href="<?= htmlspecialchars($activeConv['product']['url'] ?? '#', ENT_QUOTES, 'UTF-8') ?>"
                                class="inline-flex items-center gap-1.5 px-3 sm:px-3.5 py-1.5 rounded-md border border-gray-300 bg-white text-xs font-semibold text-[#272727] hover:bg-gray-50 transition shrink-0">
                                <span>Lihat Produk</span>
                                <i class="ph ph-arrow-square-out text-sm text-gray-600" aria-hidden="true"></i>
                            </a>
                        </div>
                    </div>

                    <!-- Area Pesan Scrollable -->
                    <div id="chat-messages-area" class="flex-1 min-h-0 overflow-y-auto chat-scroll px-5 sm:px-6 py-4 flex flex-col">
                        <!-- Daftar Gelembung Pesan (termasuk pemisah tanggal per hari) -->
                        <div id="chat-messages-list" class="space-y-4">
                            <?php
                            $lastRenderedDate = '';
                            if (empty($initialMessages) && $activeConv !== null):
                            ?>
                                <div class="flex items-center gap-3 mb-5">
                                    <div class="flex-1 h-px bg-gray-200"></div>
                                    <span class="bg-[#D1D5DB] text-[#374151] text-[11px] font-semibold px-3.5 py-1 rounded-full whitespace-nowrap">
                                        <?= htmlspecialchars($activeConv['date_label'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    <div class="flex-1 h-px bg-gray-200"></div>
                                </div>
                                <p class="text-center text-xs text-gray-400 py-6">
                                    Belum ada pesan. Kirim pesan pertama untuk memulai percakapan.
                                </p>
                            <?php else: ?>
                                <?php foreach ($initialMessages as $msg): ?>
                                    <?php if ($msg['date_key'] !== $lastRenderedDate): ?>
                                        <?php $lastRenderedDate = $msg['date_key']; ?>
                                        <div class="chat-date-divider flex items-center gap-3 my-2" data-date-key="<?= htmlspecialchars($msg['date_key'], ENT_QUOTES, 'UTF-8') ?>">
                                            <div class="flex-1 h-px bg-gray-200"></div>
                                            <span class="bg-[#D1D5DB] text-[#374151] text-[11px] font-semibold px-3.5 py-1 rounded-full whitespace-nowrap">
                                                <?= htmlspecialchars($msg['date_label'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <div class="flex-1 h-px bg-gray-200"></div>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($msg['sender'] === 'buyer'): ?>
                                        <!-- Pesan Keluar (Kanan - Kuning) -->
                                        <div class="flex justify-end" data-msg-id="<?= (int)$msg['id'] ?>">
                                            <div class="bg-[#FFC914] text-[#272727] rounded-xl rounded-tr-sm px-4 py-2.5 max-w-[82%] sm:max-w-[68%]">
                                                <?php if (!empty($msg['attachment_path'])): ?>
                                                    <?php if ($msg['attachment_type'] === 'gambar'): ?>
                                                        <a href="<?= htmlspecialchars($msg['attachment_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="block mb-2">
                                                            <img src="<?= htmlspecialchars($msg['attachment_path'], ENT_QUOTES, 'UTF-8') ?>"
                                                                alt="<?= htmlspecialchars($msg['attachment_name'] ?? 'Gambar', ENT_QUOTES, 'UTF-8') ?>"
                                                                class="max-h-52 rounded-md border border-black/10 object-cover" />
                                                        </a>
                                                    <?php else: ?>
                                                        <a href="<?= htmlspecialchars($msg['attachment_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"
                                                            class="inline-flex items-center gap-1.5 text-xs font-semibold underline mb-1.5 break-all">
                                                            <i class="ph ph-paperclip text-sm shrink-0" aria-hidden="true"></i>
                                                            <span><?= htmlspecialchars($msg['attachment_name'] ?? 'Lampiran', ENT_QUOTES, 'UTF-8') ?></span>
                                                        </a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($msg['text'] !== ''): ?>
                                                    <p class="text-[13px] leading-relaxed whitespace-pre-wrap break-words"><?= htmlspecialchars($msg['text'], ENT_QUOTES, 'UTF-8') ?></p>
                                                <?php endif; ?>
                                                <div class="flex items-center justify-end gap-1 mt-1.5">
                                                    <?php if (!empty($msg['is_bot'])): ?>
                                                        <span class="text-[10px] text-[#7A6210]/90 font-semibold">Asisten Toko ·</span>
                                                    <?php endif; ?>
                                                    <span class="text-[10px] text-[#7A6210] font-medium">
                                                        <?= htmlspecialchars($msg['time'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <i class="chat-read-icon ph-bold <?= !empty($msg['read']) ? 'ph-checks text-[#16A34A]' : 'ph-check text-[#16A34A]' ?> text-[11px]"
                                                        aria-label="<?= !empty($msg['read']) ? 'Dibaca' : 'Terkirim' ?>"></i>
                                                </div>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <?php
                                        $incomingRawText  = (string)$msg['text'];
                                        $incomingBotType  = null;
                                        $incomingShowText = $incomingRawText;
                                        if (!empty($msg['is_bot'])) {
                                            if (str_starts_with($incomingRawText, '[Tanya Produk] ')) {
                                                $incomingBotType  = 'product';
                                                $incomingShowText = substr($incomingRawText, strlen('[Tanya Produk] '));
                                            } elseif (str_starts_with($incomingRawText, '[Chat Toko] ')) {
                                                $incomingBotType  = 'store';
                                                $incomingShowText = substr($incomingRawText, strlen('[Chat Toko] '));
                                            }
                                        }
                                        $incomingBubbleCls = $incomingBotType === 'product'
                                            ? 'bg-[#FFFDF5] border border-[#F5E6B3] text-[#272727]'
                                            : ($incomingBotType === 'store'
                                                ? 'bg-[#F8F9FA] border border-gray-200 text-[#272727]'
                                                : 'bg-white border border-gray-200 text-[#272727]');
                                        ?>
                                        <!-- Pesan Masuk (Kiri) -->
                                        <div class="flex items-start gap-2.5" data-msg-id="<?= (int)$msg['id'] ?>">
                                            <div class="w-7 h-7 rounded-full text-white text-[10px] font-bold flex items-center justify-center shrink-0 mt-0.5 select-none overflow-hidden"
                                                style="background-color: <?= htmlspecialchars($activeConv['avatar_bg'], ENT_QUOTES, 'UTF-8') ?>;">
                                                <?php if (!empty($activeConv['avatar_img'])): ?>
                                                    <img src="<?= htmlspecialchars($activeConv['avatar_img'], ENT_QUOTES, 'UTF-8') ?>"
                                                        alt="<?= htmlspecialchars($activeConv['store_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                        class="w-full h-full object-cover" />
                                                <?php else: ?>
                                                    <?= htmlspecialchars($activeConv['initials'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="<?= $incomingBubbleCls ?> rounded-xl rounded-tl-sm px-4 py-2.5 max-w-[82%] sm:max-w-[68%]">
                                                <?php if ($incomingBotType === 'product'): ?>
                                                    <div class="inline-flex items-center gap-1 bg-[#FEF3C7] text-[#92400E] text-[10px] font-bold px-2 py-0.5 rounded-full mb-1.5">
                                                        <i class="ph ph-package text-xs" aria-hidden="true"></i>
                                                        <span>Tanya Produk</span>
                                                    </div>
                                                <?php elseif ($incomingBotType === 'store'): ?>
                                                    <div class="inline-flex items-center gap-1 bg-gray-200/80 text-gray-700 text-[10px] font-bold px-2 py-0.5 rounded-full mb-1.5">
                                                        <i class="ph ph-storefront text-xs" aria-hidden="true"></i>
                                                        <span>Chat Toko</span>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($msg['attachment_path'])): ?>
                                                    <?php if ($msg['attachment_type'] === 'gambar'): ?>
                                                        <a href="<?= htmlspecialchars($msg['attachment_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="block mb-2">
                                                            <img src="<?= htmlspecialchars($msg['attachment_path'], ENT_QUOTES, 'UTF-8') ?>"
                                                                alt="<?= htmlspecialchars($msg['attachment_name'] ?? 'Gambar', ENT_QUOTES, 'UTF-8') ?>"
                                                                class="max-h-52 rounded-md border border-gray-200 object-cover" />
                                                        </a>
                                                    <?php else: ?>
                                                        <a href="<?= htmlspecialchars($msg['attachment_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"
                                                            class="inline-flex items-center gap-1.5 text-xs font-semibold text-[#272727] underline mb-1.5 break-all">
                                                            <i class="ph ph-paperclip text-sm shrink-0" aria-hidden="true"></i>
                                                            <span><?= htmlspecialchars($msg['attachment_name'] ?? 'Lampiran', ENT_QUOTES, 'UTF-8') ?></span>
                                                        </a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <?php if ($incomingShowText !== ''): ?>
                                                    <p class="text-[13px] leading-relaxed whitespace-pre-wrap break-words"><?= htmlspecialchars($incomingShowText, ENT_QUOTES, 'UTF-8') ?></p>
                                                <?php endif; ?>
                                                <div class="mt-1.5 flex items-center gap-1.5">
                                                    <span class="text-[10px] text-gray-400 font-medium">
                                                        <?= htmlspecialchars($msg['time'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <?php if (!empty($msg['is_bot'])): ?>
                                                        <span class="text-[10px] text-gray-400 font-semibold">· Asisten Toko</span>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Footer Ruang Chat: Info Keamanan + Quick Replies + Input -->
                    <div class="shrink-0 bg-white">
                        <!-- Pemberitahuan Keamanan -->
                        <div class="px-5 sm:px-6 pt-2 pb-2.5">
                            <div class="flex items-center gap-3">
                                <div class="flex-1 h-px bg-gray-200"></div>
                                <p class="inline-flex items-center gap-1.5 text-[11px] text-gray-400 whitespace-nowrap">
                                    <i class="ph ph-shield-check text-sm text-gray-400" aria-hidden="true"></i>
                                    <span>Demi keamanan, lakukan transaksi hanya melalui Loot-E.</span>
                                </p>
                                <div class="flex-1 h-px bg-gray-200"></div>
                            </div>
                        </div>

                        <!-- Chip Balasan Cepat -->
                        <div id="chat-quick-replies" class="px-5 sm:px-6 pb-3 flex flex-wrap items-center gap-2">
                            <?php foreach ($quickReplies as $replyText): ?>
                                <button type="button"
                                    class="chat-quick-reply rounded-full border border-gray-400/80 bg-white px-3.5 py-1 text-xs font-medium text-[#272727] hover:bg-gray-50 hover:border-gray-500 transition cursor-pointer">
                                    <?= htmlspecialchars($replyText, ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            <?php endforeach; ?>
                        </div>

                        <!-- Preview Lampiran Terpilih (Muncul hanya jika user memilih file/gambar) -->
                        <div id="chat-attachment-bar" class="hidden px-5 sm:px-6 pb-2">
                            <div class="inline-flex items-center gap-2 bg-[#F4F5F7] border border-gray-200 rounded-md px-3 py-1.5 text-xs text-[#272727] max-w-full">
                                <i class="ph ph-paperclip text-gray-500 shrink-0" aria-hidden="true"></i>
                                <span id="chat-attachment-label" class="truncate max-w-[260px] font-medium"></span>
                                <button type="button" id="chat-attachment-clear" aria-label="Hapus lampiran"
                                    class="text-gray-500 hover:text-red-600 transition cursor-pointer">
                                    <i class="ph-bold ph-x text-xs" aria-hidden="true"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Bar Input Pesan -->
                        <form id="chat-send-form"
                            class="px-5 sm:px-6 py-3 border-t border-gray-200 flex items-center gap-2 bg-white">
                            <input type="file" id="chat-file-input" class="hidden" accept=".pdf,.txt,.zip" />
                            <input type="file" id="chat-image-input" class="hidden" accept="image/jpeg,image/png,image/webp" />

                            <button type="button" id="chat-attach-file-btn" aria-label="Lampirkan file"
                                class="w-8 h-8 rounded-md flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition shrink-0 cursor-pointer">
                                <i class="ph ph-paperclip text-lg" aria-hidden="true"></i>
                            </button>
                            <button type="button" id="chat-attach-image-btn" aria-label="Kirim gambar"
                                class="w-8 h-8 rounded-md flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition shrink-0 cursor-pointer">
                                <i class="ph ph-image text-lg" aria-hidden="true"></i>
                            </button>
                            <label for="chat-message-input" class="sr-only">Tulis pesan</label>
                            <input type="text" id="chat-message-input" autocomplete="off" maxlength="2000" placeholder="Tulis pesan..."
                                class="flex-1 min-w-0 border border-gray-300 rounded-md px-3.5 py-2 text-xs sm:text-[13px] text-[#272727] placeholder-gray-400 bg-white focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition" />
                            <button type="submit" id="chat-send-btn" aria-label="Kirim pesan"
                                class="w-10 h-9 rounded-md bg-[#FFC914] hover:brightness-95 text-[#272727] flex items-center justify-center transition shrink-0 cursor-pointer disabled:opacity-60">
                                <i class="ph-fill ph-paper-plane-tilt text-base" aria-hidden="true"></i>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Toast Notifikasi Error/Info -->
    <div id="chat-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-[#272727] text-white border-l-4 border-[#FFC914] px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <?php require_once 'components/footer.php'; ?>

    <script>
        (function() {
            const CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
            const POLL_INTERVAL_MS = 2500;
            const QUICK_REPLIES_PRODUCT = <?= json_encode($quickRepliesProduct, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
            const QUICK_REPLIES_STORE = <?= json_encode($quickRepliesStore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

            let conversations = <?= json_encode($conversations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
            let activeId = <?= $activeConv !== null ? (int)$activeConv['id'] : 'null' ?>;
            let lastMsgId = <?= (int)$lastInitialMsgId ?>;
            let lastDateKey = <?= json_encode($lastRenderedDate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
            let currentFilter = 'all';
            let selectedFile = null;
            let isSending = false;
            let isPolling = false;
            let pollTimer = null;
            let toastTimer = null;

            const searchInput = document.getElementById('chat-search-input');
            const filterTabs = document.querySelectorAll('.chat-filter-tab');
            const convListEl = document.getElementById('chat-conversation-list');
            const listEmptyEl = document.getElementById('chat-list-empty');
            const refreshBtn = document.getElementById('chat-refresh-btn');

            const roomEmptyEl = document.getElementById('chat-room-empty');
            const roomActiveEl = document.getElementById('chat-room-active');

            const headerAvatar = document.getElementById('chat-header-avatar');
            const headerName = document.getElementById('chat-header-name');
            const headerVerified = document.getElementById('chat-header-verified');
            const headerDot = document.getElementById('chat-header-dot');
            const headerStatus = document.getElementById('chat-header-status');
            const headerStoreBtn = document.getElementById('chat-header-store-btn');

            const productBanner = document.getElementById('chat-product-banner');
            const productImg = document.getElementById('chat-product-img');
            const productFallback = document.getElementById('chat-product-fallback');
            const productName = document.getElementById('chat-product-name');
            const productPrice = document.getElementById('chat-product-price');
            const productLink = document.getElementById('chat-product-link');

            const messagesArea = document.getElementById('chat-messages-area');
            const messagesList = document.getElementById('chat-messages-list');

            const sendForm = document.getElementById('chat-send-form');
            const sendBtn = document.getElementById('chat-send-btn');
            const messageInput = document.getElementById('chat-message-input');
            const quickRepliesEl = document.getElementById('chat-quick-replies');

            const attachFileBtn = document.getElementById('chat-attach-file-btn');
            const attachImageBtn = document.getElementById('chat-attach-image-btn');
            const fileInput = document.getElementById('chat-file-input');
            const imageInput = document.getElementById('chat-image-input');
            const attachmentBar = document.getElementById('chat-attachment-bar');
            const attachmentLabel = document.getElementById('chat-attachment-label');
            const attachmentClear = document.getElementById('chat-attachment-clear');
            const toastEl = document.getElementById('chat-toast');

            function escapeHtml(str) {
                return String(str || '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            function showToast(msg) {
                if (!toastEl) return;
                toastEl.textContent = msg;
                toastEl.classList.remove('hidden');
                clearTimeout(toastTimer);
                toastTimer = setTimeout(function() {
                    toastEl.classList.add('hidden');
                }, 3500);
            }

            function getConvById(id) {
                return conversations.find(function(c) {
                    return Number(c.id) === Number(id);
                }) || null;
            }

            function renderAvatarInner(conv) {
                if (conv.avatar_img) {
                    return '<img src="' + escapeHtml(conv.avatar_img) + '" alt="' + escapeHtml(conv.store_name) + '" class="w-full h-full object-cover" />';
                }
                return escapeHtml(conv.initials);
            }

            function buildAttachmentHtml(msg, isOutgoing) {
                if (!msg.attachment_path) return '';
                const path = escapeHtml(msg.attachment_path);
                const name = escapeHtml(msg.attachment_name || 'Lampiran');
                if (msg.attachment_type === 'gambar') {
                    const borderCls = isOutgoing ? 'border-black/10' : 'border-gray-200';
                    return (
                        '<a href="' + path + '" target="_blank" rel="noopener noreferrer" class="block mb-2">' +
                        '<img src="' + path + '" alt="' + name + '" class="max-h-52 rounded-md border ' + borderCls + ' object-cover" />' +
                        '</a>'
                    );
                }
                return (
                    '<a href="' + path + '" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 text-xs font-semibold underline mb-1.5 break-all">' +
                    '<i class="ph ph-paperclip text-sm shrink-0" aria-hidden="true"></i>' +
                    '<span>' + name + '</span>' +
                    '</a>'
                );
            }

            function buildMessageHtml(msg, conv) {
                const rawText = String(msg.text || '');
                let botType = null;
                let cleanText = rawText;

                if (msg.is_bot) {
                    if (rawText.startsWith('[Tanya Produk] ')) {
                        botType = 'product';
                        cleanText = rawText.slice('[Tanya Produk] '.length);
                    } else if (rawText.startsWith('[Chat Toko] ')) {
                        botType = 'store';
                        cleanText = rawText.slice('[Chat Toko] '.length);
                    }
                }

                const textHtml = cleanText ?
                    '<p class="text-[13px] leading-relaxed whitespace-pre-wrap break-words">' + escapeHtml(cleanText) + '</p>' :
                    '';

                if (msg.sender === 'buyer') {
                    const readIconCls = msg.read ? 'ph-checks' : 'ph-check';
                    const readLabel = msg.read ? 'Dibaca' : 'Terkirim';
                    const botTag = msg.is_bot ? '<span class="text-[10px] text-[#7A6210]/90 font-semibold">Asisten Toko ·</span>' : '';
                    return (
                        '<div class="flex justify-end" data-msg-id="' + Number(msg.id) + '">' +
                        '<div class="bg-[#FFC914] text-[#272727] rounded-xl rounded-tr-sm px-4 py-2.5 max-w-[82%] sm:max-w-[68%]">' +
                        buildAttachmentHtml(msg, true) +
                        textHtml +
                        '<div class="flex items-center justify-end gap-1 mt-1.5">' +
                        botTag +
                        '<span class="text-[10px] text-[#7A6210] font-medium">' + escapeHtml(msg.time) + '</span>' +
                        '<i class="chat-read-icon ph-bold ' + readIconCls + ' text-[#16A34A] text-[11px]" aria-label="' + readLabel + '"></i>' +
                        '</div>' +
                        '</div>' +
                        '</div>'
                    );
                }

                const bubbleCls = botType === 'product' ?
                    'bg-[#FFFDF5] border border-[#F5E6B3] text-[#272727]' :
                    (botType === 'store' ?
                        'bg-[#F8F9FA] border border-gray-200 text-[#272727]' :
                        'bg-white border border-gray-200 text-[#272727]');

                const botHeaderBadge = botType === 'product' ?
                    '<div class="inline-flex items-center gap-1 bg-[#FEF3C7] text-[#92400E] text-[10px] font-bold px-2 py-0.5 rounded-full mb-1.5"><i class="ph ph-package text-xs" aria-hidden="true"></i><span>Tanya Produk</span></div>' :
                    (botType === 'store' ?
                        '<div class="inline-flex items-center gap-1 bg-gray-200/80 text-gray-700 text-[10px] font-bold px-2 py-0.5 rounded-full mb-1.5"><i class="ph ph-storefront text-xs" aria-hidden="true"></i><span>Chat Toko</span></div>' :
                        '');

                const botBadge = msg.is_bot ? '<span class="text-[10px] text-gray-400 font-semibold">· Asisten Toko</span>' : '';
                return (
                    '<div class="flex items-start gap-2.5" data-msg-id="' + Number(msg.id) + '">' +
                    '<div class="w-7 h-7 rounded-full text-white text-[10px] font-bold flex items-center justify-center shrink-0 mt-0.5 select-none overflow-hidden" style="background-color:' + escapeHtml(conv.avatar_bg) + ';">' +
                    renderAvatarInner(conv) +
                    '</div>' +
                    '<div class="' + bubbleCls + ' rounded-xl rounded-tl-sm px-4 py-2.5 max-w-[82%] sm:max-w-[68%]">' +
                    botHeaderBadge +
                    buildAttachmentHtml(msg, false) +
                    textHtml +
                    '<div class="mt-1.5 flex items-center gap-1.5">' +
                    '<span class="text-[10px] text-gray-400 font-medium">' + escapeHtml(msg.time) + '</span>' +
                    botBadge +
                    '</div>' +
                    '</div>' +
                    '</div>'
                );
            }

            function buildDateDividerHtml(dateKey, dateLabel) {
                return (
                    '<div class="chat-date-divider flex items-center gap-3 my-2" data-date-key="' + escapeHtml(dateKey) + '">' +
                    '<div class="flex-1 h-px bg-gray-200"></div>' +
                    '<span class="bg-[#D1D5DB] text-[#374151] text-[11px] font-semibold px-3.5 py-1 rounded-full whitespace-nowrap">' +
                    escapeHtml(dateLabel) +
                    '</span>' +
                    '<div class="flex-1 h-px bg-gray-200"></div>' +
                    '</div>'
                );
            }

            function scrollToBottom(force) {
                if (!messagesArea) return;
                const nearBottom = (messagesArea.scrollHeight - messagesArea.scrollTop - messagesArea.clientHeight) < 120;
                if (force || nearBottom) {
                    messagesArea.scrollTop = messagesArea.scrollHeight;
                }
            }

            function updateHeaderAndProduct(conv) {
                if (!conv) {
                    roomEmptyEl.classList.remove('hidden');
                    roomEmptyEl.classList.add('flex');
                    roomActiveEl.classList.add('hidden');
                    roomActiveEl.classList.remove('flex');
                    return;
                }

                roomEmptyEl.classList.add('hidden');
                roomEmptyEl.classList.remove('flex');
                roomActiveEl.classList.remove('hidden');
                roomActiveEl.classList.add('flex');

                headerAvatar.style.backgroundColor = conv.avatar_bg;
                headerAvatar.innerHTML = renderAvatarInner(conv);
                headerName.textContent = conv.store_name;
                headerVerified.classList.toggle('hidden', !conv.verified);
                headerDot.classList.toggle('bg-[#22C55E]', Boolean(conv.online));
                headerDot.classList.toggle('bg-gray-300', !conv.online);
                headerStatus.textContent = conv.status_text || 'Offline';
                headerStoreBtn.setAttribute('href', conv.store_url || '#');

                if (conv.product && conv.product.name) {
                    productBanner.classList.remove('hidden');
                    productName.textContent = conv.product.name;
                    productPrice.textContent = conv.product.price;
                    productLink.setAttribute('href', conv.product.url || '#');
                    if (conv.product.image) {
                        productImg.setAttribute('src', conv.product.image);
                        productImg.setAttribute('alt', conv.product.name);
                        productImg.classList.remove('hidden');
                        productFallback.classList.add('hidden');
                    } else {
                        const safeIcon = /^ph-[a-z0-9-]+$/i.test(String(conv.product.icon || '')) ? conv.product.icon : 'ph-package';
                        productFallback.className = 'ph ' + safeIcon + ' text-xl text-gray-500';
                        productImg.classList.add('hidden');
                        productFallback.classList.remove('hidden');
                    }
                    renderQuickReplies(true);
                } else {
                    productBanner.classList.add('hidden');
                    renderQuickReplies(false);
                }
            }

            function renderQuickReplies(hasProduct) {
                if (!quickRepliesEl) return;
                const list = hasProduct ? QUICK_REPLIES_PRODUCT : QUICK_REPLIES_STORE;
                quickRepliesEl.innerHTML = list.map(function(text) {
                    return '<button type="button" class="chat-quick-reply rounded-full border border-gray-400/80 bg-white px-3.5 py-1 text-xs font-medium text-[#272727] hover:bg-gray-50 hover:border-gray-500 transition cursor-pointer">' +
                        escapeHtml(text) +
                        '</button>';
                }).join('');
            }

            function renderConversationList() {
                if (!convListEl) return;
                const keyword = (searchInput ? searchInput.value : '').trim().toLowerCase();
                const filtered = conversations.filter(function(conv) {
                    const matchSearch = !keyword ||
                        conv.store_name.toLowerCase().includes(keyword) ||
                        (conv.last_message || '').toLowerCase().includes(keyword);
                    const matchFilter = currentFilter === 'all' || Number(conv.unread) > 0;
                    return matchSearch && matchFilter;
                });

                if (filtered.length === 0) {
                    convListEl.innerHTML = '';
                    listEmptyEl.classList.remove('hidden');
                    return;
                }

                listEmptyEl.classList.add('hidden');
                convListEl.innerHTML = filtered.map(function(conv) {
                    const isActive = Number(conv.id) === Number(activeId);
                    const unreadCount = Number(conv.unread) || 0;
                    const rowCls = isActive ? 'bg-[#FEFBF0]' : 'bg-white hover:bg-gray-50';
                    const barCls = isActive ? '' : 'hidden';
                    const badgeHtml = unreadCount > 0 ?
                        '<span class="chat-unread-badge min-w-[18px] h-[18px] px-1 rounded-full bg-[#FFC914] text-[#272727] text-[10px] font-extrabold flex items-center justify-center shrink-0">' + (unreadCount > 99 ? '99+' : unreadCount) + '</span>' :
                        '';

                    return (
                        '<button type="button" role="option" aria-selected="' + (isActive ? 'true' : 'false') + '" data-conv-id="' + Number(conv.id) + '" ' +
                        'class="chat-conv-item relative w-full text-left px-5 py-3.5 flex items-center gap-3 transition cursor-pointer ' + rowCls + '">' +
                        '<span class="chat-active-bar absolute left-0 top-0 bottom-0 w-[3px] bg-[#FFC914] ' + barCls + '" aria-hidden="true"></span>' +
                        '<div class="w-10 h-10 rounded-full text-white text-xs font-bold flex items-center justify-center shrink-0 select-none overflow-hidden" style="background-color:' + escapeHtml(conv.avatar_bg) + ';">' +
                        renderAvatarInner(conv) +
                        '</div>' +
                        '<div class="min-w-0 flex-1">' +
                        '<div class="flex items-center justify-between gap-2">' +
                        '<span class="text-[13px] font-bold text-[#272727] truncate">' + escapeHtml(conv.store_name) + '</span>' +
                        '<span class="chat-item-time text-[11px] text-gray-400 shrink-0">' + escapeHtml(conv.last_time) + '</span>' +
                        '</div>' +
                        '<div class="flex items-center justify-between gap-2 mt-0.5">' +
                        '<p class="chat-item-preview text-xs text-gray-500 truncate">' + escapeHtml(conv.last_message) + '</p>' +
                        badgeHtml +
                        '</div>' +
                        '</div>' +
                        '</button>'
                    );
                }).join('');
            }

            function renderAllMessages(messages, conv) {
                if (!messagesList) return;
                lastDateKey = '';
                lastMsgId = 0;

                if (!messages || messages.length === 0) {
                    messagesList.innerHTML =
                        buildDateDividerHtml('', conv ? conv.date_label : 'Hari ini') +
                        '<p class="chat-no-msg text-center text-xs text-gray-400 py-6">Belum ada pesan. Kirim pesan pertama untuk memulai percakapan.</p>';
                    return;
                }

                const chunks = [];
                messages.forEach(function(msg) {
                    if (msg.date_key && msg.date_key !== lastDateKey) {
                        lastDateKey = msg.date_key;
                        chunks.push(buildDateDividerHtml(msg.date_key, msg.date_label));
                    }
                    chunks.push(buildMessageHtml(msg, conv));
                    if (Number(msg.id) > lastMsgId) {
                        lastMsgId = Number(msg.id);
                    }
                });
                messagesList.innerHTML = chunks.join('');
                scrollToBottom(true);
            }

            function appendNewMessages(newMessages, conv) {
                if (!messagesList || !Array.isArray(newMessages) || newMessages.length === 0) return;

                const emptyHint = messagesList.querySelector('.chat-no-msg');
                if (emptyHint) emptyHint.remove();

                let appended = false;
                newMessages.forEach(function(msg) {
                    if (messagesList.querySelector('[data-msg-id="' + Number(msg.id) + '"]')) {
                        return;
                    }
                    if (msg.date_key && msg.date_key !== lastDateKey) {
                        lastDateKey = msg.date_key;
                        messagesList.insertAdjacentHTML('beforeend', buildDateDividerHtml(msg.date_key, msg.date_label));
                    }
                    messagesList.insertAdjacentHTML('beforeend', buildMessageHtml(msg, conv));
                    if (Number(msg.id) > lastMsgId) {
                        lastMsgId = Number(msg.id);
                    }
                    appended = true;
                });

                if (appended) {
                    scrollToBottom(false);
                }
            }

            function syncReadChecks(readIds) {
                if (!Array.isArray(readIds) || readIds.length === 0) return;
                readIds.forEach(function(id) {
                    const row = messagesList.querySelector('[data-msg-id="' + Number(id) + '"]');
                    if (!row) return;
                    const icon = row.querySelector('.chat-read-icon');
                    if (icon) {
                        icon.classList.remove('ph-check');
                        icon.classList.add('ph-checks');
                        icon.setAttribute('aria-label', 'Dibaca');
                    }
                });
            }

            async function loadConversationMessages(convId, fullReload) {
                if (!convId) return;
                const afterParam = fullReload ? 0 : lastMsgId;
                const url = 'chat_api.php?action=messages&id_percakapan=' + encodeURIComponent(convId) + '&after_id=' + encodeURIComponent(afterParam);

                const res = await fetch(url, {
                    credentials: 'same-origin'
                });
                if (!res.ok) return;
                const data = await res.json();
                if (!data || !data.ok) return;

                // Pastikan user belum berpindah percakapan saat fetch berlangsung
                if (Number(activeId) !== Number(convId)) return;

                if (data.conversation) {
                    const idx = conversations.findIndex(function(c) {
                        return Number(c.id) === Number(convId);
                    });
                    if (idx !== -1) {
                        conversations[idx] = data.conversation;
                    }
                    updateHeaderAndProduct(data.conversation);
                }

                const conv = getConvById(convId);
                if (fullReload) {
                    renderAllMessages(data.messages || [], conv);
                } else {
                    appendNewMessages(data.messages || [], conv);
                }
                syncReadChecks(data.read_ids || []);
            }

            async function pollUpdates() {
                if (isPolling || document.hidden) return;
                isPolling = true;
                try {
                    const listRes = await fetch('chat_api.php?action=list', {
                        credentials: 'same-origin'
                    });
                    if (listRes.ok) {
                        const listData = await listRes.json();
                        if (listData && listData.ok && Array.isArray(listData.conversations)) {
                            conversations = listData.conversations;
                            if (activeId === null && conversations.length > 0) {
                                activeId = conversations[0].id;
                                updateHeaderAndProduct(conversations[0]);
                                await loadConversationMessages(activeId, true);
                            }
                            renderConversationList();
                        }
                    }

                    if (activeId !== null) {
                        await loadConversationMessages(activeId, false);
                    }
                } catch (err) {
                    // Abaikan sementara saat koneksi putus; akan dicoba lagi pada siklus polling berikutnya
                } finally {
                    isPolling = false;
                }
            }

            function startPolling() {
                stopPolling();
                pollTimer = setInterval(pollUpdates, POLL_INTERVAL_MS);
            }

            function stopPolling() {
                if (pollTimer !== null) {
                    clearInterval(pollTimer);
                    pollTimer = null;
                }
            }

            function clearAttachment() {
                selectedFile = null;
                if (fileInput) fileInput.value = '';
                if (imageInput) imageInput.value = '';
                if (attachmentBar) attachmentBar.classList.add('hidden');
                if (attachmentLabel) attachmentLabel.textContent = '';
            }

            function handleFilePicked(inputEl) {
                const file = inputEl && inputEl.files && inputEl.files[0] ? inputEl.files[0] : null;
                if (!file) return;
                selectedFile = file;
                if (attachmentLabel) attachmentLabel.textContent = file.name;
                if (attachmentBar) attachmentBar.classList.remove('hidden');
                if (messageInput) messageInput.focus();
            }

            // Event: Klik percakapan di sidebar
            if (convListEl) {
                convListEl.addEventListener('click', function(e) {
                    const btn = e.target.closest('.chat-conv-item');
                    if (!btn) return;
                    const nextId = Number(btn.dataset.convId || 0);
                    if (!nextId || nextId === Number(activeId)) return;

                    activeId = nextId;
                    const conv = getConvById(nextId);
                    if (conv) {
                        conv.unread = 0;
                        updateHeaderAndProduct(conv);
                    }
                    clearAttachment();
                    renderConversationList();
                    loadConversationMessages(nextId, true);
                });
            }

            // Event: Tab filter Semua / Belum dibaca
            filterTabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    currentFilter = tab.dataset.filter || 'all';
                    filterTabs.forEach(function(t) {
                        const active = t === tab;
                        t.setAttribute('aria-selected', active ? 'true' : 'false');
                        t.classList.toggle('font-bold', active);
                        t.classList.toggle('text-[#272727]', active);
                        t.classList.toggle('border-[#FFC914]', active);
                        t.classList.toggle('font-medium', !active);
                        t.classList.toggle('text-gray-500', !active);
                        t.classList.toggle('border-transparent', !active);
                    });
                    renderConversationList();
                });
            });

            if (searchInput) {
                searchInput.addEventListener('input', renderConversationList);
            }

            if (refreshBtn) {
                refreshBtn.addEventListener('click', function() {
                    pollUpdates();
                });
            }

            async function sendChatMessage(rawText, isQuickReply) {
                if (isSending || !activeId) return;

                const text = String(rawText || '').trim();
                const fileToSend = isQuickReply ? null : selectedFile;
                if (!text && !fileToSend) return;

                isSending = true;
                if (sendBtn) sendBtn.disabled = true;

                try {
                    const formData = new FormData();
                    formData.append('action', 'send');
                    formData.append('csrf_token', CSRF_TOKEN);
                    formData.append('id_percakapan', String(activeId));
                    formData.append('isi_pesan', text);
                    formData.append('is_quick_reply', isQuickReply ? '1' : '0');
                    if (fileToSend) {
                        formData.append('lampiran', fileToSend);
                    }

                    const res = await fetch('chat_api.php', {
                        method: 'POST',
                        body: formData,
                        credentials: 'same-origin'
                    });
                    const data = await res.json();

                    if (!res.ok || !data || !data.ok) {
                        showToast((data && data.error) ? data.error : 'Gagal mengirim pesan.');
                        return;
                    }

                    const conv = getConvById(activeId);
                    if (conv) {
                        conv.last_message = data.preview || text;
                        conv.last_time = data.last_time || '';
                        conversations = [conv].concat(conversations.filter(function(c) {
                            return Number(c.id) !== Number(activeId);
                        }));
                    }

                    if (!isQuickReply && messageInput) {
                        messageInput.value = '';
                        clearAttachment();
                    }

                    appendNewMessages([data.message], conv);
                    scrollToBottom(true);
                    renderConversationList();

                    if (data.bot_reply && conv) {
                        const sentConvId = activeId;
                        setTimeout(function() {
                            if (Number(activeId) !== Number(sentConvId)) return;
                            appendNewMessages([data.bot_reply], conv);
                            scrollToBottom(true);
                        }, 350);
                    }
                } catch (err) {
                    showToast('Koneksi bermasalah. Gagal mengirim pesan.');
                } finally {
                    isSending = false;
                    if (sendBtn) sendBtn.disabled = false;
                    if (messageInput) messageInput.focus();
                }
            }

            // Event: Quick Replies -> langsung kirim & dijawab otomatis oleh chatbot tanpa menunggu penjual online
            if (quickRepliesEl) {
                quickRepliesEl.addEventListener('click', function(e) {
                    const btn = e.target.closest('.chat-quick-reply');
                    if (!btn) return;
                    sendChatMessage(btn.textContent.trim(), true);
                });
            }

            // Event: Lampiran file & gambar
            if (attachFileBtn && fileInput) {
                attachFileBtn.addEventListener('click', function() {
                    fileInput.click();
                });
                fileInput.addEventListener('change', function() {
                    handleFilePicked(fileInput);
                });
            }
            if (attachImageBtn && imageInput) {
                attachImageBtn.addEventListener('click', function() {
                    imageInput.click();
                });
                imageInput.addEventListener('change', function() {
                    handleFilePicked(imageInput);
                });
            }
            if (attachmentClear) {
                attachmentClear.addEventListener('click', clearAttachment);
            }

            // Event: Kirim Pesan Manual ke Backend
            if (sendForm && messageInput) {
                sendForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    sendChatMessage(messageInput.value, false);
                });
            }

            document.addEventListener('visibilitychange', function() {
                if (!document.hidden) {
                    pollUpdates();
                }
            });

            scrollToBottom(true);
            startPolling();
        })();
    </script>
</body>

</html>