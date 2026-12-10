<?php

/**
 * Komponen Modal Invoice Transaksi
 * Dipanggil oleh detail_pesanan.php via window.openInvoiceModal(detailPayload).
 */
?>
<style>
    #modal-invoice::backdrop {
        background: rgba(24, 24, 27, 0.52);
        backdrop-filter: blur(2px);
    }

    #modal-invoice button:focus-visible,
    #modal-invoice a:focus-visible {
        outline: 2px solid #FFC914;
        outline-offset: 2px;
    }

    @media print {
        @page {
            size: A4 portrait;
            margin: 12mm;
        }

        html,
        body {
            height: auto !important;
            min-height: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
            background: #ffffff !important;
            overflow: visible !important;
        }

        body > *:not(#modal-invoice) {
            display: none !important;
        }

        #modal-invoice {
            position: static !important;
            display: block !important;
            margin: 0 !important;
            padding: 0 !important;
            max-width: none !important;
            width: 100% !important;
            max-height: none !important;
            border: none !important;
            background: #ffffff !important;
            box-shadow: none !important;
            overflow: visible !important;
        }

        #modal-invoice > div,
        #modal-invoice > div > div {
            max-height: none !important;
            overflow: visible !important;
            box-shadow: none !important;
            background: #ffffff !important;
            padding: 0 !important;
        }

        #modal-invoice::backdrop {
            display: none !important;
        }

        #modal-invoice [data-invoice-no-print] {
            display: none !important;
        }

        #invoice-printable-area {
            border: 1px solid #E5E7EB !important;
            box-shadow: none !important;
            margin: 0 !important;
            padding: 24px !important;
            width: 100% !important;
            page-break-inside: avoid;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
    }
</style>

