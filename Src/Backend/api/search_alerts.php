<?php
/**
 * SecondHome - Room Search Alert Subscription API (`searchalert`)
 * File: Src/Backend/api/search_alerts.php
 * Kết nối trực tiếp bảng `searchalert`, `room`, `motel`, `auditlog` trong MySQL
 * Bám sát Đặc tả Mục 3.3:
 * - Lưu bộ tiêu chí tìm kiếm cá nhân của Người thuê (`desiredLocation`, `maxPrice`, `minArea`)
 * - Xem danh sách các bộ tiêu chí đã lưu (kèm đếm số phòng đang trống khớp ngay lập tức) & Xóa hủy đăng ký
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/search_alert_dispatcher.php';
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

function getAlertParam(string $key, array $jsonBody, $default = '')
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

function getCurrentAlertActor(PDO $pdo, array $jsonBody): array
{
    return requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản trước khi đăng ký nhận thông báo phòng mới!');
}

/**
 * Lấy danh sách tất cả phòng đang `available` thuộc khu trọ đã duyệt để đếm số phòng khớp tiêu chí hiện có
 */
function getAvailablePublicRoomsForMatching(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT r.`roomID`, r.`roomName`, r.`price`, r.`area`, m.`motelName`, m.`address`
        FROM `room` r
        INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
        WHERE r.`deletedAt` IS NULL
          AND r.`status` = 'available'
          AND m.`approvalStatus` = 'approved'
    ");
    return $stmt->fetchAll();
}

switch ($action) {

    /* ==========================================================================
       1. LẤY DANH SÁCH BỘ TIÊU CHÍ ĐÃ LƯU CỦA NGƯỜI DÙNG (`my_alerts`)
       ========================================================================== */
    case 'my_alerts':
        $actor = getCurrentAlertActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];

        $stmt = $pdo->prepare('
            SELECT `alertID`, `tenantID`, `desiredLocation`, `maxPrice`, `minArea`
            FROM `searchalert`
            WHERE `tenantID` = ?
            ORDER BY `alertID` DESC
        ');
        $stmt->execute([$uid]);
        $rows = $stmt->fetchAll();

        $availRooms = !empty($rows) ? getAvailablePublicRoomsForMatching($pdo) : [];

        $alerts = [];
        foreach ($rows as $r) {
            $matchCount = 0;
            foreach ($availRooms as $rm) {
                if (doesRoomMatchAlert($rm, $r)) {
                    $matchCount++;
                }
            }
            $alerts[] = [
                'alertID'         => (int)$r['alertID'],
                'tenantID'        => (int)$r['tenantID'],
                'desiredLocation' => $r['desiredLocation'] ?? '',
                'maxPrice'        => (float)($r['maxPrice'] ?? 0),
                'minArea'         => (float)($r['minArea'] ?? 0),
                'matchingNow'     => $matchCount,
            ];
        }

        jsonResponse([
            'success' => true,
            'alerts'  => $alerts,
        ]);
        break;

    /* ==========================================================================
       2. LƯU BỘ TIÊU CHÍ TÌM KIẾM MỚI VÀO BẢNG `searchalert` (`create`)
       ========================================================================== */
    case 'create':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentAlertActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        enforceRateLimit("alert_create_{$uid}", 6, 300, 'Đăng ký nhận tin phòng mới', $pdo, $uid);

        $desiredLocation = (string)getAlertParam('desiredLocation', $jsonBody, '');
        $maxPrice = (float)preg_replace('/[^0-9.]/', '', (string)getAlertParam('maxPrice', $jsonBody, '0'));
        $minArea = (float)str_replace(',', '.', (string)getAlertParam('minArea', $jsonBody, '0'));

        if ($desiredLocation === '') {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Khu vực mong muốn (VD: Thủ Đức, Quận 12, Dĩ An...)!'], 422);
        }
        if ($maxPrice <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Mức giá trần hợp lệ (VNĐ/tháng)!'], 422);
        }
        if ($minArea <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Diện tích tối thiểu hợp lệ (m²)!'], 422);
        }

        // Tránh lưu trùng y hệt 1 bộ tiêu chí đã có của cùng người dùng
        $stmtDup = $pdo->prepare('
            SELECT `alertID` FROM `searchalert`
            WHERE `tenantID` = ? AND LOWER(`desiredLocation`) = LOWER(?) AND `maxPrice` = ? AND `minArea` = ?
            LIMIT 1
        ');
        $stmtDup->execute([$uid, $desiredLocation, $maxPrice, $minArea]);
        if ($stmtDup->fetch()) {
            jsonResponse(['success' => false, 'message' => 'Bạn đã lưu bộ tiêu chí y hệt như thế này rồi!'], 409);
        }

        $stmtIns = $pdo->prepare('
            INSERT INTO `searchalert` (`tenantID`, `desiredLocation`, `maxPrice`, `minArea`)
            VALUES (?, ?, ?, ?)
        ');
        $stmtIns->execute([$uid, $desiredLocation, $maxPrice, $minArea]);
        $alertID = (int)$pdo->lastInsertId();

        // Đếm ngay số phòng trống hiện có khớp tiêu chí
        $newAlertRow = [
            'desiredLocation' => $desiredLocation,
            'maxPrice'        => $maxPrice,
            'minArea'         => $minArea,
        ];
        $availRooms = getAvailablePublicRoomsForMatching($pdo);
        $matchNow = 0;
        foreach ($availRooms as $rm) {
            if (doesRoomMatchAlert($rm, $newAlertRow)) {
                $matchNow++;
            }
        }

        writeAuditLog(
            $pdo,
            $uid,
            'CREATE_SEARCH_ALERT',
            "Đăng ký nhận thông báo phòng mới #{$alertID}: Khu vực \"{$desiredLocation}\", Giá trần " . number_format($maxPrice, 0, ',', '.') . "đ, Diện tích ≥ {$minArea}m²"
        );

        $extraNote = $matchNow > 0
            ? " (Hiện đang có sẵn {$matchNow} phòng trống khớp tiêu chí của bạn trên hệ thống!)"
            : " Hệ thống sẽ tự động gửi Email tới {$actor['email']} ngay khi có phòng trống phù hợp!";

        jsonResponse([
            'success'     => true,
            'alertID'     => $alertID,
            'matchingNow' => $matchNow,
            'message'     => "Đã lưu bộ tiêu chí nhận thông báo phòng mới thành công!{$extraNote}",
        ]);
        break;

    /* ==========================================================================
       3. XÓA / HỦY ĐĂNG KÝ BỘ TIÊU CHÍ (`delete`)
       ========================================================================== */
    case 'delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actor = getCurrentAlertActor($pdo, $jsonBody);
        $uid = (int)$actor['userID'];
        $alertID = (int)getAlertParam('alertID', $jsonBody, 0);

        if ($alertID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã tiêu chí cần xóa.'], 422);
        }

        $stmtDel = $pdo->prepare('DELETE FROM `searchalert` WHERE `alertID` = ? AND `tenantID` = ?');
        $stmtDel->execute([$alertID, $uid]);

        if ($stmtDel->rowCount() === 0) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy bộ tiêu chí hoặc bạn không có quyền xóa.'], 404);
        }

        writeAuditLog($pdo, $uid, 'DELETE_SEARCH_ALERT', "Hủy đăng ký bộ tiêu chí nhận thông báo phòng mới #{$alertID}");

        jsonResponse([
            'success' => true,
            'message' => 'Đã hủy đăng ký bộ tiêu chí nhận thông báo phòng mới.',
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API thông báo phòng mới không được hỗ trợ.'], 400);
}
