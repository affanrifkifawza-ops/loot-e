<?php
/**
 * index.php - Front-Controller Router Loot-E
 *
 * Seluruh halaman UI dan endpoint root dikelompokkan rapi di dalam `pages/` dan `api/`
 * sambil mempertahankan 100% kompatibilitas URL lama (`/checkout.php`, `/detail_produk.php`, dll.).
 */
declare(strict_types=1);

if (!defined('LOOTE_ROOT')) {
    define('LOOTE_ROOT', __DIR__);
}

if (getcwd() !== LOOTE_ROOT) {
    @chdir(LOOTE_ROOT);
}

$_looteIncludePath = get_include_path();
if (!str_starts_with($_looteIncludePath, LOOTE_ROOT . PATH_SEPARATOR)) {
    set_include_path(LOOTE_ROOT . PATH_SEPARATOR . $_looteIncludePath);
}
unset($_looteIncludePath);

$scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$baseDirUrl = (PHP_SAPI === 'cli-server')
    ? ''
    : rtrim(str_replace('\\', '/', dirname($scriptName)), '/.');
$reqPath    = rawurldecode(str_replace('\\', '/', (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/')));

if ($baseDirUrl !== '' && str_starts_with($reqPath, $baseDirUrl . '/')) {
    $relPath = substr($reqPath, strlen($baseDirUrl) + 1);
} elseif ($baseDirUrl !== '' && $reqPath === $baseDirUrl) {
    $relPath = '';
} else {
    $relPath = ltrim($reqPath, '/');
}

// Dukungan untuk PHP Built-in Server (`php -S localhost:8000 index.php`)
if (PHP_SAPI === 'cli-server' && $relPath !== '' && $relPath !== 'index.php') {
    if (preg_match('#^(?:config|db|includes|docs|vendor|pages|api|admin/includes|pc-checker/(?:lib|tests|fixtures))(?:/|$)#i', $relPath)
        || preg_match('#(?:^\.|^composer\.(?:json|lock)$|\.(?:sql|md|ufm|log|bak|ini)$)#i', basename($relPath))
        || preg_match('#^uploads/.*\.(?:php\d*|phtml|phar|cgi|pl|py|sh)$#i', $relPath)
    ) {
        http_response_code(403);
        exit('403 Forbidden');
    }
    $candidateFs = LOOTE_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    if (is_file($candidateFs)) {
        return false;
    }
}

$routes = [
    // Public & Discovery
    'index.php'            => 'pages/public/home.php',
    'landingpage.php'      => 'pages/public/landingpage.php',
    'categories.php'       => 'pages/public/categories.php',
    'search.php'           => 'pages/public/search.php',
    'detail_produk.php'    => 'pages/public/detail_produk.php',
    'profile_publik.php'   => 'pages/public/profile_publik.php',
    'help.php'             => 'pages/public/help.php',
    'pc-checker.php'       => 'pc-checker/index.php',

    // Authentication
    'login.php'            => 'pages/auth/login.php',
    'register.php'         => 'pages/auth/register.php',
    'lupa_password.php'    => 'pages/auth/lupa_password.php',
    'auth.php'             => 'includes/auth.php',

    // Account & Profile
    'profile.php'          => 'pages/account/profile.php',
    'edit_profile.php'     => 'pages/account/edit_profile.php',
    'alamat_user.php'      => 'pages/account/alamat_user.php',
    'keamanan_akun.php'    => 'pages/account/keamanan_akun.php',
    'verifikasi_akun.php'  => 'pages/account/verifikasi_akun.php',
    'notifikasi_page.php'  => 'pages/account/notifikasi_page.php',

    // Buyer Cart, Checkout, Orders & Returns
    'cart.php'             => 'pages/buyer/cart.php',
    'checkout.php'         => 'pages/buyer/checkout.php',
    'konfirmasi_order.php' => 'pages/buyer/konfirmasi_order.php',
    'pesanan.php'          => 'pages/buyer/pesanan.php',
    'detail_pesanan.php'   => 'pages/buyer/detail_pesanan.php',
    'lacak_pesanan.php'    => 'pages/buyer/lacak_pesanan.php',
    'aju_pengembalian.php' => 'pages/buyer/aju_pengembalian.php',

    // Seller Storefront, Orders & Returns
    'dashboard_seller.php' => 'pages/seller/dashboard_seller.php',
    'katalog.php'          => 'pages/seller/katalog.php',
    'upload_produk.php'    => 'pages/seller/upload_produk.php',
    'pengiriman_saya.php'  => 'pages/seller/pengiriman_saya.php',
    'kelola_return.php'    => 'pages/seller/kelola_return.php',
    'detail_return.php'    => 'pages/seller/detail_return.php',

    // Negotiation
    'nego_buyer.php'       => 'pages/nego/nego_buyer.php',
    'pengajuan_nego.php'   => 'pages/nego/pengajuan_nego.php',
    'status_negosiasi.php' => 'pages/nego/status_negosiasi.php',

    // Barter M-to-N
    'form_barter.php'      => 'pages/barter/form_barter.php',
    'barter_buyer.php'     => 'pages/barter/barter_buyer.php',
    'pengajuan_barter.php' => 'pages/barter/pengajuan_barter.php',
    'status_barter.php'    => 'pages/barter/status_barter.php',

    // Chat & JSON API
    'chat.php'             => 'pages/chat/chat.php',
    'chat_api.php'         => 'api/chat_api.php',
];

$routeKey = ($relPath === '') ? 'index.php' : $relPath;

if (!isset($routes[$routeKey])) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>404 Halaman Tidak Ditemukan - Loot-E</title><link rel="icon" type="image/png" href="assets/logo.png"><link rel="apple-touch-icon" href="assets/logo.png"></head>'
       . '<body style="font-family:system-ui,sans-serif;background:#F4F5F7;color:#272727;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0">'
       . '<div style="background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:32px;max-width:420px;text-align:center">'
       . '<h1 style="margin:0 0 8px;font-size:24px">404 - Halaman Tidak Ditemukan</h1>'
       . '<p style="margin:0 0 20px;font-size:14px;color:#6B7280">Halaman yang Anda cari tidak tersedia atau telah dipindahkan.</p>'
       . '<a href="index.php" style="display:inline-block;background:#FFC914;color:#272727;font-weight:700;font-size:14px;padding:10px 20px;border-radius:6px;text-decoration:none">Kembali ke Beranda</a>'
       . '</div></body></html>';
    exit;
}

// Normalisasi SCRIPT_NAME & PHP_SELF agar komponen aktif (navbar, sidebar, footer, pc-checker) tetap identik
$virtualScript = ($baseDirUrl === '' ? '' : $baseDirUrl) . '/' . $routeKey;
$_SERVER['SCRIPT_NAME'] = $virtualScript;
$_SERVER['PHP_SELF']    = $virtualScript;

unset($scriptName, $baseDirUrl, $reqPath, $relPath, $virtualScript);

require LOOTE_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $routes[$routeKey]);
