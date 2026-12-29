<?php
/**
 * SecondHome - Electricity/Water Invoice & MoMo QR Payment API
 * File: Src/Backend/api/invoices.php
 * Kết nối trực tiếp MySQL: `invoice`, `contract`, `room`, `motel`, `user`, `notification`, `auditlog`
 * Bám sát Đặc tả Mục 2.4 (Nhập chỉ số điện/nước cũ-mới, phụ phí, tự tính tổng tiền, tạo mã QR MoMo)
 * & nhận xét giảng viên (`transactionCode` UNIQUE, `paidAt`).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/sepay_config.php';
require_once __DIR__ . '/../config/rate_limiter.php';

$pdo = getDbConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? '');

$rawBody = file_get_contents('php://input');
$jsonBody = [];
if (!empty($rawBody)) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

function getInvParam(string $key, array $jsonBody, $default = '')
{
    if (array_key_exists($key, $jsonBody)) {
        return is_string($jsonBody[$key]) ? trim($jsonBody[$key]) : $jsonBody[$key];
    }
    if (isset($_POST[$key])) {
        return is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key];
    }
    if (isset($_GET[$key])) {
        return is_string($_GET[$key]) ? trim($_GET[$key]) : $_GET[$key];
    }
    return $default;
}

function getCurrentInvoiceActor(PDO $pdo, array $jsonBody): array
{
    return requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản để sử dụng chức năng Hóa đơn!');
}

/**
 * Tạo URL ảnh mã QR MoMo chuẩn chuyển khoản ví MoMo (quét thật được trên ứng dụng MoMo)
 */
function buildMomoQrUrl(string $phone, string $landlordName, string $email, float $amount, int $invoiceID, string $billingMonth): string
{
    $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
    if ($cleanPhone === '') {
        $cleanPhone = '0962019517';
    }
    $intAmount = (int)round($amount);
    $note = "SecondHome HD{$invoiceID} T{$billingMonth}";
    // Chuẩn QR chuyển tiền MoMo: 2|99|phone|name|email|0|0|amount|note|transfer_myqr
    $payload = "2|99|{$cleanPhone}|{$landlordName}|{$email}|0|0|{$intAmount}|{$note}|transfer_myqr";
    return 'https://api.qrserver.com/v1/create-qr-code/?size=320x320&margin=10&data=' . rawurlencode($payload);
}

