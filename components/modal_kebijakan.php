<?php
/**
 * components/modal_kebijakan.php - Modal Kebijakan Privasi & Syarat Ketentuan Loot-E (DRY)
 * Dipicu oleh elemen mana pun yang memiliki atribut `data-open-legal-modal="privacy|terms"`.
 */
if (defined('LOOTE_LEGAL_MODAL_RENDERED')) {
    return;
}
define('LOOTE_LEGAL_MODAL_RENDERED', true);
?>
<!-- Modal Kebijakan Privasi & Syarat Ketentuan Loot-E -->
<dialog id="loote-legal-modal" aria-labelledby="loote-legal-modal-title"
    class="m-auto w-[calc(100%-2rem)] max-w-2xl max-h-[85vh] p-0 rounded-xl bg-white text-[#272727] shadow-2xl border border-gray-200 overflow-hidden backdrop:bg-black/60 backdrop:backdrop-blur-[2px]">
    <div class="flex flex-col max-h-[85vh]">
        <!-- Header Modal -->
        <div class="px-5 sm:px-6 pt-5 pb-3.5 border-b border-gray-200 bg-white shrink-0">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p class="text-[11px] font-bold uppercase tracking-wider text-gray-500">Dokumen Kebijakan Loot-E</p>
                    <h2 id="loote-legal-modal-title" class="text-lg sm:text-xl font-extrabold text-[#272727] mt-0.5">
                        Kebijakan Privasi
                    </h2>
                </div>
                <button type="button" data-close-legal-modal aria-label="Tutup modal kebijakan"
                    class="w-9 h-9 rounded-lg flex items-center justify-center text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition cursor-pointer shrink-0">
                    <i class="ph-bold ph-x text-lg" aria-hidden="true"></i>
                </button>
            </div>
            <!-- Tab Switcher -->
            <div class="mt-3.5 flex gap-2" role="tablist" aria-label="Pilih dokumen kebijakan">
                <button type="button" role="tab" id="legal-tab-privacy" data-legal-tab="privacy" aria-selected="true"
                    class="px-3.5 py-1.5 rounded-md text-xs font-bold transition cursor-pointer bg-[#272727] text-white">
                    Kebijakan Privasi
                </button>
                <button type="button" role="tab" id="legal-tab-terms" data-legal-tab="terms" aria-selected="false"
                    class="px-3.5 py-1.5 rounded-md text-xs font-bold transition cursor-pointer bg-gray-100 text-gray-600 hover:bg-gray-200">
                    Syarat &amp; Ketentuan
                </button>
            </div>
        </div>

        <!-- Body Modal -->
        <div class="px-5 sm:px-6 py-4 overflow-y-auto text-xs sm:text-[13px] text-gray-600 leading-relaxed space-y-4">
            <!-- Konten Privacy -->
            <div id="legal-panel-privacy" data-legal-panel="privacy" class="space-y-4">
                <p class="text-gray-700">
                    Loot-E berkomitmen melindungi privasi dan keamanan data pribadi seluruh pembeli maupun penjual yang bertransaksi komponen PC dan periferal elektronik di platform kami.
                </p>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">1. Data yang Kami Kumpulkan</h3>
                    <p>Kami mengumpulkan data akun (nama, email, nomor telepon, alamat pengiriman), data verifikasi penjual (KTP dan rekening bank), riwayat transaksi (beli langsung, negosiasi, barter), serta pesan chat dan bukti pengembalian barang.</p>
                </div>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">2. Penggunaan Data</h3>
                    <p>Data digunakan untuk memproses pesanan, mengamankan pembayaran melalui sistem Rekening Bersama (Escrow), memfasilitasi komunikasi pembeli-penjual, mencegah penipuan, serta menyelesaikan sengketa atau pengajuan pengembalian.</p>
                </div>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">3. Keamanan &amp; Kerahasiaan</h3>
                    <p>Kata sandi disimpan menggunakan enkripsi satu arah dan data sensitif tidak diperjualbelikan kepada pihak ketiga. Alamat pengiriman hanya dibagikan kepada penjual terkait untuk keperluan logistik.</p>
                </div>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">4. Hak Pengguna</h3>
                    <p>Anda dapat memperbarui informasi profil, alamat, dan kata sandi kapan saja melalui halaman Akun, atau menghubungi Pusat Bantuan Loot-E jika memerlukan bantuan terkait data akun Anda.</p>
                </div>
            </div>

            <!-- Konten Terms -->
            <div id="legal-panel-terms" data-legal-panel="terms" class="hidden space-y-4">
                <p class="text-gray-700">
                    Dengan menggunakan layanan Loot-E, Anda menyetujui ketentuan transaksi jual-beli, negosiasi harga, dan barter komponen PC berikut ini.
                </p>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">1. Akun &amp; Verifikasi Penjual</h3>
                    <p>Setiap pengguna bertanggung jawab atas keamanan akunnya. Pengguna dilarang membeli, menawar, atau membarter produk miliknya sendiri. Penjual wajib melengkapi verifikasi identitas agar dapat mengaktifkan fitur transaksi penuh.</p>
                </div>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">2. Rekening Bersama (Escrow)</h3>
                    <p>Seluruh pembayaran ditahan sementara oleh sistem Rekber Loot-E dan baru diteruskan kepada penjual setelah pembeli mengonfirmasi penerimaan barang dalam kondisi sesuai deskripsi.</p>
                </div>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">3. Negosiasi &amp; Barter</h3>
                    <p>Penawaran nego dan pengajuan barter bersifat mengikat setelah disetujui oleh penjual. Untuk transaksi barter, kedua pihak wajib mengirimkan barang masing-masing sesuai kesepakatan dan selisih dana (jika ada).</p>
                </div>
                <div>
                    <h3 class="text-xs sm:text-sm font-bold text-[#272727] mb-1">4. Pengembalian Barang (Return)</h3>
                    <p>Pembeli dapat mengajukan pengembalian jika barang rusak, cacat fungsi, atau tidak sesuai deskripsi dengan melampirkan bukti foto atau video unboxing yang jelas sebelum menekan tombol Terima Pesanan.</p>
                </div>
            </div>
        </div>

        <!-- Footer Modal -->
        <div class="px-5 sm:px-6 py-3.5 border-t border-gray-200 bg-gray-50 flex items-center justify-between gap-3 shrink-0">
            <a href="help.php" class="text-xs font-semibold text-gray-600 hover:text-[#272727] underline underline-offset-2 transition">
                Butuh bantuan lebih lanjut?
            </a>
            <button type="button" data-close-legal-modal
                class="px-4 py-2 rounded-md bg-[#FFC914] hover:brightness-95 text-[#272727] text-xs font-bold transition cursor-pointer">
                Saya Mengerti
            </button>
        </div>
    </div>
