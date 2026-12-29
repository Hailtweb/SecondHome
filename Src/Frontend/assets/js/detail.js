/**
 * SecondHome - Public Motel Detail & Room Detail Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/detail.js
 * - Trang `motel-detail.html?motelID=...` -> Gọi `api/motels.php?action=public_detail`
 * - Trang `room-detail.html?roomID=...`   -> Gọi `api/rooms.php?action=public_room_detail`
 * - Hỗ trợ: Thư viện Ảnh/Video + Lightbox toàn màn hình, Bản đồ tương tác Leaflet + Chỉ đường Google Maps,
 *   Thông tin Chủ trọ (Gọi / Copy SĐT), Danh sách phòng trong khu trọ & Các phòng khác cùng khu.
 */

document.addEventListener('DOMContentLoaded', () => {
    const pageMode = document.body.dataset.detailPage || 'motel';
    const params = new URLSearchParams(window.location.search);

    const detailLoadingState = document.getElementById('detailLoadingState');
    const detailContentWrap = document.getElementById('detailContentWrap');
    const breadcrumbCurrent = document.getElementById('breadcrumbCurrent');
    const galleryMainStage = document.getElementById('galleryMainStage');
    const galleryThumbsStrip = document.getElementById('galleryThumbsStrip');

    // Lightbox
    const detailLightboxModal = document.getElementById('detailLightboxModal');
    const closeDetailLightboxBtn = document.getElementById('closeDetailLightboxBtn');
    const detailLightboxPrevBtn = document.getElementById('detailLightboxPrevBtn');
    const detailLightboxNextBtn = document.getElementById('detailLightboxNextBtn');
    const detailLightboxStage = document.getElementById('detailLightboxStage');
    const detailLightboxCaption = document.getElementById('detailLightboxCaption');
    const detailLightboxCounter = document.getElementById('detailLightboxCounter');

    const toastBox = document.getElementById('toastBox');

    let activeGalleryMedia = [];
    let activeGalleryIdx = 0;
    let galleryTitleText = '';
    let detailMap = null;
    let streetLayer = null;
    let satLayer = null;

    function resolveMediaUrl(url) {
        if (!url) return '../../../../img/logo.jpg';
        if (url.startsWith('data:') || url.startsWith('http://') || url.startsWith('https://')) {
            return url;
        }
        return '../../../../' + url.replace(/^\/+/, '');
    }

    function formatVnd(amount) {
        return (Number(amount) || 0).toLocaleString('vi-VN') + ' đ';
    }

    function showErrorState(msg) {
        if (detailLoadingState) {
            detailLoadingState.innerHTML = `
                <i class="fa-solid fa-triangle-exclamation" style="color:#dc2626;"></i>
                <p style="color:var(--text-main); font-weight:700; margin-bottom:10px;">${msg}</p>
                <a href="index.html" class="btn-back-home"><i class="fa-solid fa-arrow-left"></i> Quay lại Trang chủ</a>
            `;
        }
    }

    /* ==========================================================================
       1. GALLERY & LIGHTBOX DÙNG CHUNG
       ========================================================================== */
    function renderGallery(mediaList, titleText) {
        activeGalleryMedia =
            Array.isArray(mediaList) && mediaList.length > 0
                ? mediaList
                : [{ fileType: 'image', fileUrl: '../../../../img/logo.jpg', isThumbnail: 1 }];
        activeGalleryIdx = 0;
        galleryTitleText = titleText || 'Hình ảnh SecondHome';
        renderMainGallerySlide();
        renderGalleryThumbs();
    }

    function renderMainGallerySlide() {
        if (!galleryMainStage || activeGalleryMedia.length === 0) return;
        const cur = activeGalleryMedia[activeGalleryIdx];
        const url = resolveMediaUrl(cur.fileUrl);

        if (cur.fileType === 'video') {
            galleryMainStage.innerHTML = `<video src="${url}" controls></video>`;
        } else {
            galleryMainStage.innerHTML = `
                <img src="${url}" alt="${galleryTitleText}">
                <span class="gallery-zoom-badge"><i class="fa-solid fa-magnifying-glass-plus"></i> Phóng to (${activeGalleryIdx + 1}/${activeGalleryMedia.length})</span>
            `;
        }
    }

    function renderGalleryThumbs() {
        if (!galleryThumbsStrip) return;
        if (activeGalleryMedia.length <= 1) {
            galleryThumbsStrip.innerHTML = '';
            return;
        }
        galleryThumbsStrip.innerHTML = activeGalleryMedia
            .map((m, idx) => {
                const url = resolveMediaUrl(m.fileUrl);
                const inner =
                    m.fileType === 'video'
                        ? `<video src="${url}" muted preload="metadata"></video><span class="thumb-vid-icon"><i class="fa-solid fa-play"></i></span>`
                        : `<img src="${url}" alt="Ảnh ${idx + 1}">`;
                return `<div class="gallery-thumb-item ${idx === activeGalleryIdx ? 'active' : ''}" data-gidx="${idx}">${inner}</div>`;
            })
            .join('');

        galleryThumbsStrip.querySelectorAll('[data-gidx]').forEach(el => {
            el.addEventListener('click', () => {
                activeGalleryIdx = Number(el.dataset.gidx);
                renderMainGallerySlide();
                galleryThumbsStrip.querySelectorAll('.gallery-thumb-item').forEach((t, i) => {
                    t.classList.toggle('active', i === activeGalleryIdx);
                });
            });
        });
    }

    if (galleryMainStage) {
        galleryMainStage.addEventListener('click', e => {
            if (e.target.tagName === 'VIDEO') return;
            openDetailLightbox(activeGalleryIdx);
        });
    }

    function renderLightboxSlide() {
        if (!detailLightboxModal || !detailLightboxStage || activeGalleryMedia.length === 0) return;
        const cur = activeGalleryMedia[activeGalleryIdx];
        const url = resolveMediaUrl(cur.fileUrl);
        detailLightboxStage.innerHTML =
            cur.fileType === 'video'
                ? `<video src="${url}" controls autoplay></video>`
                : `<img src="${url}" alt="${galleryTitleText}">`;

        if (detailLightboxCaption) detailLightboxCaption.textContent = galleryTitleText;
        if (detailLightboxCounter) detailLightboxCounter.textContent = `${activeGalleryIdx + 1} / ${activeGalleryMedia.length}`;
        const multi = activeGalleryMedia.length > 1;
        if (detailLightboxPrevBtn) detailLightboxPrevBtn.hidden = !multi;
        if (detailLightboxNextBtn) detailLightboxNextBtn.hidden = !multi;
    }

    function openDetailLightbox(startIdx = 0) {
        if (!detailLightboxModal || activeGalleryMedia.length === 0) return;
        activeGalleryIdx = startIdx;
        renderLightboxSlide();
        detailLightboxModal.hidden = false;
    }

    function closeDetailLightbox() {
        if (!detailLightboxModal) return;
        detailLightboxModal.hidden = true;
        if (detailLightboxStage) detailLightboxStage.innerHTML = '';
    }

    if (closeDetailLightboxBtn) closeDetailLightboxBtn.addEventListener('click', closeDetailLightbox);
    if (detailLightboxPrevBtn) {
        detailLightboxPrevBtn.addEventListener('click', e => {
            e.stopPropagation();
            activeGalleryIdx = (activeGalleryIdx - 1 + activeGalleryMedia.length) % activeGalleryMedia.length;
            renderLightboxSlide();
            renderMainGallerySlide();
        });
    }
    if (detailLightboxNextBtn) {
        detailLightboxNextBtn.addEventListener('click', e => {
            e.stopPropagation();
            activeGalleryIdx = (activeGalleryIdx + 1) % activeGalleryMedia.length;
            renderLightboxSlide();
            renderMainGallerySlide();
        });
    }
    if (detailLightboxModal) {
        detailLightboxModal.addEventListener('click', e => {
            if (e.target === detailLightboxModal) closeDetailLightbox();
        });
    }
    document.addEventListener('keydown', e => {
        if (!detailLightboxModal || detailLightboxModal.hidden) return;
        if (e.key === 'Escape') closeDetailLightbox();
        else if (e.key === 'ArrowLeft' && activeGalleryMedia.length > 1) {
            activeGalleryIdx = (activeGalleryIdx - 1 + activeGalleryMedia.length) % activeGalleryMedia.length;
            renderLightboxSlide();
        } else if (e.key === 'ArrowRight' && activeGalleryMedia.length > 1) {
            activeGalleryIdx = (activeGalleryIdx + 1) % activeGalleryMedia.length;
            renderLightboxSlide();
        }
    });

    /* ==========================================================================
       2. BẢN ĐỒ LEAFLET & THÔNG TIN LIÊN HỆ CHỦ TRỌ
       ========================================================================== */
    function initDetailMap(lat, lng, title, address) {
        const mapEl = document.getElementById('detailLeafletMap');
        const gmapsLink = document.getElementById('googleMapsDirLink');
        const streetBtn = document.getElementById('detailMapStreetBtn');
        const satBtn = document.getElementById('detailMapSatBtn');

        const safeLat = parseFloat(lat) || 10.8231;
        const safeLng = parseFloat(lng) || 106.6297;

        if (gmapsLink) {
            gmapsLink.href = `https://www.google.com/maps?q=${safeLat},${safeLng}`;
        }

        if (!mapEl || typeof L === 'undefined') return;

        streetLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '© OpenStreetMap'
        });
        satLayer = L.tileLayer(
            'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            { maxZoom: 19, attribution: '© Esri Satellite' }
        );

        detailMap = L.map(mapEl, {
            center: [safeLat, safeLng],
            zoom: 16,
            layers: [streetLayer]
        });

        L.marker([safeLat, safeLng])
            .addTo(detailMap)
            .bindPopup(`<strong>${title}</strong><br>${address}`)
            .openPopup();

        setTimeout(() => detailMap.invalidateSize(), 150);

        if (streetBtn && satBtn) {
            streetBtn.addEventListener('click', () => {
                streetBtn.classList.add('active');
                satBtn.classList.remove('active');
                if (detailMap.hasLayer(satLayer)) detailMap.removeLayer(satLayer);
                detailMap.addLayer(streetLayer);
            });
            satBtn.addEventListener('click', () => {
                satBtn.classList.add('active');
                streetBtn.classList.remove('active');
                if (detailMap.hasLayer(streetLayer)) detailMap.removeLayer(streetLayer);
                detailMap.addLayer(satLayer);
            });
        }
    }

    function bindLandlordContact(name, phone, email, reputation = null) {
        const nameEl = document.getElementById('landlordName');
        const phoneEl = document.getElementById('landlordPhone');
        const emailEl = document.getElementById('landlordEmail');
        const callBtn = document.getElementById('callLandlordBtn');
        const copyBtn = document.getElementById('copyPhoneBtn');

        const safePhone = (phone || '').trim();
        if (nameEl) {
            const repHtml =
                reputation && reputation.reviewCount > 0 && reputation.avgRating
                    ? `<div style="margin-top:4px;"><span style="display:inline-flex; align-items:center; gap:4px; padding:2px 9px; border-radius:999px; background:rgba(245,158,11,0.16); color:#d97706; font-size:0.74rem; font-weight:800;"><i class="fa-solid fa-star"></i> ${Number(reputation.avgRating).toFixed(1)} / 5 uy tín (${reputation.reviewCount} người thuê đánh giá)</span></div>`
                    : '';
            nameEl.innerHTML = `${name || 'Chủ trọ SecondHome'}${repHtml}`;
        }
        if (phoneEl) phoneEl.textContent = safePhone || 'Chưa cập nhật';
        if (emailEl) emailEl.textContent = email || 'Chưa cập nhật';

        if (callBtn) {
            if (safePhone) {
                callBtn.href = `tel:${safePhone}`;
            } else {
                callBtn.href = '#';
                callBtn.addEventListener('click', e => {
                    e.preventDefault();
                    showToast('Chủ trọ chưa cập nhật số điện thoại.');
                });
            }
        }

        if (copyBtn) {
            copyBtn.addEventListener('click', async () => {
                if (!safePhone) {
                    showToast('Không có số điện thoại để sao chép.');
                    return;
                }
                try {
                    await navigator.clipboard.writeText(safePhone);
                    showToast(`Đã sao chép SĐT Chủ trọ: ${safePhone}`);
                } catch (e) {
                    showToast(`SĐT Chủ trọ: ${safePhone}`);
                }
            });
        }
    }

    function renderRoomCardsInto(container, rooms, fallbackMotelThumb) {
        if (!container) return;
        if (!rooms || rooms.length === 0) {
            container.innerHTML = `<div class="empty-sub-box" style="grid-column:1/-1;">Hiện chưa có phòng nào trong danh mục này.</div>`;
            return;
        }

        container.innerHTML = rooms
            .map(room => {
                const mediaArr = room.media || [];
                const thumbObj =
                    mediaArr.find(m => m.isThumbnail === 1 && m.fileType !== 'video') ||
                    mediaArr.find(m => m.fileType !== 'video') ||
                    null;
                const coverUrl = thumbObj
                    ? resolveMediaUrl(thumbObj.fileUrl)
                    : resolveMediaUrl(fallbackMotelThumb);

                let statusCls = 'available';
                let statusText = 'Còn trống';
                if (room.status === 'occupied') {
                    statusCls = 'occupied';
                    statusText = 'Đã thuê';
                } else if (room.status === 'maintenance') {
                    statusCls = 'maintenance';
                    statusText = 'Bảo trì';
                }

                return `
                    <a href="room-detail.html?roomID=${room.roomID}" class="detail-room-card">
                        <div class="dr-cover">
                            <img src="${coverUrl}" alt="${room.roomName}">
                            <span class="dr-status ${statusCls}">${statusText}</span>
                        </div>
                        <div class="dr-body">
                            <h4>${room.roomName}</h4>
                            <div class="dr-meta">
                                <span class="dr-price">${formatVnd(room.price)}/tháng</span>
                                <span class="dr-area">${room.area} m²</span>
                            </div>
                            ${
                                Array.isArray(room.amenities) && room.amenities.length > 0
                                    ? `<div class="room-amenities-mini-row">
                                            ${room.amenities
                                                .slice(0, 3)
                                                .map(
                                                    am =>
                                                        `<span class="room-am-tag"><i class="${am.iconClass || 'fa-solid fa-check'}"></i> ${am.amenityName}</span>`
                                                )
                                                .join('')}
                                            ${
                                                room.amenities.length > 3
                                                    ? `<span class="room-am-tag">+${room.amenities.length - 3}</span>`
                                                    : ''
                                            }
                                       </div>`
                                    : ''
                            }
                            <div class="dr-link-cta">
                                <span><i class="fa-regular fa-images"></i> ${mediaArr.length} ảnh phòng</span>
                                <span>Xem chi tiết <i class="fa-solid fa-arrow-right"></i></span>
                            </div>
                        </div>
                    </a>
                `;
            })
            .join('');
    }

    /* ==========================================================================
       3. CHẾ ĐỘ A: CHI TIẾT KHU TRỌ (`motel-detail.html?motelID=...`)
       ========================================================================== */
    async function loadMotelDetailPage() {
        const motelID = Number(params.get('motelID')) || 0;
        if (motelID <= 0) {
            showErrorState('Thiếu mã khu trọ hợp lệ.');
            return;
        }

        try {
            const res = await fetch(`../../../Backend/api/motels.php?action=public_detail&motelID=${motelID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success || !data.motel) {
                showErrorState(data.message || 'Không tìm thấy khu trọ này.');
                return;
            }

            const motel = data.motel;
            const rooms = Array.isArray(data.rooms) ? data.rooms : [];
            const reviews = Array.isArray(data.reviews) ? data.reviews : [];

            document.title = `${motel.motelName} - SecondHome`;
            if (breadcrumbCurrent) breadcrumbCurrent.textContent = motel.motelName;

            const motelThumbObj =
                (motel.media || []).find(m => m.isThumbnail === 1 && m.fileType !== 'video') ||
                (motel.media || []).find(m => m.fileType !== 'video') ||
                null;
            const fallbackThumb = motelThumbObj ? motelThumbObj.fileUrl : null;

            renderGallery(motel.media || [], motel.motelName);

            const idBadge = document.getElementById('motelIdBadge');
            const titleEl = document.getElementById('motelTitle');
            const addrEl = document.getElementById('motelAddress');
            const priceEl = document.getElementById('motelPriceRange');
            const availEl = document.getElementById('motelAvailRoomsCount');
            const totalEl = document.getElementById('motelTotalRoomsCount');
            const descEl = document.getElementById('motelDescription');
            const coordsEl = document.getElementById('motelCoordsText');
            const ratingBadge = document.getElementById('motelRatingBadge');

            if (idBadge) idBadge.textContent = `Mã khu trọ #${motel.motelID}`;
            if (titleEl) titleEl.textContent = motel.motelName;
            if (addrEl) addrEl.innerHTML = `<i class="fa-solid fa-location-dot"></i> <span>${motel.address}</span>`;
            if (priceEl) priceEl.textContent = motel.priceRange || 'Thỏa thuận';
            if (availEl) availEl.textContent = `${rooms.filter(r => r.status === 'available').length} phòng`;
            if (totalEl) totalEl.textContent = `${rooms.length} phòng`;
            if (descEl) descEl.textContent = motel.description || 'Chủ trọ chưa nhập mô tả chi tiết.';
            if (coordsEl) coordsEl.textContent = `Tọa độ ghim: ${motel.latitude}, ${motel.longitude}`;
            if (ratingBadge && data.avgRating) {
                ratingBadge.innerHTML = `<i class="fa-solid fa-star"></i> ${data.avgRating} / 5 (${reviews.length} đánh giá)`;
                ratingBadge.hidden = false;
            }

            // Danh sách phòng thuộc khu trọ + bộ lọc
            const roomsHeadingCount = document.getElementById('motelRoomsHeadingCount');
            const roomsGrid = document.getElementById('motelRoomsGrid');
            const filterTabs = document.getElementById('motelRoomsFilterTabs');
            if (roomsHeadingCount) roomsHeadingCount.textContent = `(${rooms.length})`;
            renderRoomCardsInto(roomsGrid, rooms, fallbackThumb);

            if (filterTabs) {
                filterTabs.querySelectorAll('.m-tab').forEach(tab => {
                    tab.addEventListener('click', () => {
                        filterTabs.querySelectorAll('.m-tab').forEach(t => t.classList.remove('active'));
                        tab.classList.add('active');
                        const f = tab.dataset.rfilter;
                        const filtered = f === 'all' ? rooms : rooms.filter(r => r.status === f);
                        renderRoomCardsInto(roomsGrid, filtered, fallbackThumb);
                    });
                });
            }

            // Đánh giá & Form gửi đánh giá 5 sao
            currentMotelOwnerId = Number(motel.landlordID) || 0;
            currentMotelOwnerName = motel.landlordName || 'Chủ trọ';
            renderMotelReviewsUI(reviews, data.avgRating);
            initMotelReviewForm(motel.motelID, reviews);

            const reportMotelBtn = document.getElementById('reportMotelBtn');
            if (reportMotelBtn && !reportMotelBtn.dataset.bound) {
                reportMotelBtn.dataset.bound = '1';
                reportMotelBtn.addEventListener('click', () => {
                    openReportModal('motel', motel.motelID, `Khu trọ: ${motel.motelName}`);
                });
            }

            bindLandlordContact(motel.landlordName, motel.landlordPhone, motel.landlordEmail, motel.landlordReputation);

            if (detailLoadingState) detailLoadingState.hidden = true;
            if (detailContentWrap) detailContentWrap.hidden = false;

            initDetailMap(motel.latitude, motel.longitude, motel.motelName, motel.address);
        } catch (err) {
            showErrorState('Lỗi kết nối tới máy chủ PHP/MySQL khi tải chi tiết khu trọ.');
        }
    }

    /* ==========================================================================
       3B. HIỂN THỊ & GỬI ĐÁNH GIÁ 5 SAO CHO KHU TRỌ (`api/reviews.php`)
       ========================================================================== */
    function getLoggedUserLocal() {
        try {
            const raw = localStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    let currentMotelOwnerId = 0;
    let currentMotelOwnerName = 'Chủ trọ';

    function renderMotelReviewsUI(reviews, avgRating) {
        const reviewsCountText = document.getElementById('reviewsCountText');
        const reviewsList = document.getElementById('motelReviewsList');
        const ratingBadge = document.getElementById('motelRatingBadge');
        const summaryBox = document.getElementById('reviewsSummaryBox');
        const avgBig = document.getElementById('reviewsAvgBig');
        const avgStars = document.getElementById('reviewsAvgStars');
        const avgCountDesc = document.getElementById('reviewsAvgCountDesc');

        const count = Array.isArray(reviews) ? reviews.length : 0;
        if (reviewsCountText) reviewsCountText.textContent = `(${count})`;

        if (count > 0 && avgRating) {
            const rounded = Math.round(Number(avgRating));
            const starsStr = '★'.repeat(rounded) + '☆'.repeat(5 - rounded);
            if (ratingBadge) {
                ratingBadge.innerHTML = `<i class="fa-solid fa-star"></i> ${Number(avgRating).toFixed(1)} / 5 (${count} đánh giá)`;
                ratingBadge.hidden = false;
            }
            if (summaryBox) summaryBox.hidden = false;
            if (avgBig) avgBig.textContent = Number(avgRating).toFixed(1);
            if (avgStars) avgStars.textContent = starsStr;
            if (avgCountDesc) avgCountDesc.textContent = `Dựa trên ${count} lượt đánh giá từ người thuê`;
        } else {
            if (ratingBadge) ratingBadge.hidden = true;
            if (summaryBox) summaryBox.hidden = true;
        }

        if (!reviewsList) return;
        if (count === 0) {
            reviewsList.innerHTML = `<div class="empty-sub-box">Chưa có đánh giá nào cho khu trọ này. Hãy là người đầu tiên chia sẻ nhận xét!</div>`;
            return;
        }

        const me = getLoggedUserLocal();
        const myUid = me ? Number(me.userID) : 0;
        const myRole = me ? Number(me.roleID) : 0;
        const canLandlordReply = myUid > 0 && (myRole === 1 || (currentMotelOwnerId > 0 && myUid === currentMotelOwnerId));

        reviewsList.innerHTML = reviews
            .map(rv => {
                const rNum = Math.max(1, Math.min(5, Number(rv.rating) || 5));
                const stars = '★'.repeat(rNum) + '☆'.repeat(5 - rNum);
                const canReport = myUid === 0 || Number(rv.reviewerID) !== myUid;
                const hasReply = Boolean(rv.landlordReply && String(rv.landlordReply).trim() !== '');
                const replyBlockHtml = hasReply
                    ? `<div class="review-landlord-reply">
                            <div class="rlr-head">
                                <strong><i class="fa-solid fa-house-user"></i> Phản hồi từ Chủ trọ (${currentMotelOwnerName})</strong>
                                ${rv.repliedAt ? `<small>${rv.repliedAt}</small>` : ''}
                            </div>
                            <p>${rv.landlordReply}</p>
                       </div>`
                    : '';

                const inlineReplyEditorHtml = canLandlordReply
                    ? `<div class="review-reply-editor" id="replyEditor_${rv.reviewID}" hidden>
                            <textarea rows="2" placeholder="Nhập phản hồi lịch sự gửi người thuê (VD: Cảm ơn bạn đã góp ý...)..." id="replyInput_${rv.reviewID}">${hasReply ? String(rv.landlordReply).replace(/</g, '&lt;') : ''}</textarea>
                            <div class="rre-actions">
                                <button type="button" class="rre-cancel" data-cancel-reply="${rv.reviewID}">Hủy</button>
                                <button type="button" class="rre-send" data-send-reply="${rv.reviewID}"><i class="fa-solid fa-paper-plane"></i> Gửi phản hồi</button>
                            </div>
                       </div>`
                    : '';

                return `
                    <div class="review-item">
                        <div class="review-top">
                            <strong><i class="fa-regular fa-circle-user" style="color:#0C5776;"></i> ${rv.reviewerName || 'Người thuê'}</strong>
                            <span class="review-stars" title="${rNum}/5 sao">${stars} <strong>(${rNum}.0)</strong></span>
                        </div>
                        <p style="font-size:0.9rem; color:var(--text-sub); margin-bottom:5px;">${rv.comment || ''}</p>
                        <div class="review-foot-row">
                            <small style="font-size:0.74rem; color:var(--text-muted);"><i class="fa-regular fa-clock"></i> ${rv.createdAt || ''}</small>
                            <div style="display:inline-flex; align-items:center; gap:6px;">
                                ${
                                    canLandlordReply
                                        ? `<button type="button" class="btn-reply-review" data-toggle-reply="${rv.reviewID}"><i class="fa-solid fa-reply"></i> ${hasReply ? 'Sửa phản hồi' : 'Phản hồi'}</button>`
                                        : ''
                                }
                                ${
                                    canReport
                                        ? `<button type="button" class="btn-report-review" data-report-review="${rv.reviewID}" data-rev-author="${(rv.reviewerName || 'Người thuê').replace(/"/g, '&quot;')}"><i class="fa-regular fa-flag"></i> Báo cáo</button>`
                                        : ''
                                }
                            </div>
                        </div>
                        ${replyBlockHtml}
                        ${inlineReplyEditorHtml}
                    </div>
                `;
            })
            .join('');

        reviewsList.querySelectorAll('[data-toggle-reply]').forEach(btn => {
            btn.addEventListener('click', () => {
                const rid = Number(btn.dataset.toggleReply);
                const box = document.getElementById(`replyEditor_${rid}`);
                if (box) {
                    box.hidden = !box.hidden;
                    if (!box.hidden) {
                        const ta = document.getElementById(`replyInput_${rid}`);
                        if (ta) ta.focus();
                    }
                }
            });
        });

        reviewsList.querySelectorAll('[data-cancel-reply]').forEach(btn => {
            btn.addEventListener('click', () => {
                const rid = Number(btn.dataset.cancelReply);
                const box = document.getElementById(`replyEditor_${rid}`);
                if (box) box.hidden = true;
            });
        });

        reviewsList.querySelectorAll('[data-send-reply]').forEach(btn => {
            btn.addEventListener('click', async () => {
                const rid = Number(btn.dataset.sendReply);
                const ta = document.getElementById(`replyInput_${rid}`);
                const replyText = ta ? ta.value.trim() : '';
                if (replyText.length < 2) {
                    showToast('Vui lòng nhập nội dung phản hồi (tối thiểu 2 ký tự)!');
                    if (ta) ta.focus();
                    return;
                }
                btn.disabled = true;
                try {
                    const res = await fetch('../../../Backend/api/reviews.php?action=reply_motel_review', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            actorID: myUid,
                            reviewID: rid,
                            reply: replyText
                        })
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        showToast(data.message || 'Không thể gửi phản hồi lúc này.');
                        return;
                    }
                    renderMotelReviewsUI(data.reviews || [], data.avgRating);
                    showToast(data.message);
                } catch (err) {
                    showToast('Lỗi kết nối khi gửi phản hồi đánh giá.');
                } finally {
                    btn.disabled = false;
                }
            });
        });

        reviewsList.querySelectorAll('[data-report-review]').forEach(btn => {
            btn.addEventListener('click', () => {
                const revId = Number(btn.dataset.reportReview);
                const author = btn.dataset.revAuthor || 'Người thuê';
                openReportModal('review', revId, `Đánh giá #${revId} của ${author}`);
            });
        });

        // Nếu người dùng bấm từ thông báo đánh giá (`#reviewsSection`) -> tự cuộn mượt tới đúng mục Đánh giá & làm nổi bật nhẹ
        if (window.location.hash === '#reviewsSection' && !window.__didScrollToReviewsHash) {
            window.__didScrollToReviewsHash = true;
            const revSec = document.getElementById('reviewsSection');
            if (revSec) {
                setTimeout(() => {
                    revSec.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    revSec.style.transition = 'box-shadow 0.4s ease';
                    revSec.style.boxShadow = '0 0 0 3px rgba(45, 153, 174, 0.55)';
                    setTimeout(() => {
                        revSec.style.boxShadow = '';
                    }, 2200);
                }, 180);
            }
        }
    }

    /* ==========================================================================
       3C. MODAL BÁO CÁO VI PHẠM KHU TRỌ / BÌNH LUẬN (GỬI CẢNH BÁO TỚI ADMIN)
       ========================================================================== */
    const reportContentModal = document.getElementById('reportContentModal');
    const reportModalTitle = document.getElementById('reportModalTitle');
    const reportModalSubtitle = document.getElementById('reportModalSubtitle');
    const reportReasonSelect = document.getElementById('reportReasonSelect');
    const reportDetailsInput = document.getElementById('reportDetailsInput');
    const reportContentForm = document.getElementById('reportContentForm');
    const closeReportModalBtn = document.getElementById('closeReportModalBtn');
    const cancelReportModalBtn = document.getElementById('cancelReportModalBtn');
    const submitReportBtn = document.getElementById('submitReportBtn');
    let pendingReportTarget = null;

    function openReportModal(targetType, targetID, subtitleText) {
        const user = getLoggedUserLocal();
        if (!user || !user.userID) {
            showToast('Vui lòng đăng nhập tài khoản để gửi báo cáo vi phạm!');
            return;
        }
        if (!reportContentModal) return;

        pendingReportTarget = { targetType, targetID };
        const isMotel = targetType === 'motel';
        if (reportModalTitle) {
            reportModalTitle.innerHTML = isMotel
                ? '<i class="fa-solid fa-flag" style="color:#dc2626;"></i> Báo Cáo Khu Trọ Vi Phạm'
                : '<i class="fa-solid fa-flag" style="color:#dc2626;"></i> Báo Cáo Bình Luận Vi Phạm';
        }
        if (reportModalSubtitle) reportModalSubtitle.textContent = subtitleText || '—';

        const reasons = isMotel
            ? [
                  'Thông tin giá phòng / diện tích sai sự thật',
                  'Hình ảnh giả mạo hoặc không đúng thực tế',
                  'Nghi vấn lừa đảo tiền đặt cọc',
                  'Nội dung đăng tải phản cảm / vi phạm quy định'
              ]
            : [
                  'Ngôn từ thô tục, xúc phạm hoặc công kích cá nhân',
                  'Spam, quảng cáo rác hoặc chứa đường dẫn lừa đảo',
                  'Đánh giá giả mạo, vu khống sai sự thật',
                  'Tiết lộ thông tin cá nhân / quấy rối'
              ];

        if (reportReasonSelect) {
            reportReasonSelect.innerHTML = reasons.map(r => `<option value="${r}">${r}</option>`).join('');
        }
        if (reportDetailsInput) reportDetailsInput.value = '';
        reportContentModal.hidden = false;
    }

    function closeReportModal() {
        if (reportContentModal) reportContentModal.hidden = true;
        pendingReportTarget = null;
    }

    if (closeReportModalBtn) closeReportModalBtn.addEventListener('click', closeReportModal);
    if (cancelReportModalBtn) cancelReportModalBtn.addEventListener('click', closeReportModal);

    if (reportContentForm) {
        reportContentForm.addEventListener('submit', async e => {
            e.preventDefault();
            const user = getLoggedUserLocal();
            if (!user || !user.userID || !pendingReportTarget) return;

            const reason = reportReasonSelect ? reportReasonSelect.value.trim() : '';
            const details = reportDetailsInput ? reportDetailsInput.value.trim() : '';
            if (!reason) {
                showToast('Vui lòng chọn lý do báo cáo!');
                return;
            }

            if (submitReportBtn) submitReportBtn.disabled = true;
            try {
                const res = await fetch('../../../Backend/api/reviews.php?action=report_content', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        reporterID: user.userID,
                        targetType: pendingReportTarget.targetType,
                        targetID: pendingReportTarget.targetID,
                        reason,
                        details
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể gửi báo cáo lúc này.');
                    return;
                }
                closeReportModal();
                showToast(data.message);
            } catch (err) {
                showToast('Lỗi kết nối khi gửi báo cáo vi phạm.');
            } finally {
                if (submitReportBtn) submitReportBtn.disabled = false;
            }
        });
    }

    function initMotelReviewForm(motelID, existingReviews) {
        const reviewFormWrap = document.getElementById('reviewFormWrap');
        const reviewLoginPrompt = document.getElementById('reviewLoginPrompt');
        const motelReviewForm = document.getElementById('motelReviewForm');
        const starPickerRow = document.getElementById('starPickerRow');
        const starPickerLabel = document.getElementById('starPickerLabel');
        const reviewCommentInput = document.getElementById('reviewCommentInput');
        const reviewFormTitle = document.getElementById('reviewFormTitle');
        const submitReviewBtn = document.getElementById('submitReviewBtn');
        const submitReviewBtnText = document.getElementById('submitReviewBtnText');

        const user = getLoggedUserLocal();
        if (!user || !user.userID) {
            if (reviewFormWrap) reviewFormWrap.hidden = true;
            if (reviewLoginPrompt) reviewLoginPrompt.hidden = false;
            return;
        }

        if (reviewLoginPrompt) reviewLoginPrompt.hidden = true;
        if (reviewFormWrap) reviewFormWrap.hidden = false;

        const starLabels = {
            1: '1 sao — Rất tệ',
            2: '2 sao — Chưa hài lòng',
            3: '3 sao — Bình thường',
            4: '4 sao — Tốt',
            5: '5 sao — Tuyệt vời'
        };

        let selectedRating = 5;

        // Nếu người dùng đã từng đánh giá khu trọ này -> điền sẵn để dễ cập nhật
        const myOldReview = (existingReviews || []).find(r => Number(r.reviewerID) === Number(user.userID));
        if (myOldReview) {
            selectedRating = Number(myOldReview.rating) || 5;
            if (reviewCommentInput) reviewCommentInput.value = myOldReview.comment || '';
            if (reviewFormTitle) reviewFormTitle.innerHTML = '<i class="fa-solid fa-pen-to-square"></i> Chỉnh sửa đánh giá của bạn';
            if (submitReviewBtnText) submitReviewBtnText.textContent = 'Cập Nhật Đánh Giá';
        }

        function paintStars(val, isHover = false) {
            if (!starPickerRow) return;
            starPickerRow.querySelectorAll('.star-pick-btn').forEach(btn => {
                const s = Number(btn.dataset.star);
                btn.classList.toggle('active', !isHover && s <= val);
                btn.classList.toggle('hover', isHover && s <= val);
            });
            if (starPickerLabel) starPickerLabel.textContent = starLabels[val] || `${val} sao`;
        }

        paintStars(selectedRating, false);

        if (starPickerRow) {
            starPickerRow.querySelectorAll('.star-pick-btn').forEach(btn => {
                btn.addEventListener('mouseenter', () => paintStars(Number(btn.dataset.star), true));
                btn.addEventListener('click', () => {
                    selectedRating = Number(btn.dataset.star);
                    paintStars(selectedRating, false);
                });
            });
            starPickerRow.addEventListener('mouseleave', () => paintStars(selectedRating, false));
        }

        if (motelReviewForm) {
            motelReviewForm.addEventListener('submit', async e => {
                e.preventDefault();
                const comment = reviewCommentInput ? reviewCommentInput.value.trim() : '';
                if (comment.length < 3) {
                    showToast('Vui lòng nhập nhận xét (tối thiểu 3 ký tự)!');
                    if (reviewCommentInput) reviewCommentInput.focus();
                    return;
                }

                if (submitReviewBtn) submitReviewBtn.disabled = true;
                try {
                    const res = await fetch('../../../Backend/api/reviews.php?action=submit_motel_review', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            motelID,
                            reviewerID: user.userID,
                            rating: selectedRating,
                            comment
                        })
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        showToast(data.message || 'Không thể gửi đánh giá.');
                        return;
                    }

                    renderMotelReviewsUI(data.reviews || [], data.avgRating);
                    if (reviewFormTitle) reviewFormTitle.innerHTML = '<i class="fa-solid fa-pen-to-square"></i> Chỉnh sửa đánh giá của bạn';
                    if (submitReviewBtnText) submitReviewBtnText.textContent = 'Cập Nhật Đánh Giá';
                    showToast(data.message);
                } catch (err) {
                    showToast('Lỗi kết nối máy chủ khi gửi đánh giá.');
                } finally {
                    if (submitReviewBtn) submitReviewBtn.disabled = false;
                }
            });
        }
    }

    /* ==========================================================================
       4. CHẾ ĐỘ B: CHI TIẾT PHÒNG TRỌ (`room-detail.html?roomID=...`)
       ========================================================================== */
    async function loadRoomDetailPage() {
        const roomID = Number(params.get('roomID')) || 0;
        if (roomID <= 0) {
            showErrorState('Thiếu mã phòng trọ hợp lệ.');
            return;
        }

        try {
            const res = await fetch(`../../../Backend/api/rooms.php?action=public_room_detail&roomID=${roomID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success || !data.room || !data.motel) {
                showErrorState(data.message || 'Không tìm thấy phòng trọ này.');
                return;
            }

            const room = data.room;
            const motel = data.motel;
            const otherRooms = Array.isArray(data.otherRooms) ? data.otherRooms : [];

            document.title = `${room.roomName} - ${motel.motelName} | SecondHome`;
            if (breadcrumbCurrent) breadcrumbCurrent.textContent = room.roomName;

            const breadcrumbParent = document.getElementById('breadcrumbParentMotel');
            if (breadcrumbParent) {
                breadcrumbParent.textContent = motel.motelName;
                breadcrumbParent.href = `motel-detail.html?motelID=${motel.motelID}`;
            }

            const roomMedia = Array.isArray(room.media) ? room.media : [];
            const motelMedia = Array.isArray(motel.media) ? motel.media : [];

            const roomGalleryTabs = document.getElementById('roomGalleryTabs');
            const roomMediaCountNum = document.getElementById('roomMediaCountNum');
            const motelMediaCountNum = document.getElementById('motelMediaCountNum');

            if (roomMediaCountNum) roomMediaCountNum.textContent = roomMedia.length;
            if (motelMediaCountNum) motelMediaCountNum.textContent = motelMedia.length;

            if (roomMedia.length > 0 && motelMedia.length > 0 && roomGalleryTabs) {
                roomGalleryTabs.hidden = false;
                renderGallery(roomMedia, `${room.roomName} - ${motel.motelName}`);
                roomGalleryTabs.querySelectorAll('.g-tab').forEach(btn => {
                    btn.addEventListener('click', () => {
                        roomGalleryTabs.querySelectorAll('.g-tab').forEach(b => b.classList.remove('active'));
                        btn.classList.add('active');
                        if (btn.dataset.gsrc === 'room') {
                            renderGallery(roomMedia, `${room.roomName} (Ảnh phòng)`);
                        } else {
                            renderGallery(motelMedia, `${motel.motelName} (Ảnh khu trọ)`);
                        }
                    });
                });
            } else if (roomMedia.length > 0) {
                renderGallery(roomMedia, `${room.roomName} - ${motel.motelName}`);
            } else {
                renderGallery(motelMedia, `${room.roomName} - ${motel.motelName}`);
            }

            // Thông tin phòng
            const statusPill = document.getElementById('roomStatusPill');
            const idBadge = document.getElementById('roomIdBadge');
            const titleEl = document.getElementById('roomTitle');
            const parentLink = document.getElementById('parentMotelLink');
            const addrEl = document.getElementById('roomAddress');
            const priceEl = document.getElementById('roomPriceVal');
            const areaEl = document.getElementById('roomAreaVal');
            const statusTextEl = document.getElementById('roomStatusTextVal');
            const descEl = document.getElementById('roomMotelDescription');
            const coordsEl = document.getElementById('roomCoordsText');
            const viewFullMotelBtn = document.getElementById('viewFullMotelBtn');

            let stCls = 'available';
            let stLabel = 'Còn trống (Sẵn sàng cho thuê)';
            let stShort = 'Còn trống';
            if (room.status === 'occupied') {
                stCls = 'occupied';
                stLabel = 'Đã cho thuê';
                stShort = 'Đã thuê';
            } else if (room.status === 'maintenance') {
                stCls = 'maintenance';
                stLabel = 'Đang bảo trì / Sửa chữa';
                stShort = 'Đang bảo trì';
            }

            if (statusPill) {
                statusPill.className = `room-status-pill ${stCls}`;
                statusPill.innerHTML = `<i class="fa-solid fa-door-open"></i> ${stLabel}`;
            }
            if (idBadge) idBadge.textContent = `Mã phòng #${room.roomID}`;
            if (titleEl) titleEl.textContent = room.roomName;
            if (parentLink) {
                parentLink.textContent = motel.motelName;
                parentLink.href = `motel-detail.html?motelID=${motel.motelID}`;
            }
            if (addrEl) addrEl.innerHTML = `<i class="fa-solid fa-location-dot"></i> <span>${motel.address}</span>`;
            if (priceEl) priceEl.textContent = `${formatVnd(room.price)}/tháng`;
            if (areaEl) areaEl.textContent = `${room.area} m²`;
            if (statusTextEl) statusTextEl.textContent = stShort;
            if (descEl) descEl.textContent = motel.description || 'Chưa có mô tả chi tiết cho khu trọ này.';
            if (coordsEl) coordsEl.textContent = `Tọa độ khu trọ: ${motel.latitude}, ${motel.longitude}`;
            if (viewFullMotelBtn) viewFullMotelBtn.href = `motel-detail.html?motelID=${motel.motelID}`;

            // Hiển thị tiện ích riêng của phòng (`amenity` + `room_amenity`)
            const roomAmenitiesBlock = document.getElementById('roomAmenitiesBlock');
            const roomDetailAmenitiesGrid = document.getElementById('roomDetailAmenitiesGrid');
            if (roomAmenitiesBlock && roomDetailAmenitiesGrid) {
                const amList = Array.isArray(room.amenities) ? room.amenities : [];
                if (amList.length > 0) {
                    roomAmenitiesBlock.hidden = false;
                    roomDetailAmenitiesGrid.innerHTML = amList
                        .map(
                            am => `
                            <div class="room-detail-am-item">
                                <i class="${am.iconClass || 'fa-solid fa-circle-check'}"></i>
                                <span>${am.amenityName}</span>
                            </div>
                        `
                        )
                        .join('');
                } else {
                    roomAmenitiesBlock.hidden = true;
                }
            }

            // Các phòng khác cùng khu trọ
            const otherSection = document.getElementById('otherRoomsSection');
            const otherGrid = document.getElementById('otherRoomsGrid');
            if (otherRooms.length > 0 && otherSection && otherGrid) {
                const motelThumbObj =
                    motelMedia.find(m => m.isThumbnail === 1 && m.fileType !== 'video') ||
                    motelMedia.find(m => m.fileType !== 'video') ||
                    null;
                otherSection.hidden = false;
                renderRoomCardsInto(otherGrid, otherRooms, motelThumbObj ? motelThumbObj.fileUrl : null);
            }

            bindLandlordContact(motel.landlordName, motel.landlordPhone, motel.landlordEmail, motel.landlordReputation);

            if (detailLoadingState) detailLoadingState.hidden = true;
            if (detailContentWrap) detailContentWrap.hidden = false;

            initDetailMap(motel.latitude, motel.longitude, `${room.roomName} (${motel.motelName})`, motel.address);
        } catch (err) {
            showErrorState('Lỗi kết nối tới máy chủ PHP/MySQL khi tải chi tiết phòng trọ.');
        }
    }

    let toastTimer = null;
    function showToast(msg) {
        if (!toastBox) return;
        toastBox.textContent = msg;
        toastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastBox.hidden = true;
        }, 3200);
    }

    if (pageMode === 'room') {
        loadRoomDetailPage();
    } else {
        loadMotelDetailPage();
    }
});
