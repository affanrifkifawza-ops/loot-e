<?php
// includes/chat_helper.php - Helper Backend Chat Real-Time Buyer & Seller Loot-E
declare(strict_types=1);

/**
 * Pastikan tabel percakapan dan pesan tersedia di database tanpa perlu import manual.
 */
function ensureChatSchema(PDO $db): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `percakapan` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `id_pembeli` INT NOT NULL,
              `id_penjual` INT NOT NULL,
              `id_produk` INT DEFAULT NULL,
              `last_message` VARCHAR(500) DEFAULT NULL,
              `last_message_at` TIMESTAMP NULL DEFAULT NULL,
              `last_seen_pembeli` DATETIME DEFAULT NULL,
              `last_seen_penjual` DATETIME DEFAULT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_percakapan_pair` (`id_pembeli`, `id_penjual`),
              KEY `idx_percakapan_pembeli` (`id_pembeli`, `last_message_at`),
              KEY `idx_percakapan_penjual` (`id_penjual`, `last_message_at`),
              KEY `idx_percakapan_produk` (`id_produk`),
              CONSTRAINT `fk_percakapan_pembeli` FOREIGN KEY (`id_pembeli`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_percakapan_penjual` FOREIGN KEY (`id_penjual`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
              CONSTRAINT `fk_percakapan_produk` FOREIGN KEY (`id_produk`) REFERENCES `produk` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `pesan` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `id_percakapan` INT NOT NULL,
              `id_pengirim` INT NOT NULL,
              `isi_pesan` TEXT NOT NULL,
              `lampiran_path` VARCHAR(255) DEFAULT NULL,
              `lampiran_nama` VARCHAR(255) DEFAULT NULL,
              `lampiran_tipe` ENUM('gambar', 'file') DEFAULT NULL,
              `is_bot` TINYINT(1) NOT NULL DEFAULT 0,
              `dibaca_at` DATETIME DEFAULT NULL,
              `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              KEY `idx_pesan_percakapan_id` (`id_percakapan`, `id`),
              KEY `idx_pesan_unread` (`id_percakapan`, `id_pengirim`, `dibaca_at`),
              CONSTRAINT `fk_pesan_percakapan` FOREIGN KEY (`id_percakapan`) REFERENCES `percakapan` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_pesan_pengirim` FOREIGN KEY (`id_pengirim`) REFERENCES `pengguna` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $colCheck = $db->query("SHOW COLUMNS FROM `pesan` LIKE 'is_bot'");
        if ($colCheck && !$colCheck->fetch()) {
            $db->exec("ALTER TABLE `pesan` ADD COLUMN `is_bot` TINYINT(1) NOT NULL DEFAULT 0 AFTER `lampiran_tipe`");
        }
    } catch (PDOException $e) {
        // Lewati bila user DB produksi tidak diberi hak DDL (skema sudah tersedia di db_loote.sql)
    }
}

/**
 * Ambil atau buat CSRF token khusus chat.
 */
