<?php
// register.php - Pendaftaran Pengguna Baru Loot-E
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

$errors = [];
$fieldErrors = [];

// Proses saat form disubmit via POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $nama            = trim($_POST['nama_lengkap'] ?? '');
  $rawEmail        = trim($_POST['email'] ?? '');
  $email           = filter_var($rawEmail, FILTER_VALIDATE_EMAIL);
  $password        = $_POST['password'] ?? '';
  $confirmPassword = $_POST['confirm_password'] ?? '';
  $terms           = isset($_POST['terms']);

  // Validasi Nama Lengkap
  if (empty($nama)) {
    $fieldErrors['nama_lengkap'] = "Nama lengkap wajib diisi.";
  } elseif (mb_strlen($nama) < 3) {
    $fieldErrors['nama_lengkap'] = "Nama lengkap minimal 3 karakter.";
  } elseif (mb_strlen($nama) > 100) {
    $fieldErrors['nama_lengkap'] = "Nama lengkap maksimal 100 karakter.";
  }

  // Validasi Email
  if (empty($rawEmail)) {
    $fieldErrors['email'] = "Alamat email wajib diisi.";
  } elseif (!$email || mb_strlen($rawEmail) > 100) {
    $fieldErrors['email'] = "Format alamat email tidak valid (contoh: nama@contoh.com).";
  }

  // Validasi Kata Sandi
  if (empty($password)) {
    $fieldErrors['password'] = "Kata sandi wajib diisi.";
  } elseif (strlen($password) < 8) {
    $fieldErrors['password'] = "Kata sandi minimal harus 8 karakter.";
  }

  // Validasi Konfirmasi Kata Sandi
  if (empty($confirmPassword)) {
    $fieldErrors['confirm_password'] = "Konfirmasi kata sandi wajib diisi.";
  } elseif ($password !== $confirmPassword) {
    $fieldErrors['confirm_password'] = "Konfirmasi kata sandi tidak cocok.";
  }

  // Validasi Syarat & Ketentuan
  if (!$terms) {
    $fieldErrors['terms'] = "Anda harus menyetujui Syarat & Ketentuan untuk melanjutkan.";
  }

  if (empty($fieldErrors)) {
    try {
      $db = getDbConnection();

      $stmtCheck = $db->prepare("SELECT id FROM pengguna WHERE email = ?");
      $stmtCheck->execute([$email]);
      if ($stmtCheck->fetch()) {
        $fieldErrors['email'] = "Email tersebut sudah terdaftar. Silakan gunakan email lain atau langsung masuk.";
      } else {
        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

        $stmtInsert = $db->prepare("INSERT INTO pengguna (nama, email, password, peran, is_verified) VALUES (?, ?, ?, 'user', 0)");
        $stmtInsert->execute([$nama, $email, $hashedPassword]);

        $userId = (int)$db->lastInsertId();

        // Login otomatis setelah register
        session_regenerate_id(true);
        $_SESSION['user_id']     = $userId;
        $_SESSION['nama']        = $nama;
        $_SESSION['email']       = $email;
        $_SESSION['peran']       = 'user';
        $_SESSION['is_verified'] = 0;

        header("Location: " . $redirect);
        exit;
      }
    } catch (PDOException $e) {
      $errors[] = "Terjadi gangguan database. Silakan coba lagi.";
    }
  }
}
?>
<!doctype html>
<html lang="id">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Daftar Akun - Loot-E</title>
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
    <!-- Panel Kiri: Formulir Pendaftaran (Referensi 1) -->
    <div class="w-full lg:w-auto lg:min-w-0 flex-1 flex flex-col justify-between px-5 py-5 sm:px-8 sm:py-6 lg:px-10 xl:px-14 bg-white overflow-y-auto">
      <!-- Top Bar: Logo Kiri & Tautan Masuk Kanan -->
      <header class="w-full flex items-center justify-between gap-4">
        <a href="landingpage.php" class="inline-flex items-center gap-2.5 min-h-[44px] group">
          <img src="assets/logo.png" alt="Logo Loot-E" width="36" height="36" fetchpriority="high"
            class="w-9 h-9 rounded-full object-cover border border-gray-200 shrink-0" />
          <span class="font-extrabold text-lg tracking-tight text-[#272727]">Loot-<span class="text-[#D9A700] sm:text-brand-yellow">E</span></span>
        </a>

        <p class="text-xs sm:text-sm text-gray-600 flex items-center gap-1">
          <span class="hidden sm:inline">Sudah punya akun?</span>
          <a href="login.php<?= $redirect !== 'index.php' ? '?redirect=' . urlencode($redirect) : '' ?>"
            class="inline-flex items-center min-h-[44px] px-1 font-bold text-[#272727] underline decoration-[#272727]/60 hover:decoration-[#FFC914] decoration-2 underline-offset-4 transition">
            Masuk
          </a>
        </p>
      </header>

      <!-- Konten Utama Pendaftaran -->
      <main class="w-full max-w-[390px] mx-auto my-auto py-6 sm:py-8">
        <div class="text-center mb-6">
          <h1 class="text-2xl sm:text-[28px] font-extrabold text-[#272727] tracking-tight leading-snug">
            Buat Akun Loot-E
          </h1>
          <p class="text-gray-600 text-sm mt-1.5 leading-relaxed">
            Daftar untuk mulai jual beli, nego, dan barter elektronik.
          </p>
        </div>

        <!-- Alert Error -->
        <?php if (!empty($errors)): ?>
          <div class="mb-5 p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs sm:text-sm flex items-start gap-2.5" role="alert">
            <i class="ph ph-warning-circle text-lg flex-shrink-0 text-red-600 mt-0.5" aria-hidden="true"></i>
            <div class="flex-1 font-medium leading-relaxed">
              <ul class="list-disc ml-4 space-y-1">
                <?php foreach ($errors as $err): ?>
                  <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          </div>
        <?php endif; ?>

        <form id="form-register" action="register.php<?= $redirect !== 'index.php' ? '?redirect=' . urlencode($redirect) : '' ?>" method="POST" class="space-y-3.5" novalidate>
          <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect, ENT_QUOTES, 'UTF-8') ?>" />

          <!-- Input Nama Lengkap -->
          <div>
            <label for="nama_lengkap" class="block text-xs font-semibold text-[#272727] mb-1.5">Nama Lengkap</label>
            <input type="text" id="nama_lengkap" name="nama_lengkap" placeholder="Masukkan nama lengkap Anda" required
              autocomplete="name"
              value="<?= htmlspecialchars($_POST['nama_lengkap'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
              aria-describedby="nama_lengkap-error"
              aria-invalid="<?= isset($fieldErrors['nama_lengkap']) ? 'true' : 'false' ?>"
              class="w-full min-h-[46px] px-3.5 py-2.5 rounded-xl border <?= isset($fieldErrors['nama_lengkap']) ? 'border-red-400 bg-red-50/30 focus:border-red-500 focus:ring-red-500/20' : 'border-gray-200 hover:border-gray-300 bg-white focus:border-[#272727] focus:ring-[#FFC914]/35' ?> text-[#272727] text-sm placeholder-gray-400 focus:outline-none focus:ring-2 transition" />
            <p id="nama_lengkap-error" class="<?= isset($fieldErrors['nama_lengkap']) ? 'flex' : 'hidden' ?> items-center gap-1.5 text-xs text-red-600 font-medium mt-1.5" role="alert">
              <i class="ph ph-warning-circle text-base flex-shrink-0 text-red-500" aria-hidden="true"></i>
              <span class="error-text"><?= htmlspecialchars($fieldErrors['nama_lengkap'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
            </p>
          </div>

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

          <!-- Input Kata Sandi -->
          <div>
            <label for="password" class="block text-xs font-semibold text-[#272727] mb-1.5">Kata Sandi</label>
            <div class="relative">
              <input type="password" id="password" name="password" placeholder="Minimal 8 karakter" required minlength="8"
                autocomplete="new-password"
                aria-describedby="password-error req-len"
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
              <input type="password" id="confirm_password" name="confirm_password" placeholder="Ulangi kata sandi Anda" required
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

          <!-- Syarat & Ketentuan Checkbox -->
          <div class="pt-0.5">
            <label class="flex items-center gap-2.5 min-h-[44px] py-1 cursor-pointer text-xs text-gray-600 select-none">
              <input type="checkbox" id="terms" name="terms" required checked
                class="w-4 h-4 rounded border-gray-300 accent-[#272727] cursor-pointer shrink-0" />
              <span class="leading-snug">Saya menyetujui
                <a href="help.php" class="font-semibold text-[#272727] underline decoration-[#272727]/60 hover:decoration-[#FFC914] decoration-2 underline-offset-4 hover:text-black transition">Syarat &amp; Ketentuan</a>
                Loot-E</span>
            </label>
            <p id="terms-error" class="<?= isset($fieldErrors['terms']) ? 'flex' : 'hidden' ?> items-center gap-1.5 text-xs text-red-600 font-medium mt-1" role="alert">
              <i class="ph ph-warning-circle text-base flex-shrink-0 text-red-500" aria-hidden="true"></i>
              <span class="error-text"><?= htmlspecialchars($fieldErrors['terms'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
            </p>
          </div>

          <!-- Tombol Daftar -->
          <div class="pt-1">
            <button type="submit" id="btn-submit"
              class="w-full min-h-[48px] py-3 px-4 rounded-xl font-bold text-sm text-[#272727] bg-[#FFC914] hover:bg-[#f2be10] active:scale-[0.99] transition shadow-[inset_0_1px_0_rgba(255,255,255,0.45),0_1px_2px_rgba(39,39,39,0.08)] flex items-center justify-center gap-2 cursor-pointer disabled:opacity-75 disabled:cursor-not-allowed">
              <span class="btn-text">Daftar Akun</span>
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
      const form = document.getElementById('form-register');
      if (!form) return;

      const nama = document.getElementById('nama_lengkap');
      const email = document.getElementById('email');
      const password = document.getElementById('password');
      const confirmPassword = document.getElementById('confirm_password');
      const terms = document.getElementById('terms');
      const submitBtn = document.getElementById('btn-submit');
      const btnText = submitBtn.querySelector('.btn-text');
      const btnIcon = submitBtn.querySelector('.btn-icon');
      const btnLoading = submitBtn.querySelector('.btn-loading');

      const reqLen = document.getElementById('req-len');
      const confirmMatch = document.getElementById('confirm_password-match');

      const touched = {
        nama_lengkap: false,
        email: false,
        password: false,
        confirm_password: false,
        terms: false
      };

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
          input.classList.remove('border-gray-200', 'hover:border-gray-300', 'bg-white', 'focus:border-[#272727]', 'focus:ring-[#FFC914]/35', 'border-emerald-500');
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

      function validateNama() {
        const val = nama.value.trim();
        if (!val) {
          setFieldError(nama, 'nama_lengkap-error', 'Nama lengkap wajib diisi.');
          return false;
        }
        if (val.length < 3) {
          setFieldError(nama, 'nama_lengkap-error', 'Nama lengkap minimal 3 karakter.');
          return false;
        }
        if (val.length > 100) {
          setFieldError(nama, 'nama_lengkap-error', 'Nama lengkap maksimal 100 karakter.');
          return false;
        }
        const nameRegex = /^[a-zA-Z\s'’.\-]+$/;
        if (!nameRegex.test(val)) {
          setFieldError(nama, 'nama_lengkap-error', 'Nama lengkap hanya boleh berisi huruf dan spasi.');
          return false;
        }
        clearFieldError(nama, 'nama_lengkap-error');
        return true;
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
        if (val.length > 100) {
          setFieldError(email, 'email-error', 'Alamat email terlalu panjang (maks. 100 karakter).');
          return false;
        }
        clearFieldError(email, 'email-error');
        return true;
      }

      function updatePasswordRequirement() {
        const val = password.value;
        const hasLen = val.length >= 8;

        if (hasLen) {
          reqLen.className = 'flex items-center gap-1.5 text-xs text-emerald-600 font-medium mt-2 transition-colors';
          reqLen.querySelector('.req-icon').className = 'ph ph-check-circle text-xs req-icon text-emerald-600';
          reqLen.querySelector('span').textContent = 'karakter terpenuhi';
        } else {
          reqLen.className = 'flex items-center gap-1.5 text-xs text-gray-500 mt-2 transition-colors';
          reqLen.querySelector('.req-icon').className = 'ph ph-circle text-xs req-icon text-gray-400';
          reqLen.querySelector('span').textContent = 'Minimal 8 karakter';
        }
      }

      function validatePasswordField() {
        const val = password.value;
        if (!val) {
          setFieldError(password, 'password-error', 'Kata sandi wajib diisi.');
          return false;
        }
        if (val.length < 8) {
          setFieldError(password, 'password-error', 'Kata sandi minimal harus 8 karakter.');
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

        // Cocok
        clearFieldError(confirmPassword, 'confirm_password-error');
        if (pwdVal.length >= 8) {
          confirmMatch.classList.remove('hidden');
          confirmMatch.classList.add('flex');
        }
        return true;
      }

      function validateTerms() {
        if (!terms.checked) {
          setFieldError(null, 'terms-error', 'Anda harus menyetujui Syarat & Ketentuan untuk melanjutkan.');
          return false;
        }
        clearFieldError(null, 'terms-error');
        return true;
      }

      // Event Listeners: Blur
      nama.addEventListener('blur', () => {
        touched.nama_lengkap = true;
        validateNama();
      });

      email.addEventListener('blur', () => {
        touched.email = true;
        validateEmailField();
      });

      password.addEventListener('blur', () => {
        touched.password = true;
        validatePasswordField();
      });

      confirmPassword.addEventListener('blur', () => {
        touched.confirm_password = true;
        validateConfirmPasswordField();
      });

      // Event Listeners: Input
      nama.addEventListener('input', () => {
        if (touched.nama_lengkap || nama.getAttribute('aria-invalid') === 'true') {
          validateNama();
        }
      });

      email.addEventListener('input', () => {
        if (touched.email || email.getAttribute('aria-invalid') === 'true') {
          validateEmailField();
        }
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

      terms.addEventListener('change', () => {
        if (touched.terms || !terms.checked) {
          validateTerms();
        }
      });

      // Initial check in case values are pre-filled (e.g. from browser autofill or PHP post)
      if (password.value) {
        updatePasswordRequirement();
      }

      // Form Submit
      form.addEventListener('submit', (e) => {
        touched.nama_lengkap = true;
        touched.email = true;
        touched.password = true;
        touched.confirm_password = true;
        touched.terms = true;

        const isNamaValid = validateNama();
        const isEmailValid = validateEmailField();
        const isPasswordValid = validatePasswordField();
        const isConfirmValid = validateConfirmPasswordField();
        const isTermsValid = validateTerms();

        if (!isNamaValid || !isEmailValid || !isPasswordValid || !isConfirmValid || !isTermsValid) {
          e.preventDefault();
          // Fokus ke elemen error pertama
          if (!isNamaValid) {
            nama.focus();
          } else if (!isEmailValid) {
            email.focus();
          } else if (!isPasswordValid) {
            password.focus();
          } else if (!isConfirmValid) {
            confirmPassword.focus();
          } else if (!isTermsValid) {
            terms.focus();
          }
          return;
        }

        submitBtn.disabled = true;
        if (btnText) btnText.textContent = 'Mendaftarkan Akun...';
        if (btnIcon) btnIcon.classList.add('hidden');
        if (btnLoading) btnLoading.classList.remove('hidden');
      });
    })();
  </script>
</body>

</html>