</dialog>

<script>
    (function() {
        var legalModal = document.getElementById('loote-legal-modal');
        if (!legalModal) return;

        var legalTitle = document.getElementById('loote-legal-modal-title');
        var legalTabs = legalModal.querySelectorAll('[data-legal-tab]');
        var legalPanels = legalModal.querySelectorAll('[data-legal-panel]');

        function switchLegalTab(tabKey) {
            var key = tabKey === 'terms' ? 'terms' : 'privacy';
            if (legalTitle) {
                legalTitle.textContent = key === 'terms' ? 'Syarat & Ketentuan' : 'Kebijakan Privasi';
            }
            legalTabs.forEach(function(btn) {
                var active = btn.getAttribute('data-legal-tab') === key;
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
                btn.className = active
                    ? 'px-3.5 py-1.5 rounded-md text-xs font-bold transition cursor-pointer bg-[#272727] text-white'
                    : 'px-3.5 py-1.5 rounded-md text-xs font-bold transition cursor-pointer bg-gray-100 text-gray-600 hover:bg-gray-200';
            });
            legalPanels.forEach(function(panel) {
                panel.classList.toggle('hidden', panel.getAttribute('data-legal-panel') !== key);
            });
        }

        document.addEventListener('click', function(e) {
            var trigger = e.target.closest('[data-open-legal-modal]');
            if (!trigger) return;
            e.preventDefault();
            e.stopPropagation();
            switchLegalTab(trigger.getAttribute('data-open-legal-modal'));
            if (typeof legalModal.showModal === 'function') {
                if (!legalModal.open) legalModal.showModal();
            } else {
                legalModal.setAttribute('open', 'open');
            }
        });

        legalTabs.forEach(function(tabBtn) {
            tabBtn.addEventListener('click', function() {
                switchLegalTab(tabBtn.getAttribute('data-legal-tab'));
            });
        });

        legalModal.querySelectorAll('[data-close-legal-modal]').forEach(function(closeBtn) {
            closeBtn.addEventListener('click', function() {
                if (typeof legalModal.close === 'function') {
                    legalModal.close();
                } else {
                    legalModal.removeAttribute('open');
                }
            });
        });

        legalModal.addEventListener('click', function(e) {
            if (e.target === legalModal && typeof legalModal.close === 'function') {
                legalModal.close();
            }
        });
    })();
</script>
