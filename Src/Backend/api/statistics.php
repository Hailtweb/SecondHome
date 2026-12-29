<?php
/**
 * SecondHome - Admin Statistics & Overview Report API
 * File: Src/Backend/api/statistics.php
 * Tổng hợp dữ liệu trực tiếp từ 12 bảng trong MySQL `secondhomenew`
 * Hỗ trợ lọc linh hoạt theo:
 * - Từng Tháng (`mode=month&year=YYYY&month=MM`)
 * - Từng Quý (`mode=quarter&year=YYYY&quarter=1..4`)
 * - Từng Năm (`mode=year&year=YYYY`)
 * - Toàn thời gian (`mode=all`)
 * Tự động thích ứng theo thời gian thực hệ thống (sang năm 2027, 2028... tự động cập nhật).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auto_backup_runner.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

$pdo = getDbConnection();
requireAdminSession($pdo);
checkAndRunScheduledAutoBackup($pdo);

$action = $_GET['action'] ?? 'overview';

function extractMotelPriceRange(?string $rawDesc): string
{
    $desc = (string)($rawDesc ?? '');
    if (preg_match('/^\[PRICE_RANGE:(.*?)\]\s*/u', $desc, $m)) {
        $val = trim($m[1]);
        return $val !== '' ? $val : 'Thỏa thuận';
    }
    return 'Thỏa thuận';
}

/**
 * Chuẩn hóa chuỗi `billingMonth` về dạng `YYYY-MM` (nếu có dạng `MM/YYYY` hoặc `YYYY-M`)
 */
function normalizeBillingYm(string $raw): string
{
    $s = trim($raw);
    if (preg_match('/^(\d{4})-(\d{1,2})$/', $s, $m)) {
        return sprintf('%04d-%02d', (int)$m[1], (int)$m[2]);
    }
    if (preg_match('/^(\d{1,2})\/(\d{4})$/', $s, $m)) {
        return sprintf('%04d-%02d', (int)$m[2], (int)$m[1]);
    }
    return $s;
}

if ($action !== 'overview') {
    jsonResponse(['success' => false, 'message' => 'Hành động không hợp lệ.'], 400);
}

