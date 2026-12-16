<?php
// keamanan_akun.php - Halaman Keamanan Akun & Ubah Password Loot-E
require_once dirname(__DIR__, 2) . "/includes/auth.php";

if (!isLoggedIn()) {
    header("Location: login.php?redirect=keamanan_akun.php");
    exit;
}
blockAdminAccess();

$db = getDbConnection();
$userId = (int)$_SESSION['user_id'];

// Sinkronkan data terbaru pengguna dari database (termasuk is_verified / BR-04)
$stmtUser = $db->prepare("
    SELECT id, nama, email, password, peran, no_hp, is_verified, created_at
    FROM pengguna
    WHERE id = ?
    LIMIT 1
");
$stmtUser->execute([$userId]);
$userRow = $stmtUser->fetch();

if (!$userRow) {
    header("Location: auth.php?action=logout");
    exit;
}

$_SESSION['nama']        = $userRow['nama'];
$_SESSION['email']       = $userRow['email'];
$_SESSION['peran']       = $userRow['peran'];
$_SESSION['is_verified'] = (int)$userRow['is_verified'];

$currentUser = [
    'id'          => (int)$userRow['id'],
    'nama'        => (string)$userRow['nama'],
    'email'       => (string)$userRow['email'],
    'peran'       => (string)$userRow['peran'],
    'is_verified' => (int)$userRow['is_verified'],
];

$isVerified         = (int)$userRow['is_verified'] === 1;
$userNoHp           = trim((string)($userRow['no_hp'] ?? ''));
$hasPhone           = $userNoHp !== '';
$navActivePage      = 'keamanan';
$accountActiveMenu  = 'keamanan';
$accountSidebarUser = [
    'nama'        => $currentUser['nama'],
    'email'       => $currentUser['email'],
    'is_verified' => $currentUser['is_verified'],
];

// CSRF token untuk form ubah password
if (empty($_SESSION['csrf_keamanan'])) {
    $_SESSION['csrf_keamanan'] = bin2hex(random_bytes(32));
}
$csrfKeamanan = $_SESSION['csrf_keamanan'];

// Ambil flash message dari redirect sebelumnya jika ada
$flash = null;
if (!empty($_SESSION['keamanan_flash']) && is_array($_SESSION['keamanan_flash'])) {
    $flash = $_SESSION['keamanan_flash'];
    unset($_SESSION['keamanan_flash']);
}

// Helper format nomor telepon untuk tampilan (selaras dengan alamat_user.php)
function formatTeleponKeamanan(string $telepon): string
{
    $clean = preg_replace('/\s+/', '', $telepon);
    if ($clean !== '' && str_starts_with($clean, '0') && strlen($clean) >= 9) {
        $rest = substr($clean, 1);
        return '+62 ' . substr($rest, 0, 3) . '-' . substr($rest, 3, 4) . '-' . substr($rest, 7);
    }
    return $telepon;
}

// Helper format waktu WIB berbahasa Indonesia
function formatTanggalWibKeamanan(int $timestamp): string
{
    $bulanMap = [
        1  => 'Jan', 2  => 'Feb', 3  => 'Mar', 4  => 'Apr',
        5  => 'Mei', 6  => 'Jun', 7  => 'Jul', 8  => 'Agu',
        9  => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    $dt = new DateTimeImmutable('@' . $timestamp);
    $dt = $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
    $bulan = $bulanMap[(int)$dt->format('n')] ?? $dt->format('M');
    return $dt->format('d') . ' ' . $bulan . ' ' . $dt->format('Y, H:i') . ' WIB';
}

$fieldErrors = [];
$forcedState = null;

// Proses ubah password (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken  = (string)($_POST['csrf_token'] ?? '');
    $passwordBaru = (string)($_POST['password_baru'] ?? '');
    $konfirmasi   = (string)($_POST['konfirmasi_password'] ?? '');

    if (!hash_equals($csrfKeamanan, $postedToken)) {
        $flash = [
            'type'    => 'error',
            'message' => 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.',
        ];
        $forcedState = 'password';
    } else {
        if ($passwordBaru === '') {
            $fieldErrors['password_baru'] = 'Password baru wajib diisi.';
        } elseif (strlen($passwordBaru) > 255) {
            $fieldErrors['password_baru'] = 'Password baru maksimal 255 karakter.';
        } elseif (
            strlen($passwordBaru) < 8 ||
            !preg_match('/[A-Z]/', $passwordBaru) ||
            !preg_match('/[a-z]/', $passwordBaru) ||
            !preg_match('/[0-9]/', $passwordBaru)
        ) {
            $fieldErrors['password_baru'] = 'Password belum memenuhi seluruh kriteria keamanan di bawah.';
        } elseif (password_verify($passwordBaru, (string)$userRow['password'])) {
            $fieldErrors['password_baru'] = 'Password baru tidak boleh sama dengan password saat ini.';
        }

        if ($konfirmasi === '') {
            $fieldErrors['konfirmasi_password'] = 'Konfirmasi password baru wajib diisi.';
        } elseif ($passwordBaru !== $konfirmasi) {
            $fieldErrors['konfirmasi_password'] = 'Konfirmasi password tidak cocok dengan password baru.';
        }

        if (!empty($fieldErrors)) {
            $flash = [
                'type'    => 'error',
                'message' => 'Periksa kembali password baru yang kamu masukkan.',
            ];
            $forcedState = 'password';
        } else {
            try {
                $hashedPassword = password_hash($passwordBaru, PASSWORD_DEFAULT);
                $stmtUpdate = $db->prepare("UPDATE pengguna SET password = ? WHERE id = ?");
                $stmtUpdate->execute([$hashedPassword, $userId]);

                session_regenerate_id(true);
                $_SESSION['csrf_keamanan'] = bin2hex(random_bytes(32));
                if (!isset($_SESSION['password_updated_at']) || !is_array($_SESSION['password_updated_at'])) {
                    $_SESSION['password_updated_at'] = [];
                }
                $_SESSION['password_updated_at'][$userId] = formatTanggalWibKeamanan(time());
                $_SESSION['keamanan_flash'] = [
                    'type'    => 'success',
                    'message' => 'Password akun berhasil diperbarui.',
                ];

                header("Location: keamanan_akun.php");
                exit;
            } catch (Throwable $e) {
                $flash = [
                    'type'    => 'error',
                    'message' => 'Gagal menyimpan password baru. Silakan coba lagi.',
                ];
                $forcedState = 'password';
            }
        }
    }
}

// Tentukan waktu perubahan password terakhir (session terbaru atau fallback created_at akun)
$passwordUpdatedLabel = $_SESSION['password_updated_at'][$userId] ?? null;
if (!$passwordUpdatedLabel) {
    $createdTs = !empty($userRow['created_at']) ? strtotime((string)$userRow['created_at']) : false;
    $passwordUpdatedLabel = $createdTs !== false
        ? formatTanggalWibKeamanan($createdTs)
        : formatTanggalWibKeamanan(time());
}

// Tentukan state awal tampilan
if ($forcedState !== null) {
    $initialState = $forcedState;
} elseif (isset($_GET['state']) && $_GET['state'] === 'password') {
    $initialState = 'password';
} else {
    $initialState = 'overview';
}
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title><?= $initialState === 'password' ? 'Ubah Password | Loot-E' : 'Keamanan Akun | Loot-E' ?></title>
    <link rel="icon" type="image/png" href="assets/logo.png">
    <link rel="apple-touch-icon" href="assets/logo.png">

    <link rel="preconnect" href="https://fonts.googleapis.com" />
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />

    <script src="https://unpkg.com/@phosphor-icons/web"></script>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        ye: '#FFC914',
                        ch: '#272727',
                        brand: {
                            yellow: '#FFC914',
                            dark: '#272727',
                            footer: '#272727',
                            bg: '#F4F4F4'
                        }
                    },
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                        hd: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif']
                    }
                }
            }
        };
    </script>

    <style>
        :root {
            --brand-yellow: #FFC914;
            --brand-dark: #272727;
        }

        a[href],
        button:not(:disabled),
        summary,
        select:not(:disabled),
        label[for] {
            cursor: pointer;
        }

        button:disabled,
        input:disabled {
            cursor: not-allowed;
        }

        a:focus-visible,
        button:focus-visible,
        input:focus-visible {
            outline: 2px solid var(--brand-yellow);
            outline-offset: 2px;
        }

        .field-error {
            border-color: #DC2626 !important;
            background-color: #FEF2F2 !important;
        }

        @media (prefers-reduced-motion: reduce) {
            * {
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
                animation-duration: 0.01ms !important;
            }
        }
    </style>