<dialog id="modal-invoice"
    aria-labelledby="invoice-modal-title"
    class="p-0 bg-transparent max-w-[780px] w-[calc(100%-1.5rem)] sm:w-[calc(100%-2rem)] m-auto overflow-visible">
    <div class="bg-white rounded-[4px] shadow-[0_20px_50px_rgba(0,0,0,0.22)] flex flex-col max-h-[92vh] text-left">
        <!-- Header Modal (Sticky) -->
        <div data-invoice-no-print class="flex items-center justify-between gap-4 px-5 sm:px-6 py-4 border-b border-gray-200 shrink-0">
            <div class="flex items-center gap-2.5 min-w-0">
                <svg class="w-5 h-5 text-[#272727] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                    <line x1="10" y1="9" x2="8" y2="9"></line>
                </svg>
                <h2 id="invoice-modal-title" class="text-[16px] sm:text-[17px] font-bold text-[#272727] tracking-tight truncate">
                    Invoice Transaksi
                </h2>
            </div>
            <button type="button" data-close-invoice-modal aria-label="Tutup modal invoice"
                class="w-8 h-8 inline-flex items-center justify-center rounded-[2px] text-gray-500 hover:text-[#272727] hover:bg-gray-100 transition-colors cursor-pointer">
                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                </svg>
            </button>
        </div>

        <!-- Body Modal (Scrollable) -->
        <div class="p-4 sm:p-6 overflow-y-auto bg-[#FAFAFA]/60">
            <div id="invoice-printable-area" class="bg-white border border-gray-200 rounded-[4px] p-5 sm:p-7">
                <!-- Header Brand & Invoice -->
                <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2.5">
                            <img src="assets/logo.png" alt="Loot-E" class="w-7 h-7 object-contain">
                            <span class="text-[22px] font-extrabold text-[#272727] tracking-tight leading-none">
                                Loot-<span class="text-[#FFC914]">E</span>
                            </span>
                        </div>
                        <p class="text-[11px] text-gray-500 mt-1.5">Find Better, Trade Smarter.</p>
                    </div>

                    <div class="sm:text-right">
                        <div class="text-[19px] font-extrabold text-[#272727] tracking-wide leading-tight">INVOICE</div>
                        <div id="inv-number" class="text-xs text-gray-500 mt-0.5 font-medium">INV/-</div>
                        <div class="mt-2">
                            <span id="inv-status-badge" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold border bg-emerald-50 border-emerald-300 text-emerald-700">
                                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                                <span id="inv-status-text">LUNAS</span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Garis Aksen Kuning -->
                <div class="h-[3px] w-full bg-[#FFC914] rounded-full my-5"></div>

                <!-- Diterbitkan Untuk & Penjual -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-0">
                    <div class="sm:pr-5 sm:border-r sm:border-gray-200">
                        <div class="text-[10px] font-bold uppercase tracking-wider text-gray-500">DITERBITKAN UNTUK</div>
                        <div id="inv-buyer-name" class="text-[14px] font-bold text-[#272727] mt-1">-</div>
                        <div class="text-xs text-gray-500 mt-0.5">Pembeli Loot-E</div>
                    </div>
                    <div class="sm:pl-5 pt-3 sm:pt-0 border-t sm:border-t-0 border-gray-200">
                        <div class="text-[10px] font-bold uppercase tracking-wider text-gray-500">PENJUAL</div>
                        <div id="inv-seller-name" class="text-[14px] font-bold text-[#272727] mt-1">-</div>
                        <div class="text-xs text-gray-500 mt-0.5">Mitra Marketplace Loot-E</div>
                    </div>
                </div>

                <hr class="border-gray-200 my-5">

                <!-- Metadata Pesanan -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 sm:gap-0">
                    <div class="sm:pr-4 sm:border-r sm:border-gray-200">
                        <div class="text-[11px] text-gray-500">Nomor Pesanan</div>
                        <div id="inv-order-code" class="text-[13px] font-bold text-[#272727] mt-0.5">-</div>
                    </div>
                    <div class="sm:px-4 sm:border-r sm:border-gray-200">
                        <div class="text-[11px] text-gray-500">Tanggal Pembayaran</div>
                        <div id="inv-payment-date" class="text-[13px] font-bold text-[#272727] mt-0.5">-</div>
                    </div>
                    <div class="sm:pl-4">
                        <div class="text-[11px] text-gray-500">Metode Pembayaran</div>
                        <div id="inv-payment-method" class="text-[13px] font-bold text-[#272727] mt-0.5">-</div>
                    </div>
                </div>

                <!-- Tabel Produk -->
                <div class="mt-5 overflow-x-auto">
                    <table class="w-full border-collapse min-w-[460px]">
                        <thead>
                            <tr class="bg-[#272727] text-white text-xs font-semibold">
                                <th class="py-2.5 px-3.5 text-left rounded-tl-[2px]">Nama Produk</th>
                                <th class="py-2.5 px-3 text-center w-16">Jumlah</th>
                                <th class="py-2.5 px-3.5 text-right w-32">Harga Satuan</th>
                                <th class="py-2.5 px-3.5 text-right w-32 rounded-tr-[2px]">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody id="inv-items-body" class="divide-y divide-gray-200 text-[13px] text-[#272727]">
                        </tbody>
                    </table>
                </div>

                <!-- Ringkasan Biaya -->
                <div class="mt-5 flex justify-end">
                    <div class="w-full sm:w-[340px]">
                        <div class="space-y-2 text-[13px]">
                            <div class="flex items-center justify-between gap-4">
                                <span class="text-gray-500">Subtotal Produk</span>
                                <span id="inv-subtotal" class="font-bold text-[#272727]">Rp0</span>
                            </div>
                            <div class="flex items-center justify-between gap-4">
                                <span id="inv-shipping-label" class="text-gray-500">Biaya Pengiriman</span>
                                <span id="inv-shipping-cost" class="font-bold text-[#272727]">Rp0</span>
                            </div>
                            <div id="inv-protection-row" class="flex items-center justify-between gap-4">
                                <span class="text-gray-500 inline-flex items-center gap-1">
                                    Asuransi &amp; Proteksi
                                    <span data-invoice-no-print title="Perlindungan transaksi dan pengiriman Loot-E Protection"
                                        class="inline-flex items-center justify-center w-3.5 h-3.5 rounded-full border border-gray-400 text-[9px] font-bold text-gray-500 cursor-help">i</span>
                                </span>
                                <span id="inv-protection-cost" class="font-bold text-[#272727]">Rp0</span>
                            </div>
                            <div id="inv-service-row" class="flex items-center justify-between gap-4">
                                <span class="text-gray-500">Biaya Layanan</span>
                                <span id="inv-service-cost" class="font-bold text-[#272727]">Rp0</span>
                            </div>
                        </div>

                        <div class="mt-3 bg-[#FFC914] px-4 py-3 rounded-[2px] flex items-center justify-between gap-4">
                            <span class="text-[13px] font-bold text-[#272727]">Total Pembayaran</span>
                            <span id="inv-total-payment" class="text-[17px] font-extrabold text-[#272727]">Rp0</span>
                        </div>
                    </div>
                </div>

                <hr class="border-gray-200 my-6">

                <!-- Footer Protection -->
                <div class="flex items-start gap-2.5">
                    <svg class="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                        <polyline points="9 12 11 14 15 10"></polyline>
                    </svg>
                    <div>
                        <div class="text-[13px] font-bold text-[#272727]">Loot-E Protection</div>
                        <p class="text-[11px] text-gray-500 mt-0.5">Dokumen ini merupakan bukti transaksi elektronik yang diterbitkan oleh Loot-E.</p>
                    </div>
                </div>

                <p class="text-center italic text-[11px] text-gray-600 mt-6">
                    Terima kasih telah bertransaksi melalui Loot-E.
                </p>
            </div>
        </div>

        <!-- Footer Modal (Sticky) -->
        <div data-invoice-no-print class="flex items-center justify-end gap-3 px-5 sm:px-6 py-3.5 border-t border-gray-200 bg-white shrink-0">
            <button type="button" id="btn-invoice-print"
                class="inline-flex items-center gap-2 px-4 py-2 text-[13px] font-bold text-[#272727] bg-white border border-gray-300 hover:bg-gray-50 rounded-[2px] transition-colors cursor-pointer">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="6 9 6 2 18 2 18 9"></polyline>
                    <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                    <rect x="6" y="14" width="12" height="8"></rect>
                </svg>
                Cetak
            </button>
            <a id="btn-invoice-download-pdf" href="#"
                class="inline-flex items-center gap-2 px-4 py-2 text-[13px] font-bold text-[#272727] bg-[#FFC914] hover:bg-[#e5b412] rounded-[2px] transition-colors">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                    <polyline points="7 10 12 15 17 10"></polyline>
                    <line x1="12" y1="15" x2="12" y2="3"></line>
                </svg>
                Unduh PDF
            </a>
        </div>
    </div>
