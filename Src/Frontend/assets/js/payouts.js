/**
 * SecondHome Admin - Landlord Payout & Reconciliation Controller
 * File: Src/Frontend/assets/js/payouts.js
 * Kết nối trực tiếp tới: ../../../Backend/api/payouts.php
 */

document.addEventListener('DOMContentLoaded', () => {
    const PAYOUTS_API = '../../../Backend/api/payouts.php';

    const adminNameText = document.getElementById('adminNameText');
    const headerPendingMotelCount = document.getElementById('headerPendingMotelCount');
    const refreshPayoutsBtn = document.getElementById('refreshPayoutsBtn');

    const kpiPendingAmount = document.getElementById('kpiPendingAmount');
    const kpiPendingSub = document.getElementById('kpiPendingSub');
    const kpiPaidOutAmount = document.getElementById('kpiPaidOutAmount');
    const kpiPaidOutSub = document.getElementById('kpiPaidOutSub');
    const kpiFeeAmount = document.getElementById('kpiFeeAmount');
    const kpiCashAmount = document.getElementById('kpiCashAmount');

    const tabPendingCount = document.getElementById('tabPendingCount');
    const tabHistoryCount = document.getElementById('tabHistoryCount');
    const payoutTabs = document.getElementById('payoutTabs');
    const payoutSearchInput = document.getElementById('payoutSearchInput');
    const pendingTabPanel = document.getElementById('pendingTabPanel');
    const historyTabPanel = document.getElementById('historyTabPanel');
    const pendingPayoutsTbody = document.getElementById('pendingPayoutsTbody');
    const historyPayoutsTbody = document.getElementById('historyPayoutsTbody');

    // Modal VietQR
    const payoutQrModal = document.getElementById('payoutQrModal');
    const closePayoutModalBtn = document.getElementById('closePayoutModalBtn');
    const cancelPayoutModalBtn = document.getElementById('cancelPayoutModalBtn');
    const pmTitle = document.getElementById('pmTitle');
    const pmBankSummary = document.getElementById('pmBankSummary');
    const pmQrImage = document.getElementById('pmQrImage');
    const pmQrNetAmount = document.getElementById('pmQrNetAmount');
    const pmQrTransferDes = document.getElementById('pmQrTransferDes');
    const pmBankAccountMeta = document.getElementById('pmBankAccountMeta');
    const pmInvoicesList = document.getElementById('pmInvoicesList');
    const pmGrossText = document.getElementById('pmGrossText');
    const pmFeePercentInput = document.getElementById('pmFeePercentInput');
    const pmFeeAmountText = document.getElementById('pmFeeAmountText');
    const pmNetText = document.getElementById('pmNetText');
    const pmTransferRefInput = document.getElementById('pmTransferRefInput');
    const pmNoteInput = document.getElementById('pmNoteInput');
    const pmReceiptFileInput = document.getElementById('pmReceiptFileInput');
    const pmReceiptPreview = document.getElementById('pmReceiptPreview');
    const pmReceiptPreviewImg = document.getElementById('pmReceiptPreviewImg');
    const clearReceiptBtn = document.getElementById('clearReceiptBtn');
    const confirmPayoutForm = document.getElementById('confirmPayoutForm');
    const submitPayoutConfirmBtn = document.getElementById('submitPayoutConfirmBtn');

    // Modal xem Bill
    const billViewerModal = document.getElementById('billViewerModal');
    const closeBillViewerBtn = document.getElementById('closeBillViewerBtn');
    const billViewerImg = document.getElementById('billViewerImg');
    const billViewerCaption = document.getElementById('billViewerCaption');

    const toastBox = document.getElementById('toastBox');

    let pendingCache = [];
    let historyCache = [];
    let activeBatch = null;

    function getLoggedAdmin() {
        try {
            const raw = localStorage.getItem('secondhome_user') || sessionStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    const adminUser = getLoggedAdmin();
    if (adminUser && adminNameText && adminUser.fullName) {
        adminNameText.textContent = adminUser.fullName;
    }

    function formatVnd(n) {
        return (Math.round(Number(n) || 0)).toLocaleString('vi-VN') + ' đ';
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    let toastTimer = null;
    function showToast(msg) {
        if (!toastBox) return;
        toastBox.textContent = msg;
        toastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastBox.hidden = true;
        }, 4200);
    }

    function buildDynamicQrUrl(bankCode, accountNumber, netAmount, des) {
        const amt = Math.max(1000, Math.round(Number(netAmount) || 0));
        return `https://qr.sepay.vn/img?acc=${encodeURIComponent(accountNumber)}&bank=${encodeURIComponent(bankCode)}&amount=${amt}&des=${encodeURIComponent(des)}&template=compact`;
    }

    /* ==========================================================================
       1. TẢI DỮ LIỆU ĐỐI SOÁT & CHI TRẢ TỪ MYSQL
       ========================================================================== */
    async function loadPayoutsOverview() {
        try {
            const res = await fetch(`${PAYOUTS_API}?action=overview`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không thể tải dữ liệu chi trả Chủ trọ.');
                return;
            }

            if (headerPendingMotelCount) {
                headerPendingMotelCount.textContent = data.pendingMotels ?? 0;
            }

            const k = data.kpis || {};
            if (kpiPendingAmount) kpiPendingAmount.textContent = formatVnd(k.totalPendingAmount || 0);
            if (kpiPendingSub) kpiPendingSub.textContent = `${k.pendingBatchCount || 0} đợt · ${k.pendingLandlordCount || 0} Chủ trọ chờ nhận`;
            if (kpiPaidOutAmount) kpiPaidOutAmount.textContent = formatVnd(k.totalPaidOutAmount || 0);
            if (kpiPaidOutSub) kpiPaidOutSub.textContent = `${k.completedPayoutCount || 0} đợt đã hoàn tất`;
            if (kpiFeeAmount) kpiFeeAmount.textContent = formatVnd(k.totalFeeCollected || 0);
            if (kpiCashAmount) kpiCashAmount.textContent = formatVnd(k.cashCollectedTotal || 0);

            pendingCache = Array.isArray(data.pendingPayouts) ? data.pendingPayouts : [];
            historyCache = Array.isArray(data.payoutHistory) ? data.payoutHistory : [];

            if (tabPendingCount) tabPendingCount.textContent = pendingCache.length;
            if (tabHistoryCount) tabHistoryCount.textContent = historyCache.length;

            renderPendingTable();
            renderHistoryTable();
        } catch (err) {
            showToast('Lỗi kết nối máy chủ PHP/MySQL khi tải dữ liệu chi trả.');
        }
    }

    function renderPendingTable() {
        if (!pendingPayoutsTbody) return;
        const kw = (payoutSearchInput ? payoutSearchInput.value.trim().toLowerCase() : '');

        const list = pendingCache.filter(item => {
            if (!kw) return true;
            const hay = `${item.landlordName} ${item.landlordEmail} ${item.billingMonth} ${item.bank?.bankCode || ''} ${item.bank?.accountNumber || ''}`.toLowerCase();
            return hay.includes(kw);
        });

        if (list.length === 0) {
            pendingPayoutsTbody.innerHTML = `
                <tr><td colspan="6" class="empty-cell">
                    <i class="fa-solid fa-circle-check" style="color:#059669; font-size:1.4rem; display:block; margin-bottom:6px;"></i>
                    Hiện không có khoản tiền thu hộ SePay nào đang chờ chi trả cho Chủ trọ!
                </td></tr>
            `;
            return;
        }

        pendingPayoutsTbody.innerHTML = list
            .map(b => {
                const bankHtml = b.bank
                    ? `<div class="bank-chip">
                            <strong><i class="fa-solid fa-building-columns"></i> ${escapeHtml(b.bank.bankCode)} · <code>${escapeHtml(b.bank.accountNumber)}</code></strong>
                            <small>${escapeHtml(b.bank.accountName || 'Chưa ghi tên chủ TK')}</small>
                       </div>`
                    : `<span class="bank-missing-chip"><i class="fa-solid fa-triangle-exclamation"></i> Chưa khai báo STK</span>`;

                const actHtml = b.bank
                    ? `<button type="button" class="btn-pay-now" data-open-pay="${escapeHtml(b.batchKey)}">
                            <i class="fa-solid fa-qrcode"></i> Thanh toán & Xem QR
                       </button>`
                    : `<button type="button" class="btn-remind-bank" data-remind-lid="${b.landlordID}" data-remind-amt="${b.grossAmount}" data-remind-month="${escapeHtml(b.billingMonth)}">
                            <i class="fa-solid fa-bell"></i> Nhắc cập nhật STK
                       </button>`;

                const invBadges = (b.invoices || [])
                    .slice(0, 3)
                    .map(i => `<code>#${i.invoiceID} (${escapeHtml(i.roomName)})</code>`)
                    .join(' ');
                const extraCnt = (b.invoices || []).length > 3 ? ` <small>+${b.invoices.length - 3} đơn</small>` : '';

                return `
                    <tr>
                        <td>
                            <strong>${escapeHtml(b.landlordName)}</strong><br>
                            <small style="color:var(--text-muted);">${escapeHtml(b.landlordPhone || '')} · ${escapeHtml(b.landlordEmail || '')}</small>
                        </td>
                        <td><strong>Tháng ${escapeHtml(b.billingMonth)}</strong></td>
                        <td>
                            <div><strong>${b.invoiceCount} hóa đơn thu hộ</strong></div>
                            <div style="margin-top:4px; display:flex; flex-wrap:wrap; gap:4px;">${invBadges}${extraCnt}</div>
                        </td>
                        <td>${bankHtml}</td>
                        <td class="num"><strong style="font-size:1rem; color:#059669;">${formatVnd(b.grossAmount)}</strong></td>
                        <td class="act">${actHtml}</td>
                    </tr>
                `;
            })
            .join('');

        pendingPayoutsTbody.querySelectorAll('[data-open-pay]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = pendingCache.find(x => x.batchKey === btn.dataset.openPay);
                if (found) openPayoutModal(found);
            });
        });

        pendingPayoutsTbody.querySelectorAll('[data-remind-lid]').forEach(btn => {
            btn.addEventListener('click', async () => {
                btn.disabled = true;
                try {
                    const res = await fetch(`${PAYOUTS_API}?action=remind_bank`, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            landlordID: Number(btn.dataset.remindLid),
                            amount: Number(btn.dataset.remindAmt),
                            billingMonth: btn.dataset.remindMonth
                        })
                    });
                    const data = await res.json();
                    showToast(data.message || 'Đã gửi nhắc nhở cập nhật STK.');
                } catch (e) {
                    showToast('Lỗi kết nối khi gửi nhắc nhở.');
                } finally {
                    btn.disabled = false;
                }
            });
        });
    }

    function renderHistoryTable() {
        if (!historyPayoutsTbody) return;
        const kw = (payoutSearchInput ? payoutSearchInput.value.trim().toLowerCase() : '');

        const list = historyCache.filter(item => {
            if (!kw) return true;
            const hay = `${item.payoutID} ${item.landlordName} ${item.billingMonth} ${item.bankCode} ${item.accountNumber} ${item.transferRef}`.toLowerCase();
            return hay.includes(kw);
        });

        if (list.length === 0) {
            historyPayoutsTbody.innerHTML = `<tr><td colspan="6" class="empty-cell">Chưa có đợt chi trả nào trong lịch sử.</td></tr>`;
            return;
        }

        historyPayoutsTbody.innerHTML = list
            .map(h => {
                const billBtn = h.receiptImage
                    ? `<button type="button" class="btn-view-bill" data-bill-url="../../../../${escapeHtml(h.receiptImage)}" data-bill-cap="Biên lai Đợt #${h.payoutID} — ${escapeHtml(h.landlordName)} (${formatVnd(h.netAmount)})">
                            <i class="fa-regular fa-image"></i> Xem Bill
                       </button>`
                    : `<span style="font-size:0.76rem; color:var(--text-muted);">Không đính kèm</span>`;

                return `
                    <tr>
                        <td><strong>#PO-${h.payoutID}</strong><br><small style="color:var(--text-muted);">${h.invoiceCount} hóa đơn</small></td>
                        <td>
                            <strong>${escapeHtml(h.landlordName)}</strong><br>
                            <small style="color:var(--text-muted);">Kỳ ${escapeHtml(h.billingMonth)}</small>
                        </td>
                        <td>
                            <div class="bank-chip">
                                <strong>${escapeHtml(h.bankCode)} · <code>${escapeHtml(h.accountNumber)}</code></strong>
                                <small>${escapeHtml(h.accountName || '')}</small>
                            </div>
                        </td>
                        <td class="num">
                            <div style="font-size:0.78rem; color:var(--text-muted);">Thu hộ: ${formatVnd(h.grossAmount)} · Phí (${h.feePercent}%): -${formatVnd(h.feeAmount)}</div>
                            <strong style="font-size:0.98rem; color:#059669;">Thực chuyển: ${formatVnd(h.netAmount)}</strong>
                        </td>
                        <td>
                            <div>Mã GD: <code>${escapeHtml(h.transferRef || '—')}</code></div>
                            <small style="color:var(--text-muted);">${escapeHtml(h.paidAt)} · Bởi: ${escapeHtml(h.adminName)}</small>
                            ${h.note ? `<div style="font-size:0.76rem; color:var(--text-sub); margin-top:2px;">Ghi chú: ${escapeHtml(h.note)}</div>` : ''}
                        </td>
                        <td class="act">${billBtn}</td>
                    </tr>
                `;
            })
            .join('');

        historyPayoutsTbody.querySelectorAll('[data-bill-url]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (billViewerImg) billViewerImg.src = btn.dataset.billUrl;
                if (billViewerCaption) billViewerCaption.textContent = btn.dataset.billCap || '';
                if (billViewerModal) billViewerModal.hidden = false;
            });
        });
    }

    /* ==========================================================================
       2. MODAL VIETQR ĐỘNG, TÍNH PHÍ SÀN & XÁC NHẬN CHI TRẢ
       ========================================================================== */
    function updateModalAmountsAndQr() {
        if (!activeBatch || !activeBatch.bank) return;
        const gross = Number(activeBatch.grossAmount) || 0;
        let feePct = Number(pmFeePercentInput ? pmFeePercentInput.value : 0) || 0;
        if (feePct < 0) feePct = 0;
        if (feePct > 30) feePct = 30;

        const feeAmt = Math.round((gross * feePct) / 100);
        const netAmt = Math.max(0, gross - feeAmt);

        if (pmGrossText) pmGrossText.textContent = formatVnd(gross);
        if (pmFeeAmountText) pmFeeAmountText.textContent = `-${formatVnd(feeAmt)}`;
        if (pmNetText) pmNetText.textContent = formatVnd(netAmt);
        if (pmQrNetAmount) pmQrNetAmount.textContent = formatVnd(netAmt);

        const qrUrl = buildDynamicQrUrl(
            activeBatch.bank.bankCode,
            activeBatch.bank.accountNumber,
            netAmt,
            activeBatch.defaultTransferContent
        );
        if (pmQrImage) pmQrImage.src = qrUrl;
    }

    function openPayoutModal(batch) {
        activeBatch = batch;
        if (pmTitle) pmTitle.textContent = `Chi trả cho ${batch.landlordName} — Kỳ ${batch.billingMonth}`;
        if (pmBankSummary) pmBankSummary.textContent = `${batch.bank.bankCode} · ${batch.bank.accountName || batch.landlordName}`;
        if (pmQrTransferDes) pmQrTransferDes.textContent = batch.defaultTransferContent;
        if (pmBankAccountMeta) {
            pmBankAccountMeta.innerHTML = `
                Ngân hàng: <strong>${escapeHtml(batch.bank.bankCode)}</strong><br>
                Số tài khoản: <strong>${escapeHtml(batch.bank.accountNumber)}</strong><br>
                Chủ tài khoản: <strong>${escapeHtml(batch.bank.accountName || '—')}</strong>
            `;
        }

        if (pmInvoicesList) {
            pmInvoicesList.innerHTML = (batch.invoices || [])
                .map(
                    inv => `
                    <div class="pm-inv-row">
                        <span><strong>HĐ #${inv.invoiceID}</strong> · ${escapeHtml(inv.roomName)} (${escapeHtml(inv.motelName)})</span>
                        <strong>${formatVnd(inv.totalAmount)}</strong>
                    </div>
                `
                )
                .join('');
        }

        if (pmFeePercentInput) pmFeePercentInput.value = '0';
        if (pmTransferRefInput) pmTransferRefInput.value = '';
        if (pmNoteInput) pmNoteInput.value = '';
        if (pmReceiptFileInput) pmReceiptFileInput.value = '';
        if (pmReceiptPreview) pmReceiptPreview.hidden = true;

        updateModalAmountsAndQr();
        if (payoutQrModal) payoutQrModal.hidden = false;
    }

    function closePayoutModal() {
        activeBatch = null;
        if (payoutQrModal) payoutQrModal.hidden = true;
    }

    if (pmFeePercentInput) {
        pmFeePercentInput.addEventListener('input', updateModalAmountsAndQr);
    }

    if (pmReceiptFileInput) {
        pmReceiptFileInput.addEventListener('change', () => {
            const f = pmReceiptFileInput.files && pmReceiptFileInput.files[0];
            if (!f) {
                if (pmReceiptPreview) pmReceiptPreview.hidden = true;
                return;
            }
            if (pmReceiptPreviewImg) pmReceiptPreviewImg.src = URL.createObjectURL(f);
            if (pmReceiptPreview) pmReceiptPreview.hidden = false;
        });
    }

    if (clearReceiptBtn) {
        clearReceiptBtn.addEventListener('click', () => {
            if (pmReceiptFileInput) pmReceiptFileInput.value = '';
            if (pmReceiptPreview) pmReceiptPreview.hidden = true;
        });
    }

    if (closePayoutModalBtn) closePayoutModalBtn.addEventListener('click', closePayoutModal);
    if (cancelPayoutModalBtn) cancelPayoutModalBtn.addEventListener('click', closePayoutModal);
    if (payoutQrModal) {
        payoutQrModal.addEventListener('click', e => {
            if (e.target === payoutQrModal) closePayoutModal();
        });
    }

    if (closeBillViewerBtn) closeBillViewerBtn.addEventListener('click', () => (billViewerModal.hidden = true));
    if (billViewerModal) {
        billViewerModal.addEventListener('click', e => {
            if (e.target === billViewerModal) billViewerModal.hidden = true;
        });
    }

    if (confirmPayoutForm) {
        confirmPayoutForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (!activeBatch) return;

            if (submitPayoutConfirmBtn) submitPayoutConfirmBtn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('adminID', String(adminUser?.userID || 1));
                fd.append('landlordID', String(activeBatch.landlordID));
                fd.append('billingMonth', activeBatch.billingMonth);
                fd.append('invoiceIds', JSON.stringify(activeBatch.invoiceIds));
                fd.append('feePercent', String(Number(pmFeePercentInput?.value || 0) || 0));
                fd.append('transferRef', (pmTransferRefInput?.value || '').trim());
                fd.append('note', (pmNoteInput?.value || '').trim());

                const receiptFile = pmReceiptFileInput && pmReceiptFileInput.files ? pmReceiptFileInput.files[0] : null;
                if (receiptFile) {
                    fd.append('receiptImage', receiptFile);
                }

                const res = await fetch(`${PAYOUTS_API}?action=confirm_payout`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể xác nhận chi trả.');
                    return;
                }

                closePayoutModal();
                showToast(data.message);
                await loadPayoutsOverview();
            } catch (err) {
                showToast('Lỗi kết nối máy chủ khi xác nhận chi trả.');
            } finally {
                if (submitPayoutConfirmBtn) submitPayoutConfirmBtn.disabled = false;
            }
        });
    }

    // Chuyển tab Chờ chi trả / Lịch sử
    if (payoutTabs) {
        payoutTabs.querySelectorAll('.p-tab').forEach(tab => {
            tab.addEventListener('click', () => {
                payoutTabs.querySelectorAll('.p-tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                const target = tab.dataset.tab;
                if (pendingTabPanel) pendingTabPanel.hidden = target !== 'pending';
                if (historyTabPanel) historyTabPanel.hidden = target !== 'history';
            });
        });
    }

    if (payoutSearchInput) {
        payoutSearchInput.addEventListener('input', () => {
            renderPendingTable();
            renderHistoryTable();
        });
    }

    if (refreshPayoutsBtn) {
        refreshPayoutsBtn.addEventListener('click', () => {
            loadPayoutsOverview();
            showToast('Đã làm mới dữ liệu đối soát chi trả.');
        });
    }

    loadPayoutsOverview();
});
