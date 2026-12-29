/**
 * SecondHome - Landlord Post & Manage Motel Logic (FE)
 * File: Src/Frontend/assets/js/post-motel.js
 * Bám sát CSDL `Data/secondhomenew.sql` (bảng `motel` và `media`) & Báo cáo Mục 2.1:
 * - Bản đồ tương tác nâng cao:
 *     + Chuyển đổi lớp Bản đồ phố / Vệ tinh thực tế
 *     + Tìm kiếm nhanh địa điểm trên bản đồ (Forward Geocoding)
 *     + Tự động dịch tọa độ điểm ghim ra Địa chỉ thực tế (Reverse Geocoding - Nominatim OSM)
 *     + Nút "Lấy vị trí này" tự động điền cả Kinh độ, Vĩ độ và Địa chỉ khu trọ vào form
 * - Tải lên nhiều hình ảnh minh họa (`media.fileUrl`, `media.isThumbnail`)
 * - Gửi khu trọ chờ Admin phê duyệt (`approvalStatus = 'pending'`) & Chỉnh sửa khu trọ
 */

document.addEventListener('DOMContentLoaded', () => {
    const landlordNameDisplay = document.getElementById('landlordNameDisplay');
    const motelPostForm = document.getElementById('motelPostForm');
    const editingMotelIdInput = document.getElementById('editingMotelId');
    const formHeading = document.getElementById('formHeading');
    const submitBtnText = document.getElementById('submitBtnText');
    const cancelEditBtn = document.getElementById('cancelEditBtn');

    const motelNameInput = document.getElementById('motelNameInput');
    const motelPriceRangeInput = document.getElementById('motelPriceRangeInput');
    const motelAddressInput = document.getElementById('motelAddressInput');
    const latitudeInput = document.getElementById('latitudeInput');
    const longitudeInput = document.getElementById('longitudeInput');
    const motelDescInput = document.getElementById('motelDescInput');

    // Các nút điều khiển Bản đồ nâng cao
    const streetLayerBtn = document.getElementById('streetLayerBtn');
    const satelliteLayerBtn = document.getElementById('satelliteLayerBtn');
    const locateMeBtn = document.getElementById('locateMeBtn');
    const mapSearchInput = document.getElementById('mapSearchInput');
    const mapSearchBtn = document.getElementById('mapSearchBtn');
    const pickedAddressPreview = document.getElementById('pickedAddressPreview');
    const applyPickedLocationBtn = document.getElementById('applyPickedLocationBtn');

    const motelImagesInput = document.getElementById('motelImagesInput');
    const imagePreviewsGrid = document.getElementById('imagePreviewsGrid');
    const myMotelsList = document.getElementById('myMotelsList');
    const myMotelCount = document.getElementById('myMotelCount');
    const toastBox = document.getElementById('toastBox');

    let selectedMediaList = [];
    let myMotelsCache = [];
    let lastMyMotelsSignature = '';
    let currentPickedAddress = 'Phường An Phú Đông, Quận 12, Thành phố Hồ Chí Minh';

    // Xóa bỏ toàn bộ dữ liệu thử nghiệm FE cũ trong localStorage (như khu trọ "kk")
    localStorage.removeItem('secondhome_motels');

    const MOTELS_API_URL = '../../../Backend/api/motels.php';

    function resolveMediaUrl(url) {
        if (!url) return '../../../../img/logo.jpg';
        if (url.startsWith('blob:') || url.startsWith('data:') || url.startsWith('http://') || url.startsWith('https://')) {
            return url;
        }
        return '../../../../' + url.replace(/^\/+/, '');
    }

    /* ==========================================================================
       1. KIỂM TRA THÔNG TIN CHỦ TRỌ ĐANG ĐĂNG NHẬP
       ========================================================================== */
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
        landlordNameDisplay.textContent = currentUser.name || currentUser.fullName || 'Nguyễn Trung Hải';
    }

    /* ==========================================================================
       2. BẢN ĐỒ TƯƠNG TÁC NÂNG CAO + REVERSE GEOCODING TỰ ĐIỀN ĐỊA CHỈ
       ========================================================================== */
    let defaultLat = 10.86512;
    let defaultLng = 106.60085;
    let map = null;
    let marker = null;
    let streetLayer = null;
    let satelliteLayer = null;

    function updateCoordinateInputs(lat, lng) {
        latitudeInput.value = Number(lat).toFixed(8);
        longitudeInput.value = Number(lng).toFixed(8);
    }

    // Hàm gọi Backend geocode.php (Goong Reverse Geocode + OpenStreetMap fallback) để lấy địa chỉ tiếng Việt chuẩn từ tọa độ
    async function reverseGeocode(lat, lng, autoFillToAddressInput = false) {
        if (pickedAddressPreview) {
            pickedAddressPreview.textContent = 'Đang dò địa chỉ thực tế từ tọa độ điểm ghim...';
        }
        try {
            const url = `../../../Backend/api/geocode.php?action=reverse&lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}`;
            const res = await fetch(url, { credentials: 'same-origin' });
            const data = await res.json();

            if (res.ok && data && data.success && data.label) {
                currentPickedAddress = String(data.label).trim();
            } else {
                currentPickedAddress = `Tọa độ (${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)})`;
            }
        } catch (err) {
            currentPickedAddress = `Khu vực tọa độ (${Number(lat).toFixed(5)}, ${Number(lng).toFixed(5)})`;
        }

        if (pickedAddressPreview) {
            pickedAddressPreview.textContent = currentPickedAddress;
        }

        if (autoFillToAddressInput && motelAddressInput) {
            motelAddressInput.value = currentPickedAddress;
            highlightAddressInput();
        }

        if (marker) {
            marker.bindPopup(`<b>Vị trí Khu trọ đã ghim</b><br>${currentPickedAddress}`).openPopup();
        }
    }

    function highlightAddressInput() {
        if (!motelAddressInput) return;
        const wrap = motelAddressInput.closest('.input-wrap');
        if (wrap) {
            wrap.style.borderColor = '#10b981';
            wrap.style.boxShadow = '0 0 0 4px rgba(16, 185, 129, 0.2)';
            setTimeout(() => {
                wrap.style.borderColor = '';
                wrap.style.boxShadow = '';
            }, 1400);
        }
    }

    if (typeof L !== 'undefined' && document.getElementById('interactiveMap')) {
        // Lớp bản đồ Đường phố chi tiết
        streetLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '© OpenStreetMap'
        });

        // Lớp bản đồ Vệ tinh thực tế (Esri World Imagery)
        satelliteLayer = L.tileLayer(
            'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            {
                maxZoom: 19,
                attribution: '© Esri Satellite'
            }
        );

        map = L.map('interactiveMap', {
            center: [defaultLat, defaultLng],
            zoom: 15,
            layers: [streetLayer]
        });

        // Custom Marker hình ngôi nhà SecondHome nổi bật
        const housePinIcon = L.divIcon({
            className: 'sh-custom-marker',
            html: `
                <div class="sh-pin-bubble">
                    <i class="fa-solid fa-house-chimney"></i>
                </div>
                <div class="sh-pin-pulse"></div>
            `,
            iconSize: [42, 48],
            iconAnchor: [21, 44],
            popupAnchor: [0, -40]
        });

        marker = L.marker([defaultLat, defaultLng], {
            draggable: true,
            icon: housePinIcon
        }).addTo(map);

        // Lần đầu tải trang: lấy địa chỉ mặc định tại điểm ghim
        reverseGeocode(defaultLat, defaultLng, false);

        // Khi kéo thả ghim trên bản đồ
        marker.on('dragend', () => {
            const pos = marker.getLatLng();
            updateCoordinateInputs(pos.lat, pos.lng);
            reverseGeocode(pos.lat, pos.lng, false);
        });

        // Khi nhấp chuột trực tiếp vào bản đồ
        map.on('click', e => {
            const { lat, lng } = e.latlng;
            marker.setLatLng([lat, lng]);
            updateCoordinateInputs(lat, lng);
            reverseGeocode(lat, lng, false);
        });
    }

    // Chuyển đổi Bản đồ phố <-> Vệ tinh
    if (streetLayerBtn && satelliteLayerBtn) {
        streetLayerBtn.addEventListener('click', () => {
            if (!map) return;
            streetLayerBtn.classList.add('active');
            satelliteLayerBtn.classList.remove('active');
            if (map.hasLayer(satelliteLayer)) map.removeLayer(satelliteLayer);
            map.addLayer(streetLayer);
        });

        satelliteLayerBtn.addEventListener('click', () => {
            if (!map) return;
            satelliteLayerBtn.classList.add('active');
            streetLayerBtn.classList.remove('active');
            if (map.hasLayer(streetLayer)) map.removeLayer(streetLayer);
            map.addLayer(satelliteLayer);
        });
    }

    // Nút "Lấy vị trí này": Cập nhật cả Kinh độ, Vĩ độ VÀ tự điền luôn vào ô Địa chỉ khu trọ!
    if (applyPickedLocationBtn) {
        applyPickedLocationBtn.addEventListener('click', async () => {
            if (!marker) return;
            const pos = marker.getLatLng();
            updateCoordinateInputs(pos.lat, pos.lng);

            applyPickedLocationBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Đang lấy địa chỉ...';
            await reverseGeocode(pos.lat, pos.lng, true);
            applyPickedLocationBtn.innerHTML = '<i class="fa-solid fa-check-double"></i> Lấy vị trí này';

            showToast(`Đã tự động điền địa chỉ "${currentPickedAddress}" và tọa độ vào biểu mẫu!`);
        });
    }

    // Tìm nhanh địa điểm trên bản đồ qua Backend geocode.php (Goong Maps + Fuzzy sửa lỗi chính tả + Autocomplete)
    const mapSearchSuggestions = document.getElementById('mapSearchSuggestions');
    const mapSearchBarWrap = document.getElementById('mapSearchBarWrap');
    let pmSearchTimer = null;
    let pmSearchAbort = null;
    let pmSearchSeq = 0;

    function escapeSugHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    async function fetchPostMotelPlaces(rawQuery) {
        const cleanQ = String(rawQuery || '').trim();
        if (cleanQ.length < 2) return [];

        const coordMatch = cleanQ.match(/^(\d{1,2}\.\d+)\s*,\s*(\d{2,3}\.\d+)$/);
        if (coordMatch) {
            const cLat = Number(coordMatch[1]);
            const cLng = Number(coordMatch[2]);
            return [
                {
                    title: `Tọa độ (${cLat.toFixed(5)}, ${cLng.toFixed(5)})`,
                    subtitle: 'Tọa độ GPS dán trực tiếp',
                    lat: cLat,
                    lng: cLng
                }
            ];
        }

        if (pmSearchAbort) pmSearchAbort.abort();
        pmSearchAbort = new AbortController();

        try {
            const res = await fetch(`../../../Backend/api/geocode.php?q=${encodeURIComponent(cleanQ)}`, {
                credentials: 'same-origin',
                signal: pmSearchAbort.signal
            });
            if (!res.ok) return [];
            const data = await res.json();
            return data && data.success && Array.isArray(data.results) ? data.results : [];
        } catch (err) {
            return [];
        }
    }

    async function resolvePostMotelPlaceCoords(place) {
        if (!place) return null;
        if (place.lat !== null && place.lat !== undefined && place.lng !== null && place.lng !== undefined) {
            const nLat = Number(place.lat);
            const nLng = Number(place.lng);
            if (Number.isFinite(nLat) && Number.isFinite(nLng) && (nLat !== 0 || nLng !== 0)) {
                return { lat: nLat, lng: nLng };
            }
        }
        if (!place.placeId) return null;
        try {
            const res = await fetch(
                `../../../Backend/api/geocode.php?action=place_detail&place_id=${encodeURIComponent(place.placeId)}`,
                { credentials: 'same-origin' }
            );
            if (!res.ok) return null;
            const data = await res.json();
            if (data && data.success && Number.isFinite(Number(data.lat)) && Number.isFinite(Number(data.lng))) {
                place.lat = Number(data.lat);
                place.lng = Number(data.lng);
                return { lat: place.lat, lng: place.lng };
            }
        } catch (err) {}
        return null;
    }

    async function applyChosenMapPlace(place) {
        if (!place) return;
        const coords = await resolvePostMotelPlaceCoords(place);
        if (!coords) {
            showToast('Không lấy được tọa độ địa điểm này. Bạn có thể kéo thả ghim trực tiếp trên bản đồ nhé!');
            return;
        }
        const lat = coords.lat;
        const lng = coords.lng;

        if (mapSearchSuggestions) mapSearchSuggestions.hidden = true;
        if (mapSearchInput) mapSearchInput.value = place.title || '';

        const fullAddr = place.subtitle
            ? place.subtitle.toLowerCase().includes((place.title || '').toLowerCase())
                ? place.subtitle
                : `${place.title}, ${place.subtitle}`
            : place.title || '';

        if (map && marker) {
            map.flyTo([lat, lng], 16, { duration: 1.0 });
            marker.setLatLng([lat, lng]);
        }
        updateCoordinateInputs(lat, lng);

        if (fullAddr && !fullAddr.startsWith('Tọa độ (')) {
            currentPickedAddress = fullAddr;
            if (pickedAddressPreview) pickedAddressPreview.textContent = currentPickedAddress;
            if (motelAddressInput) {
                motelAddressInput.value = currentPickedAddress;
                highlightAddressInput();
            }
            if (marker) {
                marker.bindPopup(`<b>Vị trí Khu trọ đã ghim</b><br>${currentPickedAddress}`).openPopup();
            }
            showToast(`Đã di chuyển ghim tới "${currentPickedAddress}" và cập nhật địa chỉ!`);
        } else {
            reverseGeocode(lat, lng, true).then(() => {
                showToast(`Đã di chuyển ghim tới "${currentPickedAddress}" và cập nhật địa chỉ!`);
            });
        }
    }

    async function runMapSearchAutocomplete(rawQuery) {
        if (!mapSearchSuggestions) return;
        const q = String(rawQuery || '').trim();
        if (q.length < 2) {
            mapSearchSuggestions.hidden = true;
            return;
        }
        const mySeq = ++pmSearchSeq;
        mapSearchSuggestions.hidden = false;
        mapSearchSuggestions.innerHTML = `<div class="pm-sug-state"><i class="fa-solid fa-spinner fa-spin"></i> Đang tìm "${escapeSugHtml(q)}"...</div>`;

        const results = await fetchPostMotelPlaces(q);
        if (mySeq !== pmSearchSeq) return;

        if (!results.length) {
            mapSearchSuggestions.innerHTML = `<div class="pm-sug-state">Không tìm thấy địa điểm khớp. Bạn có thể thêm tên phường/quận hoặc kéo thả ghim trực tiếp trên bản đồ!</div>`;
            return;
        }

        mapSearchSuggestions.innerHTML = results
            .map(
                (item, idx) => `
                <button type="button" class="pm-sug-item" data-pm-sug-idx="${idx}">
                    <i class="fa-solid fa-location-dot"></i>
                    <span>
                        <span class="pm-sug-title">${escapeSugHtml(item.title)}</span>
                        <span class="pm-sug-sub">${escapeSugHtml(item.subtitle)}</span>
                    </span>
                </button>
            `
            )
            .join('');

        mapSearchSuggestions.querySelectorAll('.pm-sug-item').forEach(btn => {
            btn.addEventListener('click', async () => {
                const chosen = results[Number(btn.dataset.pmSugIdx)];
                if (!chosen) return;
                const iconEl = btn.querySelector('i');
                if (iconEl && (chosen.lat === null || chosen.lat === undefined)) {
                    iconEl.className = 'fa-solid fa-spinner fa-spin';
                }
                btn.disabled = true;
                await applyChosenMapPlace(chosen);
                btn.disabled = false;
                if (iconEl) iconEl.className = 'fa-solid fa-location-dot';
            });
        });
    }

    async function searchPlaceOnMap() {
        const query = mapSearchInput ? mapSearchInput.value.trim() : '';
        if (!query) {
            showToast('Hãy nhập số nhà, tên đường, phường hoặc địa điểm để tìm trên bản đồ.');
            return;
        }

        mapSearchBtn.textContent = 'Đang tìm...';
        try {
            const results = await fetchPostMotelPlaces(query);
            if (results && results.length > 0) {
                await applyChosenMapPlace(results[0]);
            } else {
                showToast('Không tìm thấy địa điểm này. Bạn có thể kéo thả ghim trực tiếp trên bản đồ nhé!');
            }
        } catch (err) {
            showToast('Không thể kết nối tìm kiếm bản đồ lúc này.');
        } finally {
            mapSearchBtn.textContent = 'Tìm trên bản đồ';
        }
    }

    if (mapSearchBtn) {
        mapSearchBtn.addEventListener('click', searchPlaceOnMap);
    }

    if (mapSearchInput) {
        mapSearchInput.addEventListener('input', () => {
            clearTimeout(pmSearchTimer);
            const val = mapSearchInput.value.trim();
            if (val.length < 2) {
                if (mapSearchSuggestions) mapSearchSuggestions.hidden = true;
                return;
            }
            pmSearchTimer = setTimeout(() => runMapSearchAutocomplete(val), 420);
        });

        mapSearchInput.addEventListener('keydown', e => {
            if (e.key === 'Enter') {
                e.preventDefault();
                clearTimeout(pmSearchTimer);
                searchPlaceOnMap();
            } else if (e.key === 'Escape' && mapSearchSuggestions) {
                mapSearchSuggestions.hidden = true;
            }
        });

        document.addEventListener('click', e => {
            if (mapSearchBarWrap && mapSearchSuggestions && !mapSearchBarWrap.contains(e.target)) {
                mapSearchSuggestions.hidden = true;
            }
        });
    }

    // Nút lấy vị trí GPS hiện tại của Chủ trọ
    if (locateMeBtn) {
        locateMeBtn.addEventListener('click', () => {
            if (!navigator.geolocation) {
                showToast('Trình duyệt không hỗ trợ định vị GPS.');
                return;
            }
            locateMeBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Đang định vị...';
            navigator.geolocation.getCurrentPosition(
                async pos => {
                    const { latitude, longitude } = pos.coords;
                    if (map && marker) {
                        map.flyTo([latitude, longitude], 16, { duration: 1 });
                        marker.setLatLng([latitude, longitude]);
                    }
                    updateCoordinateInputs(latitude, longitude);
                    await reverseGeocode(latitude, longitude, true);
                    locateMeBtn.innerHTML = '<i class="fa-solid fa-location-crosshairs"></i> Vị trí hiện tại';
                    showToast('Đã lấy vị trí GPS hiện tại và tự động cập nhật vào ô Địa chỉ khu trọ!');
                },
                () => {
                    locateMeBtn.innerHTML = '<i class="fa-solid fa-location-crosshairs"></i> Vị trí hiện tại';
                    showToast('Không thể lấy GPS tự động. Hãy nhấp lên bản đồ rồi ấn "Lấy vị trí này" nhé!');
                }
            );
        });
    }

    /* ==========================================================================
       3. XỬ LÝ TẢI LÊN NHIỀU HÌNH ẢNH & VIDEO MINH HỌA (BẢNG `media`)
       ========================================================================== */
    function renderImagePreviews() {
        if (!imagePreviewsGrid) return;

        if (selectedMediaList.length === 0) {
            imagePreviewsGrid.innerHTML = '';
            return;
        }

        // Đảm bảo có 1 ảnh làm Ảnh đại diện (isThumbnail = 1) nếu có ít nhất 1 file ảnh
        const hasThumbnail = selectedMediaList.some(item => item.isThumbnail === 1);
        if (!hasThumbnail) {
            const firstImage = selectedMediaList.find(item => item.fileType === 'image');
            if (firstImage) {
                firstImage.isThumbnail = 1;
            } else {
                selectedMediaList[0].isThumbnail = 1;
            }
        }

        imagePreviewsGrid.innerHTML = selectedMediaList
            .map((item, index) => {
                const isVideo = item.fileType === 'video';
                const mediaElement = isVideo
                    ? `<video src="${item.fileUrl}" muted playsinline preload="metadata" onmouseover="this.play()" onmouseout="this.pause()"></video>`
                    : `<img src="${item.fileUrl}" alt="Media khu trọ ${index + 1}">`;

                let badgeHtml = '';
                if (item.isThumbnail === 1) {
                    badgeHtml = `<span class="thumb-badge">★ Ảnh đại diện</span>`;
                } else if (isVideo) {
                    badgeHtml = `<span class="thumb-badge video-badge"><i class="fa-solid fa-video"></i> Video (Rê chuột xem)</span>`;
                } else {
                    badgeHtml = `<span class="thumb-badge">Đặt làm đại diện</span>`;
                }

                return `
                <div class="preview-item ${item.isThumbnail === 1 ? 'is-thumbnail' : ''}" data-idx="${index}" title="${
                    isVideo ? 'Video minh họa khu trọ' : 'Nhấp để chọn làm Ảnh đại diện'
                }">
                    ${mediaElement}
                    ${badgeHtml}
                    <button type="button" class="btn-remove-img" data-remove-idx="${index}" title="Xóa tệp này">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            `;
            })
            .join('');

        // Nhấp vào thẻ để đặt làm đại diện
        imagePreviewsGrid.querySelectorAll('.preview-item').forEach(card => {
            card.addEventListener('click', e => {
                if (e.target.closest('[data-remove-idx]')) return;
                const idx = Number(card.dataset.idx);
                selectedMediaList.forEach((m, i) => {
                    m.isThumbnail = i === idx ? 1 : 0;
                });
                renderImagePreviews();
            });
        });

        // Xóa tệp khỏi danh sách
        imagePreviewsGrid.querySelectorAll('[data-remove-idx]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.stopPropagation();
                const idx = Number(btn.dataset.removeIdx);
                selectedMediaList.splice(idx, 1);
                renderImagePreviews();
            });
        });
    }

    if (motelImagesInput) {
        motelImagesInput.addEventListener('change', () => {
            const files = Array.from(motelImagesInput.files || []);
            if (files.length === 0) return;

            files.forEach(file => {
                const isVideo = file.type.startsWith('video/') || /\.(mp4|webm|mov)$/i.test(file.name);
                const previewUrl = URL.createObjectURL(file);

                selectedMediaList.push({
                    mediaID: null,
                    fileObj: file,
                    fileType: isVideo ? 'video' : 'image',
                    fileUrl: previewUrl,
                    fileName: file.name,
                    isThumbnail: !isVideo && !selectedMediaList.some(m => m.isThumbnail === 1) ? 1 : 0
                });
            });

            renderImagePreviews();
            motelImagesInput.value = '';
        });
    }

    /* ==========================================================================
       4. TẢI, LƯU & HIỂN THỊ DANH SÁCH KHU TRỌ CỦA CHỦ TRỌ TỪ CSDL MYSQL
       ========================================================================== */
    async function loadMyMotelsFromDatabase(isBackgroundPoll = false) {
        const user = getLoggedUser();
        const uid = user && user.userID ? user.userID : 0;

        try {
            const res = await fetch(`${MOTELS_API_URL}?action=my_motels&landlordID=${uid}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            const newMotels = res.ok && data.success && Array.isArray(data.motels) ? data.motels : [];
            const newSignature = JSON.stringify(newMotels);

            if (isBackgroundPoll && newSignature === lastMyMotelsSignature) {
                return;
            }

            if (isBackgroundPoll && lastMyMotelsSignature !== '') {
                const prevMap = new Map(myMotelsCache.map(m => [m.motelID, m]));
                let toastMessage = '';
                for (const m of newMotels) {
                    const old = prevMap.get(m.motelID);
                    if (old && old.approvalStatus !== m.approvalStatus) {
                        if (m.approvalStatus === 'approved') {
                            toastMessage = `Khu trọ "${m.motelName}" vừa được Admin phê duyệt hiển thị công khai!`;
                            break;
                        } else if (m.approvalStatus === 'rejected') {
                            toastMessage = `Khu trọ "${m.motelName}" vừa bị Admin từ chối. Xem lý do ở cột bên phải!`;
                            break;
                        }
                    }
                }
                if (toastMessage) {
                    showToast(toastMessage);
                }
            }

            myMotelsCache = newMotels;
            lastMyMotelsSignature = newSignature;
        } catch (err) {
            if (isBackgroundPoll) return;
            myMotelsCache = [];
        }
        renderMyMotels();
    }

    function renderMyMotels() {
        const motels = myMotelsCache;
        if (myMotelCount) myMotelCount.textContent = `(${motels.length})`;

        if (motels.length === 0) {
            myMotelsList.innerHTML = `
                <div class="empty-motel-box">
                    <i class="fa-solid fa-building-circle-exclamation"></i>
                    <h4>Bạn chưa đăng khu trọ nào</h4>
                    <p>Hãy điền biểu mẫu bên trái, chọn vị trí trên bản đồ rồi bấm "Lấy vị trí này" để gửi khu trọ đầu tiên chờ Quản trị viên phê duyệt.</p>
                </div>
            `;
            return;
        }

        myMotelsList.innerHTML = motels
            .map(motel => {
                const mediaArr = motel.media || [];
                const imgCount = mediaArr.filter(m => m.fileType !== 'video').length;
                const vidCount = mediaArr.filter(m => m.fileType === 'video').length;

                const thumbMedia =
                    mediaArr.find(m => m.isThumbnail === 1 && m.fileType !== 'video') ||
                    mediaArr.find(m => m.fileType !== 'video') ||
                    { fileUrl: '../../../../img/logo.jpg', fileType: 'image' };

                let statusBadgeHtml = '';
                if (motel.approvalStatus === 'approved') {
                    statusBadgeHtml = '<span class="approval-badge approved"><i class="fa-solid fa-circle-check"></i> Đã phê duyệt</span>';
                } else if (motel.approvalStatus === 'rejected') {
                    statusBadgeHtml = '<span class="approval-badge rejected"><i class="fa-solid fa-circle-xmark"></i> Bị từ chối</span>';
                } else {
                    statusBadgeHtml = '<span class="approval-badge pending"><i class="fa-solid fa-clock"></i> Chờ Admin phê duyệt</span>';
                }

                return `
                <article class="motel-item-card">
                    <div class="motel-card-top">
                        <img src="${resolveMediaUrl(thumbMedia.fileUrl)}" alt="${motel.motelName}" class="motel-card-thumb">
                        <div class="motel-card-info">
                            ${statusBadgeHtml}
                            <h3>${motel.motelName}</h3>
                            <p class="motel-card-address"><i class="fa-solid fa-location-dot"></i> ${motel.address}</p>
                            <p class="motel-card-coords">
                                <i class="fa-solid fa-map-pin"></i> Tọa độ: ${motel.latitude}, ${motel.longitude}
                            </p>
                        </div>
                    </div>

                    <div class="motel-card-desc">
                        <strong>Giá tham khảo:</strong> ${motel.priceRange || 'Thỏa thuận'}<br>
                        <span>${motel.description}</span>
                        ${
                            motel.approvalStatus === 'rejected' && motel.rejectReason
                                ? `<div style="margin-top:8px; padding:8px 10px; background:#fef2f2; border:1px solid #fecaca; border-radius:8px; color:#0C5776; font-size:0.8rem;">
                                        <strong><i class="fa-solid fa-triangle-exclamation"></i> Lý do Admin từ chối:</strong> ${motel.rejectReason}
                                   </div>`
                                : ''
                        }
                    </div>

                    <div class="motel-card-actions">
                        <span class="media-count-tag">
                            <i class="fa-regular fa-images"></i> ${imgCount} ảnh &nbsp;·&nbsp; <i class="fa-solid fa-video"></i> ${vidCount} video
                        </span>
                        <div class="motel-card-btn-group">
                            ${
                                motel.approvalStatus === 'approved'
                                    ? `<a href="manage-motel.html?motelID=${motel.motelID}" class="btn-manage-motel">
                                            <i class="fa-solid fa-door-open"></i> Quản lý trọ
                                       </a>`
                                    : ''
                            }
                            <button type="button" class="btn-edit-motel" data-edit-id="${motel.motelID}">
                                <i class="fa-solid fa-pen-to-square"></i> Chỉnh sửa
                            </button>
                        </div>
                    </div>
                </article>
            `;
            })
            .join('');

        myMotelsList.querySelectorAll('[data-edit-id]').forEach(btn => {
            btn.addEventListener('click', () => {
                const targetId = Number(btn.dataset.editId);
                startEditMotel(targetId);
            });
        });
    }

    function startEditMotel(motelID) {
        const found = myMotelsCache.find(m => m.motelID === motelID);
        if (!found) return;

        editingMotelIdInput.value = String(found.motelID);
        motelNameInput.value = found.motelName;
        motelPriceRangeInput.value = found.priceRange || '';
        motelAddressInput.value = found.address;
        latitudeInput.value = found.latitude;
        longitudeInput.value = found.longitude;
        motelDescInput.value = found.description || '';

        if (map && marker) {
            const lat = parseFloat(found.latitude) || defaultLat;
            const lng = parseFloat(found.longitude) || defaultLng;
            map.flyTo([lat, lng], 16, { duration: 0.8 });
            marker.setLatLng([lat, lng]);
            reverseGeocode(lat, lng, false);
        }

        selectedMediaList = Array.isArray(found.media)
            ? found.media.map(m => ({
                  mediaID: m.mediaID,
                  fileObj: null,
                  fileType: m.fileType,
                  fileUrl: resolveMediaUrl(m.fileUrl),
                  isThumbnail: Number(m.isThumbnail) === 1 ? 1 : 0
              }))
            : [];
        renderImagePreviews();

        formHeading.textContent = `Chỉnh Sửa: ${found.motelName}`;
        submitBtnText.textContent = 'Cập Nhật & Gửi Duyệt Lại';
        cancelEditBtn.hidden = false;

        window.scrollTo({ top: 0, behavior: 'smooth' });
        showToast(`Đang chỉnh sửa thông tin khu trọ "${found.motelName}"`);
    }

    function resetMotelForm() {
        editingMotelIdInput.value = '';
        motelPostForm.reset();
        updateCoordinateInputs(defaultLat, defaultLng);
        if (map && marker) {
            map.setView([defaultLat, defaultLng], 15);
            marker.setLatLng([defaultLat, defaultLng]);
        }
        selectedMediaList = [];
        renderImagePreviews();
        formHeading.textContent = 'Đăng Khu Trọ Mới';
        submitBtnText.textContent = 'Gửi Khu Trọ Chờ Admin Phê Duyệt';
        cancelEditBtn.hidden = true;
    }

    if (cancelEditBtn) {
        cancelEditBtn.addEventListener('click', () => {
            resetMotelForm();
            showToast('Đã hủy chế độ chỉnh sửa.');
        });
    }

    if (motelPostForm) {
        motelPostForm.addEventListener('submit', async e => {
            e.preventDefault();

            const motelName = motelNameInput.value.trim();
            const priceRange = motelPriceRangeInput.value.trim();
            const address = motelAddressInput.value.trim() || currentPickedAddress;
            const latitude = latitudeInput.value.trim();
            const longitude = longitudeInput.value.trim();
            const description = motelDescInput.value.trim();

            if (!motelName || !address || !description) {
                showToast('Vui lòng nhập Tên khu trọ, Địa chỉ (hoặc bấm "Lấy vị trí này") và Mô tả khu trọ!');
                return;
            }

            const submitBtn = document.getElementById('submitMotelBtn');
            if (submitBtn) submitBtn.disabled = true;

            try {
                const formData = new FormData();
                const user = getLoggedUser();
                const editingId = editingMotelIdInput.value ? Number(editingMotelIdInput.value) : 0;

                if (editingId > 0) formData.append('motelID', String(editingId));
                if (user && user.userID) formData.append('landlordID', String(user.userID));
                formData.append('motelName', motelName);
                formData.append('priceRange', priceRange);
                formData.append('address', address);
                formData.append('latitude', latitude);
                formData.append('longitude', longitude);
                formData.append('description', description);

                const keepMediaIds = selectedMediaList
                    .filter(item => item.mediaID)
                    .map(item => item.mediaID);
                formData.append('keepMediaIds', JSON.stringify(keepMediaIds));

                const thumbIdx = Math.max(0, selectedMediaList.findIndex(item => item.isThumbnail === 1));
                formData.append('thumbnailIndex', String(thumbIdx));

                selectedMediaList.forEach(item => {
                    if (item.fileObj) {
                        formData.append('mediaFiles[]', item.fileObj);
                    }
                });

                const res = await fetch(`${MOTELS_API_URL}?action=create_or_update`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Không thể lưu khu trọ vào CSDL.');
                    return;
                }

                resetMotelForm();
                await loadMyMotelsFromDatabase();
                showToast(data.message);
            } catch (err) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi gửi khu trọ.');
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }

    loadMyMotelsFromDatabase(false);

    // Tự động đồng bộ trạng thái duyệt khu trọ mỗi 4 giây (không cần F5, không ảnh hưởng form đang nhập)
    setInterval(() => {
        if (document.hidden) return;
        loadMyMotelsFromDatabase(true);
    }, 4000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) loadMyMotelsFromDatabase(true);
    });

    window.addEventListener('focus', () => {
        loadMyMotelsFromDatabase(true);
    });

    /* ==========================================================================
       5. TOAST THÔNG BÁO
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
});
