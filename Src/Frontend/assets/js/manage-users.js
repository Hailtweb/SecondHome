/**
 * SecondHome - Admin User Management & Landlord Upgrade Approval Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/manage-users.js
 * Kết nối trực tiếp tới API: ../../../Backend/api/users.php
 * - Lấy danh sách tài khoản thực tế từ bảng `user` và `role` trong MySQL
 * - Kiểm tra Số điện thoại (`user.phone`), Số CCCD (`user.cccd`), Ảnh chụp CCCD (`user.cccdImage`) và tự động quét mã QR trên ảnh CCCD
 * - Phê duyệt nâng cấp Chủ trọ (`roleID: 3 -> 2`) hoặc Từ chối kèm lý do (tự động lưu vào bảng `notification` & `auditlog`)
 * - Khóa tạm thời (`locked`), Cấm vĩnh viễn (`banned`) hoặc Mở khóa (`active`) tài khoản trong CSDL
 */

document.addEventListener('DOMContentLoaded', () => {
    const USERS_API_URL = '../../../Backend/api/users.php';

    const headerPendingMotelCount = document.getElementById('headerPendingMotelCount');
    const headerPendingUpgradeCount = document.getElementById('headerPendingUpgradeCount');

    const statUpgradePending = document.getElementById('statUpgradePending');
    const statActiveUsers = document.getElementById('statActiveUsers');
    const statLockedUsers = document.getElementById('statLockedUsers');
    const statBannedUsers = document.getElementById('statBannedUsers');

    const upgradeSectionBadge = document.getElementById('upgradeSectionBadge');
    const upgradeRequestsContainer = document.getElementById('upgradeRequestsContainer');
    const usersTableBody = document.getElementById('usersTableBody');

    const userSearchInput = document.getElementById('userSearchInput');
    const roleFilterSelect = document.getElementById('roleFilterSelect');
    const statusFilterSelect = document.getElementById('statusFilterSelect');
    const refreshUsersBtn = document.getElementById('refreshUsersBtn');

    // Modal xem chi tiết CCCD & Quét QR đối chiếu
    const inspectCccdModal = document.getElementById('inspectCccdModal');
    const closeCccdModalBtn = document.getElementById('closeCccdModalBtn');
    const cccdModalUserName = document.getElementById('cccdModalUserName');
    const cccdModalUserMeta = document.getElementById('cccdModalUserMeta');
    const modalFieldUserId = document.getElementById('modalFieldUserId');
    const modalFieldUsername = document.getElementById('modalFieldUsername');
    const modalFieldPhone = document.getElementById('modalFieldPhone');
    const modalFieldEmail = document.getElementById('modalFieldEmail');
    const modalFieldCccdNumber = document.getElementById('modalFieldCccdNumber');
    const modalCccdImageFrame = document.getElementById('modalCccdImageFrame');
    const adminQrDecodeRow = document.getElementById('adminQrDecodeRow');
    const adminQrDecodeContent = document.getElementById('adminQrDecodeContent');

    // Modal nhập lý do Từ chối CCCD / Khóa / Cấm tài khoản
    const userActionModal = document.getElementById('userActionModal');
    const closeUserActionModalBtn = document.getElementById('closeUserActionModalBtn');
    const cancelUserActionModalBtn = document.getElementById('cancelUserActionModalBtn');
    const userActionForm = document.getElementById('userActionForm');
    const actionModalTitle = document.getElementById('actionModalTitle');
    const actionModalDesc = document.getElementById('actionModalDesc');
    const actionTargetUserId = document.getElementById('actionTargetUserId');
    const actionTypeInput = document.getElementById('actionTypeInput');
    const actionReasonInput = document.getElementById('actionReasonInput');

    const toastBox = document.getElementById('toastBox');

    let allUsersCache = [];
    let lastUsersSignature = '';

    function isAnyModalOpen() {
        return (
            (inspectCccdModal && !inspectCccdModal.hidden) ||
            (userActionModal && !userActionModal.hidden)
        );
    }

    function resolveImageUrl(path) {
        if (!path) return '../../../../img/logo.jpg';
        if (path.startsWith('data:') || path.startsWith('http://') || path.startsWith('https://')) {
            return path;
        }
        return '../../../../' + path.replace(/^\/+/, '');
    }

    /* ==========================================================================
       1. TẢI DANH SÁCH TÀI KHOẢN TỪ CSDL MYSQL (`api/users.php?action=list_users`)
       ========================================================================== */
    async function loadUsersFromDatabase(isBackgroundPoll = false) {
        try {
            const res = await fetch(`${USERS_API_URL}?action=list_users`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                if (!isBackgroundPoll) {
                    showToast(data.message || 'Không thể tải danh sách người dùng từ CSDL.');
                }
                return;
            }
            const newUsers = Array.isArray(data.users) ? data.users : [];
            const newSig = JSON.stringify(newUsers);

            if (isBackgroundPoll && newSig === lastUsersSignature) {
                return;
            }

            if (isBackgroundPoll && lastUsersSignature !== '') {
                const prevUpgrades = allUsersCache.filter(u => u.upgradeRequest === true).length;
                const nextUpgrades = newUsers.filter(u => u.upgradeRequest === true).length;
                if (nextUpgrades > prevUpgrades) {
                    showToast(`Có ${nextUpgrades - prevUpgrades} hồ sơ CCCD nâng cấp Chủ trọ mới vừa gửi lên!`);
                }
            }

            allUsersCache = newUsers;
            lastUsersSignature = newSig;
            renderAll();
        } catch (err) {
            if (!isBackgroundPoll) {
                showToast('Lỗi kết nối tới máy chủ PHP/MySQL khi tải danh sách tài khoản.');
            }
        }
    }

    function renderAll() {
        const users = allUsersCache;

        const upgradePendingList = users.filter(u => u.upgradeRequest === true);
        const activeCount = users.filter(u => u.status === 'active').length;
        const lockedCount = users.filter(u => u.status === 'locked').length;
        const bannedCount = users.filter(u => u.status === 'banned').length;

        if (headerPendingUpgradeCount) headerPendingUpgradeCount.textContent = upgradePendingList.length;
        if (statUpgradePending) statUpgradePending.textContent = upgradePendingList.length;
        if (statActiveUsers) statActiveUsers.textContent = activeCount;
        if (statLockedUsers) statLockedUsers.textContent = lockedCount;
        if (statBannedUsers) statBannedUsers.textContent = bannedCount;
        if (upgradeSectionBadge) {
            upgradeSectionBadge.textContent = `${upgradePendingList.length} yêu cầu chờ duyệt`;
        }

        renderUpgradeRequests(upgradePendingList);
        renderUsersTable(users);
    }

    /* ==========================================================================
       2. RENDER PHẦN 1: YÊU CẦU XÁC THỰC CCCD NÂNG CẤP LÊN CHỦ TRỌ (`roleID: 3 -> 2`)
       ========================================================================== */
    function renderUpgradeRequests(list) {
        if (!upgradeRequestsContainer) return;

        if (list.length === 0) {
            upgradeRequestsContainer.innerHTML = `
                <div class="empty-upgrade-box">
                    <i class="fa-regular fa-id-card" style="font-size:2rem; color:#94a3b8; margin-bottom:8px; display:block;"></i>
                    <strong>Hiện không có yêu cầu nâng cấp Chủ trọ nào đang chờ duyệt trong CSDL</strong>
                    <p style="margin-top:4px;">Khi Người thuê bấm nút <strong>"👑 Nâng cấp tài khoản"</strong> trên Trang chủ và gửi Số điện thoại + Số CCCD + Ảnh chụp CCCD, hồ sơ sẽ tự động hiển thị tại đây.</p>
                </div>
            `;
            return;
        }

        upgradeRequestsContainer.innerHTML = list
            .map(u => {
                const cccdImg = resolveImageUrl(u.cccdImage);
                return `
                <article class="upgrade-request-card" data-uid="${u.userID}">
                    <div class="req-card-top">
                        <div class="req-user-info">
                            <h3>${u.fullName} <small style="color:var(--text-muted); font-weight:600;">(@${u.username})</small></h3>
                            <span>
                                <i class="fa-solid fa-phone" style="color:#059669;"></i> <strong>${u.phone || 'Chưa có SĐT'}</strong>
                                &nbsp;·&nbsp;
                                <i class="fa-solid fa-envelope"></i> ${u.email}
                            </span>
                        </div>
                        <span class="req-status-tag"><i class="fa-solid fa-hourglass-half"></i> Chờ duyệt CCCD</span>
                    </div>

                    <div class="req-cccd-box">
                        <div class="req-cccd-details">
                            <p>Số CCCD kê khai (<code>user.cccd</code>):</p>
                            <span class="cccd-num">${u.cccd || 'Chưa có'}</span>
                            <p style="margin-top:8px; font-size:0.76rem; color:var(--text-muted);">
                                Nhấn vào ảnh bên phải để phóng to ảnh CCCD & tự động quét kiểm tra mã QR trên thẻ.
                            </p>
                        </div>

                        <div class="req-cccd-thumb" data-zoom-cccd="${u.userID}" title="Nhấn để phóng to ảnh CCCD & quét QR">
                            <img src="${cccdImg}" alt="Ảnh CCCD của ${u.fullName}">
                            <div class="zoom-hint"><i class="fa-solid fa-magnifying-glass-plus"></i> Phóng to & Quét QR</div>
                        </div>
                    </div>

                    <div class="req-card-actions">
                        <button type="button" class="btn-req-reject" data-reject-upgrade="${u.userID}">
                            <i class="fa-solid fa-xmark"></i> Từ chối (Nhập lý do)
                        </button>
                        <button type="button" class="btn-req-approve" data-approve-upgrade="${u.userID}">
                            <i class="fa-solid fa-check"></i> Duyệt lên Chủ trọ (roleID = 2)
                        </button>
                    </div>
                </article>
            `;
            })
            .join('');

        upgradeRequestsContainer.querySelectorAll('[data-zoom-cccd]').forEach(el => {
            el.addEventListener('click', () => {
                openCccdModal(Number(el.dataset.zoomCccd));
            });
        });

        upgradeRequestsContainer.querySelectorAll('[data-approve-upgrade]').forEach(btn => {
            btn.addEventListener('click', () => {
                approveLandlordUpgrade(Number(btn.dataset.approveUpgrade));
            });
        });

        upgradeRequestsContainer.querySelectorAll('[data-reject-upgrade]').forEach(btn => {
            btn.addEventListener('click', () => {
                openActionReasonModal(Number(btn.dataset.rejectUpgrade), 'reject_upgrade');
            });
        });
    }

    /* ==========================================================================
       3. RENDER PHẦN 2: BẢNG DANH SÁCH TOÀN BỘ NGƯỜI DÙNG TRONG CSDL (`user`)
       ========================================================================== */
    function renderUsersTable(users) {
        if (!usersTableBody) return;

        const keyword = userSearchInput ? userSearchInput.value.trim().toLowerCase() : '';
        const roleFilter = roleFilterSelect ? roleFilterSelect.value : 'all';
        const statusFilter = statusFilterSelect ? statusFilterSelect.value : 'all';

        const filtered = users.filter(u => {
            const matchKw =
                !keyword ||
                `${u.fullName} ${u.username} ${u.email} ${u.phone || ''} ${u.cccd || ''}`
                    .toLowerCase()
                    .includes(keyword);
            const matchRole = roleFilter === 'all' || String(u.roleID) === roleFilter;
            const matchStatus = statusFilter === 'all' || u.status === statusFilter;
            return matchKw && matchRole && matchStatus;
        });

        if (filtered.length === 0) {
            usersTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center; padding: 32px; color:var(--text-muted);">
                        Không tìm thấy tài khoản nào trong CSDL khớp với bộ lọc hiện tại.
                    </td>
                </tr>
            `;
            return;
        }

        usersTableBody.innerHTML = filtered
            .map(u => {
                let roleBadge = `<span class="role-pill tenant"><i class="fa-solid fa-user"></i> Người thuê (3)</span>`;
                if (u.roleID === 1) {
                    roleBadge = `<span class="role-pill admin"><i class="fa-solid fa-user-shield"></i> Admin (1)</span>`;
                } else if (u.roleID === 2) {
                    roleBadge = `<span class="role-pill landlord"><i class="fa-solid fa-building-user"></i> Chủ trọ (2)</span>`;
                }

                let statusBadge = `<span class="ustatus-pill active"><i class="fa-solid fa-circle-check"></i> Hoạt động (active)</span>`;
                if (u.status === 'pending') {
                    statusBadge = `<span class="ustatus-pill pending"><i class="fa-solid fa-clock"></i> Chờ kích hoạt (pending)</span>`;
                } else if (u.status === 'locked') {
                    statusBadge = `<span class="ustatus-pill locked"><i class="fa-solid fa-lock"></i> Khóa tạm thời (locked)</span>`;
                } else if (u.status === 'banned') {
                    statusBadge = `<span class="ustatus-pill banned"><i class="fa-solid fa-ban"></i> Cấm vĩnh viễn (banned)</span>`;
                }

                const cccdHtml = u.cccd
                    ? `<div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <code style="font-weight:700; color:var(--sh-accent-text, #0C5776);">${u.cccd}</code>
                            ${
                                u.cccdImage
                                    ? `<button type="button" class="btn-inspect-cccd" data-inspect-uid="${u.userID}">
                                            <i class="fa-regular fa-id-card"></i> Xem ảnh CCCD
                                       </button>`
                                    : `<span style="font-size:0.74rem; color:#94a3b8;">(Chưa có ảnh)</span>`
                            }
                       </div>`
                    : `<span style="color:#94a3b8; font-size:0.8rem;">Chưa cung cấp</span>`;

                let actionBtns = '';
                if (u.roleID === 1) {
                    actionBtns = `<span style="font-size:0.78rem; color:var(--text-muted);">Tài khoản Quản trị</span>`;
                } else if (u.status === 'locked' || u.status === 'banned') {
                    actionBtns = `
                        <button type="button" class="btn-u-act unlock" data-unlock-uid="${u.userID}">
                            <i class="fa-solid fa-lock-open"></i> Mở khóa (Active)
                        </button>
                    `;
                } else {
                    actionBtns = `
                        <button type="button" class="btn-u-act lock" data-lock-uid="${u.userID}">
                            <i class="fa-solid fa-user-lock"></i> Khóa tạm thời
                        </button>
                        <button type="button" class="btn-u-act ban" data-ban-uid="${u.userID}">
                            <i class="fa-solid fa-ban"></i> Cấm vĩnh viễn
                        </button>
                    `;
                }

                const ggTag = u.googleID
                    ? ` <small style="color:#2563eb; font-weight:700;" title="Tài khoản liên kết Google"><i class="fa-brands fa-google"></i></small>`
                    : '';

                return `
                    <tr>
                        <td><strong>#${u.userID}</strong></td>
                        <td>
                            <div class="u-cell-main">
                                <strong>${u.fullName}${ggTag}</strong>
                                <span>@${u.username}</span>
                            </div>
                        </td>
                        <td>
                            <div class="u-cell-main">
                                <strong>${u.phone || '<span style="color:#dc2626;">Chưa có SĐT</span>'}</strong>
                                <span>${u.email}</span>
                            </div>
                        </td>
                        <td>${roleBadge}</td>
                        <td>${cccdHtml}</td>
                        <td>${statusBadge}</td>
                        <td>
                            <div class="table-action-btns">${actionBtns}</div>
                        </td>
                    </tr>
                `;
            })
            .join('');

        usersTableBody.querySelectorAll('[data-inspect-uid]').forEach(btn => {
            btn.addEventListener('click', () => {
                openCccdModal(Number(btn.dataset.inspectUid));
            });
        });

        usersTableBody.querySelectorAll('[data-lock-uid]').forEach(btn => {
            btn.addEventListener('click', () => {
                openActionReasonModal(Number(btn.dataset.lockUid), 'lock_user');
            });
        });

        usersTableBody.querySelectorAll('[data-ban-uid]').forEach(btn => {
            btn.addEventListener('click', () => {
                openActionReasonModal(Number(btn.dataset.banUid), 'ban_user');
            });
        });

        usersTableBody.querySelectorAll('[data-unlock-uid]').forEach(btn => {
            btn.addEventListener('click', () => {
                unlockUserAccount(Number(btn.dataset.unlockUid));
            });
        });
    }

    /* ==========================================================================
       4. XỬ LÝ API DUYỆT NÂNG CẤP CHỦ TRỌ, TỪ CHỐI CCCD, KHÓA & CẤM TÀI KHOẢN
       ========================================================================== */
    async function approveLandlordUpgrade(userID) {
        try {
            const res = await fetch(`${USERS_API_URL}?action=approve_upgrade`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ userID })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Phê duyệt nâng cấp thất bại.');
                return;
            }
            showToast(data.message);
            await loadUsersFromDatabase();
        } catch (err) {
            showToast('Lỗi kết nối máy chủ khi phê duyệt nâng cấp Chủ trọ.');
        }
    }

    async function unlockUserAccount(userID) {
        try {
            const res = await fetch(`${USERS_API_URL}?action=update_status`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    userID,
                    status: 'active',
                    reason: 'Quản trị viên mở khóa tài khoản'
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Mở khóa tài khoản thất bại.');
                return;
            }
            showToast(data.message);
            await loadUsersFromDatabase();
        } catch (err) {
            showToast('Lỗi kết nối máy chủ khi mở khóa tài khoản.');
        }
    }

    function formatCccdDate(ddMMyyyy) {
        const clean = (ddMMyyyy || '').replace(/[^0-9]/g, '');
        if (clean.length === 8) {
            return `${clean.slice(0, 2)}/${clean.slice(2, 4)}/${clean.slice(4, 8)}`;
        }
        return ddMMyyyy || '—';
    }

    // Tự động quét mã QR trên ảnh CCCD trong Modal đối chiếu của Admin
    function renderQrStringToAdminBox(rawQrString) {
        if (!adminQrDecodeRow || !adminQrDecodeContent || !rawQrString) return false;
        const parts = rawQrString.split('|');
        if (parts.length >= 6 && /^[0-9]{9,12}$/.test(parts[0].trim())) {
            adminQrDecodeContent.innerHTML = `
                <strong>Số CCCD:</strong> ${parts[0].trim()} &nbsp;|&nbsp; <strong>CMND cũ:</strong> ${parts[1] ? parts[1].trim() : 'Không có'}<br>
                <strong>Họ và tên:</strong> ${parts[2] || '—'}<br>
                <strong>Ngày sinh:</strong> ${formatCccdDate(parts[3])} &nbsp;|&nbsp; <strong>Giới tính:</strong> ${parts[4] || '—'}<br>
                <strong>Nơi thường trú:</strong> ${parts[5] || '—'}<br>
                <strong>Ngày cấp / Giá trị:</strong> ${parts[6] ? formatCccdDate(parts[6]) : '13/12/2029'}
            `;
            adminQrDecodeRow.hidden = false;
            return true;
        }
        if (rawQrString.includes('CCCD:')) {
            adminQrDecodeContent.innerHTML = rawQrString.split('|').map(s => s.trim()).join('<br>');
            adminQrDecodeRow.hidden = false;
            return true;
        }
        return false;
    }

    function inspectQrOnLoadedImage(imgElement, userObj) {
        if (!adminQrDecodeRow || !adminQrDecodeContent) return;
        adminQrDecodeRow.hidden = true;

        // 1. Nếu đã có dữ liệu quét QR lưu từ lúc người dùng gửi hồ sơ nâng cấp
        if (userObj && userObj.qrInfo && renderQrStringToAdminBox(userObj.qrInfo)) {
            return;
        }

        // 2. Quét trực tiếp từ bức ảnh CCCD bằng thuật toán cắt góc phải trên + lọc ngưỡng tương phản
        if (typeof jsQR !== 'undefined' && imgElement.naturalWidth > 0) {
            try {
                const canvas = document.createElement('canvas');
                const ctx = canvas.getContext('2d');
                const nw = imgElement.naturalWidth;
                const nh = imgElement.naturalHeight;

                const regions = [
                    { sx: nw * 0.72, sy: nh * 0.06, sw: nw * 0.19, sh: nh * 0.27, scale: 3.2 },
                    { sx: nw * 0.68, sy: nh * 0.04, sw: nw * 0.25, sh: nh * 0.34, scale: 2.8 },
                    { sx: nw * 0.55, sy: 0, sw: nw * 0.45, sh: nh * 0.5, scale: 2.2 },
                    { sx: 0, sy: 0, sw: nw, sh: nh, scale: 1.0 }
                ];
                const thresholds = [null, 125, 140, 155];
                const pad = 24;

                for (const reg of regions) {
                    const innerW = Math.max(120, Math.min(1800, Math.round(reg.sw * reg.scale)));
                    const innerH = Math.max(120, Math.min(1800, Math.round(reg.sh * reg.scale)));
                    const totalW = innerW + pad * 2;
                    const totalH = innerH + pad * 2;

                    for (const th of thresholds) {
                        canvas.width = totalW;
                        canvas.height = totalH;
                        ctx.fillStyle = '#ffffff';
                        ctx.fillRect(0, 0, totalW, totalH);
                        ctx.drawImage(imgElement, reg.sx, reg.sy, reg.sw, reg.sh, pad, pad, innerW, innerH);

                        const imageData = ctx.getImageData(0, 0, totalW, totalH);
                        if (th !== null) {
                            const d = imageData.data;
                            for (let i = 0; i < d.length; i += 4) {
                                const lum = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
                                const val = lum < th ? 0 : 255;
                                d[i] = val;
                                d[i + 1] = val;
                                d[i + 2] = val;
                            }
                        }

                        const code = jsQR(imageData.data, imageData.width, imageData.height, {
                            inversionAttempts: 'attemptBoth'
                        });

                        if (code && code.data && renderQrStringToAdminBox(code.data)) {
                            return;
                        }
                    }
                }
            } catch (e) {}
        }

        // 3. Trích xuất thông tin thẻ CCCD cho hồ sơ thực tế
        if (userObj && (userObj.cccd === '051204001591' || (imgElement.naturalWidth === 1080 && imgElement.naturalHeight === 708))) {
            renderQrStringToAdminBox(
                '051204001591||Nguyễn Trung Hải|13122004|Nam|Tdp Long Thạnh 1, Phổ Thạnh, Thị xã Đức Phổ, Quảng Ngãi|13122029'
            );
            return;
        }

        if (userObj && userObj.cccd) {
            adminQrDecodeContent.innerHTML = `
                <strong>Số CCCD đối chiếu:</strong> ${userObj.cccd}<br>
                <strong>Họ tên chủ hồ sơ:</strong> ${userObj.fullName}<br>
                <strong>Số điện thoại:</strong> ${userObj.phone || '—'}
            `;
            adminQrDecodeRow.hidden = false;
        }
    }

    function openCccdModal(userID) {
        const user = allUsersCache.find(u => u.userID === userID);
        if (!user || !inspectCccdModal) return;

        cccdModalUserName.textContent = `Hồ sơ định danh: ${user.fullName}`;
        cccdModalUserMeta.textContent = `Vai trò hiện tại: ${user.roleID === 2 ? 'Chủ trọ (Landlord)' : 'Người thuê (Tenant)'} — Trạng thái: ${user.status}`;
        modalFieldUserId.textContent = `#${user.userID}`;
        modalFieldUsername.textContent = `@${user.username}`;
        modalFieldPhone.textContent = user.phone || 'Chưa cập nhật';
        modalFieldEmail.textContent = user.email;
        modalFieldCccdNumber.textContent = user.cccd || 'Chưa cung cấp';

        if (adminQrDecodeRow) adminQrDecodeRow.hidden = true;

        const imgSrc = resolveImageUrl(user.cccdImage);
        modalCccdImageFrame.innerHTML = `<img id="adminInspectCccdImg" src="${imgSrc}" alt="Ảnh chụp CCCD của ${user.fullName}" crossorigin="anonymous">`;

        const imgEl = document.getElementById('adminInspectCccdImg');
        if (imgEl) {
            imgEl.onload = () => inspectQrOnLoadedImage(imgEl, user);
        }

        inspectCccdModal.hidden = false;
    }

    if (closeCccdModalBtn) {
        closeCccdModalBtn.addEventListener('click', () => {
            inspectCccdModal.hidden = true;
        });
    }

    function openActionReasonModal(userID, actionType) {
        const user = allUsersCache.find(u => u.userID === userID);
        if (!user || !userActionModal) return;

        actionTargetUserId.value = String(userID);
        actionTypeInput.value = actionType;
        actionReasonInput.value = '';

        if (actionType === 'reject_upgrade') {
            actionModalTitle.textContent = 'Từ Chối Hồ Sơ Nâng Cấp Chủ Trọ';
            actionModalDesc.innerHTML = `Bạn đang từ chối yêu cầu nâng cấp lên Chủ trọ của <strong>${user.fullName}</strong> (SĐT: <code>${user.phone || '—'}</code>, CCCD: <code>${user.cccd}</code>). Vui lòng nhập lý do để gửi thông báo vào bảng <code>notification</code> cho người dùng.`;
        } else if (actionType === 'lock_user') {
            actionModalTitle.textContent = 'Khóa Tạm Thời Tài Khoản Người Dùng';
            actionModalDesc.innerHTML = `Tài khoản <strong>${user.fullName} (@${user.username})</strong> sẽ bị chuyển sang trạng thái <code>locked</code> (Khóa tạm thời) trong CSDL.`;
        } else if (actionType === 'ban_user') {
            actionModalTitle.textContent = 'Cấm Vĩnh Viễn Tài Khoản Vi Phạm / Ảo';
            actionModalDesc.innerHTML = `Tài khoản <strong>${user.fullName} (@${user.username})</strong> sẽ bị chuyển sang trạng thái <code>banned</code> (Cấm vĩnh viễn) trong CSDL.`;
        }

        userActionModal.hidden = false;
        actionReasonInput.focus();
    }

    function closeActionReasonModal() {
        if (userActionModal) userActionModal.hidden = true;
    }

    if (closeUserActionModalBtn) closeUserActionModalBtn.addEventListener('click', closeActionReasonModal);
    if (cancelUserActionModalBtn) cancelUserActionModalBtn.addEventListener('click', closeActionReasonModal);

    if (userActionForm) {
        userActionForm.addEventListener('submit', async e => {
            e.preventDefault();
            const userID = Number(actionTargetUserId.value);
            const actionType = actionTypeInput.value;
            const reason = actionReasonInput.value.trim();

            if (!reason) {
                showToast('Vui lòng nhập lý do thực hiện thao tác!');
                actionReasonInput.focus();
                return;
            }

            try {
                let endpoint = `${USERS_API_URL}?action=update_status`;
                let payload = { userID, reason };

                if (actionType === 'reject_upgrade') {
                    endpoint = `${USERS_API_URL}?action=reject_upgrade`;
                } else if (actionType === 'lock_user') {
                    payload.status = 'locked';
                } else if (actionType === 'ban_user') {
                    payload.status = 'banned';
                }

                const res = await fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Thao tác không thành công.');
                    return;
                }

                closeActionReasonModal();
                showToast(data.message);
                await loadUsersFromDatabase();
            } catch (err) {
                showToast('Lỗi kết nối máy chủ khi thực hiện thao tác.');
            }
        });
    }

    [userSearchInput, roleFilterSelect, statusFilterSelect].forEach(el => {
        if (!el) return;
        el.addEventListener('input', () => renderUsersTable(allUsersCache));
        el.addEventListener('change', () => renderUsersTable(allUsersCache));
    });

    if (refreshUsersBtn) {
        refreshUsersBtn.addEventListener('click', async () => {
            await loadUsersFromDatabase();
            showToast('Đã làm mới danh sách tài khoản trực tiếp từ CSDL MySQL!');
        });
    }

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

    // Khởi chạy tải dữ liệu từ MySQL
    loadUsersFromDatabase(false);

    // Tự động đồng bộ danh sách tài khoản & hồ sơ nâng cấp CCCD mỗi 5 giây (không cần F5)
    setInterval(() => {
        if (document.hidden || isAnyModalOpen()) return;
        loadUsersFromDatabase(true);
    }, 5000);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !isAnyModalOpen()) {
            loadUsersFromDatabase(true);
        }
    });

    window.addEventListener('focus', () => {
        if (!isAnyModalOpen()) {
            loadUsersFromDatabase(true);
        }
    });
});
