/**
 * SecondHome - Split-Screen Map Finder & Real-Time Routing Controller
 * File: Src/Frontend/assets/js/map-finder.js
 * - Tìm kiếm bất kỳ trường ĐH, công ty, địa chỉ tại Việt Nam (OpenStreetMap Nominatim + Photon)
 * - Hỗ trợ lấy GPS hiện tại & Chấm trực tiếp điểm bất kỳ trên bản đồ (Reverse Geocoding)
 * - Lọc Khu trọ theo bán kính động (1 - 25 km hoặc không giới hạn) & sắp xếp gần nhất trước
 * - Vẽ tuyến đường đi thực tế (OSRM Routing API) + hiển thị km đường bộ, thời gian xe máy/ô tô & mở Google Maps
 */

document.addEventListener('DOMContentLoaded', () => {
    const mfPlaceInput = document.getElementById('mfPlaceInput');
    const mfClearOriginBtn = document.getElementById('mfClearOriginBtn');
    const mfSearchGoBtn = document.getElementById('mfSearchGoBtn');
    const mfSuggestions = document.getElementById('mfSuggestions');
    const mfGpsBtn = document.getElementById('mfGpsBtn');
    const mfPinDropBtn = document.getElementById('mfPinDropBtn');
    const mfResetBtn = document.getElementById('mfResetBtn');
    const mfOriginBanner = document.getElementById('mfOriginBanner');
    const mfOriginLabel = document.getElementById('mfOriginLabel');
    const mfRadiusSlider = document.getElementById('mfRadiusSlider');
    const mfRadiusValueText = document.getElementById('mfRadiusValueText');
    const mfOnlyAvailableCheck = document.getElementById('mfOnlyAvailableCheck');
    const mfResultCount = document.getElementById('mfResultCount');
    const mfMotelList = document.getElementById('mfMotelList');
    const mfPinDropBanner = document.getElementById('mfPinDropBanner');
    const mfCancelPinDropBtn = document.getElementById('mfCancelPinDropBtn');
    const mfRouteCard = document.getElementById('mfRouteCard');
    const mfCloseRouteBtn = document.getElementById('mfCloseRouteBtn');
    const mfRouteEndpoints = document.getElementById('mfRouteEndpoints');
    const mfRouteDistText = document.getElementById('mfRouteDistText');
    const mfRouteBikeText = document.getElementById('mfRouteBikeText');
    const mfRouteCarText = document.getElementById('mfRouteCarText');
    const mfOpenGoogleMapsBtn = document.getElementById('mfOpenGoogleMapsBtn');
    const mfRouteDetailBtn = document.getElementById('mfRouteDetailBtn');
    const mfToastBox = document.getElementById('mfToastBox');
    const mfMapEl = document.getElementById('mfLeafletMap');

    let allMotels = [];
    let roomsStatsByMotel = new Map();
    let activeOrigin = null; // { label, lat, lng }
    let selectedMotelID = null;
    let isPinDropMode = false;
    let radiusKmLimit = null; // null = không giới hạn

    // Leaflet layers
    let map = null;
    let motelMarkersLayer = null;
    let originMarker = null;
    let radiusCircle = null;
    let routeLayer = null;
    const markerByMotelId = new Map();

    let toastTimer = null;
    function showToast(msg) {
        if (!mfToastBox) return;
        mfToastBox.textContent = msg;
        mfToastBox.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            mfToastBox.hidden = true;
        }, 3600);
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function resolveMediaUrl(rawUrl) {
        if (!rawUrl) return '../../../../img/logo.jpg';
        const url = String(rawUrl).trim();
        if (url.startsWith('http://') || url.startsWith('https://') || url.startsWith('data:')) return url;
        if (url.startsWith('../../../../')) return url;
        if (url.startsWith('img/')) return '../../../../' + url;
        return '../../../../' + url.replace(/^\/+/, '');
    }

    function formatShortPrice(val) {
        const n = Number(val);
        if (!Number.isFinite(n) || n <= 0) return 'Liên hệ';
        if (n >= 1000000) {
            const tr = n / 1000000;
            return `${Number.isInteger(tr) ? tr : tr.toFixed(1)}tr`;
        }
        return `${Math.round(n / 1000)}k`;
    }

    function formatFullVnd(val) {
        const n = Number(val);
        if (!Number.isFinite(n) || n <= 0) return 'Liên hệ';
        return n.toLocaleString('vi-VN') + ' đ';
    }

    function calcHaversineKm(lat1, lng1, lat2, lng2) {
        const R = 6371;
        const dLat = ((lat2 - lat1) * Math.PI) / 180;
        const dLng = ((lng2 - lng1) * Math.PI) / 180;
        const a =
            Math.sin(dLat / 2) * Math.sin(dLat / 2) +
            Math.cos((lat1 * Math.PI) / 180) *
                Math.cos((lat2 * Math.PI) / 180) *
                Math.sin(dLng / 2) *
                Math.sin(dLng / 2);
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    function formatKm(km) {
        if (km === null || !Number.isFinite(km)) return '—';
        return km < 1 ? `${Math.round(km * 1000)} m` : `${km.toFixed(1)} km`;
    }

    function formatDurationMinutes(mins) {
        const m = Math.max(1, Math.round(mins));
        if (m < 60) return `${m} phút`;
        const h = Math.floor(m / 60);
        const rem = m % 60;
        return rem > 0 ? `${h}g ${rem}p` : `${h} giờ`;
    }

    /* ==========================================================================
       1. KHỞI TẠO BẢN ĐỒ LEAFLET
       ========================================================================== */
    function initMap() {
        if (typeof L === 'undefined' || !mfMapEl) return;
        map = L.map(mfMapEl, { zoomControl: true }).setView([10.8231, 106.6297], 11);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(map);

        motelMarkersLayer = L.layerGroup().addTo(map);

        map.on('click', async e => {
            if (!isPinDropMode) return;
            const { lat, lng } = e.latlng;
            setPinDropMode(false);
            showToast('Đang xác định địa chỉ tại điểm bạn vừa chấm...');
            const label = await reverseGeocodeVietnam(lat, lng);
            setOrigin({ label, lat, lng }, true);
        });
    }

    /* ==========================================================================
       2. TÌM ĐỊA ĐIỂM TỰ DO QUA BACKEND PROXY geocode.php (CÓ FUZZY SỬA CHÍNH TẢ + CACHE)
       ========================================================================== */
    const placeSearchCache = new Map();
    let activeSearchAbort = null;

    async function searchPlacesVietnam(query) {
        const cleanQ = String(query || '').trim();
        if (cleanQ.length < 2) return [];

        // Hỗ trợ dán trực tiếp tọa độ Google Maps (VD: "10.9068, 106.7019")
        const coordMatch = cleanQ.match(/^(\d{1,2}\.\d+)\s*,\s*(\d{2,3}\.\d+)$/);
        if (coordMatch) {
            const cLat = Number(coordMatch[1]);
            const cLng = Number(coordMatch[2]);
            return [
                {
                    title: `Tọa độ (${cLat.toFixed(4)}, ${cLng.toFixed(4)})`,
                    subtitle: 'Tọa độ GPS dán trực tiếp',
                    lat: cLat,
                    lng: cLng
                }
            ];
        }

        const cacheKey = cleanQ.toLowerCase();
        if (placeSearchCache.has(cacheKey)) return placeSearchCache.get(cacheKey);

        if (activeSearchAbort) activeSearchAbort.abort();
        activeSearchAbort = new AbortController();

        try {
            const res = await fetch(`../../../Backend/api/geocode.php?q=${encodeURIComponent(cleanQ)}`, {
                credentials: 'same-origin',
                signal: activeSearchAbort.signal
            });
            if (!res.ok) return [];
            const data = await res.json();
            const list = data && data.success && Array.isArray(data.results) ? data.results : [];
            if (list.length > 0) placeSearchCache.set(cacheKey, list);
            return list;
        } catch (e) {
            return [];
        }
    }

    async function resolvePlaceCoords(item) {
        if (!item) return null;
        if (item.lat !== null && item.lat !== undefined && item.lng !== null && item.lng !== undefined) {
            const nLat = Number(item.lat);
            const nLng = Number(item.lng);
            if (Number.isFinite(nLat) && Number.isFinite(nLng) && (nLat !== 0 || nLng !== 0)) {
                return { lat: nLat, lng: nLng };
            }
        }
        if (!item.placeId) return null;
        try {
            const res = await fetch(
                `../../../Backend/api/geocode.php?action=place_detail&place_id=${encodeURIComponent(item.placeId)}`,
                { credentials: 'same-origin' }
            );
            if (!res.ok) return null;
            const data = await res.json();
            if (data && data.success && Number.isFinite(Number(data.lat)) && Number.isFinite(Number(data.lng))) {
                item.lat = Number(data.lat);
                item.lng = Number(data.lng);
                return { lat: item.lat, lng: item.lng };
            }
        } catch (e) {}
        return null;
    }

    async function reverseGeocodeVietnam(lat, lng) {
        try {
            const res = await fetch(
                `../../../Backend/api/geocode.php?action=reverse&lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}`,
                { credentials: 'same-origin' }
            );
            if (res.ok) {
                const data = await res.json();
                if (data && data.success && data.label) return data.label;
            }
        } catch (e) {}
        return `Vị trí đã chấm (${lat.toFixed(4)}, ${lng.toFixed(4)})`;
    }

    /* ==========================================================================
       3. TẢI DỮ LIỆU KHU TRỌ & PHÒNG TRỌ THẬT TỪ CSDL
       ========================================================================== */
    async function loadMotelsAndRooms() {
        try {
            const [mRes, rRes] = await Promise.all([
                fetch('../../../Backend/api/motels.php?action=public_list', { credentials: 'same-origin', cache: 'no-store' }),
                fetch('../../../Backend/api/rooms.php?action=public_rooms', { credentials: 'same-origin', cache: 'no-store' })
            ]);
            const mData = await mRes.json();
            const rData = await rRes.json();

            allMotels = mRes.ok && mData.success && Array.isArray(mData.motels) ? mData.motels : [];
            const rooms = rRes.ok && rData.success && Array.isArray(rData.rooms) ? rData.rooms : [];

            roomsStatsByMotel = new Map();
            rooms.forEach(r => {
                const mid = Number(r.motelID);
                const cur = roomsStatsByMotel.get(mid) || { total: 0, available: 0, minPrice: Infinity, maxPrice: 0 };
                cur.total += 1;
                if (r.status === 'available') cur.available += 1;
                const p = Number(r.price);
                if (Number.isFinite(p) && p > 0) {
                    if (p < cur.minPrice) cur.minPrice = p;
                    if (p > cur.maxPrice) cur.maxPrice = p;
                }
                roomsStatsByMotel.set(mid, cur);
            });
        } catch (e) {
            allMotels = [];
        }

        // Kiểm tra tham số ?lat=...&lng=...&label=... truyền từ Trang chủ sang
        const params = new URLSearchParams(window.location.search);
        const qLat = Number(params.get('lat'));
        const qLng = Number(params.get('lng'));
        const qLabel = params.get('label');
        if (Number.isFinite(qLat) && Number.isFinite(qLng) && qLat !== 0 && qLng !== 0) {
            setOrigin({ label: qLabel || 'Điểm đã chọn', lat: qLat, lng: qLng }, false);
        } else {
            renderAll(true);
        }
    }

    /* ==========================================================================
       4. QUẢN LÝ MỐC TÌM KIẾM, BÁN KÍNH & CHẾ ĐỘ CHẤM ĐIỂM
       ========================================================================== */
    function setPinDropMode(enable) {
        isPinDropMode = Boolean(enable);
        if (mfPinDropBtn) {
            mfPinDropBtn.classList.toggle('is-active', isPinDropMode);
            mfPinDropBtn.setAttribute('aria-pressed', String(isPinDropMode));
        }
        if (mfPinDropBanner) mfPinDropBanner.hidden = !isPinDropMode;
        if (mfMapEl) mfMapEl.classList.toggle('is-pindrop-cursor', isPinDropMode);
    }

    function updateRadiusVisuals() {
        if (!mfRadiusSlider || !mfRadiusValueText) return;
        if (!activeOrigin) {
            mfRadiusSlider.disabled = true;
            mfRadiusSlider.value = '26';
            radiusKmLimit = null;
            mfRadiusValueText.textContent = 'Chọn mốc trước';
        } else {
            mfRadiusSlider.disabled = false;
            const val = Number(mfRadiusSlider.value);
            if (val >= 26) {
                radiusKmLimit = null;
                mfRadiusValueText.textContent = 'Không giới hạn';
            } else {
                radiusKmLimit = val;
                mfRadiusValueText.textContent = `Trong vòng ${val} km`;
            }
        }
        drawOriginAndRadiusOnMap();
    }

    function drawOriginAndRadiusOnMap() {
        if (!map) return;
        if (originMarker) {
            map.removeLayer(originMarker);
            originMarker = null;
        }
        if (radiusCircle) {
            map.removeLayer(radiusCircle);
            radiusCircle = null;
        }
        if (!activeOrigin) return;

        const originIcon = L.divIcon({
            className: '',
            html: `<div class="mf-origin-pin" title="${escapeHtml(activeOrigin.label)}"><i class="fa-solid fa-graduation-cap"></i></div>`,
            iconSize: [34, 34],
            iconAnchor: [17, 17]
        });

        originMarker = L.marker([activeOrigin.lat, activeOrigin.lng], { icon: originIcon, zIndexOffset: 1000 })
            .addTo(map)
            .bindTooltip(`<strong>Mốc: ${escapeHtml(activeOrigin.label)}</strong>`, { direction: 'top', offset: [0, -16] });

        if (radiusKmLimit !== null) {
            radiusCircle = L.circle([activeOrigin.lat, activeOrigin.lng], {
                radius: radiusKmLimit * 1000,
                color: '#0C5776',
                weight: 2,
                dashArray: '6 6',
                fillColor: '#2D99AE',
                fillOpacity: 0.12
            }).addTo(map);
        }
    }

    function clearRoute() {
        if (routeLayer && map) {
            map.removeLayer(routeLayer);
            routeLayer = null;
        }
        if (mfRouteCard) mfRouteCard.hidden = true;
    }

    function setOrigin(originObj, notify = true) {
        activeOrigin = originObj;
        clearRoute();

        if (originObj) {
            if (mfPlaceInput) mfPlaceInput.value = originObj.label;
            if (mfClearOriginBtn) mfClearOriginBtn.hidden = false;
            if (mfOriginBanner) mfOriginBanner.hidden = false;
            if (mfOriginLabel) mfOriginLabel.textContent = originObj.label;
            if (mfSuggestions) mfSuggestions.hidden = true;
            if (mfRadiusSlider && mfRadiusSlider.disabled) {
                mfRadiusSlider.disabled = false;
                mfRadiusSlider.value = '26';
            }
            if (notify) showToast(`Đã đặt mốc tìm kiếm tại "${originObj.label}"!`);
        } else {
            if (mfPlaceInput) mfPlaceInput.value = '';
            if (mfClearOriginBtn) mfClearOriginBtn.hidden = true;
            if (mfOriginBanner) mfOriginBanner.hidden = true;
            if (mfSuggestions) mfSuggestions.hidden = true;
        }

        updateRadiusVisuals();
        renderAll(true);
    }

    /* ==========================================================================
       5. LỌC, SẮP XẾP & HIỂN THỊ DANH SÁCH + MARKER BẢN ĐỒ
       ========================================================================== */
    function getPreparedMotels() {
        const onlyAvail = Boolean(mfOnlyAvailableCheck && mfOnlyAvailableCheck.checked);

        let list = allMotels
            .map(m => {
                const stats = roomsStatsByMotel.get(Number(m.motelID)) || {
                    total: 0,
                    available: 0,
                    minPrice: Number(m.minPrice) || 0,
                    maxPrice: Number(m.maxPrice) || 0
                };
                const minP = stats.minPrice !== Infinity && stats.minPrice > 0 ? stats.minPrice : Number(m.minPrice) || 0;
                const maxP = stats.maxPrice > 0 ? stats.maxPrice : Number(m.maxPrice) || minP;
                const lat = Number(m.latitude);
                const lng = Number(m.longitude);
                const validCoords = Number.isFinite(lat) && Number.isFinite(lng) && !(lat === 0 && lng === 0);
                const distKm = activeOrigin && validCoords ? calcHaversineKm(activeOrigin.lat, activeOrigin.lng, lat, lng) : null;
                return {
                    ...m,
                    _lat: lat,
                    _lng: lng,
                    _validCoords: validCoords,
                    _distKm: distKm,
                    _availableRooms: stats.available,
                    _totalRooms: stats.total,
                    _minPrice: minP,
                    _maxPrice: maxP
                };
            })
            .filter(m => {
                if (onlyAvail && m._availableRooms <= 0) return false;
                if (activeOrigin && radiusKmLimit !== null) {
                    if (m._distKm === null || m._distKm > radiusKmLimit) return false;
                }
                return true;
            });

        if (activeOrigin) {
            list.sort((a, b) => (a._distKm === null ? 99999 : a._distKm) - (b._distKm === null ? 99999 : b._distKm));
        }

        return list;
    }

    function renderAll(shouldFitBounds = false) {
        const motels = getPreparedMotels();
        if (mfResultCount) {
            mfResultCount.textContent = `${motels.length} khu trọ phù hợp`;
        }
        renderMotelList(motels);
        renderMapMarkers(motels, shouldFitBounds);
    }

    function renderMotelList(motels) {
        if (!mfMotelList) return;
        if (!motels.length) {
            mfMotelList.innerHTML = `
                <div class="mf-empty-state">
                    <i class="fa-solid fa-compass"></i>
                    <p><strong>Không có khu trọ nào trong phạm vi này.</strong><br>Hãy kéo rộng thanh bán kính tìm kiếm hoặc bỏ lọc phòng trống.</p>
                </div>
            `;
            return;
        }

        mfMotelList.innerHTML = motels
            .map(m => {
                const mediaArr = Array.isArray(m.media) ? m.media : [];
                const thumb =
                    mediaArr.find(x => Number(x.isThumbnail) === 1 && x.fileType !== 'video') ||
                    mediaArr.find(x => x.fileType !== 'video') ||
                    { fileUrl: '../../../../img/logo.jpg' };

                const priceText =
                    m._minPrice > 0
                        ? m._maxPrice > m._minPrice
                            ? `${formatShortPrice(m._minPrice)} - ${formatShortPrice(m._maxPrice)}`
                            : formatFullVnd(m._minPrice)
                        : 'Liên hệ';

                const availHtml =
                    m._availableRooms > 0
                        ? `<span class="mf-card-avail">${m._availableRooms} phòng trống</span>`
                        : `<span class="mf-card-avail is-full">Tạm hết phòng</span>`;

                const distHtml =
                    m._distKm !== null
                        ? `<div class="mf-card-dist"><i class="fa-solid fa-location-arrow"></i> Cách mốc <strong>${formatKm(m._distKm)}</strong></div>`
                        : '';

                const isSel = Number(selectedMotelID) === Number(m.motelID);

                return `
                    <article class="mf-motel-card ${isSel ? 'is-selected' : ''}" data-motel-id="${m.motelID}">
                        <img class="mf-card-thumb" src="${resolveMediaUrl(thumb.fileUrl)}" alt="${escapeHtml(m.motelName)}">
                        <div class="mf-card-body">
                            <h3 class="mf-card-title">${escapeHtml(m.motelName)}</h3>
                            <p class="mf-card-addr"><i class="fa-solid fa-location-dot"></i> ${escapeHtml(m.address)}</p>
                            <div class="mf-card-meta">
                                <span class="mf-card-price">${priceText}</span>
                                ${availHtml}
                            </div>
                            ${distHtml}
                            <div class="mf-card-actions">
                                <button type="button" class="mf-btn-route" data-route-motel="${m.motelID}">
                                    <i class="fa-solid fa-route"></i> Vẽ đường đi
                                </button>
                                <a href="motel-detail.html?motelID=${m.motelID}" class="mf-btn-view">
                                    Chi tiết <i class="fa-solid fa-arrow-right"></i>
                                </a>
                            </div>
                        </div>
                    </article>
                `;
            })
            .join('');

        mfMotelList.querySelectorAll('.mf-motel-card').forEach(card => {
            card.addEventListener('click', e => {
                if (e.target.closest('a') || e.target.closest('button')) return;
                const mid = Number(card.dataset.motelId);
                focusMotelOnMap(mid);
            });
        });

        mfMotelList.querySelectorAll('[data-route-motel]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.stopPropagation();
                const mid = Number(btn.dataset.routeMotel);
                const target = allMotels.find(x => Number(x.motelID) === mid);
                if (target) drawRealRouteToMotel(target);
            });
        });
    }

    function renderMapMarkers(motels, shouldFitBounds = false) {
        if (!map || !motelMarkersLayer) return;
        motelMarkersLayer.clearLayers();
        markerByMotelId.clear();

        const boundsPts = [];
        if (activeOrigin) boundsPts.push([activeOrigin.lat, activeOrigin.lng]);

        motels.forEach(m => {
            if (!m._validCoords) return;
            const pinLabel = m._minPrice > 0 ? formatShortPrice(m._minPrice) : 'Trọ';
            const isSel = Number(selectedMotelID) === Number(m.motelID);

            const icon = L.divIcon({
                className: '',
                html: `<div class="mf-price-pin ${isSel ? 'is-active' : ''}"><i class="fa-solid fa-house"></i> ${escapeHtml(pinLabel)}</div>`,
                iconSize: [74, 28],
                iconAnchor: [37, 14]
            });

            const distLine =
                m._distKm !== null
                    ? `<div style="font-size:0.75rem;color:#0C5776;font-weight:700;margin-top:4px;"><i class="fa-solid fa-route"></i> Cách mốc ~${formatKm(m._distKm)}</div>`
                    : '';

            const popupHtml = `
                <div style="min-width:210px;font-family:Inter,sans-serif;">
                    <div style="font-weight:800;font-size:0.88rem;color:#001C44;margin-bottom:4px;">${escapeHtml(m.motelName)}</div>
                    <div style="font-size:0.75rem;color:#475569;line-height:1.35;">${escapeHtml(m.address)}</div>
                    ${distLine}
                    <div style="display:flex;gap:6px;margin-top:9px;">
                        <button type="button" class="mf-popup-route-btn" data-popup-route="${m.motelID}" style="flex:1;border:none;border-radius:7px;padding:6px 8px;background:#0C5776;color:#BCFEFE;font-size:0.74rem;font-weight:700;cursor:pointer;">
                            <i class="fa-solid fa-route"></i> Vẽ đường đi
                        </button>
                        <a href="motel-detail.html?motelID=${m.motelID}" style="border:1px solid #0C5776;border-radius:7px;padding:6px 8px;color:#0C5776;font-size:0.74rem;font-weight:700;text-decoration:none;">
                            Chi tiết
                        </a>
                    </div>
                </div>
            `;

            const marker = L.marker([m._lat, m._lng], { icon }).bindPopup(popupHtml);
            marker.on('popupopen', () => {
                const btn = document.querySelector(`[data-popup-route="${m.motelID}"]`);
                if (btn) {
                    btn.addEventListener('click', () => drawRealRouteToMotel(m));
                }
            });
            marker.on('click', () => {
                selectedMotelID = Number(m.motelID);
                highlightSelectedCard(selectedMotelID);
            });

            motelMarkersLayer.addLayer(marker);
            markerByMotelId.set(Number(m.motelID), marker);
            boundsPts.push([m._lat, m._lng]);
        });

        if (shouldFitBounds) {
            if (radiusCircle) {
                map.fitBounds(radiusCircle.getBounds(), { padding: [32, 32] });
            } else if (boundsPts.length === 1) {
                map.setView(boundsPts[0], 14);
            } else if (boundsPts.length > 1) {
                map.fitBounds(boundsPts, { padding: [45, 45], maxZoom: 15 });
            }
        }
    }

    function highlightSelectedCard(motelID) {
        if (!mfMotelList) return;
        mfMotelList.querySelectorAll('.mf-motel-card').forEach(el => {
            const match = Number(el.dataset.motelId) === Number(motelID);
            el.classList.toggle('is-selected', match);
            if (match) el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    }

    function focusMotelOnMap(motelID) {
        selectedMotelID = Number(motelID);
        highlightSelectedCard(selectedMotelID);
        const marker = markerByMotelId.get(selectedMotelID);
        if (marker && map) {
            map.setView(marker.getLatLng(), Math.max(map.getZoom(), 15), { animate: true });
            marker.openPopup();
        }
    }

    /* ==========================================================================
       6. VẼ TUYẾN ĐƯỜNG THỰC TẾ QUA OSRM ROUTING API + LINK GOOGLE MAPS
       ========================================================================== */
    async function drawRealRouteToMotel(motel) {
        const destLat = Number(motel.latitude);
        const destLng = Number(motel.longitude);
        if (!Number.isFinite(destLat) || !Number.isFinite(destLng) || (destLat === 0 && destLng === 0)) {
            showToast('Khu trọ này chưa có tọa độ GPS hợp lệ.');
            return;
        }

        if (!activeOrigin) {
            showToast('Hãy nhập tên trường ĐH / công ty, bấm Vị trí GPS hoặc Chấm trên bản đồ trước để vẽ đường đi!');
            if (mfPlaceInput) mfPlaceInput.focus();
            return;
        }

        selectedMotelID = Number(motel.motelID);
        highlightSelectedCard(selectedMotelID);
        clearRoute();

        const gmapsUrl = `https://www.google.com/maps/dir/?api=1&origin=${encodeURIComponent(`${activeOrigin.lat},${activeOrigin.lng}`)}&destination=${encodeURIComponent(`${destLat},${destLng}`)}&travelmode=driving`;

        if (mfRouteCard) mfRouteCard.hidden = false;
        if (mfRouteEndpoints) {
            mfRouteEndpoints.innerHTML = `<span>${escapeHtml(activeOrigin.label)}</span> <i class="fa-solid fa-arrow-right-long" style="color:#2D99AE;margin:0 4px;"></i> <span>${escapeHtml(motel.motelName)}</span>`;
        }
        if (mfRouteDistText) mfRouteDistText.textContent = 'Đang tính...';
        if (mfRouteBikeText) mfRouteBikeText.textContent = '...';
        if (mfRouteCarText) mfRouteCarText.textContent = '...';
        if (mfOpenGoogleMapsBtn) mfOpenGoogleMapsBtn.href = gmapsUrl;
        if (mfRouteDetailBtn) mfRouteDetailBtn.href = `motel-detail.html?motelID=${motel.motelID}`;

        try {
            const osrmUrl = `https://router.project-osrm.org/route/v1/driving/${activeOrigin.lng},${activeOrigin.lat};${destLng},${destLat}?overview=full&geometries=geojson`;
            const res = await fetch(osrmUrl);
            const data = await res.json();

            if (res.ok && data && data.code === 'Ok' && Array.isArray(data.routes) && data.routes.length > 0) {
                const route = data.routes[0];
                const distKm = Number(route.distance) / 1000;
                const carMins = Math.max(1, Number(route.duration) / 60);
                // Xe máy nội đô Việt Nam trung bình nhanh/linh hoạt hơn ô tô nhẹ (~28 km/h hoặc ~85% thời gian ô tô)
                const bikeMins = Math.max(1, Math.min(carMins * 0.9, (distKm / 28) * 60 + 1));

                const coords = route.geometry.coordinates.map(pt => [pt[1], pt[0]]);
                routeLayer = L.polyline(coords, {
                    color: '#0C5776',
                    weight: 6,
                    opacity: 0.9
                }).addTo(map);

                map.fitBounds(routeLayer.getBounds(), { padding: [55, 55] });

                if (mfRouteDistText) mfRouteDistText.textContent = formatKm(distKm);
                if (mfRouteBikeText) mfRouteBikeText.textContent = formatDurationMinutes(bikeMins);
                if (mfRouteCarText) mfRouteCarText.textContent = formatDurationMinutes(carMins);
                return;
            }
        } catch (e) {}

        // Fallback an toàn nếu máy chủ OSRM công cộng tạm nghẽn
        const straightKm = calcHaversineKm(activeOrigin.lat, activeOrigin.lng, destLat, destLng);
        const estRoadKm = straightKm * 1.25;
        routeLayer = L.polyline(
            [
                [activeOrigin.lat, activeOrigin.lng],
                [destLat, destLng]
            ],
            {
                color: '#2D99AE',
                weight: 4,
                dashArray: '8 8',
                opacity: 0.9
            }
        ).addTo(map);
        map.fitBounds(routeLayer.getBounds(), { padding: [55, 55] });

        if (mfRouteDistText) mfRouteDistText.textContent = `~${formatKm(estRoadKm)}`;
        if (mfRouteBikeText) mfRouteBikeText.textContent = formatDurationMinutes((estRoadKm / 28) * 60 + 1);
        if (mfRouteCarText) mfRouteCarText.textContent = formatDurationMinutes((estRoadKm / 24) * 60 + 2);
        showToast('Đang hiển thị khoảng cách ước tính — bạn có thể bấm "Mở Google Maps" để dẫn đường chi tiết.');
    }

    /* ==========================================================================
       7. GẮN SỰ KIỆN TÌM KIẾM, GPS, BÁN KÍNH
       ========================================================================== */
    let searchTimer = null;
    let searchSeq = 0;

    async function runAutocomplete(rawQuery) {
        if (!mfSuggestions) return;
        const q = String(rawQuery || '').trim();
        if (q.length < 2) {
            mfSuggestions.hidden = true;
            return;
        }
        const mySeq = ++searchSeq;
        mfSuggestions.hidden = false;
        mfSuggestions.innerHTML = `<div class="mf-sug-state"><i class="fa-solid fa-spinner fa-spin"></i> Đang tìm "${escapeHtml(q)}"...</div>`;

        const results = await searchPlacesVietnam(q);
        if (mySeq !== searchSeq) return;

        if (!results.length) {
            mfSuggestions.innerHTML = `<div class="mf-sug-state">Không tìm thấy địa điểm khớp. Hãy thử thêm tên quận/tỉnh hoặc bấm <strong>Chấm trên bản đồ</strong>!</div>`;
            return;
        }

        mfSuggestions.innerHTML = results
            .map(
                (item, idx) => `
                <button type="button" class="mf-suggestion-item" data-sug-idx="${idx}">
                    <i class="fa-solid fa-location-dot"></i>
                    <span>
                        <span class="mf-sug-title">${escapeHtml(item.title)}</span>
                        <span class="mf-sug-sub">${escapeHtml(item.subtitle)}</span>
                    </span>
                </button>
            `
            )
            .join('');

        mfSuggestions.querySelectorAll('.mf-suggestion-item').forEach(btn => {
            btn.addEventListener('click', async () => {
                const chosen = results[Number(btn.dataset.sugIdx)];
                if (!chosen) return;
                const iconEl = btn.querySelector('i');
                if (iconEl && (chosen.lat === null || chosen.lat === undefined)) {
                    iconEl.className = 'fa-solid fa-spinner fa-spin';
                }
                btn.disabled = true;
                const coords = await resolvePlaceCoords(chosen);
                btn.disabled = false;
                if (!coords) {
                    if (iconEl) iconEl.className = 'fa-solid fa-location-dot';
                    showToast('Không lấy được tọa độ địa điểm này. Bạn có thể chọn gợi ý khác hoặc chấm trực tiếp trên bản đồ!');
                    return;
                }
                mfSuggestions.hidden = true;
                setOrigin({ label: chosen.title, lat: coords.lat, lng: coords.lng }, true);
            });
        });
    }

    if (mfPlaceInput) {
        mfPlaceInput.addEventListener('input', () => {
            const val = mfPlaceInput.value.trim();
            if (mfClearOriginBtn) mfClearOriginBtn.hidden = val === '' && !activeOrigin;
            clearTimeout(searchTimer);
            if (val.length < 2) {
                if (mfSuggestions) mfSuggestions.hidden = true;
                return;
            }
            searchTimer = setTimeout(() => runAutocomplete(val), 420);
        });

        mfPlaceInput.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(searchTimer);
                runAutocomplete(mfPlaceInput.value);
            } else if (e.key === 'Escape' && mfSuggestions) {
                mfSuggestions.hidden = true;
            }
        });

        document.addEventListener('click', e => {
            const box = document.getElementById('mfSearchBox');
            if (box && mfSuggestions && !box.contains(e.target)) {
                mfSuggestions.hidden = true;
            }
        });
    }

    if (mfSearchGoBtn) {
        mfSearchGoBtn.addEventListener('click', () => {
            if (mfPlaceInput) runAutocomplete(mfPlaceInput.value);
        });
    }

    if (mfClearOriginBtn) {
        mfClearOriginBtn.addEventListener('click', () => setOrigin(null, false));
    }

    if (mfGpsBtn) {
        mfGpsBtn.addEventListener('click', () => {
            if (!navigator.geolocation) {
                showToast('Trình duyệt của bạn không hỗ trợ định vị GPS.');
                return;
            }
            showToast('Đang xác định vị trí GPS hiện tại...');
            navigator.geolocation.getCurrentPosition(
                pos => {
                    setOrigin(
                        {
                            label: 'Vị trí GPS của bạn',
                            lat: pos.coords.latitude,
                            lng: pos.coords.longitude
                        },
                        true
                    );
                },
                () => {
                    showToast('Không thể lấy GPS. Bạn hãy nhập địa chỉ hoặc bấm "Chấm trên bản đồ" nhé!');
                },
                { enableHighAccuracy: true, timeout: 8000 }
            );
        });
    }

    if (mfPinDropBtn) {
        mfPinDropBtn.addEventListener('click', () => {
            setPinDropMode(!isPinDropMode);
        });
    }

    if (mfCancelPinDropBtn) {
        mfCancelPinDropBtn.addEventListener('click', () => setPinDropMode(false));
    }

    if (mfResetBtn) {
        mfResetBtn.addEventListener('click', () => {
            setPinDropMode(false);
            clearRoute();
            selectedMotelID = null;
            if (mfOnlyAvailableCheck) mfOnlyAvailableCheck.checked = false;
            setOrigin(null, false);
            showToast('Đã đặt lại bản đồ tìm trọ.');
        });
    }

    if (mfRadiusSlider) {
        mfRadiusSlider.addEventListener('input', () => {
            updateRadiusVisuals();
            renderAll(false);
        });
        mfRadiusSlider.addEventListener('change', () => {
            if (radiusCircle && map) {
                map.fitBounds(radiusCircle.getBounds(), { padding: [32, 32] });
            }
        });
    }

    if (mfOnlyAvailableCheck) {
        mfOnlyAvailableCheck.addEventListener('change', () => renderAll(false));
    }

    if (mfCloseRouteBtn) {
        mfCloseRouteBtn.addEventListener('click', clearRoute);
    }

    // Khởi chạy
    initMap();
    loadMotelsAndRooms();
});
