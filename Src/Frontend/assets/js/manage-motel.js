/**
 * SecondHome - Landlord Manage Motel & Rooms Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/manage-motel.js
 * Kết nối trực tiếp tới API: ../../../Backend/api/rooms.php
 * - Hiển thị chi tiết khu trọ đã được duyệt & tự động điền gợi ý Tiền phòng từ mức giá khu trọ (nhưng Chủ trọ có thể sửa)
 * - Thêm / Sửa phòng: Tên phòng, Tiền phòng, Diện tích (m²), Trạng thái, nhiều Ảnh & Video riêng cho từng phòng
 * - Đổi nhanh trạng thái phòng, Xóa mềm (Soft Delete) & Khôi phục từ Thùng rác
 * - Lightbox phóng to xem ảnh từng phòng + Auto-Polling đồng bộ ngầm
 */

document.addEventListener('DOMContentLoaded', () => {
    const ROOMS_API_URL = '../../../Backend/api/rooms.php';

    const params = new URLSearchParams(window.location.search);
    const motelID = Number(params.get('motelID')) || 0;

    // Header & Hero
    const landlordNameDisplay = document.getElementById('landlordNameDisplay');
    const breadcrumbMotelName = document.getElementById('breadcrumbMotelName');
    const motelHeroThumb = document.getElementById('motelHeroThumb');
    const motelHeroTitle = document.getElementById('motelHeroTitle');
    const motelHeroAddr = document.getElementById('motelHeroAddr');
    const motelHeroPrice = document.getElementById('motelHeroPrice');

    // Thống kê nhanh
    const statTotalRooms = document.getElementById('statTotalRooms');
    const statAvailableRooms = document.getElementById('statAvailableRooms');
    const statOccupiedRooms = document.getElementById('statOccupiedRooms');
    const statMaintenanceRooms = document.getElementById('statMaintenanceRooms');

    // Form Thêm / Sửa phòng
    const roomForm = document.getElementById('roomForm');
    const editingRoomIdInput = document.getElementById('editingRoomId');
    const roomFormHeading = document.getElementById('roomFormHeading');
    const submitRoomBtn = document.getElementById('submitRoomBtn');
    const submitRoomBtnText = document.getElementById('submitRoomBtnText');
    const cancelRoomEditBtn = document.getElementById('cancelRoomEditBtn');

    const roomNameInput = document.getElementById('roomNameInput');
    const roomPriceInput = document.getElementById('roomPriceInput');
    const roomPriceHint = document.getElementById('roomPriceHint');
    const roomAreaInput = document.getElementById('roomAreaInput');
    const roomStatusSelect = document.getElementById('roomStatusSelect');
    const roomStatusLockHint = document.getElementById('roomStatusLockHint');

    const roomMediaInput = document.getElementById('roomMediaInput');
    const roomMediaPreviews = document.getElementById('roomMediaPreviews');
    const roomAmenitiesPicker = document.getElementById('roomAmenitiesPicker');

    // Danh sách phòng & Bộ lọc
    const roomsListCount = document.getElementById('roomsListCount');
    const roomSearchInput = document.getElementById('roomSearchInput');
    const roomFilterTabs = document.getElementById('roomFilterTabs');
    const tabCountAll = document.getElementById('tabCountAll');
    const tabCountAvailable = document.getElementById('tabCountAvailable');
    const tabCountOccupied = document.getElementById('tabCountOccupied');
    const tabCountMaintenance = document.getElementById('tabCountMaintenance');
    const tabCountDeleted = document.getElementById('tabCountDeleted');
    const roomsCardsGrid = document.getElementById('roomsCardsGrid');

    // Lightbox
    const roomLightboxModal = document.getElementById('roomLightboxModal');
    const closeRoomLightboxBtn = document.getElementById('closeRoomLightboxBtn');
    const roomLightboxPrevBtn = document.getElementById('roomLightboxPrevBtn');
    const roomLightboxNextBtn = document.getElementById('roomLightboxNextBtn');
    const roomLightboxStage = document.getElementById('roomLightboxStage');
    const roomLightboxCaption = document.getElementById('roomLightboxCaption');
    const roomLightboxCounter = document.getElementById('roomLightboxCounter');

    const toastBox = document.getElementById('toastBox');

    let currentMotel = null;
    let roomsCache = [];
    let amenitiesCatalog = [];
    let selectedAmenityIds = [];
    let lastRoomsSignature = '';
    let currentFilter = 'all';
    let selectedRoomMedia = [];
    let isFirstPricePrefillDone = false;

    // Lightbox state
    let lbItems = [];
    let lbIndex = 0;
    let lbTitle = '';

    function getLoggedUser() {
        try {
            const raw = localStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    const currentUser = getLoggedUser();
    if (currentUser && landlordNameDisplay) {
        landlordNameDisplay.textContent = currentUser.fullName || currentUser.name || currentUser.username || 'Chủ trọ';
    }

    function resolveMediaUrl(url) {
        if (!url) return '../../../../img/logo.jpg';
        if (url.startsWith('blob:') || url.startsWith('data:') || url.startsWith('http://') || url.startsWith('https://')) {
            return url;
        }
        return '../../../../' + url.replace(/^\/+/, '');
    }

    function formatVnd(amount) {
        const num = Number(amount) || 0;
        return num.toLocaleString('vi-VN') + ' đ';
    }

    function applyDefaultMotelPrice(force = false) {
        if (!roomPriceInput || !currentMotel) return;
        const suggested = currentMotel.suggestedPrice;
        if (suggested && suggested > 0 && (force || !isFirstPricePrefillDone) && !editingRoomIdInput.value) {
            roomPriceInput.value = String(suggested);
            isFirstPricePrefillDone = true;
            if (roomPriceHint) {
                roomPriceHint.className = 'field-hint ok';
                roomPriceHint.textContent = `Đã điền sẵn theo giá khu trọ (${formatVnd(suggested)}) — bạn có thể sửa lại cho từng phòng.`;
            }
        } else if (!suggested && roomPriceHint && !editingRoomIdInput.value) {
            roomPriceHint.className = 'field-hint';
            roomPriceHint.textContent = 'Nhập giá thuê riêng của phòng này (VNĐ/tháng).';
        }
    }

    /* ==========================================================================
       1. TẢI CHI TIẾT KHU TRỌ & DANH SÁCH PHÒNG TỪ CSDL MYSQL
       ========================================================================== */
    async function loadMotelAndRooms(isBackgroundPoll = false) {
        if (motelID <= 0) {
            if (motelHeroTitle) motelHeroTitle.textContent = 'Không tìm thấy mã khu trọ hợp lệ';
            if (roomsCardsGrid) {
                roomsCardsGrid.innerHTML = `
                    <div class="empty-rooms-box">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        <h4>Thiếu mã khu trọ</h4>
                        <p>Hãy quay lại <a href="post-motel.html">Danh sách khu trọ</a> và bấm nút <strong>"Quản lý trọ"</strong> trên khu trọ đã được duyệt.</p>
                    </div>
                `;
            }
            return;
        }

        const user = getLoggedUser();
        const uid = user && user.userID ? user.userID : 0;

        try {
            const res = await fetch(`${ROOMS_API_URL}?action=motel_detail&motelID=${motelID}&landlordID=${uid}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                if (!isBackgroundPoll) {
                    showToast(data.message || 'Không thể tải dữ liệu khu trọ.');
                    if (motelHeroTitle) motelHeroTitle.textContent = data.message || 'Không thể truy cập khu trọ';
                }
                return;
            }

            const newRooms = Array.isArray(data.rooms) ? data.rooms : [];
            const newSig = JSON.stringify({ motel: data.motel, rooms: newRooms });

            if (isBackgroundPoll && newSig === lastRoomsSignature) {
                return;
            }

            currentMotel = data.motel;
            roomsCache = newRooms;
            if (Array.isArray(data.amenitiesCatalog) && data.amenitiesCatalog.length > 0) {
                amenitiesCatalog = data.amenitiesCatalog;
                renderRoomAmenitiesPicker();
            }
            lastRoomsSignature = newSig;

            renderMotelHero();
            applyDefaultMotelPrice(false);
            renderRoomsSection();
        } catch (err) {
            if (!isBackgroundPoll) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi tải phòng trọ.');
            }
        }
    }

    function renderRoomAmenitiesPicker() {
        if (!roomAmenitiesPicker) return;
        if (!amenitiesCatalog || amenitiesCatalog.length === 0) {
            roomAmenitiesPicker.innerHTML = '';
            return;
        }
        roomAmenitiesPicker.innerHTML = amenitiesCatalog
            .map(am => {
                const checked = selectedAmenityIds.includes(Number(am.amenityID));
                return `
                    <label class="amenity-pick-chip ${checked ? 'is-checked' : ''}">
                        <input type="checkbox" value="${am.amenityID}" ${checked ? 'checked' : ''}>
                        <i class="${am.iconClass || 'fa-solid fa-circle-check'}"></i>
                        <span>${am.amenityName}</span>
                    </label>
                `;
            })
            .join('');

        roomAmenitiesPicker.querySelectorAll('input[type="checkbox"]').forEach(cb => {
            cb.addEventListener('change', () => {
                const aid = Number(cb.value);
                if (cb.checked) {
                    if (!selectedAmenityIds.includes(aid)) selectedAmenityIds.push(aid);
                } else {
                    selectedAmenityIds = selectedAmenityIds.filter(x => x !== aid);
                }
                const label = cb.closest('.amenity-pick-chip');
                if (label) label.classList.toggle('is-checked', cb.checked);
            });
        });
    }

    function renderMotelHero() {
        if (!currentMotel) return;
        if (breadcrumbMotelName) breadcrumbMotelName.textContent = currentMotel.motelName;
        if (motelHeroTitle) motelHeroTitle.textContent = currentMotel.motelName;
        if (motelHeroAddr) {
            motelHeroAddr.innerHTML = `<i class="fa-solid fa-location-dot"></i> ${currentMotel.address}`;
        }
        if (motelHeroPrice) {
            motelHeroPrice.innerHTML = `<i class="fa-solid fa-coins"></i> Giá tham khảo khu trọ: <strong>${currentMotel.priceRange || 'Chưa đặt giá mặc định'}</strong>`;
        }
        if (motelHeroThumb && currentMotel.thumbnailUrl) {
            motelHeroThumb.src = resolveMediaUrl(currentMotel.thumbnailUrl);
        }
    }

    /* ==========================================================================
       2. XỬ LÝ TẢI LÊN & XEM TRƯỚC NHIỀU ẢNH / VIDEO RIÊNG CỦA PHÒNG
       ========================================================================== */
    function renderRoomMediaPreviews() {
        if (!roomMediaPreviews) return;
        if (selectedRoomMedia.length === 0) {
            roomMediaPreviews.innerHTML = '';
            return;
        }

        const hasThumb = selectedRoomMedia.some(m => m.isThumbnail === 1);
        if (!hasThumb) {
            const firstImg = selectedRoomMedia.find(m => m.fileType !== 'video');
            if (firstImg) firstImg.isThumbnail = 1;
            else selectedRoomMedia[0].isThumbnail = 1;
        }

        roomMediaPreviews.innerHTML = selectedRoomMedia
            .map((item, idx) => {
                const isVideo = item.fileType === 'video';
                const mediaEl = isVideo
                    ? `<video src="${item.fileUrl}" muted playsinline preload="metadata"></video>`
                    : `<img src="${item.fileUrl}" alt="Ảnh phòng ${idx + 1}">`;
                const badge =
                    item.isThumbnail === 1
                        ? '<span class="thumb-badge">★ Đại diện</span>'
                        : isVideo
                        ? '<span class="thumb-badge">Video</span>'
                        : '<span class="thumb-badge">Đặt đại diện</span>';
                return `
                    <div class="preview-item ${item.isThumbnail === 1 ? 'is-thumbnail' : ''}" data-idx="${idx}" title="Nhấn để đặt làm ảnh đại diện phòng">
                        ${mediaEl}
                        ${badge}
                        <button type="button" class="btn-remove-img" data-remove-idx="${idx}" title="Xóa tệp này">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                `;
            })
            .join('');

        roomMediaPreviews.querySelectorAll('.preview-item').forEach(card => {
            card.addEventListener('click', e => {
                if (e.target.closest('[data-remove-idx]')) return;
                const idx = Number(card.dataset.idx);
                selectedRoomMedia.forEach((m, i) => {
                    m.isThumbnail = i === idx ? 1 : 0;
                });
                renderRoomMediaPreviews();
            });
        });

        roomMediaPreviews.querySelectorAll('[data-remove-idx]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.stopPropagation();
                const idx = Number(btn.dataset.removeIdx);
                selectedRoomMedia.splice(idx, 1);
                renderRoomMediaPreviews();
            });
        });
    }

    if (roomMediaInput) {
        roomMediaInput.addEventListener('change', () => {
            const files = Array.from(roomMediaInput.files || []);
            if (files.length === 0) return;

            files.forEach(file => {
                const isVideo = file.type.startsWith('video/') || /\.(mp4|webm|mov)$/i.test(file.name);
                const previewUrl = URL.createObjectURL(file);
                selectedRoomMedia.push({
                    mediaID: null,
                    fileObj: file,
                    fileType: isVideo ? 'video' : 'image',
                    fileUrl: previewUrl,
                    isThumbnail: !isVideo && !selectedRoomMedia.some(m => m.isThumbnail === 1) ? 1 : 0
                });
            });

            renderRoomMediaPreviews();
            roomMediaInput.value = '';
        });
    }

    /* ==========================================================================
       3. RENDER DANH SÁCH PHÒNG & THỐNG KÊ NHANH
       ========================================================================== */
    function renderRoomsSection() {
        const activeRooms = roomsCache.filter(r => !r.deletedAt);
        const deletedRooms = roomsCache.filter(r => !!r.deletedAt);

        const availCount = activeRooms.filter(r => r.status === 'available').length;
        const occCount = activeRooms.filter(r => r.status === 'occupied').length;
        const maintCount = activeRooms.filter(r => r.status === 'maintenance').length;

        if (statTotalRooms) statTotalRooms.textContent = activeRooms.length;
        if (statAvailableRooms) statAvailableRooms.textContent = availCount;
        if (statOccupiedRooms) statOccupiedRooms.textContent = occCount;
        if (statMaintenanceRooms) statMaintenanceRooms.textContent = maintCount;

        if (roomsListCount) roomsListCount.textContent = `(${activeRooms.length})`;
        if (tabCountAll) tabCountAll.textContent = activeRooms.length;
        if (tabCountAvailable) tabCountAvailable.textContent = availCount;
        if (tabCountOccupied) tabCountOccupied.textContent = occCount;
        if (tabCountMaintenance) tabCountMaintenance.textContent = maintCount;
        if (tabCountDeleted) tabCountDeleted.textContent = deletedRooms.length;

        const keyword = roomSearchInput ? roomSearchInput.value.trim().toLowerCase() : '';
        let list = [];
        if (currentFilter === 'deleted') {
            list = deletedRooms;
        } else if (currentFilter === 'all') {
            list = activeRooms;
        } else {
            list = activeRooms.filter(r => r.status === currentFilter);
        }

        if (keyword) {
            list = list.filter(r => r.roomName.toLowerCase().includes(keyword));
        }

        if (!roomsCardsGrid) return;

        if (list.length === 0) {
            roomsCardsGrid.innerHTML = `
                <div class="empty-rooms-box">
                    <i class="fa-solid fa-door-open"></i>
                    <h4>${currentFilter === 'deleted' ? 'Thùng rác đang trống' : 'Chưa có phòng nào trong danh mục này'}</h4>
                    <p>${
                        currentFilter === 'deleted'
                            ? 'Các phòng bạn xóa mềm sẽ được lưu giữ tại đây để khôi phục khi cần.'
                            : 'Hãy dùng biểu mẫu bên trái để thêm phòng đầu tiên (tên phòng, tiền phòng, diện tích và ảnh riêng của phòng).'
                    }</p>
                </div>
            `;
            return;
        }

        roomsCardsGrid.innerHTML = list
            .map(room => {
                const isDeleted = !!room.deletedAt;
                const mediaArr = room.media || [];
                const thumb =
                    mediaArr.find(m => m.isThumbnail === 1 && m.fileType !== 'video') ||
                    mediaArr.find(m => m.fileType !== 'video') ||
                    null;

                let statusBadge = `<span class="room-status-chip available"><i class="fa-solid fa-door-open"></i> Còn trống</span>`;
                if (isDeleted) {
                    statusBadge = `<span class="room-status-chip deleted"><i class="fa-solid fa-trash-can"></i> Đã xóa mềm</span>`;
                } else if (room.status === 'occupied') {
                    statusBadge = `<span class="room-status-chip occupied"><i class="fa-solid fa-user-check"></i> Đã thuê</span>`;
                } else if (room.status === 'maintenance') {
                    statusBadge = `<span class="room-status-chip maintenance"><i class="fa-solid fa-screwdriver-wrench"></i> Bảo trì</span>`;
                }

                const coverHtml = thumb
                    ? `<div class="room-card-cover has-media" data-open-lightbox="${room.roomID}" title="Nhấn để phóng to xem ảnh phòng">
                            <img src="${resolveMediaUrl(thumb.fileUrl)}" alt="${room.roomName}">
                            ${statusBadge}
                            <span class="room-media-pill"><i class="fa-regular fa-images"></i> ${mediaArr.length} tệp</span>
                       </div>`
                    : `<div class="room-card-cover">
                            <div class="room-no-photo">
                                <i class="fa-regular fa-image"></i>
                                <span>Chưa có ảnh riêng của phòng</span>
                            </div>
                            ${statusBadge}
                       </div>`;

                const quickStatusHtml = !isDeleted
                    ? `<div class="room-quick-status">
                            <span>Trạng thái:</span>
                            <select data-quick-status="${room.roomID}" ${room.hasActiveContract ? 'disabled title="Phòng đang có hợp đồng hiệu lực"' : ''}>
                                <option value="available" ${room.status === 'available' ? 'selected' : ''}>Còn trống</option>
                                <option value="maintenance" ${room.status === 'maintenance' ? 'selected' : ''}>Đang bảo trì</option>
                                <option value="occupied" ${room.status === 'occupied' ? 'selected' : ''}>Đã thuê</option>
                            </select>
                       </div>`
                    : `<div style="font-size:0.76rem; color:#b91c1c;">
                            <i class="fa-regular fa-clock"></i> Đã xóa lúc: ${room.deletedAt}
                       </div>`;

                const footerBtns = !isDeleted
                    ? `${
                          room.status === 'available'
                              ? `<a href="../contracts/index.html?motelID=${motelID}&roomID=${room.roomID}" class="btn-room-act restore" style="text-decoration:none;">
                                    <i class="fa-solid fa-file-signature"></i> Tạo hợp đồng
                                 </a>`
                              : ''
                      }
                       <button type="button" class="btn-room-act edit" data-edit-room="${room.roomID}">
                            <i class="fa-solid fa-pen-to-square"></i> Chỉnh sửa
                       </button>
                       <button type="button" class="btn-room-act delete" data-delete-room="${room.roomID}">
                            <i class="fa-solid fa-trash-can"></i> Xóa mềm
                       </button>`
                    : `<button type="button" class="btn-room-act restore" data-restore-room="${room.roomID}">
                            <i class="fa-solid fa-rotate-left"></i> Khôi phục phòng
                       </button>`;

                return `
                    <article class="room-card ${isDeleted ? 'is-deleted' : ''}">
                        ${coverHtml}
                        <div class="room-card-body">
                            <div class="room-card-title-row">
                                <h3>${room.roomName}</h3>
                                <span class="room-id-tag">#${room.roomID}</span>
                            </div>

                            <div class="room-specs-row">
                                <span class="room-price-val">${formatVnd(room.price)}<small style="font-weight:600; font-size:0.74rem; color:var(--text-muted);">/tháng</small></span>
                                <span class="room-area-val"><i class="fa-solid fa-ruler-combined"></i> ${room.area} m²</span>
                            </div>

                            ${
                                Array.isArray(room.amenities) && room.amenities.length > 0
                                    ? `<div class="room-amenities-mini-row">
                                            ${room.amenities
                                                .map(
                                                    am =>
                                                        `<span class="room-am-tag"><i class="${am.iconClass || 'fa-solid fa-check'}"></i> ${am.amenityName}</span>`
                                                )
                                                .join('')}
                                       </div>`
                                    : ''
                            }

                            ${quickStatusHtml}

                            <div class="room-card-footer">
                                ${footerBtns}
                            </div>
                        </div>
                    </article>
                `;
            })
            .join('');

        // Gắn sự kiện cho các nút trên thẻ phòng
        roomsCardsGrid.querySelectorAll('[data-open-lightbox]').forEach(el => {
            el.addEventListener('click', () => openRoomLightbox(Number(el.dataset.openLightbox)));
        });

        roomsCardsGrid.querySelectorAll('[data-edit-room]').forEach(btn => {
            btn.addEventListener('click', () => startEditRoom(Number(btn.dataset.editRoom)));
        });

        roomsCardsGrid.querySelectorAll('[data-delete-room]').forEach(btn => {
            btn.addEventListener('click', () => softDeleteRoom(Number(btn.dataset.deleteRoom)));
        });

        roomsCardsGrid.querySelectorAll('[data-restore-room]').forEach(btn => {
            btn.addEventListener('click', () => restoreRoom(Number(btn.dataset.restoreRoom)));
        });

        roomsCardsGrid.querySelectorAll('[data-quick-status]').forEach(sel => {
            sel.addEventListener('change', () => {
                quickChangeRoomStatus(Number(sel.dataset.quickStatus), sel.value);
            });
        });
    }

    if (roomFilterTabs) {
        roomFilterTabs.querySelectorAll('.r-tab').forEach(tab => {
            tab.addEventListener('click', () => {
                roomFilterTabs.querySelectorAll('.r-tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                currentFilter = tab.dataset.filter;
                renderRoomsSection();
            });
        });
    }

    if (roomSearchInput) {
        roomSearchInput.addEventListener('input', renderRoomsSection);
    }

    /* ==========================================================================
       4. THÊM / SỬA / ĐỔI TRẠNG THÁI / XÓA MỀM / KHÔI PHỤC PHÒNG
       ========================================================================== */
    function startEditRoom(roomID) {
        const found = roomsCache.find(r => r.roomID === roomID);
        if (!found) return;

        editingRoomIdInput.value = String(found.roomID);
        roomNameInput.value = found.roomName;
        roomPriceInput.value = String(Math.round(found.price));
        roomAreaInput.value = String(found.area);
        roomStatusSelect.value = found.status || 'available';

        if (found.hasActiveContract) {
            roomStatusSelect.disabled = true;
            if (roomStatusLockHint) {
                roomStatusLockHint.hidden = false;
                roomStatusLockHint.className = 'field-hint warn';
                roomStatusLockHint.textContent = 'Phòng đang có hợp đồng hiệu lực — khóa đổi trạng thái phòng.';
            }
        } else {
            roomStatusSelect.disabled = false;
            if (roomStatusLockHint) roomStatusLockHint.hidden = true;
        }

        if (roomPriceHint) {
            roomPriceHint.className = 'field-hint';
            roomPriceHint.textContent = 'Đang chỉnh sửa giá thuê của phòng này.';
        }

        selectedRoomMedia = Array.isArray(found.media)
            ? found.media.map(m => ({
                  mediaID: m.mediaID,
                  fileObj: null,
                  fileType: m.fileType,
                  fileUrl: resolveMediaUrl(m.fileUrl),
                  isThumbnail: Number(m.isThumbnail) === 1 ? 1 : 0
              }))
            : [];
        renderRoomMediaPreviews();

        selectedAmenityIds = Array.isArray(found.amenityIds)
            ? found.amenityIds.map(Number)
            : Array.isArray(found.amenities)
            ? found.amenities.map(a => Number(a.amenityID))
            : [];
        renderRoomAmenitiesPicker();

        roomFormHeading.textContent = `Chỉnh Sửa: ${found.roomName}`;
        submitRoomBtnText.textContent = 'Lưu Thay Đổi Phòng';
        cancelRoomEditBtn.hidden = false;

        window.scrollTo({ top: 0, behavior: 'smooth' });
        showToast(`Đang chỉnh sửa thông tin "${found.roomName}"`);
    }

    function resetRoomForm() {
        editingRoomIdInput.value = '';
        roomForm.reset();
        roomStatusSelect.disabled = false;
        if (roomStatusLockHint) roomStatusLockHint.hidden = true;
        selectedRoomMedia = [];
        renderRoomMediaPreviews();
        selectedAmenityIds = [];
        renderRoomAmenitiesPicker();

        roomFormHeading.textContent = 'Thêm Phòng Trọ Mới';
        submitRoomBtnText.textContent = 'Thêm Phòng Vào Khu Trọ';
        cancelRoomEditBtn.hidden = true;

        applyDefaultMotelPrice(true);
    }

    if (cancelRoomEditBtn) {
        cancelRoomEditBtn.addEventListener('click', () => {
            resetRoomForm();
            showToast('Đã hủy chế độ chỉnh sửa phòng.');
        });
    }

    if (roomForm) {
        roomForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (motelID <= 0) return;

            const roomName = roomNameInput.value.trim();
            const priceVal = Number(roomPriceInput.value);
            const areaVal = Number(roomAreaInput.value);
            const statusVal = roomStatusSelect.value;

            if (!roomName) {
                showToast('Vui lòng nhập Tên / Số phòng (VD: Phòng 101)!');
                roomNameInput.focus();
                return;
            }
            if (!priceVal || priceVal <= 0) {
                showToast('Vui lòng nhập Tiền phòng hợp lệ (lớn hơn 0 VNĐ)!');
                roomPriceInput.focus();
                return;
            }
            if (!areaVal || areaVal <= 0) {
                showToast('Vui lòng nhập Diện tích phòng hợp lệ (m²)!');
                roomAreaInput.focus();
                return;
            }

            if (submitRoomBtn) submitRoomBtn.disabled = true;

            try {
                const formData = new FormData();
                const user = getLoggedUser();
                const editingId = editingRoomIdInput.value ? Number(editingRoomIdInput.value) : 0;

                formData.append('motelID', String(motelID));
                if (editingId > 0) formData.append('roomID', String(editingId));
                if (user && user.userID) formData.append('landlordID', String(user.userID));
                formData.append('roomName', roomName);
                formData.append('price', String(priceVal));
                formData.append('area', String(areaVal));
                formData.append('status', statusVal);
                formData.append('amenityIds', JSON.stringify(selectedAmenityIds));

                const keepIds = selectedRoomMedia.filter(m => m.mediaID).map(m => m.mediaID);
                formData.append('keepMediaIds', JSON.stringify(keepIds));

                const thumbIdx = Math.max(0, selectedRoomMedia.findIndex(m => m.isThumbnail === 1));
                formData.append('thumbnailIndex', String(thumbIdx));

                selectedRoomMedia.forEach(item => {
                    if (item.fileObj) {
                        formData.append('roomMedia[]', item.fileObj);
                    }
                });

                const res = await fetch(`${ROOMS_API_URL}?action=create_or_update`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể lưu phòng vào CSDL.');
                    return;
                }

                resetRoomForm();
                await loadMotelAndRooms(false);
                showToast(data.message);
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi lưu phòng.');
            } finally {
                if (submitRoomBtn) submitRoomBtn.disabled = false;
            }
        });
    }

    async function quickChangeRoomStatus(roomID, newStatus) {
        const user = getLoggedUser();
        try {
            const res = await fetch(`${ROOMS_API_URL}?action=change_status`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    motelID,
                    roomID,
                    status: newStatus,
                    landlordID: user ? user.userID : 0
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không thể đổi trạng thái phòng.');
                await loadMotelAndRooms(false);
                return;
            }
            showToast(data.message);
            await loadMotelAndRooms(false);
        } catch (err) {
            showToast('Lỗi kết nối khi đổi trạng thái phòng.');
        }
    }

    async function softDeleteRoom(roomID) {
        const found = roomsCache.find(r => r.roomID === roomID);
        if (!confirm(`Bạn có chắc muốn xóa mềm "${found ? found.roomName : 'phòng này'}"? (Bạn vẫn có thể khôi phục trong mục Thùng rác)`)) {
            return;
        }
        const user = getLoggedUser();
        try {
            const res = await fetch(`${ROOMS_API_URL}?action=soft_delete`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    motelID,
                    roomID,
                    landlordID: user ? user.userID : 0
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không thể xóa phòng.');
                return;
            }
            showToast(data.message);
            await loadMotelAndRooms(false);
        } catch (err) {
            showToast('Lỗi kết nối khi xóa mềm phòng.');
        }
    }

    async function restoreRoom(roomID) {
        const user = getLoggedUser();
        try {
            const res = await fetch(`${ROOMS_API_URL}?action=restore`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    motelID,
                    roomID,
                    landlordID: user ? user.userID : 0
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không thể khôi phục phòng.');
                return;
            }
            showToast(data.message);
            await loadMotelAndRooms(false);
        } catch (err) {
            showToast('Lỗi kết nối khi khôi phục phòng.');
        }
    }

    /* ==========================================================================
       5. LIGHTBOX PHÓNG TO XEM ẢNH / VIDEO TỪNG PHÒNG
       ========================================================================== */
    function renderRoomLightbox() {
        if (!roomLightboxModal || !roomLightboxStage || lbItems.length === 0) return;
        const cur = lbItems[lbIndex];
        const url = resolveMediaUrl(cur.fileUrl);

        roomLightboxStage.innerHTML =
            cur.fileType === 'video'
                ? `<video src="${url}" controls autoplay></video>`
                : `<img src="${url}" alt="${lbTitle}">`;

        if (roomLightboxCaption) {
            roomLightboxCaption.textContent = lbTitle + (Number(cur.isThumbnail) === 1 ? ' (Ảnh đại diện)' : '');
        }
        if (roomLightboxCounter) {
            roomLightboxCounter.textContent = `${lbIndex + 1} / ${lbItems.length}`;
        }
        const multi = lbItems.length > 1;
        if (roomLightboxPrevBtn) roomLightboxPrevBtn.hidden = !multi;
        if (roomLightboxNextBtn) roomLightboxNextBtn.hidden = !multi;
    }

    function openRoomLightbox(roomID) {
        const room = roomsCache.find(r => r.roomID === roomID);
        if (!room || !Array.isArray(room.media) || room.media.length === 0) return;
        lbItems = room.media;
        lbIndex = 0;
        lbTitle = `${room.roomName} — ${formatVnd(room.price)}/tháng (${room.area} m²)`;
        renderRoomLightbox();
        roomLightboxModal.hidden = false;
    }

    function closeRoomLightbox() {
        if (!roomLightboxModal) return;
        roomLightboxModal.hidden = true;
        if (roomLightboxStage) roomLightboxStage.innerHTML = '';
    }

    if (closeRoomLightboxBtn) closeRoomLightboxBtn.addEventListener('click', closeRoomLightbox);
    if (roomLightboxPrevBtn) {
        roomLightboxPrevBtn.addEventListener('click', e => {
            e.stopPropagation();
            lbIndex = (lbIndex - 1 + lbItems.length) % lbItems.length;
            renderRoomLightbox();
        });
    }
    if (roomLightboxNextBtn) {
        roomLightboxNextBtn.addEventListener('click', e => {
            e.stopPropagation();
            lbIndex = (lbIndex + 1) % lbItems.length;
            renderRoomLightbox();
        });
    }
    if (roomLightboxModal) {
        roomLightboxModal.addEventListener('click', e => {
            if (e.target === roomLightboxModal) closeRoomLightbox();
        });
    }
    document.addEventListener('keydown', e => {
        if (!roomLightboxModal || roomLightboxModal.hidden) return;
        if (e.key === 'Escape') closeRoomLightbox();
        else if (e.key === 'ArrowLeft' && lbItems.length > 1) {
            lbIndex = (lbIndex - 1 + lbItems.length) % lbItems.length;
            renderRoomLightbox();
        } else if (e.key === 'ArrowRight' && lbItems.length > 1) {
            lbIndex = (lbIndex + 1) % lbItems.length;
            renderRoomLightbox();
        }
    });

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
        }, 3600);
    }

    loadMotelAndRooms(false);

    setInterval(() => {
        if (document.hidden || (roomLightboxModal && !roomLightboxModal.hidden)) return;
        loadMotelAndRooms(true);
    }, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && (!roomLightboxModal || roomLightboxModal.hidden)) {
            loadMotelAndRooms(true);
        }
    });
});
