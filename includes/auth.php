<?php
// includes/auth.php - Helper Otentikasi & Session Loot-E

if (!defined('LOOTE_ROOT')) {
    define('LOOTE_ROOT', dirname(__DIR__));
}
if (getcwd() !== LOOTE_ROOT) {
    @chdir(LOOTE_ROOT);
}
$_looteIncPath = get_include_path();
if (!str_starts_with($_looteIncPath, LOOTE_ROOT . PATH_SEPARATOR)) {
    set_include_path(LOOTE_ROOT . PATH_SEPARATOR . $_looteIncPath);
}
unset($_looteIncPath);

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
    @ini_set('session.use_strict_mode', '1');
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_start();
}

require_once LOOTE_ROOT . "/config/koneksi.php";
require_once LOOTE_ROOT . "/config/helpers.php";

/**
 * Cek apakah pengguna sudah login
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Ambil data user yang sedang login
 */
function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id'          => (int)$_SESSION['user_id'],
        'nama'        => $_SESSION['nama'] ?? 'Pengguna',
        'email'       => $_SESSION['email'] ?? '',
        'peran'       => $_SESSION['peran'] ?? 'user',
        'is_verified' => (int)($_SESSION['is_verified'] ?? 0),
        'foto_profil' => resolveFotoProfil($_SESSION['foto_profil'] ?? null)
    ];
}

/**
 * Cek peran pengguna ('user' atau 'admin')
 */
function hasRole($allowed_roles = []) {
    if (!isLoggedIn()) {
        return false;
    }
    if (is_string($allowed_roles)) {
        $allowed_roles = [$allowed_roles];
    }
    return in_array($_SESSION['peran'] ?? '', $allowed_roles, true);
}

/**
 * Cek apakah pengguna sudah terverifikasi untuk menjual barang (BR-04)
 */
function isVerifiedSeller() {
    return isLoggedIn() && (int)($_SESSION['is_verified'] ?? 0) === 1;
}

/**
 * Hapus sesi login saat ini secara bersih.
 */
function clearAuthSession(): void {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }
    session_destroy();
}

/**
 * Hitung prefix path relatif menuju root project (misal '../' saat dipanggil dari /admin/).
 */
function getAppRootPrefix(): string {
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    return preg_match('#/admin/[^/]+$#', $script) ? '../' : '';
}

/**
 * Sinkronkan status sesi user dengan database sekali per request:
 * - Menendang akun yang disuspend admin (status_akun = 'nonaktif') secara langsung.
 * - Menyegarkan peran & is_verified agar perubahan dari admin langsung berlaku.
 */
function syncAuthSessionStatus(): void {
    static $synced = false;
    if ($synced || !isLoggedIn()) {
        return;
    }
    $synced = true;

    try {
        $db = getDbConnection();
        ensureAdminSchemaColumns($db);
        $stmt = $db->prepare("SELECT nama, email, peran, is_verified, status_akun, alasan_suspend, foto_profil FROM pengguna WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$_SESSION['user_id']]);
        $row = $stmt->fetch();

        if (!$row) {
            clearAuthSession();
            header("Location: " . getAppRootPrefix() . "login.php");
            exit;
        }

        if (($row['status_akun'] ?? 'aktif') === 'nonaktif') {
            $reason = trim((string)($row['alasan_suspend'] ?? ''));
            clearAuthSession();
            $query = '?suspended=1' . ($reason !== '' ? '&reason=' . rawurlencode($reason) : '');
            header("Location: " . getAppRootPrefix() . "login.php" . $query);
            exit;
        }

        $_SESSION['nama']        = (string)$row['nama'];
        $_SESSION['email']       = (string)$row['email'];
        $_SESSION['peran']       = (string)$row['peran'];
        $_SESSION['is_verified'] = (int)$row['is_verified'];
        $_SESSION['foto_profil'] = $row['foto_profil'] ?? null;
    } catch (Throwable $e) {
        // Biarkan sesi berjalan bila koneksi gagal sementara
    }
}

/**
 * Middleware sederhana untuk membatasi akses halaman
 */
function requireAuth($allowed_roles = []) {
    if (!isLoggedIn()) {
        header("Location: " . getAppRootPrefix() . "login.php");
        exit;
    }

    syncAuthSessionStatus();

    if (!empty($allowed_roles) && !hasRole($allowed_roles)) {
        if (hasRole('admin')) {
            header("Location: " . getAppRootPrefix() . "admin/index.php");
            exit;
        }
        http_response_code(403);
        die("Akses ditolak. Anda tidak memiliki izin untuk mengakses halaman ini.");
    }
}

/**
 * Validasi target redirect pasca-login/registrasi agar tetap aman di halaman internal aplikasi.
 */
function sanitizeInternalRedirect(?string $rawRedirect, string $default = 'index.php'): string {
    static $allowedPages = [
        'index.php',
        'categories.php',
        'search.php',
        'detail_produk.php',
        'help.php',
        'pc-checker.php',
        'cart.php',
        'checkout.php',
        'konfirmasi_order.php',
        'pesanan.php',
        'detail_pesanan.php',
        'lacak_pesanan.php',
        'aju_pengembalian.php',
        'nego_buyer.php',
        'status_negosiasi.php',
        'barter_buyer.php',
        'form_barter.php',
        'status_barter.php',
        'chat.php',
        'notifikasi_page.php',
        'profile.php',
        'edit_profile.php',
        'profile_publik.php',
        'alamat_user.php',
        'keamanan_akun.php',
        'verifikasi_akun.php',
        'dashboard_seller.php',
        'katalog.php',
        'upload_produk.php',
        'pengajuan_nego.php',
        'pengajuan_barter.php',
        'pengiriman_saya.php',
        'kelola_return.php',
        'detail_return.php',
    ];

    $clean = trim(str_replace(["\r", "\n", "\0"], '', (string)$rawRedirect));
    if ($clean === '' || $clean[0] === '/' || $clean[0] === '\\' || str_contains($clean, '://')) {
        return $default;
    }

    $parts = parse_url($clean);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return $default;
    }

    $path = $parts['path'] ?? '';
    if (!in_array($path, $allowedPages, true)) {
        return $default;
    }

    $target = $path;
    if (isset($parts['query']) && $parts['query'] !== '') {
        $target .= '?' . $parts['query'];
    }
    if (isset($parts['fragment']) && $parts['fragment'] !== '') {
        $target .= '#' . $parts['fragment'];
    }
    return $target;
}

/**
 * Isolasi akun admin: arahkan admin ke Panel Admin bila membuka alur transaksi/akun user biasa.
 */
function blockAdminAccess(): void {
    if (isLoggedIn()) {
        syncAuthSessionStatus();
        if (hasRole('admin')) {
            header("Location: " . getAppRootPrefix() . "admin/index.php");
            exit;
        }
    }
}

// Logout jika diakses dengan query ?action=logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    clearAuthSession();
    header("Location: landingpage.php");
    exit;
}

// Sinkronisasi otomatis sesi aktif setiap kali auth.php dimuat
if (isLoggedIn()) {
    syncAuthSessionStatus();
}