function fetchInvoicesWithDetails(PDO $pdo, string $whereSql, array $params): array
{
    $stmt = $pdo->prepare("
        SELECT
            i.*,
            c.`roomID`, c.`landlordID`, c.`tenantID`, c.`rentPrice`, c.`paymentCycle`, c.`status` AS `contractStatus`,
            r.`roomName`, r.`area` AS `roomArea`,
            m.`motelID`, m.`motelName`, m.`address` AS `motelAddress`,
            ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`, ul.`email` AS `landlordEmail`,
            ut.`fullName` AS `tenantName`, ut.`phone` AS `tenantPhone`, ut.`email` AS `tenantEmail`, ut.`username` AS `tenantUsername`
        FROM `invoice` i
        INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
        INNER JOIN `room` r ON r.`roomID` = c.`roomID`
        INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
        LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
        LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
        WHERE {$whereSql}
        ORDER BY (i.`status` = 'unpaid') DESC, i.`billingMonth` DESC, i.`invoiceID` DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Lấy lịch sử giao dịch đối soát từ bảng `payment_transaction`
    $txByInvoice = [];
    if (!empty($rows)) {
        $invIds = array_map(static fn($r) => (int)$r['invoiceID'], $rows);
        $ph = implode(',', array_fill(0, count($invIds), '?'));
        $stmtTx = $pdo->prepare("
            SELECT `transactionID`, `invoiceID`, `gateway`, `transactionCode`, `transferAmount`, `transferContent`, `status`, `createdAt`
            FROM `payment_transaction`
            WHERE `invoiceID` IN ({$ph})
            ORDER BY `transactionID` DESC
        ");
        $stmtTx->execute($invIds);
        foreach ($stmtTx->fetchAll() as $tx) {
            $iid = (int)$tx['invoiceID'];
            $txByInvoice[$iid][] = [
                'transactionID'   => (int)$tx['transactionID'],
                'invoiceID'       => $iid,
                'gateway'         => (string)$tx['gateway'],
                'transactionCode' => (string)$tx['transactionCode'],
                'transferAmount'  => (float)$tx['transferAmount'],
                'transferContent' => (string)($tx['transferContent'] ?? ''),
                'status'          => (string)$tx['status'],
                'createdAt'       => (string)$tx['createdAt'],
            ];
        }
    }

    // Lấy danh sách phiếu sự cố đã gộp phụ phí vào từng hóa đơn
    $ticketsByInvoice = [];
    if (!empty($rows)) {
        $invIds = array_map(static fn($r) => (int)$r['invoiceID'], $rows);
        $ph = implode(',', array_fill(0, count($invIds), '?'));
        $stmtTk = $pdo->prepare("
            SELECT `ticketID`, `billedInvoiceID`, `title`, `costBearer`, `repairCost`, `tenantSharePercent`
            FROM `ticket`
            WHERE `billedInvoiceID` IN ({$ph})
            ORDER BY `ticketID` ASC
        ");
        $stmtTk->execute($invIds);
        foreach ($stmtTk->fetchAll() as $tk) {
            $iid = (int)$tk['billedInvoiceID'];
            $rc = (float)$tk['repairCost'];
            $pct = (int)$tk['tenantSharePercent'];
            $ticketsByInvoice[$iid][] = [
                'ticketID'           => (int)$tk['ticketID'],
                'title'              => (string)$tk['title'],
                'costBearer'         => (string)$tk['costBearer'],
                'repairCost'         => $rc,
                'tenantSharePercent' => $pct,
                'tenantCostAmount'   => round($rc * $pct / 100),
            ];
        }
    }

    $result = [];
    foreach ($rows as $row) {
        $oldElec = (int)$row['oldElectricity'];
        $newElec = (int)$row['newElectricity'];
        $elecPrice = (float)$row['electricityPrice'];
        $oldWater = (int)$row['oldWater'];
        $newWater = (int)$row['newWater'];
        $waterPrice = (float)$row['waterPrice'];
        $addCharges = (float)($row['additionalCharges'] ?? 0);
        $rentPrice = (float)$row['rentPrice'];

        $elecUsage = max(0, $newElec - $oldElec);
        $waterUsage = max(0, $newWater - $oldWater);
        $elecTotal = $elecUsage * $elecPrice;
        $waterTotal = $waterUsage * $waterPrice;

        $bankCfg = resolveEffectiveBankForLandlord((int)$row['landlordID']);
        if ($bankCfg !== null) {
            $qrUrl = buildSepayVietQrUrl((int)$row['invoiceID'], (float)$row['totalAmount'], $bankCfg['bankCode'], $bankCfg['accountNumber']);
        } else {
            $qrUrl = $row['qrMomoUrl'];
            if (empty($qrUrl)) {
                $qrUrl = buildMomoQrUrl(
                    (string)($row['landlordPhone'] ?? ''),
                    (string)($row['landlordName'] ?? 'Chu tro SecondHome'),
                    (string)($row['landlordEmail'] ?? ''),
                    (float)$row['totalAmount'],
                    (int)$row['invoiceID'],
                    (string)$row['billingMonth']
                );
            }
        }

        $result[] = [
            'invoiceID'         => (int)$row['invoiceID'],
            'contractID'        => (int)$row['contractID'],
            'roomID'            => (int)$row['roomID'],
            'motelID'           => (int)$row['motelID'],
            'landlordID'        => (int)$row['landlordID'],
            'tenantID'          => (int)$row['tenantID'],
            'roomName'          => $row['roomName'],
            'roomArea'          => (float)$row['roomArea'],
            'motelName'         => $row['motelName'],
            'motelAddress'      => $row['motelAddress'],
            'landlordName'      => $row['landlordName'] ?? 'Chủ trọ',
            'landlordPhone'     => $row['landlordPhone'] ?? '',
            'landlordEmail'     => $row['landlordEmail'] ?? '',
            'tenantName'        => $row['tenantName'] ?? 'Người thuê',
            'tenantUsername'    => $row['tenantUsername'] ?? '',
            'tenantPhone'       => $row['tenantPhone'] ?? '',
            'tenantEmail'       => $row['tenantEmail'] ?? '',
            'billingMonth'      => $row['billingMonth'],
            'rentPrice'         => $rentPrice,
            'paymentCycle'      => (int)($row['paymentCycle'] ?? 1),
            'oldElectricity'    => $oldElec,
            'newElectricity'    => $newElec,
            'elecUsage'         => $elecUsage,
            'electricityPrice'  => $elecPrice,
            'elecTotal'         => $elecTotal,
            'oldWater'          => $oldWater,
            'newWater'          => $newWater,
            'waterUsage'        => $waterUsage,
            'waterPrice'        => $waterPrice,
            'waterTotal'        => $waterTotal,
            'additionalCharges' => $addCharges,
            'totalAmount'       => (float)$row['totalAmount'],
            'qrMomoUrl'         => $qrUrl,
            'transactionCode'   => $row['transactionCode'] ?: null,
            'paidAt'            => $row['paidAt'] ?: null,
            'status'            => $row['status'] ?? 'unpaid',
            'paymentMethod'     => str_starts_with((string)($row['transactionCode'] ?? ''), 'CASH-')
                ? 'cash'
                : (str_starts_with((string)($row['transactionCode'] ?? ''), 'SEPAY-') ? 'sepay' : 'online'),
            'transactions'      => $txByInvoice[(int)$row['invoiceID']] ?? [],
            'linkedTickets'     => $ticketsByInvoice[(int)$row['invoiceID']] ?? [],
        ];
    }

    return $result;
}

function getMeterDraftsFilePath(): string
{
    return dirname(__DIR__, 3) . '/Data/meter_drafts.json';
}

function loadMeterDraftsStore(): array
{
    $file = getMeterDraftsFilePath();
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if (!$raw) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function saveMeterDraftsStore(array $store): void
{
    $file = getMeterDraftsFilePath();
    @file_put_contents($file, json_encode($store, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

function clearSingleMeterDraft(int $landlordID, string $billingMonth, int $contractID): void
{
    $store = loadMeterDraftsStore();
    $lk = (string)$landlordID;
    $ck = (string)$contractID;
    if (isset($store[$lk][$billingMonth][$ck])) {
        unset($store[$lk][$billingMonth][$ck]);
        if (empty($store[$lk][$billingMonth])) {
            unset($store[$lk][$billingMonth]);
        }
        saveMeterDraftsStore($store);
    }
}

switch ($action) {

    /* ==========================================================================
       1. LẤY DANH SÁCH HỢP ĐỒNG ĐANG HIỆU LỰC CỦA CHỦ TRỌ (KÈM CHỈ SỐ ĐIỆN/NƯỚC KỲ TRƯỚC)
       ========================================================================== */
    case 'landlord_contracts':
        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        if (!in_array($roleID, [1, 2], true)) {
            jsonResponse(['success' => true, 'contracts' => []]);
        }

        $whereSql = $roleID === 1
            ? "c.`status` IN ('active', 'termination_requested')"
            : "c.`landlordID` = ? AND c.`status` IN ('active', 'termination_requested')";
        $stmt = $pdo->prepare("
            SELECT
                c.`contractID`, c.`roomID`, c.`tenantID`, c.`rentPrice`, c.`paymentCycle`, c.`dayStart`, c.`dayEnd`,
                r.`roomName`, m.`motelID`, m.`motelName`,
                ut.`fullName` AS `tenantName`, ut.`phone` AS `tenantPhone`,
                (SELECT i.`newElectricity` FROM `invoice` i WHERE i.`contractID` = c.`contractID` ORDER BY i.`invoiceID` DESC LIMIT 1) AS `lastElectricity`,
                (SELECT i.`newWater` FROM `invoice` i WHERE i.`contractID` = c.`contractID` ORDER BY i.`invoiceID` DESC LIMIT 1) AS `lastWater`,
                (SELECT i.`electricityPrice` FROM `invoice` i WHERE i.`contractID` = c.`contractID` ORDER BY i.`invoiceID` DESC LIMIT 1) AS `lastElecPrice`,
                (SELECT i.`waterPrice` FROM `invoice` i WHERE i.`contractID` = c.`contractID` ORDER BY i.`invoiceID` DESC LIMIT 1) AS `lastWaterPrice`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE {$whereSql}
            ORDER BY c.`contractID` DESC
        ");
        $stmt->execute($roleID === 1 ? [] : [$uid]);
        $rows = $stmt->fetchAll();

        // Lấy danh sách sự cố đã hoàn thành sửa chữa, có phần tiền người thuê chịu và CHƯA gộp vào hóa đơn nào
        $unbilledByPair = [];
        if (!empty($rows)) {
            $roomIds = array_values(array_unique(array_map(static fn($r) => (int)$r['roomID'], $rows)));
            $phR = implode(',', array_fill(0, count($roomIds), '?'));
            $stmtUnbilled = $pdo->prepare("
                SELECT `ticketID`, `roomID`, `tenantID`, `title`, `costBearer`, `repairCost`, `tenantSharePercent`
                FROM `ticket`
                WHERE `roomID` IN ({$phR})
                  AND `status` = 'resolved'
                  AND `billedInvoiceID` IS NULL
                  AND `repairCost` > 0
                  AND `tenantSharePercent` > 0
                ORDER BY `ticketID` ASC
            ");
            $stmtUnbilled->execute($roomIds);
            foreach ($stmtUnbilled->fetchAll() as $tk) {
                $pairKey = (int)$tk['roomID'] . ':' . (int)$tk['tenantID'];
                $rc = (float)$tk['repairCost'];
                $pct = (int)$tk['tenantSharePercent'];
                $unbilledByPair[$pairKey][] = [
                    'ticketID'           => (int)$tk['ticketID'],
                    'title'              => (string)$tk['title'],
                    'costBearer'         => (string)$tk['costBearer'],
                    'repairCost'         => $rc,
                    'tenantSharePercent' => $pct,
                    'tenantCostAmount'   => round($rc * $pct / 100),
                ];
            }
        }

        $contracts = [];
        foreach ($rows as $r) {
            $pairKey = (int)$r['roomID'] . ':' . (int)$r['tenantID'];
            $contracts[] = [
                'contractID'      => (int)$r['contractID'],
                'roomID'          => (int)$r['roomID'],
                'motelID'         => (int)$r['motelID'],
                'tenantID'        => (int)$r['tenantID'],
                'roomName'        => $r['roomName'],
                'motelName'       => $r['motelName'],
                'tenantName'      => $r['tenantName'] ?? 'Người thuê',
                'tenantPhone'     => $r['tenantPhone'] ?? '',
                'rentPrice'       => (float)$r['rentPrice'],
                'paymentCycle'    => (int)($r['paymentCycle'] ?? 1),
                'lastElectricity' => $r['lastElectricity'] !== null ? (int)$r['lastElectricity'] : 0,
                'lastWater'       => $r['lastWater'] !== null ? (int)$r['lastWater'] : 0,
                'lastElecPrice'   => $r['lastElecPrice'] !== null ? (float)$r['lastElecPrice'] : 3500,
                'lastWaterPrice'  => $r['lastWaterPrice'] !== null ? (float)$r['lastWaterPrice'] : 15000,
                'unbilledTickets' => $unbilledByPair[$pairKey] ?? [],
            ];
        }

        jsonResponse(['success' => true, 'contracts' => $contracts]);
        break;

    /* ==========================================================================
       2. LẤY DANH SÁCH HỢP ĐỒNG HÓA ĐƠN CỦA CHỦ TRỌ & NGƯỜI THUÊ
       ========================================================================== */
    case 'my_invoices':
        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        $landlordInvoices = in_array($roleID, [1, 2], true)
            ? fetchInvoicesWithDetails($pdo, $roleID === 1 ? '1=1' : 'c.`landlordID` = ?', $roleID === 1 ? [] : [$uid])
            : [];

        $tenantInvoices = fetchInvoicesWithDetails($pdo, 'c.`tenantID` = ?', [$uid]);

        jsonResponse([
            'success'          => true,
            'roleID'           => $roleID,
            'userID'           => $uid,
            'landlordInvoices' => $landlordInvoices,
            'tenantInvoices'   => $tenantInvoices,
        ]);
        break;

    /* ==========================================================================
       3. CHỦ TRỌ LẬP HÓA ĐƠN MỚI HOẶC CẬP NHẬT HÓA ĐƠN CHƯA THANH TOÁN + TẠO QR MOMO
       ========================================================================== */
    case 'create_or_update':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        if (!in_array($roleID, [1, 2], true)) {
            jsonResponse(['success' => false, 'message' => 'Chỉ Chủ trọ mới có quyền lập hóa đơn điện nước.'], 403);
        }

        $invoiceID = (int)getInvParam('invoiceID', $jsonBody, 0);
        $contractID = (int)getInvParam('contractID', $jsonBody, 0);
        $billingMonth = (string)getInvParam('billingMonth', $jsonBody, '');
        $oldElec = max(0, (int)getInvParam('oldElectricity', $jsonBody, 0));
        $newElec = max(0, (int)getInvParam('newElectricity', $jsonBody, 0));
        $elecPrice = max(0.0, (float)getInvParam('electricityPrice', $jsonBody, 3500));
        $oldWater = max(0, (int)getInvParam('oldWater', $jsonBody, 0));
        $newWater = max(0, (int)getInvParam('newWater', $jsonBody, 0));
        $waterPrice = max(0.0, (float)getInvParam('waterPrice', $jsonBody, 15000));
        $addCharges = max(0.0, (float)getInvParam('additionalCharges', $jsonBody, 0));

        if ($contractID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Hợp đồng / Phòng đang thuê!'], 422);
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $billingMonth)) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Kỳ hóa đơn hợp lệ (VD: 2026-12).'], 422);
        }
        if ($newElec < $oldElec) {
            jsonResponse(['success' => false, 'message' => 'Chỉ số điện mới phải lớn hơn hoặc bằng Chỉ số điện cũ!'], 422);
        }
        if ($newWater < $oldWater) {
            jsonResponse(['success' => false, 'message' => 'Chỉ số nước mới phải lớn hơn hoặc bằng Chỉ số nước cũ!'], 422);
        }

        // Kiểm tra hợp đồng
        $stmtC = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`,
                   ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`, ul.`email` AS `landlordEmail`,
                   ut.`fullName` AS `tenantName`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE c.`contractID` = ?
            LIMIT 1
        ");
        $stmtC->execute([$contractID]);
        $c = $stmtC->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hợp đồng hợp lệ.'], 404);
        }
        if ($roleID === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát (chỉ xem & đối soát), không lập hoặc chỉnh sửa hóa đơn thay Chủ trọ.'], 403);
        }
        if ((int)$c['landlordID'] !== $uid) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền lập hóa đơn cho hợp đồng của Chủ trọ khác.'], 403);
        }

        $rentPrice = (float)$c['rentPrice'];
        $elecTotal = ($newElec - $oldElec) * $elecPrice;
        $waterTotal = ($newWater - $oldWater) * $waterPrice;
        $totalAmount = $rentPrice + $elecTotal + $waterTotal + $addCharges;

        // Kiểm tra ràng buộc: Phụ phí không được nhỏ hơn tổng tiền sự cố đang chọn gộp vào hóa đơn này
        $rawTicketIds = $jsonBody['billedTicketIds'] ?? [];
        $cleanBilledTicketIds = [];
        if ($invoiceID <= 0 && is_array($rawTicketIds) && !empty($rawTicketIds)) {
            $cleanBilledTicketIds = array_values(array_unique(array_filter(array_map('intval', $rawTicketIds), static fn($id) => $id > 0)));
            if (!empty($cleanBilledTicketIds)) {
                $phChk = implode(',', array_fill(0, count($cleanBilledTicketIds), '?'));
                $stmtTkSum = $pdo->prepare("
                    SELECT `ticketID`, `repairCost`, `tenantSharePercent`
                    FROM `ticket`
                    WHERE `ticketID` IN ({$phChk})
                      AND `roomID` = ?
                      AND `tenantID` = ?
                      AND `status` = 'resolved'
                      AND `billedInvoiceID` IS NULL
                ");
                $stmtTkSum->execute(array_merge($cleanBilledTicketIds, [(int)$c['roomID'], (int)$c['tenantID']]));
                $minTicketSurcharge = 0.0;
                foreach ($stmtTkSum->fetchAll() as $tkRow) {
                    $minTicketSurcharge += round((float)$tkRow['repairCost'] * (int)$tkRow['tenantSharePercent'] / 100);
                }
                if ($minTicketSurcharge > 0 && $addCharges < $minTicketSurcharge) {
                    jsonResponse([
                        'success' => false,
                        'message' => 'Phụ phí không được nhỏ hơn tổng tiền sự cố đang chọn gộp (' . number_format($minTicketSurcharge, 0, ',', '.') . 'đ). Hãy bỏ chọn sự cố nếu chưa muốn thu ở kỳ này!'
                    ], 422);
                }
            }
        }

        $isEdit = false;
        if ($invoiceID > 0) {
            $stmtExist = $pdo->prepare('SELECT * FROM `invoice` WHERE `invoiceID` = ? AND `contractID` = ? LIMIT 1');
            $stmtExist->execute([$invoiceID, $contractID]);
            $oldInv = $stmtExist->fetch();
            if (!$oldInv) {
                jsonResponse(['success' => false, 'message' => 'Không tìm thấy hóa đơn cần chỉnh sửa.'], 404);
            }
            if (($oldInv['status'] ?? '') === 'paid') {
                jsonResponse(['success' => false, 'message' => 'Hóa đơn đã thanh toán không thể chỉnh sửa số tiền!'], 409);
            }

            $qrUrl = buildMomoQrUrl(
                (string)($c['landlordPhone'] ?? ''),
                (string)($c['landlordName'] ?? 'Chu tro SecondHome'),
                (string)($c['landlordEmail'] ?? ''),
                $totalAmount,
                $invoiceID,
                $billingMonth
            );

            $stmtUpd = $pdo->prepare("
                UPDATE `invoice`
                SET `billingMonth` = ?, `oldElectricity` = ?, `newElectricity` = ?, `electricityPrice` = ?,
                    `oldWater` = ?, `newWater` = ?, `waterPrice` = ?, `additionalCharges` = ?,
                    `totalAmount` = ?, `qrMomoUrl` = ?
                WHERE `invoiceID` = ?
            ");
            $stmtUpd->execute([
                $billingMonth, $oldElec, $newElec, $elecPrice,
                $oldWater, $newWater, $waterPrice, $addCharges,
                $totalAmount, $qrUrl, $invoiceID
            ]);
            $isEdit = true;

            writeAuditLog(
                $pdo,
                $uid,
                'UPDATE_INVOICE_AMOUNT',
                "Chỉnh sửa hóa đơn #{$invoiceID} ({$c['roomName']} - kỳ {$billingMonth}): Tổng tiền " . number_format((float)$oldInv['totalAmount'], 0, ',', '.') . "đ -> " . number_format($totalAmount, 0, ',', '.') . "đ"
            );
        } else {
            // Kiểm tra trùng kỳ hóa đơn cho cùng hợp đồng
            $stmtDup = $pdo->prepare('SELECT `invoiceID` FROM `invoice` WHERE `contractID` = ? AND `billingMonth` = ? LIMIT 1');
            $stmtDup->execute([$contractID, $billingMonth]);
            if ($stmtDup->fetch()) {
                jsonResponse(['success' => false, 'message' => "Phòng {$c['roomName']} đã có hóa đơn cho kỳ {$billingMonth}. Hãy bấm Chỉnh sửa trên hóa đơn đó nếu muốn cập nhật!"], 409);
            }

            $stmtIns = $pdo->prepare("
                INSERT INTO `invoice`
                    (`contractID`, `billingMonth`, `oldElectricity`, `newElectricity`, `electricityPrice`,
                     `oldWater`, `newWater`, `waterPrice`, `additionalCharges`, `totalAmount`, `qrMomoUrl`, `status`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 'unpaid')
            ");
            $stmtIns->execute([
                $contractID, $billingMonth, $oldElec, $newElec, $elecPrice,
                $oldWater, $newWater, $waterPrice, $addCharges, $totalAmount
            ]);
            $invoiceID = (int)$pdo->lastInsertId();

            $qrUrl = buildMomoQrUrl(
                (string)($c['landlordPhone'] ?? ''),
                (string)($c['landlordName'] ?? 'Chu tro SecondHome'),
                (string)($c['landlordEmail'] ?? ''),
                $totalAmount,
                $invoiceID,
                $billingMonth
            );
            $pdo->prepare('UPDATE `invoice` SET `qrMomoUrl` = ? WHERE `invoiceID` = ?')->execute([$qrUrl, $invoiceID]);

            // Đẩy thông báo hóa đơn mới kèm QR MoMo cho Người thuê
            $pdo->prepare('
                INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
                VALUES (?, ?, ?, 0, NOW())
            ')->execute([
                (int)$c['tenantID'],
                "Hóa đơn tiền phòng tháng {$billingMonth} ({$c['roomName']})",
                "Tổng thanh toán: " . number_format($totalAmount, 0, ',', '.') . "đ (Phòng: " . number_format($rentPrice, 0, ',', '.') . "đ, Điện: " . ($newElec - $oldElec) . " kWh, Nước: " . ($newWater - $oldWater) . " khối). Vào mục Hóa đơn để quét mã VietQR (SePay) thanh toán tự động!"
            ]);

            writeAuditLog(
                $pdo,
                $uid,
                'CREATE_INVOICE',
                "Lập hóa đơn #{$invoiceID} cho {$c['roomName']} ({$c['motelName']}) kỳ {$billingMonth} — Tổng tiền: " . number_format($totalAmount, 0, ',', '.') . "đ"
            );
        }

        // Gắn kết các phiếu sự cố phát sinh đã chọn vào hóa đơn này để không nhắc trùng ở tháng sau
        $rawTicketIds = $jsonBody['billedTicketIds'] ?? [];
        if (is_array($rawTicketIds) && !empty($rawTicketIds)) {
            $cleanIds = array_values(array_unique(array_filter(array_map('intval', $rawTicketIds), static fn($id) => $id > 0)));
            if (!empty($cleanIds)) {
                $phT = implode(',', array_fill(0, count($cleanIds), '?'));
                $stmtLinkTk = $pdo->prepare("
                    UPDATE `ticket`
                    SET `billedInvoiceID` = ?
                    WHERE `ticketID` IN ({$phT})
                      AND `roomID` = ?
                      AND `tenantID` = ?
                      AND `status` = 'resolved'
                      AND `billedInvoiceID` IS NULL
                ");
                $stmtLinkTk->execute(array_merge([$invoiceID], $cleanIds, [(int)$c['roomID'], (int)$c['tenantID']]));
            }
        }

        if (!$isEdit) {
            clearSingleMeterDraft($uid, $billingMonth, $contractID);
        }

        jsonResponse([
            'success'   => true,
            'invoiceID' => $invoiceID,
            'message'   => $isEdit
                ? "Đã cập nhật Hóa đơn #{$invoiceID} & làm mới mã VietQR thành công!"
                : "Đã xuất Hóa đơn #{$invoiceID} (" . number_format($totalAmount, 0, ',', '.') . "đ) kèm mã VietQR và gửi thông báo cho {$c['tenantName']}!",
        ]);
        break;

    /* ==========================================================================
       4. XÁC NHẬN THANH TOÁN QUA MÃ QR MOMO (`status = 'paid'`, `transactionCode`, `paidAt`)
       ========================================================================== */
    case 'pay_momo':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];
        $invoiceID = (int)getInvParam('invoiceID', $jsonBody, 0);

        $stmt = $pdo->prepare("
            SELECT i.*, c.`landlordID`, c.`tenantID`, r.`roomName`, m.`motelName`, ut.`fullName` AS `tenantName`
            FROM `invoice` i
            INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE i.`invoiceID` = ?
            LIMIT 1
        ");
        $stmt->execute([$invoiceID]);
        $inv = $stmt->fetch();

        if (!$inv) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hóa đơn cần thanh toán.'], 404);
        }
        if (($inv['status'] ?? '') === 'paid') {
            jsonResponse(['success' => false, 'message' => 'Hóa đơn này đã được thanh toán trước đó!'], 409);
        }
        if ($roleID === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — không xác nhận thu tiền thay Chủ trọ.'], 403);
        }
        if ((int)$inv['tenantID'] !== $uid && (int)$inv['landlordID'] !== $uid) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền xác nhận thanh toán cho hóa đơn này.'], 403);
        }

        // Sinh mã giao dịch đối soát duy nhất (`transactionCode` UNIQUE) và lưu vào bảng `payment_transaction`
        $isLandlordConfirm = ($uid === (int)$inv['landlordID'] || $roleID === 1);
        $gatewayParam = trim((string)getInvParam('gateway', $jsonBody, ''));
        $transferNote = trim((string)getInvParam('transferNote', $jsonBody, ''));
        $gatewayLabel = $gatewayParam !== ''
            ? $gatewayParam
            : ($isLandlordConfirm ? 'Tiền mặt (Chủ trọ thu trực tiếp)' : 'MoMo / VietQR');
        $prefix = $isLandlordConfirm ? 'CASH-' : 'MOMO-';
        $txCode = $prefix . date('YmdHis') . '-HD' . $invoiceID . '-' . strtoupper(bin2hex(random_bytes(2)));
        $paidAmount = (float)$inv['totalAmount'];
        $transferContent = $transferNote !== ''
            ? mb_substr("SHHD{$invoiceID} - {$transferNote}", 0, 250, 'UTF-8')
            : "SHHD{$invoiceID} T{$inv['billingMonth']}";

        $pdo->prepare("
            INSERT INTO `payment_transaction`
                (`invoiceID`, `gateway`, `transactionCode`, `transferAmount`, `transferContent`, `status`, `rawPayload`, `createdAt`)
            VALUES (?, ?, ?, ?, ?, 'success', ?, NOW())
        ")->execute([
            $invoiceID,
            $gatewayLabel,
            $txCode,
            $paidAmount,
            $transferContent,
            json_encode(['confirmedByUserID' => $uid, 'gateway' => $gatewayLabel], JSON_UNESCAPED_UNICODE),
        ]);

        $stmtPay = $pdo->prepare("
            UPDATE `invoice`
            SET `status` = 'paid', `transactionCode` = ?, `paidAt` = NOW()
            WHERE `invoiceID` = ?
        ");
        $stmtPay->execute([$txCode, $invoiceID]);

        // Gửi thông báo cho Chủ trọ và Người thuê
        $amountFmt = number_format($paidAmount, 0, ',', '.') . 'đ';
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$inv['landlordID'],
            "Đã thu tiền Hóa đơn #{$invoiceID} ({$inv['roomName']})",
            "Hóa đơn tháng {$inv['billingMonth']} ({$amountFmt}) của {$inv['tenantName']} đã được gạch nợ ({$gatewayLabel}). Mã giao dịch: {$txCode}."
        ]);

        if ((int)$inv['tenantID'] !== (int)$inv['landlordID']) {
            $pdo->prepare('
                INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
                VALUES (?, ?, ?, 0, NOW())
            ')->execute([
                (int)$inv['tenantID'],
                "Thanh toán thành công Hóa đơn #{$invoiceID} ({$inv['roomName']})",
                "Hệ thống đã ghi nhận thanh toán {$amountFmt} cho kỳ {$inv['billingMonth']} ({$gatewayLabel}). Mã đối soát: {$txCode}."
            ]);
        }

        writeAuditLog(
            $pdo,
            $uid,
            'PAY_INVOICE_CONFIRMED',
            "Xác nhận thanh toán Hóa đơn #{$invoiceID} ({$inv['roomName']} - kỳ {$inv['billingMonth']}) số tiền {$amountFmt} qua {$gatewayLabel} — Mã GD: {$txCode}"
        );

        jsonResponse([
            'success'         => true,
            'transactionCode' => $txCode,
            'message'         => "Đã xác nhận thanh toán & lưu lịch sử giao dịch! Mã đối soát: {$txCode}",
        ]);
        break;

    /* ==========================================================================
       5. XÓA HÓA ĐƠN CHƯA THANH TOÁN (CHỦ TRỌ)
       ========================================================================== */
    case 'delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];
        $invoiceID = (int)getInvParam('invoiceID', $jsonBody, 0);

        $stmt = $pdo->prepare('SELECT i.*, c.`landlordID` FROM `invoice` i INNER JOIN `contract` c ON c.`contractID` = i.`contractID` WHERE i.`invoiceID` = ? LIMIT 1');
        $stmt->execute([$invoiceID]);
        $inv = $stmt->fetch();

        if (!$inv) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hóa đơn.'], 404);
        }
        if ($roleID === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — không xóa hóa đơn thay Chủ trọ.'], 403);
        }
        if ((int)$inv['landlordID'] !== $uid) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền xóa hóa đơn này.'], 403);
        }
        if (($inv['status'] ?? '') === 'paid') {
            jsonResponse(['success' => false, 'message' => 'Không thể xóa hóa đơn đã thanh toán!'], 409);
        }

        $pdo->prepare('DELETE FROM `invoice` WHERE `invoiceID` = ?')->execute([$invoiceID]);
        writeAuditLog($pdo, $uid, 'DELETE_INVOICE', "Xóa hóa đơn chưa thanh toán #{$invoiceID} (kỳ {$inv['billingMonth']})");

        jsonResponse(['success' => true, 'message' => "Đã xóa Hóa đơn #{$invoiceID}."]);
        break;

    /* ==========================================================================
       6. CẤU HÌNH TÀI KHOẢN NGÂN HÀNG NHẬN TIỀN RIÊNG CỦA TỪNG CHỦ TRỌ (VIETQR RIÊNG)
       ========================================================================== */
    case 'get_bank_config':
        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $own = getLandlordBankConfig($uid);
        jsonResponse([
            'success' => true,
            'bank'    => $own,
        ]);
        break;

    case 'save_bank_config':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        if (!in_array($roleID, [1, 2], true)) {
            jsonResponse(['success' => false, 'message' => 'Chỉ tài khoản Chủ trọ mới được cài đặt tài khoản ngân hàng nhận tiền phòng.'], 403);
        }

        $bankCode = strtoupper((string)getInvParam('bankCode', $jsonBody, ''));
        $accountNumber = preg_replace('/[^0-9A-Za-z]/', '', (string)getInvParam('accountNumber', $jsonBody, ''));
        $accountName = strtoupper((string)getInvParam('accountName', $jsonBody, ''));

        if ($bankCode === '' || strlen($accountNumber) < 6) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Ngân hàng và nhập Số tài khoản hợp lệ (tối thiểu 6 ký tự)!'], 422);
        }

        saveLandlordBankConfig($uid, $bankCode, $accountNumber, $accountName);
        writeAuditLog($pdo, $uid, 'UPDATE_LANDLORD_PAYOUT_BANK', "Chủ trọ #{$uid} cập nhật STK nhận chi trả (Payout) từ SecondHome: {$bankCode} - {$accountNumber} ({$accountName})");

        jsonResponse([
            'success' => true,
            'bank'    => getLandlordBankConfig($uid),
            'message' => "Đã lưu tài khoản nhận chi trả Payout ({$bankCode} - {$accountNumber})! SecondHome sẽ đối soát tiền thu hộ tự động và chuyển trả về tài khoản này.",
        ]);
        break;

    /* ==========================================================================
       7. LẤY / LƯU CHỈ SỐ ĐIỆN NƯỚC NHÁP THEO THÁNG & XUẤT HÓA ĐƠN HÀNG LOẠT (CHỈ CHỦ TRỌ)
          - Lưu trữ an toàn tại `Data/meter_drafts.json` (bảo vệ bởi `Data/.htaccess`, 0 bảng mới)
          - Khóa phân quyền RBAC chặt chẽ: chỉ `roleID = 2` (Chủ trọ sở hữu hợp đồng), chặn Admin & Người thuê (403)
       ========================================================================== */
    case 'get_meter_drafts':
        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];
        if ($roleID !== 2) {
            jsonResponse(['success' => true, 'drafts' => []]);
        }
        $monthFilter = trim((string)getInvParam('billingMonth', $jsonBody, ''));
        $store = loadMeterDraftsStore();
        $myDrafts = $store[(string)$uid] ?? [];
        if ($monthFilter !== '') {
            jsonResponse([
                'success'      => true,
                'billingMonth' => $monthFilter,
                'drafts'       => $myDrafts[$monthFilter] ?? new stdClass()
            ]);
        }
        jsonResponse([
            'success' => true,
            'drafts'  => $myDrafts
        ]);
        break;

    case 'save_meter_drafts':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }
        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];
        if ($roleID === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở Chế độ Giám sát (chỉ xem), không được ghi chỉ số điện nước thay Chủ trọ.'], 403);
        }
        if ($roleID !== 2) {
            jsonResponse(['success' => false, 'message' => 'Chỉ tài khoản Chủ trọ mới được ghi chỉ số điện nước hàng loạt.'], 403);
        }
        enforceRateLimit("meter_draft_save_{$uid}", 25, 60, 'Lưu nháp chỉ số điện nước', $pdo, $uid);

        $billingMonth = (string)getInvParam('billingMonth', $jsonBody, '');
        if (!preg_match('/^\d{4}-\d{2}$/', $billingMonth)) {
            jsonResponse(['success' => false, 'message' => 'Kỳ hóa đơn không hợp lệ (định dạng YYYY-MM).'], 422);
        }
        $entries = $jsonBody['entries'] ?? [];
        if (!is_array($entries) || count($entries) > 80) {
            jsonResponse(['success' => false, 'message' => 'Danh sách chỉ số gửi lên không hợp lệ.'], 422);
        }

        // Chỉ chấp nhận các hợp đồng thuộc quyền sở hữu của chính Chủ trọ đang đăng nhập (chống IDOR)
        $stmtOwned = $pdo->prepare("SELECT `contractID` FROM `contract` WHERE `landlordID` = ? AND `status` IN ('active', 'termination_requested')");
        $stmtOwned->execute([$uid]);
        $ownedMap = array_flip(array_map('intval', $stmtOwned->fetchAll(PDO::FETCH_COLUMN)));

        $store = loadMeterDraftsStore();
        $lk = (string)$uid;
        if (!isset($store[$lk]) || !is_array($store[$lk])) {
            $store[$lk] = [];
        }
        if (!isset($store[$lk][$billingMonth]) || !is_array($store[$lk][$billingMonth])) {
            $store[$lk][$billingMonth] = [];
        }

        $savedCount = 0;
        foreach ($entries as $item) {
            if (!is_array($item)) {
                continue;
            }
            $cid = (int)($item['contractID'] ?? 0);
            if ($cid <= 0 || !isset($ownedMap[$cid])) {
                continue;
            }
            $oldElec = max(0, (int)($item['oldElectricity'] ?? 0));
            $newElec = max(0, (int)($item['newElectricity'] ?? 0));
            $elecPrice = max(0.0, (float)($item['electricityPrice'] ?? 3500));
            $oldWater = max(0, (int)($item['oldWater'] ?? 0));
            $newWater = max(0, (int)($item['newWater'] ?? 0));
            $waterPrice = max(0.0, (float)($item['waterPrice'] ?? 15000));
            $addCharges = max(0.0, (float)($item['additionalCharges'] ?? 0));
            $note = mb_substr(trim((string)($item['note'] ?? '')), 0, 120, 'UTF-8');

            $store[$lk][$billingMonth][(string)$cid] = [
                'contractID'        => $cid,
                'oldElectricity'    => $oldElec,
                'newElectricity'    => $newElec,
                'electricityPrice'  => $elecPrice,
                'oldWater'          => $oldWater,
                'newWater'          => $newWater,
                'waterPrice'        => $waterPrice,
                'additionalCharges' => $addCharges,
                'note'              => $note,
                'updatedAt'         => date('Y-m-d H:i:s'),
            ];
            $savedCount++;
        }

        saveMeterDraftsStore($store);
        writeAuditLog($pdo, $uid, 'SAVE_METER_DRAFTS', "Chủ trọ lưu nháp chỉ số điện nước kỳ {$billingMonth} cho {$savedCount} phòng.");

        jsonResponse([
            'success'      => true,
            'savedCount'   => $savedCount,
            'billingMonth' => $billingMonth,
            'drafts'       => $store[$lk][$billingMonth],
            'message'      => "Đã lưu tạm chỉ số điện nước & phụ phí kỳ {$billingMonth} cho {$savedCount} phòng! Khi bạn chọn phòng lập hóa đơn lẻ, số liệu sẽ tự động điền sẵn."
        ]);
        break;

    case 'batch_create':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }
        $actor = getCurrentInvoiceActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];
        if ($roleID === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở Chế độ Giám sát (chỉ xem), không được xuất hóa đơn hàng loạt thay Chủ trọ.'], 403);
        }
        if ($roleID !== 2) {
            jsonResponse(['success' => false, 'message' => 'Chỉ tài khoản Chủ trọ mới được xuất hóa đơn hàng loạt.'], 403);
        }
        enforceRateLimit("invoice_batch_{$uid}", 10, 60, 'Xuất hóa đơn hàng loạt', $pdo, $uid);

        $billingMonth = (string)getInvParam('billingMonth', $jsonBody, '');
        if (!preg_match('/^\d{4}-\d{2}$/', $billingMonth)) {
            jsonResponse(['success' => false, 'message' => 'Kỳ hóa đơn không hợp lệ (định dạng YYYY-MM).'], 422);
        }
        $entries = $jsonBody['entries'] ?? [];
        if (!is_array($entries) || empty($entries) || count($entries) > 50) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn ít nhất 1 phòng (tối đa 50 phòng/lần) để xuất hóa đơn hàng loạt.'], 422);
        }

        $createdList = [];
        $skippedList = [];
        $store = loadMeterDraftsStore();
        $draftChanged = false;

        foreach ($entries as $item) {
            if (!is_array($item)) {
                continue;
            }
            $cid = (int)($item['contractID'] ?? 0);
            if ($cid <= 0) {
                continue;
            }

            $stmtC = $pdo->prepare("
                SELECT c.*, r.`roomName`, m.`motelName`,
                       ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`, ul.`email` AS `landlordEmail`,
                       ut.`fullName` AS `tenantName`
                FROM `contract` c
                INNER JOIN `room` r ON r.`roomID` = c.`roomID`
                INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
                LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
                LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
                WHERE c.`contractID` = ? AND c.`landlordID` = ? AND c.`status` IN ('active', 'termination_requested')
                LIMIT 1
            ");
            $stmtC->execute([$cid, $uid]);
            $c = $stmtC->fetch();
            if (!$c) {
                $skippedList[] = "HĐ #{$cid}: Không thuộc quyền sở hữu hoặc không còn hiệu lực.";
                continue;
            }

            $stmtDup = $pdo->prepare('SELECT `invoiceID` FROM `invoice` WHERE `contractID` = ? AND `billingMonth` = ? LIMIT 1');
            $stmtDup->execute([$cid, $billingMonth]);
            if ($stmtDup->fetch()) {
                $skippedList[] = "{$c['roomName']}: Đã có hóa đơn kỳ {$billingMonth}.";
                continue;
            }

            $oldElec = max(0, (int)($item['oldElectricity'] ?? 0));
            $newElec = max(0, (int)($item['newElectricity'] ?? 0));
            $elecPrice = max(0.0, (float)($item['electricityPrice'] ?? 3500));
            $oldWater = max(0, (int)($item['oldWater'] ?? 0));
            $newWater = max(0, (int)($item['newWater'] ?? 0));
            $waterPrice = max(0.0, (float)($item['waterPrice'] ?? 15000));
            $addCharges = max(0.0, (float)($item['additionalCharges'] ?? 0));

            if ($newElec < $oldElec || $newWater < $oldWater) {
                $skippedList[] = "{$c['roomName']}: Chỉ số điện/nước mới nhỏ hơn chỉ số cũ.";
                continue;
            }

            $rawTicketIds = is_array($item['billedTicketIds'] ?? null) ? $item['billedTicketIds'] : [];
            $cleanTicketIds = array_values(array_unique(array_filter(array_map('intval', $rawTicketIds), static fn($id) => $id > 0)));
            if (!empty($cleanTicketIds)) {
                $phT = implode(',', array_fill(0, count($cleanTicketIds), '?'));
                $stmtTkSum = $pdo->prepare("
                    SELECT `repairCost`, `tenantSharePercent`
                    FROM `ticket`
                    WHERE `ticketID` IN ({$phT})
                      AND `roomID` = ? AND `tenantID` = ?
                      AND `status` = 'resolved' AND `billedInvoiceID` IS NULL
                ");
                $stmtTkSum->execute(array_merge($cleanTicketIds, [(int)$c['roomID'], (int)$c['tenantID']]));
                $minTkSum = 0.0;
                foreach ($stmtTkSum->fetchAll() as $tkRow) {
                    $minTkSum += round((float)$tkRow['repairCost'] * (int)$tkRow['tenantSharePercent'] / 100);
                }
                if ($minTkSum > 0 && $addCharges < $minTkSum) {
                    $addCharges = $minTkSum;
                }
            }

            $rentPrice = (float)$c['rentPrice'];
            $totalAmount = $rentPrice + (($newElec - $oldElec) * $elecPrice) + (($newWater - $oldWater) * $waterPrice) + $addCharges;

            $stmtIns = $pdo->prepare("
                INSERT INTO `invoice`
                    (`contractID`, `billingMonth`, `oldElectricity`, `newElectricity`, `electricityPrice`,
                     `oldWater`, `newWater`, `waterPrice`, `additionalCharges`, `totalAmount`, `qrMomoUrl`, `status`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 'unpaid')
            ");
            $stmtIns->execute([
                $cid, $billingMonth, $oldElec, $newElec, $elecPrice,
                $oldWater, $newWater, $waterPrice, $addCharges, $totalAmount
            ]);
            $newInvId = (int)$pdo->lastInsertId();

            $qrUrl = buildMomoQrUrl(
                (string)($c['landlordPhone'] ?? ''),
                (string)($c['landlordName'] ?? 'Chu tro SecondHome'),
                (string)($c['landlordEmail'] ?? ''),
                $totalAmount,
                $newInvId,
                $billingMonth
            );
            $pdo->prepare('UPDATE `invoice` SET `qrMomoUrl` = ? WHERE `invoiceID` = ?')->execute([$qrUrl, $newInvId]);

            if (!empty($cleanTicketIds)) {
                $phT = implode(',', array_fill(0, count($cleanTicketIds), '?'));
                $stmtLinkTk = $pdo->prepare("
                    UPDATE `ticket`
                    SET `billedInvoiceID` = ?
                    WHERE `ticketID` IN ({$phT})
                      AND `roomID` = ? AND `tenantID` = ?
                      AND `status` = 'resolved' AND `billedInvoiceID` IS NULL
                ");
                $stmtLinkTk->execute(array_merge([$newInvId], $cleanTicketIds, [(int)$c['roomID'], (int)$c['tenantID']]));
            }

            $pdo->prepare('
                INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
                VALUES (?, ?, ?, 0, NOW())
            ')->execute([
                (int)$c['tenantID'],
                "Hóa đơn tiền phòng tháng {$billingMonth} ({$c['roomName']})",
                "Tổng thanh toán: " . number_format($totalAmount, 0, ',', '.') . "đ (Phòng: " . number_format($rentPrice, 0, ',', '.') . "đ, Điện: " . ($newElec - $oldElec) . " kWh, Nước: " . ($newWater - $oldWater) . " khối). Vào mục Hóa đơn để quét mã VietQR (SePay) thanh toán tự động!"
            ]);

            if (isset($store[(string)$uid][$billingMonth][(string)$cid])) {
                unset($store[(string)$uid][$billingMonth][(string)$cid]);
                $draftChanged = true;
            }

            $createdList[] = [
                'invoiceID'   => $newInvId,
                'contractID'  => $cid,
                'roomName'    => $c['roomName'],
                'totalAmount' => $totalAmount
            ];
        }

        if ($draftChanged) {
            if (empty($store[(string)$uid][$billingMonth])) {
                unset($store[(string)$uid][$billingMonth]);
            }
            saveMeterDraftsStore($store);
        }

        if (!empty($createdList)) {
            $roomNamesSummary = implode(', ', array_map(static fn($x) => "#{$x['invoiceID']} ({$x['roomName']})", $createdList));
            writeAuditLog(
                $pdo,
                $uid,
                'BATCH_CREATE_INVOICES',
                "Xuất hàng loạt " . count($createdList) . " hóa đơn kỳ {$billingMonth}: {$roomNamesSummary}"
            );
        }

        jsonResponse([
            'success'      => !empty($createdList),
            'createdCount' => count($createdList),
            'skippedCount' => count($skippedList),
            'created'      => $createdList,
            'skipped'      => $skippedList,
            'message'      => !empty($createdList)
                ? "Đã xuất thành công " . count($createdList) . " hóa đơn kỳ {$billingMonth} kèm mã VietQR & thông báo tới người thuê" . (!empty($skippedList) ? " (bỏ qua " . count($skippedList) . " phòng)." : "!")
                : ("Không có hóa đơn mới nào được tạo. " . implode(' ', $skippedList))
        ], !empty($createdList) ? 200 : 422);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API hóa đơn không được hỗ trợ.'], 400);
}
