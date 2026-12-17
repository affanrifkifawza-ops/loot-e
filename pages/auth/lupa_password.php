<?php
// lupa_password.php - Lupa & Ganti Kata Sandi Pengguna Loot-E (2 Tahap Tanpa Mailer/OTP)
require_once dirname(__DIR__, 2) . "/includes/auth.php";

$redirect = sanitizeInternalRedirect($_GET["redirect"] ?? $_POST["redirect"] ?? null, "index.php");
$redirectQuery = $redirect !== 'index.php' ? '?redirect=' . urlencode($redirect) : '';

// Jika sudah login, langsung arahkan ke tujuan
if (isLoggedIn()) {
  if (hasRole('admin')) {
    header("Location: admin/index.php");
  } else {
    header("Location: " . $redirect);
  }
  exit;
}

// Token CSRF untuk keamanan formulir
if (empty($_SESSION['csrf_lupa_password'])) {
  $_SESSION['csrf_lupa_password'] = bin2hex(random_bytes(32));
}

// Aksi kembali ke tahap 1 (ganti email target)
if (isset($_GET['reset']) && $_GET['reset'] === '1') {
  unset($_SESSION['password_reset_flow']);
  header("Location: lupa_password.php" . $redirectQuery);
  exit;
}

$error = "";
$fieldErrors = [];

// Validasi masa berlaku sesi reset (15 menit)
if (isset($_SESSION['password_reset_flow'])) {
  $flow = $_SESSION['password_reset_flow'];
  if (!is_array($flow) || empty($flow['user_id']) || empty($flow['email']) || (int)($flow['expires_at'] ?? 0) < time()) {
    unset($_SESSION['password_reset_flow']);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
      $error = "Sesi pengaturan ulang kata sandi telah berakhir. Silakan masukkan kembali alamat email Anda.";
    }
  }
}

$resetFlow = $_SESSION['password_reset_flow'] ?? null;
$step = (is_array($resetFlow) && !empty($resetFlow['user_id']) && !empty($resetFlow['email'])) ? 'reset' : 'email';

