<?php
// chat_api.php - API JSON Real-Time Chat (AJAX Short Polling) Loot-E
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once LOOTE_ROOT . '/includes/chat_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function chatJsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isLoggedIn()) {
    chatJsonResponse(['ok' => false, 'error' => 'Sesi login telah berakhir. Silakan masuk kembali.'], 401);
}

if (hasRole('admin')) {
    chatJsonResponse(['ok' => false, 'error' => 'Akses chat hanya tersedia untuk akun pengguna.'], 403);
}

$userId = (int)$_SESSION['user_id'];

try {
    $db = getDbConnection();
    ensureChatSchema($db);
} catch (Throwable $e) {
    chatJsonResponse(['ok' => false, 'error' => 'Gagal terhubung ke layanan database.'], 500);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = trim((string)($_REQUEST['action'] ?? ''));

// ==========================================================
// GET: Daftar Percakapan (Polling Sidebar & Unread Badge)
// ==========================================================
if ($method === 'GET' && $action === 'list') {
    try {
        chatTouchPresence($db, $userId);
        $conversations = chatFetchConversations($db, $userId);
        chatJsonResponse([
            'ok'            => true,
            'conversations' => $conversations,
            'server_time'   => time(),
        ]);
    } catch (Throwable $e) {
        chatJsonResponse(['ok' => false, 'error' => 'Gagal memuat daftar percakapan.'], 500);
    }
}

// ==========================================================
// GET: Ambil Pesan Percakapan (Incremental Polling via after_id)
// ==========================================================
if ($method === 'GET' && $action === 'messages') {
    $convId  = (int)($_GET['id_percakapan'] ?? 0);
    $afterId = max(0, (int)($_GET['after_id'] ?? 0));

    if ($convId <= 0) {
        chatJsonResponse(['ok' => false, 'error' => 'ID percakapan tidak valid.'], 400);
    }

    try {
        // Pastikan user adalah peserta percakapan
        $stmtCheck = $db->prepare("
            SELECT id, id_pembeli, id_penjual
            FROM percakapan
            WHERE id = ? AND (id_pembeli = ? OR id_penjual = ?)
            LIMIT 1
        ");
        $stmtCheck->execute([$convId, $userId, $userId]);
        $convRow = $stmtCheck->fetch();

        if (!$convRow) {
            chatJsonResponse(['ok' => false, 'error' => 'Percakapan tidak ditemukan atau akses ditolak.'], 403);
        }

        chatTouchPresence($db, $userId);
        chatMarkAsRead($db, $convId, $userId);

        $messages = chatFetchMessages($db, $convId, $userId, $afterId);

        // Ambil daftar ID pesan keluar milik user yang sudah dibaca lawan bicara (untuk sync centang)
        $stmtRead = $db->prepare("
            SELECT id
            FROM pesan
            WHERE id_percakapan = ?
              AND id_pengirim = ?
              AND dibaca_at IS NOT NULL
            ORDER BY id DESC
            LIMIT 100
        ");
        $stmtRead->execute([$convId, $userId]);
        $readIds = array_map('intval', array_column($stmtRead->fetchAll(), 'id'));

        // Ambil status kehadiran lawan bicara terbaru
        $allConvs   = chatFetchConversations($db, $userId);
        $activeMeta = null;
        foreach ($allConvs as $c) {
            if ((int)$c['id'] === $convId) {
                $activeMeta = $c;
                break;
            }
        }

        chatJsonResponse([
            'ok'           => true,
            'messages'     => $messages,
            'read_ids'     => $readIds,
            'conversation' => $activeMeta,
        ]);
    } catch (Throwable $e) {
        chatJsonResponse(['ok' => false, 'error' => 'Gagal memuat pesan percakapan.'], 500);
    }
}

// ==========================================================
// POST: Validasi CSRF untuk semua aksi mutasi
// ==========================================================
if ($method === 'POST') {
    $csrfToken = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!verifyChatCsrfToken($csrfToken)) {
        chatJsonResponse(['ok' => false, 'error' => 'Token keamanan tidak valid. Muat ulang halaman dan coba lagi.'], 403);
    }

    // ----------------------------------------------------------
    // POST action=send : Kirim pesan teks dan/atau lampiran
    // ----------------------------------------------------------
    if ($action === 'send') {
        $convId  = (int)($_POST['id_percakapan'] ?? 0);
        $isiText = trim((string)($_POST['isi_pesan'] ?? ''));

        if ($convId <= 0) {
            chatJsonResponse(['ok' => false, 'error' => 'Percakapan tujuan tidak valid.'], 400);
        }

        if (mb_strlen($isiText) > 2000) {
            chatJsonResponse(['ok' => false, 'error' => 'Pesan maksimal 2.000 karakter.'], 422);
        }

        $upload = ['ok' => true, 'has_file' => false];
        if (isset($_FILES['lampiran'])) {
            $upload = chatHandleAttachmentUpload($_FILES['lampiran']);
            if (!$upload['ok']) {
                chatJsonResponse(['ok' => false, 'error' => $upload['error']], 422);
            }
        }

        if ($isiText === '' && empty($upload['has_file'])) {
            chatJsonResponse(['ok' => false, 'error' => 'Tulis pesan atau pilih lampiran terlebih dahulu.'], 422);
        }

        try {
            $stmtCheck = $db->prepare("
                SELECT id
                FROM percakapan
                WHERE id = ? AND (id_pembeli = ? OR id_penjual = ?)
                LIMIT 1
            ");
            $stmtCheck->execute([$convId, $userId, $userId]);
            if (!$stmtCheck->fetch()) {
                chatJsonResponse(['ok' => false, 'error' => 'Anda tidak memiliki akses ke percakapan ini.'], 403);
            }

            $attachPath = !empty($upload['has_file']) ? (string)$upload['path'] : null;
            $attachName = !empty($upload['has_file']) ? (string)$upload['name'] : null;
            $attachType = !empty($upload['has_file']) ? (string)$upload['type'] : null;

            $previewText = $isiText !== ''
                ? mb_substr($isiText, 0, 480)
                : ($attachType === 'gambar' ? '[Gambar] ' . $attachName : '[Lampiran] ' . $attachName);

            $db->beginTransaction();

            $stmtIns = $db->prepare("
                INSERT INTO pesan (id_percakapan, id_pengirim, isi_pesan, lampiran_path, lampiran_nama, lampiran_tipe)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmtIns->execute([$convId, $userId, $isiText, $attachPath, $attachName, $attachType]);
            $msgId = (int)$db->lastInsertId();

            $stmtUpd = $db->prepare("
                UPDATE percakapan
                SET last_message = ?, last_message_at = NOW()
                WHERE id = ?
            ");
            $stmtUpd->execute([$previewText, $convId]);

            chatTouchPresence($db, $userId);
            $db->commit();

            $stmtFetch = $db->prepare("
                SELECT id, id_pengirim, isi_pesan, lampiran_path, lampiran_nama, lampiran_tipe, is_bot, dibaca_at, created_at
                FROM pesan
                WHERE id = ?
                LIMIT 1
            ");
            $stmtFetch->execute([$msgId]);
            $row = $stmtFetch->fetch();

            // Balasan otomatis Asisten Toko (ala Shopee):
            // jika berasal dari klik opsi quick reply, chatbot SELALU langsung menjawab tanpa menunggu penjual online
            $isQuickReply = (($_POST['is_quick_reply'] ?? '0') === '1');
            $botReply     = null;
            if ($isiText !== '') {
                $botReply = chatTryInsertBotAutoReply($db, $convId, $userId, $isiText, $isQuickReply);
            }

            chatJsonResponse([
                'ok'        => true,
                'last_time' => $botReply ? $botReply['last_time'] : chatFormatSidebarTime($row['created_at'] ?? null),
                'preview'   => $botReply ? $botReply['preview'] : $previewText,
                'message'   => [
                    'id'              => (int)$row['id'],
                    'sender'          => 'buyer',
                    'text'            => (string)$row['isi_pesan'],
                    'time'            => chatFormatBubbleTime($row['created_at'] ?? null),
                    'date_key'        => !empty($row['created_at']) ? date('Y-m-d', strtotime($row['created_at'])) : date('Y-m-d'),
                    'date_label'      => chatFormatDateLabel($row['created_at'] ?? null),
                    'read'            => false,
                    'is_bot'          => false,
                    'attachment_path' => $row['lampiran_path'] !== null ? (string)$row['lampiran_path'] : null,
                    'attachment_name' => $row['lampiran_nama'] !== null ? (string)$row['lampiran_nama'] : null,
                    'attachment_type' => $row['lampiran_tipe'] !== null ? (string)$row['lampiran_tipe'] : null,
                ],
                'bot_reply' => $botReply,
            ]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            chatJsonResponse(['ok' => false, 'error' => 'Gagal mengirim pesan. Silakan coba lagi.'], 500);
        }
    }

    // ----------------------------------------------------------
    // POST action=start : Mulai atau buka percakapan baru
    // ----------------------------------------------------------
    if ($action === 'start') {
        $sellerId  = (int)($_POST['seller_id'] ?? 0);
        $productId = (int)($_POST['product_id'] ?? 0);

        try {
            if ($sellerId <= 0 && $productId > 0) {
                $stmtP = $db->prepare("SELECT id_penjual FROM produk WHERE id = ? LIMIT 1");
                $stmtP->execute([$productId]);
                $pRow = $stmtP->fetch();
                if ($pRow) {
                    $sellerId = (int)$pRow['id_penjual'];
                }
            }

            $res = chatGetOrCreateConversation($db, $userId, $sellerId, $productId > 0 ? $productId : null);
            if (!$res['ok']) {
                chatJsonResponse(['ok' => false, 'error' => $res['error']], 422);
            }

            chatJsonResponse([
                'ok'            => true,
                'id_percakapan' => (int)$res['id'],
            ]);
        } catch (Throwable $e) {
            chatJsonResponse(['ok' => false, 'error' => 'Gagal memulai percakapan.'], 500);
        }
    }
}

chatJsonResponse(['ok' => false, 'error' => 'Aksi tidak dikenali.'], 400);
