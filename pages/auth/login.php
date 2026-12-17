<?php
// login.php - Login Pengguna Loot-E
require_once dirname(__DIR__, 2) . "/includes/auth.php";

$redirect = sanitizeInternalRedirect($_GET["redirect"] ?? $_POST["redirect"] ?? null, "index.php");

// Jika sudah login, langsung arahkan ke tujuan
if (isLoggedIn()) {
  if (hasRole('admin')) {
    header("Location: admin/index.php");
  } else {
    header("Location: " . $redirect);
  }
  exit;
}

$error = "";
$info = "";
$fieldErrors = [];
if (isset($_GET['suspended']) && $_GET['suspended'] === '1') {
  $reasonParam = trim((string)($_GET['reason'] ?? ''));
  $error = $reasonParam !== ''
    ? ("Akun Anda sedang dinonaktifkan oleh admin. Alasan: " . $reasonParam)
    : "Akun Anda sedang dinonaktifkan oleh admin. Hubungi dukungan Loot-E untuk informasi lebih lanjut.";
} elseif ($redirect !== "index.php" && $_SERVER["REQUEST_METHOD"] !== "POST") {
  $info = "Silakan login terlebih dahulu untuk melanjutkan.";
}

// Proses saat form disubmit via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $rawEmail = trim($_POST['email'] ?? '');
  $email    = filter_var($rawEmail, FILTER_VALIDATE_EMAIL);
  $password = $_POST['password'] ?? '';

  if (empty($rawEmail)) {
    $fieldErrors['email'] = "Alamat email wajib diisi.";
  } elseif (!$email) {
    $fieldErrors['email'] = "Format email tidak valid (contoh: nama@contoh.com).";
  }

  if (empty($password)) {
    $fieldErrors['password'] = "Kata sandi wajib diisi.";
  }

  if (empty($fieldErrors)) {
    try {
      $db   = getDbConnection();
      ensureProfileSchemaColumns($db);
      ensureAdminSchemaColumns($db);
      $stmt = $db->prepare("SELECT id, nama, email, password, peran, is_verified, status_akun, alasan_suspend, foto_profil FROM pengguna WHERE email = ?");
      $stmt->execute([$email]);
      $user = $stmt->fetch();

      if (!$user || !password_verify($password, $user['password'])) {
        $error = "Email atau kata sandi salah. Silakan periksa kembali.";
        $fieldErrors['password'] = "Email atau kata sandi tidak cocok.";
      } elseif (($user['status_akun'] ?? 'aktif') === 'nonaktif') {
        $alasanSuspend = trim((string)($user['alasan_suspend'] ?? ''));
        $error = $alasanSuspend !== ''
          ? ("Akun ini dinonaktifkan oleh admin. Alasan: " . $alasanSuspend)
          : "Akun ini sedang dinonaktifkan oleh admin. Hubungi dukungan Loot-E untuk bantuan.";
      } else {
        session_regenerate_id(true);
        $_SESSION['user_id']     = (int)$user['id'];
        $_SESSION['nama']        = $user['nama'];
        $_SESSION['email']       = $user['email'];
        $_SESSION['peran']       = $user['peran'];
        $_SESSION['is_verified'] = (int)$user['is_verified'];
        $_SESSION['foto_profil'] = $user['foto_profil'] ?? null;

        if ($user['peran'] === 'admin') {
          header("Location: admin/index.php");
        } else {
          header("Location: " . $redirect);
        }
        exit;
      }
    } catch (PDOException $e) {
      $error = "Terjadi gangguan sistem koneksi. Silakan coba lagi.";
    }
  }
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Login - Loot-E</title>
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
    <!-- Panel Kiri: Formulir Login (Referensi 1) -->
    <div class="w-full lg:w-auto lg:min-w-0 flex-1 flex flex-col justify-between px-5 py-5 sm:px-8 sm:py-6 lg:px-10 xl:px-14 bg-white">
      <!-- Top Bar: Logo Kiri & Tautan Daftar Kanan -->
      <header class="w-full flex items-center justify-between gap-4">
        <a href="landingpage.php" class="inline-flex items-center gap-2.5 min-h-[44px] group">
          <img src="assets/logo.png" alt="Logo Loot-E" width="36" height="36" fetchpriority="high"
            class="w-9 h-9 rounded-full object-cover border border-gray-200 shrink-0" />
          <span class="font-extrabold text-lg tracking-tight text-[#272727]">Loot-<span class="text-[#D9A700] sm:text-brand-yellow">E</span></span>
        </a>

        <p class="text-xs sm:text-sm text-gray-600 flex items-center gap-1">
          <span class="hidden sm:inline">Belum punya akun?</span>
          <a href="register.php<?= $redirect !== 'index.php' ? '?redirect=' . urlencode($redirect) : '' ?>"
            class="inline-flex items-center min-h-[44px] px-1 font-bold text-[#272727] underline decoration-[#272727]/60 hover:decoration-[#FFC914] decoration-2 underline-offset-4 transition">
            Daftar
          </a>
        </p>
      </header>

      <!-- Konten Utama Login -->
      <main class="w-full max-w-[390px] mx-auto my-auto py-8 sm:py-10">
        <div class="text-center mb-7">
          <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-snug">
            Selamat Datang di Loot-E
          </h1>
          <p class="text-gray-600 text-sm mt-1.5 leading-relaxed">
            Masukkan detail akun Anda untuk mulai bertransaksi.
          </p>
        </div>

        <!-- Alert Info -->
        <?php if (!empty($info)): ?>
          <div class="mb-5 p-3.5 rounded-xl bg-[#FFF8E1] border border-amber-200 text-[#92400E] text-xs sm:text-sm flex items-start gap-2.5" role="status">
            <i class="ph ph-info text-lg flex-shrink-0 text-amber-700 mt-0.5" aria-hidden="true"></i>
            <div class="flex-1 font-medium leading-relaxed"><?= htmlspecialchars($info, ENT_QUOTES, 'UTF-8') ?></div>
          </div>
        <?php endif; ?>

        <!-- Alert Error -->
        <?php if (!empty($error)): ?>
          <div class="mb-5 p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs sm:text-sm flex items-start gap-2.5" role="alert">
            <i class="ph ph-warning-circle text-lg flex-shrink-0 text-red-600 mt-0.5" aria-hidden="true"></i>
            <div class="flex-1 font-medium leading-relaxed"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
          </div>
        <?php endif; ?>

        <form id="form-login" action="login.php<?= $redirect !== 'index.php' ? '?redirect=' . urlencode($redirect) : '' ?>" method="POST" class="space-y-4" novalidate>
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
            <div class="flex justify-end mt-1.5">
              <a href="lupa_password.php<?= $redirect !== 'index.php' ? '?redirect=' . urlencode($redirect) : '' ?>"
                class="inline-flex items-center py-0.5 text-xs font-semibold text-gray-600 hover:text-[#272727] underline decoration-[#272727]/60 hover:decoration-[#FFC914] decoration-2 underline-offset-4 transition">
                Lupa Kata Sandi?
              </a>
            </div>
          </div>

          <!-- Input Kata Sandi -->
          <div>
            <label for="password" class="block text-xs font-semibold text-[#272727] mb-1.5">Kata Sandi</label>
            <div class="relative">
              <input type="password" id="password" name="password" placeholder="Masukkan kata sandi" required
                autocomplete="current-password"
                aria-describedby="password-error"
                aria-invalid="<?= isset($fieldErrors['password']) ? 'true' : 'false' ?>"
                class="w-full min-h-[46px] pl-3.5 pr-12 py-2.5 rounded-xl border <?= isset($fieldErrors['password']) ? 'border-red-400 bg-red-50/30 focus:border-red-500 focus:ring-red-500/20' : 'border-gray-200 hover:border-gray-300 bg-white focus:border-[#272727] focus:ring-[#FFC914]/35' ?> text-[#272727] text-sm placeholder-gray-400 focus:outline-none focus:ring-2 transition" />
              <button type="button" onclick="toggleVis('password', this)" aria-label="Tampilkan atau sembunyikan kata sandi"
                class="absolute right-0.5 top-1/2 -translate-y-1/2 w-11 h-11 flex items-center justify-center text-gray-500 hover:text-[#272727] rounded-lg transition cursor-pointer">
                <i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>
              </button>
            </div>
            <p id="password-error" class="<?= isset($fieldErrors['password']) ? 'flex' : 'hidden' ?> items-center gap-1.5 text-xs text-red-600 font-medium mt-1.5" role="alert">
              <i class="ph ph-warning-circle text-base flex-shrink-0 text-red-500" aria-hidden="true"></i>
              <span class="error-text"><?= htmlspecialchars($fieldErrors['password'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
            </p>
          </div>

          <!-- Tombol Masuk -->
          <div class="pt-1">
            <button type="submit" id="btn-submit"
              class="w-full min-h-[48px] py-3 px-4 rounded-xl font-bold text-sm text-[#272727] bg-[#FFC914] hover:bg-[#f2be10] active:scale-[0.99] transition shadow-[inset_0_1px_0_rgba(255,255,255,0.45),0_1px_2px_rgba(39,39,39,0.08)] flex items-center justify-center gap-2 cursor-pointer disabled:opacity-75 disabled:cursor-not-allowed">
              <span class="btn-text">Masuk</span>
              <i class="ph ph-arrow-right font-bold text-base btn-icon" aria-hidden="true"></i>
              <i class="ph ph-spinner animate-spin text-lg hidden btn-loading" aria-hidden="true"></i>
            </button>
          </div>
        </form>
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

    <!-- Panel Kanan: Onboarding Interaktif (Referensi 2) -->
    <?php require_once dirname(__DIR__, 2) . '/components/auth_onboarding_panel.php'; ?>
  </div>

  <script>
    function toggleVis(fieldId, btn) {
      var inp = document.getElementById(fieldId);
      var isPassword = inp.type === 'password';
      inp.type = isPassword ? 'text' : 'password';
      btn.innerHTML = isPassword ?
        '<i class="ph ph-eye text-lg" aria-hidden="true"></i>' :
        '<i class="ph ph-eye-slash text-lg" aria-hidden="true"></i>';
    }

    (() => {
      const form = document.getElementById('form-login');
      if (!form) return;

      const email = document.getElementById('email');
      const password = document.getElementById('password');
      const submitBtn = document.getElementById('btn-submit');
      const btnText = submitBtn.querySelector('.btn-text');
      const btnIcon = submitBtn.querySelector('.btn-icon');
      const btnLoading = submitBtn.querySelector('.btn-loading');

      const touched = {
        email: false,
        password: false
      };

      function setFieldError(input, errorId, message) {
        const errEl = document.getElementById(errorId);
        if (errEl) {
          const textSpan = errEl.querySelector('.error-text');
          if (textSpan) textSpan.textContent = message;
          errEl.classList.remove('hidden');
          errEl.classList.add('flex');
        }
        input.setAttribute('aria-invalid', 'true');
        input.classList.remove('border-gray-200', 'hover:border-gray-300', 'bg-white', 'focus:border-[#272727]', 'focus:ring-[#FFC914]/35');
        input.classList.add('border-red-400', 'bg-red-50/30', 'focus:border-red-500', 'focus:ring-red-500/20');
      }

      function clearFieldError(input, errorId) {
        const errEl = document.getElementById(errorId);
        if (errEl) {
          errEl.classList.add('hidden');
          errEl.classList.remove('flex');
        }
        input.setAttribute('aria-invalid', 'false');
        input.classList.remove('border-red-400', 'bg-red-50/30', 'focus:border-red-500', 'focus:ring-red-500/20');
        input.classList.add('border-gray-200', 'hover:border-gray-300', 'bg-white', 'focus:border-[#272727]', 'focus:ring-[#FFC914]/35');
      }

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
        clearFieldError(email, 'email-error');
        return true;
      }

      function validatePasswordField() {
        const val = password.value;
        if (!val) {
          setFieldError(password, 'password-error', 'Kata sandi wajib diisi.');
          return false;
        }
        clearFieldError(password, 'password-error');
        return true;
      }

      // Validasi saat blur (user selesai mengisi input)
      email.addEventListener('blur', () => {
        touched.email = true;
        validateEmailField();
      });

      password.addEventListener('blur', () => {
        touched.password = true;
        validatePasswordField();
      });

      // Real-time validasi saat mengetik (hanya jika sudah disentuh / ada error)
      email.addEventListener('input', () => {
        if (touched.email || email.getAttribute('aria-invalid') === 'true') {
          validateEmailField();
        }
      });

      password.addEventListener('input', () => {
        if (touched.password || password.getAttribute('aria-invalid') === 'true') {
          validatePasswordField();
        }
      });

      form.addEventListener('submit', (e) => {
        touched.email = true;
        touched.password = true;

        const isEmailValid = validateEmailField();
        const isPasswordValid = validatePasswordField();

        if (!isEmailValid || !isPasswordValid) {
          e.preventDefault();
          if (!isEmailValid) {
            email.focus();
          } else {
            password.focus();
          }
          return;
        }

        submitBtn.disabled = true;
        if (btnText) btnText.textContent = 'Memproses...';
        if (btnIcon) btnIcon.classList.add('hidden');
        if (btnLoading) btnLoading.classList.remove('hidden');
      });
    })();
  </script>
</body>

</html>