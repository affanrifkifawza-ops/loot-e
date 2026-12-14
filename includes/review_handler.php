<?php
/**
 * Handler backend terpusat untuk penyimpanan ulasan & foto ulasan pembeli.
 * Digunakan oleh pesanan.php dan detail_pesanan.php.
 */

if (!function_exists('decodeReviewPhotos')) {
    /**
     * Mengubah kolom JSON foto_ulasan menjadi array path relatif yang aman.
     *
     * @param string|null $rawJson
     * @return string[]
     */
    function decodeReviewPhotos(?string $rawJson): array
    {
        if ($rawJson === null || trim($rawJson) === '') {
            return [];
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return [];
        }
        $paths = [];
        foreach ($decoded as $p) {
            if (is_string($p) && trim($p) !== '') {
                $paths[] = trim($p);
            }
        }
        return array_slice($paths, 0, 3);
    }
}

if (!function_exists('summarizeOrderReviews')) {
    /**
     * Menghitung ringkasan progres ulasan per produk pada suatu pesanan.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array{id_produk:int, rating:int}> $reviewsByProduct
     * @return array<string, mixed>
     */
    function summarizeOrderReviews(array $items, array $reviewsByProduct): array
    {
        $uniqueProductIds = [];
        foreach ($items as $it) {
            $pid = (int)($it['id_produk'] ?? 0);
            if ($pid > 0 && !in_array($pid, $uniqueProductIds, true)) {
                $uniqueProductIds[] = $pid;
            }
        }

        $totalItems = count($uniqueProductIds);
        $reviewedCount = 0;
        $ratingSum = 0;
        $firstRating = 0;

        foreach ($uniqueProductIds as $pid) {
            if (isset($reviewsByProduct[$pid])) {
                $r = (int)($reviewsByProduct[$pid]['rating'] ?? 0);
                $reviewedCount++;
                $ratingSum += $r;
                if ($firstRating === 0) {
                    $firstRating = $r;
                }
            }
        }

        $remainingCount = max(0, $totalItems - $reviewedCount);
        $allReviewed = $totalItems > 0 && $reviewedCount >= $totalItems;
        $avgRating = $reviewedCount > 0 ? round($ratingSum / $reviewedCount, 1) : 0.0;
        $avgText = $reviewedCount > 0
            ? (fmod($avgRating, 1.0) === 0.0 ? (string)(int)$avgRating : number_format($avgRating, 1, '.', ''))
            : '0';

        if ($totalItems > 1) {
            $badgeLabel = 'Sudah Diulas (' . $reviewedCount . '/' . $totalItems . ' · ' . $avgText . '/5)';
            $buttonLabel = 'Beri Ulasan (' . $reviewedCount . '/' . $totalItems . ')';
        } else {
            $badgeLabel = 'Sudah Diulas (' . $firstRating . '/5)';
            $buttonLabel = 'Beri Ulasan';
        }

        return [
            'total_items'     => $totalItems,
            'reviewed_count'  => $reviewedCount,
            'remaining_count' => $remainingCount,
            'all_reviewed'    => $allReviewed,
            'avg_rating'      => $avgRating,
            'badge_label'     => $badgeLabel,
            'button_label'    => $buttonLabel,
            'reviews'         => $reviewsByProduct,
        ];
    }
}