// Proses submit POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $postedToken = (string)($_POST['csrf_token'] ?? '');
  $action      = (string)($_POST['action'] ?? '');

  if (!hash_equals((string)$_SESSION['csrf_lupa_password'], $postedToken)) {
    $error = "Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.";
  } elseif ($action === 'verify_email') {
    $rawEmail = trim((string)($_POST['email'] ?? ''));
    $email    = filter_var($rawEmail, FILTER_VALIDATE_EMAIL);

    if ($rawEmail === '') {
      $fieldErrors['email'] = "Alamat email wajib diisi.";
    } elseif (!$email || mb_strlen($rawEmail) > 100) {
      $fieldErrors['email'] = "Format alamat email tidak valid (contoh: nama@contoh.com).";
    }

    if (empty($fieldErrors)) {
      try {
        $db = getDbConnection();
        ensureAdminSchemaColumns($db);
        $stmt = $db->prepare("SELECT id, email, peran, status_akun, alasan_suspend FROM pengguna WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
          $fieldErrors['email'] = "Alamat email tidak terdaftar di Loot-E.";
        } elseif (($user['status_akun'] ?? 'aktif') === 'nonaktif') {
          $alasanSuspend = trim((string)($user['alasan_suspend'] ?? ''));
          $error = $alasanSuspend !== ''
            ? ("Akun ini dinonaktifkan oleh admin. Alasan: " . $alasanSuspend)
            : "Akun ini sedang dinonaktifkan oleh admin. Hubungi dukungan Loot-E untuk bantuan.";
        } elseif (($user['peran'] ?? 'user') === 'admin') {
          $error = "Reset kata sandi langsung tidak tersedia untuk akun administrator.";
        } else {
          $_SESSION['password_reset_flow'] = [
            'user_id'    => (int)$user['id'],
            'email'      => (string)$user['email'],
            'expires_at' => time() + 900,
          ];
          $_SESSION['csrf_lupa_password'] = bin2hex(random_bytes(32));

          header("Location: lupa_password.php" . $redirectQuery);
          exit;
        }
      } catch (PDOException $e) {
        $error = "Terjadi gangguan sistem koneksi. Silakan coba lagi.";
      }
    }
    $step = 'email';
  } elseif ($action === 'reset_password') {
    if (!is_array($resetFlow) || empty($resetFlow['user_id']) || empty($resetFlow['email']) || (int)($resetFlow['expires_at'] ?? 0) < time()) {
      unset($_SESSION['password_reset_flow']);
      $resetFlow = null;
      $step = 'email';
      $error = "Sesi pengaturan ulang kata sandi telah berakhir. Silakan masukkan kembali alamat email Anda.";
    } else {
      $password        = (string)($_POST['password'] ?? '');
      $confirmPassword = (string)($_POST['confirm_password'] ?? '');

      if ($password === '') {
        $fieldErrors['password'] = "Kata sandi baru wajib diisi.";
      } elseif (strlen($password) < 8) {
        $fieldErrors['password'] = "Kata sandi minimal harus 8 karakter.";
      } elseif (strlen($password) > 255) {
        $fieldErrors['password'] = "Kata sandi maksimal 255 karakter.";
      }

      if ($confirmPassword === '') {
        $fieldErrors['confirm_password'] = "Konfirmasi kata sandi wajib diisi.";
      } elseif ($password !== $confirmPassword) {
        $fieldErrors['confirm_password'] = "Konfirmasi kata sandi tidak cocok.";
      }

      if (empty($fieldErrors)) {
        try {
          $db = getDbConnection();
          ensureAdminSchemaColumns($db);
          $stmt = $db->prepare("SELECT id, peran, status_akun, alasan_suspend FROM pengguna WHERE id = ? AND email = ? LIMIT 1");
          $stmt->execute([(int)$resetFlow['user_id'], (string)$resetFlow['email']]);
          $user = $stmt->fetch();

          if (!$user) {
            unset($_SESSION['password_reset_flow']);
            $resetFlow = null;
            $step = 'email';
            $error = "Akun tidak ditemukan. Silakan masukkan kembali alamat email Anda.";
          } elseif (($user['status_akun'] ?? 'aktif') === 'nonaktif') {
            unset($_SESSION['password_reset_flow']);
            $resetFlow = null;
            $step = 'email';
            $alasanSuspend = trim((string)($user['alasan_suspend'] ?? ''));
            $error = $alasanSuspend !== ''
              ? ("Akun ini dinonaktifkan oleh admin. Alasan: " . $alasanSuspend)
              : "Akun ini sedang dinonaktifkan oleh admin. Hubungi dukungan Loot-E untuk bantuan.";
          } elseif (($user['peran'] ?? 'user') === 'admin') {
            unset($_SESSION['password_reset_flow']);
            $resetFlow = null;
            $step = 'email';
            $error = "Reset kata sandi langsung tidak tersedia untuk akun administrator.";
          } else {
            $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
            $stmtUpdate = $db->prepare("UPDATE pengguna SET password = ? WHERE id = ?");
            $stmtUpdate->execute([$hashedPassword, (int)$user['id']]);

            unset($_SESSION['password_reset_flow'], $_SESSION['csrf_lupa_password']);

            header("Location: login.php" . $redirectQuery);
            exit;
          }
        } catch (PDOException $e) {
          $error = "Terjadi gangguan database. Silakan coba lagi.";
        }
      }
    }
  }
}

$csrfToken = (string)($_SESSION['csrf_lupa_password'] ?? '');
$targetEmail = is_array($resetFlow) ? (string)($resetFlow['email'] ?? '') : '';
$resetEmailUrl = 'lupa_password.php?reset=1' . ($redirect !== 'index.php' ? '&redirect=' . urlencode($redirect) : '');
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= $step === 'reset' ? 'Ganti Kata Sandi - Loot-E' : 'Lupa Kata Sandi - Loot-E' ?></title>
  <link rel="icon" type="image/png" href="assets/logo.png">
  <link rel="apple-touch-icon" href="assets/logo.png">
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="https://unpkg.com/@phosphor-icons/web"></script>
  <script src="https://cdn.tailwindcss.com/3.4.17"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif']
          },
          colors: {
            brand: {
              yellow: "#FFC914",
              dark: "#272727",
              footer: "#272727",
              bg: "#F4F5F7",
              accent: "#16A34A",
            },
          },
        },
      },
    };
  </script>
  <style>
    a:focus-visible,
    button:focus-visible,
    input:focus-visible {
      outline: 2px solid #FFC914;
      outline-offset: 2px;
    }

    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after {
        animation-duration: 0.01ms !important;
        transition-duration: 0.01ms !important;
      }
    }
  </style>
