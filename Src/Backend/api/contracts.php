<?php
/**
 * SecondHome - Electronic Contract Management & Online Signing API
 * File: Src/Backend/api/contracts.php
 * Kết nối trực tiếp MySQL: `contract`, `room`, `motel`, `user`, `notification`, `auditlog`
 * Bám sát Đặc tả Mục 2.3 (Chủ trọ tạo đề xuất hợp đồng, kết thúc hợp đồng tự giải phóng phòng, xuất PDF)
 * & Mục 3.2 (Người thuê nhận lời mời thuê, Chấp nhận & Ký online bằng chữ ký tay + OTP, hoặc Từ chối)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/search_alert_dispatcher.php';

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

function getContractParam(string $key, array $jsonBody, $default = '')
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

function getCurrentContractActor(PDO $pdo, array $jsonBody): array
{
    return requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản để sử dụng chức năng Hợp đồng!');
}

function sendContractOtpEmail(string $toEmail, string $tenantName, string $otpCode, string $roomName, string $motelName): array
{
    return sendOtpEmail($toEmail, $tenantName, $otpCode, 'contract');
}

function fetchContractsWithDetails(PDO $pdo, string $whereSql, array $params, int $viewerID = 0): array
{
    $stmt = $pdo->prepare("
        SELECT
            c.*,
            r.`roomName`, r.`area` AS `roomArea`, r.`price` AS `roomBasePrice`, r.`status` AS `roomStatus`,
            m.`motelID`, m.`motelName`, m.`address` AS `motelAddress`,
            ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`, ul.`email` AS `landlordEmail`, ul.`cccd` AS `landlordCccd`,
            ut.`fullName` AS `tenantName`, ut.`phone` AS `tenantPhone`, ut.`email` AS `tenantEmail`, ut.`username` AS `tenantUsername`, ut.`cccd` AS `tenantCccd`
        FROM `contract` c
        INNER JOIN `room` r ON r.`roomID` = c.`roomID`
        INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
        LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
        LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
        WHERE {$whereSql}
        ORDER BY FIELD(c.`status`, 'pending', 'termination_requested', 'active', 'rejected', 'terminated', 'cancelled'), c.`contractID` DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Đếm công nợ hóa đơn chưa thanh toán (`invoice.status <> 'paid'`) cho từng hợp đồng
    $unpaidMap = [];
    if (!empty($rows)) {
        $cIds = array_map(static fn($rw) => (int)$rw['contractID'], $rows);
        $phC = implode(',', array_fill(0, count($cIds), '?'));
        $stmtUnpaid = $pdo->prepare("
            SELECT `contractID`, COUNT(*) AS `cnt`, COALESCE(SUM(`totalAmount`), 0) AS `sumAmt`
            FROM `invoice`
            WHERE `contractID` IN ({$phC}) AND `status` <> 'paid'
            GROUP BY `contractID`
        ");
        $stmtUnpaid->execute($cIds);
        foreach ($stmtUnpaid->fetchAll() as $uRow) {
            $unpaidMap[(int)$uRow['contractID']] = [
                'count' => (int)$uRow['cnt'],
                'total' => (float)$uRow['sumAmt'],
            ];
        }
    }

    // Lấy điểm uy tín cá nhân (`review.motelID IS NULL`) & đánh giá 2 chiều của viewer
    $repMap = [];
    $myReviewMap = [];
    if (!empty($rows)) {
        $uIds = [];
        foreach ($rows as $rw) {
            $uIds[(int)$rw['landlordID']] = true;
            $uIds[(int)$rw['tenantID']] = true;
        }
        $idList = array_keys($uIds);
        $ph = implode(',', array_fill(0, count($idList), '?'));
        $stmtRep = $pdo->prepare("
            SELECT `targetUserID`, ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
            FROM `review`
            WHERE `motelID` IS NULL AND `targetUserID` IN ({$ph})
            GROUP BY `targetUserID`
        ");
        $stmtRep->execute($idList);
        foreach ($stmtRep->fetchAll() as $rp) {
            $repMap[(int)$rp['targetUserID']] = [
                'avgRating'   => (float)$rp['avgRating'],
                'reviewCount' => (int)$rp['reviewCount'],
            ];
        }

        if ($viewerID > 0) {
            $stmtMy = $pdo->prepare("
                SELECT `targetUserID`, `rating`, `comment`, DATE_FORMAT(`createdAt`, '%d/%m/%Y') AS `createdAt`
                FROM `review`
                WHERE `motelID` IS NULL AND `reviewerID` = ? AND `targetUserID` IN ({$ph})
            ");
            $stmtMy->execute(array_merge([$viewerID], $idList));
            foreach ($stmtMy->fetchAll() as $mr) {
                $myReviewMap[(int)$mr['targetUserID']] = [
                    'rating'    => (int)$mr['rating'],
                    'comment'   => (string)$mr['comment'],
                    'createdAt' => (string)$mr['createdAt'],
                ];
            }
        }
    }

    $result = [];
    foreach ($rows as $row) {
        $lid = (int)$row['landlordID'];
        $tid = (int)$row['tenantID'];
        $peerId = ($viewerID === $lid) ? $tid : (($viewerID === $tid) ? $lid : 0);
        $stVal = (string)($row['status'] ?? 'pending');
        $dayEndRaw = (string)($row['dayEnd'] ?? '');
        $daysRemaining = null;
        $expiryState = null;

        if ($dayEndRaw !== '' && in_array($stVal, ['active', 'termination_requested'], true)) {
            $todayTs = strtotime(date('Y-m-d'));
            $endTs = strtotime($dayEndRaw);
            if ($endTs !== false && $todayTs !== false) {
                $daysRemaining = (int)floor(($endTs - $todayTs) / 86400);
                if ($daysRemaining < 0) {
                    $expiryState = 'expired';
                } elseif ($daysRemaining <= 15) {
                    $expiryState = 'expiring_soon';
                } else {
                    $expiryState = 'ok';
                }

                // Tự động đẩy thông báo nhắc sắp hết hạn (<= 15 ngày) hoặc cảnh báo quá hạn (mỗi mốc chỉ gửi 1 lần cho mỗi bên)
                if ($expiryState === 'expiring_soon' || $expiryState === 'expired') {
                    $cid = (int)$row['contractID'];
                    $endFmt = date('d/m/Y', $endTs);
                    $isExp = $expiryState === 'expired';
                    $notifTitle = $isExp
                        ? "Cảnh báo quá hạn Hợp đồng #{$cid} ({$row['roomName']}) — ngày {$endFmt}"
                        : "Nhắc sắp hết hạn Hợp đồng #{$cid} ({$row['roomName']}) — ngày {$endFmt}";
                    $notifContentLandlord = $isExp
                        ? "Hợp đồng #{$cid} phòng {$row['roomName']} ({$row['motelName']}) đã quá hạn " . abs($daysRemaining) . " ngày (hết hạn {$endFmt}). Vui lòng bấm Gia hạn nếu khách ở tiếp, hoặc chốt hóa đơn tháng cuối để Thanh lý hợp đồng."
                        : "Hợp đồng #{$cid} phòng {$row['roomName']} ({$row['motelName']}) sẽ hết hạn sau {$daysRemaining} ngày ({$endFmt}). Hãy trao đổi với {$row['tenantName']} để Gia hạn hoặc chuẩn bị chốt điện nước trả phòng.";
                    $notifContentTenant = $isExp
                        ? "Hợp đồng #{$cid} phòng {$row['roomName']} ({$row['motelName']}) đã quá hạn " . abs($daysRemaining) . " ngày (hết hạn {$endFmt}). Vui lòng liên hệ Chủ trọ {$row['landlordName']} để gia hạn hoặc hoàn tất thủ tục trả phòng."
                        : "Hợp đồng #{$cid} phòng {$row['roomName']} ({$row['motelName']}) sẽ hết hạn sau {$daysRemaining} ngày ({$endFmt}). Hãy liên hệ Chủ trọ {$row['landlordName']} nếu muốn gia hạn hoặc gửi yêu cầu trả phòng.";

                    try {
                        $stmtDupN = $pdo->prepare('SELECT 1 FROM `notification` WHERE `recipientID` = ? AND `title` = ? LIMIT 1');
                        $stmtInsN = $pdo->prepare('INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`) VALUES (?, ?, ?, 0, NOW())');

                        $stmtDupN->execute([$lid, $notifTitle]);
                        if (!$stmtDupN->fetch()) {
                            $stmtInsN->execute([$lid, $notifTitle, $notifContentLandlord]);
                        }
                        $stmtDupN->execute([$tid, $notifTitle]);
                        if (!$stmtDupN->fetch()) {
                            $stmtInsN->execute([$tid, $notifTitle, $notifContentTenant]);
                        }
                    } catch (Throwable $e) {
                        // Bỏ qua lỗi phụ khi đẩy nhắc nhở tự động
                    }
                }
            }
        }

        $result[] = [
            'contractID'         => (int)$row['contractID'],
            'roomID'             => (int)$row['roomID'],
            'motelID'            => (int)$row['motelID'],
            'landlordID'         => $lid,
            'tenantID'           => $tid,
            'roomName'           => $row['roomName'],
            'roomArea'           => (float)$row['roomArea'],
            'roomStatus'         => $row['roomStatus'],
            'motelName'          => $row['motelName'],
            'motelAddress'       => $row['motelAddress'],
            'landlordName'       => $row['landlordName'] ?? 'Chủ trọ',
            'landlordPhone'      => $row['landlordPhone'] ?? '',
            'landlordEmail'      => $row['landlordEmail'] ?? '',
            'landlordCccd'       => $row['landlordCccd'] ?? '',
            'tenantName'         => $row['tenantName'] ?? 'Người thuê',
            'tenantUsername'     => $row['tenantUsername'] ?? '',
            'tenantPhone'        => $row['tenantPhone'] ?? '',
            'tenantEmail'        => $row['tenantEmail'] ?? '',
            'tenantCccd'         => $row['tenantCccd'] ?? '',
            'deposit'            => (float)$row['deposit'],
            'rentPrice'          => (float)$row['rentPrice'],
            'paymentCycle'       => (int)($row['paymentCycle'] ?? 1),
            'dayStart'           => $row['dayStart'],
            'dayEnd'             => $row['dayEnd'],
            'daysRemaining'      => $daysRemaining,
            'expiryState'        => $expiryState,
            'signatureUrl'       => $row['pdfUrl'] ?: null,
            'hasOtp'             => !empty($row['otpCode']),
            'status'             => $stVal,
            'landlordReputation' => $repMap[$lid] ?? ['avgRating' => null, 'reviewCount' => 0],
            'tenantReputation'   => $repMap[$tid] ?? ['avgRating' => null, 'reviewCount' => 0],
            'myPeerReview'       => $peerId > 0 ? ($myReviewMap[$peerId] ?? null) : null,
            'unpaidInvoiceCount' => $unpaidMap[(int)$row['contractID']]['count'] ?? 0,
            'unpaidInvoiceTotal' => $unpaidMap[(int)$row['contractID']]['total'] ?? 0.0,
        ];
    }

    return $result;
}

switch ($action) {

    /* ==========================================================================
       1. LẤY DANH SÁCH KHU TRỌ & PHÒNG TRỐNG CỦA CHỦ TRỌ ĐỂ TẠO HỢP ĐỒNG
       ========================================================================== */
    case 'landlord_options':
        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $actorRole = (int)$actor['roleID'];

        if (!in_array($actorRole, [1, 2], true)) {
            jsonResponse(['success' => true, 'motels' => [], 'rooms' => []]);
        }

        $whereMotel = $actorRole === 1 ? "m.`approvalStatus` = 'approved'" : "m.`landlordID` = ? AND m.`approvalStatus` = 'approved'";
        $stmtM = $pdo->prepare("SELECT `motelID`, `motelName`, `address` FROM `motel` m WHERE {$whereMotel} ORDER BY `motelID` DESC");
        $stmtM->execute($actorRole === 1 ? [] : [$actorID]);
        $motels = $stmtM->fetchAll();

        $rooms = [];
        if (!empty($motels)) {
            $mIds = array_map(static fn($m) => (int)$m['motelID'], $motels);
            $ph = implode(',', array_fill(0, count($mIds), '?'));
            $stmtR = $pdo->prepare("
                SELECT `roomID`, `motelID`, `roomName`, `price`, `area`, `status`
                FROM `room`
                WHERE `motelID` IN ({$ph}) AND `deletedAt` IS NULL
                ORDER BY (`status` = 'available') DESC, `roomID` ASC
            ");
            $stmtR->execute($mIds);
            foreach ($stmtR->fetchAll() as $r) {
                $rooms[] = [
                    'roomID'   => (int)$r['roomID'],
                    'motelID'  => (int)$r['motelID'],
                    'roomName' => $r['roomName'],
                    'price'    => (float)$r['price'],
                    'area'     => (float)$r['area'],
                    'status'   => $r['status'],
                ];
            }
        }

        jsonResponse([
            'success' => true,
            'motels'  => $motels,
            'rooms'   => $rooms,
        ]);
        break;

    /* ==========================================================================
       2. TRA CỨU TÀI KHOẢN NGƯỜI THUÊ THEO SĐT / EMAIL / USERNAME
       ========================================================================== */
    case 'find_tenant':
        $actor = getCurrentContractActor($pdo, $jsonBody);
        $query = (string)getContractParam('q', $jsonBody, '');
        if (mb_strlen($query, 'UTF-8') < 2) {
            jsonResponse(['success' => false, 'message' => 'Nhập ít nhất 2 ký tự (SĐT, Email hoặc Tên đăng nhập người thuê).'], 422);
        }

        $like = '%' . $query . '%';
        $stmt = $pdo->prepare("
            SELECT `userID`, `roleID`, `username`, `fullName`, `phone`, `email`, `status`
            FROM `user`
            WHERE `status` = 'active'
              AND (`phone` LIKE ? OR `email` LIKE ? OR `username` LIKE ? OR `fullName` LIKE ?)
            ORDER BY (`roleID` = 3) DESC, `userID` DESC
            LIMIT 8
        ");
        $stmt->execute([$like, $like, $like, $like]);
        $tenants = $stmt->fetchAll();

        // Gắn điểm uy tín cá nhân (`review.motelID IS NULL`) của từng người thuê cho Chủ trọ tham khảo trước khi tạo hợp đồng
        if (!empty($tenants)) {
            $tIds = array_map(static fn($t) => (int)$t['userID'], $tenants);
            $ph = implode(',', array_fill(0, count($tIds), '?'));
            $stmtRep = $pdo->prepare("
                SELECT `targetUserID`, ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
                FROM `review`
                WHERE `motelID` IS NULL AND `targetUserID` IN ({$ph})
                GROUP BY `targetUserID`
            ");
            $stmtRep->execute($tIds);
            $tRepMap = [];
            foreach ($stmtRep->fetchAll() as $rp) {
                $tRepMap[(int)$rp['targetUserID']] = [
                    'avgRating'   => (float)$rp['avgRating'],
                    'reviewCount' => (int)$rp['reviewCount'],
                ];
            }

            // Kiểm tra xem người thuê đó có đang có hợp đồng hiệu lực (`active`/`signed`) ở phòng nào không
            $stmtAct = $pdo->prepare("
                SELECT c.`tenantID`, r.`roomName`, m.`motelName`
                FROM `contract` c
                INNER JOIN `room` r ON r.`roomID` = c.`roomID`
                INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
                WHERE c.`tenantID` IN ({$ph}) AND c.`status` IN ('active', 'signed', 'termination_requested')
                ORDER BY c.`contractID` DESC
            ");
            $stmtAct->execute($tIds);
            $activeRoomsByTenant = [];
            foreach ($stmtAct->fetchAll() as $ac) {
                $tidKey = (int)$ac['tenantID'];
                $activeRoomsByTenant[$tidKey][] = "{$ac['roomName']} ({$ac['motelName']})";
            }

            foreach ($tenants as &$t) {
                $tid = (int)$t['userID'];
                $t['avgRating'] = $tRepMap[$tid]['avgRating'] ?? null;
                $t['reviewCount'] = $tRepMap[$tid]['reviewCount'] ?? 0;
                $actList = $activeRoomsByTenant[$tid] ?? [];
                $t['activeContractsCount'] = count($actList);
                $t['activeRoomSummary'] = implode(', ', array_slice($actList, 0, 2));
            }
            unset($t);
        }

        jsonResponse([
            'success' => true,
            'tenants' => $tenants,
        ]);
        break;

    /* ==========================================================================
       3. LẤY DANH SÁCH HỢP ĐỒNG CỦA NGƯỜI DÙNG HIỆN TẠI (CHỦ TRỌ & NGƯỜI THUÊ)
       ========================================================================== */
    case 'my_contracts':
        $actor = getCurrentContractActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        $asLandlord = in_array($roleID, [1, 2], true)
            ? fetchContractsWithDetails($pdo, $roleID === 1 ? '1=1' : 'c.`landlordID` = ?', $roleID === 1 ? [] : [$uid], $uid)
            : [];

        $asTenant = fetchContractsWithDetails($pdo, 'c.`tenantID` = ?', [$uid], $uid);

        jsonResponse([
            'success'           => true,
            'roleID'            => $roleID,
            'userID'            => $uid,
            'landlordContracts' => $asLandlord,
            'tenantContracts'   => $asTenant,
        ]);
        break;

    /* ==========================================================================
       4. CHỦ TRỌ TẠO & GỬI ĐỀ XUẤT HỢP ĐỒNG ĐẾN NGƯỜI THUÊ
       ========================================================================== */
    case 'create':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $actorRole = (int)$actor['roleID'];

        if (!in_array($actorRole, [1, 2], true)) {
            jsonResponse(['success' => false, 'message' => 'Chỉ Chủ trọ mới có quyền tạo đề xuất hợp đồng.'], 403);
        }

        $roomID = (int)getContractParam('roomID', $jsonBody, 0);
        $tenantID = (int)getContractParam('tenantID', $jsonBody, 0);
        $deposit = (float)preg_replace('/[^0-9.]/', '', (string)getContractParam('deposit', $jsonBody, '0'));
        $rentPrice = (float)preg_replace('/[^0-9.]/', '', (string)getContractParam('rentPrice', $jsonBody, '0'));
        $paymentCycle = max(1, (int)getContractParam('paymentCycle', $jsonBody, 1));
        $dayStart = (string)getContractParam('dayStart', $jsonBody, '');
        $dayEnd = (string)getContractParam('dayEnd', $jsonBody, '');

        if ($roomID <= 0 || $tenantID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Phòng trọ và Tài khoản Người thuê hợp lệ!'], 422);
        }
        if ($rentPrice <= 0 || $deposit < 0) {
            jsonResponse(['success' => false, 'message' => 'Giá thuê phòng phải lớn hơn 0 và tiền cọc không được âm.'], 422);
        }
        if ($dayStart === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayStart)) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Ngày bắt đầu hợp đồng hợp lệ.'], 422);
        }
        if ($dayEnd !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayEnd) || $dayEnd <= $dayStart)) {
            jsonResponse(['success' => false, 'message' => 'Ngày kết thúc hợp đồng phải lớn hơn Ngày bắt đầu.'], 422);
        }

        // Kiểm tra phòng thuộc quyền sở hữu của Chủ trọ và đang trống
        $stmtRoom = $pdo->prepare("
            SELECT r.*, m.`landlordID`, m.`motelName`
            FROM `room` r
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE r.`roomID` = ? AND r.`deletedAt` IS NULL
            LIMIT 1
        ");
        $stmtRoom->execute([$roomID]);
        $room = $stmtRoom->fetch();

        if (!$room) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy phòng trọ hợp lệ.'], 404);
        }
        if ($actorRole === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — chỉ xem & đối soát, không lập hợp đồng thay Chủ trọ.'], 403);
        }
        if ((int)$room['landlordID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền lập hợp đồng cho phòng của Chủ trọ khác.'], 403);
        }
        if (($room['status'] ?? '') !== 'available') {
            jsonResponse(['success' => false, 'message' => 'Phòng này hiện không ở trạng thái "Còn trống", không thể lập hợp đồng mới!'], 409);
        }

        // Kiểm tra phòng đã có hợp đồng pending/active chưa
        $stmtDup = $pdo->prepare("SELECT COUNT(*) AS cnt FROM `contract` WHERE `roomID` = ? AND `status` IN ('pending', 'active')");
        $stmtDup->execute([$roomID]);
        if ((int)$stmtDup->fetch()['cnt'] > 0) {
            jsonResponse(['success' => false, 'message' => 'Phòng này đang có hợp đồng chờ ký hoặc đang có hiệu lực!'], 409);
        }

        // Kiểm tra tài khoản người thuê
        $stmtTenant = $pdo->prepare("SELECT * FROM `user` WHERE `userID` = ? AND `status` = 'active' LIMIT 1");
        $stmtTenant->execute([$tenantID]);
        $tenant = $stmtTenant->fetch();
        if (!$tenant) {
            jsonResponse(['success' => false, 'message' => 'Tài khoản Người thuê không tồn tại hoặc chưa kích hoạt.'], 404);
        }

        // Sinh mã OTP 6 số để Người thuê xác thực ký online
        $otpCode = (string)random_int(100000, 999999);

        $stmtIns = $pdo->prepare("
            INSERT INTO `contract`
                (`roomID`, `landlordID`, `tenantID`, `deposit`, `rentPrice`, `paymentCycle`, `dayStart`, `dayEnd`, `otpCode`, `pdfUrl`, `status`)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 'pending')
        ");
        $stmtIns->execute([
            $roomID,
            (int)$room['landlordID'],
            $tenantID,
            $deposit,
            $rentPrice,
            $paymentCycle,
            $dayStart,
            $dayEnd !== '' ? $dayEnd : null,
            $otpCode,
        ]);
        $contractID = (int)$pdo->lastInsertId();

        // Gửi Email OTP ký hợp đồng tới Người thuê
        $mailRes = ['sent' => false];
        if (!empty($tenant['email'])) {
            $mailRes = sendContractOtpEmail($tenant['email'], $tenant['fullName'], $otpCode, $room['roomName'], $room['motelName']);
        }

        // Gửi thông báo vào bảng `notification` cho Người thuê
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            $tenantID,
            "Lời mời ký Hợp đồng thuê {$room['roomName']} ({$room['motelName']})",
            "Chủ trọ {$actor['fullName']} đã gửi đề xuất hợp đồng #{$contractID} (Giá thuê: " . number_format($rentPrice, 0, ',', '.') . "đ/tháng, Cọc: " . number_format($deposit, 0, ',', '.') . "đ). Vào mục Hợp đồng để xem & ký online!"
        ]);

        writeAuditLog(
            $pdo,
            $actorID,
            'CREATE_CONTRACT',
            "Tạo đề xuất hợp đồng #{$contractID} cho phòng #{$roomID} ({$room['roomName']}) gửi tới người thuê #{$tenantID} ({$tenant['fullName']})"
        );

        jsonResponse([
            'success'    => true,
            'contractID' => $contractID,
            'mailSent'   => !empty($mailRes['sent']),
            'message'    => "Đã gửi đề xuất Hợp đồng #{$contractID} kèm mã OTP ký điện tử tới {$tenant['fullName']} ({$tenant['email']})!",
        ]);
        break;

    /* ==========================================================================
       5. GỬI LẠI MÃ OTP KÝ HỢP ĐỒNG TỚI EMAIL NGƯỜI THUÊ
       ========================================================================== */
    case 'resend_otp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`, ut.`fullName` AS `tenantName`, ut.`email` AS `tenantEmail`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            INNER JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE c.`contractID` = ? AND c.`status` = 'pending'
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hợp đồng đang chờ ký.'], 404);
        }
        if ((int)$c['tenantID'] !== $actorID && (int)$actor['roleID'] !== 1) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền yêu cầu OTP cho hợp đồng này.'], 403);
        }

        $newOtp = (string)random_int(100000, 999999);
        $pdo->prepare('UPDATE `contract` SET `otpCode` = ? WHERE `contractID` = ?')->execute([$newOtp, $contractID]);
        $mailRes = sendContractOtpEmail($c['tenantEmail'], $c['tenantName'], $newOtp, $c['roomName'], $c['motelName']);

        jsonResponse([
            'success'  => true,
            'mailSent' => !empty($mailRes['sent']),
            'message'  => "Đã gửi mã OTP mới tới email {$c['tenantEmail']}. Vui lòng kiểm tra hộp thư!",
        ]);
        break;

    /* ==========================================================================
       6. NGƯỜI THUÊ CHẤP NHẬN & KÝ HỢP ĐỒNG ONLINE (CHỮ KÝ TAY + OTP) -> `active` + `room.occupied`
       ========================================================================== */
    case 'sign_online':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];

        $contractID = (int)getContractParam('contractID', $jsonBody, 0);
        $otpInput = preg_replace('/[^0-9]/', '', (string)getContractParam('otpCode', $jsonBody, ''));
        $signatureData = (string)getContractParam('signatureData', $jsonBody, '');

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE c.`contractID` = ? AND c.`status` = 'pending'
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Hợp đồng không tồn tại hoặc không còn ở trạng thái chờ ký.'], 404);
        }
        if ((int)$c['tenantID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Chỉ đúng Người thuê được mời mới có quyền ký hợp đồng này!'], 403);
        }
        if ($otpInput === '' || $otpInput !== (string)$c['otpCode']) {
            jsonResponse(['success' => false, 'message' => 'Mã OTP ký hợp đồng không chính xác. Vui lòng kiểm tra email hoặc bấm "Gửi lại OTP"!'], 422);
        }

        // Lưu ảnh chữ ký điện tử (PNG base64) vào `img/uploads/signatures/`
        $signatureRelUrl = null;
        if (strpos($signatureData, 'data:image/png;base64,') === 0) {
            $base64 = substr($signatureData, strlen('data:image/png;base64,'));
            $bin = base64_decode($base64, true);
            if ($bin !== false && strlen($bin) > 100) {
                $sigDir = dirname(__DIR__, 3) . '/img/uploads/signatures';
                if (!is_dir($sigDir)) {
                    @mkdir($sigDir, 0775, true);
                }
                $sigFile = 'sig_c' . $contractID . '_' . time() . '.png';
                if (@file_put_contents($sigDir . '/' . $sigFile, $bin) !== false) {
                    $signatureRelUrl = 'img/uploads/signatures/' . $sigFile;
                }
            }
        }

        if ($signatureRelUrl === null) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng ký tên vào khung chữ ký điện tử trước khi xác nhận!'], 422);
        }

        // Cập nhật Hợp đồng -> active & khóa Phòng -> occupied trong cùng transaction
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE `contract` SET `status` = 'active', `pdfUrl` = ?, `otpCode` = NULL WHERE `contractID` = ?")
                ->execute([$signatureRelUrl, $contractID]);
            $pdo->prepare("UPDATE `room` SET `status` = 'occupied' WHERE `roomID` = ?")
                ->execute([(int)$c['roomID']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'Lỗi lưu trạng thái ký hợp đồng vào CSDL.'], 500);
        }

        // Thông báo cho Chủ trọ
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$c['landlordID'],
            "Người thuê đã ký Hợp đồng #{$contractID} ({$c['roomName']})",
            "{$actor['fullName']} đã chấp nhận và ký online hợp đồng thuê {$c['roomName']} ({$c['motelName']}). Phòng đã tự động chuyển sang trạng thái Đã thuê."
        ]);

        writeAuditLog(
            $pdo,
            $actorID,
            'SIGN_CONTRACT_ONLINE',
            "Người thuê ký online Hợp đồng #{$contractID} ({$c['roomName']} - {$c['motelName']}), phòng chuyển sang occupied"
        );

        jsonResponse([
            'success' => true,
            'message' => "Ký Hợp đồng #{$contractID} thành công! Hợp đồng đã có hiệu lực và bạn có thể xuất bản PDF bất cứ lúc nào.",
        ]);
        break;

    /* ==========================================================================
       7. NGƯỜI THUÊ TỪ CHỐI ĐỀ XUẤT HỢP ĐỒNG (`rejected`)
       ========================================================================== */
    case 'reject':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);
        $reason = (string)getContractParam('reason', $jsonBody, '');

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE c.`contractID` = ? AND c.`status` = 'pending'
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Hợp đồng không tồn tại hoặc không còn ở trạng thái chờ duyệt.'], 404);
        }
        if ((int)$c['tenantID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền từ chối hợp đồng này.'], 403);
        }

        $pdo->prepare("UPDATE `contract` SET `status` = 'rejected', `otpCode` = NULL WHERE `contractID` = ?")->execute([$contractID]);

        $reasonNote = $reason !== '' ? " Lý do: \"{$reason}\"." : '';
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$c['landlordID'],
            "Đề xuất Hợp đồng #{$contractID} ({$c['roomName']}) bị từ chối",
            "Người thuê {$actor['fullName']} đã từ chối đề xuất hợp đồng thuê {$c['roomName']}.{$reasonNote}"
        ]);

        writeAuditLog($pdo, $actorID, 'REJECT_CONTRACT', "Từ chối đề xuất hợp đồng #{$contractID} ({$c['roomName']}).{$reasonNote}");

        jsonResponse([
            'success' => true,
            'message' => "Đã từ chối đề xuất Hợp đồng #{$contractID} và gửi thông báo tới Chủ trọ.",
        ]);
        break;

    /* ==========================================================================
       7B. NGƯỜI THUÊ GỬI YÊU CẦU TRẢ PHÒNG / CHẤM DỨT HỢP ĐỒNG (`termination_requested`)
       ========================================================================== */
    case 'request_terminate':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);
        $expectedDate = trim((string)getContractParam('expectedDate', $jsonBody, ''));
        $reason = trim((string)getContractParam('reason', $jsonBody, ''));

        if (mb_strlen($reason, 'UTF-8') < 3) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập lý do trả phòng (tối thiểu 3 ký tự).'], 422);
        }

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`, ul.`fullName` AS `landlordName`, ul.`email` AS `landlordEmail`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
            WHERE c.`contractID` = ? AND c.`status` = 'active'
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hợp đồng đang hiệu lực để gửi yêu cầu trả phòng.'], 404);
        }
        if ((int)$c['tenantID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không phải người thuê của hợp đồng này.'], 403);
        }

        $pdo->prepare("UPDATE `contract` SET `status` = 'termination_requested' WHERE `contractID` = ?")->execute([$contractID]);

        $dateNote = $expectedDate !== '' ? " Ngày dự kiến trả phòng: {$expectedDate}." : '';
        $notifBody = "Người thuê {$actor['fullName']} yêu cầu chấm dứt Hợp đồng #{$contractID} ({$c['roomName']} - {$c['motelName']}).{$dateNote} Lý do: \"{$reason}\". Vui lòng kiểm tra chốt hóa đơn điện nước cuối cùng trước khi xác nhận thanh lý!";

        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$c['landlordID'],
            "Yêu cầu trả phòng từ Người thuê — Hợp đồng #{$contractID} ({$c['roomName']})",
            $notifBody
        ]);

        // Gửi Email thông báo cho Chủ trọ
        $lEmail = trim((string)($c['landlordEmail'] ?? ''));
        if ($lEmail !== '' && filter_var($lEmail, FILTER_VALIDATE_EMAIL)) {
            $safeLName = htmlspecialchars((string)($c['landlordName'] ?? 'Chủ trọ'), ENT_QUOTES, 'UTF-8');
            $safeTName = htmlspecialchars((string)$actor['fullName'], ENT_QUOTES, 'UTF-8');
            $safeReason = htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
            $safeDate = htmlspecialchars($expectedDate !== '' ? $expectedDate : 'Sớm nhất có thể', ENT_QUOTES, 'UTF-8');
            $html = "
                <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #d2e6ed;border-radius:16px;overflow:hidden;background:#ffffff;color:#001C44;'>
                    <div style='background:linear-gradient(135deg,#001C44,#0C5776,#2D99AE);color:#ffffff;padding:20px 24px;'>
                        <h2 style='margin:0;font-size:19px;'>Yêu cầu trả phòng — Hợp đồng #{$contractID}</h2>
                    </div>
                    <div style='padding:20px 24px;font-size:14px;line-height:1.65;color:#1e293b;'>
                        <p>Xin chào <strong>{$safeLName}</strong>,</p>
                        <p>Người thuê <strong>{$safeTName}</strong> vừa gửi yêu cầu chấm dứt hợp đồng thuê <strong>{$c['roomName']} ({$c['motelName']})</strong>:</p>
                        <div style='background:#fffbeb;border-left:4px solid #f59e0b;padding:12px 14px;border-radius:8px;margin:12px 0;'>
                            <p style='margin:0 0 6px;'><strong>Ngày dự kiến trả phòng:</strong> {$safeDate}</p>
                            <p style='margin:0;'><strong>Lý do:</strong> {$safeReason}</p>
                        </div>
                        <p style='margin-bottom:0;'>Vui lòng vào mục <strong>Hóa đơn</strong> chốt điện nước tháng cuối (nếu có), sau đó vào mục <strong>Hợp đồng</strong> để xác nhận thanh lý & giải phóng phòng.</p>
                    </div>
                </div>
            ";
            sendCustomHtmlEmail($lEmail, (string)($c['landlordName'] ?? 'Chủ trọ'), "[SecondHome] Yêu cầu trả phòng — Hợp đồng #{$contractID} ({$c['roomName']})", $html);
        }

        writeAuditLog($pdo, $actorID, 'REQUEST_TERMINATE_CONTRACT', "Người thuê gửi yêu cầu trả phòng Hợp đồng #{$contractID} ({$c['roomName']}).{$dateNote} Lý do: {$reason}");

        jsonResponse([
            'success' => true,
            'message' => "Đã gửi yêu cầu trả phòng tới Chủ trọ! Hợp đồng #{$contractID} đang chờ Chủ trọ chốt hóa đơn cuối và xác nhận thanh lý.",
        ]);
        break;

    case 'cancel_terminate_request':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            WHERE c.`contractID` = ? AND c.`status` = 'termination_requested'
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();
        if (!$c || (int)$c['tenantID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy yêu cầu trả phòng hợp lệ để hủy.'], 404);
        }

        $pdo->prepare("UPDATE `contract` SET `status` = 'active' WHERE `contractID` = ?")->execute([$contractID]);
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$c['landlordID'],
            "Người thuê đã hủy yêu cầu trả phòng — Hợp đồng #{$contractID}",
            "Người thuê {$actor['fullName']} đã rút lại yêu cầu trả phòng {$c['roomName']}. Hợp đồng tiếp tục có hiệu lực bình thường."
        ]);
        writeAuditLog($pdo, $actorID, 'CANCEL_TERMINATE_REQUEST', "Người thuê hủy yêu cầu trả phòng Hợp đồng #{$contractID} ({$c['roomName']})");

        jsonResponse([
            'success' => true,
            'message' => "Đã hủy yêu cầu trả phòng. Hợp đồng #{$contractID} tiếp tục có hiệu lực bình thường!",
        ]);
        break;

    /* ==========================================================================
       8. CHỦ TRỌ KẾT THÚC / THANH LÝ HỢP ĐỒNG -> KIỂM TRA CÔNG NỢ & GIẢI PHÓNG PHÒNG
       ========================================================================== */
    case 'terminate':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $actorRole = (int)$actor['roleID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`, ut.`fullName` AS `tenantName`, ut.`email` AS `tenantEmail`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE c.`contractID` = ? AND c.`status` IN ('active', 'termination_requested')
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hợp đồng đang có hiệu lực để thanh lý.'], 404);
        }
        if ($actorRole === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — không thanh lý hợp đồng thay Chủ trọ.'], 403);
        }
        if ((int)$c['landlordID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Chỉ Chủ trọ sở hữu hợp đồng mới có quyền kết thúc hợp đồng.'], 403);
        }

        // Kiểm tra công nợ hóa đơn chưa thanh toán trước khi cho thanh lý hợp đồng
        $stmtDebt = $pdo->prepare("
            SELECT COUNT(*) AS `cnt`, COALESCE(SUM(`totalAmount`), 0) AS `sumAmt`
            FROM `invoice`
            WHERE `contractID` = ? AND `status` <> 'paid'
        ");
        $stmtDebt->execute([$contractID]);
        $debt = $stmtDebt->fetch();
        if ($debt && (int)$debt['cnt'] > 0) {
            $debtFmt = number_format((float)$debt['sumAmt'], 0, ',', '.') . 'đ';
            jsonResponse([
                'success' => false,
                'message' => "Chưa thể thanh lý Hợp đồng #{$contractID} vì vẫn còn {$debt['cnt']} hóa đơn chưa thanh toán (tổng công nợ: {$debtFmt}). Vui lòng tất toán hoặc xác nhận thu tiền mặt trong mục Hóa đơn trước!",
            ], 409);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE `contract` SET `status` = 'terminated', `dayEnd` = COALESCE(`dayEnd`, CURDATE()) WHERE `contractID` = ?")
                ->execute([$contractID]);
            $pdo->prepare("UPDATE `room` SET `status` = 'available' WHERE `roomID` = ?")
                ->execute([(int)$c['roomID']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            jsonResponse(['success' => false, 'message' => 'Lỗi khi kết thúc hợp đồng.'], 500);
        }

        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$c['tenantID'],
            "Hợp đồng #{$contractID} ({$c['roomName']}) đã kết thúc",
            "Chủ trọ đã xác nhận kết thúc / thanh lý hợp đồng thuê {$c['roomName']} ({$c['motelName']}). Cảm ơn bạn đã đồng hành cùng SecondHome!"
        ]);

        writeAuditLog($pdo, $actorID, 'TERMINATE_CONTRACT', "Kết thúc hợp đồng #{$contractID} ({$c['roomName']}), tự động giải phóng phòng về available");
        dispatchRoomSearchAlerts($pdo, (int)$c['roomID']);

        jsonResponse([
            'success' => true,
            'message' => "Đã kết thúc Hợp đồng #{$contractID} và tự động giải phóng {$c['roomName']} về trạng thái Còn trống!",
        ]);
        break;

    /* ==========================================================================
       8B. CHỦ TRỌ GIA HẠN NGÀY KẾT THÚC HỢP ĐỒNG (`renew`)
       ========================================================================== */
    case 'renew':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $actorRole = (int)$actor['roleID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);
        $newDayEnd = (string)getContractParam('newDayEnd', $jsonBody, '');

        if ($contractID <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDayEnd)) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Ngày kết thúc gia hạn hợp lệ (YYYY-MM-DD)!'], 422);
        }

        $stmt = $pdo->prepare("
            SELECT c.*, r.`roomName`, m.`motelName`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE c.`contractID` = ? AND c.`status` IN ('active', 'termination_requested')
            LIMIT 1
        ");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hợp đồng đang hiệu lực để gia hạn.'], 404);
        }
        if ($actorRole === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — không gia hạn hợp đồng thay Chủ trọ.'], 403);
        }
        if ((int)$c['landlordID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền gia hạn hợp đồng của khu trọ khác.'], 403);
        }

        $todayStr = date('Y-m-d');
        if ($newDayEnd <= $todayStr) {
            jsonResponse(['success' => false, 'message' => 'Ngày kết thúc gia hạn mới phải lớn hơn ngày hôm nay!'], 422);
        }
        if (!empty($c['dayStart']) && $newDayEnd <= (string)$c['dayStart']) {
            jsonResponse(['success' => false, 'message' => 'Ngày kết thúc mới phải lớn hơn Ngày bắt đầu hợp đồng!'], 422);
        }

        $oldEnd = !empty($c['dayEnd']) ? (string)$c['dayEnd'] : 'Không thời hạn';
        $pdo->prepare("UPDATE `contract` SET `dayEnd` = ?, `status` = 'active' WHERE `contractID` = ?")
            ->execute([$newDayEnd, $contractID]);

        $newEndFmt = date('d/m/Y', strtotime($newDayEnd));
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$c['tenantID'],
            "Hợp đồng #{$contractID} ({$c['roomName']}) đã được gia hạn đến {$newEndFmt}",
            "Chủ trọ đã gia hạn thời hạn hợp đồng thuê {$c['roomName']} ({$c['motelName']}) đến ngày {$newEndFmt}. Chúc bạn tiếp tục có thời gian ở thật thoải mái tại SecondHome!"
        ]);

        writeAuditLog($pdo, $actorID, 'RENEW_CONTRACT', "Gia hạn hợp đồng #{$contractID} ({$c['roomName']}): {$oldEnd} -> {$newDayEnd}");

        jsonResponse([
            'success' => true,
            'message' => "Đã gia hạn Hợp đồng #{$contractID} đến ngày {$newEndFmt} thành công!",
        ]);
        break;

    /* ==========================================================================
       9. CHỦ TRỌ HỦY ĐỀ XUẤT HỢP ĐỒNG CHƯA KÝ (`pending` -> `cancelled`)
       ========================================================================== */
    case 'cancel':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentContractActor($pdo, $jsonBody);
        $actorID = (int)$actor['userID'];
        $actorRole = (int)$actor['roleID'];
        $contractID = (int)getContractParam('contractID', $jsonBody, 0);

        $stmt = $pdo->prepare("SELECT * FROM `contract` WHERE `contractID` = ? AND `status` = 'pending' LIMIT 1");
        $stmt->execute([$contractID]);
        $c = $stmt->fetch();

        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Chỉ có thể hủy đề xuất hợp đồng đang ở trạng thái Chờ ký.'], 404);
        }
        if ($actorRole === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — không hủy đề xuất hợp đồng thay Chủ trọ.'], 403);
        }
        if ((int)$c['landlordID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền hủy đề xuất hợp đồng này.'], 403);
        }

        $pdo->prepare("UPDATE `contract` SET `status` = 'cancelled', `otpCode` = NULL WHERE `contractID` = ?")->execute([$contractID]);
        writeAuditLog($pdo, $actorID, 'CANCEL_CONTRACT', "Chủ trọ hủy đề xuất hợp đồng #{$contractID}");

        jsonResponse([
            'success' => true,
            'message' => "Đã hủy đề xuất Hợp đồng #{$contractID}.",
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API hợp đồng không được hỗ trợ.'], 400);
}
