<?php

/**
 * Komponen Modal Beri Penilaian (Ulasan Produk) — Front-End Only
 * Dipanggil oleh pesanan.php dan detail_pesanan.php via window.openReviewModal(payload).
 */
?>
<style>
    #modal-beri-penilaian::backdrop {
        background: rgba(24, 24, 27, 0.52);
        backdrop-filter: blur(2px);
    }

    #modal-beri-penilaian textarea:focus-visible,
    #modal-beri-penilaian select:focus-visible,
    #modal-beri-penilaian button:focus-visible {
        outline: 2px solid #FFC914;
        outline-offset: 2px;
    }

    @media (prefers-reduced-motion: reduce) {
        #modal-beri-penilaian * {
            transition-duration: 0.01ms !important;
        }
    }
</style>

<dialog id="modal-beri-penilaian"
    aria-labelledby="review-modal-title"
    class="p-0 bg-transparent max-w-[520px] w-[calc(100%-2rem)] m-auto overflow-visible">
    <div class="bg-white rounded-[2px] shadow-[0_16px_40px_rgba(0,0,0,0.18)] p-5 sm:p-7 text-left max-h-[90vh] overflow-y-auto">
        <!-- Header Modal -->
        <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
                <h2 id="review-modal-title" class="text-lg sm:text-[21px] font-extrabold text-[#272727] tracking-tight leading-snug">
                    Beri Penilaian
                </h2>
                <p id="review-modal-subtitle" class="text-xs sm:text-[13px] text-[#6B7280] mt-1 leading-relaxed">
                    Bagikan pengalaman Anda setelah membeli produk ini.
                </p>
            </div>
            <button type="button" id="btn-review-close-x"
                aria-label="Tutup modal penilaian"
                class="w-11 h-11 -mr-2.5 -mt-2 flex items-center justify-center text-[#52525B] hover:text-[#272727] hover:bg-gray-100 transition shrink-0 cursor-pointer">
                <i class="ph ph-x text-xl" aria-hidden="true"></i>
            </button>
        </div>

        <form id="review-modal-form" novalidate class="mt-4">
            <input type="hidden" id="review-order-id" value="" />
            <input type="hidden" id="review-product-id" value="" />

            <!-- Ringkasan Produk -->
            <div class="border border-gray-200 rounded-[2px] p-3.5 sm:p-4 bg-white">
                <div id="review-product-switcher-wrap" class="hidden mb-3 pb-3 border-b border-gray-100">
                    <label id="review-product-select-label" for="review-product-select" class="block text-[11px] font-semibold text-[#52525B] mb-1">
                        Pilih Produk yang Dinilai
                    </label>
                    <select id="review-product-select"
                        class="w-full h-9 px-2.5 bg-white border border-gray-300 rounded-[2px] text-xs font-medium text-[#272727] cursor-pointer">
                    </select>
                </div>

                <p id="review-remaining-note" class="hidden mb-3 pb-2.5 border-b border-gray-100 text-[11px] font-medium text-[#52525B] flex items-center gap-1.5">
                    <i class="ph-bold ph-info text-xs text-[#B45309] shrink-0" aria-hidden="true"></i>
                    <span id="review-remaining-note-text"></span>
                </p>

                <div class="flex items-center gap-3.5">
                    <div id="review-product-thumb"
                        class="w-20 h-16 shrink-0 bg-[#F7F7F8] border border-gray-200/80 rounded-[6px] flex items-center justify-center p-1 overflow-hidden">
                        <i class="ph ph-package text-2xl text-[#52525B]" aria-hidden="true"></i>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p id="review-product-name" class="text-sm font-bold text-[#272727] leading-snug line-clamp-2">
                            -
                        </p>
                        <p class="mt-1 inline-flex items-center gap-1.5 text-xs text-[#6B7280] max-w-full">
                            <i class="ph ph-storefront text-sm shrink-0" aria-hidden="true"></i>
                            <span id="review-store-name" class="truncate">-</span>
                        </p>
                        <div id="review-tx-meta" class="mt-1.5 flex flex-wrap items-center gap-1.5 hidden">
                            <span id="review-tx-badge" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-[2px] text-[11px] font-bold"></span>
                            <span id="review-item-qty" class="hidden text-[11px] font-semibold text-[#52525B] bg-gray-100 px-1.5 py-0.5 rounded-[2px] tabular-nums"></span>
                        </div>
                        <p id="review-product-price" class="mt-1 text-sm font-bold text-[#272727] tabular-nums">
                            Rp0
                        </p>
                    </div>
                </div>
            </div>

            <!-- Rating Bintang -->
            <div class="mt-5 text-center">
                <p id="review-rating-prompt" class="text-sm font-bold text-[#272727]">
                    Bagaimana pengalaman belanja Anda?
                </p>

                <div id="review-star-group"
                    role="radiogroup"
                    aria-labelledby="review-rating-prompt"
                    class="mt-2.5 flex items-center justify-center gap-1.5 sm:gap-2">
                    <?php
                    $starLabels = [
                        1 => '1 bintang: Sangat Buruk',
                        2 => '2 bintang: Kurang Baik',
                        3 => '3 bintang: Cukup',
                        4 => '4 bintang: Baik',
                        5 => '5 bintang: Sangat Baik',
                    ];
                    foreach ($starLabels as $val => $ariaLabel):
                    ?>
                        <button type="button"
                            role="radio"
                            aria-checked="false"
                            aria-label="<?= htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8') ?>"
                            data-star-value="<?= (int)$val ?>"
                            class="review-star-btn w-11 h-11 inline-flex items-center justify-center transition-transform duration-150 hover:scale-105 active:scale-95 cursor-pointer text-[#52525B]">
                            <i class="ph ph-star text-[30px] leading-none" aria-hidden="true"></i>
                        </button>
                    <?php endforeach; ?>
                </div>

                <p id="review-rating-label" class="mt-1 text-xs font-medium text-[#6B7280] min-h-[18px]">
                    Pilih rating bintang
                </p>
                <p id="review-rating-error" role="alert" class="hidden mt-1 text-xs font-semibold text-red-700">
                    Pilih minimal 1 bintang sebelum mengirim penilaian.
                </p>
            </div>

            <!-- Input Ulasan -->
            <div class="mt-5">
                <label for="review-comment" class="block text-xs sm:text-[13px] font-bold text-[#272727]">
                    Ulasan <span class="font-normal text-[#6B7280]">(Opsional)</span>
                </label>
                <textarea id="review-comment" name="komentar" rows="3" maxlength="1000"
                    placeholder="Bagikan penilaian produk ini untuk membantu Pembeli lain."
                    class="mt-2 w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-[2px] text-xs sm:text-[13px] text-[#272727] placeholder-[#6B7280] focus:border-brand-yellow focus:ring-2 focus:ring-brand-yellow/30 transition resize-y min-h-[88px]"></textarea>
            </div>

            <!-- Unggah Foto Produk -->
            <div class="mt-4">
                <p class="text-xs sm:text-[13px] font-bold text-[#272727]">
                    Foto Produk <span class="font-normal text-[#6B7280]">(Opsional)</span>
                </p>
                <p class="mt-0.5 text-xs text-[#6B7280]">
                    Tambahkan hingga 3 foto produk.
                </p>

                <input type="file"
                    id="review-photo-input"
                    accept="image/jpeg,image/png,image/webp"
                    multiple
                    class="sr-only" />

                <div id="review-photo-grid" class="mt-3 flex flex-wrap items-center gap-3">
                    <button type="button" id="review-add-photo-btn"
                        aria-label="Tambah foto produk ulasan"
                        class="w-20 h-20 rounded-[8px] border border-dashed border-gray-400 hover:border-[#272727] hover:bg-gray-50 active:scale-[0.98] flex flex-col items-center justify-center gap-1 text-[#52525B] hover:text-[#272727] transition cursor-pointer shrink-0">
                        <i class="ph ph-camera text-xl" aria-hidden="true"></i>
                        <span class="text-[11px] font-medium leading-tight">Tambah Foto</span>
                    </button>
                </div>

                <p id="review-photo-error" role="alert" class="hidden mt-2 text-xs font-medium text-red-700"></p>
            </div>

            <!-- Error Pengiriman Server -->
            <p id="review-submit-error" role="alert" class="hidden mt-4 px-3 py-2 bg-red-50 border border-red-200 rounded-[2px] text-xs font-medium text-red-700"></p>

            <!-- Footer Aksi -->
            <div class="mt-5 pt-4 border-t border-gray-200 grid grid-cols-2 gap-3">
                <button type="button" id="btn-review-cancel"
                    class="min-h-[44px] px-4 py-2.5 bg-white hover:bg-gray-50 active:scale-[0.99] border border-[#272727] text-[#272727] text-xs sm:text-[13px] font-bold rounded-[2px] transition cursor-pointer">
                    Batal
                </button>
                <button type="submit" id="btn-review-submit"
                    class="min-h-[44px] px-4 py-2.5 bg-brand-yellow hover:brightness-95 active:scale-[0.99] text-[#272727] text-xs sm:text-[13px] font-bold rounded-[2px] transition cursor-pointer">
                    Kirim Penilaian
                </button>
            </div>
        </form>
    </div>
