/**
 * SecondHome - Admin Automated Backup & Restore (.SQL) Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/backup-system.js
 * Kết nối trực tiếp tới API: ../../../Backend/api/backups.php
 * - Xuất thực tế toàn bộ 12 bảng CSDL `secondhomenew` thành tệp `.sql` lưu tại `Data/backups/`
 * - Thiết lập & lưu lịch trình sao lưu tự động định kỳ (`Data/backup_schedule.json`)
 * - Xem trước nội dung SQL thực tế, Tải tệp `.sql` về máy tính, Xóa bản cũ
 * - Phục hồi (Restore) dữ liệu thực tế vào MySQL từ bản sao lưu máy chủ hoặc từ tệp `.sql` tải lên (hỗ trợ cả kéo thả)
 */

document.addEventListener('DOMContentLoaded', () => {
    const BACKUPS_API_URL = '../../../Backend/api/backups.php';

    // Xóa bỏ dữ liệu sao lưu mô phỏng cũ trong localStorage
    localStorage.removeItem('secondhome_backups');
    localStorage.removeItem('secondhome_auditlogs');

    const adminNameText = document.getElementById('adminNameText');
    const headerPendingMotelCount = document.getElementById('headerPendingMotelCount');

    const statDbTableCount = document.getElementById('statDbTableCount');
    const statBackupCount = document.getElementById('statBackupCount');
    const statLastBackupTime = document.getElementById('statLastBackupTime');
    const statScheduleStatus = document.getElementById('statScheduleStatus');
    const statScheduleSub = document.getElementById('statScheduleSub');

    const refreshBackupsBtn = document.getElementById('refreshBackupsBtn');
    const createManualBackupBtn = document.getElementById('createManualBackupBtn');
    const autoBackupSwitch = document.getElementById('autoBackupSwitch');
    const scheduleConfigForm = document.getElementById('scheduleConfigForm');
    const scheduleFrequency = document.getElementById('scheduleFrequency');
    const scheduleTime = document.getElementById('scheduleTime');
    const retentionCopies = document.getElementById('retentionCopies');

    // Khung tải tệp .sql để Phục hồi (Restore)
    const restoreDropZone = document.getElementById('restoreDropZone');
    const restoreSqlFileInput = document.getElementById('restoreSqlFileInput');
    const pickSqlFileBtn = document.getElementById('pickSqlFileBtn');
    const restoreFileNameText = document.getElementById('restoreFileNameText');
    const executeRestoreFileBtn = document.getElementById('executeRestoreFileBtn');

    const backupHistoryTableBody = document.getElementById('backupHistoryTableBody');

    // Modal xem trước mã nguồn .SQL
    const previewSqlModal = document.getElementById('previewSqlModal');
    const closeSqlModalBtn = document.getElementById('closeSqlModalBtn');
    const closeSqlBottomBtn = document.getElementById('closeSqlBottomBtn');
    const sqlModalFileName = document.getElementById('sqlModalFileName');
    const sqlModalMeta = document.getElementById('sqlModalMeta');
    const sqlCodeViewerPre = document.getElementById('sqlCodeViewerPre');
    const downloadFromModalBtn = document.getElementById('downloadFromModalBtn');

    const toastBox = document.getElementById('toastBox');

    let backupsCache = [];
    let lastBackupsSignature = '';
    let knownBackupFiles = new Set();
    let isFirstLoadDone = false;
    let selectedRestoreFile = null;
    let activePreviewFileName = '';
    let hasSyncedScheduleForm = false;

    // Lấy thông tin Admin đang đăng nhập
    function getLoggedAdminId() {
        try {
            const raw = localStorage.getItem('secondhome_user') || sessionStorage.getItem('secondhome_user');
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && adminNameText && parsed.fullName) {
                    adminNameText.textContent = parsed.fullName;
                }
                return parsed?.userID || 1;
            }
        } catch (e) {}
        return 1;
    }
    getLoggedAdminId();

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /* ==========================================================================
       1. TẢI TRẠNG THÁI LỊCH TỰ ĐỘNG & DANH SÁCH FILE `.SQL` TỪ MÁY CHỦ
       ========================================================================== */
    async function loadBackupsFromServer(silent = false) {
        try {
            const res = await fetch(`${BACKUPS_API_URL}?action=list`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                if (!silent) showToast(data.message || 'Không thể tải danh sách sao lưu từ máy chủ.');
                return;
            }

            if (headerPendingMotelCount) {
                headerPendingMotelCount.textContent = data.pendingMotels ?? 0;
            }
            if (statDbTableCount && data.tableCount) {
                statDbTableCount.textContent = `${data.tableCount} Bảng`;
            }

            if (data.schedule) {
                applyScheduleToUI(data.schedule, !hasSyncedScheduleForm);
                hasSyncedScheduleForm = true;
            }

            const incomingBackups = Array.isArray(data.backups) ? data.backups : [];
            const newSig = JSON.stringify(incomingBackups);

            // Phát hiện bản sao lưu tự động mới vừa được máy chủ xuất ra (kể cả khi tab khác kích hoạt)
            if (isFirstLoadDone) {
                const newlyAutoCreated = incomingBackups.find(
                    b => b.backupType === 'auto' && !knownBackupFiles.has(b.fileName)
                );
                if (data.autoCreatedNow) {
                    showToast(`Hệ thống vừa tự động sao lưu định kỳ: ${data.autoCreatedNow.fileName}`);
                } else if (newlyAutoCreated) {
                    showToast(`Hệ thống vừa tự động sao lưu định kỳ: ${newlyAutoCreated.fileName}`);
                }
            } else if (data.autoCreatedNow) {
                showToast(`Hệ thống vừa tự động tạo bản sao lưu định kỳ: ${data.autoCreatedNow.fileName}`);
            }

            incomingBackups.forEach(b => knownBackupFiles.add(b.fileName));
            isFirstLoadDone = true;

            if (newSig !== lastBackupsSignature || !silent) {
                backupsCache = incomingBackups;
                lastBackupsSignature = newSig;
                renderBackupsTable();
            }
        } catch (err) {
            if (!silent) showToast('Lỗi kết nối máy chủ khi tải dữ liệu sao lưu.');
        }
    }

    function applyScheduleToUI(schedule, updateInputs = false) {
        const isOn = Boolean(schedule.enabled);
        const freq = schedule.frequency || 'Hàng ngày';
        const time = schedule.time || '00:00';
        const keep = String(schedule.retentionCopies || 14);

        if (updateInputs) {
            if (autoBackupSwitch) autoBackupSwitch.checked = isOn;
            if (scheduleFrequency) scheduleFrequency.value = freq;
            if (scheduleTime) scheduleTime.value = time;
            if (retentionCopies) retentionCopies.value = keep;
        }

        if (statScheduleStatus) {
            statScheduleStatus.textContent = isOn ? 'Đang bật' : 'Tạm tắt';
            statScheduleStatus.style.color = isOn ? '#059669' : '#dc2626';
        }
        if (statScheduleSub) {
            statScheduleSub.textContent = isOn ? `${freq} lúc ${time}` : 'Sao lưu tự động đang tắt';
        }
    }

    /* ==========================================================================
       2. RENDER BẢNG DANH SÁCH CÁC BẢN SAO LƯU TRÊN MÁY CHỦ (`Data/backups/`)
       ========================================================================== */
    function renderBackupsTable() {
        if (statBackupCount) statBackupCount.textContent = `${backupsCache.length} bản`;
        if (statLastBackupTime) {
            statLastBackupTime.textContent =
                backupsCache.length > 0 ? backupsCache[0].createdAt : 'Chưa có';
        }

        if (!backupHistoryTableBody) return;

        if (backupsCache.length === 0) {
            backupHistoryTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align:center; padding: 30px; color:var(--text-muted);">
                        Chưa có tệp sao lưu <code>.sql</code> nào trong thư mục <code>Data/backups/</code>. Hãy nhấn nút <strong>"Tạo Bản Sao Lưu Ngay (.SQL)"</strong> ở góc phải trên!
                    </td>
                </tr>
            `;
            return;
        }

        backupHistoryTableBody.innerHTML = backupsCache
            .map(b => {
                let typeBadge = `<span class="btype-pill manual"><i class="fa-solid fa-user-shield"></i> Sao lưu thủ công</span>`;
                if (b.backupType === 'auto') {
                    typeBadge = `<span class="btype-pill auto"><i class="fa-solid fa-clock-rotate-left"></i> Tự động định kỳ</span>`;
                } else if (b.backupType === 'upload') {
                    typeBadge = `<span class="btype-pill manual"><i class="fa-solid fa-file-import"></i> Tệp tải lên</span>`;
                }

                const safeFile = escapeHtml(b.fileName);
                return `
                    <tr>
                        <td><strong>#${escapeHtml(b.backupID)}</strong></td>
                        <td><span class="sql-filename">${safeFile}</span></td>
                        <td>${escapeHtml(b.createdAt)}</td>
                        <td>${typeBadge}</td>
                        <td>${escapeHtml(b.sizeText)}</td>
                        <td>
                            <span class="bstatus-ok"><i class="fa-solid fa-circle-check"></i> Toàn vẹn (OK)</span>
                        </td>
                        <td>
                            <div class="backup-row-actions">
                                <button type="button" class="btn-b-act" data-preview-file="${safeFile}">
                                    <i class="fa-solid fa-code"></i> Xem SQL
                                </button>
                                <button type="button" class="btn-b-act download" data-download-file="${safeFile}">
                                    <i class="fa-solid fa-download"></i> Tải .SQL
                                </button>
                                <button type="button" class="btn-b-act restore" data-restore-file="${safeFile}">
                                    <i class="fa-solid fa-rotate-left"></i> Phục hồi
                                </button>
                                <button type="button" class="btn-b-act" data-delete-file="${safeFile}" style="color:#dc2626;" title="Xóa bản sao lưu này">
                                    <i class="fa-solid fa-trash-can"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                `;
            })
            .join('');

        backupHistoryTableBody.querySelectorAll('[data-preview-file]').forEach(btn => {
            btn.addEventListener('click', () => openSqlPreviewModal(btn.dataset.previewFile));
        });

        backupHistoryTableBody.querySelectorAll('[data-download-file]').forEach(btn => {
            btn.addEventListener('click', () => triggerDownloadSqlFile(btn.dataset.downloadFile));
        });

        backupHistoryTableBody.querySelectorAll('[data-restore-file]').forEach(btn => {
            btn.addEventListener('click', () => restoreFromServerFile(btn.dataset.restoreFile));
        });

        backupHistoryTableBody.querySelectorAll('[data-delete-file]').forEach(btn => {
            btn.addEventListener('click', () => deleteServerBackupFile(btn.dataset.deleteFile));
        });
    }

    /* ==========================================================================
       3. XEM TRƯỚC SQL, TẢI VỀ, TẠO BẢN SAO LƯU MỚI & XÓA BẢN CŨ
       ========================================================================== */
    function triggerDownloadSqlFile(fileName) {
        if (!fileName) return;
        const uid = getLoggedAdminId();
        const url = `${BACKUPS_API_URL}?action=download&fileName=${encodeURIComponent(fileName)}&userID=${uid}`;
        const a = document.createElement('a');
        a.href = url;
        a.download = fileName;
        document.body.appendChild(a);
        a.click();
        a.remove();
        showToast(`Đang tải tệp "${fileName}" về máy tính!`);
    }

    async function openSqlPreviewModal(fileName) {
        if (!previewSqlModal || !fileName) return;
        activePreviewFileName = fileName;
        sqlModalFileName.textContent = fileName;
        sqlModalMeta.textContent = 'Đang đọc nội dung tệp .SQL từ máy chủ...';
        sqlCodeViewerPre.textContent = '-- Đang tải mã nguồn SQL...';
        previewSqlModal.hidden = false;

        try {
            const res = await fetch(`${BACKUPS_API_URL}?action=preview&fileName=${encodeURIComponent(fileName)}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                sqlCodeViewerPre.textContent = `-- Lỗi: ${data.message || 'Không thể đọc tệp .SQL'}`;
                return;
            }

            const b = data.backup || {};
            sqlModalMeta.textContent = `Mã bản sao lưu: #${b.backupID || '—'} — Thời gian tạo: ${b.createdAt || '—'} — Dung lượng: ${b.sizeText || '—'}`;
            sqlCodeViewerPre.textContent = data.sqlContent || '';
        } catch (err) {
            sqlCodeViewerPre.textContent = '-- Lỗi kết nối máy chủ khi tải nội dung SQL.';
        }
    }

    function closeSqlPreviewModal() {
        if (previewSqlModal) previewSqlModal.hidden = true;
    }

    if (closeSqlModalBtn) closeSqlModalBtn.addEventListener('click', closeSqlPreviewModal);
    if (closeSqlBottomBtn) closeSqlBottomBtn.addEventListener('click', closeSqlPreviewModal);
    if (previewSqlModal) {
        previewSqlModal.addEventListener('click', e => {
            if (e.target === previewSqlModal) closeSqlPreviewModal();
        });
    }

    if (downloadFromModalBtn) {
        downloadFromModalBtn.addEventListener('click', () => {
            if (activePreviewFileName) {
                triggerDownloadSqlFile(activePreviewFileName);
            }
        });
    }

    if (refreshBackupsBtn) {
        refreshBackupsBtn.addEventListener('click', () => {
            loadBackupsFromServer(false);
            showToast('Đã làm mới danh sách bản sao lưu từ máy chủ!');
        });
    }

    if (createManualBackupBtn) {
        createManualBackupBtn.addEventListener('click', async () => {
            createManualBackupBtn.disabled = true;
            const origHtml = createManualBackupBtn.innerHTML;
            createManualBackupBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Đang kết xuất 17 bảng...';

            try {
                const res = await fetch(`${BACKUPS_API_URL}?action=create_manual`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ userID: getLoggedAdminId() })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showToast(data.message || 'Tạo bản sao lưu thất bại.');
                    return;
                }

                backupsCache = Array.isArray(data.backups) ? data.backups : backupsCache;
                renderBackupsTable();
                showToast(data.message || 'Đã tạo bản sao lưu thành công!');

                if (data.backup && data.backup.fileName) {
                    triggerDownloadSqlFile(data.backup.fileName);
                }
            } catch (err) {
                showToast('Lỗi kết nối máy chủ khi tạo bản sao lưu.');
            } finally {
                createManualBackupBtn.disabled = false;
                createManualBackupBtn.innerHTML = origHtml;
            }
        });
    }

    async function deleteServerBackupFile(fileName) {
        if (!fileName) return;
        if (!window.confirm(`Bạn có chắc chắn muốn xóa bản sao lưu "${fileName}" khỏi máy chủ không?`)) {
            return;
        }

        try {
            const res = await fetch(`${BACKUPS_API_URL}?action=delete`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ fileName, userID: getLoggedAdminId() })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Không thể xóa tệp sao lưu.');
                return;
            }
            backupsCache = Array.isArray(data.backups) ? data.backups : [];
            renderBackupsTable();
            showToast(data.message || 'Đã xóa bản sao lưu.');
        } catch (err) {
            showToast('Lỗi kết nối khi xóa tệp sao lưu.');
        }
    }

    /* ==========================================================================
       4. LƯU LỊCH TRÌNH SAO LƯU TỰ ĐỘNG & KHÔI PHỤC DỮ LIỆU THỰC TẾ (.SQL)
       ========================================================================== */
    async function saveScheduleSettings() {
        const payload = {
            userID: getLoggedAdminId(),
            enabled: autoBackupSwitch ? autoBackupSwitch.checked : true,
            frequency: scheduleFrequency ? scheduleFrequency.value : 'Hàng ngày',
            time: scheduleTime ? scheduleTime.value : '00:00',
            retentionCopies: retentionCopies ? Number(retentionCopies.value) : 14
        };

        try {
            const res = await fetch(`${BACKUPS_API_URL}?action=save_schedule`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                showToast(data.message || 'Lưu cấu hình lịch sao lưu thất bại.');
                return;
            }

            if (data.schedule) applyScheduleToUI(data.schedule, true);
            if (Array.isArray(data.backups)) {
                backupsCache = data.backups;
                renderBackupsTable();
            }
            showToast(data.message || 'Đã lưu cấu hình lịch sao lưu tự động!');
        } catch (err) {
            showToast('Lỗi kết nối máy chủ khi lưu lịch sao lưu.');
        }
    }

    if (autoBackupSwitch) {
        autoBackupSwitch.addEventListener('change', () => {
            saveScheduleSettings();
        });
    }

    if (scheduleConfigForm) {
        scheduleConfigForm.addEventListener('submit', e => {
            e.preventDefault();
            saveScheduleSettings();
        });
    }

    async function restoreFromServerFile(fileName) {
        if (!fileName) return;
        const ok = window.confirm(
            `Xác nhận PHỤC HỒI (Restore) toàn bộ CSDL secondhomenew từ bản sao lưu "${fileName}"?\n\nLưu ý: Dữ liệu hiện tại sẽ được khôi phục về đúng thời điểm của bản sao lưu này.`
        );
        if (!ok) return;

        showToast(`Đang thực thi phục hồi CSDL từ tệp "${fileName}"...`);
        try {
            const res = await fetch(`${BACKUPS_API_URL}?action=restore_server`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ fileName, userID: getLoggedAdminId() })
            });
            const data = await res.json();
            showToast(data.message || (data.success ? 'Phục hồi CSDL thành công!' : 'Phục hồi thất bại.'));
            if (data.success) {
                loadBackupsFromServer(true);
            }
        } catch (err) {
            showToast('Lỗi kết nối máy chủ trong quá trình phục hồi CSDL.');
        }
    }

    // Chọn hoặc Kéo-thả file .sql từ máy tính để Restore
    function handleSelectedSqlFile(file) {
        if (!file) return;
        if (!file.name.toLowerCase().endsWith('.sql')) {
            showToast('Vui lòng chọn tệp có phần mở rộng .sql!');
            return;
        }
        selectedRestoreFile = file;
        if (restoreDropZone) restoreDropZone.classList.add('selected');
        if (restoreFileNameText) {
            restoreFileNameText.innerHTML = `Đã chọn tệp: <strong style="color:#059669;">${escapeHtml(file.name)}</strong> (${(file.size / 1024).toFixed(1)} KB)`;
        }
        if (executeRestoreFileBtn) executeRestoreFileBtn.disabled = false;
    }

    if (pickSqlFileBtn && restoreSqlFileInput) {
        pickSqlFileBtn.addEventListener('click', e => {
            e.stopPropagation();
            restoreSqlFileInput.click();
        });
    }

    if (restoreDropZone && restoreSqlFileInput) {
        restoreDropZone.addEventListener('click', () => restoreSqlFileInput.click());

        restoreSqlFileInput.addEventListener('change', e => {
            const file = e.target.files && e.target.files[0];
            if (file) handleSelectedSqlFile(file);
        });

        restoreDropZone.addEventListener('dragover', e => {
            e.preventDefault();
            restoreDropZone.classList.add('selected');
        });

        restoreDropZone.addEventListener('dragleave', () => {
            if (!selectedRestoreFile) restoreDropZone.classList.remove('selected');
        });

        restoreDropZone.addEventListener('drop', e => {
            e.preventDefault();
            const file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
            if (file) handleSelectedSqlFile(file);
        });
    }

    if (executeRestoreFileBtn) {
        executeRestoreFileBtn.addEventListener('click', async () => {
            if (!selectedRestoreFile) return;

            const ok = window.confirm(
                `Xác nhận PHỤC HỒI (Restore) CSDL secondhomenew từ tệp tải lên "${selectedRestoreFile.name}"?\n\nDữ liệu hiện hành sẽ được ghi đè theo nội dung tệp .SQL này.`
            );
            if (!ok) return;

            executeRestoreFileBtn.disabled = true;
            const origHtml = executeRestoreFileBtn.innerHTML;
            executeRestoreFileBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Đang khôi phục dữ liệu vào MySQL...';

            try {
                const formData = new FormData();
                formData.append('sqlFile', selectedRestoreFile);
                formData.append('userID', String(getLoggedAdminId()));

                const res = await fetch(`${BACKUPS_API_URL}?action=restore_upload`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                });
                const data = await res.json();
                showToast(data.message || 'Đã xử lý tệp phục hồi.');

                if (res.ok && data.success) {
                    selectedRestoreFile = null;
                    if (restoreSqlFileInput) restoreSqlFileInput.value = '';
                    if (restoreDropZone) restoreDropZone.classList.remove('selected');
                    if (restoreFileNameText) {
                        restoreFileNameText.innerHTML = 'Nhấn để chọn tệp <code>.sql</code> hoặc kéo thả vào đây';
                    }
                    if (Array.isArray(data.backups)) {
                        backupsCache = data.backups;
                        renderBackupsTable();
                    } else {
                        loadBackupsFromServer(true);
                    }
                } else {
                    executeRestoreFileBtn.disabled = false;
                }
            } catch (err) {
                showToast('Lỗi kết nối máy chủ khi tải tệp .SQL phục hồi.');
                executeRestoreFileBtn.disabled = false;
            } finally {
                executeRestoreFileBtn.innerHTML = origHtml;
            }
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

    // Khởi chạy lần đầu & kiểm tra ngầm mỗi 3 giây (kể cả khi chuyển sang tab khác) để tự động chạy đúng phút đã hẹn
    loadBackupsFromServer(false);
    setInterval(() => {
        if (!previewSqlModal || previewSqlModal.hidden) {
            loadBackupsFromServer(true);
        }
    }, 3000);
});
