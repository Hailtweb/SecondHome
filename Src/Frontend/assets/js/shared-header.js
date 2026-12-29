/**
 * SecondHome - Persistent Unified Top Header Controller
 * File: Src/Frontend/assets/js/shared-header.js
 * - Giữ nguyên thanh Header cố định xuyên suốt khi chuyển giữa Trang chủ, Chi tiết trọ/phòng,
 *   Hợp đồng, Hóa đơn, Sự cố và Quản lý khu trọ của Chủ trọ
 * - Làm nổi bật (`.active`) đúng mục người dùng đang mở hoặc vừa nhấn vào
 * - Đồng bộ Chuông thông báo (ẩn số 0, nhấn vào từng thông báo tự đánh dấu đã đọc),
 *   Chế độ Đèn Đêm và Đăng xuất trên tất cả các trang con
 */

(function () {
    function getStoredUser() {
        try {
            const raw = localStorage.getItem('secondhome_user') || sessionStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function detectCurrentPageSection() {
        const path = window.location.pathname.toLowerCase();
        if (path.includes('/profile/')) return 'profile';
        if (path.includes('/contracts/')) return 'contracts';
        if (path.includes('/invoices/')) return 'invoices';
        if (path.includes('/tickets/')) return 'tickets';
        if (path.includes('/landlord/')) return 'landlord';
        if (path.includes('motel-detail.html')) return 'motels';
        if (path.includes('room-detail.html')) return 'rooms';
        if (path.includes('map-finder.html')) return 'map-finder';
        return 'home';
    }

    // ==================== LÁ CHẮN BẢO MẬT CÁC TRANG RIÊNG TƯ (Hợp đồng, Hóa đơn, Sự cố, Hồ sơ, Chủ trọ) ====================
    (function guardPrivateUserPages() {
        const sec = detectCurrentPageSection();
        const privateSections = ['contracts', 'invoices', 'tickets', 'profile', 'landlord'];
        if (!privateSections.includes(sec)) return;

        document.documentElement.style.visibility = 'hidden';

        fetch('../../../Backend/api/auth.php?action=session', {
            credentials: 'same-origin',
            cache: 'no-store'
        })
            .then(res => res.json())
            .then(data => {
                if (!data || !data.authenticated || !data.user || !data.user.userID) {
                    try {
                        localStorage.removeItem('secondhome_user');
                        sessionStorage.removeItem('secondhome_user');
                    } catch (e) {}
                    window.location.replace('../auth/login.html');
                    return;
                }

                const roleID = Number(data.user.roleID) || 3;
                if (sec === 'landlord' && roleID !== 1 && roleID !== 2) {
                    window.location.replace('../home/index.html');
                    return;
                }

                try {
                    localStorage.setItem('secondhome_user', JSON.stringify(data.user));
                } catch (e) {}
                document.documentElement.style.visibility = '';
            })
            .catch(() => {
                window.location.replace('../auth/login.html');
            });
    })();

    function buildHeaderHtml(activeSection) {
        const isHome = activeSection === 'home';
        const homePrefix = isHome ? '' : '../home/index.html';

        return `
        <div class="header-container">
            <div class="header-left">
                <a href="${isHome ? 'index.html' : '../home/index.html'}" class="brand-logo-wrap">
                    <img src="../../../../img/logo.jpg" alt="SecondHome Logo" class="site-logo-img">
                    <div class="brand-text">
                        <span class="brand-title">Second<span>Home</span></span>
                        <span class="brand-tagline">Quản Lý Chuỗi Nhà Trọ</span>
                    </div>
                </a>
            </div>

            <nav class="main-nav" id="unifiedMainNav">
                <a href="${homePrefix}#searchHeroSection" data-nav-key="search" class="nav-item ${
            isHome ? 'active' : ''
        }"><i class="fa-solid fa-magnifying-glass"></i> Tìm phòng</a>
                <a href="${homePrefix}#motelsSection" data-nav-key="motels" class="nav-item ${
            activeSection === 'motels' ? 'active' : ''
        }"><i class="fa-solid fa-building"></i> Khu trọ</a>
                <a href="${homePrefix}#roomsSection" data-nav-key="rooms" class="nav-item ${
            activeSection === 'rooms' ? 'active' : ''
        }"><i class="fa-solid fa-bed"></i> Phòng trọ</a>
                <a href="${homePrefix}#alertSubscriptionSection" data-nav-key="alerts" class="nav-item"><i class="fa-solid fa-bell"></i> Nhận tin</a>
                <a href="../contracts/index.html" data-nav-key="contracts" class="nav-item ${
                    activeSection === 'contracts' ? 'active' : ''
                }" id="contractsNavLink" hidden><i class="fa-solid fa-file-signature"></i> Hợp đồng</a>
                <a href="../invoices/index.html" data-nav-key="invoices" class="nav-item ${
                    activeSection === 'invoices' ? 'active' : ''
                }" id="invoicesNavLink" hidden><i class="fa-solid fa-file-invoice-dollar"></i> Hóa đơn</a>
                <a href="../tickets/index.html" data-nav-key="tickets" class="nav-item ${
                    activeSection === 'tickets' ? 'active' : ''
                }" id="ticketsNavLink" hidden><i class="fa-solid fa-screwdriver-wrench"></i> Sự cố</a>
                <a href="../admin/index.html" data-nav-key="admin" class="nav-item" id="adminPortalNavLink" hidden><i class="fa-solid fa-user-shield"></i> Quản trị</a>
            </nav>

            <div class="header-right">
                <button type="button" class="icon-circle-btn" id="themeHouseToggle" title="Bật/tắt chế độ Ban Đêm Dịu Mắt">
                    <i class="fa-solid fa-lightbulb"></i>
                </button>

                <div class="guest-auth-buttons" id="guestAuthButtons">
                    <a href="../auth/login.html" class="btn-auth-login">
                        <i class="fa-regular fa-user"></i> Đăng nhập
                    </a>
                    <a href="../auth/register.html" class="btn-auth-register">
                        <i class="fa-solid fa-user-plus"></i> Đăng ký
                    </a>
                </div>

                <div class="logged-user-area" id="loggedUserArea" hidden>
                    <button type="button" class="btn-upgrade-landlord" id="upgradeToLandlordBtn">
                        <i class="fa-solid fa-crown"></i>
                        <span>Nâng cấp</span>
                    </button>

                    <a href="../landlord/post-motel.html" class="btn-post-motel ${
                        activeSection === 'landlord' ? 'active' : ''
                    }" id="postMotelLinkBtn" hidden>
                        <i class="fa-solid fa-building-user"></i>
                        <span>Quản lý trọ</span>
                    </a>

                    <div class="notif-wrapper">
                        <button type="button" class="icon-circle-btn" id="notifToggleBtn" title="Thông báo hệ thống">
                            <i class="fa-regular fa-bell"></i>
                            <span class="badge-count" id="notifCountBadge" hidden></span>
                        </button>

                        <div class="notif-dropdown" id="notifDropdown" hidden>
                            <div class="notif-header">
                                <h4>Thông báo</h4>
                                <button type="button" id="markAllReadBtn">Đánh dấu đã đọc</button>
                            </div>
                            <div class="notif-empty" id="notifListContainer">
                                <i class="fa-regular fa-bell-slash"></i>
                                <p>Chưa có thông báo mới trong hệ thống.</p>
                            </div>
                        </div>
                    </div>

                    <div class="logged-user-box ${
                        activeSection === 'profile' ? 'is-profile-active' : ''
                    }" title="Xem & chỉnh sửa thông tin cá nhân">
                        <div class="user-avatar-badge">
                            <i class="fa-solid fa-house-user"></i>
                        </div>
                        <div class="greeting-info">
                            <span class="hello-text">Hello, <strong id="displayUserName">User</strong></span>
                            <span class="user-role-tag" id="displayUserRole">Thành viên</span>
                        </div>
                        <button type="button" class="btn-logout-mini" id="logoutBtn" title="Đăng xuất phiên làm việc">
                            <i class="fa-solid fa-right-from-bracket"></i>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        `;
    }

    document.addEventListener('DOMContentLoaded', () => {
        const activeSection = detectCurrentPageSection();
        const isHome = activeSection === 'home';

        // Khôi phục chế độ ban đêm đã lưu
        if (localStorage.getItem('secondhome_night_mode') === '1') {
            document.body.classList.add('cozy-night-mode');
        }

        // Nút cuộn nhanh lên đầu trang (Back to Top) cho cả Trang chủ và mọi trang con
        if (!document.getElementById('shBackToTopBtn')) {
            const topBtn = document.createElement('button');
            topBtn.type = 'button';
            topBtn.id = 'shBackToTopBtn';
            topBtn.className = 'sh-back-to-top no-print';
            topBtn.title = 'Lên đầu trang';
            topBtn.setAttribute('aria-label', 'Lên đầu trang');
            topBtn.innerHTML = '<i class="fa-solid fa-arrow-up"></i>';
            document.body.appendChild(topBtn);

            const syncTopBtn = () => {
                const show = window.scrollY > 260;
                topBtn.classList.toggle('is-visible', show);
                const dock = document.getElementById('roomCompareDock');
                topBtn.classList.toggle('lift-above-dock', Boolean(dock && !dock.hidden));
            };

            window.addEventListener('scroll', syncTopBtn, { passive: true });
            setInterval(syncTopBtn, 800);
            topBtn.addEventListener('click', () => {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
            syncTopBtn();
        }

        // Tự động nạp Trợ lý AI Tìm phòng (Mini-RAG) trên toàn bộ các trang người dùng
        if (!document.getElementById('shAiAssistantCss')) {
            const aiCss = document.createElement('link');
            aiCss.id = 'shAiAssistantCss';
            aiCss.rel = 'stylesheet';
            aiCss.href = '../../assets/css/ai-assistant.css?v=20261209ai3';
            document.head.appendChild(aiCss);
        }
        if (!document.getElementById('shAiAssistantJs')) {
            const aiJs = document.createElement('script');
            aiJs.id = 'shAiAssistantJs';
            aiJs.src = '../../assets/js/ai-assistant.js?v=20261209ai3';
            document.body.appendChild(aiJs);
        }

        // Inject nội dung Header thống nhất vào `#siteHeader` trên các trang con
        const headerEl = document.getElementById('siteHeader');
        if (headerEl && !isHome) {
            headerEl.innerHTML = buildHeaderHtml(activeSection);
        }

        // Gắn sự kiện click vào hộp "Hello, [Tên]" góc trên phải để mở trang Hồ sơ cá nhân
        const profileBox = document.querySelector('.site-header .logged-user-box');
        if (profileBox) {
            profileBox.setAttribute('title', 'Xem & chỉnh sửa thông tin cá nhân');
            profileBox.addEventListener('click', e => {
                if (e.target.closest('#logoutBtn') || e.target.closest('.btn-logout-mini')) return;
                if (activeSection === 'profile') return;
                window.location.href = '../profile/index.html';
            });
        }

        // Xử lý đổi màu Active trên thanh menu khi nhấn vào các mục trên Trang chủ & cuộn trang (ScrollSpy)
        const navLinks = document.querySelectorAll('.site-header .main-nav .nav-item');
        if (isHome && navLinks.length > 0) {
            const hashMap = {
                '#searchHeroSection': 'search',
                '#motelsSection': 'motels',
                '#roomsSection': 'rooms',
                '#alertSubscriptionSection': 'alerts'
            };

            function setHomeActiveNav(targetHash) {
                navLinks.forEach(item => {
                    const href = item.getAttribute('href') || '';
                    item.classList.toggle('active', href === targetHash);
                });
            }

            if (window.location.hash && hashMap[window.location.hash]) {
                setHomeActiveNav(window.location.hash);
            }

            navLinks.forEach(item => {
                const href = item.getAttribute('href') || '';
                if (href.startsWith('#')) {
                    item.addEventListener('click', () => {
                        setHomeActiveNav(href);
                    });
                }
            });

            // ScrollSpy tự động sáng nút trên Header khi cuộn qua từng khu vực trên Trang chủ
            const sectionIds = ['searchHeroSection', 'motelsSection', 'roomsSection', 'alertSubscriptionSection'];
            let scrollTicking = false;
            window.addEventListener(
                'scroll',
                () => {
                    if (scrollTicking) return;
                    scrollTicking = true;
                    window.requestAnimationFrame(() => {
                        const scrollPos = window.scrollY + 180;
                        let currentId = 'searchHeroSection';
                        sectionIds.forEach(id => {
                            const sec = document.getElementById(id);
                            if (sec && sec.offsetTop <= scrollPos) {
                                currentId = id;
                            }
                        });
                        setHomeActiveNav('#' + currentId);
                        scrollTicking = false;
                    });
                },
                { passive: true }
            );

            // Nếu chuyển từ trang con về Trang chủ để mở ngay Modal Nâng cấp Chủ trọ
            if (new URLSearchParams(window.location.search).get('openUpgrade') === '1') {
                setTimeout(() => {
                    const upBtn = document.getElementById('upgradeToLandlordBtn');
                    if (upBtn) upBtn.click();
                }, 350);
            }
            return; // Trên `home/index.html`, phần Auth/Chuông đã có sẵn trong `home.js`
        }

        // =========================================================================
        // CÁC TRANG CON (`contracts`, `invoices`, `tickets`, `landlord`, `detail`):
        // Đồng bộ đầy đủ Auth, Đèn đêm, Chuông thông báo & Đăng xuất trên Header
        // =========================================================================
        if (!headerEl) return;

        const guestAuthButtons = document.getElementById('guestAuthButtons');
        const loggedUserArea = document.getElementById('loggedUserArea');
        const displayUserName = document.getElementById('displayUserName');
        const displayUserRole = document.getElementById('displayUserRole');
        const upgradeToLandlordBtn = document.getElementById('upgradeToLandlordBtn');
        const postMotelLinkBtn = document.getElementById('postMotelLinkBtn');
        const contractsNavLink = document.getElementById('contractsNavLink');
        const invoicesNavLink = document.getElementById('invoicesNavLink');
        const ticketsNavLink = document.getElementById('ticketsNavLink');
        const adminPortalNavLink = document.getElementById('adminPortalNavLink');
        const themeHouseToggle = document.getElementById('themeHouseToggle');
        const logoutBtn = document.getElementById('logoutBtn');

        const notifToggleBtn = document.getElementById('notifToggleBtn');
        const notifDropdown = document.getElementById('notifDropdown');
        const notifCountBadge = document.getElementById('notifCountBadge');
        const notifListContainer = document.getElementById('notifListContainer');
        const markAllReadBtn = document.getElementById('markAllReadBtn');

        function syncSubpageAuthHeader() {
            const user = getStoredUser();
            if (!user || !user.userID) {
                if (guestAuthButtons) guestAuthButtons.hidden = false;
                if (loggedUserArea) loggedUserArea.hidden = true;
                if (contractsNavLink) contractsNavLink.hidden = true;
                if (invoicesNavLink) invoicesNavLink.hidden = true;
                if (ticketsNavLink) ticketsNavLink.hidden = true;
                if (adminPortalNavLink) adminPortalNavLink.hidden = true;
                return;
            }

            if (guestAuthButtons) guestAuthButtons.hidden = true;
            if (loggedUserArea) loggedUserArea.hidden = false;
            if (displayUserName) displayUserName.textContent = user.fullName || user.username || 'Thành viên';

            const rid = Number(user.roleID);
            let roleText = 'Người thuê';
            if (rid === 1) roleText = 'Quản trị viên';
            else if (rid === 2) roleText = 'Chủ trọ';
            if (displayUserRole) displayUserRole.textContent = roleText;

            if (contractsNavLink) contractsNavLink.hidden = false;
            if (invoicesNavLink) invoicesNavLink.hidden = false;
            if (ticketsNavLink) ticketsNavLink.hidden = false;
            if (adminPortalNavLink) adminPortalNavLink.hidden = rid !== 1;

            if (rid === 2) {
                if (upgradeToLandlordBtn) upgradeToLandlordBtn.hidden = true;
                if (postMotelLinkBtn) postMotelLinkBtn.hidden = false;
            } else if (rid === 1) {
                if (upgradeToLandlordBtn) upgradeToLandlordBtn.hidden = true;
                if (postMotelLinkBtn) postMotelLinkBtn.hidden = true;
            } else {
                if (upgradeToLandlordBtn) upgradeToLandlordBtn.hidden = false;
                if (postMotelLinkBtn) postMotelLinkBtn.hidden = true;
            }

            // Đồng bộ các thẻ hiển thị tên cũ trong nội dung trang con nếu có
            const legacyName = document.getElementById('currentUserName') || document.getElementById('landlordNameDisplay');
            if (legacyName) legacyName.textContent = user.fullName || user.username || 'Thành viên';
            const legacyRole = document.getElementById('currentUserRole');
            if (legacyRole) legacyRole.textContent = roleText;
        }

        syncSubpageAuthHeader();

        if (themeHouseToggle) {
            themeHouseToggle.addEventListener('click', () => {
                const isNight = document.body.classList.toggle('cozy-night-mode');
                localStorage.setItem('secondhome_night_mode', isNight ? '1' : '0');
            });
        }

        if (upgradeToLandlordBtn) {
            upgradeToLandlordBtn.addEventListener('click', () => {
                window.location.href = '../home/index.html?openUpgrade=1';
            });
        }

        if (logoutBtn) {
            logoutBtn.addEventListener('click', async () => {
                try {
                    await fetch('../../../Backend/api/auth.php?action=logout', {
                        method: 'POST',
                        credentials: 'same-origin'
                    });
                } catch (e) {}
                localStorage.removeItem('secondhome_user');
                sessionStorage.removeItem('secondhome_user');
                window.location.href = '../auth/login.html';
            });
        }

        // Xử lý Chuông thông báo trên các trang con
        let lastUnread = 0;
        let lastNotifSig = '';

        function updateBadge(cnt) {
            if (!notifCountBadge) return;
            const n = Math.max(0, Number(cnt) || 0);
            if (n === 0) {
                notifCountBadge.hidden = true;
                notifCountBadge.textContent = '';
            } else {
                notifCountBadge.hidden = false;
                notifCountBadge.textContent = n > 99 ? '99+' : String(n);
            }
        }

        async function loadSubpageNotifications(isPoll = false) {
            const user = getStoredUser();
            if (!user || !user.userID || !notifListContainer) return;

            try {
                const res = await fetch(`../../../Backend/api/users.php?action=my_notifications&userID=${user.userID}`, {
                    credentials: 'same-origin',
                    cache: 'no-store'
                });
                const data = await res.json();
                if (!res.ok || !data.success || !Array.isArray(data.notifications)) return;

                const notifs = data.notifications;
                const unread =
                    typeof data.unreadTotal === 'number'
                        ? data.unreadTotal
                        : notifs.filter(item => !Number(item.isRead)).length;
                const sig = JSON.stringify(notifs) + '|' + unread;
                if (isPoll && sig === lastNotifSig) return;
                lastNotifSig = sig;
                lastUnread = unread;

                updateBadge(unread);

                if (notifs.length === 0) {
                    notifListContainer.innerHTML = `
                        <i class="fa-regular fa-bell-slash"></i>
                        <p>Chưa có thông báo mới trong hệ thống.</p>
                    `;
                    return;
                }

                notifListContainer.innerHTML = notifs
                    .map(n => {
                        const isUnread = !Number(n.isRead);
                        const titleLower = (n.title || '').toLowerCase();
                        let rawContent = (n.content || '').replace(/\s*\[(ROOM|MOTEL):\d+\]/g, '');
                        const targetHref = n.targetUrl || '../home/index.html#motelsSection';
                        const actionText = n.actionLabel || 'Xem chi tiết →';
                        const actionColor = n.actionColor || '#0C5776';
                        const actionHint = `<span style="display:inline-block; margin-top:5px; font-size:0.74rem; font-weight:700; color:${actionColor};">${actionText}</span>`;

                        const dotHtml = isUnread ? '<span class="notif-unread-dot" title="Chưa đọc"></span>' : '';
                        const inner = `
                            <strong style="display:block; font-size:0.84rem; color:var(--text-main); margin-bottom:3px;">${dotHtml}${n.title}</strong>
                            <p style="font-size:0.8rem; color:var(--text-sub); margin-bottom:4px;">${rawContent}</p>
                            <small style="font-size:0.7rem; color:var(--text-muted);">${n.createdAt || ''}</small>
                            <div>${actionHint}</div>
                        `;
                        const cls = `notif-item-card${isUnread ? ' is-unread' : ''}`;
                        return `<a href="${targetHref}" class="${cls}" data-notify-id="${n.notifyID}">${inner}</a>`;
                    })
                    .join('');

                notifListContainer.querySelectorAll('[data-notify-id]').forEach(card => {
                    card.addEventListener('click', () => {
                        const nid = Number(card.dataset.notifyId) || 0;
                        if (!nid || !card.classList.contains('is-unread')) return;
                        card.classList.remove('is-unread');
                        const dot = card.querySelector('.notif-unread-dot');
                        if (dot) dot.remove();
                        lastUnread = Math.max(0, lastUnread - 1);
                        updateBadge(lastUnread);

                        fetch('../../../Backend/api/users.php?action=mark_single_notification_read', {
                            method: 'POST',
                            credentials: 'same-origin',
                            keepalive: true,
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ userID: user.userID, notifyID: nid })
                        }).catch(() => {});
                    });
                });
            } catch (e) {}
        }

        if (notifToggleBtn && notifDropdown) {
            notifToggleBtn.addEventListener('click', e => {
                e.stopPropagation();
                notifDropdown.hidden = !notifDropdown.hidden;
            });
            document.addEventListener('click', e => {
                if (!e.target.closest('.notif-wrapper')) {
                    notifDropdown.hidden = true;
                }
            });
        }

        if (markAllReadBtn) {
            markAllReadBtn.addEventListener('click', async () => {
                const user = getStoredUser();
                if (!user || !user.userID) return;
                updateBadge(0);
                try {
                    await fetch('../../../Backend/api/users.php?action=mark_notifications_read', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ userID: user.userID })
                    });
                    lastNotifSig = '';
                    loadSubpageNotifications(false);
                } catch (e) {}
            });
        }

        loadSubpageNotifications(false);
        setInterval(() => {
            if (!document.hidden) loadSubpageNotifications(true);
        }, 5000);
    });
})();
