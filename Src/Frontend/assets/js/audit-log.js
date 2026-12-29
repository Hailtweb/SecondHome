/**
 * SecondHome - Admin System Audit Log Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/audit-log.js
 * Kết nối trực tiếp tới API: ../../../Backend/api/audit_logs.php
 * - Hiển thị thực tế toàn bộ bản ghi từ bảng `auditlog` kết hợp `user` & `role` trong MySQL
 * - Hỗ trợ tìm kiếm tức thời, lọc theo nhóm hành động, xem chi tiết bản ghi và Xuất CSV
 * - Tự động đồng bộ ngầm mỗi 5 giây mà không cần nhấn F5
 */

document.addEventListener('DOMContentLoaded', () => {
    const AUDIT_API_URL = '../../../Backend/api/audit_logs.php';

    // Xóa bỏ hoàn toàn dữ liệu nhật ký mẫu thử nghiệm cũ trong localStorage
    localStorage.removeItem('secondhome_auditlogs');

    const adminNameText = document.getElementById('adminNameText');
    const headerPendingMotelCount = document.getElementById('headerPendingMotelCount');

    const statTotalLogs = document.getElementById('statTotalLogs');
    const statMotelRoomLogs = document.getElementById('statMotelRoomLogs');
    const statInvoiceContractLogs = document.getElementById('statInvoiceContractLogs');
    const statUserSecurityLogs = document.getElementById('statUserSecurityLogs');

    const auditSearchInput = document.getElementById('auditSearchInput');
    const actionCategorySelect = document.getElementById('actionCategorySelect');
    const auditTableBody = document.getElementById('auditTableBody');

    const refreshAuditLogsBtn = document.getElementById('refreshAuditLogsBtn');
    const exportCsvLogsBtn = document.getElementById('exportCsvLogsBtn');

    // Modal xem chi tiết bản ghi lưu vết
    const auditDetailModal = document.getElementById('auditDetailModal');
    const closeAuditModalBtn = document.getElementById('closeAuditModalBtn');
    const modalLogTitle = document.getElementById('modalLogTitle');
    const modalLogTime = document.getElementById('modalLogTime');
    const modalLogActor = document.getElementById('modalLogActor');
    const modalLogAction = document.getElementById('modalLogAction');
    const modalLogIp = document.getElementById('modalLogIp');
    const modalLogDetailsPre = document.getElementById('modalLogDetailsPre');

    const toastBox = document.getElementById('toastBox');

    let allLogsCache = [];
    let totalInDbCount = 0;
    let lastLogsSignature = '';

    // Hiển thị tên Admin đang đăng nhập trên Header
    try {
        const rawUser = localStorage.getItem('secondhome_user') || sessionStorage.getItem('secondhome_user');
        if (rawUser && adminNameText) {
            const parsed = JSON.parse(rawUser);
            if (parsed && parsed.fullName) {
                adminNameText.textContent = parsed.fullName;
            }
        }
    } catch (e) {}

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function detectActionGroup(actionCode = '') {
        const up = String(actionCode).toUpperCase();
        if (up.includes('REPORT_') || up.includes('VIOLATION') || up === 'ADMIN_DELETE_REVIEW') return 'REPORT';
        if (up.includes('MOTEL') || up.includes('REVIEW')) return 'MOTEL';
        if (up.includes('ROOM') || up.includes('ALERT')) return 'ROOM';
        if (up.includes('INVOICE') || up.includes('CONTRACT') || up.includes('TICKET') || up.includes('SEPAY') || up.includes('MOMO')) {
            return 'INVOICE';
        }
        if (
            up.includes('USER') ||
            up.includes('LANDLORD') ||
            up.includes('LOGIN') ||
            up.includes('REGISTER') ||
            up.includes('PASSWORD') ||
            up.includes('GOOGLE') ||
            up.includes('OTP')
        ) {
            return 'USER';
        }
        return 'SYSTEM';
    }

    function getActionPillHtml(actionCode = '') {
        const safeCode = escapeHtml(actionCode);
        const grp = detectActionGroup(actionCode);
        if (grp === 'REPORT') {
            return `<span class="action-code-pill" style="background:rgba(239,68,68,0.14); color:#dc2626; border:1px solid rgba(239,68,68,0.35);"><i class="fa-solid fa-flag"></i> ${safeCode}</span>`;
        }
        if (grp === 'MOTEL') {
            return `<span class="action-code-pill motel"><i class="fa-solid fa-building"></i> ${safeCode}</span>`;
        }
        if (grp === 'ROOM') {
            return `<span class="action-code-pill room"><i class="fa-solid fa-door-open"></i> ${safeCode}</span>`;
        }
        if (grp === 'INVOICE') {
            return `<span class="action-code-pill invoice"><i class="fa-solid fa-file-invoice-dollar"></i> ${safeCode}</span>`;
        }
        if (grp === 'USER') {
            return `<span class="action-code-pill user"><i class="fa-solid fa-user-shield"></i> ${safeCode}</span>`;
        }
        return `<span class="action-code-pill system"><i class="fa-solid fa-server"></i> ${safeCode}</span>`;
    }

    /* ==========================================================================
       1. TẢI DỮ LIỆU BẢNG `auditlog` TỪ MYSQL (`api/audit_logs.php`)
       ========================================================================== */
    async function loadAuditLogsFromDatabase(isBackgroundPoll = false) {
        try {
            const res = await fetch(`${AUDIT_API_URL}?action=list`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success || !Array.isArray(data.logs)) {
                if (!isBackgroundPoll) {
                    showToast(data.message || 'Không thể tải dữ liệu nhật ký hệ thống.');
                }
                return;
            }

            if (headerPendingMotelCount) {
                headerPendingMotelCount.textContent = data.pendingMotels ?? 0;
            }

            const newSignature = JSON.stringify(data.logs);
            if (isBackgroundPoll && newSignature === lastLogsSignature) {
                return;
            }

            allLogsCache = data.logs;
            totalInDbCount = Number(data.totalInDb) || allLogsCache.length;
            lastLogsSignature = newSignature;

            renderAuditLogs();
        } catch (err) {
            if (!isBackgroundPoll) {
                showToast('Lỗi kết nối máy chủ khi tải nhật ký hệ thống.');
            }
        }
    }

    /* ==========================================================================
       2. RENDER SỐ LIỆU TÓM TẮT & BẢNG LƯU VẾT HỆ THỐNG
       ========================================================================== */
    function getFilteredLogs() {
        const kw = auditSearchInput ? auditSearchInput.value.trim().toLowerCase() : '';
        const cat = actionCategorySelect ? actionCategorySelect.value : 'all';

        return allLogsCache.filter(l => {
            const matchKw =
                !kw ||
                `${l.logID} ${l.userID ?? ''} ${l.actorName || ''} ${l.username || ''} ${l.action} ${l.ipAddress || ''} ${l.changeDetails || ''}`
                    .toLowerCase()
                    .includes(kw);
            const matchCat = cat === 'all' || detectActionGroup(l.action) === cat;
            return matchKw && matchCat;
        });
    }

    function buildReportActionBar(log) {
        const act = String(log.action || '').toUpperCase();
        const details = String(log.changeDetails || '');
        const btns = [];

        if (act === 'REPORT_REVIEW' || act === 'CREATE_MOTEL_REVIEW' || act === 'UPDATE_MOTEL_REVIEW' || act === 'SUBMIT_USER_REVIEW' || act === 'UPDATE_USER_REVIEW') {
            const mRev = details.match(/đánh giá\s*#(\d+)/i);
            if (mRev) {
                btns.push(
                    `<button type="button" class="btn-view-log" style="background:rgba(239,68,68,0.12); color:#dc2626; border-color:rgba(239,68,68,0.35);" data-del-review="${mRev[1]}"><i class="fa-solid fa-trash-can"></i> Gỡ bình luận #${mRev[1]}</button>`
                );
            }
            btns.push(
                `<a href="manage-users.html" class="btn-view-log" style="text-decoration:none;"><i class="fa-solid fa-user-lock"></i> Quản lý / Khóa TK</a>`
            );
        } else if (act === 'REPORT_MOTEL') {
            btns.push(
                `<a href="approve-motel.html" class="btn-view-log" style="text-decoration:none; background:rgba(245,158,11,0.14); color:#b45309; border-color:rgba(245,158,11,0.35);"><i class="fa-solid fa-building-circle-xmark"></i> Kiểm tra & Gỡ khu trọ</a>`
            );
            btns.push(
                `<a href="manage-users.html" class="btn-view-log" style="text-decoration:none;"><i class="fa-solid fa-user-lock"></i> Quản lý Chủ trọ</a>`
            );
        } else if (act === 'REVIEW_POLICY_VIOLATION') {
            btns.push(
                `<a href="manage-users.html" class="btn-view-log" style="text-decoration:none; background:rgba(239,68,68,0.12); color:#dc2626; border-color:rgba(239,68,68,0.35);"><i class="fa-solid fa-user-slash"></i> Xem & Khóa tài khoản vi phạm</a>`
            );
        }

        if (btns.length === 0) return '';
        return `<div style="display:flex; flex-wrap:wrap; gap:6px; margin-top:7px;">${btns.join('')}</div>`;
    }

    async function handleAdminDeleteReview(reviewID, btnEl) {
        if (!confirm(`Bạn chắc chắn muốn gỡ bỏ vĩnh viễn bình luận vi phạm #${reviewID} và gửi thông báo nhắc nhở cho người đăng?`)) {
            return;
        }
        if (btnEl) btnEl.disabled = true;
        try {
            const rawUser = localStorage.getItem('secondhome_user');
            const u = rawUser ? JSON.parse(rawUser) : null;
            const res = await fetch('../../../Backend/api/reviews.php?action=admin_delete_review', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    adminID: u ? u.userID : 1,
                    reviewID
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không thể gỡ bình luận lúc này.');
                return;
            }
            showToast(data.message);
            await loadAuditLogsFromDatabase(false);
        } catch (err) {
            showToast('Lỗi kết nối khi gỡ bình luận vi phạm.');
        } finally {
            if (btnEl) btnEl.disabled = false;
        }
    }

    function renderAuditLogs() {
        const motelRoomCount = allLogsCache.filter(l => ['MOTEL', 'ROOM'].includes(detectActionGroup(l.action))).length;
        const invoiceCount = allLogsCache.filter(l => detectActionGroup(l.action) === 'INVOICE').length;
        const userSecCount = allLogsCache.filter(l => detectActionGroup(l.action) === 'USER').length;

        if (statTotalLogs) statTotalLogs.textContent = totalInDbCount;
        if (statMotelRoomLogs) statMotelRoomLogs.textContent = motelRoomCount;
        if (statInvoiceContractLogs) statInvoiceContractLogs.textContent = invoiceCount;
        if (statUserSecurityLogs) statUserSecurityLogs.textContent = userSecCount;

        if (!auditTableBody) return;

        const filtered = getFilteredLogs();

        if (filtered.length === 0) {
            auditTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center; padding: 34px; color:var(--text-muted);">
                        ${
                            allLogsCache.length === 0
                                ? 'Hiện chưa có bản ghi lưu vết nào trong bảng <code>auditlog</code>.'
                                : 'Không tìm thấy bản ghi lưu vết nào khớp với từ khóa hoặc bộ lọc đang chọn.'
                        }
                    </td>
                </tr>
            `;
            return;
        }

        auditTableBody.innerHTML = filtered
            .map(log => {
                const actorDisplay = escapeHtml(log.actorName || `User #${log.userID ?? 'System'}`);
                return `
                    <tr>
                        <td><span class="log-id-code">#${log.logID}</span></td>
                        <td style="white-space:nowrap; color:var(--text-sub);">${escapeHtml(log.timestamp)}</td>
                        <td>
                            <div class="actor-cell">
                                <strong>${actorDisplay}</strong>
                                <small>userID: ${log.userID ?? 'NULL'}</small>
                            </div>
                        </td>
                        <td>${getActionPillHtml(log.action)}</td>
                        <td><span class="ip-tag">${escapeHtml(log.ipAddress || '127.0.0.1')}</span></td>
                        <td>
                            <div class="details-text">${escapeHtml(log.changeDetails || '—')}</div>
                            ${buildReportActionBar(log)}
                        </td>
                        <td style="text-align:right;">
                            <button type="button" class="btn-view-log" data-view-log="${log.logID}">
                                <i class="fa-solid fa-eye"></i> Xem
                            </button>
                        </td>
                    </tr>
                `;
            })
            .join('');

        auditTableBody.querySelectorAll('[data-view-log]').forEach(btn => {
            btn.addEventListener('click', () => {
                openLogDetailModal(Number(btn.dataset.viewLog));
            });
        });

        auditTableBody.querySelectorAll('[data-del-review]').forEach(btn => {
            btn.addEventListener('click', () => {
                handleAdminDeleteReview(Number(btn.dataset.delReview), btn);
            });
        });
    }

    function openLogDetailModal(logID) {
        const log = allLogsCache.find(item => item.logID === logID);
        if (!log || !auditDetailModal) return;

        modalLogTitle.textContent = `Bản ghi Lưu vết #${log.logID}`;
        modalLogTime.textContent = `Thời gian ghi nhận (timestamp): ${log.timestamp}`;
        modalLogActor.textContent = `${log.actorName || 'Hệ thống'} (userID: ${log.userID ?? 'NULL'})`;
        modalLogAction.textContent = log.action;
        modalLogIp.textContent = log.ipAddress || '127.0.0.1';
        modalLogDetailsPre.textContent = log.changeDetails || 'Không có dữ liệu chi tiết.';

        auditDetailModal.hidden = false;
    }

    if (closeAuditModalBtn) {
        closeAuditModalBtn.addEventListener('click', () => {
            auditDetailModal.hidden = true;
        });
    }

    if (auditDetailModal) {
        auditDetailModal.addEventListener('click', e => {
            if (e.target === auditDetailModal) {
                auditDetailModal.hidden = true;
            }
        });
    }

    /* ==========================================================================
       3. SỰ KIỆN LỌC, LÀM MỚI DỮ LIỆU & XUẤT FILE CSV THỰC TẾ
       ========================================================================== */
    [auditSearchInput, actionCategorySelect].forEach(el => {
        if (!el) return;
        el.addEventListener('input', renderAuditLogs);
        el.addEventListener('change', renderAuditLogs);
    });

    if (refreshAuditLogsBtn) {
        refreshAuditLogsBtn.addEventListener('click', () => {
            lastLogsSignature = '';
            loadAuditLogsFromDatabase(false);
            showToast('Đã làm mới nhật ký lưu vết từ cơ sở dữ liệu MySQL!');
        });
    }

    if (exportCsvLogsBtn) {
        exportCsvLogsBtn.addEventListener('click', () => {
            const logsToExport = getFilteredLogs();
            if (logsToExport.length === 0) {
                showToast('Không có bản ghi nào khớp bộ lọc để xuất file CSV!');
                return;
            }

            const header = ['logID', 'timestamp', 'userID', 'actorName', 'action', 'ipAddress', 'changeDetails'];
            const rows = logsToExport.map(l => [
                l.logID,
                `"${String(l.timestamp || '').replace(/"/g, '""')}"`,
                l.userID ?? '',
                `"${String(l.actorName || '').replace(/"/g, '""')}"`,
                `"${String(l.action || '').replace(/"/g, '""')}"`,
                `"${String(l.ipAddress || '127.0.0.1').replace(/"/g, '""')}"`,
                `"${String(l.changeDetails || '').replace(/"/g, '""')}"`
            ]);

            const csvContent = '\uFEFF' + [header.join(','), ...rows.map(r => r.join(','))].join('\n');
            const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `secondhome_auditlog_${new Date().toISOString().slice(0, 10)}.csv`;
            a.click();
            URL.revokeObjectURL(url);
            showToast(`Đã xuất ${logsToExport.length} bản ghi nhật ký ra file CSV!`);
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
        }, 3300);
    }

    // Khởi chạy lần đầu & tự động đồng bộ ngầm mỗi 5 giây
    loadAuditLogsFromDatabase(false);
    setInterval(() => {
        if (!document.hidden && (!auditDetailModal || auditDetailModal.hidden)) {
            loadAuditLogsFromDatabase(true);
        }
    }, 5000);
});
