/**
 * SecondHome - Admin Portal & Motel Approval Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/admin.js
 * Kết nối trực tiếp tới API: ../../../Backend/api/motels.php
 * - Trang chủ Admin (`pages/admin/index.html`): Hiển thị 5 nút phân hệ quản trị & thống kê nhanh số khu trọ chờ duyệt từ MySQL
 * - Trang Duyệt khu trọ (`pages/admin/approve-motel.html`):
 *     + Xem xét thông tin, giá cả, tọa độ bản đồ, hình ảnh & video của khu trọ từ bảng `motel` & `media`
 *     + Phê duyệt (`approvalStatus = 'approved'`) -> Hiển thị công khai trên Trang chủ & gửi thông báo cho Chủ trọ
 *     + Từ chối (`approvalStatus = 'rejected'`) -> Bắt buộc nhập lý do (`rejectReason`) và đẩy thông báo vào bảng `notification`
 */

document.addEventListener('DOMContentLoaded', () => {
    const MOTELS_API_URL = '../../../Backend/api/motels.php';

    // Xóa bỏ dữ liệu khu trọ thử nghiệm FE cũ trong localStorage
    localStorage.removeItem('secondhome_motels');

    const headerPendingMotelCount = document.getElementById('headerPendingMotelCount');
    const statPendingMotels = document.getElementById('statPendingMotels');
    const statApprovedMotels = document.getElementById('statApprovedMotels');
    const statRejectedMotels = document.getElementById('statRejectedMotels');
    const cardPendingMotelText = document.getElementById('cardPendingMotelText');

    // Phần tử trên trang approve-motel.html
    const approvalListContainer = document.getElementById('approvalListContainer');
    const approvalFilterTabs = document.getElementById('approvalFilterTabs');
    const countAll = document.getElementById('countAll');
    const countPending = document.getElementById('countPending');
    const countApproved = document.getElementById('countApproved');
    const countRejected = document.getElementById('countRejected');

    // Modal Từ chối khu trọ (bắt buộc nhập lý do)
    const rejectMotelModal = document.getElementById('rejectMotelModal');
    const closeRejectModalBtn = document.getElementById('closeRejectModalBtn');
    const cancelRejectModalBtn = document.getElementById('cancelRejectModalBtn');
    const rejectMotelForm = document.getElementById('rejectMotelForm');
    const rejectModalTitle = document.getElementById('rejectModalTitle');
    const rejectModalDesc = document.getElementById('rejectModalDesc');
    const rejectModalConfirmBtn = document.getElementById('rejectModalConfirmBtn');
    const rejectTargetMotelId = document.getElementById('rejectTargetMotelId');
    const rejectTargetMotelName = document.getElementById('rejectTargetMotelName');
    const rejectReasonInput = document.getElementById('rejectReasonInput');

    // Modal Xem bản đồ tọa độ
    const viewMapModal = document.getElementById('viewMapModal');
    const closeMapModalBtn = document.getElementById('closeMapModalBtn');
    const mapModalTitle = document.getElementById('mapModalTitle');
    const mapModalAddress = document.getElementById('mapModalAddress');

    // Modal Phóng to xem ảnh/video khu trọ (Lightbox)
    const mediaLightboxModal = document.getElementById('mediaLightboxModal');
    const closeLightboxBtn = document.getElementById('closeLightboxBtn');
    const lightboxPrevBtn = document.getElementById('lightboxPrevBtn');
    const lightboxNextBtn = document.getElementById('lightboxNextBtn');
    const lightboxStage = document.getElementById('lightboxStage');
    const lightboxCaption = document.getElementById('lightboxCaption');
    const lightboxCounter = document.getElementById('lightboxCounter');

    const toastBox = document.getElementById('toastBox');

    let allMotelsCache = [];
    let lastMotelsSignature = '';
    let currentFilterStatus = 'all';
    let inspectMap = null;
    let inspectMarker = null;

    // Trạng thái Lightbox đang mở
    let lightboxItems = [];
    let lightboxIndex = 0;
    let lightboxMotelName = '';

    function resolveMediaUrl(url) {
        if (!url) return '../../../../img/logo.jpg';
        if (url.startsWith('data:') || url.startsWith('http://') || url.startsWith('https://')) {
            return url;
        }
        return '../../../../' + url.replace(/^\/+/, '');
    }

    function isAnyModalOpen() {
        return (
            (rejectMotelModal && !rejectMotelModal.hidden) ||
            (viewMapModal && !viewMapModal.hidden) ||
            (mediaLightboxModal && !mediaLightboxModal.hidden)
        );
    }

    /* ==========================================================================
       1. TẢI DANH SÁCH KHU TRỌ TỪ CSDL MYSQL (`api/motels.php?action=admin_list`)
       ========================================================================== */
    async function loadAdminMotelsFromDatabase(isBackgroundPoll = false) {
        try {
            const res = await fetch(`${MOTELS_API_URL}?action=admin_list`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            const newMotels = res.ok && data.success && Array.isArray(data.motels) ? data.motels : [];
            const newSignature = JSON.stringify(newMotels);

            if (isBackgroundPoll && newSignature === lastMotelsSignature) {
                return;
            }

            if (isBackgroundPoll && lastMotelsSignature !== '') {
                const prevPending = allMotelsCache.filter(m => m.approvalStatus === 'pending').length;
                const nextPending = newMotels.filter(m => m.approvalStatus === 'pending').length;
                if (nextPending > prevPending) {
                    showToast(`Có ${nextPending - prevPending} khu trọ mới vừa được Chủ trọ gửi chờ duyệt!`);
                } else {
                    showToast('Danh sách khu trọ vừa được tự động cập nhật.');
                }
            }

            allMotelsCache = newMotels;
            lastMotelsSignature = newSignature;
        } catch (err) {
            if (isBackgroundPoll) return;
            allMotelsCache = [];
        }

        updateCountsUI();
        renderApprovalList();
    }

    /* ==========================================================================
       2. CẬP NHẬT SỐ LIỆU TRÊN HEADER & TRANG CHỦ ADMIN
       ========================================================================== */
    function updateCountsUI() {
        const motels = allMotelsCache;
        const pendingCount = motels.filter(m => m.approvalStatus === 'pending').length;
        const approvedCount = motels.filter(m => m.approvalStatus === 'approved').length;
        const rejectedCount = motels.filter(m => m.approvalStatus === 'rejected').length;

        if (headerPendingMotelCount) headerPendingMotelCount.textContent = pendingCount;
        if (statPendingMotels) statPendingMotels.textContent = pendingCount;
        if (statApprovedMotels) statApprovedMotels.textContent = approvedCount;
        if (statRejectedMotels) statRejectedMotels.textContent = rejectedCount;
        if (cardPendingMotelText) {
            cardPendingMotelText.textContent = `${pendingCount} khu trọ đang chờ duyệt`;
        }

        if (countAll) countAll.textContent = motels.length;
        if (countPending) countPending.textContent = pendingCount;
        if (countApproved) countApproved.textContent = approvedCount;
        if (countRejected) countRejected.textContent = rejectedCount;
    }

    /* ==========================================================================
       3. HIỂN THỊ DANH SÁCH KIỂM DUYỆT KHU TRỌ (TRANG approve-motel.html)
       ========================================================================== */
    function renderApprovalList() {
        if (!approvalListContainer) return;

        const motels = allMotelsCache;
        const filtered =
            currentFilterStatus === 'all'
                ? motels
                : motels.filter(m => m.approvalStatus === currentFilterStatus);

        if (filtered.length === 0) {
            approvalListContainer.innerHTML = `
                <div class="empty-admin-box">
                    <i class="fa-solid fa-building-circle-check"></i>
                    <h3>Không có khu trọ nào trong danh mục này</h3>
                    <p>Khi Chủ trọ đăng tải hoặc cập nhật khu trọ mới từ trang Chủ trọ, dữ liệu sẽ lập tức xuất hiện tại đây với trạng thái <strong>Chờ duyệt</strong>.</p>
                </div>
            `;
            return;
        }

        approvalListContainer.innerHTML = filtered
            .map(motel => {
                const mediaArr = motel.media || [];
                let statusChip = '';
                if (motel.approvalStatus === 'approved') {
                    statusChip = `<span class="status-chip approved"><i class="fa-solid fa-circle-check"></i> Đã phê duyệt (Công khai)</span>`;
                } else if (motel.approvalStatus === 'rejected') {
                    statusChip = `<span class="status-chip rejected"><i class="fa-solid fa-circle-xmark"></i> Đã từ chối</span>`;
                } else {
                    statusChip = `<span class="status-chip pending"><i class="fa-solid fa-hourglass-half"></i> Chờ phê duyệt</span>`;
                }

                const mediaHtml =
                    mediaArr.length > 0
                        ? `<div class="media-gallery-grid">
                            ${mediaArr
                                .map((m, mediaIdx) => {
                                    const fullUrl = resolveMediaUrl(m.fileUrl);
                                    return m.fileType === 'video'
                                        ? `<div class="admin-media-item">
                                                <video src="${fullUrl}" controls preload="metadata"></video>
                                                <span class="media-tag">Video</span>
                                           </div>`
                                        : `<div class="admin-media-item is-clickable" data-lightbox-motel="${motel.motelID}" data-lightbox-idx="${mediaIdx}" title="Nhấn để phóng to xem rõ ảnh">
                                                <img src="${fullUrl}" alt="${motel.motelName}">
                                                <div class="media-zoom-hint"><i class="fa-solid fa-magnifying-glass-plus"></i></div>
                                                ${Number(m.isThumbnail) === 1 ? '<span class="media-tag">★ Đại diện</span>' : ''}
                                           </div>`;
                                })
                                .join('')}
                           </div>`
                        : `<p style="font-size:0.86rem; color:var(--text-muted);">Chủ trọ chưa đính kèm tệp hình ảnh/video.</p>`;

                const rejectAlertHtml =
                    motel.approvalStatus === 'rejected' && motel.rejectReason
                        ? `<div class="reject-reason-alert">
                                <strong><i class="fa-solid fa-comment-dots"></i> Lý do từ chối đã gửi Chủ trọ:</strong><br>
                                ${motel.rejectReason}
                           </div>`
                        : '';

                const landlordMeta = motel.landlordName
                    ? `<span><i class="fa-solid fa-user-tie"></i> Chủ trọ: <strong>${motel.landlordName}</strong>${motel.landlordPhone ? ` (${motel.landlordPhone})` : ''}</span>`
                    : '';

                let actionBtnsHtml = '';
                if (motel.approvalStatus === 'approved') {
                    actionBtnsHtml = `
                        <span style="font-size:0.82rem; color:#047857; font-weight:700; display:inline-flex; align-items:center; gap:6px; margin-right:6px;">
                            <i class="fa-solid fa-earth-asia"></i> Đang hiển thị công khai
                        </span>
                        <button type="button" class="btn-reject-motel" data-reject-id="${motel.motelID}" data-reject-name="${motel.motelName}" data-reject-mode="revoke">
                            <i class="fa-solid fa-eye-slash"></i> Gỡ hiển thị (Nhập lý do)
                        </button>
                    `;
                } else if (motel.approvalStatus === 'rejected') {
                    actionBtnsHtml = `
                        <span style="font-size:0.82rem; color:#b91c1c; font-weight:600; display:inline-flex; align-items:center; gap:6px; margin-right:6px;">
                            <i class="fa-solid fa-circle-info"></i> Đã từ chối — chờ Chủ trọ sửa
                        </span>
                        <button type="button" class="btn-approve-motel" data-approve-id="${motel.motelID}">
                            <i class="fa-solid fa-rotate-left"></i> Duyệt lại (Hiển thị công khai)
                        </button>
                    `;
                } else {
                    actionBtnsHtml = `
                        <button type="button" class="btn-reject-motel" data-reject-id="${motel.motelID}" data-reject-name="${motel.motelName}" data-reject-mode="reject">
                            <i class="fa-solid fa-xmark"></i> Từ chối (Nhập lý do)
                        </button>
                        <button type="button" class="btn-approve-motel" data-approve-id="${motel.motelID}">
                            <i class="fa-solid fa-check"></i> Phê duyệt hiển thị công khai
                        </button>
                    `;
                }

                return `
                <article class="approval-card" data-id="${motel.motelID}">
                    <div class="approval-card-header">
                        <div>
                            <h2 class="motel-main-title">${motel.motelName}</h2>
                            <div class="motel-sub-meta">
                                ${landlordMeta}
                                <span><i class="fa-solid fa-location-dot"></i> ${motel.address}</span>
                                <span><i class="fa-solid fa-coins"></i> Giá tham khảo: <strong>${motel.priceRange || 'Thỏa thuận'}</strong></span>
                            </div>
                        </div>
                        ${statusChip}
                    </div>

                    <div class="approval-card-body">
                        <!-- Cột trái: Thông tin chi tiết & Tọa độ -->
                        <div class="info-box">
                            <h4>Thông tin mô tả & Tọa độ địa lý</h4>
                            <div class="info-row">
                                <strong>Mô tả của Chủ trọ:</strong>
                                <p style="margin-top:4px; color:var(--text-sub);">${motel.description}</p>
                            </div>
                            <div class="info-row">
                                <strong>Tọa độ ghim trên bản đồ:</strong>
                                <p style="font-family:monospace; color:var(--sh-accent-text, #0C5776); margin-top:2px;">
                                    Latitude: ${motel.latitude} &nbsp;|&nbsp; Longitude: ${motel.longitude}
                                </p>
                                <button
                                    type="button"
                                    class="btn-view-map"
                                    data-map-name="${motel.motelName}"
                                    data-map-addr="${motel.address}"
                                    data-map-lat="${motel.latitude}"
                                    data-map-lng="${motel.longitude}"
                                >
                                    <i class="fa-solid fa-map-location-dot"></i> Xem vị trí trên bản đồ
                                </button>
                            </div>
                            ${rejectAlertHtml}
                        </div>

                        <!-- Cột phải: Hình ảnh & Video minh họa -->
                        <div class="info-box">
                            <h4>Hình ảnh & Video minh họa (${mediaArr.length} tệp)</h4>
                            ${mediaHtml}
                        </div>
                    </div>

                    <div class="approval-card-footer">
                        <span style="font-size:0.82rem; color:var(--text-muted);">
                            Mã khu trọ: <strong>#${motel.motelID}</strong>
                        </span>

                        <div class="action-btns-group" style="align-items:center; flex-wrap:wrap;">
                            ${actionBtnsHtml}
                        </div>
                    </div>
                </article>
            `;
            })
            .join('');

        approvalListContainer.querySelectorAll('[data-approve-id]').forEach(btn => {
            btn.addEventListener('click', () => {
                approveMotel(Number(btn.dataset.approveId));
            });
        });

        approvalListContainer.querySelectorAll('[data-reject-id]').forEach(btn => {
            btn.addEventListener('click', () => {
                openRejectModal(
                    Number(btn.dataset.rejectId),
                    btn.dataset.rejectName,
                    btn.dataset.rejectMode || 'reject'
                );
            });
        });

        approvalListContainer.querySelectorAll('[data-map-lat]').forEach(btn => {
            btn.addEventListener('click', () => {
                const name = btn.dataset.mapName;
                const addr = btn.dataset.mapAddr;
                const lat = parseFloat(btn.dataset.mapLat) || 10.86512;
                const lng = parseFloat(btn.dataset.mapLng) || 106.60085;
                openInspectMapModal(name, addr, lat, lng);
            });
        });

        approvalListContainer.querySelectorAll('[data-lightbox-motel]').forEach(el => {
            el.addEventListener('click', () => {
                const motelID = Number(el.dataset.lightboxMotel);
                const idx = Number(el.dataset.lightboxIdx) || 0;
                openMediaLightbox(motelID, idx);
            });
        });
    }

    if (approvalFilterTabs) {
        approvalFilterTabs.querySelectorAll('.filter-tab').forEach(tab => {
            tab.addEventListener('click', () => {
                approvalFilterTabs.querySelectorAll('.filter-tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                currentFilterStatus = tab.dataset.status;
                renderApprovalList();
            });
        });
    }

    /* ==========================================================================
       4. XỬ LÝ PHÊ DUYỆT & TỪ CHỐI KHU TRỌ TRỰC TIẾP TRONG CSDL MYSQL
       ========================================================================== */
    async function approveMotel(motelID) {
        try {
            const res = await fetch(`${MOTELS_API_URL}?action=approve`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ motelID })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Phê duyệt khu trọ thất bại.');
                return;
            }
            showToast(data.message);
            await loadAdminMotelsFromDatabase();
        } catch (err) {
            showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi phê duyệt khu trọ.');
        }
    }

    function openRejectModal(motelID, motelName, mode = 'reject') {
        if (!rejectMotelModal) return;
        rejectTargetMotelId.value = String(motelID);
        if (rejectTargetMotelName) rejectTargetMotelName.textContent = motelName;
        rejectReasonInput.value = '';

        if (mode === 'revoke') {
            if (rejectModalTitle) rejectModalTitle.textContent = 'Gỡ Hiển Thị Khu Trọ Đã Duyệt';
            if (rejectModalDesc) {
                rejectModalDesc.innerHTML = `Bạn đang gỡ khu trọ <strong>${motelName}</strong> khỏi Trang chủ công khai. Vui lòng <strong>nhập lý do gỡ hiển thị</strong> để gửi thông báo phản hồi cho Chủ trọ.`;
            }
            if (rejectModalConfirmBtn) {
                rejectModalConfirmBtn.innerHTML = '<i class="fa-solid fa-eye-slash"></i> Xác Nhận Gỡ Hiển Thị & Gửi Thông Báo';
            }
        } else {
            if (rejectModalTitle) rejectModalTitle.textContent = 'Từ Chối Phê Duyệt Khu Trọ';
            if (rejectModalDesc) {
                rejectModalDesc.innerHTML = `Bạn đang từ chối khu trọ: <strong>${motelName}</strong>. Theo quy định hệ thống, Quản trị viên <strong>bắt buộc phải nhập lý do từ chối</strong> để gửi thông báo phản hồi cho Chủ trọ chỉnh sửa.`;
            }
            if (rejectModalConfirmBtn) {
                rejectModalConfirmBtn.innerHTML = '<i class="fa-solid fa-ban"></i> Xác Nhận Từ Chối & Gửi Thông Báo';
            }
        }

        rejectMotelModal.hidden = false;
        setTimeout(() => rejectReasonInput.focus(), 100);
    }

    function closeRejectModal() {
        if (rejectMotelModal) rejectMotelModal.hidden = true;
    }

    if (closeRejectModalBtn) closeRejectModalBtn.addEventListener('click', closeRejectModal);
    if (cancelRejectModalBtn) cancelRejectModalBtn.addEventListener('click', closeRejectModal);

    if (rejectMotelForm) {
        rejectMotelForm.addEventListener('submit', async e => {
            e.preventDefault();
            const reason = rejectReasonInput.value.trim();
            if (!reason) {
                showToast('Bắt buộc phải nhập lý do từ chối để gửi phản hồi cho Chủ trọ!');
                rejectReasonInput.focus();
                return;
            }

            const targetId = Number(rejectTargetMotelId.value);
            try {
                const res = await fetch(`${MOTELS_API_URL}?action=reject`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ motelID: targetId, rejectReason: reason })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Từ chối khu trọ thất bại.');
                    return;
                }
                closeRejectModal();
                showToast(data.message);
                await loadAdminMotelsFromDatabase();
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi từ chối khu trọ.');
            }
        });
    }

    /* ==========================================================================
       5. MODAL XEM VỊ TRÍ TỌA ĐỘ KHU TRỌ TRÊN BẢN ĐỒ
       ========================================================================== */
    function openInspectMapModal(name, addr, lat, lng) {
        if (!viewMapModal) return;
        mapModalTitle.textContent = `Vị trí trên bản đồ: ${name}`;
        mapModalAddress.textContent = `${addr} (Tọa độ: ${lat}, ${lng})`;
        viewMapModal.hidden = false;

        setTimeout(() => {
            if (!inspectMap && typeof L !== 'undefined') {
                inspectMap = L.map('adminInspectMap').setView([lat, lng], 16);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '© OpenStreetMap'
                }).addTo(inspectMap);
                inspectMarker = L.marker([lat, lng]).addTo(inspectMap);
            } else if (inspectMap && inspectMarker) {
                inspectMap.invalidateSize();
                inspectMap.setView([lat, lng], 16);
                inspectMarker.setLatLng([lat, lng]);
            }
            if (inspectMarker) {
                inspectMarker.bindPopup(`<strong>${name}</strong><br>${addr}`).openPopup();
            }
        }, 120);
    }

    if (closeMapModalBtn) {
        closeMapModalBtn.addEventListener('click', () => {
            if (viewMapModal) viewMapModal.hidden = true;
        });
    }

    /* ==========================================================================
       5B. MODAL LIGHTBOX PHÓNG TO XEM ẢNH / VIDEO KHU TRỌ
       ========================================================================== */
    function renderLightboxSlide() {
        if (!mediaLightboxModal || !lightboxStage || lightboxItems.length === 0) return;

        const current = lightboxItems[lightboxIndex];
        const fullUrl = resolveMediaUrl(current.fileUrl);

        if (current.fileType === 'video') {
            lightboxStage.innerHTML = `<video src="${fullUrl}" controls autoplay></video>`;
        } else {
            lightboxStage.innerHTML = `<img src="${fullUrl}" alt="${lightboxMotelName}">`;
        }

        if (lightboxCaption) {
            const badge = Number(current.isThumbnail) === 1 ? ' (Ảnh đại diện)' : current.fileType === 'video' ? ' (Video)' : '';
            lightboxCaption.textContent = `${lightboxMotelName}${badge}`;
        }
        if (lightboxCounter) {
            lightboxCounter.textContent = `${lightboxIndex + 1} / ${lightboxItems.length}`;
        }

        const showNav = lightboxItems.length > 1;
        if (lightboxPrevBtn) lightboxPrevBtn.hidden = !showNav;
        if (lightboxNextBtn) lightboxNextBtn.hidden = !showNav;
    }

    function openMediaLightbox(motelID, startIndex = 0) {
        if (!mediaLightboxModal) return;
        const motel = allMotelsCache.find(m => m.motelID === motelID);
        if (!motel || !Array.isArray(motel.media) || motel.media.length === 0) return;

        lightboxItems = motel.media;
        lightboxMotelName = motel.motelName || `Khu trọ #${motelID}`;
        lightboxIndex = Math.max(0, Math.min(startIndex, lightboxItems.length - 1));

        renderLightboxSlide();
        mediaLightboxModal.hidden = false;
    }

    function closeMediaLightbox() {
        if (!mediaLightboxModal) return;
        mediaLightboxModal.hidden = true;
        if (lightboxStage) lightboxStage.innerHTML = '';
    }

    if (closeLightboxBtn) {
        closeLightboxBtn.addEventListener('click', closeMediaLightbox);
    }
    if (lightboxPrevBtn) {
        lightboxPrevBtn.addEventListener('click', e => {
            e.stopPropagation();
            if (lightboxItems.length <= 1) return;
            lightboxIndex = (lightboxIndex - 1 + lightboxItems.length) % lightboxItems.length;
            renderLightboxSlide();
        });
    }
    if (lightboxNextBtn) {
        lightboxNextBtn.addEventListener('click', e => {
            e.stopPropagation();
            if (lightboxItems.length <= 1) return;
            lightboxIndex = (lightboxIndex + 1) % lightboxItems.length;
            renderLightboxSlide();
        });
    }
    if (mediaLightboxModal) {
        mediaLightboxModal.addEventListener('click', e => {
            if (e.target === mediaLightboxModal) {
                closeMediaLightbox();
            }
        });
    }

    document.addEventListener('keydown', e => {
        if (!mediaLightboxModal || mediaLightboxModal.hidden) return;
        if (e.key === 'Escape') {
            closeMediaLightbox();
        } else if (e.key === 'ArrowLeft' && lightboxItems.length > 1) {
            lightboxIndex = (lightboxIndex - 1 + lightboxItems.length) % lightboxItems.length;
            renderLightboxSlide();
        } else if (e.key === 'ArrowRight' && lightboxItems.length > 1) {
            lightboxIndex = (lightboxIndex + 1) % lightboxItems.length;
            renderLightboxSlide();
        }
    });

    /* ==========================================================================
       6. TOAST THÔNG BÁO & TỰ ĐỘNG CẬP NHẬT DỮ LIỆU NGẦM (KHÔNG CẦN BẤM F5)
       ========================================================================== */
    let toastTimer = null;
    function showToast(msg) {
        if (!toastBox) return;
        toastBox.textContent = msg;
        toastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastBox.hidden = true;
        }, 3500);
    }

    // Khởi chạy tải dữ liệu từ CSDL MySQL
    loadAdminMotelsFromDatabase(false);

    // Tự động đồng bộ mỗi 4 giây (chỉ render lại khi có thay đổi mới & không có Modal nào đang mở)
    setInterval(() => {
        if (document.hidden || isAnyModalOpen()) return;
        loadAdminMotelsFromDatabase(true);
    }, 4000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !isAnyModalOpen()) {
            loadAdminMotelsFromDatabase(true);
        }
    });

    window.addEventListener('focus', () => {
        if (!isAnyModalOpen()) {
            loadAdminMotelsFromDatabase(true);
        }
    });
});
