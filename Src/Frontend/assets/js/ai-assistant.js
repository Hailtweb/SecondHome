/**
 * SecondHome - Floating AI Assistant Widget (Mini-RAG)
 * File: Src/Frontend/assets/js/ai-assistant.js
 * - Tự gắn nút "Hỏi AI" và cửa sổ chat trượt lên trên toàn bộ các trang người dùng
 * - Kết nối trực tiếp tới Src/Backend/api/ai_assistant.php (Gemini + dữ liệu MySQL thật)
 * - Hiển thị thẻ phòng trọ thật có ảnh, giá, diện tích, trạng thái & nút "Xem phòng" bấm thẳng vào chi tiết
 */

(function () {
    if (window.__secondhomeAiMounted) return;
    const pathLower = window.location.pathname.toLowerCase();
    // Không gắn trên trang Admin hoặc trang Đăng nhập/Đăng ký
    if (pathLower.includes('/admin/') || pathLower.includes('/auth/')) return;
    window.__secondhomeAiMounted = true;

    const STORAGE_KEY = 'secondhome_ai_chat_v1';
    const isHomeDir = pathLower.includes('/pages/home/');
    const homePagePrefix = isHomeDir ? '' : '../home/';
    const backendApiUrl = '../../../Backend/api/ai_assistant.php';

    const QUICK_SUGGESTIONS = [
        'Phòng trống dưới 3 triệu có máy lạnh',
        'Phòng rộng gần Thủ Đức hoặc Quận 7',
        'Khu trọ nào đánh giá cao nhất?',
        'Cách thanh toán VietQR & ký hợp đồng'
    ];

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatAiText(rawText) {
        const safe = escapeHtml(rawText);
        return safe
            .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
            .replace(/\n/g, '<br>');
    }

    function resolveMediaUrl(rawUrl) {
        if (!rawUrl) return '../../../../img/logo.jpg';
        const url = String(rawUrl).trim();
        if (url.startsWith('http://') || url.startsWith('https://') || url.startsWith('data:')) return url;
        if (url.startsWith('../../../../')) return url;
        if (url.startsWith('img/')) return '../../../../' + url;
        return '../../../../' + url.replace(/^\/+/, '');
    }

    function formatPriceVnd(val) {
        const n = Number(val);
        if (!Number.isFinite(n) || n <= 0) return 'Liên hệ';
        return n.toLocaleString('vi-VN') + ' đ/tháng';
    }

    function loadHistory() {
        try {
            const raw = sessionStorage.getItem(STORAGE_KEY);
            const parsed = raw ? JSON.parse(raw) : [];
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    function saveHistory(messages) {
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify(messages.slice(-24)));
        } catch (e) {}
    }

    function initWidget() {
        if (document.getElementById('shAiFabBtn')) return;

        const aiAvatarUrl = '../../../../img/ai-avatar.jpg';

        // 1. Tạo nút nổi mở AI
        const fab = document.createElement('button');
        fab.type = 'button';
        fab.id = 'shAiFabBtn';
        fab.className = 'sh-ai-fab';
        fab.title = 'Mở Trợ lý AI Tìm phòng SecondHome';
        fab.innerHTML = `<img src="${aiAvatarUrl}" alt="SecondHome AI" class="sh-ai-fab-avatar"><span class="sh-ai-fab-label">Hỏi AI</span>`;
        document.body.appendChild(fab);

        // 2. Tạo cửa sổ Chat
        const panel = document.createElement('section');
        panel.id = 'shAiPanel';
        panel.className = 'sh-ai-panel';
        panel.hidden = true;
        panel.setAttribute('aria-label', 'Trợ lý AI Tìm phòng SecondHome');
        panel.innerHTML = `
            <div class="sh-ai-header">
                <div class="sh-ai-header-left">
                    <div class="sh-ai-avatar"><img src="${aiAvatarUrl}" alt="SecondHome AI" class="sh-ai-avatar-img"></div>
                    <div class="sh-ai-header-info">
                        <h3>Trợ lý AI SecondHome</h3>
                        <span class="sh-ai-status"><span class="sh-ai-status-dot"></span> Trực tuyến • Dữ liệu phòng thật</span>
                    </div>
                </div>
                <div class="sh-ai-header-actions">
                    <button type="button" class="sh-ai-icon-btn" id="shAiResetBtn" title="Bắt đầu cuộc trò chuyện mới">
                        <i class="fa-solid fa-rotate-left"></i>
                    </button>
                    <button type="button" class="sh-ai-icon-btn" id="shAiCloseBtn" title="Thu gọn trợ lý AI">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
            </div>

            <div class="sh-ai-messages" id="shAiMessages"></div>

            <form class="sh-ai-input-bar" id="shAiForm">
                <input
                    type="text"
                    id="shAiInput"
                    placeholder="Hỏi tìm phòng theo giá, khu vực, tiện ích..."
                    autocomplete="off"
                    maxlength="500"
                >
                <button type="submit" class="sh-ai-send-btn" id="shAiSendBtn" title="Gửi câu hỏi">
                    <i class="fa-solid fa-paper-plane"></i>
                </button>
            </form>
        `;
        document.body.appendChild(panel);

        const messagesEl = document.getElementById('shAiMessages');
        const formEl = document.getElementById('shAiForm');
        const inputEl = document.getElementById('shAiInput');
        const sendBtn = document.getElementById('shAiSendBtn');
        const resetBtn = document.getElementById('shAiResetBtn');
        const closeBtn = document.getElementById('shAiCloseBtn');

        let chatMessages = loadHistory();
        let isBusy = false;

        function syncDockPosition() {
            const compareDock = document.getElementById('roomCompareDock');
            const dockVisible = Boolean(compareDock && !compareDock.hidden);
            fab.classList.toggle('lift-above-dock', dockVisible);
            panel.classList.toggle('lift-above-dock', dockVisible);
        }

        const compareDockObs = document.getElementById('roomCompareDock');
        if (compareDockObs && typeof MutationObserver !== 'undefined') {
            new MutationObserver(syncDockPosition).observe(compareDockObs, {
                attributes: true,
                attributeFilter: ['hidden']
            });
        }
        syncDockPosition();

        function buildRoomCardsHtml(rooms) {
            if (!Array.isArray(rooms) || rooms.length === 0) return '';
            const cards = rooms
                .map(r => {
                    const isAvail = r.status === 'available';
                    const ratingPart =
                        r.reviewCount > 0 && r.avgRating
                            ? `<span>• ★ ${Number(r.avgRating).toFixed(1)}</span>`
                            : '';
                    return `
                        <div class="sh-ai-room-card">
                            <img class="sh-ai-room-thumb" src="${resolveMediaUrl(r.thumbnail)}" alt="${escapeHtml(r.roomName)}">
                            <div class="sh-ai-room-body">
                                <div class="sh-ai-room-top">
                                    <span class="sh-ai-room-title" title="${escapeHtml(r.roomName)}">${escapeHtml(r.roomName)}</span>
                                    <span class="sh-ai-room-status ${isAvail ? '' : 'is-busy'}">${escapeHtml(r.statusLabel || (isAvail ? 'Còn trống' : 'Đang thuê'))}</span>
                                </div>
                                <div class="sh-ai-room-motel" title="${escapeHtml(r.motelName + ' — ' + r.address)}">
                                    <i class="fa-solid fa-location-dot"></i> ${escapeHtml(r.motelName)}
                                </div>
                                <div class="sh-ai-room-meta">
                                    ${formatPriceVnd(r.price)} <span>• ${Number(r.area)} m²</span> ${ratingPart}
                                </div>
                                <div class="sh-ai-room-links">
                                    <a href="${homePagePrefix}room-detail.html?roomID=${r.roomID}" class="sh-ai-room-link is-primary">
                                        Xem phòng <i class="fa-solid fa-arrow-right"></i>
                                    </a>
                                    <a href="${homePagePrefix}motel-detail.html?motelID=${r.motelID}" class="sh-ai-room-link is-secondary">
                                        Khu trọ
                                    </a>
                                </div>
                            </div>
                        </div>
                    `;
                })
                .join('');
            return `<div class="sh-ai-rooms-grid">${cards}</div>`;
        }

        function renderMessages() {
            if (!messagesEl) return;

            if (chatMessages.length === 0) {
                const chipsHtml = QUICK_SUGGESTIONS.map(
                    s => `<button type="button" class="sh-ai-chip" data-ai-prompt="${escapeHtml(s)}">${escapeHtml(s)}</button>`
                ).join('');
                messagesEl.innerHTML = `
                    <div class="sh-ai-msg is-bot">
                        <div class="sh-ai-bubble">
                            Xin chào! Mình là <strong>SecondHome AI</strong> 👋<br>
                            Mình kết nối trực tiếp với kho phòng trọ thật trên hệ thống. Bạn chỉ cần nhắn nhu cầu (tầm giá, khu vực, trường ĐH, tiện ích...) là mình lọc và gợi ý phòng ngay cho bạn!
                        </div>
                        <div class="sh-ai-quick-chips">${chipsHtml}</div>
                    </div>
                `;
                messagesEl.querySelectorAll('.sh-ai-chip').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const q = btn.dataset.aiPrompt || '';
                        if (q) sendUserMessage(q);
                    });
                });
            } else {
                messagesEl.innerHTML = chatMessages
                    .map(msg => {
                        if (msg.role === 'user') {
                            return `
                                <div class="sh-ai-msg is-user">
                                    <div class="sh-ai-bubble">${formatAiText(msg.text)}</div>
                                </div>
                            `;
                        }
                        return `
                            <div class="sh-ai-msg is-bot">
                                <div class="sh-ai-bubble">${formatAiText(msg.text)}</div>
                                ${buildRoomCardsHtml(msg.rooms)}
                            </div>
                        `;
                    })
                    .join('');
            }

            if (isBusy) {
                messagesEl.insertAdjacentHTML(
                    'beforeend',
                    `
                    <div class="sh-ai-msg is-bot" id="shAiTypingMsg">
                        <div class="sh-ai-bubble">
                            <span class="sh-ai-typing">
                                <span class="sh-ai-dots"><span></span><span></span><span></span></span>
                                SecondHome AI đang suy nghĩ &amp; tìm câu trả lời...
                            </span>
                        </div>
                    </div>
                    `
                );
            }

            messagesEl.scrollTop = messagesEl.scrollHeight;
        }

        async function sendUserMessage(rawText) {
            const text = String(rawText || '').trim();
            if (!text || isBusy) return;

            const historyForApi = chatMessages.slice(-6).map(m => ({
                role: m.role === 'user' ? 'user' : 'model',
                text: m.text
            }));

            chatMessages.push({ role: 'user', text });
            saveHistory(chatMessages);
            isBusy = true;
            if (inputEl) inputEl.value = '';
            if (sendBtn) sendBtn.disabled = true;
            renderMessages();

            try {
                const res = await fetch(backendApiUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        message: text,
                        history: historyForApi
                    })
                });
                const data = await res.json();
                if (res.ok && data && data.success) {
                    chatMessages.push({
                        role: 'model',
                        text: data.reply || 'Mình đã tìm thấy thông tin phù hợp cho bạn!',
                        rooms: Array.isArray(data.rooms) ? data.rooms : []
                    });
                } else {
                    chatMessages.push({
                        role: 'model',
                        text: (data && data.message) || 'Trợ lý AI đang tạm bận một chút, bạn thử gửi lại sau vài giây nhé!',
                        rooms: []
                    });
                }
            } catch (err) {
                chatMessages.push({
                    role: 'model',
                    text: 'Không thể kết nối tới máy chủ Trợ lý AI. Bạn kiểm tra lại XAMPP đang chạy và thử lại nhé!',
                    rooms: []
                });
            } finally {
                isBusy = false;
                if (sendBtn) sendBtn.disabled = false;
                saveHistory(chatMessages);
                renderMessages();
                if (inputEl && !panel.hidden) inputEl.focus();
            }
        }

        function setPanelOpen(open) {
            panel.hidden = !open;
            fab.classList.toggle('is-open', open);
            fab.innerHTML = open
                ? `<i class="fa-solid fa-xmark"></i><span class="sh-ai-fab-label">Đóng</span>`
                : `<img src="${aiAvatarUrl}" alt="SecondHome AI" class="sh-ai-fab-avatar"><span class="sh-ai-fab-label">Hỏi AI</span>`;
            syncDockPosition();
            if (open) {
                renderMessages();
                setTimeout(() => {
                    if (inputEl) inputEl.focus();
                }, 120);
            }
        }

        fab.addEventListener('click', () => setPanelOpen(panel.hidden));
        if (closeBtn) closeBtn.addEventListener('click', () => setPanelOpen(false));
        if (resetBtn) {
            resetBtn.addEventListener('click', () => {
                chatMessages = [];
                saveHistory([]);
                renderMessages();
            });
        }
        if (formEl) {
            formEl.addEventListener('submit', e => {
                e.preventDefault();
                if (inputEl) sendUserMessage(inputEl.value);
            });
        }

        renderMessages();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initWidget);
    } else {
        initWidget();
    }
})();