function getChatCsrfToken(): string
{
    if (empty($_SESSION['csrf_chat'])) {
        $_SESSION['csrf_chat'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_chat'];
}

/**
 * Validasi CSRF token chat.
 */
function verifyChatCsrfToken(string $token): bool
{
    $expected = (string)($_SESSION['csrf_chat'] ?? '');
    return $expected !== '' && $token !== '' && hash_equals($expected, $token);
}

/**
 * Hasilkan inisial 2 huruf dari nama pengguna/toko.
 */
function chatInitials(string $nama): string
{
    $clean = trim(preg_replace('/\s+/', ' ', $nama) ?? '');
    if ($clean === '') {
        return 'US';
    }
    $parts = explode(' ', $clean);
    if (count($parts) >= 2) {
        return strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
    }
    return strtoupper(mb_substr($clean, 0, 2));
}

/**
 * Warna avatar deterministik sesuai palet desain chat Loot-E.
 */
function chatAvatarColor(int $userId): string
{
    $palette = ['#333333', '#244363', '#3F8456', '#4A4A4A', '#6B4226', '#3B4252'];
    return $palette[abs($userId) % count($palette)];
}

/**
 * Format timestamp sidebar (HH.mm untuk hari ini, Kemarin, atau d M).
 */
function chatFormatSidebarTime(?string $datetime): string
{
    if ($datetime === null || $datetime === '') {
        return '';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '';
    }
    $today     = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $msgDate   = date('Y-m-d', $ts);

    if ($msgDate === $today) {
        return date('H.i', $ts);
    }
    if ($msgDate === $yesterday) {
        return 'Kemarin';
    }
    $months = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    return date('j', $ts) . ' ' . ($months[(int)date('n', $ts)] ?? date('M', $ts));
}

/**
 * Format jam pesan di dalam bubble (HH.mm).
 */
function chatFormatBubbleTime(?string $datetime): string
{
    if ($datetime === null || $datetime === '') {
        return '';
    }
    $ts = strtotime($datetime);
    return $ts !== false ? date('H.i', $ts) : '';
}

/**
 * Format label pemisah tanggal Bahasa Indonesia (contoh: "Hari ini, 2 Desember 2026").
 */
function chatFormatDateLabel(?string $datetime): string
{
    $ts = ($datetime !== null && $datetime !== '') ? strtotime($datetime) : time();
    if ($ts === false) {
        $ts = time();
    }
    $months = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    $dateFormatted = date('j', $ts) . ' ' . ($months[(int)date('n', $ts)] ?? date('F', $ts)) . ' ' . date('Y', $ts);
    $msgDate       = date('Y-m-d', $ts);

    if ($msgDate === date('Y-m-d')) {
        return 'Hari ini, ' . $dateFormatted;
    }
    if ($msgDate === date('Y-m-d', strtotime('-1 day'))) {
        return 'Kemarin, ' . $dateFormatted;
    }
    return $dateFormatted;
}

/**
 * Hitung status online berdasarkan last_seen lawan bicara (online jika aktif <= 60 detik terakhir).
 */
function chatResolvePresence(?string $lastSeen): array
{
    if ($lastSeen === null || $lastSeen === '') {
        return ['online' => false, 'status_text' => 'Offline'];
    }
    $ts = strtotime($lastSeen);
    if ($ts === false) {
        return ['online' => false, 'status_text' => 'Offline'];
    }
    $diff = time() - $ts;
    if ($diff <= 60) {
        return ['online' => true, 'status_text' => 'Online'];
    }
    if ($diff < 3600) {
        $mins = max(1, (int)floor($diff / 60));
        return ['online' => false, 'status_text' => 'Aktif ' . $mins . ' menit lalu'];
    }
    if ($diff < 86400) {
        $hours = max(1, (int)floor($diff / 3600));
        return ['online' => false, 'status_text' => 'Aktif ' . $hours . ' jam lalu'];
    }
    return ['online' => false, 'status_text' => 'Offline'];
}

/**
 * Perbarui heartbeat kehadiran user pada semua percakapan miliknya.
 */
function chatTouchPresence(PDO $db, int $userId): void
{
    $stmtPembeli = $db->prepare("UPDATE percakapan SET last_seen_pembeli = NOW() WHERE id_pembeli = ?");
    $stmtPembeli->execute([$userId]);

    $stmtPenjual = $db->prepare("UPDATE percakapan SET last_seen_penjual = NOW() WHERE id_penjual = ?");
    $stmtPenjual->execute([$userId]);
}

/**
 * Cari atau buat percakapan antara user login dan lawan bicara (dengan opsi konteks produk).
 * Menerapkan BR-01: tidak boleh membuat percakapan dengan diri sendiri.
 */
function chatGetOrCreateConversation(PDO $db, int $currentUserId, int $otherUserId, ?int $productId = null, bool $fromStore = false, bool $asSeller = false): array
{
    if ($otherUserId <= 0 || $otherUserId === $currentUserId) {
        return ['ok' => false, 'error' => 'Tidak dapat memulai percakapan dengan akun sendiri.'];
    }

    // Pastikan lawan bicara ada dan bukan admin
    $stmtUser = $db->prepare("SELECT id, nama, peran, status_akun FROM pengguna WHERE id = ? LIMIT 1");
    $stmtUser->execute([$otherUserId]);
    $otherUser = $stmtUser->fetch();
    if (!$otherUser || ($otherUser['peran'] ?? 'user') === 'admin') {
        return ['ok' => false, 'error' => 'Pengguna tujuan tidak ditemukan.'];
    }

    // Validasi produk jika diberikan (milik penjual terkait)
    $validProductId = null;
    $prodRow        = null;
    $productOwnerId = $asSeller ? $currentUserId : $otherUserId;
    if (!$fromStore && $productId !== null && $productId > 0) {
        $stmtProd = $db->prepare("SELECT id, id_penjual, nama_produk, harga FROM produk WHERE id = ? AND id_penjual = ? LIMIT 1");
        $stmtProd->execute([$productId, $productOwnerId]);
        $prodRow = $stmtProd->fetch() ?: null;
        if ($prodRow) {
            $validProductId = (int)$prodRow['id'];
        }
    }

    // Cek apakah sudah ada percakapan di antara kedua user (dalam urutan mana pun)
    $stmtFind = $db->prepare("
        SELECT id, id_penjual, id_produk
        FROM percakapan
        WHERE (id_pembeli = ? AND id_penjual = ?)
           OR (id_pembeli = ? AND id_penjual = ?)
        LIMIT 1
    ");
    $stmtFind->execute([$currentUserId, $otherUserId, $otherUserId, $currentUserId]);
    $existing = $stmtFind->fetch();

    if ($existing) {
        $convId          = (int)$existing['id'];
        $existingProdId  = (int)($existing['id_produk'] ?? 0);
        $convSellerId    = (int)$existing['id_penjual'];

        $stmtCount = $db->prepare("SELECT COUNT(*) FROM pesan WHERE id_percakapan = ?");
        $stmtCount->execute([$convId]);
        $msgCount = (int)$stmtCount->fetchColumn();

        if ($asSeller) {
            if ($validProductId !== null && $existingProdId !== $validProductId) {
                $stmtUpd = $db->prepare("UPDATE percakapan SET id_produk = ? WHERE id = ?");
                $stmtUpd->execute([$validProductId, $convId]);
            }
        } elseif ($fromStore) {
            // Dari profile_publik.php (Chat Umum Toko): lepaskan konteks produk lama agar banner produk tidak tampil
            if ($existingProdId !== 0) {
                $stmtClr = $db->prepare("UPDATE percakapan SET id_produk = NULL WHERE id = ?");
                $stmtClr->execute([$convId]);
                chatInsertBotGreeting($db, $convId, $convSellerId, (string)$otherUser['nama'], null);
            } elseif ($msgCount === 0) {
                chatInsertBotGreeting($db, $convId, $convSellerId, (string)$otherUser['nama'], null);
            }
        } elseif ($validProductId !== null) {
            // Dari detail_produk.php (Tanya Produk): pasang/perbarui konteks produk dan kirim sapaan konteks produk
            if ($existingProdId !== $validProductId) {
                $stmtUpd = $db->prepare("UPDATE percakapan SET id_produk = ? WHERE id = ?");
                $stmtUpd->execute([$validProductId, $convId]);
                chatInsertBotGreeting($db, $convId, $convSellerId, (string)$otherUser['nama'], $prodRow);
            } elseif ($msgCount === 0) {
                chatInsertBotGreeting($db, $convId, $convSellerId, (string)$otherUser['nama'], $prodRow);
            }
        } elseif ($msgCount === 0) {
            chatInsertBotGreeting($db, $convId, $convSellerId, (string)$otherUser['nama'], null);
        }

        return ['ok' => true, 'id' => $convId];
    }

    if ($asSeller) {
        $stmtInsert = $db->prepare("
            INSERT INTO percakapan (id_pembeli, id_penjual, id_produk, last_seen_penjual)
            VALUES (?, ?, ?, NOW())
        ");
        $stmtInsert->execute([$otherUserId, $currentUserId, $validProductId]);
        $newConvId = (int)$db->lastInsertId();

        return ['ok' => true, 'id' => $newConvId];
    }

    $stmtInsert = $db->prepare("
        INSERT INTO percakapan (id_pembeli, id_penjual, id_produk, last_seen_pembeli)
        VALUES (?, ?, ?, NOW())
    ");
    $stmtInsert->execute([$currentUserId, $otherUserId, $validProductId]);
    $newConvId = (int)$db->lastInsertId();

    // Kirim sapaan otomatis dari Asisten Toko (berbeda antara mode Produk vs mode Toko)
    chatInsertBotGreeting($db, $newConvId, $otherUserId, (string)$otherUser['nama'], $prodRow);

    return ['ok' => true, 'id' => $newConvId];
}

/**
 * Sisipkan pesan sapaan otomatis dari Asisten Toko saat percakapan dibuka.
 * - Mode Produk (dari detail_produk.php): fokus menanyakan ketersediaan, kondisi, dan garansi produk spesifik.
 * - Mode Toko (dari profile_publik.php): fokus layanan toko, katalog, jam operasional, dan pengiriman.
 */
function chatInsertBotGreeting(PDO $db, int $convId, int $sellerId, string $storeName, ?array $product = null): void
{
    if ($product !== null && !empty($product['nama_produk'])) {
        $hargaFmt = 'Rp' . number_format((int)($product['harga'] ?? 0), 0, ',', '.');
        $greeting = "[Tanya Produk] Halo Kak! Terima kasih sudah tertarik dengan {$product['nama_produk']} ({$hargaFmt}) di {$storeName}.\n"
            . "Ada yang ingin ditanyakan mengenai ketersediaan stok, kondisi fisik/fungsi, kelengkapan, atau garansi produk ini? "
            . "Silakan pilih pertanyaan cepat di bawah atau tulis pesan langsung ya.";
    } else {
        $greeting = "[Chat Toko] Halo Kak! Selamat datang di toko {$storeName}.\n"
            . "Ada yang bisa kami bantu seputar katalog produk, jam operasional, pengiriman, atau opsi nego/barter di toko kami? "
            . "Silakan pilih pertanyaan cepat di bawah atau tulis pesan langsung, penjual akan segera membalas.";
    }

    $stmtIns = $db->prepare("
        INSERT INTO pesan (id_percakapan, id_pengirim, isi_pesan, is_bot)
        VALUES (?, ?, ?, 1)
    ");
    $stmtIns->execute([$convId, $sellerId, $greeting]);

    $cleanPreview = preg_replace('/^\[(Tanya Produk|Chat Toko)\]\s*/', '', $greeting) ?? $greeting;
    $preview = mb_substr(str_replace("\n", ' ', $cleanPreview), 0, 480);
    $stmtUpd = $db->prepare("
        UPDATE percakapan
        SET last_message = ?, last_message_at = NOW()
        WHERE id = ?
    ");
    $stmtUpd->execute([$preview, $convId]);
}

/**
 * Balasan otomatis Asisten Toko untuk pertanyaan cepat (quick reply) maupun pertanyaan umum buyer.
 * Jika $forceBot = true (dipicu klik opsi quick reply), chatbot SELALU langsung menjawab tanpa menunggu penjual online.
 */
function chatTryInsertBotAutoReply(PDO $db, int $convId, int $senderId, string $buyerMessage, bool $forceBot = false): ?array
{
    $stmtConv = $db->prepare("
        SELECT c.id, c.id_pembeli, c.id_penjual, c.id_produk
        FROM percakapan c
        WHERE c.id = ?
        LIMIT 1
    ");
    $stmtConv->execute([$convId]);
    $conv = $stmtConv->fetch();
    if (!$conv) {
        return null;
    }

    $idPembeli = (int)$conv['id_pembeli'];
    $idPenjual = (int)$conv['id_penjual'];
    if ($senderId !== $idPembeli && $senderId !== $idPenjual) {
        return null;
    }

    // Lawan bicara yang diwakili Asisten Toko
    $botOwnerId = ($senderId === $idPembeli) ? $idPenjual : $idPembeli;

    // Jika bukan klik quick reply (pesan ketikan bebas):
    // hanya auto-reply untuk pembeli dan berhenti bila penjual asli sudah membalas manual (is_bot = 0)
    if (!$forceBot) {
        if ($senderId !== $idPembeli) {
            return null;
        }
        $stmtHuman = $db->prepare("
            SELECT COUNT(*)
            FROM pesan
            WHERE id_percakapan = ? AND id_pengirim = ? AND is_bot = 0
        ");
        $stmtHuman->execute([$convId, $botOwnerId]);
        if ((int)$stmtHuman->fetchColumn() > 0) {
            return null;
        }
    }

    $lower = mb_strtolower(trim($buyerMessage));
    if ($lower === '') {
        return null;
    }

    $stmtOwner = $db->prepare("SELECT id, nama, alamat FROM pengguna WHERE id = ? LIMIT 1");
    $stmtOwner->execute([$botOwnerId]);
    $ownerRow  = $stmtOwner->fetch() ?: ['nama' => 'Penjual', 'alamat' => null];
    $storeName = (string)$ownerRow['nama'];

    // Ambil info produk jika percakapan memiliki konteks produk
    $prod = null;
    if (!empty($conv['id_produk'])) {
        $stmtProd = $db->prepare("
            SELECT nama_produk, harga, stok, kondisi, deskripsi, bisa_nego, bisa_barter, status_produk
            FROM produk
            WHERE id = ?
            LIMIT 1
        ");
        $stmtProd->execute([(int)$conv['id_produk']]);
        $prod = $stmtProd->fetch() ?: null;
    }

    $replyText = null;

    if (preg_match('/tersedia|ready|ada stok|masih ada/u', $lower)) {
        if ($prod) {
            $stok     = (int)$prod['stok'];
            $hargaFmt = 'Rp' . number_format((int)$prod['harga'], 0, ',', '.');
            if (($prod['status_produk'] ?? '') === 'tersedia' && $stok > 0) {
                $opsi = ['Beli Langsung'];
                if ((int)$prod['bisa_nego'] === 1) {
                    $opsi[] = 'Nego';
                }
                if ((int)$prod['bisa_barter'] === 1) {
                    $opsi[] = 'Barter';
                }
                $opsiTxt = implode(', ', $opsi);
                $replyText = "Halo Kak! {$prod['nama_produk']} ({$hargaFmt}) saat ini MASIH TERSEDIA dengan sisa stok {$stok} unit.\n"
                    . "Metode transaksi tersedia: {$opsiTxt}. Kakak bisa langsung checkout atau ajukan penawaran dari halaman produk ya.";
            } else {
                $replyText = "Mohon maaf Kak, stok {$prod['nama_produk']} saat ini sedang HABIS atau tidak tersedia.";
            }
        } else {
            $replyText = "Halo Kak! Silakan sebutkan nama produk yang sedang dicari di {$storeName} agar kami bisa bantu cek ketersediaan stoknya ya.";
        }
    } elseif (preg_match('/kondisi|mulus|minus|kelengkapan|fungsi/u', $lower)) {
        if ($prod) {
            $parsed = function_exists('parseDeskripsiProduk') ? parseDeskripsiProduk((string)($prod['deskripsi'] ?? '')) : null;
            $lines  = ["Kondisi {$prod['nama_produk']}: {$prod['kondisi']}."];
            if (is_array($parsed)) {
                $riwayat = is_array($parsed['riwayat'] ?? null) ? $parsed['riwayat'] : [];
                if (!empty($riwayat['fisik'])) {
                    $lines[] = "• Fisik: " . trim((string)$riwayat['fisik']);
                }
                if (!empty($riwayat['fungsi'])) {
                    $lines[] = "• Fungsi: " . trim((string)$riwayat['fungsi']);
                }
                if (!empty($riwayat['minus'])) {
                    $lines[] = "• Minus: " . trim((string)$riwayat['minus']);
                }
                if (!empty($riwayat['kelengkapan'])) {
                    $lines[] = "• Kelengkapan: " . trim((string)$riwayat['kelengkapan']);
                }
                if (count($lines) === 1 && !empty($parsed['ringkasan'])) {
                    $lines[] = trim((string)$parsed['ringkasan']);
                }
            }
            $replyText = implode("\n", $lines);
        } else {
            $replyText = "Untuk detail kondisi barang (fisik, fungsi, minus, dan kelengkapan), semua informasi sudah tercatat transparan di halaman detail produk masing-masing ya Kak.";
        }
    } elseif (preg_match('/garansi|retur|komplain|asuransi/u', $lower)) {
        $garansiSpec = '';
        if ($prod && function_exists('parseDeskripsiProduk')) {
            $parsed = parseDeskripsiProduk((string)($prod['deskripsi'] ?? ''));
            if (is_array($parsed) && is_array($parsed['spesifikasi'] ?? null)) {
                foreach ($parsed['spesifikasi'] as $sp) {
                    if (stripos((string)($sp['label'] ?? ''), 'garansi') !== false && !empty($sp['nilai'])) {
                        $garansiSpec = "Info garansi produk: " . trim((string)$sp['nilai']) . ".\n";
                        break;
                    }
                }
            }
        }
        $replyText = $garansiSpec
            . "Selain itu, seluruh transaksi di Loot-E dilindungi Rekening Bersama (Escrow) serta proteksi pengajuan retur berbasis video unboxing jika barang tidak sesuai deskripsi ya Kak.";
    } elseif (preg_match('/operasional|jam buka|buka jam/u', $lower)) {
        $replyText = "Halo Kak! Toko {$storeName} melayani pemesanan 24 jam melalui Loot-E. Untuk respons chat penjual dan proses pengiriman umumnya aktif setiap hari pukul 09.00–21.00 WIB.";
    } elseif (preg_match('/kirim hari ini|pengiriman|ekspedisi/u', $lower)) {
        $replyText = "Pesanan yang terverifikasi sebelum pukul 16.00 WIB umumnya diproses kirim di hari yang sama oleh {$storeName} ya Kak. Nomor resi pengiriman akan otomatis tampil di halaman Pesanan Saya.";
    } elseif (preg_match('/nego|barter|tukar tambah/u', $lower)) {
        $stmtStat = $db->prepare("
            SELECT
                SUM(CASE WHEN bisa_nego = 1 THEN 1 ELSE 0 END) AS total_nego,
                SUM(CASE WHEN bisa_barter = 1 THEN 1 ELSE 0 END) AS total_barter
            FROM produk
            WHERE id_penjual = ? AND status_produk = 'tersedia' AND stok > 0
        ");
        $stmtStat->execute([$botOwnerId]);
        $st          = $stmtStat->fetch() ?: [];
        $totalNego   = (int)($st['total_nego'] ?? 0);
        $totalBarter = (int)($st['total_barter'] ?? 0);

        $replyText = "Saat ini di {$storeName} tersedia {$totalNego} produk yang bisa Nego dan {$totalBarter} produk yang bisa Barter.\n"
            . "Kakak bisa langsung klik tombol Ajukan Harga atau Ajukan Barter di halaman detail produk yang diinginkan ya.";
    } elseif ($forceBot) {
        $replyText = "Terima kasih atas pertanyaannya Kak! Pesan sudah kami teruskan ke {$storeName}, penjual akan segera membalas saat online.";
    }

    if ($replyText === null) {
        return null;
    }

    $stmtIns = $db->prepare("
        INSERT INTO pesan (id_percakapan, id_pengirim, isi_pesan, is_bot, dibaca_at)
        VALUES (?, ?, ?, 1, NOW())
    ");
    $stmtIns->execute([$convId, $botOwnerId, $replyText]);
    $botMsgId = (int)$db->lastInsertId();

    $preview = mb_substr(str_replace("\n", ' ', $replyText), 0, 480);
    $stmtUpd = $db->prepare("
        UPDATE percakapan
        SET last_message = ?, last_message_at = NOW()
        WHERE id = ?
    ");
    $stmtUpd->execute([$preview, $convId]);

    $stmtFetch = $db->prepare("
        SELECT id, id_pengirim, isi_pesan, lampiran_path, lampiran_nama, lampiran_tipe, is_bot, dibaca_at, created_at
        FROM pesan
        WHERE id = ?
        LIMIT 1
    ");
    $stmtFetch->execute([$botMsgId]);
    $row = $stmtFetch->fetch();

    if (!$row) {
        return null;
    }

    return [
        'id'              => (int)$row['id'],
        'sender'          => 'seller',
        'text'            => (string)$row['isi_pesan'],
        'time'            => chatFormatBubbleTime($row['created_at'] ?? null),
        'date_key'        => !empty($row['created_at']) ? date('Y-m-d', strtotime($row['created_at'])) : date('Y-m-d'),
        'date_label'      => chatFormatDateLabel($row['created_at'] ?? null),
        'read'            => true,
        'is_bot'          => true,
        'attachment_path' => null,
        'attachment_name' => null,
        'attachment_type' => null,
        'last_time'       => chatFormatSidebarTime($row['created_at'] ?? null),
        'preview'         => $preview,
    ];
}

/**
 * Ambil daftar percakapan user beserta info lawan bicara, produk, dan jumlah unread.
 */
function chatFetchConversations(PDO $db, int $userId): array
{
    $stmt = $db->prepare("
        SELECT
            c.id,
            c.id_pembeli,
            c.id_penjual,
            c.id_produk,
            c.last_message,
            c.last_message_at,
            c.last_seen_pembeli,
            c.last_seen_penjual,
            c.created_at,
            CASE WHEN c.id_pembeli = :uid1 THEN u_sell.id ELSE u_buy.id END AS counterpart_id,
            CASE WHEN c.id_pembeli = :uid2 THEN u_sell.nama ELSE u_buy.nama END AS counterpart_nama,
            CASE WHEN c.id_pembeli = :uid3 THEN u_sell.is_verified ELSE u_buy.is_verified END AS counterpart_verified,
            CASE WHEN c.id_pembeli = :uid4 THEN u_sell.foto_profil ELSE u_buy.foto_profil END AS counterpart_foto,
            CASE WHEN c.id_pembeli = :uid5 THEN c.last_seen_penjual ELSE c.last_seen_pembeli END AS counterpart_last_seen,
            p.nama_produk,
            p.harga AS harga_produk,
            p.foto AS foto_produk,
            k.nama_kategori AS kategori_produk,
            (
                SELECT COUNT(*)
                FROM pesan m
                WHERE m.id_percakapan = c.id
                  AND m.id_pengirim != :uid6
                  AND m.dibaca_at IS NULL
            ) AS unread_count
        FROM percakapan c
        INNER JOIN pengguna u_buy ON u_buy.id = c.id_pembeli
        INNER JOIN pengguna u_sell ON u_sell.id = c.id_penjual
        LEFT JOIN produk p ON p.id = c.id_produk
        LEFT JOIN kategori k ON k.id = p.id_kategori
        WHERE c.id_pembeli = :uid7 OR c.id_penjual = :uid8
        ORDER BY COALESCE(c.last_message_at, c.created_at) DESC, c.id DESC
    ");
    $stmt->execute([
        ':uid1' => $userId,
        ':uid2' => $userId,
        ':uid3' => $userId,
        ':uid4' => $userId,
        ':uid5' => $userId,
        ':uid6' => $userId,
        ':uid7' => $userId,
        ':uid8' => $userId,
    ]);

    $rows   = $stmt->fetchAll();
    $result = [];

    foreach ($rows as $row) {
        $counterpartId = (int)$row['counterpart_id'];
        $presence      = chatResolvePresence($row['counterpart_last_seen'] ?? null);
        $fotoProfil    = function_exists('resolveFotoProfil')
            ? resolveFotoProfil($row['counterpart_foto'] ?? null)
            : null;

        $product = null;
        if (!empty($row['id_produk']) && !empty($row['nama_produk'])) {
            $katIcon = function_exists('kategoriIcon')
                ? kategoriIcon((string)($row['kategori_produk'] ?? ''))
                : 'ph-package';
            $product = [
                'id'    => (int)$row['id_produk'],
                'name'  => (string)$row['nama_produk'],
                'price' => 'Rp' . number_format((int)$row['harga_produk'], 0, ',', '.'),
                'image' => !empty($row['foto_produk']) ? (string)$row['foto_produk'] : '',
                'icon'  => $katIcon,
                'url'   => 'detail_produk.php?id=' . (int)$row['id_produk'],
            ];
        }

        $preview = trim((string)($row['last_message'] ?? ''));
        if ($preview === '') {
            $preview = 'Mulai percakapan...';
        }

        $result[] = [
            'id'             => (int)$row['id'],
            'counterpart_id' => $counterpartId,
            'store_name'     => (string)$row['counterpart_nama'],
            'initials'       => chatInitials((string)$row['counterpart_nama']),
            'avatar_bg'      => chatAvatarColor($counterpartId),
            'avatar_img'     => $fotoProfil,
            'verified'       => (int)($row['counterpart_verified'] ?? 0) === 1,
            'online'         => $presence['online'],
            'status_text'    => $presence['status_text'],
            'last_time'      => chatFormatSidebarTime($row['last_message_at'] ?? $row['created_at']),
            'last_message'   => $preview,
            'unread'         => (int)($row['unread_count'] ?? 0),
            'date_label'     => chatFormatDateLabel($row['last_message_at'] ?? $row['created_at']),
            'store_url'      => 'profile_publik.php?id=' . $counterpartId,
            'product'        => $product,
        ];
    }

    return $result;
}

/**
 * Ambil daftar pesan untuk satu percakapan (mendukung incremental polling via after_id).
 */
function chatFetchMessages(PDO $db, int $convId, int $userId, int $afterId = 0): array
{
    if ($afterId > 0) {
        $stmt = $db->prepare("
            SELECT id, id_pengirim, isi_pesan, lampiran_path, lampiran_nama, lampiran_tipe, is_bot, dibaca_at, created_at
            FROM pesan
            WHERE id_percakapan = ? AND id > ?
            ORDER BY id ASC
            LIMIT 100
        ");
        $stmt->execute([$convId, $afterId]);
    } else {
        $stmt = $db->prepare("
            SELECT id, id_pengirim, isi_pesan, lampiran_path, lampiran_nama, lampiran_tipe, is_bot, dibaca_at, created_at
            FROM (
                SELECT id, id_pengirim, isi_pesan, lampiran_path, lampiran_nama, lampiran_tipe, is_bot, dibaca_at, created_at
                FROM pesan
                WHERE id_percakapan = ?
                ORDER BY id DESC
                LIMIT 100
            ) sub
            ORDER BY sub.id ASC
        ");
        $stmt->execute([$convId]);
    }

    $rows     = $stmt->fetchAll();
    $messages = [];
    foreach ($rows as $r) {
        $messages[] = [
            'id'              => (int)$r['id'],
            'sender'          => ((int)$r['id_pengirim'] === $userId) ? 'buyer' : 'seller',
            'text'            => (string)$r['isi_pesan'],
            'time'            => chatFormatBubbleTime($r['created_at'] ?? null),
            'date_key'        => !empty($r['created_at']) ? date('Y-m-d', strtotime($r['created_at'])) : date('Y-m-d'),
            'date_label'      => chatFormatDateLabel($r['created_at'] ?? null),
            'read'            => !empty($r['dibaca_at']),
            'is_bot'          => !empty($r['is_bot']),
            'attachment_path' => $r['lampiran_path'] !== null ? (string)$r['lampiran_path'] : null,
            'attachment_name' => $r['lampiran_nama'] !== null ? (string)$r['lampiran_nama'] : null,
            'attachment_type' => $r['lampiran_tipe'] !== null ? (string)$r['lampiran_tipe'] : null,
        ];
    }

    return $messages;
}

/**
 * Tandai semua pesan masuk yang belum dibaca sebagai sudah dibaca.
 */
function chatMarkAsRead(PDO $db, int $convId, int $userId): void
{
    $stmt = $db->prepare("
        UPDATE pesan
        SET dibaca_at = NOW()
        WHERE id_percakapan = ?
          AND id_pengirim != ?
          AND dibaca_at IS NULL
    ");
    $stmt->execute([$convId, $userId]);
}

/**
 * Proses upload lampiran gambar/file untuk pesan chat.
 */
function chatHandleAttachmentUpload(array $file): array
{
    $errorCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'has_file' => false];
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Gagal mengunggah lampiran. Silakan coba lagi.'];
    }

    $tmpName  = (string)($file['tmp_name'] ?? '');
    $origName = basename((string)($file['name'] ?? 'lampiran'));
    $size     = (int)($file['size'] ?? 0);

    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['ok' => false, 'error' => 'File lampiran tidak valid.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)$finfo->file($tmpName);

    $imageMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    $docMap = [
        'application/pdf' => 'pdf',
        'text/plain'      => 'txt',
        'application/zip' => 'zip',
    ];

    $type = null;
    $ext  = null;
    $maxBytes = 0;

    if (isset($imageMap[$mime])) {
        $type     = 'gambar';
        $ext      = $imageMap[$mime];
        $maxBytes = 3 * 1024 * 1024; // 3 MB
    } elseif (isset($docMap[$mime])) {
        $type     = 'file';
        $ext      = $docMap[$mime];
        $maxBytes = 5 * 1024 * 1024; // 5 MB
    } else {
        return ['ok' => false, 'error' => 'Format lampiran tidak didukung. Gunakan JPG, PNG, WEBP, PDF, TXT, atau ZIP.'];
    }

    if ($size <= 0 || $size > $maxBytes) {
        $limitMb = (int)($maxBytes / (1024 * 1024));
        return ['ok' => false, 'error' => "Ukuran lampiran maksimal {$limitMb} MB."];
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'chat';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        return ['ok' => false, 'error' => 'Folder penyimpanan lampiran tidak dapat dibuat.'];
    }

    $safeFileName = 'chat_' . bin2hex(random_bytes(12)) . '.' . $ext;
    $destPath     = $uploadDir . DIRECTORY_SEPARATOR . $safeFileName;

    if (!move_uploaded_file($tmpName, $destPath)) {
        return ['ok' => false, 'error' => 'Gagal menyimpan file lampiran.'];
    }

    return [
        'ok'       => true,
        'has_file' => true,
        'path'     => 'uploads/chat/' . $safeFileName,
        'name'     => mb_substr($origName, 0, 200),
        'type'     => $type,
    ];
}
