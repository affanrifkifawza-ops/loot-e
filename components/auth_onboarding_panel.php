<?php
// components/auth_onboarding_panel.php - Panel Kanan Onboarding Interaktif Full-Bleed untuk Login & Register Loot-E
$onboardingSlides = [
  [
    'id'    => 'upgrade',
    'image' => 'assets/onboarding/onboard1.png',
    'title' => 'Saatnya Upgrade Perangkatmu.',
    'alt'   => 'Saatnya Upgrade Perangkatmu. Temukan elektronik baru dan bekas sesuai kebutuhan dan anggaranmu.',
  ],
  [
    'id'    => 'nego-barter',
    'image' => 'assets/onboarding/onboard2.PNG',
    'title' => 'Tawar Harga, Tukar Barang.',
    'alt'   => 'Tawar Harga, Tukar Barang. Negosiasikan harga atau barter perangkatmu dengan barang yang kamu inginkan.',
  ],
  [
    'id'    => 'pc-checker',
    'image' => 'assets/onboarding/onboard3.PNG',
    'title' => 'Rakit PC dengan Lebih Yakin.',
    'alt'   => 'Rakit PC dengan Lebih Yakin. Cek kecocokan komponen dan potensi bottleneck sebelum membeli.',
  ],
];
?>
<!-- Panel Kanan: Onboarding Full Kotak Mengikuti Proporsi Tinggi Gambar -->
<aside aria-label="Pengenalan Fitur Loot-E" class="hidden lg:block lg:sticky lg:top-0 lg:h-[100dvh] lg:shrink-0 bg-[#FDCB02]"
  style="width: min(50vw, calc(100dvh * 1122 / 1402));">
  <div id="auth-onboarding" tabindex="0"
    class="w-full h-full overflow-hidden relative bg-[#FDCB02] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#272727] focus-visible:outline-offset-[-2px]">

    <!-- Slide Gambar Full-Bleed Mengisi Penuh Panel Kanan -->
    <?php foreach ($onboardingSlides as $idx => $slide): ?>
      <div class="onboarding-visual absolute inset-0 transition-opacity duration-300 <?= $idx === 0 ? 'opacity-100 z-10' : 'opacity-0 z-0 pointer-events-none' ?>"
        data-slide-visual="<?= $idx ?>"
        aria-hidden="<?= $idx === 0 ? 'false' : 'true' ?>">
        <img src="<?= htmlspecialchars($slide['image'], ENT_QUOTES, 'UTF-8') ?>"
          alt="<?= htmlspecialchars($slide['alt'], ENT_QUOTES, 'UTF-8') ?>"
          width="1122" height="1402"
          <?= $idx === 0 ? 'fetchpriority="high"' : 'decoding="async"' ?>
          class="w-full h-full object-cover object-center block select-none" />
      </div>
    <?php endforeach; ?>

    <!-- Pagination Dots Minimalis di Bagian Bawah -->
    <div class="absolute bottom-8 inset-x-0 z-20 flex items-center justify-center gap-1.5" role="tablist" aria-label="Pilih slide pengenalan fitur">
      <?php foreach ($onboardingSlides as $idx => $slide): ?>
        <button type="button"
          class="onboarding-dot group flex items-center justify-center min-h-[28px] px-1 rounded-full cursor-pointer focus-visible:outline focus-visible:outline-2 focus-visible:outline-[#272727]"
          data-slide-target="<?= $idx ?>"
          role="tab"
          aria-selected="<?= $idx === 0 ? 'true' : 'false' ?>"
          aria-label="Slide <?= $idx + 1 ?>: <?= htmlspecialchars($slide['title'], ENT_QUOTES, 'UTF-8') ?>">
          <span class="dot-bar block h-2 rounded-full transition-all duration-300 <?= $idx === 0 ? 'w-7 bg-[#272727]' : 'w-2 bg-[#272727]/30 group-hover:bg-[#272727]/60' ?>"></span>
        </button>
      <?php endforeach; ?>
    </div>
  </div>
</aside>

<script>
  (() => {
    const container = document.getElementById('auth-onboarding');
    if (!container) return;

    const visuals = container.querySelectorAll('[data-slide-visual]');
    const dots = container.querySelectorAll('[data-slide-target]');
    const slideCount = visuals.length;
    if (slideCount === 0) return;

    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let currentIndex = 0;
    let isHovered = false;
    let timerId = null;

    function renderSlide(index) {
      currentIndex = (index + slideCount) % slideCount;

      visuals.forEach((el, idx) => {
        const active = idx === currentIndex;
        el.setAttribute('aria-hidden', active ? 'false' : 'true');
        if (active) {
          el.classList.remove('opacity-0', 'z-0', 'pointer-events-none');
          el.classList.add('opacity-100', 'z-10');
        } else {
          el.classList.remove('opacity-100', 'z-10');
          el.classList.add('opacity-0', 'z-0', 'pointer-events-none');
        }
      });

      dots.forEach((btn, idx) => {
        const active = idx === currentIndex;
        btn.setAttribute('aria-selected', active ? 'true' : 'false');
        const bar = btn.querySelector('.dot-bar');
        if (bar) {
          if (active) {
            bar.classList.remove('w-2', 'bg-[#272727]/30', 'group-hover:bg-[#272727]/60');
            bar.classList.add('w-7', 'bg-[#272727]');
          } else {
            bar.classList.remove('w-7', 'bg-[#272727]');
            bar.classList.add('w-2', 'bg-[#272727]/30', 'group-hover:bg-[#272727]/60');
          }
        }
      });
    }

    function startTimer() {
      stopTimer();
      if (prefersReducedMotion || isHovered) return;
      timerId = window.setInterval(() => {
        renderSlide(currentIndex + 1);
      }, 6000);
    }

    function stopTimer() {
      if (timerId !== null) {
        window.clearInterval(timerId);
        timerId = null;
      }
    }

    dots.forEach((btn) => {
      btn.addEventListener('click', () => {
        const target = parseInt(btn.getAttribute('data-slide-target') || '0', 10);
        renderSlide(target);
        startTimer();
      });
    });

    container.addEventListener('mouseenter', () => {
      isHovered = true;
      stopTimer();
    });

    container.addEventListener('mouseleave', () => {
      isHovered = false;
      startTimer();
    });

    container.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowRight') {
        e.preventDefault();
        renderSlide(currentIndex + 1);
        startTimer();
      } else if (e.key === 'ArrowLeft') {
        e.preventDefault();
        renderSlide(currentIndex - 1);
        startTimer();
      }
    });

    startTimer();
  })();
</script>