if (!function_exists('sendReviewJsonResponse')) {
    function sendReviewJsonResponse(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('handleSubmitReviewRequest')) {
    /**
     * Memproses POST action=kirim_ulasan (AJAX) lalu menghentikan eksekusi dengan JSON.
     */
    function handleSubmitReviewRequest(PDO $db, int $userId, string $csrfToken): void
    {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        if (!hash_equals($csrfToken, $postedToken)) {
            sendReviewJsonResponse(403, [
                'success' => false,
                'message' => 'Sesi formulir tidak valid atau kedaluwarsa. Muat ulang halaman lalu coba lagi.',
            ]);
        }

        $orderId   = (int)($_POST['id_pesanan'] ?? 0);
        $productId = (int)($_POST['id_produk'] ?? 0);
        $rating    = (int)($_POST['rating'] ?? 0);
        $komentar  = trim((string)($_POST['komentar'] ?? ''));

        if ($orderId <= 0 || $productId <= 0) {
            sendReviewJsonResponse(422, [
                'success' => false,
                'message' => 'Data pesanan atau produk tidak valid.',
            ]);
        }

        if ($rating < 1 || $rating > 5) {
            sendReviewJsonResponse(422, [
                'success' => false,
                'message' => 'Pilih rating antara 1 hingga 5 bintang.',
            ]);
        }

        if (mb_strlen($komentar, 'UTF-8') > 1000) {
            $komentar = mb_substr($komentar, 0, 1000, 'UTF-8');
        }
        $komentarDb = $komentar !== '' ? $komentar : null;

        // Pastikan pesanan ada, milik pembeli ini, dan berstatus selesai
        $stmtOrder = $db->prepare("
            SELECT id, status_pesanan
            FROM pesanan
            WHERE id = ? AND id_pembeli = ?
            LIMIT 1
        ");
        $stmtOrder->execute([$orderId, $userId]);
        $orderRow = $stmtOrder->fetch();

        if (!$orderRow) {
            sendReviewJsonResponse(404, [
                'success' => false,
                'message' => 'Pesanan tidak ditemukan atau bukan milik akun ini.',
            ]);
        }

        if ((string)$orderRow['status_pesanan'] !== 'selesai') {
            sendReviewJsonResponse(422, [
                'success' => false,
                'message' => 'Hanya pesanan yang sudah selesai yang dapat diberi penilaian.',
            ]);
        }

        // Pastikan produk benar-benar bagian dari pesanan tersebut
        $stmtDetail = $db->prepare("
            SELECT id
            FROM detail_pesanan
            WHERE id_pesanan = ? AND id_produk = ?
            LIMIT 1
        ");
        $stmtDetail->execute([$orderId, $productId]);
        if (!$stmtDetail->fetch()) {
            sendReviewJsonResponse(422, [
                'success' => false,
                'message' => 'Produk yang dipilih tidak terdaftar dalam pesanan ini.',
            ]);
        }

        if (function_exists('ensureUlasanMultiItemSchema')) {
            ensureUlasanMultiItemSchema($db);
        }

        // Cek apakah produk ini pada pesanan tersebut sudah pernah diulas (uq_ulasan_pesanan_produk)
        $stmtExisting = $db->prepare("
            SELECT id
            FROM ulasan
            WHERE id_pesanan = ? AND id_produk = ?
            LIMIT 1
        ");
        $stmtExisting->execute([$orderId, $productId]);
        if ($stmtExisting->fetch()) {
            sendReviewJsonResponse(409, [
                'success' => false,
                'message' => 'Produk ini pada pesanan tersebut sudah pernah Anda beri penilaian sebelumnya.',
            ]);
        }

        // Validasi & simpan foto opsional (maks 3 file, maks 5MB/file)
        $uploadedFiles = [];
        if (isset($_FILES['foto']) && is_array($_FILES['foto']['name'] ?? null)) {
            $count = count($_FILES['foto']['name']);
            for ($i = 0; $i < $count; $i++) {
                $err = (int)($_FILES['foto']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($err !== UPLOAD_ERR_OK) {
                    sendReviewJsonResponse(422, [
                        'success' => false,
                        'message' => 'Salah satu foto gagal diunggah. Silakan pilih ulang foto.',
                    ]);
                }
                $uploadedFiles[] = [
                    'tmp_name' => (string)$_FILES['foto']['tmp_name'][$i],
                    'size'     => (int)($_FILES['foto']['size'][$i] ?? 0),
                ];
            }
        } elseif (isset($_FILES['foto']) && isset($_FILES['foto']['error']) && (int)$_FILES['foto']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ((int)$_FILES['foto']['error'] !== UPLOAD_ERR_OK) {
                sendReviewJsonResponse(422, [
                    'success' => false,
                    'message' => 'Foto gagal diunggah. Silakan pilih ulang foto.',
                ]);
            }
            $uploadedFiles[] = [
                'tmp_name' => (string)$_FILES['foto']['tmp_name'],
                'size'     => (int)($_FILES['foto']['size'] ?? 0),
            ];
        }

        if (count($uploadedFiles) > 3) {
            sendReviewJsonResponse(422, [
                'success' => false,
                'message' => 'Maksimal 3 foto produk yang dapat dilampirkan.',
            ]);
        }

        $allowedMimeExt = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        $maxBytes = 5 * 1024 * 1024;
        $validatedFiles = [];

        foreach ($uploadedFiles as $uf) {
            if ($uf['size'] <= 0 || $uf['size'] > $maxBytes) {
                sendReviewJsonResponse(422, [
                    'success' => false,
                    'message' => 'Ukuran tiap foto maksimal 5 MB.',
                ]);
            }
            $mime = '';
            if (function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo !== false) {
                    $mime = (string)finfo_file($finfo, $uf['tmp_name']);
                    finfo_close($finfo);
                }
            }
            if (!isset($allowedMimeExt[$mime])) {
                sendReviewJsonResponse(422, [
                    'success' => false,
                    'message' => 'Format foto harus JPG, PNG, atau WEBP.',
                ]);
            }
            $validatedFiles[] = [
                'tmp_name' => $uf['tmp_name'],
                'ext'      => $allowedMimeExt[$mime],
            ];
        }

        $savedPaths = [];
        $savedAbsPaths = [];
        if (!empty($validatedFiles)) {
            $uploadDirAbs = dirname(__DIR__) . '/uploads/ulasan';
            if (!is_dir($uploadDirAbs) && !@mkdir($uploadDirAbs, 0755, true)) {
                sendReviewJsonResponse(500, [
                    'success' => false,
                    'message' => 'Gagal menyiapkan direktori penyimpanan foto ulasan.',
                ]);
            }

            foreach ($validatedFiles as $vf) {
                $safeName = 'ulasan_' . $orderId . '_' . bin2hex(random_bytes(8)) . '.' . $vf['ext'];
                $destAbs  = $uploadDirAbs . '/' . $safeName;
                if (!@move_uploaded_file($vf['tmp_name'], $destAbs)) {
                    foreach ($savedAbsPaths as $cleanupPath) {
                        @unlink($cleanupPath);
                    }
                    sendReviewJsonResponse(500, [
                        'success' => false,
                        'message' => 'Gagal menyimpan file foto ke server.',
                    ]);
                }
                $savedAbsPaths[] = $destAbs;
                $savedPaths[]    = 'uploads/ulasan/' . $safeName;
            }
        }

        $fotoJson = !empty($savedPaths)
            ? json_encode($savedPaths, JSON_UNESCAPED_SLASHES)
            : null;

        try {
            $db->beginTransaction();
            $stmtInsert = $db->prepare("
                INSERT INTO ulasan (id_pesanan, id_produk, rating, komentar, foto_ulasan)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmtInsert->execute([
                $orderId,
                $productId,
                $rating,
                $komentarDb,
                $fotoJson,
            ]);
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            foreach ($savedAbsPaths as $cleanupPath) {
                @unlink($cleanupPath);
            }
            sendReviewJsonResponse(500, [
                'success' => false,
                'message' => 'Gagal menyimpan penilaian ke database. Silakan coba lagi.',
            ]);
        }

        sendReviewJsonResponse(200, [
            'success' => true,
            'message' => 'Terima kasih! Penilaian Anda berhasil disimpan.',
            'review'  => [
                'id_pesanan' => $orderId,
                'id_produk'  => $productId,
                'rating'     => $rating,
                'komentar'   => $komentarDb,
                'fotos'      => $savedPaths,
            ],
        ]);
    }
}
