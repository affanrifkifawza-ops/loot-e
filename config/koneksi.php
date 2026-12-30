<?php
// config/koneksi.php - Konfigurasi Environment & Koneksi Database MySQL (PDO)

$appEnv   = 'development'; // Ubah ke 'production' saat di-deploy ke hosting
$host     = 'localhost';   // Di hosting biasanya 'localhost' atau hostname MySQL dari panel hosting
$port     = 3306;
$database = 'db_loote';
$user     = 'root';
$password = '';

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