</head>

<body class="bg-[#F4F4F4] font-sans text-gray-800 antialiased min-h-screen flex flex-col">

    <!-- Header & Navigasi Utama -->
    <?php require_once 'components/navbar.php'; ?>

    <!-- Konten Utama -->
    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 md:px-12 py-8 md:py-10">
        <div class="flex flex-col lg:flex-row items-start gap-6">

            <!-- Sidebar Navigasi Akun -->
            <?php require_once 'components/account_sidebar.php'; ?>

            <!-- Area Konten Utama Keamanan Akun & Ubah Password -->
            <section class="flex-1 w-full min-w-0">

                <!-- Header Judul Halaman (Dinamis mengikuti state overview / password) -->
                <header>
                    <h1 id="page-heading-title" class="text-2xl sm:text-[26px] font-extrabold text-[#272727] tracking-tight leading-tight">
                        <?= $initialState === 'password' ? 'Ubah Password' : 'Keamanan Akun' ?>
                    </h1>
                    <p id="page-heading-desc" class="text-xs sm:text-[13px] text-gray-600 mt-1">
                        <?= $initialState === 'password'
                            ? 'Perbarui password akunmu untuk menjaga keamanan dan privasi.'
                            : 'Kelola password dan informasi keamanan akun Loot-E' ?>
                    </p>
                </header>

                <!-- ============================================================== -->
                <!-- STATE 1: KEAMANAN AKUN (RINGKASAN & INFORMASI AKUN)            -->
                <!-- ============================================================== -->
                <div id="section-overview" class="mt-5 space-y-4<?= $initialState === 'password' ? ' hidden' : '' ?>">

                    <!-- 1. Banner Status Keamanan Akun -->
                    <div class="bg-[#FFFBE8] border border-[#F3E8BA] px-5 py-4 sm:px-6 sm:py-5 rounded-[2px] flex items-start gap-4">
                        <div class="w-11 h-11 rounded-lg bg-[#FEF0B8] flex items-center justify-center shrink-0">
                            <i class="ph-fill ph-shield-check text-2xl text-[#D99B00]" aria-hidden="true"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                <?php if ($isVerified && $hasPhone): ?>
                                    Akun Kamu Terlindungi
                                <?php elseif (!$isVerified): ?>
                                    Akun Belum Terverifikasi
                                <?php else: ?>
                                    Lengkapi Keamanan Akunmu
                                <?php endif; ?>
                            </h2>
                            <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                <?php if ($isVerified && $hasPhone): ?>
                                    Informasi akunmu sudah lengkap dan terverifikasi.
                                <?php elseif (!$isVerified && !$hasPhone): ?>
                                    Lengkapi nomor HP di profil dan selesaikan verifikasi akun agar akunmu terlindungi penuh.
                                <?php elseif (!$isVerified): ?>
                                    Selesaikan verifikasi akun agar perlindungan dan akses penjualan di Loot-E aktif.
                                <?php else: ?>
                                    Tambahkan nomor HP di halaman profil agar informasi akunmu semakin lengkap.
                                <?php endif; ?>
                            </p>
                            <div class="flex flex-wrap items-center gap-x-5 gap-y-1.5 mt-2.5">
                                <span class="inline-flex items-center gap-1.5 text-xs font-medium text-[#272727]">
                                    <i class="ph-fill ph-check-circle text-sm text-[#15803D] shrink-0" aria-hidden="true"></i>
                                    <span>Email terhubung</span>
                                </span>
                                <?php if ($isVerified): ?>
                                    <span class="inline-flex items-center gap-1.5 text-xs font-medium text-[#272727]">
                                        <i class="ph-fill ph-check-circle text-sm text-[#15803D] shrink-0" aria-hidden="true"></i>
                                        <span>Akun terverifikasi</span>
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1.5 text-xs font-medium text-[#92400E]">
                                        <i class="ph-fill ph-warning-circle text-sm text-[#B45309] shrink-0" aria-hidden="true"></i>
                                        <span>Akun belum terverifikasi</span>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- 2. Kartu Password & Tombol Ubah Password -->
                    <div class="bg-white border border-gray-200/80 p-5 sm:p-6 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.02)] flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                        <div class="flex items-start gap-4 min-w-0">
                            <div class="w-11 h-11 rounded-md bg-[#F4F5F7] border border-gray-100 flex items-center justify-center shrink-0">
                                <i class="ph ph-lock text-xl text-[#272727]" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                    Password
                                </h2>
                                <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                    Gunakan password yang kuat dan unik untuk menjaga keamanan akunmu.
                                </p>
                                <p class="text-[11px] sm:text-xs text-gray-600 mt-2">
                                    Terakhir diubah: <span id="display-password-updated"><?= htmlspecialchars($passwordUpdatedLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                </p>
                            </div>
                        </div>

                        <button type="button" id="btn-ubah-password"
                            class="inline-flex items-center justify-center min-h-[44px] bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] font-bold text-xs sm:text-[13px] px-6 py-2.5 rounded-[2px] transition shrink-0 self-start sm:self-center shadow-xs">
                            Ubah Password
                        </button>
                    </div>

                    <!-- 3. Kartu Informasi Akun (Email & Nomor Telepon) -->
                    <div class="bg-white border border-gray-200/80 p-5 sm:p-6 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                        <div class="flex items-start gap-4">
                            <div class="w-11 h-11 rounded-md bg-[#F4F5F7] border border-gray-100 flex items-center justify-center shrink-0">
                                <i class="ph ph-user text-xl text-[#272727]" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                    Informasi Akun
                                </h2>
                                <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                    Informasi utama yang terhubung dengan akun Loot-E kamu.
                                </p>
                            </div>
                        </div>

                        <div class="mt-4 divide-y divide-gray-100">
                            <!-- Baris Email -->
                            <div class="py-3.5 grid grid-cols-1 sm:grid-cols-[175px_1fr_auto] items-start sm:items-center gap-2 sm:gap-4">
                                <div class="flex items-center gap-2.5 text-xs sm:text-[13px] font-medium text-[#272727]">
                                    <i class="ph ph-envelope-simple text-base text-[#272727] shrink-0" aria-hidden="true"></i>
                                    <span>Email</span>
                                </div>
                                <p class="text-xs sm:text-[13px] font-semibold text-[#272727] break-all">
                                    <?= htmlspecialchars($currentUser['email'], ENT_QUOTES, 'UTF-8') ?>
                                </p>
                                <span class="inline-flex items-center gap-1 bg-emerald-50 text-emerald-700 text-[11px] font-semibold px-2.5 py-1 rounded-[2px] w-fit">
                                    <i class="ph-bold ph-check text-[11px]" aria-hidden="true"></i>
                                    <span>Terverifikasi</span>
                                </span>
                            </div>

                            <!-- Baris Nomor Telepon -->
                            <div class="pt-3.5 pb-1 grid grid-cols-1 sm:grid-cols-[175px_1fr_auto] items-start sm:items-center gap-2 sm:gap-4">
                                <div class="flex items-center gap-2.5 text-xs sm:text-[13px] font-medium text-[#272727]">
                                    <i class="ph ph-phone text-base text-[#272727] shrink-0" aria-hidden="true"></i>
                                    <span>Nomor Telepon</span>
                                </div>
                                <p id="display-no-hp" class="text-xs sm:text-[13px] <?= $hasPhone ? 'font-semibold text-[#272727] tabular-nums' : 'text-gray-600' ?>">
                                    <?php if ($hasPhone): ?>
                                        <?= htmlspecialchars(formatTeleponKeamanan($userNoHp), ENT_QUOTES, 'UTF-8') ?>
                                    <?php else: ?>
                                        Nomor HP belum diatur.
                                        <a href="edit_profile.php#no_hp" class="text-[#272727] font-semibold underline hover:text-amber-700 transition">Lengkapi di Profil</a>
                                    <?php endif; ?>
                                </p>
                                <?php if ($hasPhone): ?>
                                    <span class="inline-flex items-center gap-1 bg-emerald-50 text-emerald-700 text-[11px] font-semibold px-2.5 py-1 rounded-[2px] w-fit">
                                        <i class="ph-bold ph-check text-[11px]" aria-hidden="true"></i>
                                        <span>Terverifikasi</span>
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1 bg-[#FFF8E1] text-[#92400E] text-[11px] font-semibold px-2.5 py-1 rounded-[2px] w-fit">
                                        <i class="ph-bold ph-warning-circle text-[11px]" aria-hidden="true"></i>
                                        <span>Belum Diatur</span>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- 4. Kartu Verifikasi Akun (Menyesuaikan is_verified di database) -->
                    <div class="bg-white border border-gray-200/80 p-5 sm:p-6 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                        <div class="flex items-start gap-4">
                            <div class="w-11 h-11 rounded-md bg-[#F4F5F7] border border-gray-100 flex items-center justify-center shrink-0">
                                <i class="ph ph-shield-check text-xl text-[#272727]" aria-hidden="true"></i>
                            </div>
                            <div class="min-w-0 flex-1">
                                <h2 class="text-sm sm:text-[15px] font-bold text-[#272727] leading-snug">
                                    Verifikasi Akun
                                </h2>
                                <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                    Status verifikasi identitas akunmu di Loot-E.
                                </p>

                                <?php if ($isVerified): ?>
                                    <div class="mt-3">
                                        <span class="inline-flex items-center gap-1 bg-emerald-50 text-emerald-700 text-[11px] font-semibold px-2.5 py-1 rounded-[2px]">
                                            <i class="ph-bold ph-check text-[11px]" aria-hidden="true"></i>
                                            <span>Terverifikasi</span>
                                        </span>
                                    </div>
                                    <p class="text-xs text-gray-600 mt-3 leading-relaxed max-w-xl">
                                        Akun kamu telah diverifikasi. Kini kamu dapat melakukan penjualan, menerima pesanan, serta menggunakan seluruh fitur di Loot-E.
                                    </p>
                                <?php else: ?>
                                    <div class="mt-3">
                                        <span class="inline-flex items-center gap-1 bg-[#FFF8E1] text-[#92400E] text-[11px] font-semibold px-2.5 py-1 rounded-[2px]">
                                            <i class="ph-bold ph-warning-circle text-[11px]" aria-hidden="true"></i>
                                            <span>Belum Terverifikasi</span>
                                        </span>
                                    </div>
                                    <p class="text-xs text-gray-600 mt-3 leading-relaxed max-w-xl">
                                        Akun kamu belum terverifikasi. Lengkapi verifikasi identitas terlebih dahulu untuk mulai menjual produk dan membuka seluruh fitur di Loot-E.
                                        <a href="verifikasi_akun.php" class="text-[#272727] font-semibold underline hover:text-amber-700 transition">Verifikasi Sekarang</a>
                                    </p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- 5. Strip Tips Keamanan Akun -->
                    <div class="border border-gray-300/90 px-5 py-4 sm:px-6 sm:py-5 rounded-[2px] flex flex-col sm:flex-row sm:items-center gap-4 sm:gap-6">
                        <div class="flex items-center gap-3 sm:min-w-[205px] shrink-0">
                            <i class="ph ph-lightbulb text-2xl text-[#D99B00] shrink-0" aria-hidden="true"></i>
                            <h2 class="text-xs sm:text-[13px] font-bold text-[#272727]">
                                Tips Keamanan Akun
                            </h2>
                        </div>

                        <div class="hidden sm:block w-px self-stretch bg-gray-300/90 shrink-0" aria-hidden="true"></div>

                        <ul class="flex-1 min-w-0 space-y-1.5 text-xs text-gray-600">
                            <li class="flex items-start gap-2.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-brand-yellow mt-1.5 shrink-0" aria-hidden="true"></span>
                                <span>Gunakan password dengan kombinasi huruf, angka, dan simbol.</span>
                            </li>
                            <li class="flex items-start gap-2.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-brand-yellow mt-1.5 shrink-0" aria-hidden="true"></span>
                                <span>Jangan bagikan password atau informasi akun kepada siapa pun.</span>
                            </li>
                            <li class="flex items-start gap-2.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-brand-yellow mt-1.5 shrink-0" aria-hidden="true"></span>
                                <span>Pastikan email dan nomor telepon yang terhubung selalu aktif.</span>
                            </li>
                        </ul>
                    </div>

                </div>

                <!-- ============================================================== -->
                <!-- STATE 2: FORM UBAH PASSWORD                                    -->
                <!-- ============================================================== -->
                <div id="section-password" class="mt-5 space-y-5<?= $initialState === 'password' ? '' : ' hidden' ?>">

                    <!-- Banner Jaga Keamanan Akunmu -->
                    <div class="bg-[#FFFBE8] border border-[#F3E8BA] px-5 py-4 rounded-[2px] flex items-center gap-3.5">
                        <div class="w-10 h-10 rounded-full bg-brand-yellow flex items-center justify-center shrink-0">
                            <i class="ph-bold ph-shield-check text-xl text-[#272727]" aria-hidden="true"></i>
                        </div>
                        <div class="min-w-0">
                            <h2 class="text-sm font-bold text-[#272727] leading-snug">
                                Jaga Keamanan Akunmu
                            </h2>
                            <p class="text-xs text-gray-600 mt-0.5 leading-relaxed">
                                Gunakan password yang kuat dan unik untuk melindungi akunmu di Loot-E.
                            </p>
                        </div>
                    </div>

                    <!-- Grid 2 Kolom: Form Ubah Password & Tips Password Aman -->
                    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">

                        <!-- Kolom Kiri: Kartu Form Ubah Password -->
                        <div class="lg:col-span-8 bg-white border border-gray-200/80 p-6 sm:p-7 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]">
                            <div class="flex items-center gap-2.5 pb-4 border-b border-gray-200/80">
                                <i class="ph ph-lock-open text-lg text-[#272727] shrink-0" aria-hidden="true"></i>
                                <h2 class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Ubah Password
                                </h2>
                            </div>

                            <form id="form-ubah-password" method="POST" action="keamanan_akun.php" novalidate class="mt-5 space-y-5">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfKeamanan, ENT_QUOTES, 'UTF-8') ?>" />

                                <!-- Input Password Baru -->
                                <div>
                                    <label for="input-password-baru" class="block text-xs sm:text-[13px] font-bold text-[#272727] mb-2">
                                        Password Baru <span class="text-red-600">*</span>
                                    </label>
                                    <div class="relative">
                                        <input type="password" id="input-password-baru" name="password_baru"
                                            autocomplete="new-password" required maxlength="255"
                                            placeholder="Buat password baru"
                                            <?= isset($fieldErrors['password_baru']) ? 'aria-invalid="true" ' : '' ?>aria-describedby="password-rules-list err-password-baru"
                                            class="w-full min-h-[44px] bg-white border border-gray-300 rounded-md pl-3.5 pr-12 py-2.5 text-xs sm:text-[13px] text-[#272727] placeholder:text-gray-500 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition<?= isset($fieldErrors['password_baru']) ? ' field-error' : '' ?>" />
                                        <button type="button" data-toggle-password="input-password-baru"
                                            aria-label="Tampilkan password baru" aria-pressed="false"
                                            class="absolute right-0.5 top-1/2 -translate-y-1/2 w-10 h-10 flex items-center justify-center text-gray-600 hover:text-[#272727] rounded-md transition">
                                            <i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                    <p id="err-password-baru" role="alert" class="<?= isset($fieldErrors['password_baru']) ? '' : 'hidden ' ?>mt-1.5 text-xs font-medium text-red-600"><?= htmlspecialchars($fieldErrors['password_baru'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>

                                    <!-- Daftar Kriteria Password (Live Validation) -->
                                    <ul id="password-rules-list" class="mt-3 space-y-1.5 text-xs text-gray-600">
                                        <li data-rule="minLength" class="flex items-center gap-2 transition-colors">
                                            <i class="ph ph-check-circle text-sm text-gray-400 shrink-0" aria-hidden="true"></i>
                                            <span>Minimal 8 karakter</span>
                                        </li>
                                        <li data-rule="uppercase" class="flex items-center gap-2 transition-colors">
                                            <i class="ph ph-check-circle text-sm text-gray-400 shrink-0" aria-hidden="true"></i>
                                            <span>Mengandung huruf besar (A-Z)</span>
                                        </li>
                                        <li data-rule="lowercase" class="flex items-center gap-2 transition-colors">
                                            <i class="ph ph-check-circle text-sm text-gray-400 shrink-0" aria-hidden="true"></i>
                                            <span>Mengandung huruf kecil (a-z)</span>
                                        </li>
                                        <li data-rule="number" class="flex items-center gap-2 transition-colors">
                                            <i class="ph ph-check-circle text-sm text-gray-400 shrink-0" aria-hidden="true"></i>
                                            <span>Mengandung angka (0-9)</span>
                                        </li>
                                    </ul>
                                </div>

                                <!-- Input Konfirmasi Password Baru -->
                                <div>
                                    <label for="input-konfirmasi-password" class="block text-xs sm:text-[13px] font-bold text-[#272727] mb-2">
                                        Konfirmasi Password Baru <span class="text-red-600">*</span>
                                    </label>
                                    <div class="relative">
                                        <input type="password" id="input-konfirmasi-password" name="konfirmasi_password"
                                            autocomplete="new-password" required maxlength="255"
                                            placeholder="Ulangi password baru"
                                            <?= isset($fieldErrors['konfirmasi_password']) ? 'aria-invalid="true" ' : '' ?>aria-describedby="err-konfirmasi-password"
                                            class="w-full min-h-[44px] bg-white border border-gray-300 rounded-md pl-3.5 pr-12 py-2.5 text-xs sm:text-[13px] text-[#272727] placeholder:text-gray-500 focus:outline-none focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition<?= isset($fieldErrors['konfirmasi_password']) ? ' field-error' : '' ?>" />
                                        <button type="button" data-toggle-password="input-konfirmasi-password"
                                            aria-label="Tampilkan konfirmasi password baru" aria-pressed="false"
                                            class="absolute right-0.5 top-1/2 -translate-y-1/2 w-10 h-10 flex items-center justify-center text-gray-600 hover:text-[#272727] rounded-md transition">
                                            <i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                    <p id="err-konfirmasi-password" role="alert" class="<?= isset($fieldErrors['konfirmasi_password']) ? '' : 'hidden ' ?>mt-1.5 text-xs font-medium text-red-600"><?= htmlspecialchars($fieldErrors['konfirmasi_password'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                                </div>

                                <!-- Tombol Aksi: Batal & Simpan Perubahan -->
                                <div class="pt-1 flex flex-wrap items-center gap-3">
                                    <button type="button" id="btn-batal-password"
                                        class="min-h-[44px] px-7 py-2.5 rounded-[2px] border border-gray-300 bg-white hover:bg-gray-50 active:scale-[0.99] text-xs sm:text-[13px] font-bold text-[#272727] transition">
                                        Batal
                                    </button>
                                    <button type="submit" id="btn-simpan-password"
                                        class="inline-flex items-center justify-center gap-2 min-h-[44px] px-7 py-2.5 rounded-[2px] bg-brand-yellow hover:brightness-95 active:scale-[0.99] disabled:opacity-70 text-xs sm:text-[13px] font-bold text-[#272727] transition shadow-xs">
                                        <span id="btn-simpan-label">Simpan Perubahan</span>
                                    </button>
                                </div>

                                <!-- Catatan Keamanan Perangkat -->
                                <div class="bg-[#F4F4F4] rounded-[2px] px-4 py-3 flex items-start gap-2.5">
                                    <i class="ph ph-clock text-sm text-[#272727] mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <p class="text-[11px] sm:text-xs text-gray-600 leading-relaxed">
                                        Demi keamanan, pastikan kamu sedang menggunakan perangkat pribadi saat mengubah password.
                                    </p>
                                </div>
                            </form>
                        </div>

                        <!-- Kolom Kanan: Kartu Tips Password Aman -->
                        <aside class="lg:col-span-4 bg-white border border-gray-200/80 p-5 sm:p-6 rounded-[2px] shadow-[0_1px_2px_rgba(0,0,0,0.02)]" aria-labelledby="heading-tips-password">
                            <div class="flex items-center gap-2 pb-4 border-b border-gray-200/80">
                                <i class="ph ph-key text-lg text-[#272727] shrink-0" aria-hidden="true"></i>
                                <h2 id="heading-tips-password" class="text-sm sm:text-[15px] font-bold text-[#272727]">
                                    Tips Password Aman
                                </h2>
                            </div>

                            <ul class="mt-4 space-y-3.5 text-xs text-gray-600 leading-relaxed">
                                <li class="flex items-start gap-2.5">
                                    <i class="ph-fill ph-check-circle text-base text-[#15803D] mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span>Gunakan minimal 8 karakter.</span>
                                </li>
                                <li class="flex items-start gap-2.5">
                                    <i class="ph-fill ph-check-circle text-base text-[#15803D] mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span>Gabungkan huruf besar, huruf kecil, dan angka.</span>
                                </li>
                                <li class="flex items-start gap-2.5">
                                    <i class="ph-fill ph-check-circle text-base text-[#15803D] mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span>Hindari menggunakan nama, tanggal lahir, atau informasi pribadi lainnya.</span>
                                </li>
                                <li class="flex items-start gap-2.5">
                                    <i class="ph-fill ph-check-circle text-base text-[#15803D] mt-0.5 shrink-0" aria-hidden="true"></i>
                                    <span>Gunakan password yang berbeda dengan akun lain.</span>
                                </li>
                            </ul>
                        </aside>

                    </div>
                </div>

            </section>
        </div>
    </main>

    <!-- Reusable Confirmation Modal Standar Loot-E -->
    <?php require_once 'components/confirm_modal.php'; ?>

    <!-- Toast Notifikasi (Standar Loot-E: fixed bottom-6 left-6 dengan aksen border-l-4) -->
    <div id="keamanan-toast" role="status" aria-live="polite"
        class="fixed bottom-6 left-6 z-50 hidden bg-brand-dark text-white border-l-4 border-brand-yellow px-4 py-3 rounded-md text-xs font-medium shadow-lg max-w-sm">
    </div>

    <!-- Footer & Help FAB -->
    <?php require_once 'components/footer.php'; ?>

    <!-- Script Interaktivitas UI & Manajemen State (Overview <-> Ubah Password) -->
    <script>
        (function () {
            const pageTitle = document.getElementById('page-heading-title');
            const pageDesc = document.getElementById('page-heading-desc');
            const sectionOverview = document.getElementById('section-overview');
            const sectionPassword = document.getElementById('section-password');

            const btnUbahPassword = document.getElementById('btn-ubah-password');
            const btnBatalPassword = document.getElementById('btn-batal-password');
            const btnSimpanPassword = document.getElementById('btn-simpan-password');
            const btnSimpanLabel = document.getElementById('btn-simpan-label');

            const formPassword = document.getElementById('form-ubah-password');
            const inputPasswordBaru = document.getElementById('input-password-baru');
            const inputKonfirmasi = document.getElementById('input-konfirmasi-password');
            const errPasswordBaru = document.getElementById('err-password-baru');
            const errKonfirmasi = document.getElementById('err-konfirmasi-password');

            const initialFlash = <?= json_encode($flash, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const ruleEls = {
                minLength: document.querySelector('#password-rules-list [data-rule="minLength"]'),
                uppercase: document.querySelector('#password-rules-list [data-rule="uppercase"]'),
                lowercase: document.querySelector('#password-rules-list [data-rule="lowercase"]'),
                number: document.querySelector('#password-rules-list [data-rule="number"]'),
            };

            const toast = document.getElementById('keamanan-toast');
            let toastTimer = null;

            function showToast(message, type) {
                if (!toast || !message) return;
                toast.textContent = message;
                toast.classList.remove('hidden', 'border-brand-yellow', 'border-red-500');
                toast.classList.add(type === 'error' ? 'border-red-500' : 'border-brand-yellow');
                if (toastTimer) clearTimeout(toastTimer);
                toastTimer = setTimeout(function () {
                    toast.classList.add('hidden');
                }, 3500);
            }

            function setFieldError(inputEl, errEl, message) {
                if (errEl) {
                    if (message) {
                        errEl.textContent = message;
                        errEl.classList.remove('hidden');
                    } else {
                        errEl.textContent = '';
                        errEl.classList.add('hidden');
                    }
                }
                if (inputEl) {
                    if (message) {
                        inputEl.classList.add('field-error');
                        inputEl.setAttribute('aria-invalid', 'true');
                    } else {
                        inputEl.classList.remove('field-error');
                        inputEl.removeAttribute('aria-invalid');
                    }
                }
            }

            function evaluatePasswordRules(value) {
                return {
                    minLength: value.length >= 8,
                    uppercase: /[A-Z]/.test(value),
                    lowercase: /[a-z]/.test(value),
                    number: /[0-9]/.test(value),
                };
            }

            function renderPasswordRules(value) {
                const status = evaluatePasswordRules(value);
                Object.keys(ruleEls).forEach(function (key) {
                    const li = ruleEls[key];
                    if (!li) return;
                    const icon = li.querySelector('i');
                    const met = Boolean(status[key]);

                    li.classList.toggle('text-[#15803D]', met);
                    li.classList.toggle('font-medium', met);
                    li.classList.toggle('text-gray-600', !met);

                    if (icon) {
                        icon.className = met
                            ? 'ph-fill ph-check-circle text-sm text-[#15803D] shrink-0'
                            : 'ph ph-check-circle text-sm text-gray-400 shrink-0';
                    }
                });
                return status;
            }

            function resetPasswordVisibility() {
                document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
                    const targetId = btn.getAttribute('data-toggle-password');
                    const input = document.getElementById(targetId);
                    const icon = btn.querySelector('i');
                    if (input) input.type = 'password';
                    btn.setAttribute('aria-pressed', 'false');
                    if (targetId === 'input-password-baru') {
                        btn.setAttribute('aria-label', 'Tampilkan password baru');
                    } else {
                        btn.setAttribute('aria-label', 'Tampilkan konfirmasi password baru');
                    }
                    if (icon) icon.className = 'ph ph-eye-slash text-lg';
                });
            }

            function resetPasswordForm() {
                if (formPassword) formPassword.reset();
                setFieldError(inputPasswordBaru, errPasswordBaru, '');
                setFieldError(inputKonfirmasi, errKonfirmasi, '');
                renderPasswordRules('');
                resetPasswordVisibility();
            }

            function switchState(state, shouldFocus) {
                const isPassword = state === 'password';

                sectionOverview.classList.toggle('hidden', isPassword);
                sectionPassword.classList.toggle('hidden', !isPassword);

                if (isPassword) {
                    pageTitle.textContent = 'Ubah Password';
                    pageDesc.textContent = 'Perbarui password akunmu untuk menjaga keamanan dan privasi.';
                    document.title = 'Ubah Password | Loot-E';
                    if (shouldFocus && inputPasswordBaru) {
                        inputPasswordBaru.focus();
                    }
                } else {
                    pageTitle.textContent = 'Keamanan Akun';
                    pageDesc.textContent = 'Kelola password dan informasi keamanan akun Loot-E';
                    document.title = 'Keamanan Akun | Loot-E';
                    resetPasswordForm();
                    if (shouldFocus && btnUbahPassword) {
                        btnUbahPassword.focus();
                    }
                }
            }

            // Transisi State: Overview -> Ubah Password
            if (btnUbahPassword) {
                btnUbahPassword.addEventListener('click', function () {
                    switchState('password', true);
                });
            }

            // Transisi State: Ubah Password -> Overview
            if (btnBatalPassword) {
                btnBatalPassword.addEventListener('click', function () {
                    switchState('overview', true);
                });
            }

            // Klik menu sidebar aktif saat berada di form Ubah Password -> kembali ke ringkasan Keamanan Akun
            const activeSidebarLink = document.querySelector('aside a[aria-current="page"]');
            if (activeSidebarLink) {
                activeSidebarLink.addEventListener('click', function (e) {
                    if (!sectionPassword.classList.contains('hidden')) {
                        e.preventDefault();
                        switchState('overview', false);
                    }
                });
            }

            // Toggle tampilan password (eye-slash <-> eye)
            document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const targetId = btn.getAttribute('data-toggle-password');
                    const input = document.getElementById(targetId);
                    const icon = btn.querySelector('i');
                    if (!input) return;

                    const reveal = input.type === 'password';
                    input.type = reveal ? 'text' : 'password';
                    btn.setAttribute('aria-pressed', reveal ? 'true' : 'false');

                    const labelTarget = targetId === 'input-password-baru'
                        ? 'password baru'
                        : 'konfirmasi password baru';
                    btn.setAttribute('aria-label', (reveal ? 'Sembunyikan ' : 'Tampilkan ') + labelTarget);

                    if (icon) {
                        icon.className = reveal ? 'ph ph-eye text-lg' : 'ph ph-eye-slash text-lg';
                    }
                });
            });

            // Live feedback kriteria password & hapus error saat user mengetik
            if (inputPasswordBaru) {
                inputPasswordBaru.addEventListener('input', function () {
                    renderPasswordRules(inputPasswordBaru.value);
                    if (inputPasswordBaru.value.length > 0) {
                        setFieldError(inputPasswordBaru, errPasswordBaru, '');
                    }
                    if (inputKonfirmasi && inputKonfirmasi.value.length > 0 && inputKonfirmasi.value === inputPasswordBaru.value) {
                        setFieldError(inputKonfirmasi, errKonfirmasi, '');
                    }
                });
            }

            if (inputKonfirmasi) {
                inputKonfirmasi.addEventListener('input', function () {
                    if (inputKonfirmasi.value.length > 0) {
                        setFieldError(inputKonfirmasi, errKonfirmasi, '');
                    }
                });
            }

            // Validasi Client-side & Dialog Konfirmasi sebelum Submit POST ke Backend
            if (formPassword) {
                formPassword.addEventListener('submit', function (e) {
                    e.preventDefault();

                    const passwordBaru = inputPasswordBaru ? inputPasswordBaru.value : '';
                    const konfirmasi = inputKonfirmasi ? inputKonfirmasi.value : '';
                    const rules = renderPasswordRules(passwordBaru);

                    setFieldError(inputPasswordBaru, errPasswordBaru, '');
                    setFieldError(inputKonfirmasi, errKonfirmasi, '');

                    let firstInvalid = null;

                    if (passwordBaru === '') {
                        setFieldError(inputPasswordBaru, errPasswordBaru, 'Password baru wajib diisi.');
                        firstInvalid = inputPasswordBaru;
                    } else if (passwordBaru.length > 255) {
                        setFieldError(inputPasswordBaru, errPasswordBaru, 'Password baru maksimal 255 karakter.');
                        firstInvalid = inputPasswordBaru;
                    } else if (!rules.minLength || !rules.uppercase || !rules.lowercase || !rules.number) {
                        setFieldError(inputPasswordBaru, errPasswordBaru, 'Password belum memenuhi seluruh kriteria keamanan di bawah.');
                        firstInvalid = inputPasswordBaru;
                    }

                    if (konfirmasi === '') {
                        setFieldError(inputKonfirmasi, errKonfirmasi, 'Konfirmasi password baru wajib diisi.');
                        if (!firstInvalid) firstInvalid = inputKonfirmasi;
                    } else if (passwordBaru !== konfirmasi) {
                        setFieldError(inputKonfirmasi, errKonfirmasi, 'Konfirmasi password tidak cocok dengan password baru.');
                        if (!firstInvalid) firstInvalid = inputKonfirmasi;
                    }

                    if (firstInvalid) {
                        firstInvalid.focus();
                        showToast('Periksa kembali password baru yang kamu masukkan.', 'error');
                        return;
                    }

                    const submitRealForm = function () {
                        if (btnSimpanPassword) btnSimpanPassword.disabled = true;
                        if (btnSimpanLabel) btnSimpanLabel.textContent = 'Menyimpan...';
                        HTMLFormElement.prototype.submit.call(formPassword);
                    };

                    if (typeof window.looteConfirm === 'function') {
                        window.looteConfirm({
                            title: 'Simpan Password Baru?',
                            message: 'Password akun Loot-E kamu akan diperbarui. Pastikan kamu mengingat password baru yang telah dibuat.',
                            confirmText: 'Ya, Simpan Perubahan',
                            cancelText: 'Batal',
                            variant: 'warning',
                            onConfirm: submitRealForm,
                        });
                    } else {
                        submitRealForm();
                    }
                });
            }

            // Toast demo untuk tombol sidebar yang belum memiliki halaman
            document.querySelectorAll('[data-demo-toast]').forEach(function (el) {
                el.addEventListener('click', function () {
                    const msg = el.getAttribute('data-demo-toast');
                    if (msg) showToast(msg, 'info');
                });
            });

            // Inisialisasi awal & flash message dari backend
            renderPasswordRules('');
            if (initialFlash && initialFlash.message) {
                showToast(initialFlash.message, initialFlash.type || 'success');
            }
        })();
    </script>
</body>

</html>
