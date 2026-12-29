<?php
/**
 * SecondHome - Incident Report (Ticket) Management API
 * File: Src/Backend/api/tickets.php
 * Kết nối trực tiếp MySQL: `ticket`, `media`, `contract`, `room`, `motel`, `user`, `notification`, `auditlog`
 * Bám sát Đặc tả Mục 3.2:
 * - Người thuê gửi phiếu báo hỏng thiết bị kèm ảnh chụp (`media.ticketID`) cho phòng đang thuê
 * - Chủ trọ tiếp nhận, phản hồi (`landlordReply`), xác định bên chịu chi phí (`costBearer`) & chi phí (`repairCost`), cập nhật trạng thái (`open` -> `in_progress` -> `resolved`)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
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

function getTicketParam(string $key, array $jsonBody, $default = '')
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

function getCurrentTicketActor(PDO $pdo, array $jsonBody): array
{
    return requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản để sử dụng chức năng Báo cáo sự cố!');
}

function fetchTicketsWithDetails(PDO $pdo, string $whereSql, array $params): array
{
    $stmt = $pdo->prepare("
        SELECT
            t.*,
            r.`roomName`, m.`motelID`, m.`motelName`, m.`address` AS `motelAddress`, m.`landlordID`,
            ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`,
            ut.`fullName` AS `tenantName`, ut.`phone` AS `tenantPhone`, ut.`email` AS `tenantEmail`
        FROM `ticket` t
        INNER JOIN `room` r ON r.`roomID` = t.`roomID`
        INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
        LEFT JOIN `user` ul ON ul.`userID` = m.`landlordID`
        LEFT JOIN `user` ut ON ut.`userID` = t.`tenantID`
        WHERE {$whereSql}
        ORDER BY FIELD(t.`status`, 'open', 'in_progress', 'resolved'), t.`ticketID` DESC
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        return [];
    }

    $ticketIds = array_map(static fn($r) => (int)$r['ticketID'], $rows);
    $ph = implode(',', array_fill(0, count($ticketIds), '?'));
    $stmtMedia = $pdo->prepare("
        SELECT `mediaID`, `ticketID`, `fileType`, `fileUrl`, `uploadedAt`
        FROM `media`
        WHERE `ticketID` IN ({$ph})
        ORDER BY `mediaID` ASC
    ");
    $stmtMedia->execute($ticketIds);

    $mediaByTicket = [];
    foreach ($stmtMedia->fetchAll() as $m) {
        $tid = (int)$m['ticketID'];
        $mediaByTicket[$tid][] = [
            'mediaID'    => (int)$m['mediaID'],
            'fileType'   => $m['fileType'],
            'fileUrl'    => $m['fileUrl'],
            'uploadedAt' => $m['uploadedAt'],
        ];
    }

    $result = [];
    foreach ($rows as $r) {
        $tid = (int)$r['ticketID'];
        $status = (string)($r['status'] ?? 'open');
        $costBearer = $r['costBearer'] ?: null;
        $repairCost = (float)($r['repairCost'] ?? 0);
        $tenantSharePercent = (int)($r['tenantSharePercent'] ?? 0);
        if ($status !== 'resolved' || $costBearer === 'none' || $costBearer === 'landlord') {
            $tenantSharePercent = 0;
        } elseif ($costBearer === 'tenant') {
            $tenantSharePercent = 100;
        }
        $tenantCostAmount = ($status === 'resolved' && $repairCost > 0 && $tenantSharePercent > 0)
            ? round($repairCost * $tenantSharePercent / 100)
            : 0.0;
        $landlordCostAmount = ($status === 'resolved' && $repairCost > 0)
            ? max(0.0, $repairCost - $tenantCostAmount)
            : 0.0;

        $result[] = [
            'ticketID'           => $tid,
            'roomID'             => (int)$r['roomID'],
            'motelID'            => (int)$r['motelID'],
            'landlordID'         => (int)$r['landlordID'],
            'tenantID'           => (int)$r['tenantID'],
            'roomName'           => $r['roomName'],
            'motelName'          => $r['motelName'],
            'motelAddress'       => $r['motelAddress'],
            'landlordName'       => $r['landlordName'] ?? 'Chủ trọ',
            'landlordPhone'      => $r['landlordPhone'] ?? '',
            'tenantName'         => $r['tenantName'] ?? 'Người thuê',
            'tenantPhone'        => $r['tenantPhone'] ?? '',
            'tenantEmail'        => $r['tenantEmail'] ?? '',
            'title'              => $r['title'],
            'issueDetails'       => $r['issueDetails'],
            'landlordReply'      => $r['landlordReply'] ?: null,
            'costBearer'         => $costBearer,
            'repairCost'         => $repairCost,
            'tenantSharePercent' => $tenantSharePercent,
            'tenantCostAmount'   => $tenantCostAmount,
            'landlordCostAmount' => $landlordCostAmount,
            'billedInvoiceID'    => !empty($r['billedInvoiceID']) ? (int)$r['billedInvoiceID'] : null,
            'status'             => $status,
            'media'              => $mediaByTicket[$tid] ?? [],
        ];
    }

    return $result;
}

switch ($action) {

    /* ==========================================================================
       1. LẤY DANH SÁCH PHÒNG ĐANG THUÊ CỦA NGƯỜI THUÊ (ĐỂ CHỌN PHÒNG BÁO SỰ CỐ)
       ========================================================================== */
    case 'tenant_rooms':
        $actor = getCurrentTicketActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];

        $stmt = $pdo->prepare("
            SELECT DISTINCT c.`contractID`, r.`roomID`, r.`roomName`, m.`motelID`, m.`motelName`, m.`address`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE c.`tenantID` = ? AND c.`status` IN ('active', 'termination_requested')
            ORDER BY c.`contractID` DESC
        ");
        $stmt->execute([$uid]);
        jsonResponse([
            'success' => true,
            'rooms'   => $stmt->fetchAll(),
        ]);
        break;

    /* ==========================================================================
       2. LẤY DANH SÁCH PHIẾU SỰ CỐ (NGƯỜI THUÊ & CHỦ TRỌ)
       ========================================================================== */
    case 'my_tickets':
        $actor = getCurrentTicketActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        $landlordTickets = in_array($roleID, [1, 2], true)
            ? fetchTicketsWithDetails($pdo, $roleID === 1 ? '1=1' : 'm.`landlordID` = ?', $roleID === 1 ? [] : [$uid])
            : [];

        $tenantTickets = fetchTicketsWithDetails($pdo, 't.`tenantID` = ?', [$uid]);

        jsonResponse([
            'success'         => true,
            'roleID'          => $roleID,
            'userID'          => $uid,
            'landlordTickets' => $landlordTickets,
            'tenantTickets'   => $tenantTickets,
        ]);
        break;

    /* ==========================================================================
       3. NGƯỜI THUÊ GỬI PHIẾU BÁO CÁO SỰ CỐ KÈM ẢNH CHỤP (`ticket` + `media.ticketID`)
       ========================================================================== */
    case 'create':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentTicketActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        enforceRateLimit("ticket_create_{$uid}", 5, 300, 'Gửi báo cáo sự cố', $pdo, $uid);

        $roomID = (int)getTicketParam('roomID', $jsonBody, 0);
        $title = (string)getTicketParam('title', $jsonBody, '');
        $issueDetails = (string)getTicketParam('issueDetails', $jsonBody, '');

        if ($roomID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn Phòng bạn đang thuê để gửi báo cáo sự cố!'], 422);
        }
        if (mb_strlen($title, 'UTF-8') < 3) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Tiêu đề sự cố (tối thiểu 3 ký tự).'], 422);
        }
        if (mb_strlen($issueDetails, 'UTF-8') < 5) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng mô tả chi tiết tình trạng hư hỏng/sự cố.'], 422);
        }

        // Xác minh người thuê đang có hợp đồng hiệu lực tại phòng này
        $stmtVerify = $pdo->prepare("
            SELECT c.`contractID`, r.`roomName`, m.`motelName`, m.`landlordID`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE c.`roomID` = ? AND c.`tenantID` = ? AND c.`status` IN ('active', 'termination_requested')
            LIMIT 1
        ");
        $stmtVerify->execute([$roomID, $uid]);
        $ctx = $stmtVerify->fetch();

        if (!$ctx) {
            jsonResponse(['success' => false, 'message' => 'Bạn chỉ có thể gửi báo cáo sự cố cho phòng mình đang có hợp đồng thuê hiệu lực!'], 403);
        }

        $stmtIns = $pdo->prepare("
            INSERT INTO `ticket` (`roomID`, `tenantID`, `title`, `issueDetails`, `landlordReply`, `costBearer`, `repairCost`, `status`)
            VALUES (?, ?, ?, ?, NULL, NULL, 0.00, 'open')
        ");
        $stmtIns->execute([$roomID, $uid, $title, $issueDetails]);
        $ticketID = (int)$pdo->lastInsertId();

        // Lưu nhiều ảnh/video hiện trường sự cố vào `img/uploads/tickets/` & bảng `media`
        $uploadDir = dirname(__DIR__, 3) . '/img/uploads/tickets';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }

        $allowedImageExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        $allowedVideoExt = ['mp4', 'webm', 'mov'];

        if (!empty($_FILES['ticketMedia']['name'])) {
            $names = (array)$_FILES['ticketMedia']['name'];
            $tmpNames = (array)$_FILES['ticketMedia']['tmp_name'];
            $errors = (array)$_FILES['ticketMedia']['error'];
            $sizes = (array)$_FILES['ticketMedia']['size'];

            $stmtMedia = $pdo->prepare('
                INSERT INTO `media` (`motelID`, `roomID`, `ticketID`, `fileType`, `fileUrl`, `isThumbnail`)
                VALUES (NULL, NULL, ?, ?, ?, 0)
            ');

            for ($i = 0; $i < count($names); $i++) {
                if (($errors[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                if (($sizes[$i] ?? 0) > 30 * 1024 * 1024) {
                    continue;
                }
                $ext = strtolower(pathinfo((string)$names[$i], PATHINFO_EXTENSION));
                $fileType = in_array($ext, $allowedImageExt, true) ? 'image' : (in_array($ext, $allowedVideoExt, true) ? 'video' : null);
                if (!$fileType) {
                    continue;
                }

                $fileName = 'ticket_t' . $ticketID . '_' . time() . '_' . $i . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                if (move_uploaded_file((string)$tmpNames[$i], $uploadDir . '/' . $fileName)) {
                    $stmtMedia->execute([$ticketID, $fileType, 'img/uploads/tickets/' . $fileName]);
                }
            }
        }

        // Gửi thông báo cho Chủ trọ
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$ctx['landlordID'],
            "Báo cáo sự cố mới #{$ticketID} tại {$ctx['roomName']} ({$ctx['motelName']})",
            "{$actor['fullName']} vừa báo sự cố: \"{$title}\". Vào mục Sự cố để xem ảnh hiện trường & phản hồi xử lý!"
        ]);

        writeAuditLog($pdo, $uid, 'CREATE_TICKET', "Gửi phiếu báo cáo sự cố #{$ticketID} ({$title}) tại phòng #{$roomID} ({$ctx['roomName']})");

        jsonResponse([
            'success'  => true,
            'ticketID' => $ticketID,
            'message'  => "Đã gửi phiếu báo cáo sự cố #{$ticketID} tới Chủ trọ thành công!",
        ]);
        break;

    /* ==========================================================================
       4. CHỦ TRỌ PHẢN HỒI, XÁC ĐỊNH BÊN CHỊU CHI PHÍ & CẬP NHẬT TRẠNG THÁI XỬ LÝ
       ========================================================================== */
    case 'reply_update':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentTicketActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        if (!in_array($roleID, [1, 2], true)) {
            jsonResponse(['success' => false, 'message' => 'Chỉ Chủ trọ mới có quyền phản hồi và cập nhật xử lý sự cố.'], 403);
        }

        $ticketID = (int)getTicketParam('ticketID', $jsonBody, 0);
        $landlordReply = (string)getTicketParam('landlordReply', $jsonBody, '');
        $costBearer = (string)getTicketParam('costBearer', $jsonBody, 'none');
        $repairCost = max(0.0, (float)getTicketParam('repairCost', $jsonBody, 0));
        $tenantSharePercent = (int)getTicketParam('tenantSharePercent', $jsonBody, 50);
        $status = (string)getTicketParam('status', $jsonBody, 'in_progress');

        if ($ticketID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã phiếu sự cố.'], 422);
        }
        if ($landlordReply === '') {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập nội dung phản hồi gửi Người thuê!'], 422);
        }

        $allowedBearers = ['landlord', 'tenant', 'shared', 'none'];
        if (!in_array($costBearer, $allowedBearers, true)) {
            $costBearer = 'none';
        }
        $allowedStatuses = ['open', 'in_progress', 'resolved'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'in_progress';
        }

        $stmtCheck = $pdo->prepare("
            SELECT t.*, r.`roomName`, m.`motelName`, m.`landlordID`
            FROM `ticket` t
            INNER JOIN `room` r ON r.`roomID` = t.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            WHERE t.`ticketID` = ?
            LIMIT 1
        ");
        $stmtCheck->execute([$ticketID]);
        $t = $stmtCheck->fetch();

        if (!$t) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy phiếu sự cố.'], 404);
        }
        if ($roleID === 1) {
            jsonResponse(['success' => false, 'message' => 'Quản trị viên đang ở chế độ Giám sát — chỉ theo dõi xử lý sự cố, không phản hồi hay chốt chi phí thay Chủ trọ.'], 403);
        }
        if ((int)$t['landlordID'] !== $uid) {
            jsonResponse(['success' => false, 'message' => 'Bạn không có quyền xử lý phiếu sự cố của khu trọ khác.'], 403);
        }

        // Nếu phiếu sự cố đã được gộp vào một hóa đơn rồi, giữ nguyên số liệu tài chính để tránh sai lệch đối soát
        if (!empty($t['billedInvoiceID'])) {
            $status = 'resolved';
            $costBearer = (string)$t['costBearer'];
            $repairCost = (float)$t['repairCost'];
            $tenantSharePercent = (int)$t['tenantSharePercent'];
        } else {
            // Chưa hoàn thành sửa chữa -> chưa chốt chi phí
            if ($status !== 'resolved') {
                $costBearer = 'none';
                $repairCost = 0.0;
                $tenantSharePercent = 0;
            } else {
                if ($costBearer === 'none') {
                    $repairCost = 0.0;
                    $tenantSharePercent = 0;
                } elseif ($costBearer === 'landlord') {
                    $tenantSharePercent = 0;
                } elseif ($costBearer === 'tenant') {
                    if ($repairCost <= 0) {
                        jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Tổng chi phí sửa chữa lớn hơn 0đ khi chọn Người thuê chịu chi phí!'], 422);
                    }
                    $tenantSharePercent = 100;
                } elseif ($costBearer === 'shared') {
                    if ($repairCost <= 0) {
                        jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Tổng chi phí sửa chữa lớn hơn 0đ khi chọn Chia theo tỷ lệ!'], 422);
                    }
                    if ($tenantSharePercent < 1 || $tenantSharePercent > 99) {
                        jsonResponse(['success' => false, 'message' => 'Tỷ lệ phần trăm Người thuê chịu phải từ 1% đến 99%!'], 422);
                    }
                }
            }
        }

        $pdo->prepare('
            UPDATE `ticket`
            SET `landlordReply` = ?, `costBearer` = ?, `repairCost` = ?, `tenantSharePercent` = ?, `status` = ?
            WHERE `ticketID` = ?
        ')->execute([$landlordReply, $costBearer, $repairCost, $tenantSharePercent, $status, $ticketID]);

        $tenantCostAmount = ($status === 'resolved' && $repairCost > 0 && $tenantSharePercent > 0)
            ? round($repairCost * $tenantSharePercent / 100)
            : 0.0;

        $statusLabel = $status === 'resolved' ? 'Đã hoàn thành sửa chữa' : ($status === 'in_progress' ? 'Đang sửa chữa' : 'Đã tiếp nhận');
        $costSummary = 'Chưa chốt chi phí (đang xử lý)';
        if ($status === 'resolved') {
            if ($costBearer === 'none' || $repairCost <= 0) {
                $costSummary = 'Không phát sinh chi phí';
            } elseif ($costBearer === 'landlord') {
                $costSummary = 'Chủ trọ chịu 100% (' . number_format($repairCost, 0, ',', '.') . 'đ)';
            } elseif ($costBearer === 'tenant') {
                $costSummary = 'Người thuê chịu 100% = ' . number_format($tenantCostAmount, 0, ',', '.') . 'đ (sẽ gộp vào phụ phí hóa đơn kỳ tới)';
            } else {
                $landlordPct = 100 - $tenantSharePercent;
                $costSummary = "Chia tỷ lệ {$tenantSharePercent}%/{$landlordPct}% — Người thuê chịu " . number_format($tenantCostAmount, 0, ',', '.') . 'đ / Tổng ' . number_format($repairCost, 0, ',', '.') . 'đ (sẽ gộp vào phụ phí hóa đơn kỳ tới)';
            }
        }

        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$t['tenantID'],
            "Phản hồi sự cố #{$ticketID} ({$t['roomName']}) — {$statusLabel}",
            "Chủ trọ phản hồi: \"{$landlordReply}\" ({$costSummary})."
        ]);

        writeAuditLog($pdo, $uid, 'UPDATE_TICKET', "Cập nhật sự cố #{$ticketID} ({$t['roomName']}) -> {$status}, bên chịu phí: {$costBearer} ({$tenantSharePercent}%), tổng: {$repairCost}đ, người thuê chịu: {$tenantCostAmount}đ");

        jsonResponse([
            'success' => true,
            'message' => "Đã cập nhật phản hồi & trạng thái cho Sự cố #{$ticketID}!",
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API sự cố không được hỗ trợ.'], 400);
}
