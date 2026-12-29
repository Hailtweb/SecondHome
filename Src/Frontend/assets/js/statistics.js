/**
 * SecondHome - Admin Statistics & Overview Report Logic (Connected to PHP/MySQL Backend)
 * File: Src/Frontend/assets/js/statistics.js
 * Kết nối trực tiếp tới API: ../../../Backend/api/statistics.php
 * - Hỗ trợ lọc động theo Từng Tháng (01-12), Từng Quý (Q1-Q4), Từng Năm hoặc Toàn thời gian
 * - Tự động lấy Năm & Tháng thực tế của hệ thống (sang năm mới tự động cập nhật, không cố định năm)
 * - Tự động đồng bộ ngầm mỗi 5 giây mà không cần tải lại trang
 */

document.addEventListener('DOMContentLoaded', () => {
    const STATS_API_URL = '../../../Backend/api/statistics.php';

    // Xóa bỏ toàn bộ các khóa dữ liệu mô phỏng FE cũ trong localStorage
    [
        'secondhome_motels',
        'secondhome_rooms',
        'secondhome_invoices',
        'secondhome_contracts',
        'secondhome_tickets',
        'secondhome_reviews',
        'secondhome_users',
        'secondhome_search_alert'
    ].forEach(k => localStorage.removeItem(k));

    const adminNameText = document.getElementById('adminNameText');
    const headerPendingMotelCount = document.getElementById('headerPendingMotelCount');

    // Bộ chọn Kỳ báo cáo động (Chế độ / Tháng / Quý / Năm)
    const periodModeSelect = document.getElementById('periodModeSelect');
    const monthPickerBox = document.getElementById('monthPickerBox');
    const quarterPickerBox = document.getElementById('quarterPickerBox');
    const yearPickerBox = document.getElementById('yearPickerBox');
    const periodMonthSelect = document.getElementById('periodMonthSelect');
    const periodQuarterSelect = document.getElementById('periodQuarterSelect');
    const periodYearSelect = document.getElementById('periodYearSelect');

    const refreshStatsBtn = document.getElementById('refreshStatsBtn');
    const exportReportBtn = document.getElementById('exportReportBtn');

    // KPI Elements
    const kpiTotalUsers = document.getElementById('kpiTotalUsers');
    const kpiLandlordCount = document.getElementById('kpiLandlordCount');
    const kpiTenantCount = document.getElementById('kpiTenantCount');
    const kpiPendingUsers = document.getElementById('kpiPendingUsers');

    const kpiRentedRooms = document.getElementById('kpiRentedRooms');
    const kpiTotalRooms = document.getElementById('kpiTotalRooms');
    const kpiAvailableRooms = document.getElementById('kpiAvailableRooms');
    const kpiMaintenanceRooms = document.getElementById('kpiMaintenanceRooms');

    const kpiOccupancyRate = document.getElementById('kpiOccupancyRate');
    const kpiOccupancyBar = document.getElementById('kpiOccupancyBar');

    const kpiInvoicePeriodLabel = document.getElementById('kpiInvoicePeriodLabel');
    const kpiMonthlyInvoices = document.getElementById('kpiMonthlyInvoices');
    const kpiPaidInvoices = document.getElementById('kpiPaidInvoices');
    const kpiUnpaidInvoices = document.getElementById('kpiUnpaidInvoices');

    // Legend & Secondary metrics
    const growthChartTag = document.getElementById('growthChartTag');
    const legRented = document.getElementById('legRented');
    const legAvailable = document.getElementById('legAvailable');
    const legMaintenance = document.getElementById('legMaintenance');
    const totalRevenueValue = document.getElementById('totalRevenueValue');

    // Report Table & Operational Metrics
    const motelTableCount = document.getElementById('motelTableCount');
    const reportMotelTableBody = document.getElementById('reportMotelTableBody');
    const opContractCount = document.getElementById('opContractCount');
    const opTicketCount = document.getElementById('opTicketCount');
    const opAvgRating = document.getElementById('opAvgRating');
    const opSearchAlertCount = document.getElementById('opSearchAlertCount');

    const toastBox = document.getElementById('toastBox');

    const nowDate = new Date();
    let systemYear = nowDate.getFullYear();
    let systemMonth = nowDate.getMonth() + 1;
    let systemQuarter = Math.ceil(systemMonth / 3);
    let knownYearsSig = '';
    let lastStatsSignature = '';

    // Chart.js instances
    let growthChart = null;
    let occupancyChart = null;
    let revenueChart = null;
    let motelStatusChart = null;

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

    function formatVND(num) {
        return Number(num || 0).toLocaleString('vi-VN') + ' đ';
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /* ==========================================================================
       1. KHỞI TẠO ĐỘNG CÁC Ô CHỌN THÁNG / QUÝ / NĂM THEO THỜI GIAN THỰC
       ========================================================================== */
    function initDefaultPeriodControls() {
        if (periodMonthSelect) {
            const items = [];
            for (let m = 1; m <= 12; m++) {
                const pad = String(m).padStart(2, '0');
                items.push(`<option value="${m}" ${m === systemMonth ? 'selected' : ''}>Tháng ${pad}</option>`);
            }
            periodMonthSelect.innerHTML = items.join('');
        }

        if (periodQuarterSelect) {
            periodQuarterSelect.value = String(systemQuarter);
        }

        if (periodYearSelect) {
            periodYearSelect.value = String(systemYear);
        }
    }

    function syncPickerVisibility() {
        const mode = periodModeSelect ? periodModeSelect.value : 'month';
        if (monthPickerBox) monthPickerBox.hidden = mode !== 'month';
        if (quarterPickerBox) quarterPickerBox.hidden = mode !== 'quarter';
        if (yearPickerBox) yearPickerBox.hidden = mode === 'all';
    }

    // Mặc định tự động mở đúng Tháng / Quý / Năm hiện tại của đồng hồ hệ thống
    initDefaultPeriodControls();
    syncPickerVisibility();

    /* ==========================================================================
       2. TẢI DỮ LIỆU THỐNG KÊ THỰC TẾ TỪ MYSQL (`api/statistics.php`)
       ========================================================================== */
    async function loadStatisticsFromDatabase(isBackgroundPoll = false) {
        const mode = periodModeSelect ? periodModeSelect.value : 'month';
        const rawYr = periodYearSelect ? parseInt(periodYearSelect.value, 10) : systemYear;
        const year = !isNaN(rawYr) && rawYr >= 2000 && rawYr <= 2100 ? rawYr : systemYear;
        const month = periodMonthSelect ? periodMonthSelect.value : systemMonth;
        const quarter = periodQuarterSelect ? periodQuarterSelect.value : systemQuarter;

        const params = new URLSearchParams({
            action: 'overview',
            mode,
            year: String(year),
            month: String(month),
            quarter: String(quarter)
        });

        try {
            const res = await fetch(`${STATS_API_URL}?${params.toString()}`, {
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success || !data.stats) {
                if (!isBackgroundPoll) {
                    showToast(data.message || 'Không thể tải dữ liệu thống kê từ CSDL.');
                }
                return;
            }

            const newSignature = JSON.stringify(data.stats) + '|' + JSON.stringify(data.filter);
            if (isBackgroundPoll && newSignature === lastStatsSignature) {
                return;
            }
            lastStatsSignature = newSignature;

            renderDashboard(data.stats);
        } catch (err) {
            if (!isBackgroundPoll) {
                showToast('Lỗi kết nối máy chủ khi tải số liệu thống kê.');
            }
        }
    }

    /* ==========================================================================
       3. CẬP NHẬT GIAO DIỆN KPI, BẢNG BÁO CÁO & 4 BIỂU ĐỒ CHART.JS
       ========================================================================== */
    function renderDashboard(stats) {
        if (headerPendingMotelCount) {
            headerPendingMotelCount.textContent = stats.pendingMotels ?? 0;
        }

        if (kpiInvoicePeriodLabel && stats.invoiceKpiLabel) {
            kpiInvoicePeriodLabel.textContent = stats.invoiceKpiLabel;
        }
        if (growthChartTag && stats.chartRangeTag) {
            growthChartTag.textContent = stats.chartRangeTag;
        }

        // 1. Cập nhật 4 thẻ KPI
        if (kpiTotalUsers) kpiTotalUsers.textContent = stats.totalUsers ?? 0;
        if (kpiLandlordCount) kpiLandlordCount.textContent = stats.landlordCount ?? 0;
        if (kpiTenantCount) kpiTenantCount.textContent = stats.tenantCount ?? 0;
        if (kpiPendingUsers) kpiPendingUsers.textContent = stats.pendingUsers ?? 0;

        if (kpiRentedRooms) kpiRentedRooms.textContent = stats.rentedRooms ?? 0;
        if (kpiTotalRooms) kpiTotalRooms.textContent = stats.totalRooms ?? 0;
        if (kpiAvailableRooms) kpiAvailableRooms.textContent = stats.availableRooms ?? 0;
        if (kpiMaintenanceRooms) kpiMaintenanceRooms.textContent = stats.maintenanceRooms ?? 0;

        const occRate = Number(stats.occupancyRate) || 0;
        if (kpiOccupancyRate) kpiOccupancyRate.textContent = `${occRate}%`;
        if (kpiOccupancyBar) kpiOccupancyBar.style.width = `${Math.min(100, occRate)}%`;

        if (kpiMonthlyInvoices) {
            kpiMonthlyInvoices.innerHTML = `${stats.monthlyInvoices ?? 0} <small>hóa đơn</small>`;
        }
        if (kpiPaidInvoices) kpiPaidInvoices.textContent = stats.paidInvoices ?? 0;
        if (kpiUnpaidInvoices) kpiUnpaidInvoices.textContent = stats.unpaidInvoices ?? 0;

        if (legRented) legRented.textContent = stats.rentedRooms ?? 0;
        if (legAvailable) legAvailable.textContent = stats.availableRooms ?? 0;
        if (legMaintenance) legMaintenance.textContent = stats.maintenanceRooms ?? 0;
        if (totalRevenueValue) totalRevenueValue.textContent = formatVND(stats.paidAmount);

        // 2. Cập nhật chỉ số vận hành phụ trợ
        if (opContractCount) {
            opContractCount.textContent = `${stats.contractCount ?? 0} / ${stats.totalContracts ?? 0}`;
        }
        if (opTicketCount) {
            opTicketCount.textContent = `${stats.ticketCount ?? 0} / ${stats.totalTickets ?? 0}`;
        }
        if (opAvgRating) {
            opAvgRating.textContent = `${stats.avgRating || '0.0'} ★`;
        }
        if (opSearchAlertCount) {
            opSearchAlertCount.textContent = stats.searchAlertCount ?? 0;
        }

        // 3. Render bảng Khu trọ
        renderMotelReportTable(stats.motels || []);

        // 4. Vẽ / Cập nhật 4 biểu đồ Chart.js
        renderCharts(stats);
    }

    function renderMotelReportTable(motels) {
        if (!reportMotelTableBody) return;
        if (motelTableCount) motelTableCount.textContent = `${motels.length} khu trọ`;

        if (motels.length === 0) {
            reportMotelTableBody.innerHTML = `
                <tr>
                    <td colspan="6" style="text-align:center; padding: 28px; color:var(--text-muted);">
                        Hiện chưa có khu trọ nào được đăng tải trong cơ sở dữ liệu.
                    </td>
                </tr>
            `;
            return;
        }

        reportMotelTableBody.innerHTML = motels
            .map(m => {
                let badgeHtml = `<span class="tbl-badge pending"><i class="fa-solid fa-hourglass-half"></i> Chờ duyệt</span>`;
                if (m.approvalStatus === 'approved') {
                    badgeHtml = `<span class="tbl-badge approved"><i class="fa-solid fa-check"></i> Đã duyệt</span>`;
                } else if (m.approvalStatus === 'rejected') {
                    badgeHtml = `<span class="tbl-badge rejected"><i class="fa-solid fa-xmark"></i> Từ chối</span>`;
                }

                return `
                    <tr>
                        <td><strong>#${m.motelID}</strong></td>
                        <td>
                            <strong>${escapeHtml(m.motelName)}</strong>
                            <div style="font-size:0.75rem; color:var(--text-muted);">Chủ trọ: ${escapeHtml(m.landlordName || '—')} · ${m.roomCount || 0} phòng</div>
                        </td>
                        <td>${escapeHtml(m.address)}</td>
                        <td>${escapeHtml(m.priceRange || 'Thỏa thuận')}</td>
                        <td>${m.imgCount || 0} ảnh, ${m.vidCount || 0} video</td>
                        <td>${badgeHtml}</td>
                    </tr>
                `;
            })
            .join('');
    }

    /* ==========================================================================
       4. KHỞI TẠO & CẬP NHẬT 4 BIỂU ĐỒ TRỰC QUAN (CHART.JS)
       ========================================================================== */
    let lastRenderedStats = null;

    function renderCharts(stats) {
        if (typeof Chart === 'undefined') return;
        lastRenderedStats = stats;

        const isNight =
            document.body.classList.contains('cozy-night-mode') ||
            localStorage.getItem('secondhome_night_mode') === '1';
        const textColor = isNight ? '#E3FAFC' : '#334155';
        const gridColor = isNight ? 'rgba(188, 254, 254, 0.16)' : 'rgba(148, 163, 184, 0.24)';

        // Biểu đồ 1: Line & Bar kết hợp - Người dùng mới & Giao dịch hóa đơn
        const growthCtx = document.getElementById('growthChartCanvas');
        if (growthCtx) {
            if (growthChart) growthChart.destroy();
            growthChart = new Chart(growthCtx, {
                type: 'bar',
                data: {
                    labels: [...(stats.monthlyLabels || [])],
                    datasets: [
                        {
                            type: 'line',
                            label: 'Người dùng mới ghi nhận (user)',
                            data: [...(stats.newUsersSeries || [])],
                            borderColor: isNight ? '#60a5fa' : '#2563eb',
                            backgroundColor: isNight ? 'rgba(96, 165, 250, 0.18)' : 'rgba(37, 99, 235, 0.12)',
                            borderWidth: 3,
                            pointBackgroundColor: isNight ? '#60a5fa' : '#2563eb',
                            pointRadius: 4,
                            tension: 0.35,
                            fill: true
                        },
                        {
                            type: 'bar',
                            label: 'Giao dịch hóa đơn phát sinh (invoice)',
                            data: [...(stats.invoicesSeries || [])],
                            backgroundColor: isNight ? 'rgba(45, 153, 174, 0.85)' : 'rgba(12, 87, 118, 0.82)',
                            borderRadius: 8,
                            maxBarThickness: 34
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: { color: textColor, font: { family: 'Inter', size: 12, weight: '600' } }
                        }
                    },
                    scales: {
                        x: {
                            ticks: { color: textColor },
                            grid: { color: gridColor }
                        },
                        y: {
                            beginAtZero: true,
                            ticks: { precision: 0, color: textColor },
                            grid: { color: gridColor }
                        }
                    }
                }
            });
        }

        // Biểu đồ 2: Doughnut - Tỷ lệ lấp đầy & Trạng thái phòng (room.status)
        const occCtx = document.getElementById('occupancyDoughnutCanvas');
        if (occCtx) {
            if (occupancyChart) occupancyChart.destroy();
            const rRented = Number(stats.rentedRooms) || 0;
            const rAvail = Number(stats.availableRooms) || 0;
            const rMaint = Number(stats.maintenanceRooms) || 0;
            const hasRooms = rRented + rAvail + rMaint > 0;
            const doughnutData = hasRooms ? [rRented, rAvail, rMaint] : [0, 1, 0];

            occupancyChart = new Chart(occCtx, {
                type: 'doughnut',
                data: {
                    labels: ['Đã cho thuê (occupied)', 'Còn trống (available)', 'Đang bảo trì (maintenance)'],
                    datasets: [
                        {
                            data: doughnutData,
                            backgroundColor: hasRooms
                                ? ['#0C5776', '#10b981', '#f59e0b']
                                : ['#e2e8f0', '#cbd5e1', '#e2e8f0'],
                            borderWidth: 2,
                            borderColor: '#ffffff'
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '68%',
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: ctx => {
                                    if (!hasRooms) return ' Chưa có dữ liệu phòng trọ (0 phòng)';
                                    return ` ${ctx.label}: ${ctx.raw} phòng`;
                                }
                            }
                        }
                    }
                }
            });
        }

        // Biểu đồ 3: Cột so sánh - Doanh thu Hóa đơn Đã thu vs Chưa thu (invoice.totalAmount)
        const revCtx = document.getElementById('invoiceRevenueCanvas');
        if (revCtx) {
            if (revenueChart) revenueChart.destroy();
            revenueChart = new Chart(revCtx, {
                type: 'bar',
                data: {
                    labels: [...(stats.monthlyLabels || [])],
                    datasets: [
                        {
                            label: 'Đã thanh toán (paid)',
                            data: [...(stats.paidRevenueSeries || [])],
                            backgroundColor: '#10b981',
                            borderRadius: 6
                        },
                        {
                            label: 'Chưa thanh toán (unpaid)',
                            data: [...(stats.unpaidRevenueSeries || [])],
                            backgroundColor: '#f59e0b',
                            borderRadius: 6
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: { color: textColor, font: { family: 'Inter', size: 12, weight: '600' } }
                        },
                        tooltip: {
                            callbacks: {
                                label: ctx => ` ${ctx.dataset.label}: ${formatVND(ctx.raw)}`
                            }
                        }
                    },
                    scales: {
                        x: {
                            ticks: { color: textColor },
                            grid: { color: gridColor }
                        },
                        y: {
                            beginAtZero: true,
                            ticks: {
                                color: textColor,
                                callback: val => {
                                    if (val >= 1000000) return val / 1000000 + ' tr';
                                    return Number(val).toLocaleString('vi-VN');
                                }
                            },
                            grid: { color: gridColor }
                        }
                    }
                }
            });
        }

        // Biểu đồ 4: Horizontal Bar - Trạng thái Kiểm duyệt Khu trọ (motel.approvalStatus)
        const motelCtx = document.getElementById('motelStatusCanvas');
        if (motelCtx) {
            if (motelStatusChart) motelStatusChart.destroy();
            motelStatusChart = new Chart(motelCtx, {
                type: 'bar',
                data: {
                    labels: ['Chờ duyệt (pending)', 'Đã phê duyệt (approved)', 'Đã từ chối (rejected)'],
                    datasets: [
                        {
                            label: 'Số lượng khu trọ (motel)',
                            data: [
                                Number(stats.pendingMotels) || 0,
                                Number(stats.approvedMotels) || 0,
                                Number(stats.rejectedMotels) || 0
                            ],
                            backgroundColor: ['#f59e0b', '#10b981', '#ef4444'],
                            borderRadius: 8,
                            maxBarThickness: 38
                        }
                    ]
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false }
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            ticks: { precision: 0, color: textColor },
                            grid: { color: gridColor }
                        },
                        y: {
                            ticks: { color: textColor },
                            grid: { color: gridColor }
                        }
                    }
                }
            });
        }
    }

    window.addEventListener('secondhome:theme-changed', () => {
        if (lastRenderedStats) {
            renderCharts(lastRenderedStats);
        }
    });

    /* ==========================================================================
       5. SỰ KIỆN THAY ĐỔI CHẾ ĐỘ XEM (THÁNG / QUÝ / NĂM / TOÀN BỘ)
       ========================================================================== */
    function handlePeriodChange() {
        syncPickerVisibility();
        lastStatsSignature = '';
        loadStatisticsFromDatabase(false);
    }

    if (periodModeSelect) {
        periodModeSelect.addEventListener('change', handlePeriodChange);
    }

    if (periodYearSelect) {
        let yrDebounce = null;
        periodYearSelect.addEventListener('change', handlePeriodChange);
        periodYearSelect.addEventListener('input', () => {
            clearTimeout(yrDebounce);
            yrDebounce = setTimeout(() => {
                const v = parseInt(periodYearSelect.value, 10);
                if (!isNaN(v) && v >= 2000 && v <= 2100) {
                    handlePeriodChange();
                }
            }, 250);
        });
    }

    if (periodMonthSelect) {
        periodMonthSelect.addEventListener('change', handlePeriodChange);
    }

    if (periodQuarterSelect) {
        periodQuarterSelect.addEventListener('change', handlePeriodChange);
    }

    if (refreshStatsBtn) {
        refreshStatsBtn.addEventListener('click', () => {
            lastStatsSignature = '';
            loadStatisticsFromDatabase(false);
            showToast('Đã đồng bộ số liệu thống kê mới nhất từ CSDL MySQL!');
        });
    }

    if (exportReportBtn) {
        exportReportBtn.addEventListener('click', () => {
            window.print();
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
        }, 3200);
    }

    // Khởi chạy lần đầu & tự động cập nhật ngầm mỗi 5 giây
    loadStatisticsFromDatabase(false);
    setInterval(() => {
        if (!document.hidden) {
            loadStatisticsFromDatabase(true);
        }
    }, 5000);
});
