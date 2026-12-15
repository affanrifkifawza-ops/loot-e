<?php
// config/koneksi.php - Konfigurasi Environment & Koneksi Database MySQL (PDO)

$_localCfgFile = __DIR__ . '/config.local.php';
$_localCfg = is_file($_localCfgFile) ? (require $_localCfgFile) : [];
if (!is_array($_localCfg)) {
    $_localCfg = [];
}

$appEnv   = (string)($_localCfg['app_env'] ?? (getenv('LOOTE_APP_ENV') !== false ? getenv('LOOTE_APP_ENV') : 'development'));
$host     = (string)($_localCfg['db_host'] ?? (getenv('LOOTE_DB_HOST') !== false ? getenv('LOOTE_DB_HOST') : 'localhost'));
$port     = (int)($_localCfg['db_port'] ?? (getenv('LOOTE_DB_PORT') !== false ? getenv('LOOTE_DB_PORT') : 3306));
$database = (string)($_localCfg['db_name'] ?? (getenv('LOOTE_DB_NAME') !== false ? getenv('LOOTE_DB_NAME') : 'db_loote'));
$user     = (string)($_localCfg['db_user'] ?? (getenv('LOOTE_DB_USER') !== false ? getenv('LOOTE_DB_USER') : 'root'));
$password = (string)($_localCfg['db_pass'] ?? (getenv('LOOTE_DB_PASS') !== false ? getenv('LOOTE_DB_PASS') : ''));

if (!defined('LOOTE_APP_ENV')) {
    define('LOOTE_APP_ENV', $appEnv);
}

if ($appEnv === 'production') {
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
}

try {
    $koneksi = new PDO(
        "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    error_log('[Loot-E DB Error] ' . $e->getMessage());
    http_response_code(500);
    if ($appEnv === 'production') {
        die('Layanan sedang mengalami gangguan koneksi database. Silakan coba beberapa saat lagi.');
    }
    die('Koneksi database gagal. Pastikan layanan MySQL/MariaDB aktif dan database "' . htmlspecialchars($database, ENT_QUOTES, 'UTF-8') . '" sudah diimpor.');
}

unset($_localCfgFile, $_localCfg);

/**
 * Fungsi helper untuk mendapatkan objek koneksi PDO $koneksi
 */
if (!function_exists('getDbConnection')) {
    function getDbConnection(): PDO
    {
        global $koneksi;
        return $koneksi;
    }
}