try {
    $sysYear = (int)date('Y');
    $sysMonth = (int)date('n');
    $sysQuarter = (int)ceil($sysMonth / 3);

    $mode = strtolower(trim((string)($_GET['mode'] ?? 'month')));
    if (!in_array($mode, ['month', 'quarter', 'year', 'all'], true)) {
        $mode = 'month';
    }

    $selYear = (int)($_GET['year'] ?? $sysYear);
    if ($selYear < 2000 || $selYear > 2100) {
        $selYear = $sysYear;
    }

    $selMonth = (int)($_GET['month'] ?? $sysMonth);
    if ($selMonth < 1 || $selMonth > 12) {
        $selMonth = $sysMonth;
    }
    $selMonthPad = sprintf('%02d', $selMonth);

    $selQuarter = (int)($_GET['quarter'] ?? $sysQuarter);
    if ($selQuarter < 1 || $selQuarter > 4) {
        $selQuarter = $sysQuarter;
    }

    // 1. Thu thập danh sách tất cả các Năm thực tế có trong hệ thống + khoảng năm động quanh năm hiện tại
    $yearsSet = [];
    for ($y = $sysYear + 1; $y >= $sysYear - 3; $y--) {
        $yearsSet[$y] = true;
    }
    $yearsSet[$selYear] = true;

    $allInvoices = $pdo->query("SELECT `invoiceID`, `billingMonth`, `totalAmount`, `status`, `paidAt` FROM `invoice`")->fetchAll();
    foreach ($allInvoices as $inv) {
        $normYm = normalizeBillingYm((string)($inv['billingMonth'] ?? ''));
        if (preg_match('/^(\d{4})-/', $normYm, $ymMatch)) {
            $yearsSet[(int)$ymMatch[1]] = true;
        }
    }

    $logYears = $pdo->query("SELECT DISTINCT YEAR(`timestamp`) FROM `auditlog` WHERE `timestamp` IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($logYears as $ly) {
        $yi = (int)$ly;
        if ($yi >= 2020 && $yi <= 2100) {
            $yearsSet[$yi] = true;
        }
    }

    $availableYears = array_keys($yearsSet);
    rsort($availableYears);

    // 2. Thống kê Người dùng (`user`)
    $userRows = $pdo->query("SELECT `userID`, `roleID`, `status`, `cccd`, `cccdImage` FROM `user`")->fetchAll();
    $totalUsers = count($userRows);
    $adminCount = 0;
    $landlordCount = 0;
    $tenantCount = 0;
    $pendingUsers = 0;

    foreach ($userRows as $u) {
        $rid = (int)$u['roleID'];
        if ($rid === 1) {
            $adminCount++;
        } elseif ($rid === 2) {
            $landlordCount++;
        } else {
            $tenantCount++;
        }

        $isPendingStatus = (($u['status'] ?? '') === 'pending');
        $isPendingUpgrade = ($rid === 3 && trim((string)($u['cccd'] ?? '')) !== '' && trim((string)($u['cccdImage'] ?? '')) !== '');
        if ($isPendingStatus || $isPendingUpgrade) {
            $pendingUsers++;
        }
    }

    // 3. Thống kê Phòng trọ (`room` đang hoạt động: `deletedAt IS NULL`)
    $roomRows = $pdo->query("SELECT `status`, COUNT(*) AS `cnt` FROM `room` WHERE `deletedAt` IS NULL GROUP BY `status`")->fetchAll();
    $rentedRooms = 0;
    $availableRooms = 0;
    $maintenanceRooms = 0;
    foreach ($roomRows as $rr) {
        $st = strtolower(trim((string)$rr['status']));
        $c = (int)$rr['cnt'];
        if ($st === 'occupied' || $st === 'rented') {
            $rentedRooms += $c;
        } elseif ($st === 'maintenance') {
            $maintenanceRooms += $c;
        } else {
            $availableRooms += $c;
        }
    }
    $totalRooms = $rentedRooms + $availableRooms + $maintenanceRooms;
    $occupancyRate = $totalRooms > 0 ? round(($rentedRooms / $totalRooms) * 100, 1) : 0;

    // 4. Lọc Hóa đơn theo đúng Chế độ kỳ báo cáo (Tháng / Quý / Năm / Toàn thời gian)
    $quarterMonthsMap = [
        1 => ['01', '02', '03'],
        2 => ['04', '05', '06'],
        3 => ['07', '08', '09'],
        4 => ['10', '11', '12'],
    ];

    if ($mode === 'month') {
        $periodTitle = "Tháng {$selMonthPad}/{$selYear}";
        $invoiceKpiLabel = "Giao dịch hóa đơn Th{$selMonthPad}/{$selYear}";
    } elseif ($mode === 'quarter') {
        $periodTitle = "Quý {$selQuarter}/{$selYear}";
        $invoiceKpiLabel = "Giao dịch hóa đơn Quý {$selQuarter}/{$selYear}";
    } elseif ($mode === 'year') {
        $periodTitle = "Năm {$selYear}";
        $invoiceKpiLabel = "Giao dịch hóa đơn Năm {$selYear}";
    } else {
        $periodTitle = 'Toàn thời gian';
        $invoiceKpiLabel = 'Giao dịch hóa đơn (Toàn thời gian)';
    }

    $matchesSelectedPeriod = static function (string $normYm) use ($mode, $selYear, $selMonthPad, $selQuarter, $quarterMonthsMap): bool {
        if ($mode === 'all') {
            return true;
        }
        if ($mode === 'month') {
            return $normYm === "{$selYear}-{$selMonthPad}";
        }
        if ($mode === 'quarter') {
            foreach ($quarterMonthsMap[$selQuarter] as $qm) {
                if ($normYm === "{$selYear}-{$qm}") {
                    return true;
                }
            }
            return false;
        }
        // mode === 'year'
        return strpos($normYm, "{$selYear}-") === 0;
    };

    $periodInvoices = 0;
    $paidInvoices = 0;
    $unpaidInvoices = 0;
    $paidAmount = 0.0;
    $unpaidAmount = 0.0;

    foreach ($allInvoices as $inv) {
        $normYm = normalizeBillingYm((string)($inv['billingMonth'] ?? ''));
        if (!$matchesSelectedPeriod($normYm)) {
            continue;
        }
        $periodInvoices++;
        $amt = (float)($inv['totalAmount'] ?? 0);
        if (($inv['status'] ?? '') === 'paid') {
            $paidInvoices++;
            $paidAmount += $amt;
        } else {
            $unpaidInvoices++;
            $unpaidAmount += $amt;
        }
    }

    // 5. Xây dựng các mốc trục hoành động cho Biểu đồ 1 & Biểu đồ 3 theo đúng chế độ xem
    $bucketKeys = [];
    $monthlyLabels = [];
    $isYearlyBuckets = false;

    if ($mode === 'month') {
        // 6 tháng tính đến tháng đang chọn (VD chọn Th03/2027 -> hiển thị Th10/26 .. Th03/27)
        $anchorTs = strtotime(sprintf('%04d-%02d-01', $selYear, $selMonth));
        for ($i = 5; $i >= 0; $i--) {
            $ts = strtotime("-{$i} months", $anchorTs);
            $bucketKeys[] = date('Y-m', $ts);
            $monthlyLabels[] = 'Th' . date('m/y', $ts);
        }
        $chartRangeTag = "6 tháng tính đến Th{$selMonthPad}/{$selYear}";
    } elseif ($mode === 'quarter') {
        // 3 tháng trong Quý đang chọn
        foreach ($quarterMonthsMap[$selQuarter] as $qm) {
            $bucketKeys[] = "{$selYear}-{$qm}";
            $monthlyLabels[] = "Tháng {$qm}/{$selYear}";
        }
        $chartRangeTag = "3 tháng Quý {$selQuarter}/{$selYear}";
    } elseif ($mode === 'year') {
        // Đủ 12 tháng của Năm đang chọn
        $shortYr = substr((string)$selYear, -2);
        for ($m = 1; $m <= 12; $m++) {
            $mp = sprintf('%02d', $m);
            $bucketKeys[] = "{$selYear}-{$mp}";
            $monthlyLabels[] = "Th{$mp}/{$shortYr}";
        }
        $chartRangeTag = "12 tháng Năm {$selYear}";
    } else {
        // Toàn thời gian: Thống kê theo từng Năm (từ năm nhỏ nhất đến năm hiện tại)
        $isYearlyBuckets = true;
        $yearsAsc = $availableYears;
        sort($yearsAsc);
        // Bỏ năm tương lai rỗng nếu đang xem toàn thời gian cho gọn biểu đồ
        $yearsFiltered = array_values(array_filter($yearsAsc, static fn($y) => $y <= max($sysYear, $selYear)));
        if (empty($yearsFiltered)) {
            $yearsFiltered = [$sysYear];
        }
        foreach ($yearsFiltered as $yr) {
            $bucketKeys[] = (string)$yr;
            $monthlyLabels[] = "Năm {$yr}";
        }
        $chartRangeTag = 'Tổng hợp qua các năm';
    }

    // Đếm người dùng ghi nhận theo tháng/năm dựa trên vết đầu tiên của mỗi `userID` trong `auditlog`
    $firstUserStmt = $pdo->query("
        SELECT `userID`,
               DATE_FORMAT(MIN(`timestamp`), '%Y-%m') AS `ym`,
               DATE_FORMAT(MIN(`timestamp`), '%Y') AS `yr`
        FROM `auditlog`
        WHERE `userID` IS NOT NULL
        GROUP BY `userID`
    ");
    $userBucketCounts = array_fill_keys($bucketKeys, 0);
    $trackedUsers = [];
    foreach ($firstUserStmt->fetchAll() as $row) {
        $uid = (int)$row['userID'];
        $trackedUsers[$uid] = true;
        $bKey = $isYearlyBuckets ? (string)$row['yr'] : (string)$row['ym'];
        if (isset($userBucketCounts[$bKey])) {
            $userBucketCounts[$bKey]++;
        }
    }

    // Gán các tài khoản khởi tạo gốc chưa có log vào tháng/năm hiện tại của hệ thống
    $untrackedCount = 0;
    foreach ($userRows as $u) {
        if (!isset($trackedUsers[(int)$u['userID']])) {
            $untrackedCount++;
        }
    }
    $sysDefaultBucket = $isYearlyBuckets ? (string)$sysYear : date('Y-m');
    if ($untrackedCount > 0 && isset($userBucketCounts[$sysDefaultBucket])) {
        $userBucketCounts[$sysDefaultBucket] += $untrackedCount;
    }

    $invBucketCounts = array_fill_keys($bucketKeys, 0);
    $paidBucketRev = array_fill_keys($bucketKeys, 0.0);
    $unpaidBucketRev = array_fill_keys($bucketKeys, 0.0);

    foreach ($allInvoices as $inv) {
        $normYm = normalizeBillingYm((string)($inv['billingMonth'] ?? ''));
        $bKey = $isYearlyBuckets ? substr($normYm, 0, 4) : $normYm;
        if (!isset($invBucketCounts[$bKey])) {
            continue;
        }
        $invBucketCounts[$bKey]++;
        $amt = (float)($inv['totalAmount'] ?? 0);
        if (($inv['status'] ?? '') === 'paid') {
            $paidBucketRev[$bKey] += $amt;
        } else {
            $unpaidBucketRev[$bKey] += $amt;
        }
    }

    // 6. Thống kê Khu trọ (`motel` + `media` + `room` + Chủ trọ)
    $motelRows = $pdo->query("
        SELECT m.`motelID`, m.`motelName`, m.`address`, m.`description`, m.`approvalStatus`,
               u.`fullName` AS `landlordName`,
               (SELECT COUNT(*) FROM `room` r WHERE r.`motelID` = m.`motelID` AND r.`deletedAt` IS NULL) AS `roomCount`,
               (SELECT COUNT(*) FROM `media` md WHERE md.`motelID` = m.`motelID` AND md.`fileType` <> 'video') AS `imgCount`,
               (SELECT COUNT(*) FROM `media` md WHERE md.`motelID` = m.`motelID` AND md.`fileType` = 'video') AS `vidCount`
        FROM `motel` m
        LEFT JOIN `user` u ON u.`userID` = m.`landlordID`
        ORDER BY m.`motelID` DESC
    ")->fetchAll();

    $pendingMotels = 0;
    $approvedMotels = 0;
    $rejectedMotels = 0;
    $motelsReport = [];

    foreach ($motelRows as $m) {
        $st = (string)($m['approvalStatus'] ?? 'pending');
        if ($st === 'approved') {
            $approvedMotels++;
        } elseif ($st === 'rejected') {
            $rejectedMotels++;
        } else {
            $pendingMotels++;
        }

        $priceLabel = extractMotelPriceRange($m['description'] ?? '');
        if ($priceLabel === 'Thỏa thuận' && (int)$m['roomCount'] > 0) {
            $stmtMinMax = $pdo->prepare("SELECT MIN(`price`) AS `minP`, MAX(`price`) AS `maxP` FROM `room` WHERE `motelID` = ? AND `deletedAt` IS NULL");
            $stmtMinMax->execute([(int)$m['motelID']]);
            $mm = $stmtMinMax->fetch();
            if ($mm && $mm['minP'] !== null) {
                $minF = number_format((float)$mm['minP'], 0, ',', '.');
                $maxF = number_format((float)$mm['maxP'], 0, ',', '.');
                $priceLabel = ($minF === $maxF) ? "{$minF} đ" : "{$minF} - {$maxF} đ";
            }
        }

        $motelsReport[] = [
            'motelID'        => (int)$m['motelID'],
            'motelName'      => $m['motelName'],
            'landlordName'   => $m['landlordName'] ?? 'Chủ trọ',
            'address'        => $m['address'],
            'priceRange'     => $priceLabel,
            'roomCount'      => (int)$m['roomCount'],
            'imgCount'       => (int)$m['imgCount'],
            'vidCount'       => (int)$m['vidCount'],
            'approvalStatus' => $st,
        ];
    }

    // 7. Các chỉ số vận hành phụ trợ
    $activeContracts = (int)$pdo->query("SELECT COUNT(*) FROM `contract` WHERE `status` IN ('active', 'pending')")->fetchColumn();
    $totalContracts = (int)$pdo->query("SELECT COUNT(*) FROM `contract`")->fetchColumn();

    $openTickets = (int)$pdo->query("SELECT COUNT(*) FROM `ticket` WHERE `status` IN ('open', 'in_progress')")->fetchColumn();
    $totalTickets = (int)$pdo->query("SELECT COUNT(*) FROM `ticket`")->fetchColumn();

    $revRow = $pdo->query("SELECT COUNT(*) AS `cnt`, AVG(`rating`) AS `avgR` FROM `review`")->fetch();
    $reviewCount = (int)($revRow['cnt'] ?? 0);
    $avgRating = $reviewCount > 0 ? number_format((float)$revRow['avgR'], 1, '.', '') : '0.0';

    $searchAlertCount = (int)$pdo->query("SELECT COUNT(*) FROM `searchalert`")->fetchColumn();

    jsonResponse([
        'success'        => true,
        'systemYear'     => $sysYear,
        'systemMonth'    => $sysMonth,
        'systemQuarter'  => $sysQuarter,
        'availableYears' => $availableYears,
        'filter'         => [
            'mode'        => $mode,
            'year'        => $selYear,
            'month'       => $selMonth,
            'quarter'     => $selQuarter,
            'periodTitle' => $periodTitle,
        ],
        'stats'          => [
            'invoiceKpiLabel'     => $invoiceKpiLabel,
            'chartRangeTag'       => $chartRangeTag,
            'totalUsers'          => $totalUsers,
            'adminCount'          => $adminCount,
            'landlordCount'       => $landlordCount,
            'tenantCount'         => $tenantCount,
            'pendingUsers'        => $pendingUsers,
            'totalRooms'          => $totalRooms,
            'rentedRooms'         => $rentedRooms,
            'availableRooms'      => $availableRooms,
            'maintenanceRooms'    => $maintenanceRooms,
            'occupancyRate'       => $occupancyRate,
            'monthlyInvoices'     => $periodInvoices,
            'paidInvoices'        => $paidInvoices,
            'unpaidInvoices'      => $unpaidInvoices,
            'paidAmount'          => round($paidAmount, 0),
            'unpaidAmount'        => round($unpaidAmount, 0),
            'pendingMotels'       => $pendingMotels,
            'approvedMotels'      => $approvedMotels,
            'rejectedMotels'      => $rejectedMotels,
            'motels'              => $motelsReport,
            'contractCount'       => $activeContracts,
            'totalContracts'      => $totalContracts,
            'ticketCount'         => $openTickets,
            'totalTickets'        => $totalTickets,
            'avgRating'           => $avgRating,
            'reviewCount'         => $reviewCount,
            'searchAlertCount'    => $searchAlertCount,
            'monthlyLabels'       => $monthlyLabels,
            'newUsersSeries'      => array_values($userBucketCounts),
            'invoicesSeries'      => array_values($invBucketCounts),
            'paidRevenueSeries'   => array_values($paidBucketRev),
            'unpaidRevenueSeries' => array_values($unpaidBucketRev),
        ],
    ]);
} catch (Throwable $e) {
    jsonResponse([
        'success' => false,
        'message' => 'Lỗi khi tải dữ liệu thống kê: ' . $e->getMessage(),
    ], 500);
}