</head>

<body class="bg-white font-sans antialiased text-[#272727] min-h-[100dvh]">
  <div class="min-h-[100dvh] flex flex-col lg:flex-row">
    <!-- Panel Kiri: Formulir Lupa / Ganti Kata Sandi -->
    <div class="w-full lg:w-auto lg:min-w-0 flex-1 flex flex-col justify-between px-5 py-5 sm:px-8 sm:py-6 lg:px-10 xl:px-14 bg-white overflow-y-auto">
      <!-- Top Bar: Logo Kiri & Tautan Daftar Kanan -->
      <header class="w-full flex items-center justify-between gap-4">
        <a href="landingpage.php" class="inline-flex items-center gap-2.5 min-h-[44px] group">
          <img src="assets/logo.png" alt="Logo Loot-E" width="36" height="36" fetchpriority="high"
            class="w-9 h-9 rounded-full object-cover border border-gray-200 shrink-0" />
          <span class="font-extrabold text-lg tracking-tight text-[#272727]">Loot-<span class="text-[#D9A700] sm:text-brand-yellow">E</span></span>
        </a>

        <p class="text-xs sm:text-sm text-gray-600 flex items-center gap-1">
          <span class="hidden sm:inline">Belum punya akun?</span>
          <a href="register.php<?= htmlspecialchars($redirectQuery, ENT_QUOTES, 'UTF-8') ?>"
            class="inline-flex items-center min-h-[44px] px-1 font-bold text-[#272727] hover:text-[#FFC914] transition">
            Daftar
          </a>
        </p>
      </header>

      <!-- Konten Utama -->
      <main class="w-full max-w-[390px] mx-auto my-auto py-8 sm:py-10">
        <?php if ($step === 'email'): ?>
          <div class="text-center mb-7">
            <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-snug">
              Lupa Kata Sandi
            </h1>
            <p class="text-gray-600 text-sm mt-1.5 leading-relaxed">
              Masukkan alamat email yang terdaftar untuk mengganti kata sandi akun Anda.
            </p>
          </div>

          <!-- Alert Error -->
          <?php if (!empty($error)): ?>
            <div class="mb-5 p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs sm:text-sm flex items-start gap-2.5" role="alert">
              <i class="ph ph-warning-circle text-lg flex-shrink-0 text-red-600 mt-0.5" aria-hidden="true"></i>
              <div class="flex-1 font-medium leading-relaxed"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
          <?php endif; ?>

          <form id="form-verify-email" action="lupa_password.php<?= htmlspecialchars($redirectQuery, ENT_QUOTES, 'UTF-8') ?>" method="POST" class="space-y-4" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="action" value="verify_email" />
            <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect, ENT_QUOTES, 'UTF-8') ?>" />

            <!-- Input Email -->
            <div>
              <label for="email" class="block text-xs font-semibold text-[#272727] mb-1.5">Alamat Email</label>
              <input type="email" id="email" name="email" placeholder="email@contoh.com" required
                autocomplete="email" inputmode="email"
                value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                aria-describedby="email-error"
                aria-invalid="<?= isset($fieldErrors['email']) ? 'true' : 'false' ?>"
                class="w-full min-h-[46px] px-3.5 py-2.5 rounded-xl border <?= isset($fieldErrors['email']) ? 'border-red-400 bg-red-50/30 focus:border-red-500 focus:ring-red-500/20' : 'border-gray-200 hover:border-gray-300 bg-white focus:border-[#272727] focus:ring-[#FFC914]/35' ?> text-[#272727] text-sm placeholder-gray-400 focus:outline-none focus:ring-2 transition" />
              <p id="email-error" class="<?= isset($fieldErrors['email']) ? 'flex' : 'hidden' ?> items-center gap-1.5 text-xs text-red-600 font-medium mt-1.5" role="alert">
                <i class="ph ph-warning-circle text-base flex-shrink-0 text-red-500" aria-hidden="true"></i>
                <span class="error-text"><?= htmlspecialchars($fieldErrors['email'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
              </p>
            </div>

            <!-- Tombol Lanjutkan -->
            <div class="pt-1">
              <button type="submit" id="btn-verify-submit"
                class="w-full min-h-[48px] py-3 px-4 rounded-xl font-bold text-sm text-[#272727] bg-[#FFC914] hover:bg-[#f2be10] active:scale-[0.99] transition shadow-[inset_0_1px_0_rgba(255,255,255,0.45),0_1px_2px_rgba(39,39,39,0.08)] flex items-center justify-center gap-2 cursor-pointer disabled:opacity-75 disabled:cursor-not-allowed">
                <span class="btn-text">Lanjutkan</span>
                <i class="ph ph-arrow-right font-bold text-base btn-icon" aria-hidden="true"></i>
                <i class="ph ph-spinner animate-spin text-lg hidden btn-loading" aria-hidden="true"></i>
              </button>
            </div>
          </form>
        <?php else: ?>
          <div class="text-center mb-6">
            <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-snug">
              Ganti Kata Sandi
            </h1>
            <p class="text-gray-600 text-sm mt-1.5 leading-relaxed">
              Gunakan kata sandi yang kuat dan unik untuk menjaga keamanan akun Anda.
            </p>
          </div>

          <!-- Informasi Email Target -->
          <div class="mb-5 px-3.5 py-2.5 rounded-xl bg-[#F8F9FA] border border-gray-200 flex items-center justify-between gap-2 text-xs">
            <div class="flex items-center gap-2 min-w-0 text-gray-700">
              <i class="ph ph-envelope-simple text-base text-gray-500 shrink-0" aria-hidden="true"></i>
              <span class="font-semibold text-[#272727] truncate"><?= htmlspecialchars($targetEmail, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <a href="<?= htmlspecialchars($resetEmailUrl, ENT_QUOTES, 'UTF-8') ?>"
              class="shrink-0 font-semibold text-gray-600 hover:text-[#FFC914] transition">
              Ganti email
            </a>
          </div>

          <!-- Alert Error -->
          <?php if (!empty($error)): ?>
            <div class="mb-5 p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs sm:text-sm flex items-start gap-2.5" role="alert">
              <i class="ph ph-warning-circle text-lg flex-shrink-0 text-red-600 mt-0.5" aria-hidden="true"></i>
              <div class="flex-1 font-medium leading-relaxed"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
          <?php endif; ?>

          <form id="form-reset-password" action="lupa_password.php<?= htmlspecialchars($redirectQuery, ENT_QUOTES, 'UTF-8') ?>" method="POST" class="space-y-4" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
            <input type="hidden" name="action" value="reset_password" />
            <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect, ENT_QUOTES, 'UTF-8') ?>" />

            <!-- Input Kata Sandi Baru -->
            <div>
              <label for="password" class="block text-xs font-semibold text-[#272727] mb-1.5">Kata sandi baru</label>
              <div class="relative">
                <input type="password" id="password" name="password" placeholder="Masukkan kata sandi anda" required minlength="8" maxlength="255"
                  autocomplete="new-password"
                  aria-describedby="password-error req-len"
                  aria-invalid="<?= isset($fieldErrors['password']) ? 'true' : 'false' ?>"
                  class="w-full min-h-[46px] pl-3.5 pr-12 py-2.5 rounded-xl border <?= isset($fieldErrors['password']) ? 'border-red-400 bg-red-50/30 focus:border-red-500 focus:ring-red-500/20' : 'border-gray-200 hover:border-gray-300 bg-white focus:border-[#272727] focus:ring-[#FFC914]/35' ?> text-[#272727] text-sm placeholder-gray-400 focus:outline-none focus:ring-2 transition" />
                <button type="button" onclick="toggleVis('password', this)" aria-label="Tampilkan atau sembunyikan kata sandi baru"
                  class="absolute right-0.5 top-1/2 -translate-y-1/2 w-11 h-11 flex items-center justify-center text-gray-500 hover:text-[#272727] rounded-lg transition cursor-pointer">
                  <i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>
                </button>
              </div>
              <p id="password-error" class="<?= isset($fieldErrors['password']) ? 'flex' : 'hidden' ?> items-center gap-1.5 text-xs text-red-600 font-medium mt-1.5" role="alert">
                <i class="ph ph-warning-circle text-base flex-shrink-0 text-red-500" aria-hidden="true"></i>
                <span class="error-text"><?= htmlspecialchars($fieldErrors['password'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
              </p>

              <!-- Requirement Hint: Minimal 8 karakter -->
              <div id="req-len" class="flex items-center gap-1.5 text-xs text-gray-500 mt-1.5 transition-colors">
                <i class="ph ph-circle text-xs req-icon text-gray-400" aria-hidden="true"></i>
                <span>Minimal 8 karakter</span>
              </div>
            </div>

            <!-- Input Konfirmasi Kata Sandi -->
            <div>
              <label for="confirm_password" class="block text-xs font-semibold text-[#272727] mb-1.5">Konfirmasi Kata Sandi</label>
              <div class="relative">
                <input type="password" id="confirm_password" name="confirm_password" placeholder="Konfirmasi kata sandi anda" required maxlength="255"
                  autocomplete="new-password"
                  aria-describedby="confirm_password-error"
                  aria-invalid="<?= isset($fieldErrors['confirm_password']) ? 'true' : 'false' ?>"
                  class="w-full min-h-[46px] pl-3.5 pr-12 py-2.5 rounded-xl border <?= isset($fieldErrors['confirm_password']) ? 'border-red-400 bg-red-50/30 focus:border-red-500 focus:ring-red-500/20' : 'border-gray-200 hover:border-gray-300 bg-white focus:border-[#272727] focus:ring-[#FFC914]/35' ?> text-[#272727] text-sm placeholder-gray-400 focus:outline-none focus:ring-2 transition" />
                <button type="button" onclick="toggleVis('confirm_password', this)" aria-label="Tampilkan atau sembunyikan konfirmasi kata sandi"
                  class="absolute right-0.5 top-1/2 -translate-y-1/2 w-11 h-11 flex items-center justify-center text-gray-500 hover:text-[#272727] rounded-lg transition cursor-pointer">
                  <i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>
                </button>
              </div>
              <p id="confirm_password-error" class="<?= isset($fieldErrors['confirm_password']) ? 'flex' : 'hidden' ?> items-center gap-1.5 text-xs text-red-600 font-medium mt-1.5" role="alert">
                <i class="ph ph-warning-circle text-base flex-shrink-0 text-red-500" aria-hidden="true"></i>
                <span class="error-text"><?= htmlspecialchars($fieldErrors['confirm_password'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
              </p>
              <p id="confirm_password-match" class="hidden items-center gap-1.5 text-xs text-emerald-700 font-medium mt-1.5">
                <i class="ph ph-check-circle text-base flex-shrink-0 text-emerald-600" aria-hidden="true"></i>
                <span>Kata sandi cocok</span>
              </p>
            </div>

            <!-- Tombol Simpan -->
            <div class="pt-2">
              <button type="submit" id="btn-reset-submit"
                class="w-full min-h-[48px] py-3 px-4 rounded-xl font-bold text-sm text-[#272727] bg-[#FFC914] hover:bg-[#f2be10] active:scale-[0.99] transition shadow-[inset_0_1px_0_rgba(255,255,255,0.45),0_1px_2px_rgba(39,39,39,0.08)] flex items-center justify-center gap-2 cursor-pointer disabled:opacity-75 disabled:cursor-not-allowed">
                <span class="btn-text">Simpan</span>
                <i class="ph ph-spinner animate-spin text-lg hidden btn-loading" aria-hidden="true"></i>
              </button>
            </div>
          </form>
        <?php endif; ?>

        <div class="mt-5 text-center">
          <a href="login.php<?= htmlspecialchars($redirectQuery, ENT_QUOTES, 'UTF-8') ?>"
            class="inline-flex items-center justify-center gap-1.5 min-h-[44px] px-2 text-xs font-semibold text-gray-600 hover:text-[#FFC914] transition">
            <i class="ph ph-arrow-left text-sm" aria-hidden="true"></i>
            <span>Kembali ke halaman Masuk</span>
          </a>
        </div>
      </main>

      <!-- Footer Panel Kiri -->
      <footer class="w-full flex flex-col sm:flex-row items-center justify-between gap-2 pt-4 text-xs text-gray-500">
        <span>&copy; <?= date('Y') ?> Loot-E</span>
        <nav aria-label="Tautan bantuan" class="flex items-center gap-3">
          <a href="landingpage.php" class="inline-flex items-center min-h-[44px] px-1.5 hover:text-[#272727] transition">Beranda</a>
          <a href="help.php" class="inline-flex items-center min-h-[44px] px-1.5 hover:text-[#272727] transition">Pusat Bantuan</a>
        </nav>
      </footer>
    </div>

    <!-- Panel Kanan: Onboarding Interaktif -->
    <?php require_once dirname(__DIR__, 2) . '/components/auth_onboarding_panel.php'; ?>
  </div>

  <script>
    function toggleVis(fieldId, btn) {
      var inp = document.getElementById(fieldId);
      if (!inp) return;
      var isPassword = inp.type === 'password';
      inp.type = isPassword ? 'text' : 'password';
      btn.innerHTML = isPassword ?
        '<i class="ph ph-eye text-lg" aria-hidden="true"></i>' :
        '<i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>';
    }

    (() => {
      function setFieldError(input, errorId, message) {
        const errEl = document.getElementById(errorId);
        if (errEl) {
          const textSpan = errEl.querySelector('.error-text');
          if (textSpan) textSpan.textContent = message;
          errEl.classList.remove('hidden');
          errEl.classList.add('flex');
        }
        if (input) {
          input.setAttribute('aria-invalid', 'true');
          input.classList.remove('border-gray-200', 'hover:border-gray-300', 'bg-white', 'focus:border-[#272727]', 'focus:ring-[#FFC914]/35');
          input.classList.add('border-red-400', 'bg-red-50/30', 'focus:border-red-500', 'focus:ring-red-500/20');
        }
      }

      function clearFieldError(input, errorId) {
        const errEl = document.getElementById(errorId);
        if (errEl) {
          errEl.classList.add('hidden');
          errEl.classList.remove('flex');
        }
        if (input) {
          input.setAttribute('aria-invalid', 'false');
          input.classList.remove('border-red-400', 'bg-red-50/30', 'focus:border-red-500', 'focus:ring-red-500/20');
          input.classList.add('border-gray-200', 'hover:border-gray-300', 'bg-white', 'focus:border-[#272727]', 'focus:ring-[#FFC914]/35');
        }
      }

      // Validasi Tahap 1: Verifikasi Email
      const verifyForm = document.getElementById('form-verify-email');
      if (verifyForm) {
        const email = document.getElementById('email');
        const submitBtn = document.getElementById('btn-verify-submit');
        const btnText = submitBtn.querySelector('.btn-text');
        const btnIcon = submitBtn.querySelector('.btn-icon');
        const btnLoading = submitBtn.querySelector('.btn-loading');
        let emailTouched = false;

        function validateEmailField() {
          const val = email.value.trim();
          if (!val) {
            setFieldError(email, 'email-error', 'Alamat email wajib diisi.');
            return false;
          }
          const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
          if (!emailRegex.test(val)) {
            setFieldError(email, 'email-error', 'Format alamat email tidak valid (contoh: nama@contoh.com).');
            return false;
          }
          if (val.length > 100) {
            setFieldError(email, 'email-error', 'Alamat email terlalu panjang (maks. 100 karakter).');
            return false;
          }
          clearFieldError(email, 'email-error');
          return true;
        }

        email.addEventListener('blur', () => {
          emailTouched = true;
          validateEmailField();
        });

        email.addEventListener('input', () => {
          if (emailTouched || email.getAttribute('aria-invalid') === 'true') {
            validateEmailField();
          }
        });

        verifyForm.addEventListener('submit', (e) => {
          emailTouched = true;
          if (!validateEmailField()) {
            e.preventDefault();
            email.focus();
            return;
          }
          submitBtn.disabled = true;
          if (btnText) btnText.textContent = 'Memeriksa...';
          if (btnIcon) btnIcon.classList.add('hidden');
          if (btnLoading) btnLoading.classList.remove('hidden');
        });

        window.addEventListener('pageshow', (e) => {
          if (e.persisted) {
            submitBtn.disabled = false;
            if (btnText) btnText.textContent = 'Lanjutkan';
            if (btnIcon) btnIcon.classList.remove('hidden');
            if (btnLoading) btnLoading.classList.add('hidden');
          }
        });
      }

      // Validasi Tahap 2: Ganti Kata Sandi
      const resetForm = document.getElementById('form-reset-password');
      if (resetForm) {
        const password = document.getElementById('password');
        const confirmPassword = document.getElementById('confirm_password');
        const submitBtn = document.getElementById('btn-reset-submit');
        const btnText = submitBtn.querySelector('.btn-text');
        const btnLoading = submitBtn.querySelector('.btn-loading');
        const reqLen = document.getElementById('req-len');
        const confirmMatch = document.getElementById('confirm_password-match');

        const touched = {
          password: false,
          confirm_password: false
        };

        function updatePasswordRequirement() {
          const hasLen = password.value.length >= 8;
          if (hasLen) {
            reqLen.className = 'flex items-center gap-1.5 text-xs text-emerald-600 font-medium mt-1.5 transition-colors';
            reqLen.querySelector('.req-icon').className = 'ph ph-check-circle text-xs req-icon text-emerald-600';
            reqLen.querySelector('span').textContent = 'Minimal 8 karakter terpenuhi';
          } else {
            reqLen.className = 'flex items-center gap-1.5 text-xs text-gray-500 mt-1.5 transition-colors';
            reqLen.querySelector('.req-icon').className = 'ph ph-circle text-xs req-icon text-gray-400';
            reqLen.querySelector('span').textContent = 'Minimal 8 karakter';
          }
        }

        function validatePasswordField() {
          const val = password.value;
          if (!val) {
            setFieldError(password, 'password-error', 'Kata sandi baru wajib diisi.');
            return false;
          }
          if (val.length < 8) {
            setFieldError(password, 'password-error', 'Kata sandi minimal harus 8 karakter.');
            return false;
          }
          if (val.length > 255) {
            setFieldError(password, 'password-error', 'Kata sandi maksimal 255 karakter.');
            return false;
          }
          clearFieldError(password, 'password-error');
          return true;
        }

        function validateConfirmPasswordField() {
          const pwdVal = password.value;
          const confirmVal = confirmPassword.value;

          if (!confirmVal) {
            confirmMatch.classList.add('hidden');
            confirmMatch.classList.remove('flex');
            setFieldError(confirmPassword, 'confirm_password-error', 'Konfirmasi kata sandi wajib diisi.');
            return false;
          }

          if (pwdVal !== confirmVal) {
            confirmMatch.classList.add('hidden');
            confirmMatch.classList.remove('flex');
            setFieldError(confirmPassword, 'confirm_password-error', 'Konfirmasi kata sandi tidak cocok.');
            return false;
          }

          clearFieldError(confirmPassword, 'confirm_password-error');
          if (pwdVal.length >= 8) {
            confirmMatch.classList.remove('hidden');
            confirmMatch.classList.add('flex');
          } else {
            confirmMatch.classList.add('hidden');
            confirmMatch.classList.remove('flex');
          }
          return true;
        }

        password.addEventListener('blur', () => {
          touched.password = true;
          validatePasswordField();
        });

        confirmPassword.addEventListener('blur', () => {
          touched.confirm_password = true;
          validateConfirmPasswordField();
        });

        password.addEventListener('input', () => {
          updatePasswordRequirement();
          if (touched.password || password.getAttribute('aria-invalid') === 'true') {
            validatePasswordField();
          }
          if (touched.confirm_password || confirmPassword.value.length > 0) {
            validateConfirmPasswordField();
          }
        });

        confirmPassword.addEventListener('input', () => {
          if (touched.confirm_password || confirmPassword.getAttribute('aria-invalid') === 'true' || confirmPassword.value.length >= password.value.length) {
            validateConfirmPasswordField();
          }
        });

        resetForm.addEventListener('submit', (e) => {
          touched.password = true;
          touched.confirm_password = true;

          const isPasswordValid = validatePasswordField();
          const isConfirmValid = validateConfirmPasswordField();

          if (!isPasswordValid || !isConfirmValid) {
            e.preventDefault();
            if (!isPasswordValid) {
              password.focus();
            } else {
              confirmPassword.focus();
            }
            return;
          }

          submitBtn.disabled = true;
          if (btnText) btnText.textContent = 'Menyimpan...';
          if (btnLoading) btnLoading.classList.remove('hidden');
        });

        window.addEventListener('pageshow', (e) => {
          if (e.persisted) {
            submitBtn.disabled = false;
            if (btnText) btnText.textContent = 'Simpan';
            if (btnLoading) btnLoading.classList.add('hidden');
          }
        });
      }
    })();
  </script>
</body>

</html>