</dialog>

<script>
    (function() {
        const modal = document.getElementById('modal-beri-penilaian');
        if (!modal) return;

        const form = document.getElementById('review-modal-form');
        const closeXBtn = document.getElementById('btn-review-close-x');
        const cancelBtn = document.getElementById('btn-review-cancel');
        const orderIdInput = document.getElementById('review-order-id');
        const productIdInput = document.getElementById('review-product-id');
        const subtitleEl = document.getElementById('review-modal-subtitle');
        const ratingPromptEl = document.getElementById('review-rating-prompt');
        const switcherWrap = document.getElementById('review-product-switcher-wrap');
        const productSelectLabel = document.getElementById('review-product-select-label');
        const productSelect = document.getElementById('review-product-select');
        const remainingNoteEl = document.getElementById('review-remaining-note');
        const remainingNoteTextEl = document.getElementById('review-remaining-note-text');
        const thumbEl = document.getElementById('review-product-thumb');
        const nameEl = document.getElementById('review-product-name');
        const storeEl = document.getElementById('review-store-name');
        const txMetaEl = document.getElementById('review-tx-meta');
        const txBadgeEl = document.getElementById('review-tx-badge');
        const itemQtyEl = document.getElementById('review-item-qty');
        const priceEl = document.getElementById('review-product-price');
        const starButtons = Array.from(document.querySelectorAll('#review-star-group .review-star-btn'));
        const ratingLabelEl = document.getElementById('review-rating-label');
        const ratingErrorEl = document.getElementById('review-rating-error');
        const commentInput = document.getElementById('review-comment');
        const photoInput = document.getElementById('review-photo-input');
        const photoGrid = document.getElementById('review-photo-grid');
        const addPhotoBtn = document.getElementById('review-add-photo-btn');
        const photoErrorEl = document.getElementById('review-photo-error');
        const submitErrorEl = document.getElementById('review-submit-error');
        const cancelBtnEl = document.getElementById('btn-review-cancel');
        const submitBtnEl = document.getElementById('btn-review-submit');

        const RATING_TEXT = {
            0: 'Pilih rating bintang',
            1: 'Sangat Buruk',
            2: 'Kurang Baik',
            3: 'Cukup',
            4: 'Baik',
            5: 'Sangat Baik'
        };
        const MAX_PHOTOS = 3;
        const MAX_FILE_BYTES = 5 * 1024 * 1024;
        const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

        let currentPayload = null;
        let selectableItems = [];
        let currentRating = 0;
        let hoveredRating = 0;
        let uploadedPhotos = [];
        let isSubmitting = false;

        function formatRupiahClient(val) {
            const num = Math.max(0, parseInt(val, 10) || 0);
            return 'Rp' + num.toLocaleString('id-ID');
        }

        function renderProductSummary(item, storeName) {
            if (!item) return;
            const tipeTransaksi = currentPayload && currentPayload.tipeTransaksi
                ? String(currentPayload.tipeTransaksi)
                : 'beli_langsung';
            const isBarter = tipeTransaksi === 'hasil_barter';
            const isNego = tipeTransaksi === 'hasil_nego';
            const qty = Math.max(1, parseInt(item.qty, 10) || 1);
            const hargaUnit = Math.max(0, parseInt(item.harga, 10) || 0);
            const hargaKatalog = Math.max(0, parseInt(item.harga_katalog, 10) || 0);

            if (productIdInput) productIdInput.value = String(item.id_produk || '');
            if (nameEl) nameEl.textContent = item.nama || 'Produk Loot-E';
            if (storeEl) storeEl.textContent = storeName || 'Penjual Loot-E';

            if (txMetaEl && txBadgeEl && itemQtyEl) {
                let showMeta = false;
                if (isBarter) {
                    txBadgeEl.className = 'inline-flex items-center gap-1 px-2 py-0.5 rounded-[2px] text-[11px] font-bold bg-[#FFFBEB] text-[#92400E] border border-amber-200/80';
                    txBadgeEl.innerHTML = '<i class="ph-bold ph-arrows-left-right text-xs" aria-hidden="true"></i><span>Transaksi Barter</span>';
                    txBadgeEl.classList.remove('hidden');
                    showMeta = true;
                } else if (isNego) {
                    txBadgeEl.className = 'inline-flex items-center gap-1 px-2 py-0.5 rounded-[2px] text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200/80';
                    txBadgeEl.innerHTML = '<i class="ph-bold ph-handshake text-xs" aria-hidden="true"></i><span>Hasil Nego</span>';
                    txBadgeEl.classList.remove('hidden');
                    showMeta = true;
                } else {
                    txBadgeEl.classList.add('hidden');
                }

                if (qty > 1) {
                    itemQtyEl.textContent = qty + ' unit';
                    itemQtyEl.classList.remove('hidden');
                    showMeta = true;
                } else {
                    itemQtyEl.classList.add('hidden');
                }

                txMetaEl.classList.toggle('hidden', !showMeta);
            }

            if (priceEl) {
                if (isBarter) {
                    priceEl.className = 'mt-1 text-xs font-semibold text-[#52525B] tabular-nums leading-relaxed';
                    if (hargaKatalog > 0 && hargaUnit > 0) {
                        priceEl.textContent = 'Nilai produk ' + formatRupiahClient(hargaKatalog) + ' · Tambah dana ' + formatRupiahClient(hargaUnit);
                    } else if (hargaKatalog > 0) {
                        priceEl.textContent = 'Nilai produk ' + formatRupiahClient(hargaKatalog) + ' · Tukar barang';
                    } else if (hargaUnit > 0) {
                        priceEl.textContent = 'Tambah dana barter ' + formatRupiahClient(hargaUnit);
                    } else {
                        priceEl.textContent = 'Tukar barang tanpa tambahan dana';
                    }
                } else {
                    priceEl.className = 'mt-1 text-sm font-bold text-[#272727] tabular-nums';
                    priceEl.textContent = formatRupiahClient(hargaUnit);
                }
            }

            if (thumbEl) {
                thumbEl.innerHTML = '';
                if (item.foto) {
                    const img = document.createElement('img');
                    img.src = item.foto;
                    img.alt = item.nama || 'Foto produk';
                    img.width = 80;
                    img.height = 64;
                    img.className = 'w-full h-full object-contain';
                    thumbEl.appendChild(img);
                } else {
                    const icon = document.createElement('i');
                    icon.className = 'ph ph-package text-2xl text-[#52525B]';
                    icon.setAttribute('aria-hidden', 'true');
                    thumbEl.appendChild(icon);
                }
            }
        }

        function renderStars(displayValue) {
            starButtons.forEach(function(btn) {
                const val = parseInt(btn.getAttribute('data-star-value') || '0', 10);
                const isFilled = val <= displayValue;
                const isSelected = val === currentRating;
                const icon = btn.querySelector('i');

                btn.setAttribute('aria-checked', isSelected ? 'true' : 'false');
                btn.classList.toggle('text-[#FFC914]', isFilled);
                btn.classList.toggle('text-[#52525B]', !isFilled);

                if (icon) {
                    icon.className = (isFilled ? 'ph-fill ph-star' : 'ph ph-star') + ' text-[30px] leading-none';
                }
            });

            if (ratingLabelEl) {
                ratingLabelEl.textContent = RATING_TEXT[displayValue] || RATING_TEXT[0];
                ratingLabelEl.classList.toggle('text-[#272727]', displayValue > 0);
                ratingLabelEl.classList.toggle('font-semibold', displayValue > 0);
                ratingLabelEl.classList.toggle('text-[#6B7280]', displayValue === 0);
                ratingLabelEl.classList.toggle('font-medium', displayValue === 0);
            }
        }

        function setRating(val) {
            currentRating = Math.max(0, Math.min(5, parseInt(val, 10) || 0));
            if (ratingErrorEl && currentRating > 0) {
                ratingErrorEl.classList.add('hidden');
            }
            renderStars(hoveredRating > 0 ? hoveredRating : currentRating);
        }

        function clearPhotoError() {
            if (photoErrorEl) {
                photoErrorEl.textContent = '';
                photoErrorEl.classList.add('hidden');
            }
        }

        function showPhotoError(msg) {
            if (photoErrorEl) {
                photoErrorEl.textContent = msg;
                photoErrorEl.classList.remove('hidden');
            }
        }

        function revokeAllPhotos() {
            uploadedPhotos.forEach(function(entry) {
                if (entry.url) {
                    try {
                        URL.revokeObjectURL(entry.url);
                    } catch (err) {
                        // Abaikan jika URL sudah dicabut
                    }
                }
            });
            uploadedPhotos = [];
        }

        function renderPhotos() {
            if (!photoGrid || !addPhotoBtn) return;

            Array.from(photoGrid.querySelectorAll('[data-review-photo-tile]')).forEach(function(el) {
                el.remove();
            });

            uploadedPhotos.forEach(function(entry, idx) {
                const tile = document.createElement('div');
                tile.setAttribute('data-review-photo-tile', String(idx));
                tile.className = 'relative w-20 h-20 rounded-[8px] border border-gray-200 bg-[#F7F7F8] shrink-0';

                const img = document.createElement('img');
                img.src = entry.url;
                img.alt = 'Preview foto produk ' + (idx + 1);
                img.width = 80;
                img.height = 80;
                img.className = 'w-full h-full object-cover rounded-[7px]';

                const removeBtn = document.createElement('button');
                removeBtn.type = 'button';
                removeBtn.setAttribute('aria-label', 'Hapus foto ' + (idx + 1));
                removeBtn.className = 'absolute -top-2 -right-2 w-7 h-7 rounded-full bg-white border border-gray-300 shadow-sm flex items-center justify-center text-[#272727] hover:bg-gray-100 transition cursor-pointer';
                removeBtn.innerHTML = '<i class="ph-bold ph-x text-xs" aria-hidden="true"></i>';
                removeBtn.addEventListener('click', function() {
                    const removed = uploadedPhotos.splice(idx, 1)[0];
                    if (removed && removed.url) {
                        try {
                            URL.revokeObjectURL(removed.url);
                        } catch (err) {
                            // Abaikan
                        }
                    }
                    clearPhotoError();
                    renderPhotos();
                });

                tile.appendChild(img);
                tile.appendChild(removeBtn);
                photoGrid.insertBefore(tile, addPhotoBtn);
            });

            addPhotoBtn.classList.toggle('hidden', uploadedPhotos.length >= MAX_PHOTOS);
        }

        function resetFormState() {
            currentRating = 0;
            hoveredRating = 0;
            isSubmitting = false;
            renderStars(0);
            if (ratingErrorEl) ratingErrorEl.classList.add('hidden');
            if (submitErrorEl) {
                submitErrorEl.textContent = '';
                submitErrorEl.classList.add('hidden');
            }
            if (submitBtnEl) {
                submitBtnEl.disabled = false;
                submitBtnEl.textContent = 'Kirim Penilaian';
            }
            if (cancelBtnEl) cancelBtnEl.disabled = false;
            if (commentInput) commentInput.value = '';
            if (photoInput) photoInput.value = '';
            clearPhotoError();
            revokeAllPhotos();
            renderPhotos();
        }

        function closeModal() {
            if (modal.open) {
                modal.close();
            }
            resetFormState();
        }

        starButtons.forEach(function(btn, index) {
            const starVal = parseInt(btn.getAttribute('data-star-value') || '0', 10);

            btn.addEventListener('mouseenter', function() {
                hoveredRating = starVal;
                renderStars(hoveredRating);
            });

            btn.addEventListener('mouseleave', function() {
                hoveredRating = 0;
                renderStars(currentRating);
            });

            btn.addEventListener('click', function() {
                setRating(starVal);
            });

            btn.addEventListener('keydown', function(e) {
                if (e.key === 'ArrowRight' || e.key === 'ArrowUp') {
                    e.preventDefault();
                    const nextIdx = Math.min(starButtons.length - 1, index + 1);
                    setRating(nextIdx + 1);
                    starButtons[nextIdx].focus();
                } else if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    const prevIdx = Math.max(0, index - 1);
                    setRating(prevIdx + 1);
                    starButtons[prevIdx].focus();
                }
            });
        });

        if (productSelect) {
            productSelect.addEventListener('change', function() {
                if (!currentPayload || !Array.isArray(selectableItems) || !selectableItems.length) return;
                const idx = parseInt(productSelect.value, 10) || 0;
                const selectedItem = selectableItems[idx] || selectableItems[0];
                renderProductSummary(selectedItem, currentPayload.toko);
            });
        }

        if (addPhotoBtn && photoInput) {
            addPhotoBtn.addEventListener('click', function() {
                photoInput.click();
            });

            photoInput.addEventListener('change', function() {
                const files = Array.from(photoInput.files || []);
                photoInput.value = '';
                if (!files.length) return;

                clearPhotoError();
                let skippedMsg = '';

                for (let i = 0; i < files.length; i++) {
                    if (uploadedPhotos.length >= MAX_PHOTOS) {
                        skippedMsg = 'Maksimal 3 foto produk yang dapat dilampirkan.';
                        break;
                    }
                    const file = files[i];
                    if (ALLOWED_TYPES.indexOf(file.type) === -1) {
                        skippedMsg = 'Format foto harus JPG, PNG, atau WEBP.';
                        continue;
                    }
                    if (file.size > MAX_FILE_BYTES) {
                        skippedMsg = 'Ukuran tiap foto maksimal 5 MB.';
                        continue;
                    }
                    uploadedPhotos.push({
                        file: file,
                        url: URL.createObjectURL(file)
                    });
                }

                if (skippedMsg) {
                    showPhotoError(skippedMsg);
                }
                renderPhotos();
            });
        }

        if (closeXBtn) closeXBtn.addEventListener('click', closeModal);
        if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                closeModal();
            }
        });

        modal.addEventListener('cancel', function() {
            resetFormState();
        });

        if (form) {
            form.addEventListener('submit', function(e) {
                e.preventDefault();
                if (isSubmitting) return;

                if (currentRating < 1) {
                    if (ratingErrorEl) ratingErrorEl.classList.remove('hidden');
                    if (starButtons[0]) starButtons[0].focus();
                    return;
                }

                if (submitErrorEl) {
                    submitErrorEl.textContent = '';
                    submitErrorEl.classList.add('hidden');
                }

                const result = {
                    orderId: orderIdInput ? orderIdInput.value : '',
                    orderCode: currentPayload ? (currentPayload.orderCode || '') : '',
                    productId: productIdInput ? productIdInput.value : '',
                    productName: nameEl ? nameEl.textContent : '',
                    rating: currentRating,
                    ratingLabel: RATING_TEXT[currentRating] || '',
                    comment: commentInput ? commentInput.value.trim() : '',
                    photoCount: uploadedPhotos.length
                };

                const onSuccess = currentPayload && typeof currentPayload.onSuccess === 'function' ?
                    currentPayload.onSuccess :
                    null;

                const submitUrl = currentPayload && currentPayload.submitUrl ? currentPayload.submitUrl : '';
                const csrfToken = currentPayload && currentPayload.csrfToken ? currentPayload.csrfToken : '';

                if (!submitUrl || !csrfToken) {
                    closeModal();
                    if (onSuccess) onSuccess(result);
                    return;
                }

                isSubmitting = true;
                if (submitBtnEl) {
                    submitBtnEl.disabled = true;
                    submitBtnEl.textContent = 'Mengirim...';
                }
                if (cancelBtnEl) cancelBtnEl.disabled = true;

                const fd = new FormData();
                fd.append('csrf_token', csrfToken);
                fd.append('action', 'kirim_ulasan');
                fd.append('id_pesanan', result.orderId);
                fd.append('id_produk', result.productId);
                fd.append('rating', String(result.rating));
                fd.append('komentar', result.comment);
                uploadedPhotos.forEach(function(entry) {
                    if (entry && entry.file) {
                        fd.append('foto[]', entry.file);
                    }
                });

                fetch(submitUrl, {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: fd
                    })
                    .then(function(res) {
                        return res.json().catch(function() {
                            return {
                                success: false,
                                message: 'Respon server tidak valid.'
                            };
                        });
                    })
                    .then(function(data) {
                        if (data && data.success) {
                            result.serverReview = data.review || null;
                            result.serverMessage = data.message || '';
                            closeModal();
                            if (onSuccess) onSuccess(result);
                        } else {
                            isSubmitting = false;
                            if (submitBtnEl) {
                                submitBtnEl.disabled = false;
                                submitBtnEl.textContent = 'Kirim Penilaian';
                            }
                            if (cancelBtnEl) cancelBtnEl.disabled = false;
                            if (submitErrorEl) {
                                submitErrorEl.textContent = (data && data.message) ? data.message : 'Gagal mengirim penilaian. Silakan coba lagi.';
                                submitErrorEl.classList.remove('hidden');
                            }
                        }
                    })
                    .catch(function() {
                        isSubmitting = false;
                        if (submitBtnEl) {
                            submitBtnEl.disabled = false;
                            submitBtnEl.textContent = 'Kirim Penilaian';
                        }
                        if (cancelBtnEl) cancelBtnEl.disabled = false;
                        if (submitErrorEl) {
                            submitErrorEl.textContent = 'Koneksi terputus saat mengirim penilaian. Coba lagi.';
                            submitErrorEl.classList.remove('hidden');
                        }
                    });
            });
        }

        window.openReviewModal = function(payload) {
            if (!payload || !Array.isArray(payload.items) || !payload.items.length) return;

            const reviewedSet = new Set(
                Array.isArray(payload.reviewedProductIds)
                    ? payload.reviewedProductIds.map(function(id) { return Number(id); }).filter(function(id) { return id > 0; })
                    : []
            );

            const seenProductIds = new Set();
            const unreviewedItems = [];
            let totalUniqueItems = 0;
            payload.items.forEach(function(it) {
                const pid = Number(it && it.id_produk ? it.id_produk : 0);
                if (pid <= 0 || seenProductIds.has(pid)) return;
                seenProductIds.add(pid);
                totalUniqueItems++;
                if (reviewedSet.has(pid)) return;
                unreviewedItems.push(it);
            });

            if (!unreviewedItems.length) return;

            resetFormState();
            currentPayload = payload;
            selectableItems = unreviewedItems;

            const isBarter = String(payload.tipeTransaksi || '') === 'hasil_barter';
            if (subtitleEl) {
                subtitleEl.textContent = isBarter
                    ? 'Bagikan penilaian Anda untuk barang yang diterima dari transaksi barter ini.'
                    : 'Bagikan pengalaman Anda setelah membeli produk ini.';
            }
            if (ratingPromptEl) {
                ratingPromptEl.textContent = isBarter
                    ? 'Bagaimana kondisi & kesesuaian barang barter ini?'
                    : 'Bagaimana pengalaman belanja Anda?';
            }

            if (orderIdInput) orderIdInput.value = String(payload.orderId || '');

            if (switcherWrap && productSelect) {
                if (selectableItems.length > 1) {
                    if (productSelectLabel) {
                        productSelectLabel.textContent = 'Pilih Produk yang Dinilai (' + selectableItems.length + ' produk belum diulas)';
                    }
                    productSelect.innerHTML = '';
                    selectableItems.forEach(function(it, idx) {
                        const opt = document.createElement('option');
                        const itemQty = Math.max(1, parseInt(it.qty, 10) || 1);
                        opt.value = String(idx);
                        opt.textContent = (it.nama || ('Produk ' + (idx + 1))) + (itemQty > 1 ? ' (' + itemQty + ' unit)' : '');
                        productSelect.appendChild(opt);
                    });
                    switcherWrap.classList.remove('hidden');
                } else {
                    switcherWrap.classList.add('hidden');
                }
            }

            if (remainingNoteEl && remainingNoteTextEl) {
                if (totalUniqueItems > 1 && selectableItems.length === 1) {
                    const doneCount = totalUniqueItems - 1;
                    remainingNoteTextEl.textContent = 'Produk terakhir dari pesanan ini (' + doneCount + ' dari ' + totalUniqueItems + ' produk sudah diulas).';
                    remainingNoteEl.classList.remove('hidden');
                } else {
                    remainingNoteEl.classList.add('hidden');
                }
            }

            renderProductSummary(selectableItems[0], payload.toko);

            if (typeof modal.showModal === 'function' && !modal.open) {
                modal.showModal();
            }
        };
    })();
</script>