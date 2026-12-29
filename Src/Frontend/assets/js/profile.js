/**
 * SecondHome - User Profile & Personal Settings Controller
 * File: Src/Frontend/assets/js/profile.js
 * Kết nối trực tiếp tới ../../../Backend/api/profile.php & search_alerts.php
 */

document.addEventListener('DOMContentLoaded', () => {
    const PROFILE_API = '../../../Backend/api/profile.php';
    const SEARCH_ALERTS_API = '../../../Backend/api/search_alerts.php';

    function getStoredUser() {
        try {
            const raw = localStorage.getItem('secondhome_user') || sessionStorage.getItem('secondhome_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function saveStoredUser(updatedFields) {
        const cur = getStoredUser() || {};
        const merged = { ...cur, ...updatedFields };
        if (localStorage.getItem('secondhome_user')) {
            localStorage.setItem('secondhome_user', JSON.stringify(merged));
        }
        if (sessionStorage.getItem('secondhome_user')) {
            sessionStorage.setItem('secondhome_user', JSON.stringify(merged));
        }
        const headerName = document.getElementById('displayUserName');
        if (headerName && merged.fullName) {
            headerName.textContent = merged.fullName;
        }
    }

    const toastBox = document.getElementById('toastBox');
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

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function resolveMediaUrl(url) {
        if (!url) return '';
        if (url.startsWith('http://') || url.startsWith('https://') || url.startsWith('data:')) return url;
        return '../../../../' + url.replace(/^\/+/, '');
    }

    // Kiểm tra đăng nhập
    const initialUser = getStoredUser();
    if (!initialUser || !initialUser.userID) {
        window.location.href = '../auth/login.html';
        return;
    }

    // Chuyển tab
    const tabBtns = document.querySelectorAll('.p-tab-btn');
    const tabPanels = {
        info: document.getElementById('tabPanelInfo'),
        security: document.getElementById('tabPanelSecurity'),
        roleTools: document.getElementById('tabPanelRoleTools'),
        activity: document.getElementById('tabPanelActivity')
    };

    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.dataset.tab;
            tabBtns.forEach(b => b.classList.toggle('active', b === btn));
            Object.entries(tabPanels).forEach(([k, panel]) => {
                if (panel) panel.hidden = k !== key;
            });
        });
    });

    // Chuyển chế độ xác thực đổi mật khẩu (`password` vs `otp`)
    let pwdVerifyMode = 'password';
    const currentPwdField = document.getElementById('currentPwdField');
    const pwdOtpField = document.getElementById('pwdOtpField');
    document.querySelectorAll('.v-mode-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            pwdVerifyMode = btn.dataset.vmode || 'password';
            document.querySelectorAll('.v-mode-btn').forEach(b => b.classList.toggle('active', b === btn));
            if (currentPwdField) currentPwdField.hidden = pwdVerifyMode !== 'password';
            if (pwdOtpField) pwdOtpField.hidden = pwdVerifyMode !== 'otp';
        });
    });

    /* ==========================================================================
       1. TẢI DỮ LIỆU HỒ SƠ CÁ NHÂN TỪ MYSQL (`api/profile.php?action=me`)
       ========================================================================== */
    async function loadProfileData() {
        const u = getStoredUser();
        if (!u || !u.userID) return;

        try {
            const res = await fetch(`${PROFILE_API}?action=me&userID=${u.userID}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success || !data.profile) {
                showToast(data.message || 'Không thể tải thông tin hồ sơ.');
                return;
            }

            const p = data.profile;
            saveStoredUser(p);

            // Hero
            const avatarIcon = document.getElementById('profileAvatarIcon');
            if (avatarIcon) {
                if (p.roleID === 1) avatarIcon.innerHTML = '<i class="fa-solid fa-user-shield"></i>';
                else if (p.roleID === 2) avatarIcon.innerHTML = '<i class="fa-solid fa-user-tie"></i>';
                else avatarIcon.innerHTML = '<i class="fa-solid fa-house-user"></i>';
            }

            document.getElementById('heroRolePill').textContent = p.roleLabel;
            document.getElementById('heroFullName').textContent = p.fullName;
            document.getElementById('heroUsername').textContent = '@' + p.username;
            document.getElementById('heroEmail').textContent = p.email;
            document.getElementById('heroPhone').textContent = p.phone || 'Chưa cập nhật SĐT';

            const gPill = document.getElementById('heroGooglePill');
            if (gPill) gPill.hidden = !p.hasGoogleLink;

            const secGoogle = document.getElementById('secGoogleStatus');
            if (secGoogle) {
                secGoogle.textContent = p.hasGoogleLink
                    ? 'Tài khoản đã liên kết đăng nhập nhanh bằng Google'
                    : 'Tài khoản đăng nhập bằng tên đăng nhập / mật khẩu';
            }

            // 4 thẻ thống kê vai trò
            const statsGrid = document.getElementById('roleStatsGrid');
            if (statsGrid && Array.isArray(data.roleStats)) {
                statsGrid.innerHTML = data.roleStats
                    .map(
                        st => `
                        <div class="p-stat-box">
                            <i class="fa-solid ${escapeHtml(st.icon)}"></i>
                            <strong>${escapeHtml(st.value)}</strong>
                            <span>${escapeHtml(st.label)}</span>
                        </div>
                    `
                    )
                    .join('');
            }

            // Form thông tin cá nhân & Email
            document.getElementById('infoUsername').value = p.username;
            document.getElementById('infoFullName').value = p.fullName;
            document.getElementById('infoPhone').value = p.phone || '';
            document.getElementById('currentEmailDisplay').textContent = p.email;

            // Trạng thái CCCD
            renderCccdPanel(p);

            // Tiện ích theo vai trò
            const landlordPanel = document.getElementById('landlordBankPanel');
            const tenantPanel = document.getElementById('tenantAlertsPanel');
            const adminPanel = document.getElementById('adminToolsPanel');
            const roleTabLabel = document.getElementById('roleToolsTabLabel');

            if (landlordPanel) landlordPanel.hidden = p.roleID !== 2;
            if (tenantPanel) tenantPanel.hidden = p.roleID !== 3;
            if (adminPanel) adminPanel.hidden = p.roleID !== 1;

            if (p.roleID === 2) {
                if (roleTabLabel) roleTabLabel.textContent = 'Ngân hàng & Quản lý trọ';
                if (data.payoutBank) {
                    document.getElementById('pBankCode').value = data.payoutBank.bankCode || '';
                    document.getElementById('pAccountNumber').value = data.payoutBank.accountNumber || '';
                    document.getElementById('pAccountName').value = data.payoutBank.accountName || '';
                }
            } else if (p.roleID === 1) {
                if (roleTabLabel) roleTabLabel.textContent = 'Lối tắt Quản trị';
            } else {
                if (roleTabLabel) roleTabLabel.textContent = 'Canh phòng & Tiện ích';
                renderTenantAlerts(data.searchAlerts || []);
            }

            // Điểm uy tín & đánh giá 2 chiều cá nhân
            renderProfileReputation(data.reputation || { avgRating: null, reviewCount: 0, reviews: [] });

            // Lịch sử hoạt động gần đây
            renderRecentActivities(data.recentActivities || []);
        } catch (err) {
            showToast('Lỗi kết nối máy chủ khi tải hồ sơ cá nhân.');
        }
    }

    function renderProfileReputation(rep) {
        const badge = document.getElementById('profileRepBadge');
        const listEl = document.getElementById('profileRepReviewsList');
        if (!badge || !listEl) return;

        const reviews = Array.isArray(rep.reviews) ? rep.reviews : [];
        if (reviews.length === 0) {
            badge.textContent = 'Chưa có đánh giá';
            listEl.innerHTML = `<p style="font-size:0.84rem; color:var(--text-muted); margin:0;">Chưa có đánh giá 2 chiều nào từ đối tác hợp đồng. Sau khi ký hợp đồng thuê phòng, Chủ trọ và Người thuê có thể đánh giá uy tín lẫn nhau trong mục <strong>Hợp đồng</strong>.</p>`;
            return;
        }

        badge.innerHTML = `<i class="fa-solid fa-star"></i> ${Number(rep.avgRating).toFixed(1)} / 5 (${rep.reviewCount} lượt đánh giá)`;
        listEl.innerHTML = reviews
            .map(rv => {
                const stars = '★'.repeat(Math.max(1, Math.min(5, Number(rv.rating) || 5))) + '☆'.repeat(5 - Math.max(1, Math.min(5, Number(rv.rating) || 5)));
                const roleTag = Number(rv.reviewerRoleID) === 2 ? 'Chủ trọ' : Number(rv.reviewerRoleID) === 1 ? 'Admin' : 'Người thuê';
                return `
                    <div class="activity-item" style="display:flex; justify-content:space-between; gap:12px; align-items:flex-start;">
                        <div>
                            <div style="font-size:0.86rem; font-weight:700; color:var(--text-main);">
                                ${escapeHtml(rv.reviewerName || 'Thành viên')} <small style="color:var(--sh-accent-text,#0C5776); font-weight:700;">(${roleTag})</small>
                            </div>
                            <div style="font-size:0.84rem; color:var(--text-sub); margin-top:4px;">"${escapeHtml(rv.comment || '')}"</div>
                            <div style="font-size:0.74rem; color:var(--text-muted); margin-top:4px;"><i class="fa-regular fa-clock"></i> ${escapeHtml(rv.createdAt || '')}</div>
                        </div>
                        <span style="color:#f59e0b; font-weight:800; font-size:0.88rem; white-space:nowrap;">${stars} (${rv.rating}.0)</span>
                    </div>
                `;
            })
            .join('');
    }

    function renderCccdPanel(p) {
        const badge = document.getElementById('cccdVerifyBadge');
        const body = document.getElementById('cccdProfileBody');
        if (!badge || !body) return;

        if (p.roleID === 2) {
            badge.textContent = 'Đã xác thực Chủ trọ';
            body.innerHTML = `
                <div>
                    <div style="font-size:0.88rem; margin-bottom:6px;">Số CCCD đã xác thực: <code>${escapeHtml(p.cccd || 'Đã duyệt')}</code></div>
                    <p style="font-size:0.82rem; color:var(--text-muted);">Tài khoản của bạn đã được Admin phê duyệt đầy đủ quyền đăng khu trọ, quản lý phòng và tạo hợp đồng.</p>
                </div>
                ${
                    p.cccdImage
                        ? `<img src="${resolveMediaUrl(p.cccdImage)}" alt="Ảnh CCCD" class="cccd-thumb-img">`
                        : ''
                }
            `;
        } else if (p.roleID === 3 && p.cccd && p.cccdImage) {
            badge.textContent = 'Đang chờ Admin duyệt CCCD';
            body.innerHTML = `
                <div>
                    <div style="font-size:0.88rem; margin-bottom:6px;">Số CCCD đã gửi: <code>${escapeHtml(p.cccd)}</code></div>
                    <p style="font-size:0.82rem; color:var(--text-muted);">Hồ sơ nâng cấp Chủ trọ của bạn đang được Quản trị viên kiểm duyệt.</p>
                </div>
                <img src="${resolveMediaUrl(p.cccdImage)}" alt="Ảnh CCCD chờ duyệt" class="cccd-thumb-img">
            `;
        } else if (p.roleID === 1) {
            badge.textContent = 'Tài khoản Quản trị viên';
            body.innerHTML = `<p style="font-size:0.85rem; color:var(--text-sub);">Tài khoản Admin toàn quyền kiểm duyệt khu trọ, xác thực CCCD và quản lý hệ thống.</p>`;
        } else {
            badge.textContent = 'Chưa xác thực CCCD';
            body.innerHTML = `
                <div>
                    <p style="font-size:0.86rem; color:var(--text-sub); margin-bottom:6px;">Bạn đang sử dụng tài khoản <strong>Người thuê</strong>. Nếu bạn có nhà trọ cho thuê, hãy nộp CCCD để nâng cấp lên tài khoản Chủ trọ.</p>
                </div>
                <a href="../home/index.html?openUpgrade=1" class="btn-p-outline">
                    <i class="fa-solid fa-crown"></i> Nâng cấp Chủ trọ ngay
                </a>
            `;
        }
    }

    function renderTenantAlerts(alerts) {
        const box = document.getElementById('profileAlertsList');
        if (!box) return;

        if (!alerts.length) {
            box.innerHTML = `<p style="font-size:0.86rem; color:var(--text-muted); padding:10px 0;">Bạn chưa đăng ký bộ tiêu chí nhận Email phòng mới nào.</p>`;
            return;
        }

        box.innerHTML = alerts
            .map(a => {
                const priceFmt = (Number(a.maxPrice) || 0).toLocaleString('vi-VN') + ' đ';
                return `
                    <div class="alert-row-item">
                        <div>
                            <strong><i class="fa-solid fa-location-dot" style="color:var(--sh-accent-text,#0C5776);"></i> ${escapeHtml(a.desiredLocation)}</strong>
                            <span style="margin-left:8px; color:var(--text-sub);">Giá ≤ <strong>${priceFmt}</strong> · Diện tích ≥ <strong>${a.minArea} m²</strong></span>
                        </div>
                        <button type="button" class="btn-del-alert" data-del-alert="${a.alertID}">
                            <i class="fa-solid fa-trash-can"></i> Hủy
                        </button>
                    </div>
                `;
            })
            .join('');

        box.querySelectorAll('[data-del-alert]').forEach(btn => {
            btn.addEventListener('click', async () => {
                const alertID = Number(btn.dataset.delAlert) || 0;
                const u = getStoredUser();
                if (!alertID || !u) return;
                try {
                    const res = await fetch(`${SEARCH_ALERTS_API}?action=delete`, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ alertID, userID: u.userID })
                    });
                    const d = await res.json();
                    showToast(d.message || 'Đã xóa tiêu chí nhận thông báo.');
                    loadProfileData();
                } catch (e) {}
            });
        });
    }

    function renderRecentActivities(items) {
        const box = document.getElementById('activityTimelineList');
        if (!box) return;

        if (!items.length) {
            box.innerHTML = `<p style="font-size:0.86rem; color:var(--text-muted); padding:10px 0;">Chưa có hoạt động nào được ghi nhận.</p>`;
            return;
        }

        box.innerHTML = items
            .map(
                it => `
                <div class="activity-item">
                    <div>
                        <span class="act-action-code">${escapeHtml(it.action)}</span>
                        <div class="act-details">${escapeHtml(it.changeDetails || '—')}</div>
                    </div>
                    <div class="act-meta">
                        <div>${escapeHtml(it.formattedTime || '')}</div>
                        <div>IP: ${escapeHtml(it.ipAddress || '127.0.0.1')}</div>
                    </div>
                </div>
            `
            )
            .join('');
    }

    /* ==========================================================================
       2. CẬP NHẬT HỌ TÊN & SỐ ĐIỆN THOẠI
       ========================================================================== */
    const updateInfoForm = document.getElementById('updateInfoForm');
    if (updateInfoForm) {
        updateInfoForm.addEventListener('submit', async e => {
            e.preventDefault();
            const u = getStoredUser();
            const btn = document.getElementById('saveInfoBtn');
            const fullName = document.getElementById('infoFullName').value.trim();
            const phone = document.getElementById('infoPhone').value.trim();

            if (btn) btn.disabled = true;
            try {
                const res = await fetch(`${PROFILE_API}?action=update_info`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userID: u.userID, fullName, phone })
                });
                const data = await res.json();
                showToast(data.message || 'Đã cập nhật thông tin.');
                if (res.ok && data.success) {
                    loadProfileData();
                }
            } catch (err) {
                showToast('Lỗi kết nối khi lưu thông tin cá nhân.');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       3. ĐỔI EMAIL XÁC THỰC OTP 6 SỐ
       ========================================================================== */
    const sendEmailOtpBtn = document.getElementById('sendEmailOtpBtn');
    const emailOtpWrap = document.getElementById('emailOtpWrap');
    const confirmEmailBtn = document.getElementById('confirmEmailBtn');
    const changeEmailForm = document.getElementById('changeEmailForm');

    if (sendEmailOtpBtn) {
        sendEmailOtpBtn.addEventListener('click', async () => {
            const u = getStoredUser();
            const newEmail = document.getElementById('newEmailInput').value.trim();
            if (!newEmail) {
                showToast('Vui lòng nhập địa chỉ Email mới trước khi gửi mã OTP!');
                return;
            }
            sendEmailOtpBtn.disabled = true;
            try {
                const res = await fetch(`${PROFILE_API}?action=request_email_otp`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userID: u.userID, newEmail })
                });
                const data = await res.json();
                showToast(data.message || 'Đã gửi OTP.');
                if (res.ok && data.success) {
                    if (emailOtpWrap) emailOtpWrap.hidden = false;
                    if (confirmEmailBtn) confirmEmailBtn.disabled = false;
                }
            } catch (err) {
                showToast('Lỗi kết nối khi gửi OTP đổi Email.');
            } finally {
                sendEmailOtpBtn.disabled = false;
            }
        });
    }

    if (changeEmailForm) {
        changeEmailForm.addEventListener('submit', async e => {
            e.preventDefault();
            const u = getStoredUser();
            const newEmail = document.getElementById('newEmailInput').value.trim();
            const otp = document.getElementById('emailOtpInput').value.trim();
            if (!otp) {
                showToast('Vui lòng nhập mã OTP 6 số nhận được trong Email mới!');
                return;
            }

            confirmEmailBtn.disabled = true;
            try {
                const res = await fetch(`${PROFILE_API}?action=confirm_email_change`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userID: u.userID, newEmail, otp })
                });
                const data = await res.json();
                showToast(data.message || 'Đã xử lý đổi Email.');
                if (res.ok && data.success) {
                    document.getElementById('newEmailInput').value = '';
                    document.getElementById('emailOtpInput').value = '';
                    if (emailOtpWrap) emailOtpWrap.hidden = true;
                    loadProfileData();
                } else {
                    confirmEmailBtn.disabled = false;
                }
            } catch (err) {
                showToast('Lỗi kết nối khi xác nhận đổi Email.');
                confirmEmailBtn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       4. ĐỔI MẬT KHẨU (MẬT KHẨU CŨ HOẶC OTP GMAIL)
       ========================================================================== */
    const sendPwdOtpBtn = document.getElementById('sendPwdOtpBtn');
    const changePasswordForm = document.getElementById('changePasswordForm');

    if (sendPwdOtpBtn) {
        sendPwdOtpBtn.addEventListener('click', async () => {
            const u = getStoredUser();
            sendPwdOtpBtn.disabled = true;
            try {
                const res = await fetch(`${PROFILE_API}?action=request_pwd_otp`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userID: u.userID })
                });
                const data = await res.json();
                showToast(data.message || 'Đã gửi mã OTP về Email tài khoản.');
            } catch (err) {
                showToast('Lỗi kết nối khi gửi OTP đổi mật khẩu.');
            } finally {
                sendPwdOtpBtn.disabled = false;
            }
        });
    }

    function evaluateStrongPasswordProfile(pwd) {
        const val = String(pwd || '');
        const rules = [
            { ok: val.length >= 8, label: '≥ 8 ký tự' },
            { ok: /[A-Z]/.test(val), label: 'Chữ in hoa (A-Z)' },
            { ok: /[a-z]/.test(val), label: 'Chữ in thường (a-z)' },
            { ok: /[0-9]/.test(val), label: 'Chữ số (0-9)' },
            { ok: /[^A-Za-z0-9\s]/.test(val), label: 'Ký tự ĐB (!@#$...)' }
        ];
        const score = rules.filter(r => r.ok).length;
        const missing = rules.filter(r => !r.ok).map(r => r.label);
        return {
            valid: score === 5,
            score,
            rules,
            errorMsg: score === 5 ? '' : `Mật khẩu mới chưa đủ mạnh — cần có: ${missing.join(', ')}.`
        };
    }

    (function initProfilePwdMeter() {
        const input = document.getElementById('newPasswordInput');
        const box = document.getElementById('profilePwdStrengthBox');
        if (!input || !box) return;
        function render() {
            const val = input.value || '';
            const res = evaluateStrongPasswordProfile(val);
            const colors = ['#ef4444', '#ef4444', '#f59e0b', '#eab308', '#2D99AE', '#059669'];
            const labels = ['Nhập mật khẩu mới', 'Rất yếu', 'Yếu', 'Trung bình', 'Khá mạnh', 'Mật khẩu mạnh'];
            const activeColor = val.length === 0 ? '' : colors[res.score];
            const segsHtml = [1, 2, 3, 4, 5]
                .map(i => `<span class="pwd-seg" style="${i <= res.score && val.length > 0 ? `background:${activeColor};` : ''}"></span>`)
                .join('');
            const rulesHtml = res.rules
                .map(
                    r =>
                        `<span class="pwd-rule-item ${r.ok ? 'is-ok' : ''}"><i class="fa-solid ${
                            r.ok ? 'fa-circle-check' : 'fa-circle-dot'
                        }"></i> ${r.label}</span>`
                )
                .join('');
            box.innerHTML = `
                <div class="pwd-strength-bar-row">
                    <div class="pwd-strength-segments">${segsHtml}</div>
                    <span class="pwd-strength-label" style="${val.length > 0 ? `color:${activeColor};` : ''}">${val.length === 0 ? labels[0] : labels[res.score]}</span>
                </div>
                <div class="pwd-rules-grid">${rulesHtml}</div>
            `;
        }
        render();
        input.addEventListener('input', render);
    })();

    if (changePasswordForm) {
        changePasswordForm.addEventListener('submit', async e => {
            e.preventDefault();
            const u = getStoredUser();
            const currentPassword = document.getElementById('currentPasswordInput').value;
            const otpCode = document.getElementById('pwdOtpInput').value.trim();
            const newPassword = document.getElementById('newPasswordInput').value;
            const confirmPwd = document.getElementById('confirmNewPasswordInput').value;

            const pwdCheck = evaluateStrongPasswordProfile(newPassword);
            if (!pwdCheck.valid) {
                showToast(pwdCheck.errorMsg);
                return;
            }
            if (newPassword !== confirmPwd) {
                showToast('Mật khẩu xác nhận không khớp!');
                return;
            }

            const btn = document.getElementById('submitChangePwdBtn');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(`${PROFILE_API}?action=change_password`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        userID: u.userID,
                        verifyMode: pwdVerifyMode,
                        currentPassword,
                        otpCode,
                        newPassword
                    })
                });
                const data = await res.json();
                showToast(data.message || 'Đã xử lý đổi mật khẩu.');
                if (res.ok && data.success) {
                    changePasswordForm.reset();
                    loadProfileData();
                }
            } catch (err) {
                showToast('Lỗi kết nối khi đổi mật khẩu.');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    /* ==========================================================================
       5. LƯU TÀI KHOẢN NGÂN HÀNG NHẬN CHI TRẢ (CHỦ TRỌ)
       ========================================================================== */
    const payoutBankForm = document.getElementById('profilePayoutBankForm');
    if (payoutBankForm) {
        payoutBankForm.addEventListener('submit', async e => {
            e.preventDefault();
            const u = getStoredUser();
            const bankCode = document.getElementById('pBankCode').value.trim();
            const accountNumber = document.getElementById('pAccountNumber').value.trim();
            const accountName = document.getElementById('pAccountName').value.trim();

            const btn = document.getElementById('savePayoutBankBtn');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(`${PROFILE_API}?action=save_payout_bank`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userID: u.userID, bankCode, accountNumber, accountName })
                });
                const data = await res.json();
                showToast(data.message || 'Đã lưu tài khoản ngân hàng.');
                if (res.ok && data.success) {
                    loadProfileData();
                }
            } catch (err) {
                showToast('Lỗi kết nối khi lưu tài khoản ngân hàng.');
            } finally {
                if (btn) btn.disabled = false;
            }
        });
    }

    const refreshActivityBtn = document.getElementById('refreshActivityBtn');
    if (refreshActivityBtn) {
        refreshActivityBtn.addEventListener('click', () => {
            loadProfileData();
            showToast('Đã làm mới lịch sử hoạt động cá nhân!');
        });
    }

    loadProfileData();
});
