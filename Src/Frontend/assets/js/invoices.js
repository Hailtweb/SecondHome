/**
 * SecondHome - Electricity/Water Invoice & MoMo QR Payment Logic (Connected to PHP/MySQL)
 * File: Src/Frontend/assets/js/invoices.js
 * Kết nối trực tiếp API: ../../../Backend/api/invoices.php
 * - Chủ trọ: Chọn hợp đồng đang hiệu lực (tự lấy giá phòng & chỉ số điện/nước kỳ trước), nhập chỉ số mới + phụ phí,
 *            tự tính tổng tiền real-time, xuất hóa đơn + tạo QR MoMo, chỉnh sửa / xóa hóa đơn chưa thu.
 * - Người thuê: Xem chi tiết hóa đơn điện nước, mở Modal QR MoMo để quét & xác nhận thanh toán (sinh transactionCode + paidAt).
 * - In / Xuất PDF hóa đơn chuẩn A4 + Auto-Polling đồng bộ ngầm mỗi 5 giây.
 */

document.addEventListener('DOMContentLoaded', () => {
    const INVOICES_API = '../../../Backend/api/invoices.php';
    const MOMO_GW_API = '../../../Backend/api/payment_gateway.php';
    const urlParams = new URLSearchParams(window.location.search);
    const preselectContractID = Number(urlParams.get('contractID')) || 0;

    // Header & Stats
    const currentUserName = document.getElementById('currentUserName');
    const currentUserRole = document.getElementById('currentUserRole');
    const goLandlordMotelsLink = document.getElementById('goLandlordMotelsLink');
    const statUnpaidCount = document.getElementById('statUnpaidCount');
    const statPaidCount = document.getElementById('statPaidCount');
    const statUnpaidSum = document.getElementById('statUnpaidSum');
    const statPaidSum = document.getElementById('statPaidSum');

    // Mode tabs
    const tabLandlordMode = document.getElementById('tabLandlordMode');
    const tabTenantMode = document.getElementById('tabTenantMode');
    const badgeLandlordInvCount = document.getElementById('badgeLandlordInvCount');
    const badgeTenantUnpaidCount = document.getElementById('badgeTenantUnpaidCount');
    const landlordBankBar = document.getElementById('landlordBankBar');
    const landlordBankStatusText = document.getElementById('landlordBankStatusText');
    const toggleBankFormBtn = document.getElementById('toggleBankFormBtn');
    const landlordBankForm = document.getElementById('landlordBankForm');
    const landlordBankCode = document.getElementById('landlordBankCode');
    const landlordAccNumber = document.getElementById('landlordAccNumber');
    const landlordAccName = document.getElementById('landlordAccName');
    const saveLandlordBankBtn = document.getElementById('saveLandlordBankBtn');
    const landlordWorkspace = document.getElementById('landlordWorkspace');
    const tenantWorkspace = document.getElementById('tenantWorkspace');

    // Form (Landlord)
    const invoiceForm = document.getElementById('invoiceForm');
    const editingInvoiceId = document.getElementById('editingInvoiceId');
    const invFormHeading = document.getElementById('invFormHeading');
    const invContractSelect = document.getElementById('invContractSelect');
    const invContractHint = document.getElementById('invContractHint');
    const invBillingMonth = document.getElementById('invBillingMonth');
    const oldElecInput = document.getElementById('oldElecInput');
    const newElecInput = document.getElementById('newElecInput');
    const elecPriceInput = document.getElementById('elecPriceInput');
    const oldWaterInput = document.getElementById('oldWaterInput');
    const newWaterInput = document.getElementById('newWaterInput');
    const waterPriceInput = document.getElementById('waterPriceInput');
    const addChargesInput = document.getElementById('addChargesInput');

    const elecUsagePreview = document.getElementById('elecUsagePreview');
    const waterUsagePreview = document.getElementById('waterUsagePreview');
    const calcRentPrice = document.getElementById('calcRentPrice');
    const calcElecTotal = document.getElementById('calcElecTotal');
    const calcWaterTotal = document.getElementById('calcWaterTotal');
    const calcAddTotal = document.getElementById('calcAddTotal');
    const calcGrandTotal = document.getElementById('calcGrandTotal');

    const cancelInvEditBtn = document.getElementById('cancelInvEditBtn');
    const submitInvBtn = document.getElementById('submitInvBtn');
    const submitInvBtnText = document.getElementById('submitInvBtnText');

    // Lists
    const landlordInvListCount = document.getElementById('landlordInvListCount');
    const landlordInvFilter = document.getElementById('landlordInvFilter');
    const landlordInvoicesList = document.getElementById('landlordInvoicesList');
    const tenantInvListCount = document.getElementById('tenantInvListCount');
    const tenantInvFilter = document.getElementById('tenantInvFilter');
    const tenantInvoicesList = document.getElementById('tenantInvoicesList');

    // MoMo QR Modal
    const momoQrModal = document.getElementById('momoQrModal');
    const closeMomoModalBtn = document.getElementById('closeMomoModalBtn');
    const momoModalSubtitle = document.getElementById('momoModalSubtitle');
    const momoQrImg = document.getElementById('momoQrImg');
    const momoWaitingPill = document.getElementById('momoWaitingPill');
    const momoTotalAmount = document.getElementById('momoTotalAmount');
    const momoDetailsBox = document.getElementById('momoDetailsBox');
    const momoPayActionsRow = document.getElementById('momoPayActionsRow');
    const openDemoWalletTabBtn = document.getElementById('openDemoWalletTabBtn');
    const momoAlreadyPaidBanner = document.getElementById('momoAlreadyPaidBanner');
    const momoPaidTxInfo = document.getElementById('momoPaidTxInfo');

    // Print Invoice Modal
    const printInvoiceModal = document.getElementById('printInvoiceModal');
    const closePrintModalBtn = document.getElementById('closePrintModalBtn');
    const triggerPrintInvoiceBtn = document.getElementById('triggerPrintInvoiceBtn');
    const a4InvoiceSheet = document.getElementById('a4InvoiceSheet');
    const printOnlySheet = document.getElementById('printOnlySheet');

    // Batch Meter & Bulk Invoice Modal (Chỉ Chủ trọ)
    const openBatchMeterModalBtn = document.getElementById('openBatchMeterModalBtn');
    const batchMeterModal = document.getElementById('batchMeterModal');
    const closeBatchMeterModalBtn = document.getElementById('closeBatchMeterModalBtn');
    const cancelBatchMeterBtn = document.getElementById('cancelBatchMeterBtn');
    const batchMotelFilterSelect = document.getElementById('batchMotelFilterSelect');
    const batchBillingMonthInput = document.getElementById('batchBillingMonthInput');
    const batchGlobalElecPrice = document.getElementById('batchGlobalElecPrice');
    const batchGlobalWaterPrice = document.getElementById('batchGlobalWaterPrice');
    const batchApplyGlobalPricesBtn = document.getElementById('batchApplyGlobalPricesBtn');
    const batchCheckAll = document.getElementById('batchCheckAll');
    const batchMeterTableBody = document.getElementById('batchMeterTableBody');
    const batchSummaryText = document.getElementById('batchSummaryText');
    const batchSelectedCountText = document.getElementById('batchSelectedCountText');
    const saveBatchDraftsBtn = document.getElementById('saveBatchDraftsBtn');
    const submitBatchInvoicesBtn = document.getElementById('submitBatchInvoicesBtn');

    const toastBox = document.getElementById('toastBox');

    let currentUser = null;
    let activeContracts = [];
    let meterDraftsStore = {}; // { "YYYY-MM": { "contractID": { oldElectricity, newElectricity, ... } } }
    let landlordInvoicesCache = [];
    let tenantInvoicesCache = [];
    let selectedBilledTicketIds = new Set();
    let appliedTicketSurchargeTotal = 0;
    let lastContractIdForTickets = 0;
    let lastInvoicesSig = '';
    let landlordFilterSt = 'all';
    let tenantFilterSt = 'all';
    let currentMomoInvoiceId = 0;
    let hasPreselectedContract = false;

    function getLoggedUser() {
        try {
            const raw = localStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function formatVnd(amount) {
        return (Number(amount) || 0).toLocaleString('vi-VN') + ' đ';
    }

    function isAnyModalOpen() {
        return (
            (momoQrModal && !momoQrModal.hidden) ||
            (printInvoiceModal && !printInvoiceModal.hidden) ||
            (batchMeterModal && !batchMeterModal.hidden)
        );
    }

    // Mặc định tháng hiện tại (YYYY-MM)
    if (invBillingMonth) {
        invBillingMonth.value = new Date().toISOString().slice(0, 7);
    }

    currentUser = getLoggedUser();
    if (!currentUser || !currentUser.userID) {
        showToast('Vui lòng đăng nhập tài khoản để xem & thanh toán hóa đơn!');
        setTimeout(() => {
            window.location.href = '../auth/login.html';
        }, 1200);
        return;
    }

    const roleID = Number(currentUser.roleID) || 3;
    const isLandlordOrAdmin = roleID === 1 || roleID === 2;
    const isAdminSupervisor = roleID === 1;

    if (currentUserName) currentUserName.textContent = currentUser.fullName || currentUser.name || currentUser.username;
    if (currentUserRole) currentUserRole.textContent = roleID === 1 ? 'Quản trị viên' : roleID === 2 ? 'Chủ trọ' : 'Người thuê';
    if (goLandlordMotelsLink) goLandlordMotelsLink.hidden = !isLandlordOrAdmin;

    let currentMode = isLandlordOrAdmin ? 'landlord' : 'tenant';
    if (tabLandlordMode) tabLandlordMode.hidden = !isLandlordOrAdmin;
    // Nút Chốt điện nước & Lập HĐ hàng loạt: chỉ hiện cho Chủ trọ (roleID = 2), ẩn hoàn toàn với Admin & Người thuê
    if (openBatchMeterModalBtn) openBatchMeterModalBtn.hidden = roleID !== 2;

    if (isAdminSupervisor) {
        if (tabLandlordMode) {
            const oldB = tabLandlordMode.querySelector('.m-badge');
            tabLandlordMode.innerHTML = `<i class="fa-solid fa-shield-halved"></i> Giám sát Hóa đơn toàn hệ thống `;
            if (oldB) tabLandlordMode.appendChild(oldB);
        }
        if (tabTenantMode) tabTenantMode.hidden = true;
        const formCard = document.querySelector('.invoice-form-card');
        if (formCard) formCard.hidden = true;
        if (landlordWorkspace) landlordWorkspace.style.gridTemplateColumns = '1fr';
        const listPanel = document.querySelector('.invoices-list-panel');
        if (listPanel && !document.getElementById('adminSupervisionBanner')) {
            const note = document.createElement('div');
            note.id = 'adminSupervisionBanner';
            note.style.cssText = 'margin-bottom:14px; padding:11px 14px; border-radius:12px; background:rgba(12,87,118,0.09); border:1px solid rgba(45,153,174,0.32); font-size:0.82rem; color:var(--text-sub); display:flex; align-items:center; gap:9px;';
            note.innerHTML = '<i class="fa-solid fa-shield-halved" style="color:#0C5776; font-size:1rem;"></i><span><strong>Chế độ Giám sát Quản trị viên (Chỉ xem & đối soát):</strong> Bạn xem được toàn bộ hóa đơn, mã VietQR và xuất PDF để xử lý khiếu nại — không lập, sửa, xóa hay thu tiền thay Chủ trọ.</span>';
            listPanel.insertBefore(note, listPanel.firstChild);
        }
    }

    function switchMode(mode) {
        currentMode = mode;
        if (tabLandlordMode) tabLandlordMode.classList.toggle('active', mode === 'landlord');
        if (tabTenantMode) tabTenantMode.classList.toggle('active', mode === 'tenant');
        if (landlordBankBar) landlordBankBar.hidden = isAdminSupervisor || mode !== 'landlord';
        if (landlordWorkspace) landlordWorkspace.hidden = mode !== 'landlord';
        if (tenantWorkspace) tenantWorkspace.hidden = mode !== 'tenant';
    }

    if (toggleBankFormBtn && landlordBankForm) {
        toggleBankFormBtn.addEventListener('click', () => {
            landlordBankForm.hidden = !landlordBankForm.hidden;
        });
    }

    async function loadLandlordBankConfig() {
        if (!isLandlordOrAdmin) return;
        try {
            const res = await fetch(`${INVOICES_API}?action=get_bank_config&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            if (data.bank) {
                if (landlordBankCode) landlordBankCode.value = data.bank.bankCode || '';
                if (landlordAccNumber) landlordAccNumber.value = data.bank.accountNumber || '';
                if (landlordAccName) landlordAccName.value = data.bank.accountName || '';
                if (landlordBankStatusText) {
                    landlordBankStatusText.innerHTML = `<span style="color:#047857; font-weight:700;"><i class="fa-solid fa-circle-check"></i> Đã lưu STK nhận chi trả (Payout):</span> <strong>${data.bank.bankCode}</strong> — <code>${data.bank.accountNumber}</code> (${data.bank.accountName || currentUser.fullName}). SecondHome sẽ đối soát tiền thu hộ tự động và chuyển trả về STK này.`;
                }
            } else if (landlordBankStatusText) {
                landlordBankStatusText.innerHTML = `<span style="color:#b45309; font-weight:700;"><i class="fa-solid fa-triangle-exclamation"></i> Bạn chưa khai báo STK nhận chi trả (Payout).</span> Hãy bấm <strong>"Cài đặt STK nhận chi trả"</strong> để SecondHome chuyển trả tiền thuê phòng đã thu hộ cho bạn!`;
            }
        } catch (e) {}
    }

    if (landlordBankForm) {
        landlordBankForm.addEventListener('submit', async e => {
            e.preventDefault();
            const bankCode = landlordBankCode ? landlordBankCode.value.trim() : '';
            const accountNumber = landlordAccNumber ? landlordAccNumber.value.trim() : '';
            const accountName = landlordAccName ? landlordAccName.value.trim() : '';

            if (!bankCode || accountNumber.length < 6) {
                showToast('Vui lòng chọn Ngân hàng và nhập Số tài khoản hợp lệ!');
                return;
            }
            if (saveLandlordBankBtn) saveLandlordBankBtn.disabled = true;
            try {
                const res = await fetch(`${INVOICES_API}?action=save_bank_config`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: currentUser.userID,
                        bankCode,
                        accountNumber,
                        accountName
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể lưu tài khoản ngân hàng.');
                    return;
                }
                landlordBankForm.hidden = true;
                showToast(data.message);
                await loadLandlordBankConfig();
                await loadAllInvoices(false);
            } catch (err) {
                showToast('Lỗi kết nối khi lưu tài khoản ngân hàng.');
            } finally {
                if (saveLandlordBankBtn) saveLandlordBankBtn.disabled = false;
            }
        });
    }

    if (tabLandlordMode) tabLandlordMode.addEventListener('click', () => switchMode('landlord'));
    if (tabTenantMode) tabTenantMode.addEventListener('click', () => switchMode('tenant'));
    switchMode(currentMode);

    /* ==========================================================================
       1. TẢI HỢP ĐỒNG ĐANG HIỆU LỰC & TÍNH TỔNG TIỀN REAL-TIME
       ========================================================================== */
    async function loadActiveContracts() {
        if (!isLandlordOrAdmin) return;
        try {
            const res = await fetch(`${INVOICES_API}?action=landlord_contracts&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            activeContracts = Array.isArray(data.contracts) ? data.contracts : [];
            const prevVal = invContractSelect ? invContractSelect.value : '';

            if (invContractSelect) {
                invContractSelect.innerHTML =
                    `<option value="">-- Chọn hợp đồng đang hiệu lực (${activeContracts.length}) --</option>` +
                    activeContracts
                        .map(
                            c => `<option value="${c.contractID}">HĐ #${c.contractID} — ${c.roomName} (${c.motelName}) · ${c.tenantName}</option>`
                        )
                        .join('');

                if (!hasPreselectedContract && preselectContractID > 0 && activeContracts.some(c => c.contractID === preselectContractID)) {
                    invContractSelect.value = String(preselectContractID);
                    hasPreselectedContract = true;
                    onContractChanged();
                } else if (prevVal && activeContracts.some(c => String(c.contractID) === prevVal)) {
                    invContractSelect.value = prevVal;
                } else if (activeContracts.length === 1 && !editingInvoiceId.value) {
                    invContractSelect.value = String(activeContracts[0].contractID);
                    onContractChanged();
                }
            }
        } catch (e) {}
    }

    function renderContractUnbilledTickets(contract) {
        const box = document.getElementById('ticketSurchargeBox');
        const listEl = document.getElementById('ticketSurchargeList');
        const sumEl = document.getElementById('ticketSurchargeSummary');
        if (!box || !listEl || !sumEl) return;

        const cid = contract ? Number(contract.contractID) : 0;
        const isEditing = Boolean(editingInvoiceId && editingInvoiceId.value);
        const tickets = !isEditing && contract && Array.isArray(contract.unbilledTickets)
            ? contract.unbilledTickets
            : [];

        // Nếu đang ở cùng một hợp đồng và chỉ đổi tháng, giữ nguyên trạng thái tích chọn hiện tại
        if (cid > 0 && cid === lastContractIdForTickets && !isEditing && tickets.length > 0 && !box.hidden) {
            return;
        }

        // Gỡ phần phụ phí sự cố đã tự cộng của hợp đồng trước (giữ nguyên phần phụ phí tay nếu có)
        if (appliedTicketSurchargeTotal > 0 && addChargesInput) {
            const curAdd = Math.max(0, Number(addChargesInput.value) || 0);
            addChargesInput.value = String(Math.max(0, curAdd - appliedTicketSurchargeTotal));
        }
        selectedBilledTicketIds.clear();
        appliedTicketSurchargeTotal = 0;
        lastContractIdForTickets = cid;

        if (tickets.length === 0) {
            box.hidden = true;
            listEl.innerHTML = '';
            sumEl.textContent = '0 đ';
            if (addChargesInput) addChargesInput.min = '0';
            return;
        }

        box.hidden = false;
        let initialSum = 0;
        listEl.innerHTML = tickets
            .map(tk => {
                const amt = Math.round(Number(tk.tenantCostAmount) || 0);
                selectedBilledTicketIds.add(Number(tk.ticketID));
                initialSum += amt;
                const ratioText =
                    tk.costBearer === 'shared'
                        ? `Chia ${tk.tenantSharePercent}% / tổng ${formatVnd(tk.repairCost)}`
                        : `Người thuê chịu 100%`;
                return `
                    <label class="tsb-item">
                        <input type="checkbox" class="tsb-check" data-tid="${tk.ticketID}" data-amt="${amt}" checked>
                        <span>
                            <strong>Phiếu #${tk.ticketID}: ${tk.title}</strong>
                            <br><small>${ratioText} → <strong style="color:#d97706;">+${formatVnd(amt)}</strong></small>
                        </span>
                    </label>
                `;
            })
            .join('');

        appliedTicketSurchargeTotal = initialSum;
        if (addChargesInput) {
            const curAdd = Math.max(0, Number(addChargesInput.value) || 0);
            addChargesInput.min = String(initialSum);
            addChargesInput.value = String(curAdd + initialSum);
        }
        sumEl.textContent = `+${formatVnd(initialSum)}`;

        listEl.querySelectorAll('.tsb-check').forEach(chk => {
            chk.addEventListener('change', () => {
                const tid = Number(chk.dataset.tid);
                const amt = Number(chk.dataset.amt) || 0;
                const curAdd = Math.max(0, Number(addChargesInput ? addChargesInput.value : 0) || 0);
                if (chk.checked) {
                    if (!selectedBilledTicketIds.has(tid)) {
                        selectedBilledTicketIds.add(tid);
                        appliedTicketSurchargeTotal += amt;
                        if (addChargesInput) {
                            addChargesInput.min = String(appliedTicketSurchargeTotal);
                            addChargesInput.value = String(curAdd + amt);
                        }
                    }
                } else {
                    if (selectedBilledTicketIds.has(tid)) {
                        selectedBilledTicketIds.delete(tid);
                        appliedTicketSurchargeTotal = Math.max(0, appliedTicketSurchargeTotal - amt);
                        if (addChargesInput) {
                            addChargesInput.min = String(appliedTicketSurchargeTotal);
                            addChargesInput.value = String(Math.max(appliedTicketSurchargeTotal, curAdd - amt));
                        }
                    }
                }
                sumEl.textContent = `+${formatVnd(appliedTicketSurchargeTotal)}`;
                recalcLiveTotal();
            });
        });
    }

    function onContractChanged() {
        const cid = Number(invContractSelect ? invContractSelect.value : 0);
        const c = activeContracts.find(item => item.contractID === cid);
        renderContractUnbilledTickets(c || null);
        if (c && !editingInvoiceId.value) {
            const selectedMonth = invBillingMonth ? invBillingMonth.value.trim() : '';
            const contractInvoices = landlordInvoicesCache.filter(item => Number(item.contractID) === cid);
            const sameMonthInv = selectedMonth
                ? contractInvoices.find(item => String(item.billingMonth || '') === selectedMonth)
                : null;

            const prevInvoices = contractInvoices
                .filter(item => selectedMonth && String(item.billingMonth || '') < selectedMonth)
                .sort((a, b) =>
                    String(b.billingMonth || '').localeCompare(String(a.billingMonth || '')) ||
                    (Number(b.invoiceID) - Number(a.invoiceID))
                );
            const prevInv = prevInvoices[0] || null;

            let oldE = 0;
            let oldW = 0;
            let newE = 0;
            let newW = 0;
            let elecP = Math.round(c.lastElecPrice || 3500);
            let waterP = Math.round(c.lastWaterPrice || 15000);
            let draftAddCharges = null;
            let meterNote = 'Chưa có hóa đơn kỳ trước — bắt đầu từ 0 (có thể nhập chỉ số bàn giao).';

            if (prevInv) {
                oldE = Number(prevInv.newElectricity) || 0;
                oldW = Number(prevInv.newWater) || 0;
                elecP = Math.round(Number(prevInv.electricityPrice) || elecP);
                waterP = Math.round(Number(prevInv.waterPrice) || waterP);
                meterNote = `Tự lấy chỉ số cũ từ kỳ ${prevInv.billingMonth} (Điện ${oldE} · Nước ${oldW}).`;
            } else if (!selectedMonth && (c.lastElectricity || c.lastWater)) {
                oldE = Number(c.lastElectricity) || 0;
                oldW = Number(c.lastWater) || 0;
                meterNote = `Tự lấy chỉ số từ kỳ gần nhất (Điện ${oldE} · Nước ${oldW}).`;
            }
            newE = oldE;
            newW = oldW;

            // Kiểm tra xem Chủ trọ đã lưu nháp chỉ số điện nước cho phòng & kỳ tháng này chưa -> tự đổ sẵn!
            const savedMonthDrafts = selectedMonth && meterDraftsStore ? meterDraftsStore[selectedMonth] : null;
            const savedDraft = savedMonthDrafts ? savedMonthDrafts[String(cid)] : null;
            let draftBadgeHtml = '';
            if (savedDraft && !sameMonthInv) {
                oldE = Number(savedDraft.oldElectricity) ?? oldE;
                newE = Number(savedDraft.newElectricity) ?? oldE;
                elecP = Math.round(Number(savedDraft.electricityPrice) || elecP);
                oldW = Number(savedDraft.oldWater) ?? oldW;
                newW = Number(savedDraft.newWater) ?? oldW;
                waterP = Math.round(Number(savedDraft.waterPrice) || waterP);
                draftAddCharges = Math.max(0, Number(savedDraft.additionalCharges) || 0);
                draftBadgeHtml = `<br><span style="color:#059669; font-weight:700;"><i class="fa-solid fa-circle-check"></i> Đã tự điền chỉ số điện/nước &amp; phụ phí đã chốt tạm cho kỳ ${selectedMonth}!</span>`;
            }

            if (oldElecInput) oldElecInput.value = String(oldE);
            if (newElecInput) newElecInput.value = String(newE);
            if (elecPriceInput) elecPriceInput.value = String(elecP);
            if (oldWaterInput) oldWaterInput.value = String(oldW);
            if (newWaterInput) newWaterInput.value = String(newW);
            if (waterPriceInput) waterPriceInput.value = String(waterP);
            if (draftAddCharges !== null && addChargesInput) {
                addChargesInput.value = String(Math.max(appliedTicketSurchargeTotal, draftAddCharges));
            } else if (addChargesInput && !editingInvoiceId.value) {
                addChargesInput.value = String(appliedTicketSurchargeTotal);
            }

            if (invContractHint) {
                const dupWarn = sameMonthInv
                    ? `<br><span style="color:#d97706; font-weight:700;"><i class="fa-solid fa-triangle-exclamation"></i> Kỳ ${selectedMonth} đã có Hóa đơn #${sameMonthInv.invoiceID} — hãy bấm "Sửa" trên thẻ hóa đơn hoặc chọn tháng khác.</span>`
                    : '';
                invContractHint.innerHTML =
                    `Tiền phòng: <strong>${formatVnd(c.rentPrice)}/tháng</strong> · Người thuê: ${c.tenantName} (${c.tenantPhone || '—'})` +
                    `<br><span style="color:var(--brand-maroon); font-weight:600;"><i class="fa-solid fa-bolt"></i> ${meterNote}</span>` +
                    draftBadgeHtml +
                    dupWarn;
            }
        }
        recalcLiveTotal();
    }

    function recalcLiveTotal() {
        const cid = Number(invContractSelect ? invContractSelect.value : 0);
        const c = activeContracts.find(item => item.contractID === cid);
        const rent = c ? Number(c.rentPrice) || 0 : 0;

        const oldE = Math.max(0, Number(oldElecInput ? oldElecInput.value : 0) || 0);
        const newE = Math.max(0, Number(newElecInput ? newElecInput.value : 0) || 0);
        const pE = Math.max(0, Number(elecPriceInput ? elecPriceInput.value : 0) || 0);

        const oldW = Math.max(0, Number(oldWaterInput ? oldWaterInput.value : 0) || 0);
        const newW = Math.max(0, Number(newWaterInput ? newWaterInput.value : 0) || 0);
        const pW = Math.max(0, Number(waterPriceInput ? waterPriceInput.value : 0) || 0);

        const addC = Math.max(0, Number(addChargesInput ? addChargesInput.value : 0) || 0);

        const usedE = Math.max(0, newE - oldE);
        const usedW = Math.max(0, newW - oldW);
        const totalE = usedE * pE;
        const totalW = usedW * pW;
        const grand = rent + totalE + totalW + addC;

        if (elecUsagePreview) elecUsagePreview.textContent = `${usedE} kWh = ${formatVnd(totalE)}`;
        if (waterUsagePreview) waterUsagePreview.textContent = `${usedW} m³ = ${formatVnd(totalW)}`;
        if (calcRentPrice) calcRentPrice.textContent = formatVnd(rent);
        if (calcElecTotal) calcElecTotal.textContent = formatVnd(totalE);
        if (calcWaterTotal) calcWaterTotal.textContent = formatVnd(totalW);
        if (calcAddTotal) calcAddTotal.textContent = formatVnd(addC);
        if (calcGrandTotal) calcGrandTotal.textContent = formatVnd(grand);
    }

    if (invContractSelect) invContractSelect.addEventListener('change', onContractChanged);
    if (invBillingMonth) invBillingMonth.addEventListener('change', onContractChanged);
    [oldElecInput, newElecInput, elecPriceInput, oldWaterInput, newWaterInput, waterPriceInput, addChargesInput].forEach(el => {
        if (el) el.addEventListener('input', recalcLiveTotal);
    });
    if (addChargesInput) {
        addChargesInput.addEventListener('change', () => {
            const minReq = editingInvoiceId.value ? 0 : appliedTicketSurchargeTotal;
            const curVal = Number(addChargesInput.value) || 0;
            if (minReq > 0 && curVal < minReq) {
                addChargesInput.value = String(minReq);
                recalcLiveTotal();
                showToast(`Phụ phí không thể thấp hơn tiền sự cố đang chọn (${formatVnd(minReq)}). Hãy bỏ dấu tích sự cố nếu muốn giảm xuống 0đ!`);
            }
        });
    }

    /* ==========================================================================
       2. LẬP / CẬP NHẬT HÓA ĐƠN
       ========================================================================== */
    function resetInvoiceForm() {
        editingInvoiceId.value = '';
        invContractSelect.disabled = false;
        invFormHeading.innerHTML = '<i class="fa-solid fa-file-circle-plus"></i> Lập Hóa Đơn Điện Nước Mới';
        submitInvBtnText.textContent = 'Xuất Hóa Đơn & Tạo mã VietQR';
        cancelInvEditBtn.hidden = true;
        selectedBilledTicketIds.clear();
        appliedTicketSurchargeTotal = 0;
        lastContractIdForTickets = 0;
        if (addChargesInput) addChargesInput.value = '0';
        onContractChanged();
    }

    if (cancelInvEditBtn) {
        cancelInvEditBtn.addEventListener('click', () => {
            resetInvoiceForm();
            showToast('Đã hủy chế độ chỉnh sửa hóa đơn.');
        });
    }

    if (invoiceForm) {
        invoiceForm.addEventListener('submit', async e => {
            e.preventDefault();
            const contractID = Number(invContractSelect.value) || 0;
            const billingMonth = invBillingMonth.value;
            const oldElectricity = Number(oldElecInput.value) || 0;
            const newElectricity = Number(newElecInput.value) || 0;
            const electricityPrice = Number(elecPriceInput.value) || 0;
            const oldWater = Number(oldWaterInput.value) || 0;
            const newWater = Number(newWaterInput.value) || 0;
            const waterPrice = Number(waterPriceInput.value) || 0;
            const additionalCharges = Number(addChargesInput.value) || 0;

            if (!contractID) {
                showToast('Vui lòng chọn Hợp đồng / Phòng đang thuê!');
                return;
            }
            if (newElectricity < oldElectricity) {
                showToast('Chỉ số điện mới phải lớn hơn hoặc bằng chỉ số điện cũ!');
                newElecInput.focus();
                return;
            }
            if (newWater < oldWater) {
                showToast('Chỉ số nước mới phải lớn hơn hoặc bằng chỉ số nước cũ!');
                newWaterInput.focus();
                return;
            }
            if (!editingInvoiceId.value && appliedTicketSurchargeTotal > 0 && additionalCharges < appliedTicketSurchargeTotal) {
                addChargesInput.value = String(appliedTicketSurchargeTotal);
                recalcLiveTotal();
                showToast(`Phụ phí không thể thấp hơn tiền sự cố đang chọn (${formatVnd(appliedTicketSurchargeTotal)}). Hãy bỏ dấu tích sự cố nếu không gộp kỳ này!`);
                addChargesInput.focus();
                return;
            }

            if (submitInvBtn) submitInvBtn.disabled = true;

            try {
                const res = await fetch(`${INVOICES_API}?action=create_or_update`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: currentUser.userID,
                        invoiceID: Number(editingInvoiceId.value) || 0,
                        contractID,
                        billingMonth,
                        oldElectricity,
                        newElectricity,
                        electricityPrice,
                        oldWater,
                        newWater,
                        waterPrice,
                        additionalCharges,
                        billedTicketIds: editingInvoiceId.value ? [] : Array.from(selectedBilledTicketIds)
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể lưu hóa đơn.');
                    return;
                }

                resetInvoiceForm();
                await loadActiveContracts();
                await loadAllInvoices(false);
                showToast(data.message);
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi xuất hóa đơn.');
            } finally {
                if (submitInvBtn) submitInvBtn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       3. TẢI & HIỂN THỊ DANH SÁCH HÓA ĐƠN (CHỦ TRỌ & NGƯỜI THUÊ)
       ========================================================================== */
    async function loadAllInvoices(isBackgroundPoll = false) {
        try {
            const res = await fetch(`${INVOICES_API}?action=my_invoices&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const lList = Array.isArray(data.landlordInvoices) ? data.landlordInvoices : [];
            const tList = Array.isArray(data.tenantInvoices) ? data.tenantInvoices : [];
            const newSig = JSON.stringify({ lList, tList });

            if (isBackgroundPoll && newSig === lastInvoicesSig) return;

            if (isBackgroundPoll && lastInvoicesSig !== '') {
                const prevPaid = landlordInvoicesCache.filter(i => i.status === 'paid').length;
                const nextPaid = lList.filter(i => i.status === 'paid').length;
                if (nextPaid > prevPaid) {
                    showToast('Có hóa đơn vừa được thanh toán thành công qua VietQR!');
                } else {
                    showToast('Danh sách hóa đơn vừa được tự động cập nhật.');
                }
            }

            landlordInvoicesCache = lList;
            tenantInvoicesCache = tList;
            lastInvoicesSig = newSig;

            renderStats();
            renderLandlordInvoices();
            renderTenantInvoices();
            if (!isBackgroundPoll && !editingInvoiceId.value && invContractSelect && invContractSelect.value) {
                onContractChanged();
            }
        } catch (e) {}
    }

    function renderStats() {
        const primary = isLandlordOrAdmin ? landlordInvoicesCache : tenantInvoicesCache;
        const unpaidArr = primary.filter(i => i.status !== 'paid');
        const paidArr = primary.filter(i => i.status === 'paid');

        const unpaidSum = unpaidArr.reduce((acc, i) => acc + (Number(i.totalAmount) || 0), 0);
        const paidSum = paidArr.reduce((acc, i) => acc + (Number(i.totalAmount) || 0), 0);

        if (statUnpaidCount) statUnpaidCount.textContent = unpaidArr.length;
        if (statPaidCount) statPaidCount.textContent = paidArr.length;
        if (statUnpaidSum) statUnpaidSum.textContent = formatVnd(unpaidSum);
        if (statPaidSum) statPaidSum.textContent = formatVnd(paidSum);

        if (badgeLandlordInvCount) badgeLandlordInvCount.textContent = landlordInvoicesCache.length;
        if (badgeTenantUnpaidCount) badgeTenantUnpaidCount.textContent = tenantInvoicesCache.filter(i => i.status !== 'paid').length;
    }

    function buildInvoiceCardHtml(inv, perspective) {
        const isPaid = inv.status === 'paid';
        const isCash = inv.paymentMethod === 'cash' || String(inv.transactionCode || '').startsWith('CASH-');
        const statusChip = isPaid
            ? isCash
                ? '<span class="inv-status-chip paid" style="background:rgba(16,185,129,0.16); color:#047857;"><i class="fa-solid fa-money-bill-wave"></i> Đã thu tiền mặt</span>'
                : '<span class="inv-status-chip paid"><i class="fa-solid fa-circle-check"></i> Đã thanh toán (Thu hộ SePay)</span>'
            : '<span class="inv-status-chip unpaid"><i class="fa-solid fa-clock"></i> Chưa thanh toán</span>';

        const txList = Array.isArray(inv.transactions) ? inv.transactions : [];
        const txHistoryHtml =
            txList.length > 0
                ? `<div class="ic-tx-bar" style="flex-direction:column; align-items:stretch; gap:6px;">
                        ${txList
                            .map(tx => {
                                const stOk = tx.status === 'success';
                                const stBadge = stOk
                                    ? `<span style="color:#059669; font-weight:800;"><i class="fa-solid fa-circle-check"></i> Thành công</span>`
                                    : `<span style="color:#d97706; font-weight:800;"><i class="fa-solid fa-triangle-exclamation"></i> Chuyển thiếu</span>`;
                                return `<div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; font-size:0.8rem;">
                                    <span><i class="fa-solid fa-receipt"></i> <strong>${tx.gateway}</strong> · Mã GD: <code>${tx.transactionCode}</code> · <strong>${formatVnd(tx.transferAmount)}</strong></span>
                                    <span>${stBadge} · <small>${tx.createdAt}</small></span>
                                </div>`;
                            })
                            .join('')}
                   </div>`
                : isPaid
                ? `<div class="ic-tx-bar">
                        <span><i class="fa-solid fa-receipt"></i> Mã giao dịch đối soát: <strong>${inv.transactionCode || '—'}</strong></span>
                        <span><i class="fa-regular fa-clock"></i> Thanh toán lúc: <strong>${inv.paidAt || '—'}</strong></span>
                   </div>`
                : '';

        let actionBtns = `
            <button type="button" class="btn-i-act momo" data-open-momo="${inv.invoiceID}" data-persp="${perspective}">
                <i class="fa-solid fa-qrcode"></i> ${isPaid ? 'Xem QR & Đối soát' : perspective === 'tenant' ? 'Thanh toán VietQR' : 'Xem mã VietQR'}
            </button>
            <button type="button" class="btn-i-act print" data-print-inv="${inv.invoiceID}" data-persp="${perspective}">
                <i class="fa-solid fa-print"></i> In / PDF
            </button>
        `;

        if (perspective === 'landlord' && !isPaid && !isAdminSupervisor) {
            actionBtns += `
                <button type="button" class="btn-i-act edit" style="background:rgba(16,185,129,0.14); color:#059669; border:1px solid rgba(16,185,129,0.35);" data-confirm-paid="${inv.invoiceID}" title="Xác nhận người thuê đã đóng tiền mặt trực tiếp">
                    <i class="fa-solid fa-money-bill-wave"></i> Thu tiền mặt
                </button>
                <button type="button" class="btn-i-act edit" data-edit-inv="${inv.invoiceID}">
                    <i class="fa-solid fa-pen-to-square"></i> Sửa
                </button>
                <button type="button" class="btn-i-act del" data-del-inv="${inv.invoiceID}">
                    <i class="fa-solid fa-trash-can"></i> Xóa
                </button>
            `;
        }

        const personMeta =
            perspective === 'landlord'
                ? `Người thuê: <strong>${inv.tenantName}</strong> (${inv.tenantPhone || inv.tenantEmail})`
                : `Chủ trọ: <strong>${inv.landlordName}</strong> (${inv.landlordPhone || inv.landlordEmail})`;

        const linkedTicketsHtml =
            Array.isArray(inv.linkedTickets) && inv.linkedTickets.length > 0
                ? `<div class="ic-linked-tickets">
                        <i class="fa-solid fa-screwdriver-wrench"></i>
                        <strong>Phụ phí gồm sửa chữa sự cố:</strong>
                        ${inv.linkedTickets
                            .map(
                                tk =>
                                    `Phiếu #${tk.ticketID} (${tk.title} — ${tk.tenantSharePercent}% = <strong>${formatVnd(tk.tenantCostAmount)}</strong>)`
                            )
                            .join(' · ')}
                   </div>`
                : '';

        return `
            <article class="invoice-card">
                <div class="ic-header">
                    <div>
                        <h3>Hóa đơn #${inv.invoiceID} — Tháng ${inv.billingMonth} · ${inv.roomName} (${inv.motelName})</h3>
                        <p>${personMeta}</p>
                    </div>
                    ${statusChip}
                </div>

                <div class="ic-breakdown-grid">
                    <div class="ic-item">
                        <span>Tiền phòng</span>
                        <strong>${formatVnd(inv.rentPrice)}</strong>
                    </div>
                    <div class="ic-item">
                        <span>Điện (${inv.oldElectricity} → ${inv.newElectricity} = ${inv.elecUsage} kWh)</span>
                        <strong>${formatVnd(inv.elecTotal)}</strong>
                    </div>
                    <div class="ic-item">
                        <span>Nước (${inv.oldWater} → ${inv.newWater} = ${inv.waterUsage} m³)</span>
                        <strong>${formatVnd(inv.waterTotal)}</strong>
                    </div>
                    <div class="ic-item">
                        <span>Phụ phí khác</span>
                        <strong>${formatVnd(inv.additionalCharges)}</strong>
                    </div>
                    <div class="ic-item">
                        <span>TỔNG CỘNG</span>
                        <strong class="total">${formatVnd(inv.totalAmount)}</strong>
                    </div>
                </div>

                ${linkedTicketsHtml}
                ${txHistoryHtml}

                <div class="ic-footer">
                    <span style="font-size:0.78rem; color:var(--text-muted);">Hợp đồng #${inv.contractID} · Kỳ đóng ${inv.paymentCycle} tháng/lần</span>
                    <div class="ic-actions">${actionBtns}</div>
                </div>
            </article>
        `;
    }

    function bindInvoiceActions(container, list) {
        if (!container) return;
        container.querySelectorAll('[data-open-momo]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(i => i.invoiceID === Number(btn.dataset.openMomo));
                if (found) openMomoQrModal(found);
            });
        });

        container.querySelectorAll('[data-print-inv]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(i => i.invoiceID === Number(btn.dataset.printInv));
                if (found) openPrintInvoiceModal(found);
            });
        });

        container.querySelectorAll('[data-confirm-paid]').forEach(btn => {
            btn.addEventListener('click', () => confirmManualPayment(Number(btn.dataset.confirmPaid)));
        });

        container.querySelectorAll('[data-edit-inv]').forEach(btn => {
            btn.addEventListener('click', () => startEditInvoice(Number(btn.dataset.editInv)));
        });

        container.querySelectorAll('[data-del-inv]').forEach(btn => {
            btn.addEventListener('click', () => deleteInvoice(Number(btn.dataset.delInv)));
        });
    }

    function renderLandlordInvoices() {
        if (!landlordInvoicesList) return;
        if (landlordInvListCount) landlordInvListCount.textContent = `(${landlordInvoicesCache.length})`;

        const filtered =
            landlordFilterSt === 'all'
                ? landlordInvoicesCache
                : landlordInvoicesCache.filter(i => i.status === landlordFilterSt);

        if (filtered.length === 0) {
            landlordInvoicesList.innerHTML = `
                <div class="empty-inv-box">
                    <i class="fa-solid fa-file-invoice-dollar"></i>
                    <h4>Chưa có hóa đơn nào trong danh mục này</h4>
                    <p>Hãy chọn hợp đồng đang hiệu lực ở biểu mẫu bên trái, nhập chỉ số điện nước mới để xuất hóa đơn kèm mã VietQR.</p>
                </div>
            `;
            return;
        }

        landlordInvoicesList.innerHTML = filtered.map(i => buildInvoiceCardHtml(i, 'landlord')).join('');
        bindInvoiceActions(landlordInvoicesList, landlordInvoicesCache);
    }

    function renderTenantInvoices() {
        if (!tenantInvoicesList) return;
        if (tenantInvListCount) tenantInvListCount.textContent = `(${tenantInvoicesCache.length})`;

        const filtered =
            tenantFilterSt === 'all'
                ? tenantInvoicesCache
                : tenantInvoicesCache.filter(i => i.status === tenantFilterSt);

        if (filtered.length === 0) {
            tenantInvoicesList.innerHTML = `
                <div class="empty-inv-box">
                    <i class="fa-solid fa-qrcode"></i>
                    <h4>Bạn chưa có hóa đơn nào</h4>
                    <p>Khi Chủ trọ chốt chỉ số điện nước hàng tháng cho phòng bạn đang thuê, hóa đơn kèm mã VietQR sẽ hiện tại đây.</p>
                </div>
            `;
            return;
        }

        tenantInvoicesList.innerHTML = filtered.map(i => buildInvoiceCardHtml(i, 'tenant')).join('');
        bindInvoiceActions(tenantInvoicesList, tenantInvoicesCache);
    }

    if (landlordInvFilter) {
        landlordInvFilter.querySelectorAll('.sf-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                landlordInvFilter.querySelectorAll('.sf-pill').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                landlordFilterSt = btn.dataset.st;
                renderLandlordInvoices();
            });
        });
    }

    if (tenantInvFilter) {
        tenantInvFilter.querySelectorAll('.sf-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                tenantInvFilter.querySelectorAll('.sf-pill').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                tenantFilterSt = btn.dataset.st;
                renderTenantInvoices();
            });
        });
    }

    function startEditInvoice(invoiceID) {
        const inv = landlordInvoicesCache.find(i => i.invoiceID === invoiceID);
        if (!inv) return;

        editingInvoiceId.value = String(inv.invoiceID);
        invContractSelect.value = String(inv.contractID);
        invContractSelect.disabled = true;
        invBillingMonth.value = inv.billingMonth;
        oldElecInput.value = String(inv.oldElectricity);
        newElecInput.value = String(inv.newElectricity);
        elecPriceInput.value = String(Math.round(inv.electricityPrice));
        oldWaterInput.value = String(inv.oldWater);
        newWaterInput.value = String(inv.newWater);
        waterPriceInput.value = String(Math.round(inv.waterPrice));
        addChargesInput.value = String(Math.round(inv.additionalCharges));

        invFormHeading.innerHTML = `<i class="fa-solid fa-pen-to-square"></i> Chỉnh Sửa Hóa Đơn #${inv.invoiceID}`;
        submitInvBtnText.textContent = 'Cập Nhật Hóa Đơn & Làm Mới QR';
        cancelInvEditBtn.hidden = false;
        recalcLiveTotal();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    const cashCollectModal = document.getElementById('cashCollectModal');
    const closeCashModalBtn = document.getElementById('closeCashModalBtn');
    const cancelCashModalBtn = document.getElementById('cancelCashModalBtn');
    const cashModalSummary = document.getElementById('cashModalSummary');
    const cashCollectNoteInput = document.getElementById('cashCollectNoteInput');
    const confirmCashCollectBtn = document.getElementById('confirmCashCollectBtn');
    let pendingCashInvoiceId = 0;

    function closeCashModal() {
        pendingCashInvoiceId = 0;
        if (cashCollectModal) cashCollectModal.hidden = true;
    }

    if (closeCashModalBtn) closeCashModalBtn.addEventListener('click', closeCashModal);
    if (cancelCashModalBtn) cancelCashModalBtn.addEventListener('click', closeCashModal);
    if (cashCollectModal) {
        cashCollectModal.addEventListener('click', e => {
            if (e.target === cashCollectModal) closeCashModal();
        });
    }

    function confirmManualPayment(invoiceID) {
        const inv = landlordInvoicesCache.find(i => i.invoiceID === invoiceID);
        if (!inv) return;
        pendingCashInvoiceId = invoiceID;
        if (cashModalSummary) {
            cashModalSummary.innerHTML = `Xác nhận đã thu <strong>${formatVnd(inv.totalAmount)}</strong> tiền mặt cho <strong>Hóa đơn #${invoiceID}</strong> — ${inv.roomName} (Kỳ ${inv.billingMonth}, người thuê: <strong>${inv.tenantName}</strong>)?`;
        }
        if (cashCollectNoteInput) cashCollectNoteInput.value = '';
        if (cashCollectModal) cashCollectModal.hidden = false;
    }

    if (confirmCashCollectBtn) {
        confirmCashCollectBtn.addEventListener('click', async () => {
            if (!pendingCashInvoiceId) return;
            confirmCashCollectBtn.disabled = true;
            try {
                const res = await fetch(`${INVOICES_API}?action=pay_momo`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        invoiceID: pendingCashInvoiceId,
                        userID: currentUser.userID,
                        gateway: 'Tiền mặt (Chủ trọ thu trực tiếp)',
                        transferNote: cashCollectNoteInput ? cashCollectNoteInput.value.trim() : ''
                    })
                });
                const data = await res.json();
                closeCashModal();
                showToast(data.message || 'Đã xác nhận thu tiền mặt hóa đơn.');
                await loadAllInvoices(false);
            } catch (e) {
                showToast('Lỗi kết nối khi xác nhận thu tiền mặt.');
            } finally {
                confirmCashCollectBtn.disabled = false;
            }
        });
    }

    async function loadLandlordPayoutHistory() {
        if (!isLandlordOrAdmin) return;
        const listEl = document.getElementById('landlordPayoutsList');
        const countEl = document.getElementById('landlordPayoutCount');
        if (!listEl) return;
        try {
            const res = await fetch(`../../../Backend/api/payouts.php?action=my_payouts&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success || !Array.isArray(data.payouts)) return;

            const payouts = data.payouts;
            if (countEl) countEl.textContent = `(${payouts.length})`;

            if (payouts.length === 0) {
                listEl.innerHTML = `
                    <div class="empty-inv-box" style="padding:20px;">
                        <i class="fa-solid fa-money-bill-transfer" style="font-size:1.5rem;"></i>
                        <p style="margin:6px 0 0;">Chưa có đợt chi trả Payout nào từ SecondHome. Khi người thuê thanh toán qua mã QR thu hộ SePay, Quản trị viên sẽ đối soát và chuyển về tài khoản ngân hàng của bạn.</p>
                    </div>
                `;
                return;
            }

            listEl.innerHTML = payouts
                .map(p => {
                    const receiptLink = p.receiptImage
                        ? `<a href="../../../../${p.receiptImage}" target="_blank" rel="noopener" class="btn-i-act print" style="text-decoration:none;"><i class="fa-regular fa-image"></i> Xem ảnh Bill chuyển khoản</a>`
                        : '';
                    return `
                        <article class="invoice-card" style="border-left:4px solid #059669;">
                            <div class="ic-header">
                                <div>
                                    <h3>Đợt chi trả #${p.payoutID} — Kỳ ${p.billingMonth} (${p.invoiceCount} hóa đơn thu hộ)</h3>
                                    <p>Nhận về: <strong>${p.bankCode}</strong> · STK: <code>${p.accountNumber}</code> (${p.accountName || '—'})</p>
                                </div>
                                <span class="inv-status-chip paid"><i class="fa-solid fa-circle-check"></i> Đã nhận tiền</span>
                            </div>
                            <div class="ic-breakdown-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));">
                                <div class="ic-item">
                                    <span>Tổng tiền thu hộ</span>
                                    <strong>${formatVnd(p.grossAmount)}</strong>
                                </div>
                                <div class="ic-item">
                                    <span>Phí dịch vụ sàn (${Number(p.feePercent || 0)}%)</span>
                                    <strong>-${formatVnd(p.feeAmount)}</strong>
                                </div>
                                <div class="ic-item">
                                    <span>THỰC NHẬN</span>
                                    <strong class="total" style="color:#059669;">${formatVnd(p.netAmount)}</strong>
                                </div>
                            </div>
                            <div class="ic-tx-bar">
                                <span><i class="fa-solid fa-receipt"></i> Mã đối soát: <strong>${p.transferRef || '—'}</strong>${p.note ? ` · Ghi chú: ${p.note}` : ''}</span>
                                <span><i class="fa-regular fa-clock"></i> Chuyển lúc: <strong>${p.paidAt || '—'}</strong></span>
                            </div>
                            ${receiptLink ? `<div class="ic-footer"><span>Hóa đơn gồm: ${(p.invoiceIds || []).map(id => '#' + id).join(', ')}</span><div class="ic-actions">${receiptLink}</div></div>` : ''}
                        </article>
                    `;
                })
                .join('');
        } catch (e) {}
    }

    async function deleteInvoice(invoiceID) {
        if (!confirm(`Bạn có chắc muốn xóa Hóa đơn #${invoiceID}?`)) return;
        try {
            const res = await fetch(`${INVOICES_API}?action=delete`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ invoiceID, userID: currentUser.userID })
            });
            const data = await res.json();
            showToast(data.message || 'Đã xóa hóa đơn.');
            await loadAllInvoices(false);
        } catch (e) {
            showToast('Lỗi kết nối khi xóa hóa đơn.');
        }
    }

    /* ==========================================================================
       4. MODAL QUÉT MÃ QR MOMO & TỰ ĐỘNG PHÁT HIỆN THANH TOÁN (KHÔNG CẦN BẤM ĐÃ CHUYỂN)
       ========================================================================== */
    let momoStatusPollTimer = null;

    function stopMomoStatusPolling() {
        if (momoStatusPollTimer) {
            clearInterval(momoStatusPollTimer);
            momoStatusPollTimer = null;
        }
    }

    function closeMomoModal() {
        stopMomoStatusPolling();
        if (momoQrModal) momoQrModal.hidden = true;
    }

    async function openMomoQrModal(inv) {
        if (!momoQrModal) return;
        stopMomoStatusPolling();
        currentMomoInvoiceId = inv.invoiceID;

        if (momoModalSubtitle) momoModalSubtitle.textContent = `Hóa đơn #${inv.invoiceID} · Tháng ${inv.billingMonth} · ${inv.roomName}`;
        if (momoQrImg) momoQrImg.src = inv.qrMomoUrl;
        if (momoTotalAmount) momoTotalAmount.textContent = formatVnd(inv.totalAmount);

        if (momoDetailsBox) {
            momoDetailsBox.innerHTML = `
                <div><strong>Người nhận (Ví MoMo Chủ trọ):</strong> ${inv.landlordName} — <code>${inv.landlordPhone || '0962019517'}</code></div>
                <div><strong>Nội dung chuyển khoản:</strong> <code>SecondHome HD${inv.invoiceID} T${inv.billingMonth}</code></div>
                <hr style="border:none; border-top:1px dashed #cbd5e1; margin:8px 0;">
                <div>Tiền phòng: <strong>${formatVnd(inv.rentPrice)}</strong></div>
                <div>Tiền điện (${inv.elecUsage} kWh × ${formatVnd(inv.electricityPrice)}): <strong>${formatVnd(inv.elecTotal)}</strong></div>
                <div>Tiền nước (${inv.waterUsage} m³ × ${formatVnd(inv.waterPrice)}): <strong>${formatVnd(inv.waterTotal)}</strong></div>
                <div>Phụ phí khác: <strong>${formatVnd(inv.additionalCharges)}</strong></div>
            `;
        }

        const isPaid = inv.status === 'paid';
        if (momoPayActionsRow) momoPayActionsRow.hidden = isPaid;
        if (momoWaitingPill) momoWaitingPill.hidden = isPaid;
        if (momoAlreadyPaidBanner) momoAlreadyPaidBanner.hidden = !isPaid;
        if (isPaid && momoPaidTxInfo) {
            momoPaidTxInfo.textContent = `Mã GD: ${inv.transactionCode || '—'} · Lúc: ${inv.paidAt || '—'}`;
        }

        momoQrModal.hidden = false;

        // Lấy phiên QR quét được bằng Camera điện thoại (trỏ về Ví MoMo Demo trên IP LAN)
        try {
            const res = await fetch(`${MOMO_GW_API}?action=get_qr_session&invoiceID=${inv.invoiceID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const sess = await res.json();
            if (res.ok && sess.success) {
                if (momoQrImg && sess.qrImageUrl) momoQrImg.src = sess.qrImageUrl;
                if (openDemoWalletTabBtn && sess.localDemoUrl) {
                    openDemoWalletTabBtn.href = sess.localDemoUrl;
                }
                if (sess.isSepayRealQr && momoDetailsBox) {
                    const scanTipEl = momoQrModal.querySelector('.momo-scan-tip');
                    if (scanTipEl) {
                        scanTipEl.innerHTML = `<i class="fa-solid fa-shield-check" style="color:#059669;"></i> Quét bằng <strong>App MoMo thật hoặc App Ngân hàng</strong> — Tài khoản thu hộ tự động SecondHome sẽ xác nhận sau 2–5 giây!`;
                    }
                    const txLogs = Array.isArray(inv.transactions) && inv.transactions.length > 0
                        ? `<hr style="border:none; border-top:1px dashed #cbd5e1; margin:8px 0;">
                           <div><strong>Lịch sử giao dịch đối soát (${inv.transactions.length}):</strong></div>` +
                          inv.transactions
                              .map(
                                  t =>
                                      `<div style="font-size:0.78rem; margin-top:3px;">• <strong>${t.gateway}</strong> — <code>${t.transactionCode}</code> (${formatVnd(t.transferAmount)}) · ${t.createdAt}</div>`
                              )
                              .join('')
                        : '';
                    momoDetailsBox.innerHTML = `
                        <div><strong>Cổng thu hộ tự động SecondHome:</strong> <strong>${sess.sepayBankCode}</strong> — STK: <code>${sess.sepayAccountNo}</code> (${sess.sepayAccountName || 'SECONDHOME PAY'})</div>
                        <div><strong>Chủ trọ thụ hưởng đối soát:</strong> ${inv.landlordName} (${inv.landlordPhone || '—'})</div>
                        <div><strong>Nội dung CK bắt buộc:</strong> <code style="color:#0C5776; font-weight:800;">${sess.transferContent}</code></div>
                        <hr style="border:none; border-top:1px dashed #cbd5e1; margin:8px 0;">
                        <div>Tiền phòng: <strong>${formatVnd(inv.rentPrice)}</strong></div>
                        <div>Tiền điện (${inv.elecUsage} kWh × ${formatVnd(inv.electricityPrice)}): <strong>${formatVnd(inv.elecTotal)}</strong></div>
                        <div>Tiền nước (${inv.waterUsage} m³ × ${formatVnd(inv.waterPrice)}): <strong>${formatVnd(inv.waterTotal)}</strong></div>
                        <div>Phụ phí khác: <strong>${formatVnd(inv.additionalCharges)}</strong></div>
                        ${txLogs}
                    `;
                }
            }
        } catch (e) {}

        // Nếu chưa thanh toán -> Tự động lắng nghe trạng thái mỗi 2 giây!
        if (!isPaid) {
            momoStatusPollTimer = setInterval(async () => {
                if (!momoQrModal || momoQrModal.hidden) {
                    stopMomoStatusPolling();
                    return;
                }
                try {
                    const chk = await fetch(`${MOMO_GW_API}?action=check_status&invoiceID=${inv.invoiceID}`, {
                        credentials: 'same-origin',
                        cache: 'no-store'
                    });
                    const st = await chk.json();
                    if (chk.ok && st.success && st.paid) {
                        stopMomoStatusPolling();
                        if (momoWaitingPill) momoWaitingPill.hidden = true;
                        if (momoPayActionsRow) momoPayActionsRow.hidden = true;
                        if (momoAlreadyPaidBanner) momoAlreadyPaidBanner.hidden = false;
                        if (momoPaidTxInfo) {
                            momoPaidTxInfo.textContent = `Mã GD: ${st.transactionCode || '—'} · Lúc: ${st.paidAt || 'Vừa xong'}`;
                        }
                        showToast(`Thanh toán tự động thành công! Mã GD: ${st.transactionCode}`);
                        await loadAllInvoices(false);
                    }
                } catch (e) {}
            }, 2000);
        }
    }

    if (closeMomoModalBtn) closeMomoModalBtn.addEventListener('click', closeMomoModal);
    if (momoQrModal) {
        momoQrModal.addEventListener('click', e => {
            if (e.target === momoQrModal) closeMomoModal();
        });
    }

    // Thông báo khi vừa thanh toán thành công từ cổng thanh toán redirect trở về (nếu có)
    if (urlParams.get('momo_paid') === '1') {
        const tx = urlParams.get('tx') || '';
        showToast(`Thanh toán tự động thành công!${tx ? ' Mã GD: ' + tx : ''}`);
        window.history.replaceState({}, document.title, window.location.pathname);
    } else if (urlParams.get('momo_paid') === '0') {
        showToast(urlParams.get('msg') || 'Giao dịch chưa hoàn tất.');
        window.history.replaceState({}, document.title, window.location.pathname);
    }

    /* ==========================================================================
       5. XEM & IN HÓA ĐƠN CHUẨN A4
       ========================================================================== */
    function buildA4InvoiceHtml(inv) {
        const paidBadge =
            inv.status === 'paid'
                ? `<span style="background:#d1fae5; color:#047857; padding:4px 12px; border-radius:999px; font-weight:800; font-size:0.8rem;">ĐÃ THANH TOÁN (MÃ GD: ${inv.transactionCode || '—'})</span>`
                : `<span style="background:#fef3c7; color:#b45309; padding:4px 12px; border-radius:999px; font-weight:800; font-size:0.8rem;">CHƯA THANH TOÁN</span>`;

        return `
            <div style="display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2px solid #0C5776; padding-bottom:14px; margin-bottom:16px;">
                <div>
                    <h2 style="color:#0C5776; margin:0; font-size:1.35rem;">PHIẾU BÁO TIỀN PHÒNG & ĐIỆN NƯỚC</h2>
                    <p style="color:var(--text-sub); font-size:0.84rem; margin-top:4px;">Hệ thống quản lý chuỗi nhà trọ SecondHome</p>
                </div>
                <div style="text-align:right;">
                    <div style="font-weight:800;">Mã HĐ: #${inv.invoiceID}</div>
                    <div style="font-size:0.84rem; color:var(--text-sub);">Kỳ tháng: <strong>${inv.billingMonth}</strong></div>
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:14px; font-size:0.86rem;">
                <div>
                    <div><strong>Khu trọ:</strong> ${inv.motelName}</div>
                    <div><strong>Phòng thuê:</strong> ${inv.roomName} (${inv.roomArea} m²)</div>
                    <div><strong>Địa chỉ:</strong> ${inv.motelAddress}</div>
                </div>
                <div>
                    <div><strong>Người thuê:</strong> ${inv.tenantName}</div>
                    <div><strong>SĐT Người thuê:</strong> ${inv.tenantPhone || '—'}</div>
                    <div><strong>Chủ trọ:</strong> ${inv.landlordName} (${inv.landlordPhone || '—'})</div>
                </div>
            </div>

            <table class="a4-inv-table">
                <thead>
                    <tr>
                        <th>Khoản mục</th>
                        <th>Chi tiết chỉ số / Đơn giá</th>
                        <th class="num">Thành tiền</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><strong>Tiền thuê phòng</strong></td>
                        <td>Theo Hợp đồng #${inv.contractID}</td>
                        <td class="num"><strong>${formatVnd(inv.rentPrice)}</strong></td>
                    </tr>
                    <tr>
                        <td><strong>Tiền điện</strong></td>
                        <td>${inv.oldElectricity} → ${inv.newElectricity} (${inv.elecUsage} kWh × ${formatVnd(inv.electricityPrice)})</td>
                        <td class="num"><strong>${formatVnd(inv.elecTotal)}</strong></td>
                    </tr>
                    <tr>
                        <td><strong>Tiền nước</strong></td>
                        <td>${inv.oldWater} → ${inv.newWater} (${inv.waterUsage} m³ × ${formatVnd(inv.waterPrice)})</td>
                        <td class="num"><strong>${formatVnd(inv.waterTotal)}</strong></td>
                    </tr>
                    <tr>
                        <td><strong>Phụ phí khác</strong></td>
                        <td>Wifi, rác, gửi xe, dịch vụ chung</td>
                        <td class="num"><strong>${formatVnd(inv.additionalCharges)}</strong></td>
                    </tr>
                    <tr style="background:#fdf2f8;">
                        <td colspan="2"><strong style="font-size:1rem; color:#0C5776;">TỔNG CỘNG PHẢI THANH TOÁN</strong></td>
                        <td class="num"><strong style="font-size:1.1rem; color:#0C5776;">${formatVnd(inv.totalAmount)}</strong></td>
                    </tr>
                </tbody>
            </table>

            <div style="display:flex; justify-content:space-between; align-items:center; gap:16px; margin-top:18px;">
                <div>
                    <div style="margin-bottom:8px;">${paidBadge}</div>
                    <p style="font-size:0.8rem; color:var(--text-sub);">Chủ trọ phụ trách: <strong>${inv.landlordName}</strong> (${inv.landlordPhone || '—'})</p>
                    <p style="font-size:0.8rem; color:var(--text-sub);">Nội dung CK: <code>SecondHome HD${inv.invoiceID} T${inv.billingMonth}</code></p>
                </div>
                <div style="text-align:center;">
                    <img src="${inv.qrMomoUrl}" alt="VietQR Thanh toán" style="width:125px; height:125px; border:1px solid #e2e8f0; border-radius:8px; padding:4px;">
                    <div style="font-size:0.72rem; font-weight:700; color:#0C5776;">Quét VietQR</div>
                </div>
            </div>
        `;
    }

    function openPrintInvoiceModal(inv) {
        if (!printInvoiceModal || !a4InvoiceSheet) return;
        const html = buildA4InvoiceHtml(inv);
        a4InvoiceSheet.innerHTML = html;
        if (printOnlySheet) printOnlySheet.innerHTML = `<div class="a4-invoice-sheet">${html}</div>`;
        printInvoiceModal.hidden = false;
    }

    if (closePrintModalBtn) closePrintModalBtn.addEventListener('click', () => (printInvoiceModal.hidden = true));
    if (printInvoiceModal) {
        printInvoiceModal.addEventListener('click', e => {
            if (e.target === printInvoiceModal) printInvoiceModal.hidden = true;
        });
    }
    if (triggerPrintInvoiceBtn) triggerPrintInvoiceBtn.addEventListener('click', () => window.print());

    /* ==========================================================================
       5B. CHỐT CHỈ SỐ ĐIỆN NƯỚC & LẬP HÓA ĐƠN HÀNG LOẠT (EXCEL-STYLE MODAL)
       ========================================================================== */
    async function loadMeterDraftsFromServer() {
        if (roleID !== 2) return;
        try {
            const res = await fetch(`${INVOICES_API}?action=get_meter_drafts`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (res.ok && data.success && data.drafts && typeof data.drafts === 'object') {
                meterDraftsStore = data.drafts;
                if (invContractSelect && invContractSelect.value && !editingInvoiceId.value) {
                    onContractChanged();
                }
            }
        } catch (e) {}
    }

    function populateBatchMotelDropdown() {
        if (!batchMotelFilterSelect) return;
        const prevVal = batchMotelFilterSelect.value || 'all';
        const motelMap = new Map();
        activeContracts.forEach(c => {
            const mid = Number(c.motelID) || 0;
            if (mid > 0 && !motelMap.has(mid)) {
                motelMap.set(mid, c.motelName || `Khu trọ #${mid}`);
            }
        });
        batchMotelFilterSelect.innerHTML =
            '<option value="all">Tất cả khu trọ của tôi</option>' +
            Array.from(motelMap.entries())
                .map(([mid, name]) => `<option value="${mid}">${name}</option>`)
                .join('');
        if (prevVal === 'all' || motelMap.has(Number(prevVal))) {
            batchMotelFilterSelect.value = prevVal;
        }
    }

    function computeBatchRowState(tr) {
        const rent = Number(tr.dataset.rent) || 0;
        const ticketMin = Number(tr.dataset.ticketMin) || 0;
        const oldE = Math.max(0, Number(tr.querySelector('.bm-old-e')?.value) || 0);
        const newE = Math.max(0, Number(tr.querySelector('.bm-new-e')?.value) || 0);
        const priceE = Math.max(0, Number(tr.querySelector('.bm-price-e')?.value) || 0);
        const oldW = Math.max(0, Number(tr.querySelector('.bm-old-w')?.value) || 0);
        const newW = Math.max(0, Number(tr.querySelector('.bm-new-w')?.value) || 0);
        const priceW = Math.max(0, Number(tr.querySelector('.bm-price-w')?.value) || 0);
        const addC = Math.max(0, Number(tr.querySelector('.bm-add-c')?.value) || 0);

        const errE = newE < oldE;
        const errW = newW < oldW;
        const errAdd = ticketMin > 0 && addC < ticketMin;
        const invalid = errE || errW || errAdd;

        tr.classList.toggle('is-invalid', invalid);
        const newEEl = tr.querySelector('.bm-new-e');
        const newWEl = tr.querySelector('.bm-new-w');
        const addCEl = tr.querySelector('.bm-add-c');
        if (newEEl) newEEl.classList.toggle('input-err', errE);
        if (newWEl) newWEl.classList.toggle('input-err', errW);
        if (addCEl) addCEl.classList.toggle('input-err', errAdd);

        const usedE = Math.max(0, newE - oldE);
        const usedW = Math.max(0, newW - oldW);
        const elecCost = usedE * priceE;
        const waterCost = usedW * priceW;
        const grand = rent + elecCost + waterCost + addC;

        const eLine = tr.querySelector('.bm-e-usage');
        if (eLine) {
            eLine.classList.toggle('is-err', errE);
            eLine.textContent = errE ? '⚠ Số mới < số cũ!' : `= ${usedE} kWh (${formatVnd(elecCost)})`;
        }
        const wLine = tr.querySelector('.bm-w-usage');
        if (wLine) {
            wLine.classList.toggle('is-err', errW);
            wLine.textContent = errW ? '⚠ Số mới < số cũ!' : `= ${usedW} m³ (${formatVnd(waterCost)})`;
        }
        const totEl = tr.querySelector('.bm-total-amount');
        if (totEl) totEl.textContent = formatVnd(grand);

        return {
            contractID: Number(tr.dataset.cid),
            oldElectricity: oldE,
            newElectricity: newE,
            electricityPrice: priceE,
            oldWater: oldW,
            newWater: newW,
            waterPrice: priceW,
            additionalCharges: addC,
            billedTicketIds: (tr.dataset.ticketIds || '')
                .split(',')
                .map(Number)
                .filter(n => n > 0),
            grandTotal: grand,
            invalid
        };
    }

    function updateBatchFooterSummary() {
        if (!batchMeterTableBody) return;
        const rows = Array.from(batchMeterTableBody.querySelectorAll('tr[data-cid]'));
        let selCount = 0;
        let sumTotal = 0;
        let invalidSel = 0;

        rows.forEach(tr => {
            const chk = tr.querySelector('.bm-row-check');
            if (chk && chk.checked && !chk.disabled) {
                const st = computeBatchRowState(tr);
                selCount++;
                sumTotal += st.grandTotal;
                if (st.invalid) invalidSel++;
            }
        });

        if (batchSelectedCountText) batchSelectedCountText.textContent = String(selCount);
        if (batchSummaryText) {
            if (selCount === 0) {
                batchSummaryText.innerHTML = 'Tích chọn các phòng cần xuất hóa đơn hoặc bấm <strong>Lưu chỉ số tạm</strong>.';
            } else {
                const warnPart =
                    invalidSel > 0
                        ? ` · <span style="color:#DC2626;">⚠ Có ${invalidSel} phòng nhập sai chỉ số!</span>`
                        : '';
                batchSummaryText.innerHTML = `Đang chọn <strong>${selCount} phòng</strong> · Tổng thu dự kiến: <strong style="color:#0C5776;">${formatVnd(sumTotal)}</strong>${warnPart}`;
            }
        }
        if (submitBatchInvoicesBtn) {
            submitBatchInvoicesBtn.disabled = selCount === 0 || invalidSel > 0;
        }
    }

    function renderBatchMeterTable() {
        if (!batchMeterTableBody) return;
        const selectedMotelId = batchMotelFilterSelect ? batchMotelFilterSelect.value : 'all';
        const billingMonth = (batchBillingMonthInput && batchBillingMonthInput.value.trim()) || new Date().toISOString().slice(0, 7);

        const filteredContracts = activeContracts.filter(c => {
            if (selectedMotelId !== 'all' && String(c.motelID) !== String(selectedMotelId)) return false;
            return true;
        });

        if (filteredContracts.length === 0) {
            batchMeterTableBody.innerHTML = `
                <tr>
                    <td colspan="6" style="text-align:center; padding:32px; color:var(--text-muted);">
                        Chưa có hợp đồng hiệu lực nào thuộc khu trọ này để chốt chỉ số.
                    </td>
                </tr>
            `;
            updateBatchFooterSummary();
            return;
        }

        const monthDrafts = (meterDraftsStore && meterDraftsStore[billingMonth]) || {};

        batchMeterTableBody.innerHTML = filteredContracts
            .map(c => {
                const cid = Number(c.contractID);
                const cInvoices = landlordInvoicesCache.filter(inv => Number(inv.contractID) === cid);
                const existingSameMonth = cInvoices.find(inv => String(inv.billingMonth || '') === billingMonth);

                const prevInvs = cInvoices
                    .filter(inv => String(inv.billingMonth || '') < billingMonth)
                    .sort((a, b) => String(b.billingMonth || '').localeCompare(String(a.billingMonth || '')) || (Number(b.invoiceID) - Number(a.invoiceID)));
                const prevInv = prevInvs[0] || null;

                let oldE = prevInv ? Number(prevInv.newElectricity) || 0 : Number(c.lastElectricity) || 0;
                let oldW = prevInv ? Number(prevInv.newWater) || 0 : Number(c.lastWater) || 0;
                let newE = oldE;
                let newW = oldW;
                let priceE = Math.round(prevInv ? Number(prevInv.electricityPrice) || 3500 : Number(c.lastElecPrice) || 3500);
                let priceW = Math.round(prevInv ? Number(prevInv.waterPrice) || 15000 : Number(c.lastWaterPrice) || 15000);

                const unbilledTks = Array.isArray(c.unbilledTickets) ? c.unbilledTickets : [];
                const ticketSum = unbilledTks.reduce((acc, tk) => acc + (Number(tk.tenantCostAmount) || 0), 0);
                const ticketIdsStr = unbilledTks.map(tk => tk.ticketID).join(',');
                let addC = ticketSum;

                const draft = monthDrafts[String(cid)] || null;
                if (existingSameMonth) {
                    oldE = Number(existingSameMonth.oldElectricity) || 0;
                    newE = Number(existingSameMonth.newElectricity) || 0;
                    priceE = Math.round(Number(existingSameMonth.electricityPrice) || priceE);
                    oldW = Number(existingSameMonth.oldWater) || 0;
                    newW = Number(existingSameMonth.newWater) || 0;
                    priceW = Math.round(Number(existingSameMonth.waterPrice) || priceW);
                    addC = Math.round(Number(existingSameMonth.additionalCharges) || 0);
                } else if (draft) {
                    oldE = Number(draft.oldElectricity) ?? oldE;
                    newE = Number(draft.newElectricity) ?? oldE;
                    priceE = Math.round(Number(draft.electricityPrice) || priceE);
                    oldW = Number(draft.oldWater) ?? oldW;
                    newW = Number(draft.newWater) ?? oldW;
                    priceW = Math.round(Number(draft.waterPrice) || priceW);
                    addC = Math.max(ticketSum, Math.round(Number(draft.additionalCharges) || 0));
                }

                const isDone = Boolean(existingSameMonth);
                const disAttr = isDone ? 'disabled' : '';
                const statusPill = isDone
                    ? `<span class="bm-pill is-done"><i class="fa-solid fa-circle-check"></i> Đã xuất HĐ #${existingSameMonth.invoiceID}</span>`
                    : draft
                    ? `<span class="bm-pill is-draft"><i class="fa-solid fa-floppy-disk"></i> Đã lưu số tạm</span>`
                    : '';
                const ticketPill =
                    !isDone && ticketSum > 0
                        ? `<span class="bm-pill is-ticket" title="Gồm ${unbilledTks.length} sự cố sửa chữa chưa thu"><i class="fa-solid fa-wrench"></i> Gộp sự cố +${formatVnd(ticketSum)}</span>`
                        : '';

                return `
                    <tr data-cid="${cid}" data-rent="${Number(c.rentPrice) || 0}" data-ticket-min="${isDone ? 0 : ticketSum}" data-ticket-ids="${isDone ? '' : ticketIdsStr}" class="${isDone ? 'is-invoiced' : ''}">
                        <td style="text-align:center; vertical-align:middle;">
                            <input type="checkbox" class="bm-row-check" ${isDone ? 'disabled' : 'checked'}>
                        </td>
                        <td>
                            <div class="bm-room-name">${c.roomName}</div>
                            <div class="bm-room-sub">${c.motelName}<br><i class="fa-regular fa-user"></i> ${c.tenantName}</div>
                            <div>${statusPill} ${ticketPill}</div>
                        </td>
                        <td>
                            <div class="bm-meter-grid">
                                <label class="bm-mini-field"><span>Cũ</span><input type="number" min="0" class="bm-old-e" value="${oldE}" ${disAttr}></label>
                                <label class="bm-mini-field"><span>Mới</span><input type="number" min="0" class="bm-new-e" value="${newE}" ${disAttr}></label>
                                <label class="bm-mini-field"><span>Đơn giá</span><input type="number" min="0" step="100" class="bm-price-e" value="${priceE}" ${disAttr}></label>
                            </div>
                            <div class="bm-usage-line bm-e-usage">—</div>
                        </td>
                        <td>
                            <div class="bm-meter-grid">
                                <label class="bm-mini-field"><span>Cũ</span><input type="number" min="0" class="bm-old-w" value="${oldW}" ${disAttr}></label>
                                <label class="bm-mini-field"><span>Mới</span><input type="number" min="0" class="bm-new-w" value="${newW}" ${disAttr}></label>
                                <label class="bm-mini-field"><span>Đơn giá</span><input type="number" min="0" step="500" class="bm-price-w" value="${priceW}" ${disAttr}></label>
                            </div>
                            <div class="bm-usage-line bm-w-usage">—</div>
                        </td>
                        <td>
                            <label class="bm-mini-field">
                                <span>Phụ phí (đ)</span>
                                <input type="number" min="${isDone ? 0 : ticketSum}" step="1000" class="bm-add-c" value="${addC}" ${disAttr}>
                            </label>
                            ${!isDone && ticketSum > 0 ? `<div style="font-size:0.68rem; color:#B45309; margin-top:4px;">Tối thiểu ${formatVnd(ticketSum)}</div>` : ''}
                        </td>
                        <td class="bm-total-cell">
                            <div class="bm-total-amount">—</div>
                            <div class="bm-rent-sub">Phòng: ${formatVnd(c.rentPrice)}</div>
                        </td>
                    </tr>
                `;
            })
            .join('');

        batchMeterTableBody.querySelectorAll('tr[data-cid]').forEach(tr => {
            computeBatchRowState(tr);
            tr.querySelectorAll('input[type="number"]').forEach(inp => {
                inp.addEventListener('input', () => {
                    computeBatchRowState(tr);
                    updateBatchFooterSummary();
                });
            });
            const chk = tr.querySelector('.bm-row-check');
            if (chk) {
                chk.addEventListener('change', updateBatchFooterSummary);
            }
        });

        if (batchCheckAll) {
            const availChecks = Array.from(batchMeterTableBody.querySelectorAll('.bm-row-check:not(:disabled)'));
            batchCheckAll.checked = availChecks.length > 0 && availChecks.every(c => c.checked);
        }
        updateBatchFooterSummary();
    }

    function openBatchMeterModal() {
        if (roleID !== 2 || !batchMeterModal) return;
        if (batchBillingMonthInput) {
            batchBillingMonthInput.value = (invBillingMonth && invBillingMonth.value) || new Date().toISOString().slice(0, 7);
        }
        populateBatchMotelDropdown();
        renderBatchMeterTable();
        batchMeterModal.hidden = false;
    }

    if (openBatchMeterModalBtn) openBatchMeterModalBtn.addEventListener('click', openBatchMeterModal);
    if (closeBatchMeterModalBtn) closeBatchMeterModalBtn.addEventListener('click', () => (batchMeterModal.hidden = true));
    if (cancelBatchMeterBtn) cancelBatchMeterBtn.addEventListener('click', () => (batchMeterModal.hidden = true));
    if (batchMeterModal) {
        batchMeterModal.addEventListener('click', e => {
            if (e.target === batchMeterModal) batchMeterModal.hidden = true;
        });
    }
    if (batchMotelFilterSelect) batchMotelFilterSelect.addEventListener('change', renderBatchMeterTable);
    if (batchBillingMonthInput) batchBillingMonthInput.addEventListener('change', renderBatchMeterTable);

    if (batchApplyGlobalPricesBtn) {
        batchApplyGlobalPricesBtn.addEventListener('click', () => {
            if (!batchMeterTableBody) return;
            const gE = Math.max(0, Number(batchGlobalElecPrice?.value) || 0);
            const gW = Math.max(0, Number(batchGlobalWaterPrice?.value) || 0);
            let count = 0;
            batchMeterTableBody.querySelectorAll('tr[data-cid]:not(.is-invoiced)').forEach(tr => {
                const pe = tr.querySelector('.bm-price-e');
                const pw = tr.querySelector('.bm-price-w');
                if (pe && !pe.disabled) pe.value = String(gE);
                if (pw && !pw.disabled) pw.value = String(gW);
                computeBatchRowState(tr);
                count++;
            });
            updateBatchFooterSummary();
            showToast(`Đã áp dụng giá Điện ${formatVnd(gE)}/kWh & Nước ${formatVnd(gW)}/m³ cho ${count} phòng!`);
        });
    }

    if (batchCheckAll) {
        batchCheckAll.addEventListener('change', () => {
            if (!batchMeterTableBody) return;
            batchMeterTableBody.querySelectorAll('.bm-row-check:not(:disabled)').forEach(chk => {
                chk.checked = batchCheckAll.checked;
            });
            updateBatchFooterSummary();
        });
    }

    if (saveBatchDraftsBtn) {
        saveBatchDraftsBtn.addEventListener('click', async () => {
            if (!batchMeterTableBody) return;
            const billingMonth = (batchBillingMonthInput && batchBillingMonthInput.value.trim()) || '';
            if (!billingMonth) {
                showToast('Vui lòng chọn kỳ tháng!');
                return;
            }
            const entries = Array.from(batchMeterTableBody.querySelectorAll('tr[data-cid]:not(.is-invoiced)')).map(tr =>
                computeBatchRowState(tr)
            );
            if (entries.length === 0) {
                showToast('Tất cả phòng trong danh sách đều đã xuất hóa đơn kỳ này.');
                return;
            }
            saveBatchDraftsBtn.disabled = true;
            try {
                const res = await fetch(`${INVOICES_API}?action=save_meter_drafts`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ billingMonth, entries })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể lưu chỉ số tạm.');
                    return;
                }
                meterDraftsStore[billingMonth] = data.drafts || {};
                renderBatchMeterTable();
                if (invContractSelect && invContractSelect.value && !editingInvoiceId.value) {
                    onContractChanged();
                }
                showToast(data.message || 'Đã lưu chỉ số tạm thành công!');
            } catch (err) {
                showToast('Lỗi kết nối khi lưu chỉ số tạm.');
            } finally {
                saveBatchDraftsBtn.disabled = false;
            }
        });
    }

    if (submitBatchInvoicesBtn) {
        submitBatchInvoicesBtn.addEventListener('click', async () => {
            if (!batchMeterTableBody) return;
            const billingMonth = (batchBillingMonthInput && batchBillingMonthInput.value.trim()) || '';
            if (!billingMonth) {
                showToast('Vui lòng chọn kỳ tháng!');
                return;
            }
            const selectedEntries = [];
            batchMeterTableBody.querySelectorAll('tr[data-cid]:not(.is-invoiced)').forEach(tr => {
                const chk = tr.querySelector('.bm-row-check');
                if (chk && chk.checked && !chk.disabled) {
                    const st = computeBatchRowState(tr);
                    if (!st.invalid) selectedEntries.push(st);
                }
            });
            if (selectedEntries.length === 0) {
                showToast('Hãy tích chọn ít nhất 1 phòng hợp lệ để xuất hóa đơn!');
                return;
            }

            submitBatchInvoicesBtn.disabled = true;
            const origHtml = submitBatchInvoicesBtn.innerHTML;
            submitBatchInvoicesBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Đang xuất hóa đơn...';
            try {
                const res = await fetch(`${INVOICES_API}?action=batch_create`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ billingMonth, entries: selectedEntries })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể xuất hóa đơn hàng loạt.');
                    return;
                }
                showToast(data.message || 'Đã xuất hóa đơn hàng loạt thành công!');
                batchMeterModal.hidden = true;
                lastInvoicesSig = '';
                await Promise.all([loadActiveContracts(), loadAllInvoices(false), loadMeterDraftsFromServer()]);
            } catch (err) {
                showToast('Lỗi kết nối khi xuất hóa đơn hàng loạt.');
            } finally {
                submitBatchInvoicesBtn.innerHTML = origHtml;
                updateBatchFooterSummary();
            }
        });
    }

    /* ==========================================================================
       6. TOAST & TỰ ĐỘNG ĐỒNG BỘ NGẦM
       ========================================================================== */
    let toastTimer = null;
    function showToast(msg) {
        if (!toastBox) return;
        toastBox.textContent = msg;
        toastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastBox.hidden = true;
        }, 3800);
    }

    loadLandlordBankConfig();
    loadActiveContracts();
    loadMeterDraftsFromServer();
    loadAllInvoices(false);
    loadLandlordPayoutHistory();

    setInterval(() => {
        if (document.hidden || isAnyModalOpen()) return;
        loadAllInvoices(true);
    }, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !isAnyModalOpen()) {
            loadAllInvoices(true);
        }
    });
});
