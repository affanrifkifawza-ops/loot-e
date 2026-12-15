<?php
// includes/upload_helper.php - Helper validasi MIME & pengelolaan unggah foto profil Loot-E

/**
 * Memvalidasi dan mengembalikan path relatif foto profil yang valid di `uploads/profil/`,
 * atau null jika kosong / tidak ditemukan di disk.
 */
function resolveFotoProfil(?string $path): ?string
{
    $raw = str_replace('\\', '/', trim((string)$path));
    if ($raw === '' || !str_starts_with($raw, 'uploads/profil/') || str_contains($raw, '..')) {
        return null;
    }

    $filename = basename($raw);
    if ($filename === '' || $filename === '.' || $filename === '..') {
        return null;
    }

    $relPath = 'uploads/profil/' . $filename;
    $absPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profil' . DIRECTORY_SEPARATOR . $filename;

    return is_file($absPath) ? $relPath : null;
}

/**
 * Menghapus file foto profil lama dari `uploads/profil/` secara aman.
 */
function hapusFileFotoProfil(?string $path): void
{
    $resolved = resolveFotoProfil($path);
    if ($resolved === null) {
        return;
    }

    $filename = basename($resolved);
    $absPath  = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profil' . DIRECTORY_SEPARATOR . $filename;
    if (is_file($absPath)) {
        @unlink($absPath);
    }
}

/**
 * Memproses unggah foto profil pengguna dengan validasi ukuran (maks. 1 MB),
 * MIME asli (finfo + getimagesize), dan pembersihan file lama.
 *
 * @return array{ok: bool, path: ?string, message: string}
 */
function prosesUploadFotoProfil(array $file, int $userId, ?string $oldPath = null): array
{
    $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'path' => null, 'message' => 'Ukuran foto profil maksimal 1 MB.'];
    }
    if ($errCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'path' => null, 'message' => 'Gagal mengunggah foto profil. Silakan coba lagi.'];
    }

    $maxBytes = 1048576; // 1 MB
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        return ['ok' => false, 'path' => null, 'message' => 'Ukuran foto profil maksimal 1 MB.'];
    }

    $tmpName = (string)($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        return ['ok' => false, 'path' => null, 'message' => 'Berkas unggahan tidak valid.'];
    }

    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detected = finfo_file($finfo, $tmpName);
            finfo_close($finfo);
            if (is_string($detected)) {
                $mime = $detected;
            }
        }
    }

    $imgInfo = @getimagesize($tmpName);
    if ($imgInfo === false) {
        return ['ok' => false, 'path' => null, 'message' => 'File yang dipilih bukan gambar yang valid.'];
    }
    if ($mime === '' && !empty($imgInfo['mime'])) {
        $mime = (string)$imgInfo['mime'];
    }

    $allowedMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
    ];
    if (!isset($allowedMap[$mime])) {
        return ['ok' => false, 'path' => null, 'message' => 'Format foto harus .JPG, .JPEG, atau .PNG.'];
    }

    $uploadDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profil';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        return ['ok' => false, 'path' => null, 'message' => 'Direktori penyimpanan foto profil tidak dapat dibuat.'];
    }

    $ext      = $allowedMap[$mime];
    $randHex  = bin2hex(random_bytes(4));
    $filename = sprintf('avatar_%d_%d_%s.%s', $userId, time(), $randHex, $ext);
    $destAbs  = $uploadDir . DIRECTORY_SEPARATOR . $filename;
    $destRel  = 'uploads/profil/' . $filename;

    if (!@move_uploaded_file($tmpName, $destAbs)) {
        return ['ok' => false, 'path' => null, 'message' => 'Gagal menyimpan file foto profil ke server.'];
    }

    if ($oldPath !== null && $oldPath !== $destRel) {
        hapusFileFotoProfil($oldPath);
    }

    return ['ok' => true, 'path' => $destRel, 'message' => ''];
}
