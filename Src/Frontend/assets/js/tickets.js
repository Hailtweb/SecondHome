/**
 * SecondHome - Incident Report (Ticket) Management Logic (Connected to PHP/MySQL)
 * File: Src/Frontend/assets/js/tickets.js
 * Kết nối trực tiếp API: ../../../Backend/api/tickets.php
 * - Người thuê: Chọn phòng đang thuê, gửi phiếu sự cố kèm nhiều ảnh/video hiện trường, theo dõi phản hồi & chi phí
 * - Chủ trọ: Tiếp nhận sự cố, phóng to xem ảnh hiện trường, phản hồi phương án, xác định bên chịu chi phí & cập nhật trạng thái
 * - Auto-Polling ngầm mỗi 5 giây (không cần F5)
 */

document.addEventListener('DOMContentLoaded', () => {
    const TICKETS_API = '../../../Backend/api/tickets.php';

    const currentUserName = document.getElementById('currentUserName');
    const currentUserRole = document.getElementById('currentUserRole');
    const statOpenTickets = document.getElementById('statOpenTickets');
    const statInProgressTickets = document.getElementById('statInProgressTickets');
    const statResolvedTickets = document.getElementById('statResolvedTickets');

    const tabTenantMode = document.getElementById('tabTenantMode');
    const tabLandlordMode = document.getElementById('tabLandlordMode');
    const badgeTenantTickets = document.getElementById('badgeTenantTickets');
    const badgeLandlordOpen = document.getElementById('badgeLandlordOpen');
    const tenantWorkspace = document.getElementById('tenantWorkspace');
    const landlordWorkspace = document.getElementById('landlordWorkspace');

    // Tenant Create Ticket Form
    const createTicketForm = document.getElementById('createTicketForm');
    const ticketRoomSelect = document.getElementById('ticketRoomSelect');
    const ticketRoomHint = document.getElementById('ticketRoomHint');
    const ticketTitleInput = document.getElementById('ticketTitleInput');
    const ticketDetailsInput = document.getElementById('ticketDetailsInput');
    const ticketMediaInput = document.getElementById('ticketMediaInput');
    const ticketPreviewsGrid = document.getElementById('ticketPreviewsGrid');
    const submitTicketBtn = document.getElementById('submitTicketBtn');

    // Lists
    const tenantTicketsCount = document.getElementById('tenantTicketsCount');
    const tenantTicketFilter = document.getElementById('tenantTicketFilter');
    const tenantTicketsList = document.getElementById('tenantTicketsList');
    const landlordTicketsCount = document.getElementById('landlordTicketsCount');
    const landlordTicketFilter = document.getElementById('landlordTicketFilter');
    const landlordTicketsList = document.getElementById('landlordTicketsList');

    // Reply Modal (Landlord)
    const replyTicketModal = document.getElementById('replyTicketModal');
    const closeReplyModalBtn = document.getElementById('closeReplyModalBtn');
    const cancelReplyModalBtn = document.getElementById('cancelReplyModalBtn');
    const replyTicketSummary = document.getElementById('replyTicketSummary');
    const replyTicketForm = document.getElementById('replyTicketForm');
    const replyTargetTicketId = document.getElementById('replyTargetTicketId');
    const replyStatusSelect = document.getElementById('replyStatusSelect');
    const replyCostPendingHint = document.getElementById('replyCostPendingHint');
    const replyCostSection = document.getElementById('replyCostSection');
    const replyBilledLockNote = document.getElementById('replyBilledLockNote');
    const replyBilledLockText = document.getElementById('replyBilledLockText');
    const replyCostBearerSelect = document.getElementById('replyCostBearerSelect');
    const replyRepairCostInput = document.getElementById('replyRepairCostInput');
    const replySharePercentWrap = document.getElementById('replySharePercentWrap');
    const replyTenantShareInput = document.getElementById('replyTenantShareInput');
    const shareQuickChips = document.getElementById('shareQuickChips');
    const replyCostPreviewBox = document.getElementById('replyCostPreviewBox');
    const replyTextInput = document.getElementById('replyTextInput');
    const confirmReplyBtn = document.getElementById('confirmReplyBtn');
    let currentReplyBilledInvoiceID = null;

    // Lightbox
    const ticketLightboxModal = document.getElementById('ticketLightboxModal');
    const closeTicketLightboxBtn = document.getElementById('closeTicketLightboxBtn');
    const ticketLightboxStage = document.getElementById('ticketLightboxStage');

    const toastBox = document.getElementById('toastBox');

    let selectedFiles = [];
    let tenantTicketsCache = [];
    let landlordTicketsCache = [];
    let lastTicketsSig = '';
    let tenantFilterSt = 'all';
    let landlordFilterSt = 'all';

    function getLoggedUser() {
        try {
            const raw = localStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function resolveMediaUrl(url) {
        if (!url) return '../../../../img/logo.jpg';
        if (url.startsWith('blob:') || url.startsWith('data:') || url.startsWith('http://') || url.startsWith('https://')) return url;
        return '../../../../' + url.replace(/^\/+/, '');
    }

    function formatVnd(amount) {
        return (Number(amount) || 0).toLocaleString('vi-VN') + ' đ';
    }

    function isAnyModalOpen() {
        return (
            (replyTicketModal && !replyTicketModal.hidden) ||
            (ticketLightboxModal && !ticketLightboxModal.hidden)
        );
    }

    const currentUser = getLoggedUser();
    if (!currentUser || !currentUser.userID) {
        showToast('Vui lòng đăng nhập tài khoản để gửi & theo dõi sự cố!');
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

    let currentMode = isLandlordOrAdmin ? 'landlord' : 'tenant';
    if (tabLandlordMode) tabLandlordMode.hidden = !isLandlordOrAdmin;

    if (isAdminSupervisor) {
        if (tabLandlordMode) {
            const oldB = tabLandlordMode.querySelector('.m-badge');
            tabLandlordMode.innerHTML = `<i class="fa-solid fa-shield-halved"></i> Giám sát Sự cố toàn hệ thống `;
            if (oldB) tabLandlordMode.appendChild(oldB);
        }
        if (tabTenantMode) tabTenantMode.hidden = true;
        const listPanel = document.querySelector('#landlordWorkspace .tickets-list-panel');
        if (listPanel && !document.getElementById('adminSupervisionBanner')) {
            const note = document.createElement('div');
            note.id = 'adminSupervisionBanner';
            note.style.cssText = 'margin-bottom:14px; padding:11px 14px; border-radius:12px; background:rgba(12,87,118,0.09); border:1px solid rgba(45,153,174,0.32); font-size:0.82rem; color:var(--text-sub); display:flex; align-items:center; gap:9px;';
            note.innerHTML = '<i class="fa-solid fa-shield-halved" style="color:#0C5776; font-size:1rem;"></i><span><strong>Chế độ Giám sát Quản trị viên (Chỉ xem):</strong> Bạn theo dõi được toàn bộ phiếu sự cố & tiến độ xử lý của các khu trọ — không phản hồi hay chốt chi phí thay Chủ trọ.</span>';
            listPanel.insertBefore(note, listPanel.firstChild);
        }
    }

    function switchMode(mode) {
        currentMode = mode;
        if (tabTenantMode) tabTenantMode.classList.toggle('active', mode === 'tenant');
        if (tabLandlordMode) tabLandlordMode.classList.toggle('active', mode === 'landlord');
        if (tenantWorkspace) tenantWorkspace.hidden = mode !== 'tenant';
        if (landlordWorkspace) landlordWorkspace.hidden = mode !== 'landlord';
    }

    if (tabTenantMode) tabTenantMode.addEventListener('click', () => switchMode('tenant'));
    if (tabLandlordMode) tabLandlordMode.addEventListener('click', () => switchMode('landlord'));
    switchMode(currentMode);

    /* ==========================================================================
       1. TẢI DANH SÁCH PHÒNG ĐANG THUÊ CỦA NGƯỜI THUÊ & UPLOAD ẢNH SỰ CỐ
       ========================================================================== */
    async function loadTenantActiveRooms() {
        try {
            const res = await fetch(`${TICKETS_API}?action=tenant_rooms&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const rooms = Array.isArray(data.rooms) ? data.rooms : [];
            if (ticketRoomSelect) {
                ticketRoomSelect.innerHTML =
                    `<option value="">-- Chọn phòng bạn đang thuê (${rooms.length}) --</option>` +
                    rooms.map(r => `<option value="${r.roomID}">${r.roomName} — ${r.motelName}</option>`).join('');
                if (rooms.length === 1) {
                    ticketRoomSelect.value = String(rooms[0].roomID);
                }
            }
            if (ticketRoomHint) {
                ticketRoomHint.textContent =
                    rooms.length > 0
                        ? 'Bạn có thể gửi báo cáo sự cố kèm ảnh cho phòng đang thuê.'
                        : 'Bạn hiện chưa có hợp đồng thuê phòng nào đang hiệu lực để báo sự cố.';
            }
        } catch (e) {}
    }

    function renderSelectedPreviews() {
        if (!ticketPreviewsGrid) return;
        ticketPreviewsGrid.innerHTML = selectedFiles
            .map((item, idx) => {
                const el = item.isVideo
                    ? `<video src="${item.url}" muted preload="metadata"></video>`
                    : `<img src="${item.url}" alt="Ảnh sự cố ${idx + 1}">`;
                return `
                    <div class="t-prev-item">
                        ${el}
                        <button type="button" class="t-prev-remove" data-rm-idx="${idx}"><i class="fa-solid fa-xmark"></i></button>
                    </div>
                `;
            })
            .join('');

        ticketPreviewsGrid.querySelectorAll('[data-rm-idx]').forEach(btn => {
            btn.addEventListener('click', () => {
                selectedFiles.splice(Number(btn.dataset.rmIdx), 1);
                renderSelectedPreviews();
            });
        });
    }

    if (ticketMediaInput) {
        ticketMediaInput.addEventListener('change', () => {
            const files = Array.from(ticketMediaInput.files || []);
            files.forEach(file => {
                const isVideo = file.type.startsWith('video/') || /\.(mp4|webm|mov)$/i.test(file.name);
                selectedFiles.push({ file, isVideo, url: URL.createObjectURL(file) });
            });
            renderSelectedPreviews();
            ticketMediaInput.value = '';
        });
    }

    if (createTicketForm) {
        createTicketForm.addEventListener('submit', async e => {
            e.preventDefault();
            const roomID = Number(ticketRoomSelect.value) || 0;
            const title = ticketTitleInput.value.trim();
            const issueDetails = ticketDetailsInput.value.trim();

            if (!roomID) {
                showToast('Vui lòng chọn Phòng bạn đang thuê!');
                return;
            }
            if (title.length < 3) {
                showToast('Vui lòng nhập Tiêu đề sự cố!');
                ticketTitleInput.focus();
                return;
            }
            if (issueDetails.length < 5) {
                showToast('Vui lòng mô tả chi tiết sự cố!');
                ticketDetailsInput.focus();
                return;
            }

            if (submitTicketBtn) submitTicketBtn.disabled = true;
            try {
                const fd = new FormData();
                fd.append('userID', String(currentUser.userID));
                fd.append('roomID', String(roomID));
                fd.append('title', title);
                fd.append('issueDetails', issueDetails);
                selectedFiles.forEach(item => fd.append('ticketMedia[]', item.file));

                const res = await fetch(`${TICKETS_API}?action=create`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể gửi phiếu sự cố.');
                    return;
                }

                createTicketForm.reset();
                selectedFiles = [];
                renderSelectedPreviews();
                await loadTenantActiveRooms();
                await loadAllTickets(false);
                showToast(data.message);
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL.');
            } finally {
                if (submitTicketBtn) submitTicketBtn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       2. TẢI & HIỂN THỊ DANH SÁCH SỰ CỐ (NGƯỜI THUÊ & CHỦ TRỌ)
       ========================================================================== */
    async function loadAllTickets(isBackgroundPoll = false) {
        try {
            const res = await fetch(`${TICKETS_API}?action=my_tickets&userID=${currentUser.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const tList = Array.isArray(data.tenantTickets) ? data.tenantTickets : [];
            const lList = Array.isArray(data.landlordTickets) ? data.landlordTickets : [];
            const newSig = JSON.stringify({ tList, lList });

            if (isBackgroundPoll && newSig === lastTicketsSig) return;

            if (isBackgroundPoll && lastTicketsSig !== '') {
                showToast('Danh sách phiếu sự cố vừa được tự động cập nhật.');
            }

            tenantTicketsCache = tList;
            landlordTicketsCache = lList;
            lastTicketsSig = newSig;

            renderStats();
            renderTenantTickets();
            renderLandlordTickets();
        } catch (e) {}
    }

    function renderStats() {
        const primary = isLandlordOrAdmin ? landlordTicketsCache : tenantTicketsCache;
        if (statOpenTickets) statOpenTickets.textContent = primary.filter(t => t.status === 'open').length;
        if (statInProgressTickets) statInProgressTickets.textContent = primary.filter(t => t.status === 'in_progress').length;
        if (statResolvedTickets) statResolvedTickets.textContent = primary.filter(t => t.status === 'resolved').length;

        if (badgeTenantTickets) badgeTenantTickets.textContent = tenantTicketsCache.length;
        if (badgeLandlordOpen) badgeLandlordOpen.textContent = landlordTicketsCache.filter(t => t.status !== 'resolved').length;
    }

    function getStatusChip(status) {
        if (status === 'resolved') return '<span class="t-status-chip resolved"><i class="fa-solid fa-circle-check"></i> Đã hoàn thành</span>';
        if (status === 'in_progress') return '<span class="t-status-chip in_progress"><i class="fa-solid fa-screwdriver-wrench"></i> Đang sửa chữa</span>';
        return '<span class="t-status-chip open"><i class="fa-solid fa-circle-exclamation"></i> Mới gửi / Chờ xử lý</span>';
    }

    function getBearerLabel(bearer, tenantSharePercent = 0) {
        if (bearer === 'shared') {
            const pct = Number(tenantSharePercent) || 50;
            return `Chia tỷ lệ (Người thuê ${pct}% · Chủ trọ ${100 - pct}%)`;
        }
        const map = {
            landlord: 'Chủ trọ chịu (100%)',
            tenant: 'Người thuê chịu (100%)',
            none: 'Không phát sinh chi phí'
        };
        return map[bearer] || 'Chưa chốt chi phí';
    }

    function buildTicketCardHtml(t, perspective) {
        const mediaArr = t.media || [];
        const mediaHtml =
            mediaArr.length > 0
                ? `<div class="tc-media-row">
                    ${mediaArr
                        .map(m => {
                            const url = resolveMediaUrl(m.fileUrl);
                            return m.fileType === 'video'
                                ? `<div class="tc-media-thumb" data-zoom-url="${url}" data-zoom-type="video"><video src="${url}" muted preload="metadata"></video></div>`
                                : `<div class="tc-media-thumb" data-zoom-url="${url}" data-zoom-type="image" title="Nhấn để phóng to"><img src="${url}" alt="Ảnh sự cố"></div>`;
                        })
                        .join('')}
                   </div>`
                : '';

        let costPillsHtml = '';
        if (t.status !== 'resolved') {
            costPillsHtml = `<span class="cost-pill"><i class="fa-regular fa-clock"></i> Chưa chốt chi phí (đang xử lý)</span>`;
        } else {
            const pills = [
                `<span class="cost-pill"><i class="fa-solid fa-scale-balanced"></i> ${getBearerLabel(t.costBearer, t.tenantSharePercent)}</span>`
            ];
            if (Number(t.repairCost) > 0) {
                pills.push(`<span class="cost-pill"><i class="fa-solid fa-coins"></i> Tổng chi phí: ${formatVnd(t.repairCost)}</span>`);
            }
            if (Number(t.tenantCostAmount) > 0) {
                pills.push(`<span class="cost-pill pill-tenant-pay"><i class="fa-solid fa-user-tag"></i> Người thuê chịu: ${formatVnd(t.tenantCostAmount)}</span>`);
                if (t.billedInvoiceID) {
                    pills.push(`<span class="cost-pill pill-billed-ok"><i class="fa-solid fa-file-invoice-dollar"></i> Đã gộp vào HĐ #${t.billedInvoiceID}</span>`);
                } else {
                    pills.push(`<span class="cost-pill pill-tenant-pay"><i class="fa-solid fa-hourglass-half"></i> Chờ gộp vào hóa đơn kỳ tới</span>`);
                }
            }
            costPillsHtml = pills.join('');
        }

        const replyHtml = t.landlordReply
            ? `<div class="tc-reply-box">
                    <strong><i class="fa-solid fa-reply"></i> Phản hồi của Chủ trọ (${t.landlordName}):</strong>
                    <p style="margin-top:4px;">${t.landlordReply}</p>
                    <div class="tc-cost-pills">${costPillsHtml}</div>
               </div>`
            : `<p style="font-size:0.82rem; color:#94a3b8; margin-bottom:10px;"><i class="fa-regular fa-hourglass"></i> Đang chờ Chủ trọ tiếp nhận và phản hồi phương án sửa chữa...</p>`;

        const personMeta =
            perspective === 'landlord'
                ? `Người báo: <strong>${t.tenantName}</strong> (${t.tenantPhone || t.tenantEmail})`
                : `Chủ trọ phụ trách: <strong>${t.landlordName}</strong> (${t.landlordPhone || '—'})`;

        const actionBtn =
            perspective === 'landlord' && !isAdminSupervisor
                ? `<button type="button" class="btn-reply-ticket" data-reply-tid="${t.ticketID}">
                        <i class="fa-solid fa-screwdriver-wrench"></i> ${t.landlordReply ? 'Cập nhật xử lý' : 'Phản hồi & Xử lý'}
                   </button>`
                : '';

        return `
            <article class="ticket-card">
                <div class="tc-header">
                    <div>
                        <h3>#${t.ticketID} — ${t.title}</h3>
                        <p><i class="fa-solid fa-door-open" style="color:#c2410c;"></i> <strong>${t.roomName}</strong> (${t.motelName}) &nbsp;·&nbsp; ${personMeta}</p>
                    </div>
                    ${getStatusChip(t.status)}
                </div>

                <div class="tc-issue-box">${t.issueDetails}</div>
                ${mediaHtml}
                ${replyHtml}

                <div class="tc-footer">
                    <span style="font-size:0.78rem; color:var(--text-muted);">Địa chỉ: ${t.motelAddress}</span>
                    ${actionBtn}
                </div>
            </article>
        `;
    }

    function bindTicketEvents(container, list) {
        if (!container) return;
        container.querySelectorAll('[data-zoom-url]').forEach(el => {
            el.addEventListener('click', () => {
                if (!ticketLightboxModal || !ticketLightboxStage) return;
                const url = el.dataset.zoomUrl;
                const type = el.dataset.zoomType;
                ticketLightboxStage.innerHTML =
                    type === 'video'
                        ? `<video src="${url}" controls autoplay></video>`
                        : `<img src="${url}" alt="Ảnh sự cố phóng to">`;
                ticketLightboxModal.hidden = false;
            });
        });

        container.querySelectorAll('[data-reply-tid]').forEach(btn => {
            btn.addEventListener('click', () => {
                const found = list.find(t => t.ticketID === Number(btn.dataset.replyTid));
                if (found) openReplyModal(found);
            });
        });
    }

    function renderTenantTickets() {
        if (!tenantTicketsList) return;
        if (tenantTicketsCount) tenantTicketsCount.textContent = `(${tenantTicketsCache.length})`;

        const filtered =
            tenantFilterSt === 'all' ? tenantTicketsCache : tenantTicketsCache.filter(t => t.status === tenantFilterSt);

        if (filtered.length === 0) {
            tenantTicketsList.innerHTML = `
                <div class="empty-tickets-box">
                    <i class="fa-solid fa-clipboard-check"></i>
                    <h4>Chưa có phiếu báo cáo sự cố nào</h4>
                    <p>Nếu thiết bị trong phòng có hư hỏng (điện, nước, máy lạnh...), bạn hãy dùng biểu mẫu bên trái để gửi báo cáo ngay cho Chủ trọ nhé!</p>
                </div>
            `;
            return;
        }

        tenantTicketsList.innerHTML = filtered.map(t => buildTicketCardHtml(t, 'tenant')).join('');
        bindTicketEvents(tenantTicketsList, tenantTicketsCache);
    }

    function renderLandlordTickets() {
        if (!landlordTicketsList) return;
        if (landlordTicketsCount) landlordTicketsCount.textContent = `(${landlordTicketsCache.length})`;

        const filtered =
            landlordFilterSt === 'all' ? landlordTicketsCache : landlordTicketsCache.filter(t => t.status === landlordFilterSt);

        if (filtered.length === 0) {
            landlordTicketsList.innerHTML = `
                <div class="empty-tickets-box">
                    <i class="fa-solid fa-shield-check"></i>
                    <h4>Không có phiếu sự cố nào trong danh mục này</h4>
                    <p>Khi Người thuê báo hỏng thiết bị trong phòng, phiếu kèm ảnh chụp hiện trường sẽ lập tức hiển thị tại đây.</p>
                </div>
            `;
            return;
        }

        landlordTicketsList.innerHTML = filtered.map(t => buildTicketCardHtml(t, 'landlord')).join('');
        bindTicketEvents(landlordTicketsList, landlordTicketsCache);
    }

    if (tenantTicketFilter) {
        tenantTicketFilter.querySelectorAll('.sf-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                tenantTicketFilter.querySelectorAll('.sf-pill').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                tenantFilterSt = btn.dataset.st;
                renderTenantTickets();
            });
        });
    }

    if (landlordTicketFilter) {
        landlordTicketFilter.querySelectorAll('.sf-pill').forEach(btn => {
            btn.addEventListener('click', () => {
                landlordTicketFilter.querySelectorAll('.sf-pill').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                landlordFilterSt = btn.dataset.st;
                renderLandlordTickets();
            });
        });
    }

    /* ==========================================================================
       3. MODAL CHỦ TRỌ PHẢN HỒI & CẬP NHẬT SỰ CỐ
       ========================================================================== */
    function syncReplyCostModalUI() {
        const st = replyStatusSelect ? replyStatusSelect.value : 'in_progress';
        const isResolved = st === 'resolved';
        const isLockedByInvoice = Boolean(currentReplyBilledInvoiceID);

        if (replyStatusSelect) replyStatusSelect.disabled = isLockedByInvoice;
        if (replyCostPendingHint) replyCostPendingHint.hidden = isResolved;
        if (replyCostSection) replyCostSection.hidden = !isResolved;

        if (replyBilledLockNote) {
            replyBilledLockNote.hidden = !isLockedByInvoice;
            if (isLockedByInvoice && replyBilledLockText) {
                replyBilledLockText.textContent = `Phiếu sự cố này đã được gộp vào Hóa đơn #${currentReplyBilledInvoiceID} nên không thể thay đổi chi phí (bạn vẫn có thể cập nhật nội dung phản hồi).`;
            }
        }

        if (!isResolved) return;

        const bearer = replyCostBearerSelect ? replyCostBearerSelect.value : 'none';
        const isNone = bearer === 'none';
        const isShared = bearer === 'shared';

        if (replyCostBearerSelect) replyCostBearerSelect.disabled = isLockedByInvoice;

        if (replyRepairCostInput) {
            if (isNone) {
                replyRepairCostInput.value = '0';
                replyRepairCostInput.disabled = true;
            } else {
                replyRepairCostInput.disabled = isLockedByInvoice;
            }
        }

        if (replySharePercentWrap) replySharePercentWrap.hidden = !isShared;
        if (replyTenantShareInput) replyTenantShareInput.disabled = isLockedByInvoice;

        const pctVal = Math.min(99, Math.max(1, Number(replyTenantShareInput ? replyTenantShareInput.value : 50) || 50));
        if (shareQuickChips) {
            shareQuickChips.querySelectorAll('.share-chip').forEach(ch => {
                ch.classList.toggle('active', Number(ch.dataset.pct) === pctVal);
                ch.disabled = isLockedByInvoice;
            });
        }

        if (replyCostPreviewBox) {
            const totalCost = Math.max(0, Number(replyRepairCostInput ? replyRepairCostInput.value : 0) || 0);
            if (isNone || totalCost <= 0) {
                replyCostPreviewBox.hidden = true;
            } else {
                const tenantPct = bearer === 'tenant' ? 100 : bearer === 'shared' ? pctVal : 0;
                const landlordPct = 100 - tenantPct;
                const tenantAmt = Math.round((totalCost * tenantPct) / 100);
                const landlordAmt = Math.max(0, totalCost - tenantAmt);

                replyCostPreviewBox.hidden = false;
                replyCostPreviewBox.innerHTML = `
                    <div>
                        <i class="fa-solid fa-calculator"></i>
                        <strong>Người thuê chịu (${tenantPct}%):</strong> <span style="color:#d97706; font-weight:800;">${formatVnd(tenantAmt)}</span>
                        &nbsp;·&nbsp;
                        <strong>Chủ trọ chịu (${landlordPct}%):</strong> <strong>${formatVnd(landlordAmt)}</strong>
                    </div>
                    ${
                        tenantAmt > 0
                            ? `<div style="margin-top:4px; font-size:0.76rem; color:var(--text-sub);"><i class="fa-solid fa-lightbulb"></i> Khi bạn lập Hóa đơn kỳ tới cho phòng này, hệ thống sẽ tự động nhắc gộp <strong>${formatVnd(tenantAmt)}</strong> vào mục Phụ phí.</div>`
                            : `<div style="margin-top:4px; font-size:0.76rem; color:var(--text-sub);">Chủ trọ tự chi trả — không cộng vào hóa đơn của Người thuê.</div>`
                    }
                `;
            }
        }
    }

    if (replyStatusSelect) replyStatusSelect.addEventListener('change', syncReplyCostModalUI);
    if (replyCostBearerSelect) replyCostBearerSelect.addEventListener('change', syncReplyCostModalUI);
    if (replyRepairCostInput) replyRepairCostInput.addEventListener('input', syncReplyCostModalUI);
    if (replyTenantShareInput) replyTenantShareInput.addEventListener('input', syncReplyCostModalUI);
    if (shareQuickChips) {
        shareQuickChips.querySelectorAll('.share-chip').forEach(btn => {
            btn.addEventListener('click', () => {
                if (replyTenantShareInput && !replyTenantShareInput.disabled) {
                    replyTenantShareInput.value = String(btn.dataset.pct);
                    syncReplyCostModalUI();
                }
            });
        });
    }

    function openReplyModal(ticket) {
        if (!replyTicketModal) return;
        currentReplyBilledInvoiceID = ticket.billedInvoiceID || null;
        replyTargetTicketId.value = String(ticket.ticketID);
        replyTicketSummary.innerHTML = `Phiếu <strong>#${ticket.ticketID}</strong>: "${ticket.title}" — <strong>${ticket.roomName}</strong> (${ticket.motelName})`;
        replyStatusSelect.value = ticket.status === 'open' ? 'in_progress' : ticket.status;
        replyCostBearerSelect.value = ticket.costBearer || 'none';
        replyRepairCostInput.value = String(Math.round(ticket.repairCost || 0));
        if (replyTenantShareInput) {
            replyTenantShareInput.value = String(
                ticket.costBearer === 'shared' && Number(ticket.tenantSharePercent) > 0
                    ? Number(ticket.tenantSharePercent)
                    : 50
            );
        }
        replyTextInput.value = ticket.landlordReply || '';
        syncReplyCostModalUI();
        replyTicketModal.hidden = false;
    }

    function closeReplyModal() {
        if (replyTicketModal) replyTicketModal.hidden = true;
    }

    if (closeReplyModalBtn) closeReplyModalBtn.addEventListener('click', closeReplyModal);
    if (cancelReplyModalBtn) cancelReplyModalBtn.addEventListener('click', closeReplyModal);

    if (replyTicketForm) {
        replyTicketForm.addEventListener('submit', async e => {
            e.preventDefault();
            const ticketID = Number(replyTargetTicketId.value) || 0;
            const landlordReply = replyTextInput.value.trim();
            if (!landlordReply) {
                showToast('Vui lòng nhập nội dung phản hồi gửi Người thuê!');
                replyTextInput.focus();
                return;
            }

            const statusVal = replyStatusSelect.value;
            const bearerVal = statusVal === 'resolved' ? replyCostBearerSelect.value : 'none';
            const repairCostVal = statusVal === 'resolved' && bearerVal !== 'none'
                ? Math.max(0, Number(replyRepairCostInput.value) || 0)
                : 0;
            const sharePctVal = bearerVal === 'shared'
                ? Math.min(99, Math.max(1, Number(replyTenantShareInput ? replyTenantShareInput.value : 50) || 50))
                : bearerVal === 'tenant'
                ? 100
                : 0;

            if (statusVal === 'resolved' && (bearerVal === 'tenant' || bearerVal === 'shared') && repairCostVal <= 0) {
                showToast('Vui lòng nhập Tổng chi phí sửa chữa lớn hơn 0đ!');
                replyRepairCostInput.focus();
                return;
            }

            if (confirmReplyBtn) confirmReplyBtn.disabled = true;
            try {
                const res = await fetch(`${TICKETS_API}?action=reply_update`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: currentUser.userID,
                        ticketID,
                        status: statusVal,
                        costBearer: bearerVal,
                        repairCost: repairCostVal,
                        tenantSharePercent: sharePctVal,
                        landlordReply
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể cập nhật sự cố.');
                    return;
                }

                closeReplyModal();
                showToast(data.message);
                await loadAllTickets(false);
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL.');
            } finally {
                if (confirmReplyBtn) confirmReplyBtn.disabled = false;
            }
        });
    }

    if (closeTicketLightboxBtn) {
        closeTicketLightboxBtn.addEventListener('click', () => {
            ticketLightboxModal.hidden = true;
            ticketLightboxStage.innerHTML = '';
        });
    }
    if (ticketLightboxModal) {
        ticketLightboxModal.addEventListener('click', e => {
            if (e.target === ticketLightboxModal) {
                ticketLightboxModal.hidden = true;
                ticketLightboxStage.innerHTML = '';
            }
        });
    }

    /* ==========================================================================
       4. TOAST & TỰ ĐỘNG ĐỒNG BỘ NGẦM
       ========================================================================== */
    let toastTimer = null;
    function showToast(msg) {
        if (!toastBox) return;
        toastBox.textContent = msg;
        toastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastBox.hidden = true;
        }, 3600);
    }

    loadTenantActiveRooms();
    loadAllTickets(false);

    setInterval(() => {
        if (document.hidden || isAnyModalOpen()) return;
        loadAllTickets(true);
    }, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !isAnyModalOpen()) loadAllTickets(true);
    });
});
