/**
 * SecondHome - Electronic Contract Management & Online Signing Logic (Connected to PHP/MySQL)
 * File: Src/Frontend/assets/js/contracts.js
 * Kết nối trực tiếp API: ../../../Backend/api/contracts.php
 * - Chủ trọ: Chọn khu trọ & phòng trống, tra cứu tài khoản Người thuê (SĐT/Email/Username), lập đề xuất hợp đồng + gửi OTP Gmail,
 *            xem & xuất PDF chuẩn A4, kết thúc hợp đồng tự giải phóng phòng về `available`.
 * - Người thuê: Xem lời mời thuê phòng, ký online bằng Khung vẽ chữ ký tay (Canvas) + mã OTP Gmail, hoặc Từ chối, xuất bản PDF.
 * - Tự động đồng bộ ngầm mỗi 5 giây (không cần F5).
 */

document.addEventListener('DOMContentLoaded', () => {
    const CONTRACTS_API = '../../../Backend/api/contracts.php';
    const urlParams = new URLSearchParams(window.location.search);
    const preselectMotelID = Number(urlParams.get('motelID')) || 0;
    const preselectRoomID = Number(urlParams.get('roomID')) || 0;

    // Header & Stats
    const currentUserName = document.getElementById('currentUserName');
    const currentUserRole = document.getElementById('currentUserRole');
    const goLandlordMotelsLink = document.getElementById('goLandlordMotelsLink');
    const statPendingContracts = document.getElementById('statPendingContracts');
    const statActiveContracts = document.getElementById('statActiveContracts');
    const statEndedContracts = document.getElementById('statEndedContracts');

    // Mode tabs
    const tabLandlordMode = document.getElementById('tabLandlordMode');
    const tabTenantMode = document.getElementById('tabTenantMode');
    const badgeLandlordCount = document.getElementById('badgeLandlordCount');
    const badgeTenantPending = document.getElementById('badgeTenantPending');
    const landlordWorkspace = document.getElementById('landlordWorkspace');
    const tenantWorkspace = document.getElementById('tenantWorkspace');

    // Create Contract Form (Landlord)
    const createContractForm = document.getElementById('createContractForm');
    const contractMotelSelect = document.getElementById('contractMotelSelect');
    const contractRoomSelect = document.getElementById('contractRoomSelect');
    const selectedRoomHint = document.getElementById('selectedRoomHint');
    const tenantSearchInput = document.getElementById('tenantSearchInput');
    const findTenantBtn = document.getElementById('findTenantBtn');
    const tenantResultsBox = document.getElementById('tenantResultsBox');
    const selectedTenantIdInput = document.getElementById('selectedTenantId');
    const selectedTenantPill = document.getElementById('selectedTenantPill');
    const selectedTenantName = document.getElementById('selectedTenantName');
    const selectedTenantMeta = document.getElementById('selectedTenantMeta');
    const clearSelectedTenantBtn = document.getElementById('clearSelectedTenantBtn');
    const contractRentPrice = document.getElementById('contractRentPrice');
    const contractDeposit = document.getElementById('contractDeposit');
    const contractPaymentCycle = document.getElementById('contractPaymentCycle');
    const contractDayStart = document.getElementById('contractDayStart');
    const contractDayEnd = document.getElementById('contractDayEnd');
    const submitContractBtn = document.getElementById('submitContractBtn');

    // Contract Lists
    const landlordListCount = document.getElementById('landlordListCount');
    const landlordStatusFilter = document.getElementById('landlordStatusFilter');
    const landlordContractsList = document.getElementById('landlordContractsList');
    const tenantListCount = document.getElementById('tenantListCount');
    const tenantStatusFilter = document.getElementById('tenantStatusFilter');
    const tenantContractsList = document.getElementById('tenantContractsList');

    // PDF Modal
    const viewPdfModal = document.getElementById('viewPdfModal');
    const closePdfModalBtn = document.getElementById('closePdfModalBtn');
    const printPdfBtn = document.getElementById('printPdfBtn');
    const a4ContractSheet = document.getElementById('a4ContractSheet');
    const printOnlySheet = document.getElementById('printOnlySheet');

    // Sign Online Modal
    const signContractModal = document.getElementById('signContractModal');
    const closeSignModalBtn = document.getElementById('closeSignModalBtn');
    const cancelSignModalBtn = document.getElementById('cancelSignModalBtn');
    const signContractSummary = document.getElementById('signContractSummary');
    const signContractForm = document.getElementById('signContractForm');
    const signTargetContractId = document.getElementById('signTargetContractId');
    const signatureCanvas = document.getElementById('signatureCanvas');
    const sigPlaceholder = document.getElementById('sigPlaceholder');
    const clearSignatureBtn = document.getElementById('clearSignatureBtn');
    const signOtpInput = document.getElementById('signOtpInput');
    const resendContractOtpBtn = document.getElementById('resendContractOtpBtn');
    const agreeTermsCheckbox = document.getElementById('agreeTermsCheckbox');
    const confirmSignBtn = document.getElementById('confirmSignBtn');

    const toastBox = document.getElementById('toastBox');

    let currentUser = null;
    let currentMode = 'tenant';
    let landlordMotels = [];
    let landlordRooms = [];
    let landlordContractsCache = [];
    let tenantContractsCache = [];
    let lastContractsSig = '';
    let landlordFilterSt = 'all';
    let tenantFilterSt = 'all';
    let hasPreselectedOnce = false;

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

    function formatDateVn(isoDate) {
        if (!isoDate) return 'Không thời hạn';
        const parts = String(isoDate).split('-');
        if (parts.length === 3) return `${parts[2]}/${parts[1]}/${parts[0]}`;
        return isoDate;
    }

    function resolveAssetUrl(path) {
        if (!path) return '';
        if (path.startsWith('data:') || path.startsWith('http://') || path.startsWith('https://')) return path;
        return '../../../../' + path.replace(/^\/+/, '');
    }

    function isAnyModalOpen() {
        return (
            (viewPdfModal && !viewPdfModal.hidden) ||
            (signContractModal && !signContractModal.hidden)
        );
    }

    // Đặt ngày bắt đầu mặc định là hôm nay
    if (contractDayStart) {
        contractDayStart.value = new Date().toISOString().slice(0, 10);
    }

    /* ==========================================================================
       1. KHỞI TẠO PHIÊN NGƯỜI DÙNG & PHÂN QUYỀN CHỦ TRỌ / NGƯỜI THUÊ
       ========================================================================== */
    currentUser = getLoggedUser();
    if (!currentUser || !currentUser.userID) {
        showToast('Vui lòng đăng nhập tài khoản để xem & quản lý hợp đồng!');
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

    if (isLandlordOrAdmin) {
        if (tabLandlordMode) tabLandlordMode.hidden = false;
        currentMode = 'landlord';
    } else {
        if (tabLandlordMode) tabLandlordMode.hidden = true;
        currentMode = 'tenant';
    }

    if (isAdminSupervisor) {
        if (tabLandlordMode) {
            const oldB = tabLandlordMode.querySelector('.m-badge');
            tabLandlordMode.innerHTML = `<i class="fa-solid fa-shield-halved"></i> Giám sát Hợp đồng toàn hệ thống `;
            if (oldB) tabLandlordMode.appendChild(oldB);
        }
        if (tabTenantMode) tabTenantMode.hidden = true;
        const formCard = document.querySelector('.create-contract-card');
        if (formCard) formCard.hidden = true;
        if (landlordWorkspace) landlordWorkspace.style.gridTemplateColumns = '1fr';
        const listPanel = document.querySelector('.contracts-list-panel');
        if (listPanel && !document.getElementById('adminSupervisionBanner')) {
            const note = document.createElement('div');
            note.id = 'adminSupervisionBanner';
            note.style.cssText = 'margin-bottom:14px; padding:11px 14px; border-radius:12px; background:rgba(12,87,118,0.09); border:1px solid rgba(45,153,174,0.32); font-size:0.82rem; color:var(--text-sub); display:flex; align-items:center; gap:9px;';
            note.innerHTML = '<i class="fa-solid fa-shield-halved" style="color:#0C5776; font-size:1rem;"></i><span><strong>Chế độ Giám sát Quản trị viên (Chỉ xem & in PDF):</strong> Bạn xem được toàn bộ hợp đồng để kiểm tra, giải quyết tranh chấp — không lập, gia hạn hay thanh lý hợp đồng thay Chủ trọ.</span>';
            listPanel.insertBefore(note, listPanel.firstChild);
        }
    }

    function switchMode(mode) {
        currentMode = mode;
        if (tabLandlordMode) tabLandlordMode.classList.toggle('active', mode === 'landlord');
        if (tabTenantMode) tabTenantMode.classList.toggle('active', mode === 'tenant');
        if (landlordWorkspace) landlordWorkspace.hidden = mode !== 'landlord';
        if (tenantWorkspace) tenantWorkspace.hidden = mode !== 'tenant';
    }

    if (tabLandlordMode) tabLandlordMode.addEventListener('click', () => switchMode('landlord'));
    if (tabTenantMode) tabTenantMode.addEventListener('click', () => switchMode('tenant'));
    switchMode(currentMode);

    /* ==========================================================================
       2. TẢI KHU TRỌ & PHÒNG TRỐNG CHO CHỦ TRỌ LẬP HỢP ĐỒNG
       ========================================================================== */
    async function loadLandlordOptions() {
        if (!isLandlordOrAdmin) return;
        try {
            const res = await fetch(`${CONTRACTS_API}?action=landlord_options&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            landlordMotels = Array.isArray(data.motels) ? data.motels : [];
            landlordRooms = Array.isArray(data.rooms) ? data.rooms : [];

            const prevSelectedMotel = contractMotelSelect ? contractMotelSelect.value : '';
            if (contractMotelSelect) {
                contractMotelSelect.innerHTML =
                    `<option value="">-- Chọn khu trọ (${landlordMotels.length}) --</option>` +
                    landlordMotels
                        .map(m => `<option value="${m.motelID}">${m.motelName}</option>`)
                        .join('');

                if (!hasPreselectedOnce && preselectMotelID > 0) {
                    contractMotelSelect.value = String(preselectMotelID);
                } else if (prevSelectedMotel) {
                    contractMotelSelect.value = prevSelectedMotel;
                } else if (landlordMotels.length === 1) {
                    contractMotelSelect.value = String(landlordMotels[0].motelID);
                }
            }
            populateRoomsForMotel();
        } catch (e) {}
    }

    function populateRoomsForMotel() {
        if (!contractMotelSelect || !contractRoomSelect) return;
        const mid = Number(contractMotelSelect.value) || 0;
        const roomsOfMotel = landlordRooms.filter(r => r.motelID === mid);
        const availRooms = roomsOfMotel.filter(r => r.status === 'available');

        const prevRoom = contractRoomSelect.value;
        contractRoomSelect.innerHTML =
            `<option value="">-- Chọn phòng còn trống (${availRooms.length}) --</option>` +
            availRooms
                .map(r => `<option value="${r.roomID}">${r.roomName} — ${formatVnd(r.price)}/tháng (${r.area} m²)</option>`)
                .join('');

        if (!hasPreselectedOnce && preselectRoomID > 0 && availRooms.some(r => r.roomID === preselectRoomID)) {
            contractRoomSelect.value = String(preselectRoomID);
            hasPreselectedOnce = true;
            onRoomSelectionChanged();
        } else if (prevRoom && availRooms.some(r => String(r.roomID) === prevRoom)) {
            contractRoomSelect.value = prevRoom;
        }
    }

    function onRoomSelectionChanged() {
        if (!contractRoomSelect) return;
        const rid = Number(contractRoomSelect.value) || 0;
        const room = landlordRooms.find(r => r.roomID === rid);
        if (room) {
            if (contractRentPrice) contractRentPrice.value = String(Math.round(room.price));
            if (contractDeposit) contractDeposit.value = String(Math.round(room.price));
            if (selectedRoomHint) {
                selectedRoomHint.textContent = `Đã tự điền giá thuê ${formatVnd(room.price)}/tháng và tiền cọc gợi ý 1 tháng cho ${room.roomName} (${room.area} m²).`;
            }
        }
    }

    if (contractMotelSelect) contractMotelSelect.addEventListener('change', populateRoomsForMotel);
    if (contractRoomSelect) contractRoomSelect.addEventListener('change', onRoomSelectionChanged);

    /* ==========================================================================
       3. TRA CỨU TÀI KHOẢN NGƯỜI THUÊ (THEO SĐT / EMAIL / USERNAME)
       ========================================================================== */
    async function searchTenants() {
        const q = tenantSearchInput ? tenantSearchInput.value.trim() : '';
        if (q.length < 2) {
            showToast('Hãy nhập ít nhất 2 ký tự (SĐT, Email hoặc tên đăng nhập của Người thuê).');
            return;
        }
        try {
            const res = await fetch(`${CONTRACTS_API}?action=find_tenant&userID=${currentUser.userID}&q=${encodeURIComponent(q)}`, {
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không tìm thấy tài khoản.');
                return;
            }
            const list = Array.isArray(data.tenants) ? data.tenants : [];
            if (!tenantResultsBox) return;

            if (list.length === 0) {
                tenantResultsBox.innerHTML = `<div style="padding:12px; font-size:0.82rem; color:var(--text-muted); text-align:center;">Không tìm thấy tài khoản nào khớp "${q}".</div>`;
                tenantResultsBox.hidden = false;
                return;
            }

            tenantResultsBox.innerHTML = list
                .map(t => {
                    const repBadge =
                        t.reviewCount > 0 && t.avgRating
                            ? `<span style="display:inline-flex; align-items:center; gap:3px; padding:2px 7px; border-radius:999px; background:rgba(245,158,11,0.16); color:#d97706; font-size:0.72rem; font-weight:800; margin-left:6px;"><i class="fa-solid fa-star"></i> ${Number(t.avgRating).toFixed(1)} (${t.reviewCount})</span>`
                            : `<span style="font-size:0.7rem; color:var(--text-muted); margin-left:6px;">Chưa có đánh giá</span>`;
                    const repMetaStr =
                        t.reviewCount > 0 && t.avgRating
                            ? ` · Uy tín: ★ ${Number(t.avgRating).toFixed(1)}/5 (${t.reviewCount} lượt)`
                            : '';
                    const actCount = Number(t.activeContractsCount) || 0;
                    const actWarnHtml =
                        actCount > 0
                            ? `<div style="margin-top:4px; font-size:0.74rem; font-weight:700; color:#b45309; background:rgba(245,158,11,0.14); border:1px solid rgba(245,158,11,0.35); padding:3px 8px; border-radius:8px; display:inline-block;">
                                    <i class="fa-solid fa-triangle-exclamation"></i> Đang thuê ${actCount} phòng: ${t.activeRoomSummary || 'Hợp đồng đang hiệu lực'}
                               </div>`
                            : '';
                    const actWarnAttr = actCount > 0 ? `Lưu ý: Tài khoản này hiện đang thuê ${t.activeRoomSummary || actCount + ' phòng'}. Kiểm tra kỹ để tránh chọn nhầm!` : '';
                    return `
                    <div class="tenant-option-item" data-tid="${t.userID}" data-tname="${t.fullName}" data-tmeta="@${t.username} · ${t.phone || 'Chưa có SĐT'} · ${t.email}${repMetaStr}" data-twarn="${actWarnAttr}">
                        <div>
                            <strong>${t.fullName} <small style="color:var(--text-muted);">(@${t.username})</small>${repBadge}</strong>
                            <span>${t.phone || 'Chưa có SĐT'} · ${t.email}</span>
                            ${actWarnHtml}
                        </div>
                        <span style="font-size:0.74rem; font-weight:700; color:#059669;">Chọn</span>
                    </div>
                `;
                })
                .join('');
            tenantResultsBox.hidden = false;

            tenantResultsBox.querySelectorAll('.tenant-option-item').forEach(el => {
                el.addEventListener('click', () => {
                    selectedTenantIdInput.value = el.dataset.tid;
                    selectedTenantName.textContent = el.dataset.tname;
                    const warnMsg = el.dataset.twarn || '';
                    selectedTenantMeta.innerHTML = warnMsg
                        ? `${el.dataset.tmeta}<div style="margin-top:5px; font-size:0.76rem; font-weight:700; color:#b45309;"><i class="fa-solid fa-triangle-exclamation"></i> ${warnMsg}</div>`
                        : el.dataset.tmeta;
                    selectedTenantPill.hidden = false;
                    tenantResultsBox.hidden = true;
                    tenantSearchInput.value = '';
                });
            });
        } catch (e) {
            showToast('Lỗi kết nối khi tra cứu tài khoản Người thuê.');
        }
    }

    if (findTenantBtn) findTenantBtn.addEventListener('click', searchTenants);
    if (tenantSearchInput) {
        tenantSearchInput.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                searchTenants();
            }
        });
    }
    if (clearSelectedTenantBtn) {
        clearSelectedTenantBtn.addEventListener('click', () => {
            selectedTenantIdInput.value = '';
            selectedTenantPill.hidden = true;
        });
    }

    // Gửi tạo đề xuất hợp đồng mới
    if (createContractForm) {
        createContractForm.addEventListener('submit', async e => {
            e.preventDefault();
            const roomID = Number(contractRoomSelect.value) || 0;
            const tenantID = Number(selectedTenantIdInput.value) || 0;
            const rentPrice = Number(contractRentPrice.value) || 0;
            const deposit = Number(contractDeposit.value) || 0;
            const paymentCycle = Number(contractPaymentCycle.value) || 1;
            const dayStart = contractDayStart.value;
            const dayEnd = contractDayEnd.value;

            if (!roomID) {
                showToast('Vui lòng chọn Phòng trọ còn trống!');
                return;
            }
            if (!tenantID) {
                showToast('Vui lòng tìm và chọn tài khoản Người thuê trước khi gửi đề xuất!');
                tenantSearchInput.focus();
                return;
            }
            if (rentPrice <= 0) {
                showToast('Vui lòng nhập Giá thuê phòng hợp lệ!');
                return;
            }
            if (!dayStart) {
                showToast('Vui lòng chọn Ngày bắt đầu hợp đồng!');
                return;
            }

            if (submitContractBtn) {
                submitContractBtn.disabled = true;
                submitContractBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Đang tạo hợp đồng & gửi OTP tới Email...';
            }

            try {
                const res = await fetch(`${CONTRACTS_API}?action=create`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: currentUser.userID,
                        roomID,
                        tenantID,
                        rentPrice,
                        deposit,
                        paymentCycle,
                        dayStart,
                        dayEnd
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể tạo đề xuất hợp đồng.');
                    return;
                }

                // Reset form chọn người thuê & phòng
                selectedTenantIdInput.value = '';
                selectedTenantPill.hidden = true;
                contractRoomSelect.value = '';
                showToast(data.message);
                await loadLandlordOptions();
                await loadAllContracts(false);
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL.');
            } finally {
                if (submitContractBtn) {
                    submitContractBtn.disabled = false;
                    submitContractBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Gửi Đề Xuất Hợp Đồng & Mã OTP Ký Online';
                }
            }
        });
    }

    /* ==========================================================================
       4. TẢI & HIỂN THỊ DANH SÁCH HỢP ĐỒNG (CẢ CHỦ TRỌ & NGƯỜI THUÊ)
       ========================================================================== */
    async function loadAllContracts(isBackgroundPoll = false) {
        try {
            const res = await fetch(`${CONTRACTS_API}?action=my_contracts&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const lList = Array.isArray(data.landlordContracts) ? data.landlordContracts : [];
            const tList = Array.isArray(data.tenantContracts) ? data.tenantContracts : [];
            const newSig = JSON.stringify({ lList, tList });

            if (isBackgroundPoll && newSig === lastContractsSig) return;

            if (isBackgroundPoll && lastContractsSig !== '') {
                const prevTPending = tenantContractsCache.filter(c => c.status === 'pending').length;
                const nextTPending = tList.filter(c => c.status === 'pending').length;
                if (nextTPending > prevTPending) {
                    showToast('Bạn vừa nhận được đề xuất Hợp đồng thuê phòng mới!');
                } else {
                    showToast('Danh sách hợp đồng vừa được tự động cập nhật.');
                }
            }

            landlordContractsCache = lList;
            tenantContractsCache = tList;
            lastContractsSig = newSig;

            renderStatsAndBadges();
            renderLandlordContracts();
            renderTenantContracts();
        } catch (e) {}
    }

    function renderStatsAndBadges() {
        const primaryList = isLandlordOrAdmin ? landlordContractsCache : tenantContractsCache;
        const pendingCnt = primaryList.filter(c => c.status === 'pending').length;
        const activeCnt = primaryList.filter(c => ['active', 'termination_requested'].includes(c.status)).length;
        const endedCnt = primaryList.filter(c => ['terminated', 'rejected', 'cancelled'].includes(c.status)).length;

        if (statPendingContracts) statPendingContracts.textContent = pendingCnt;
        if (statActiveContracts) statActiveContracts.textContent = activeCnt;
        if (statEndedContracts) statEndedContracts.textContent = endedCnt;

        if (badgeLandlordCount) badgeLandlordCount.textContent = landlordContractsCache.length;
        const tPending = tenantContractsCache.filter(c => c.status === 'pending').length;
        if (badgeTenantPending) badgeTenantPending.textContent = tPending;
    }

    function getStatusChipHtml(status) {
        if (status === 'active') return '<span class="c-status-chip active"><i class="fa-solid fa-circle-check"></i> Đang hiệu lực</span>';
        if (status === 'termination_requested') return '<span class="c-status-chip pending" style="background:rgba(245,158,11,0.18); color:#b45309;"><i class="fa-solid fa-door-open"></i> Chờ duyệt trả phòng</span>';
        if (status === 'rejected') return '<span class="c-status-chip rejected"><i class="fa-solid fa-circle-xmark"></i> Người thuê từ chối</span>';
        if (status === 'terminated') return '<span class="c-status-chip terminated"><i class="fa-solid fa-flag-checkered"></i> Đã kết thúc</span>';
        if (status === 'cancelled') return '<span class="c-status-chip cancelled"><i class="fa-solid fa-ban"></i> Đã hủy đề xuất</span>';
        return '<span class="c-status-chip pending"><i class="fa-solid fa-hourglass-half"></i> Chờ Người thuê ký online</span>';
    }

    function buildContractCardHtml(c, perspective) {
        let actionBtns = `
            <button type="button" class="btn-c-act pdf" data-view-pdf="${c.contractID}" data-persp="${perspective}">
                <i class="fa-solid fa-file-pdf"></i> Xem & Xuất PDF
            </button>
        `;

        if (perspective === 'tenant' && c.status === 'pending') {
            actionBtns += `
                <button type="button" class="btn-c-act reject" data-reject-contract="${c.contractID}">
                    <i class="fa-solid fa-xmark"></i> Từ chối
                </button>
                <button type="button" class="btn-c-act sign" data-sign-contract="${c.contractID}">
                    <i class="fa-solid fa-signature"></i> Chấp nhận & Ký Online
                </button>
            `;
        }

        if (perspective === 'landlord' && !isAdminSupervisor && ['active', 'termination_requested'].includes(c.status)) {
            const isReqTerm = c.status === 'termination_requested';
            actionBtns += `
                <a href="../invoices/index.html?contractID=${c.contractID}" class="btn-c-act sign" style="text-decoration:none; background:#0C5776;">
                    <i class="fa-solid fa-file-invoice-dollar"></i> Lập hóa đơn
                </a>
                <button type="button" class="btn-c-act terminate" ${isReqTerm ? 'style="background:#dc2626; color:#fff; border-color:#dc2626;"' : ''} data-terminate-contract="${c.contractID}">
                    <i class="fa-solid fa-door-open"></i> ${isReqTerm ? 'Xác nhận Thanh lý & Trả phòng' : 'Kết thúc & Trả phòng'}
                </button>
            `;
        }

        if (perspective === 'landlord' && !isAdminSupervisor && ['active', 'termination_requested'].includes(c.status)) {
            actionBtns += `
                <button type="button" class="btn-c-act pdf" style="background:rgba(12,87,118,0.12); color:var(--sh-accent-text,#0C5776); border:1px solid rgba(45,153,174,0.35);" data-renew-contract="${c.contractID}">
                    <i class="fa-solid fa-calendar-plus"></i> Gia hạn
                </button>
            `;
        }

        if (perspective === 'tenant' && c.status === 'active') {
            actionBtns += `
                <button type="button" class="btn-c-act terminate" data-req-terminate="${c.contractID}">
                    <i class="fa-solid fa-door-open"></i> Yêu cầu trả phòng
                </button>
            `;
        }

        if (perspective === 'tenant' && c.status === 'termination_requested') {
            actionBtns += `
                <button type="button" class="btn-c-act reject" data-cancel-req-terminate="${c.contractID}">
                    <i class="fa-solid fa-rotate-left"></i> Hủy yêu cầu trả phòng
                </button>
            `;
        }

        if (perspective === 'landlord' && !isAdminSupervisor && c.status === 'pending') {
            actionBtns += `
                <button type="button" class="btn-c-act reject" data-cancel-contract="${c.contractID}">
                    <i class="fa-solid fa-ban"></i> Hủy đề xuất
                </button>
            `;
        }

        // Nút Đánh giá 2 chiều (Chủ trọ ↔ Người thuê) khi hợp đồng đang hiệu lực hoặc đã kết thúc
        if (!isAdminSupervisor && ['active', 'termination_requested', 'terminated', 'ended', 'signed'].includes(c.status)) {
            const peerLabel = perspective === 'landlord' ? 'người thuê' : 'chủ trọ';
            const myRev = c.myPeerReview;
            const btnText = myRev ? `Sửa đánh giá (${myRev.rating}★)` : `Đánh giá ${peerLabel}`;
            actionBtns += `
                <button type="button" class="btn-c-act pdf" style="background:rgba(245,158,11,0.14); color:#b45309; border:1px solid rgba(245,158,11,0.38);" data-peer-review="${c.contractID}" data-persp="${perspective}">
                    <i class="fa-solid fa-star" style="color:#f59e0b;"></i> ${btnText}
                </button>
            `;
        }

        const counterpartLabel = perspective === 'landlord' ? 'Người thuê (Bên B)' : 'Chủ trọ (Bên A)';
        const peerRep = perspective === 'landlord' ? c.tenantReputation : c.landlordReputation;
        const peerRepBadge =
            peerRep && peerRep.reviewCount > 0 && peerRep.avgRating
                ? ` <span style="display:inline-flex; align-items:center; gap:3px; padding:2px 7px; border-radius:999px; background:rgba(245,158,11,0.16); color:#d97706; font-size:0.72rem; font-weight:800;"><i class="fa-solid fa-star"></i> ${Number(peerRep.avgRating).toFixed(1)} (${peerRep.reviewCount})</span>`
                : '';
        const counterpartVal =
            perspective === 'landlord'
                ? `${c.tenantName} (${c.tenantPhone || c.tenantEmail})${peerRepBadge}`
                : `${c.landlordName} (${c.landlordPhone || c.landlordEmail})${peerRepBadge}`;

        return `
            <article class="contract-card">
                <div class="cc-header">
                    <div class="cc-title-group">
                        <h3>Hợp đồng #${c.contractID} — ${c.roomName} (${c.motelName})</h3>
                        <p><i class="fa-solid fa-location-dot" style="color:#0C5776;"></i> ${c.motelAddress}</p>
                    </div>
                    ${getStatusChipHtml(c.status)}
                </div>

                <div class="cc-meta-grid">
                    <div class="cc-meta-item">
                        <span>${counterpartLabel}</span>
                        <strong>${counterpartVal}</strong>
                    </div>
                    <div class="cc-meta-item">
                        <span>Giá thuê hàng tháng</span>
                        <strong class="price">${formatVnd(c.rentPrice)}/tháng</strong>
                    </div>
                    <div class="cc-meta-item">
                        <span>Tiền đặt cọc</span>
                        <strong>${formatVnd(c.deposit)}</strong>
                    </div>
                    <div class="cc-meta-item">
                        <span>Kỳ đóng tiền</span>
                        <strong>${c.paymentCycle} tháng / lần</strong>
                    </div>
                    <div class="cc-meta-item">
                        <span>Thời hạn thuê</span>
                        <strong>${formatDateVn(c.dayStart)} → ${formatDateVn(c.dayEnd)}</strong>
                    </div>
                </div>

                ${
                    c.expiryState === 'expired'
                        ? `<div style="margin-bottom:10px; padding:8px 12px; border-radius:10px; background:rgba(239,68,68,0.12); border:1px solid rgba(239,68,68,0.36); font-size:0.8rem; color:#dc2626; font-weight:700;">
                                <i class="fa-solid fa-triangle-exclamation"></i> Hợp đồng đã quá hạn ${Math.abs(Number(c.daysRemaining) || 0)} ngày (hết hạn ${formatDateVn(c.dayEnd)}) — ${
                                    perspective === 'landlord'
                                        ? 'vui lòng bấm "Gia hạn" nếu khách ở tiếp, hoặc chốt hóa đơn cuối để "Thanh lý".'
                                        : 'vui lòng liên hệ Chủ trọ để gia hạn hoặc hoàn tất thủ tục trả phòng.'
                                }
                           </div>`
                        : c.expiryState === 'expiring_soon'
                        ? `<div style="margin-bottom:10px; padding:8px 12px; border-radius:10px; background:rgba(245,158,11,0.13); border:1px solid rgba(245,158,11,0.38); font-size:0.8rem; color:#b45309; font-weight:700;">
                                <i class="fa-solid fa-hourglass-half"></i> ${
                                    Number(c.daysRemaining) === 0
                                        ? `Hợp đồng hết hạn hôm nay (${formatDateVn(c.dayEnd)})`
                                        : `Hợp đồng sắp hết hạn sau ${c.daysRemaining} ngày (${formatDateVn(c.dayEnd)})`
                                } — hai bên nên trao đổi gia hạn hoặc chuẩn bị chốt điện nước trả phòng.
                           </div>`
                        : ''
                }
                ${
                    c.status === 'termination_requested'
                        ? `<div style="margin-bottom:10px; padding:9px 12px; border-radius:10px; background:rgba(245,158,11,0.14); border:1px solid rgba(245,158,11,0.38); font-size:0.8rem; color:#b45309; font-weight:600;">
                                <i class="fa-solid fa-bell"></i> ${
                                    perspective === 'landlord'
                                        ? 'Người thuê đã gửi yêu cầu trả phòng! Hãy kiểm tra công nợ / lập hóa đơn chốt tháng cuối rồi bấm "Xác nhận Thanh lý & Trả phòng".'
                                        : 'Bạn đã gửi yêu cầu trả phòng — đang chờ Chủ trọ chốt hóa đơn cuối cùng và xác nhận thanh lý.'
                                }
                           </div>`
                        : ''
                }
                ${
                    Number(c.unpaidInvoiceCount) > 0 && ['active', 'termination_requested'].includes(c.status)
                        ? `<div style="margin-bottom:10px; padding:8px 12px; border-radius:10px; background:rgba(239,68,68,0.1); border:1px solid rgba(239,68,68,0.3); font-size:0.79rem; color:#dc2626; font-weight:600;">
                                <i class="fa-solid fa-file-invoice-dollar"></i> Đang có ${c.unpaidInvoiceCount} hóa đơn chưa thanh toán (${formatVnd(c.unpaidInvoiceTotal)}) — cần tất toán trước khi thanh lý hợp đồng.
                           </div>`
                        : ''
                }

                <div class="cc-footer">
                    <span style="font-size:0.78rem; color:var(--text-muted);">
                        ${c.signatureUrl ? '<i class="fa-solid fa-shield-check" style="color:#059669;"></i> Đã xác thực chữ ký điện tử & OTP' : 'Diện tích phòng: ' + c.roomArea + ' m²'}
                    </span>
                    <div class="cc-actions">${actionBtns}</div>
                </div>
            </article>
        `;
    }

    function bindCardActions(container, list) {
        if (!container) return;
        container.querySelectorAll('[data-view-pdf]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(c => c.contractID === Number(btn.dataset.viewPdf));
                if (found) openPdfModal(found);
            });
        });

        container.querySelectorAll('[data-peer-review]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(c => c.contractID === Number(btn.dataset.peerReview));
                if (found) openPeerReviewModal(found, btn.dataset.persp);
            });
        });

        container.querySelectorAll('[data-renew-contract]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(c => c.contractID === Number(btn.dataset.renewContract));
                if (found) openRenewModal(found);
            });
        });

        container.querySelectorAll('[data-req-terminate]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(c => c.contractID === Number(btn.dataset.reqTerminate));
                if (found) openReqTermModal(found);
            });
        });

        container.querySelectorAll('[data-cancel-req-terminate]').forEach(btn => {
            btn.addEventListener('click', () => cancelTenantTerminateRequest(Number(btn.dataset.cancelReqTerminate)));
        });

        container.querySelectorAll('[data-sign-contract]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(c => c.contractID === Number(btn.dataset.signContract));
                if (found) openSignOnlineModal(found);
            });
        });

        container.querySelectorAll('[data-reject-contract]').forEach(btn => {
            btn.addEventListener('click', () => rejectContract(Number(btn.dataset.rejectContract)));
        });

        container.querySelectorAll('[data-terminate-contract]').forEach(btn => {
            btn.addEventListener('click', () => terminateContract(Number(btn.dataset.terminateContract)));
        });

        container.querySelectorAll('[data-cancel-contract]').forEach(btn => {
            btn.addEventListener('click', () => cancelContract(Number(btn.dataset.cancelContract)));
        });
    }

    function renderLandlordContracts() {
        if (!landlordContractsList) return;
        if (landlordListCount) landlordListCount.textContent = `(${landlordContractsCache.length})`;

        const filtered =
            landlordFilterSt === 'all'
                ? landlordContractsCache
                : landlordContractsCache.filter(c => c.status === landlordFilterSt);

        if (filtered.length === 0) {
            landlordContractsList.innerHTML = `
                <div class="empty-contracts-box">
                    <i class="fa-solid fa-file-contract"></i>
                    <h4>Chưa có hợp đồng nào trong danh mục này</h4>
                    <p>Hãy chọn phòng trống và tài khoản Người thuê ở biểu mẫu bên trái để gửi đề xuất hợp đồng đầu tiên.</p>
                </div>
            `;
            return;
        }

        landlordContractsList.innerHTML = filtered.map(c => buildContractCardHtml(c, 'landlord')).join('');
        bindCardActions(landlordContractsList, landlordContractsCache);
    }

    function renderTenantContracts() {
        if (!tenantContractsList) return;
        if (tenantListCount) tenantListCount.textContent = `(${tenantContractsCache.length})`;

        const filtered =
            tenantFilterSt === 'all'
                ? tenantContractsCache
                : tenantContractsCache.filter(c => c.status === tenantFilterSt);

        if (filtered.length === 0) {
            tenantContractsList.innerHTML = `
                <div class="empty-contracts-box">
                    <i class="fa-solid fa-envelope-open-text"></i>
                    <h4>Bạn chưa có hợp đồng hoặc lời mời thuê phòng nào</h4>
                    <p>Khi Chủ trọ lập đề xuất hợp đồng gửi tới số điện thoại hoặc email tài khoản của bạn, hợp đồng sẽ xuất hiện ngay tại đây để bạn xem và ký online.</p>
                </div>
            `;
            return;
        }

        tenantContractsList.innerHTML = filtered.map(c => buildContractCardHtml(c, 'tenant')).join('');
        bindCardActions(tenantContractsList, tenantContractsCache);
    }

    if (landlordStatusFilter) {
        landlordStatusFilter.querySelectorAll('.sf-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                landlordStatusFilter.querySelectorAll('.sf-pill').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                landlordFilterSt = btn.dataset.st;
                renderLandlordContracts();
            });
        });
    }

    if (tenantStatusFilter) {
        tenantStatusFilter.querySelectorAll('.sf-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                tenantStatusFilter.querySelectorAll('.sf-pill').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                tenantFilterSt = btn.dataset.st;
                renderTenantContracts();
            });
        });
    }

    /* ==========================================================================
       5. BIỂU MẪU HỢP ĐỒNG TỰ ĐỘNG ĐIỀN & XUẤT PDF CHUẨN A4
       ========================================================================== */
    function buildA4ContractHtml(c) {
        const sigBlockTenant = c.signatureUrl
            ? `<img src="${resolveAssetUrl(c.signatureUrl)}" alt="Chữ ký Bên B" class="a4-sig-img">
               <span class="a4-verified-stamp">ĐÃ KÝ ĐIỆN TỬ & XÁC THỰC OTP</span>`
            : `<p style="color:#94a3b8; font-style:italic; margin:24px 0;">(Chưa ký điện tử)</p>`;

        return `
            <div class="a4-national-header">
                <div class="nat-1">CỘNG HÒA XÃ HỘI CHỦ NGHĨA VIỆT NAM</div>
                <div class="nat-2">Độc lập - Tự do - Hạnh phúc</div>
            </div>

            <div class="a4-doc-title">HỢP ĐỒNG THUÊ PHÒNG TRỌ ĐIỆN TỬ</div>
            <div class="a4-doc-code">Số hợp đồng: <strong>SH-HD-${String(c.contractID).padStart(5, '0')}</strong> &nbsp;|&nbsp; Nền tảng quản lý chuỗi nhà trọ SecondHome</div>

            <p>Hôm nay, thông qua hệ thống quản lý chuỗi nhà trọ <strong>SecondHome</strong>, hai bên cùng thỏa thuận ký kết hợp đồng thuê phòng trọ với các thông tin và điều khoản cụ thể sau:</p>

            <div class="a4-section-title">I. BÊN CHO THUÊ (BÊN A — CHỦ TRỌ)</div>
            <table class="a4-info-table">
                <tr><td class="lbl">Họ và tên Chủ trọ</td><td><strong>${c.landlordName}</strong></td></tr>
                <tr><td class="lbl">Số CCCD định danh</td><td>${c.landlordCccd || 'Đã xác thực trên hệ thống'}</td></tr>
                <tr><td class="lbl">Số điện thoại / Email</td><td>${c.landlordPhone || '—'} &nbsp;|&nbsp; ${c.landlordEmail || '—'}</td></tr>
            </table>

            <div class="a4-section-title">II. BÊN THUÊ PHÒNG (BÊN B — NGƯỜI THUÊ)</div>
            <table class="a4-info-table">
                <tr><td class="lbl">Họ và tên Người thuê</td><td><strong>${c.tenantName}</strong> (@${c.tenantUsername})</td></tr>
                <tr><td class="lbl">Số điện thoại / Email</td><td>${c.tenantPhone || '—'} &nbsp;|&nbsp; ${c.tenantEmail || '—'}</td></tr>
            </table>

            <div class="a4-section-title">III. THÔNG TIN PHÒNG THUÊ & ĐIỀU KHOẢN TÀI CHÍNH</div>
            <table class="a4-info-table">
                <tr><td class="lbl">Khu nhà trọ</td><td><strong>${c.motelName}</strong></td></tr>
                <tr><td class="lbl">Địa chỉ khu trọ</td><td>${c.motelAddress}</td></tr>
                <tr><td class="lbl">Phòng thuê / Diện tích</td><td><strong>${c.roomName}</strong> — Diện tích: <strong>${c.roomArea} m²</strong></td></tr>
                <tr><td class="lbl">Giá thuê phòng</td><td><strong style="color:#0C5776;">${formatVnd(c.rentPrice)} / tháng</strong></td></tr>
                <tr><td class="lbl">Tiền đặt cọc</td><td><strong>${formatVnd(c.deposit)}</strong> (Hoàn trả khi thanh lý đúng hạn)</td></tr>
                <tr><td class="lbl">Kỳ thanh toán tiền phòng</td><td><strong>${c.paymentCycle} tháng / lần</strong> (Qua hóa đơn & mã VietQR SePay trên SecondHome)</td></tr>
                <tr><td class="lbl">Thời hạn hợp đồng</td><td>Từ ngày <strong>${formatDateVn(c.dayStart)}</strong> đến ngày <strong>${formatDateVn(c.dayEnd)}</strong></td></tr>
            </table>

            <div class="a4-section-title">IV. CAM KẾT CHUNG CỦA HAI BÊN</div>
            <p>1. Bên A bàn giao đúng phòng <strong>${c.roomName}</strong> cùng trang thiết bị đảm bảo sử dụng tốt từ ngày ${formatDateVn(c.dayStart)}.</p>
            <p>2. Bên B thanh toán đầy đủ tiền phòng, tiền điện, nước theo hóa đơn hàng tháng của hệ thống SecondHome, giữ gìn vệ sinh và nội quy an ninh chung của khu trọ.</p>
            <p>3. Hợp đồng có hiệu lực ngay sau khi Bên B hoàn tất ký tên điện tử kèm xác thực mã OTP gửi qua Email trên hệ thống SecondHome.</p>

            <div class="a4-signatures-grid">
                <div class="a4-sig-box">
                    <strong>ĐẠI DIỆN BÊN A (CHỦ TRỌ)</strong>
                    <span class="a4-verified-stamp" style="margin:20px 0;">ĐÃ XÁC NHẬN TẠO TRÊN SECONDHOME</span>
                    <strong>${c.landlordName}</strong>
                </div>
                <div class="a4-sig-box">
                    <strong>ĐẠI DIỆN BÊN B (NGƯỜI THUÊ)</strong>
                    ${sigBlockTenant}
                    <strong>${c.tenantName}</strong>
                </div>
            </div>
        `;
    }

    function openPdfModal(contractObj) {
        if (!viewPdfModal || !a4ContractSheet) return;
        const html = buildA4ContractHtml(contractObj);
        a4ContractSheet.innerHTML = html;
        if (printOnlySheet) printOnlySheet.innerHTML = `<div class="a4-contract-sheet">${html}</div>`;
        viewPdfModal.hidden = false;
    }

    if (closePdfModalBtn) closePdfModalBtn.addEventListener('click', () => (viewPdfModal.hidden = true));
    if (viewPdfModal) {
        viewPdfModal.addEventListener('click', e => {
            if (e.target === viewPdfModal) viewPdfModal.hidden = true;
        });
    }
    if (printPdfBtn) {
        printPdfBtn.addEventListener('click', () => {
            window.print();
        });
    }

    /* ==========================================================================
       6. KÝ HỢP ĐỒNG ONLINE (HTML5 SIGNATURE CANVAS + OTP GMAIL)
       ========================================================================== */
    let isDrawing = false;
    let hasDrawnSignature = false;
    const sigCtx = signatureCanvas ? signatureCanvas.getContext('2d') : null;

    if (sigCtx && signatureCanvas) {
        sigCtx.strokeStyle = '#0f172a';
        sigCtx.lineWidth = 2.6;
        sigCtx.lineCap = 'round';
        sigCtx.lineJoin = 'round';

        function getCanvasPos(e) {
            const rect = signatureCanvas.getBoundingClientRect();
            const scaleX = signatureCanvas.width / rect.width;
            const scaleY = signatureCanvas.height / rect.height;
            const clientX = e.touches ? e.touches[0].clientX : e.clientX;
            const clientY = e.touches ? e.touches[0].clientY : e.clientY;
            return {
                x: (clientX - rect.left) * scaleX,
                y: (clientY - rect.top) * scaleY
            };
        }

        function startDraw(e) {
            e.preventDefault();
            isDrawing = true;
            hasDrawnSignature = true;
            if (sigPlaceholder) sigPlaceholder.hidden = true;
            const pos = getCanvasPos(e);
            sigCtx.beginPath();
            sigCtx.moveTo(pos.x, pos.y);
        }

        function moveDraw(e) {
            if (!isDrawing) return;
            e.preventDefault();
            const pos = getCanvasPos(e);
            sigCtx.lineTo(pos.x, pos.y);
            sigCtx.stroke();
        }

        function endDraw() {
            isDrawing = false;
        }

        signatureCanvas.addEventListener('mousedown', startDraw);
        signatureCanvas.addEventListener('mousemove', moveDraw);
        window.addEventListener('mouseup', endDraw);
        signatureCanvas.addEventListener('touchstart', startDraw, { passive: false });
        signatureCanvas.addEventListener('touchmove', moveDraw, { passive: false });
        window.addEventListener('touchend', endDraw);
    }

    function clearSignaturePad() {
        if (!sigCtx || !signatureCanvas) return;
        sigCtx.clearRect(0, 0, signatureCanvas.width, signatureCanvas.height);
        hasDrawnSignature = false;
        if (sigPlaceholder) sigPlaceholder.hidden = false;
    }

    if (clearSignatureBtn) clearSignatureBtn.addEventListener('click', clearSignaturePad);

    function openSignOnlineModal(contractObj) {
        if (!signContractModal) return;
        signTargetContractId.value = String(contractObj.contractID);
        signContractSummary.innerHTML = `Hợp đồng <strong>#${contractObj.contractID}</strong> — <strong>${contractObj.roomName}</strong> (${contractObj.motelName}) · Giá thuê <strong>${formatVnd(contractObj.rentPrice)}/tháng</strong> · Cọc <strong>${formatVnd(contractObj.deposit)}</strong>.`;
        signOtpInput.value = '';
        clearSignaturePad();
        signContractModal.hidden = false;
    }

    function closeSignOnlineModal() {
        if (signContractModal) signContractModal.hidden = true;
    }

    if (closeSignModalBtn) closeSignModalBtn.addEventListener('click', closeSignOnlineModal);
    if (cancelSignModalBtn) cancelSignModalBtn.addEventListener('click', closeSignOnlineModal);

    if (resendContractOtpBtn) {
        resendContractOtpBtn.addEventListener('click', async () => {
            const cid = Number(signTargetContractId.value) || 0;
            if (!cid) return;
            resendContractOtpBtn.disabled = true;
            try {
                const res = await fetch(`${CONTRACTS_API}?action=resend_otp`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ contractID: cid, userID: currentUser.userID })
                });
                const data = await res.json();
                showToast(data.message || 'Đã gửi lại mã OTP!');
            } catch (e) {
                showToast('Lỗi kết nối khi gửi lại mã OTP.');
            } finally {
                resendContractOtpBtn.disabled = false;
            }
        });
    }

    if (signContractForm) {
        signContractForm.addEventListener('submit', async e => {
            e.preventDefault();
            const cid = Number(signTargetContractId.value) || 0;
            const otp = signOtpInput ? signOtpInput.value.replace(/[^0-9]/g, '') : '';

            if (!hasDrawnSignature) {
                showToast('Vui lòng vẽ chữ ký tay của bạn vào khung chữ ký!');
                return;
            }
            if (otp.length !== 6) {
                showToast('Vui lòng nhập đủ 6 chữ số OTP đã gửi tới Email của bạn!');
                signOtpInput.focus();
                return;
            }
            if (agreeTermsCheckbox && !agreeTermsCheckbox.checked) {
                showToast('Bạn cần tích đồng ý điều khoản hợp đồng trước khi ký!');
                return;
            }

            const sigDataUrl = signatureCanvas.toDataURL('image/png');
            if (confirmSignBtn) confirmSignBtn.disabled = true;

            try {
                const res = await fetch(`${CONTRACTS_API}?action=sign_online`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        contractID: cid,
                        userID: currentUser.userID,
                        otpCode: otp,
                        signatureData: sigDataUrl
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Xác thực ký hợp đồng thất bại.');
                    return;
                }

                closeSignOnlineModal();
                showToast(data.message);
                await loadAllContracts(false);
                await loadLandlordOptions();
            } catch (err) {
                showToast('Lỗi kết nối máy chủ khi ký hợp đồng.');
            } finally {
                if (confirmSignBtn) confirmSignBtn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       7. TỪ CHỐI / KẾT THÚC (TRẢ PHÒNG) / HỦY ĐỀ XUẤT HỢP ĐỒNG
       ========================================================================== */
    async function rejectContract(contractID) {
        const reason = prompt('Nhập lý do từ chối đề xuất hợp đồng (tùy chọn):', '');
        if (reason === null) return;
        try {
            const res = await fetch(`${CONTRACTS_API}?action=reject`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ contractID, userID: currentUser.userID, reason })
            });
            const data = await res.json();
            showToast(data.message || 'Đã cập nhật.');
            await loadAllContracts(false);
        } catch (e) {
            showToast('Lỗi kết nối khi từ chối hợp đồng.');
        }
    }

    async function terminateContract(contractID) {
        if (!confirm(`Xác nhận kết thúc / thanh lý Hợp đồng #${contractID}? Phòng trọ sẽ tự động được giải phóng về trạng thái "Còn trống".`)) {
            return;
        }
        try {
            const res = await fetch(`${CONTRACTS_API}?action=terminate`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ contractID, userID: currentUser.userID })
            });
            const data = await res.json();
            showToast(data.message || 'Đã kết thúc hợp đồng.');
            await loadAllContracts(false);
            await loadLandlordOptions();
        } catch (e) {
            showToast('Lỗi kết nối khi kết thúc hợp đồng.');
        }
    }

    async function cancelContract(contractID) {
        if (!confirm(`Bạn có chắc muốn hủy đề xuất Hợp đồng #${contractID}?`)) return;
        try {
            const res = await fetch(`${CONTRACTS_API}?action=cancel`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ contractID, userID: currentUser.userID })
            });
            const data = await res.json();
            showToast(data.message || 'Đã hủy đề xuất.');
            await loadAllContracts(false);
            await loadLandlordOptions();
        } catch (e) {
            showToast('Lỗi kết nối khi hủy đề xuất hợp đồng.');
        }
    }

    /* ==========================================================================
       7B. MODAL ĐÁNH GIÁ 2 CHIỀU TRÊN HỢP ĐỒNG (CHỦ TRỌ ↔ NGƯỜI THUÊ)
       ========================================================================== */
    const peerReviewModal = document.getElementById('peerReviewModal');
    const closePeerReviewBtn = document.getElementById('closePeerReviewBtn');
    const cancelPeerReviewBtn = document.getElementById('cancelPeerReviewBtn');
    const peerReviewTitle = document.getElementById('peerReviewTitle');
    const peerReviewSubtitle = document.getElementById('peerReviewSubtitle');
    const peerStarPicker = document.getElementById('peerStarPicker');
    const peerStarLabel = document.getElementById('peerStarLabel');
    const peerQuickTags = document.getElementById('peerQuickTags');
    const peerReviewComment = document.getElementById('peerReviewComment');
    const peerReviewForm = document.getElementById('peerReviewForm');
    const submitPeerReviewBtn = document.getElementById('submitPeerReviewBtn');
    const submitPeerReviewText = document.getElementById('submitPeerReviewText');

    let activePeerContractId = 0;
    let activePeerRating = 5;

    const peerStarTexts = {
        1: '1 sao — Rất không hài lòng',
        2: '2 sao — Chưa tốt',
        3: '3 sao — Bình thường',
        4: '4 sao — Tốt, đáng tin cậy',
        5: '5 sao — Rất uy tín, tuyệt vời'
    };

    function paintPeerStars(val) {
        activePeerRating = val;
        if (peerStarPicker) {
            peerStarPicker.querySelectorAll('.peer-star-btn').forEach(btn => {
                const s = Number(btn.dataset.star);
                btn.style.color = s <= val ? '#f59e0b' : '#cbd5e1';
            });
        }
        if (peerStarLabel) peerStarLabel.textContent = peerStarTexts[val] || `${val} sao`;
    }

    if (peerStarPicker) {
        peerStarPicker.querySelectorAll('.peer-star-btn').forEach(btn => {
            btn.addEventListener('click', () => paintPeerStars(Number(btn.dataset.star)));
        });
    }

    function closePeerModal() {
        activePeerContractId = 0;
        if (peerReviewModal) peerReviewModal.hidden = true;
    }

    if (closePeerReviewBtn) closePeerReviewBtn.addEventListener('click', closePeerModal);
    if (cancelPeerReviewBtn) cancelPeerReviewBtn.addEventListener('click', closePeerModal);
    if (peerReviewModal) {
        peerReviewModal.addEventListener('click', e => {
            if (e.target === peerReviewModal) closePeerModal();
        });
    }

    function openPeerReviewModal(contract, perspective) {
        if (!peerReviewModal) return;
        activePeerContractId = contract.contractID;
        const isLandlordRatingTenant = perspective === 'landlord';
        const targetName = isLandlordRatingTenant ? contract.tenantName : contract.landlordName;
        const targetRole = isLandlordRatingTenant ? 'Người thuê' : 'Chủ trọ';

        if (peerReviewTitle) {
            peerReviewTitle.innerHTML = `<i class="fa-solid fa-star" style="color:#f59e0b;"></i> Đánh giá ${targetRole}: ${targetName}`;
        }
        if (peerReviewSubtitle) {
            peerReviewSubtitle.textContent = `Hợp đồng #${contract.contractID} · ${contract.roomName} (${contract.motelName})`;
        }

        const quickPresets = isLandlordRatingTenant
            ? ['Đóng tiền phòng đúng hạn', 'Giữ gìn phòng sạch sẽ', 'Tuân thủ nội quy tốt', 'Giao tiếp lịch sự, rõ ràng']
            : ['Chủ trọ nhiệt tình, dễ tính', 'Hỗ trợ sửa chữa sự cố nhanh', 'Minh bạch tiền điện nước & cọc', 'An ninh khu trọ tốt'];

        if (peerQuickTags) {
            peerQuickTags.innerHTML = quickPresets
                .map(
                    txt =>
                        `<button type="button" class="peer-qtag" style="padding:4px 10px; border-radius:999px; border:1px solid var(--border-light); background:var(--bg-soft); color:var(--text-sub); font-size:0.75rem; font-weight:600; cursor:pointer;">+ ${txt}</button>`
                )
                .join('');
            peerQuickTags.querySelectorAll('.peer-qtag').forEach(btn => {
                btn.addEventListener('click', () => {
                    const phrase = btn.textContent.replace(/^\+\s*/, '');
                    const cur = peerReviewComment.value.trim();
                    if (!cur.includes(phrase)) {
                        peerReviewComment.value = cur ? `${cur}. ${phrase}` : phrase;
                    }
                    peerReviewComment.focus();
                });
            });
        }

        if (contract.myPeerReview) {
            paintPeerStars(Number(contract.myPeerReview.rating) || 5);
            if (peerReviewComment) peerReviewComment.value = contract.myPeerReview.comment || '';
            if (submitPeerReviewText) submitPeerReviewText.textContent = 'Cập Nhật Đánh Giá';
        } else {
            paintPeerStars(5);
            if (peerReviewComment) peerReviewComment.value = '';
            if (submitPeerReviewText) submitPeerReviewText.textContent = 'Gửi Đánh Giá';
        }

        peerReviewModal.hidden = false;
    }

    if (peerReviewForm) {
        peerReviewForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (!activePeerContractId) return;
            const comment = peerReviewComment ? peerReviewComment.value.trim() : '';
            if (comment.length < 3) {
                showToast('Vui lòng nhập nhận xét (tối thiểu 3 ký tự)!');
                if (peerReviewComment) peerReviewComment.focus();
                return;
            }
            if (submitPeerReviewBtn) submitPeerReviewBtn.disabled = true;
            try {
                const res = await fetch('../../../Backend/api/reviews.php?action=submit_user_review', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        reviewerID: currentUser.userID,
                        contractID: activePeerContractId,
                        rating: activePeerRating,
                        comment
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể gửi đánh giá.');
                    return;
                }
                closePeerModal();
                showToast(data.message);
                await loadAllContracts(false);
            } catch (err) {
                showToast('Lỗi kết nối máy chủ khi gửi đánh giá.');
            } finally {
                if (submitPeerReviewBtn) submitPeerReviewBtn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       7C. MODAL NGƯỜI THUÊ YÊU CẦU TRẢ PHÒNG & HỦY YÊU CẦU
       ========================================================================== */
    const requestTerminateModal = document.getElementById('requestTerminateModal');
    const closeReqTermBtn = document.getElementById('closeReqTermBtn');
    const cancelReqTermBtn = document.getElementById('cancelReqTermBtn');
    const reqTermSubtitle = document.getElementById('reqTermSubtitle');
    const reqTermDateInput = document.getElementById('reqTermDateInput');
    const reqTermReasonInput = document.getElementById('reqTermReasonInput');
    const requestTerminateForm = document.getElementById('requestTerminateForm');
    const submitReqTermBtn = document.getElementById('submitReqTermBtn');
    let activeReqTermContractId = 0;

    function closeReqTermModal() {
        activeReqTermContractId = 0;
        if (requestTerminateModal) requestTerminateModal.hidden = true;
    }

    if (closeReqTermBtn) closeReqTermBtn.addEventListener('click', closeReqTermModal);
    if (cancelReqTermBtn) cancelReqTermBtn.addEventListener('click', closeReqTermModal);
    if (requestTerminateModal) {
        requestTerminateModal.addEventListener('click', e => {
            if (e.target === requestTerminateModal) closeReqTermModal();
        });
    }

    function openReqTermModal(c) {
        if (!requestTerminateModal) return;
        activeReqTermContractId = c.contractID;
        if (reqTermSubtitle) reqTermSubtitle.textContent = `Hợp đồng #${c.contractID} · ${c.roomName} (${c.motelName})`;
        if (reqTermDateInput) reqTermDateInput.value = '';
        if (reqTermReasonInput) reqTermReasonInput.value = '';
        requestTerminateModal.hidden = false;
    }

    if (requestTerminateForm) {
        requestTerminateForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (!activeReqTermContractId) return;
            const reason = reqTermReasonInput ? reqTermReasonInput.value.trim() : '';
            if (reason.length < 3) {
                showToast('Vui lòng nhập lý do trả phòng (tối thiểu 3 ký tự)!');
                if (reqTermReasonInput) reqTermReasonInput.focus();
                return;
            }
            if (submitReqTermBtn) submitReqTermBtn.disabled = true;
            try {
                const res = await fetch(`${CONTRACTS_API}?action=request_terminate`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: currentUser.userID,
                        contractID: activeReqTermContractId,
                        expectedDate: reqTermDateInput ? reqTermDateInput.value : '',
                        reason
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể gửi yêu cầu trả phòng.');
                    return;
                }
                closeReqTermModal();
                showToast(data.message);
                await loadAllContracts(false);
            } catch (err) {
                showToast('Lỗi kết nối khi gửi yêu cầu trả phòng.');
            } finally {
                if (submitReqTermBtn) submitReqTermBtn.disabled = false;
            }
        });
    }

    async function cancelTenantTerminateRequest(contractID) {
        if (!confirm(`Bạn muốn hủy yêu cầu trả phòng cho Hợp đồng #${contractID} và tiếp tục thuê bình thường?`)) return;
        try {
            const res = await fetch(`${CONTRACTS_API}?action=cancel_terminate_request`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ userID: currentUser.userID, contractID })
            });
            const data = await res.json();
            showToast(data.message || 'Đã hủy yêu cầu trả phòng.');
            await loadAllContracts(false);
        } catch (err) {
            showToast('Lỗi kết nối khi hủy yêu cầu trả phòng.');
        }
    }

    /* ==========================================================================
       7C. MODAL GIA HẠN THỜI HẠN HỢP ĐỒNG (CHỦ TRỌ)
       ========================================================================== */
    const renewContractModal = document.getElementById('renewContractModal');
    const closeRenewModalBtn = document.getElementById('closeRenewModalBtn');
    const cancelRenewModalBtn = document.getElementById('cancelRenewModalBtn');
    const renewModalSubtitle = document.getElementById('renewModalSubtitle');
    const renewContractForm = document.getElementById('renewContractForm');
    const renewNewDayEndInput = document.getElementById('renewNewDayEndInput');
    const renewQuickBtns = document.getElementById('renewQuickBtns');
    const submitRenewContractBtn = document.getElementById('submitRenewContractBtn');
    let activeRenewContract = null;

    function addMonthsToDateStr(baseDateStr, months) {
        const today = new Date();
        let d = baseDateStr ? new Date(baseDateStr + 'T00:00:00') : new Date();
        if (isNaN(d.getTime()) || d < today) d = today;
        d.setMonth(d.getMonth() + months);
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    }

    function openRenewModal(contract) {
        if (!renewContractModal) return;
        activeRenewContract = contract;
        if (renewModalSubtitle) {
            renewModalSubtitle.textContent = `Hợp đồng #${contract.contractID} · ${contract.roomName} (${contract.motelName}) — Hạn cũ: ${contract.dayEnd ? formatDateVn(contract.dayEnd) : 'Không thời hạn'}`;
        }
        if (renewNewDayEndInput) {
            renewNewDayEndInput.value = addMonthsToDateStr(contract.dayEnd || '', 6);
        }
        renewContractModal.hidden = false;
    }

    function closeRenewModal() {
        if (renewContractModal) renewContractModal.hidden = true;
        activeRenewContract = null;
    }

    if (closeRenewModalBtn) closeRenewModalBtn.addEventListener('click', closeRenewModal);
    if (cancelRenewModalBtn) cancelRenewModalBtn.addEventListener('click', closeRenewModal);
    if (renewQuickBtns) {
        renewQuickBtns.querySelectorAll('[data-add-months]').forEach(btn => {
            btn.addEventListener('click', () => {
                const m = Number(btn.dataset.addMonths) || 6;
                if (renewNewDayEndInput && activeRenewContract) {
                    renewNewDayEndInput.value = addMonthsToDateStr(activeRenewContract.dayEnd || '', m);
                }
            });
        });
    }

    if (renewContractForm) {
        renewContractForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (!activeRenewContract) return;
            const newDayEnd = renewNewDayEndInput ? renewNewDayEndInput.value.trim() : '';
            if (!newDayEnd) {
                showToast('Vui lòng chọn ngày kết thúc mới để gia hạn!');
                return;
            }
            if (submitRenewContractBtn) submitRenewContractBtn.disabled = true;
            try {
                const res = await fetch(`${CONTRACTS_API}?action=renew`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: currentUser.userID,
                        contractID: activeRenewContract.contractID,
                        newDayEnd
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể gia hạn hợp đồng.');
                    return;
                }
                closeRenewModal();
                showToast(data.message);
                await loadAllContracts(false);
            } catch (err) {
                showToast('Lỗi kết nối khi gia hạn hợp đồng.');
            } finally {
                if (submitRenewContractBtn) submitRenewContractBtn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       8. TOAST & TỰ ĐỘNG ĐỒNG BỘ NGẦM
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

    loadLandlordOptions();
    loadAllContracts(false);

    setInterval(() => {
        if (document.hidden || isAnyModalOpen()) return;
        loadAllContracts(true);
    }, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !isAnyModalOpen()) {
            loadAllContracts(true);
        }
    });
});