</dialog>

<script>
    (function () {
        const modal = document.getElementById('modal-invoice');
        if (!modal) return;

        const elNumber = document.getElementById('inv-number');
        const elStatusBadge = document.getElementById('inv-status-badge');
        const elStatusText = document.getElementById('inv-status-text');
        const elBuyerName = document.getElementById('inv-buyer-name');
        const elSellerName = document.getElementById('inv-seller-name');
        const elOrderCode = document.getElementById('inv-order-code');
        const elPaymentDate = document.getElementById('inv-payment-date');
        const elPaymentMethod = document.getElementById('inv-payment-method');
        const elItemsBody = document.getElementById('inv-items-body');
        const elSubtotal = document.getElementById('inv-subtotal');
        const elShippingLabel = document.getElementById('inv-shipping-label');
        const elShippingCost = document.getElementById('inv-shipping-cost');
        const elProtectionRow = document.getElementById('inv-protection-row');
        const elProtectionCost = document.getElementById('inv-protection-cost');
        const elServiceRow = document.getElementById('inv-service-row');
        const elServiceCost = document.getElementById('inv-service-cost');
        const elTotalPayment = document.getElementById('inv-total-payment');
        const btnPrint = document.getElementById('btn-invoice-print');
        const btnDownloadPdf = document.getElementById('btn-invoice-download-pdf');

        function formatRp(num) {
            const n = Number(num) || 0;
            return 'Rp' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        }

        function escapeHtml(str) {
            return String(str ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function deriveInvoiceNumber(orderCode) {
            const clean = String(orderCode || '');
            const match = clean.match(/^LE-(\d{8})-(\d+)$/);
            if (match) {
                return 'INV/' + match[1] + '/' + match[2];
            }
            return 'INV/' + clean;
        }

        function applyStatusBadge(dbStatus) {
            elStatusBadge.className = 'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold border';
            if (dbStatus === 'menunggu_bayar') {
                elStatusBadge.classList.add('bg-amber-50', 'border-amber-300', 'text-amber-700');
                elStatusText.textContent = 'MENUNGGU PEMBAYARAN';
            } else if (dbStatus === 'dibatalkan') {
                elStatusBadge.classList.add('bg-red-50', 'border-red-300', 'text-red-700');
                elStatusText.textContent = 'DIBATALKAN';
            } else {
                elStatusBadge.classList.add('bg-emerald-50', 'border-emerald-300', 'text-emerald-700');
                elStatusText.textContent = 'LUNAS';
            }
        }

        window.openInvoiceModal = function (detail) {
            if (!detail) return;

            const orderCode = detail.order_code || '';
            const payment = detail.payment || {};
            const shipping = detail.shipping || {};
            const address = detail.address || {};
            const items = Array.isArray(detail.items) ? detail.items : [];

            elNumber.textContent = deriveInvoiceNumber(orderCode);
            applyStatusBadge(detail.db_status || '');

            elBuyerName.textContent = address.nama_penerima || 'Pembeli Loot-E';
            elSellerName.textContent = detail.seller_primary || 'Penjual Loot-E';
            elOrderCode.textContent = orderCode || '-';
            elPaymentDate.textContent = payment.metode_waktu || '-';
            elPaymentMethod.textContent = payment.metode_label || '-';

            elItemsBody.innerHTML = items.map(function (item) {
                const thumbHtml = item.foto
                    ? '<img src="' + escapeHtml(item.foto) + '" alt="" class="w-10 h-10 rounded-[3px] object-cover border border-gray-200 shrink-0">'
                    : '<div class="w-10 h-10 rounded-[3px] bg-gray-100 border border-gray-200 shrink-0 flex items-center justify-center text-gray-400 text-xs font-bold">LE</div>';

                return (
                    '<tr>' +
                        '<td class="py-3.5 px-3.5">' +
                            '<div class="flex items-center gap-3">' +
                                thumbHtml +
                                '<span class="font-bold text-[#272727] leading-snug">' + escapeHtml(item.nama || 'Produk') + '</span>' +
                            '</div>' +
                        '</td>' +
                        '<td class="py-3.5 px-3 text-center">' + (Number(item.qty) || 1) + '</td>' +
                        '<td class="py-3.5 px-3.5 text-right whitespace-nowrap">' + formatRp(item.harga) + '</td>' +
                        '<td class="py-3.5 px-3.5 text-right font-medium whitespace-nowrap">' + formatRp(item.subtotal) + '</td>' +
                    '</tr>'
                );
            }).join('');

            elSubtotal.textContent = formatRp(payment.subtotal);

            const courierName = shipping.courier ? String(shipping.courier).toUpperCase() : '';
            elShippingLabel.textContent = courierName ? 'Biaya Pengiriman (' + courierName + ')' : 'Biaya Pengiriman';
            elShippingCost.textContent = formatRp(payment.biaya_pengiriman);

            const proteksi = Number(payment.biaya_proteksi) || 0;
            if (proteksi > 0) {
                elProtectionRow.classList.remove('hidden');
                elProtectionCost.textContent = formatRp(proteksi);
            } else {
                elProtectionRow.classList.add('hidden');
            }

            const layanan = Number(payment.biaya_layanan) || 0;
            if (layanan > 0) {
                elServiceRow.classList.remove('hidden');
                elServiceCost.textContent = formatRp(layanan);
            } else {
                elServiceRow.classList.add('hidden');
            }

            elTotalPayment.textContent = formatRp(payment.total_pembayaran);

            if (btnDownloadPdf && detail.id) {
                const params = new URLSearchParams(window.location.search);
                const downloadParams = new URLSearchParams();
                downloadParams.set('id', String(detail.id));
                if (params.get('role') === 'seller') {
                    downloadParams.set('role', 'seller');
                }
                downloadParams.set('download_invoice', '1');
                btnDownloadPdf.setAttribute('href', 'detail_pesanan.php?' + downloadParams.toString());
            }

            if (!modal.open) {
                modal.showModal();
            }
        };

        modal.addEventListener('click', function (e) {
            if (e.target === modal || e.target.closest('[data-close-invoice-modal]')) {
                modal.close();
            }
        });

        if (btnPrint) {
            btnPrint.addEventListener('click', function () {
                window.print();
            });
        }
    })();
</script>
