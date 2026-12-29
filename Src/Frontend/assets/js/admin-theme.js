/**
 * SecondHome - Admin Dark Mode Toggle
 * File: Src/Frontend/assets/js/admin-theme.js
 * Thêm nút bật/tắt chế độ tối vào Header Admin; dùng chung khóa lưu `secondhome_night_mode`
 * với phía người dùng nên chọn một lần là áp dụng toàn hệ thống.
 */
(function () {
    var KEY = 'secondhome_night_mode';

    // ==================== LÁ CHẮN BẢO MẬT ADMIN (KIỂM TRA PHIÊN THẬT PHÍA SERVER) ====================
    // Ẩn ngay giao diện cho tới khi xác thực thành công PHP Session + roleID = 1 trong MySQL
    document.documentElement.style.visibility = 'hidden';

    (function verifyAdminAccessGuard() {
        fetch('../../../Backend/api/users.php?action=check_admin_session', {
            credentials: 'same-origin',
            cache: 'no-store'
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, status: res.status, data: data };
                });
            })
            .then(function (result) {
                if (result.ok && result.data && result.data.success) {
                    document.documentElement.style.visibility = '';
                    var adminNameEl = document.getElementById('adminNameText');
                    if (adminNameEl && result.data.admin && result.data.admin.fullName) {
                        adminNameEl.textContent = result.data.admin.fullName;
                    }
                    return;
                }

                // Không phải Admin hoặc chưa đăng nhập phiên Server -> chặn tuyệt đối & điều hướng ra ngoài
                if (result.status === 401) {
                    try {
                        localStorage.removeItem('secondhome_user');
                        sessionStorage.removeItem('secondhome_user');
                    } catch (e) {}
                    window.location.replace('../auth/login.html');
                } else {
                    window.location.replace('../home/index.html');
                }
            })
            .catch(function () {
                window.location.replace('../auth/login.html');
            });
    })();

    function isNight() {
        return document.body.classList.contains('cozy-night-mode');
    }

    function applyChartTheme() {
        if (typeof Chart === 'undefined') return;
        var night = isNight();
        var textColor = night ? '#E3FAFC' : '#334155';
        var gridColor = night ? 'rgba(188,254,254,0.18)' : 'rgba(148,163,184,0.22)';

        // Chỉ cập nhật defaults toàn cục; tuyệt đối không gán ngược Proxy c.options trên instance Chart.js v4
        // (statistics.js tự lắng nghe sự kiện `secondhome:theme-changed` để vẽ lại biểu đồ sạch sẽ).
        Chart.defaults.color = textColor;
        Chart.defaults.borderColor = gridColor;
        if (Chart.defaults.plugins && Chart.defaults.plugins.legend && Chart.defaults.plugins.legend.labels) {
            Chart.defaults.plugins.legend.labels.color = textColor;
        }
    }

    function syncButton(btn) {
        var night = isNight();
        btn.innerHTML = night
            ? '<i class="fa-solid fa-sun"></i>'
            : '<i class="fa-solid fa-moon"></i>';
        btn.title = night ? 'Chuyển sang chế độ sáng' : 'Chuyển sang chế độ tối';
        btn.setAttribute('aria-pressed', night ? 'true' : 'false');
    }

    // Áp dụng ngay khi tải để tránh nháy sáng
    if (localStorage.getItem(KEY) === '1') {
        document.documentElement.classList.add('night-preload');
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (localStorage.getItem(KEY) === '1') {
            document.body.classList.add('cozy-night-mode');
        }
        document.documentElement.classList.remove('night-preload');

        var right = document.querySelector('.admin-header-right');
        if (!right || document.getElementById('adminThemeToggle')) return;

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.id = 'adminThemeToggle';
        btn.className = 'admin-theme-toggle';
        syncButton(btn);
        right.insertBefore(btn, right.firstChild);

        btn.addEventListener('click', function () {
            var night = document.body.classList.toggle('cozy-night-mode');
            localStorage.setItem(KEY, night ? '1' : '0');
            syncButton(btn);
            applyChartTheme();
            try {
                window.dispatchEvent(new CustomEvent('secondhome:theme-changed', { detail: { night: night } }));
            } catch (e) {}
        });

        applyChartTheme();

        // Cho phép bấm vào badge tài khoản Admin góc trên phải để mở trang Hồ sơ cá nhân
        var adminProfileBadge = document.querySelector('.admin-profile-badge');
        if (adminProfileBadge && !adminProfileBadge.dataset.profileBound) {
            adminProfileBadge.dataset.profileBound = '1';
            adminProfileBadge.title = 'Xem & chỉnh sửa thông tin cá nhân';
            adminProfileBadge.style.cursor = 'pointer';
            adminProfileBadge.addEventListener('click', function (e) {
                if (e.target.closest('button') || e.target.closest('a')) return;
                window.location.href = '../profile/index.html';
            });
        }

        // Nút cuộn nhanh lên đầu trang (Back to Top) cho 7 trang Admin
        if (!document.getElementById('shBackToTopBtn')) {
            var topBtn = document.createElement('button');
            topBtn.type = 'button';
            topBtn.id = 'shBackToTopBtn';
            topBtn.className = 'sh-back-to-top no-print';
            topBtn.title = 'Lên đầu trang';
            topBtn.setAttribute('aria-label', 'Lên đầu trang');
            topBtn.innerHTML = '<i class="fa-solid fa-arrow-up"></i>';
            document.body.appendChild(topBtn);

            var syncTopBtn = function () {
                topBtn.classList.toggle('is-visible', window.scrollY > 260);
            };
            window.addEventListener('scroll', syncTopBtn, { passive: true });
            topBtn.addEventListener('click', function () {
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
            syncTopBtn();
        }
    });
})();
