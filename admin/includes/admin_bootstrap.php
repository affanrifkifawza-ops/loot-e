<?php
// admin/includes/admin_bootstrap.php - Bootstrap & helper bersama seluruh halaman Admin Panel Loot-E

require_once __DIR__ . '/../../includes/auth.php';
requireAuth(['admin']);

$db = getDbConnection();
ensureProfileSchemaColumns($db);
ensureAdminSchemaColumns($db);
ensureBarterSchemaColumns($db);
ensureUlasanMultiItemSchema($db);

$adminUser = getCurrentUser();
$adminId   = (int)$adminUser['id'];

if (empty($_SESSION['csrf_admin'])) {
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(32));
}

function adminCsrfToken(): string
{
    return (string)($_SESSION['csrf_admin'] ?? '');
}

function verifyAdminCsrf(?string $token): bool
{
    $expected = adminCsrfToken();
    return $expected !== '' && is_string($token) && hash_equals($expected, $token);
}

function setAdminFlash(string $type, string $message): void
{
    $_SESSION['admin_flash'] = [
        'type'    => $type,
        'message' => $message,
    ];
}

function popAdminFlash(): ?array
{
    if (!empty($_SESSION['admin_flash']) && is_array($_SESSION['admin_flash'])) {
        $flash = $_SESSION['admin_flash'];
        unset($_SESSION['admin_flash']);
        return $flash;
    }
    return null;
}

function adminEsc(?string $val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
}

function formatTanggalAdmin(?string $datetime, bool $withTime = true): string
{
    if (!$datetime) {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '-';
    }
    $bulan = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $base = date('j', $ts) . ' ' . ($bulan[(int)date('n', $ts)] ?? date('M', $ts)) . ' ' . date('Y', $ts);
    return $withTime ? ($base . ', ' . date('H:i', $ts)) : $base;
}

function formatKodePesananAdmin(int $id, ?string $createdAt = null): string
{
    $ym = $createdAt ? date('Ym', strtotime($createdAt) ?: time()) : date('Ym');
    return 'INV-' . $ym . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

/**
 * Hitung dana bersih yang dicairkan ke penjual dari satu baris pesanan.
 * Dana penjual = total_harga - biaya_layanan - biaya_proteksi (minimal 0).
 */
function hitungNominalEscrowPenjual(array $orderRow): int
{
    $total    = (int)($orderRow['total_harga'] ?? 0);
    $layanan  = (int)($orderRow['biaya_layanan'] ?? 0);
    $proteksi = (int)($orderRow['biaya_proteksi'] ?? 0);
    return max(0, $total - $layanan - $proteksi);
}

/**
 * Ambil angka badge antrean untuk sidebar admin.
 */
function getAdminSidebarCounts(PDO $db): array
{
    $counts = [
        'verifikasi_pending' => 0,
        'escrow_siap'        => 0,
        'produk_takedown'    => 0,
    ];
    try {
        $counts['verifikasi_pending'] = (int)$db->query("
            SELECT COUNT(*) FROM pengguna WHERE peran = 'user' AND status_verifikasi = 'menunggu'
        ")->fetchColumn();

        $counts['escrow_siap'] = (int)$db->query("
            SELECT COUNT(*) FROM pesanan WHERE status_pesanan = 'selesai' AND status_escrow = 'siap_dicairkan'
        ")->fetchColumn();

        $counts['produk_takedown'] = (int)$db->query("
            SELECT COUNT(*) FROM produk WHERE dinonaktifkan_admin = 1
        ")->fetchColumn();
    } catch (PDOException $e) {
        // fallback 0
    }
    return $counts;
}

$adminSidebarCounts = getAdminSidebarCounts($db);
