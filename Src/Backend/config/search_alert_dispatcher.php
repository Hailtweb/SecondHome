<?php
/**
 * SecondHome - Automatic Room Search Alert Matcher & Email Dispatcher
 * File: Src/Backend/config/search_alert_dispatcher.php
 * Tự động đối chiếu các bản ghi trong bảng `searchalert` mỗi khi:
 * - Chủ trọ thêm phòng mới hoặc đổi trạng thái phòng sang `available`
 * - Chủ trọ kết thúc hợp đồng giải phóng phòng về `available`
 * - Admin phê duyệt khu trọ mới có phòng trống
 * Nếu khớp (Khu vực + Giá trần + Diện tích tối thiểu) -> Tự động đẩy `notification` & gửi Email thật qua Gmail SMTP!
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mailer.php';

/**
 * Chuyển chuỗi tiếng Việt có dấu sang không dấu chữ thường để so khớp địa chỉ chính xác
 * (VD: "Thủ Đức" khớp cả "Phường Linh Trung, Thành phố Thủ Đức" lẫn "thu duc"; "Hồ chí Minh" khớp "TP.HCM" / "Thành phố Hồ Chí Minh")
 */
function normalizeVnTextForAlert(string $str): string
{
    $mapUpper = [
        'À'=>'a','Á'=>'a','Ạ'=>'a','Ả'=>'a','Ã'=>'a','Â'=>'a','Ầ'=>'a','Ấ'=>'a','Ậ'=>'a','Ẩ'=>'a','Ẫ'=>'a','Ă'=>'a','Ằ'=>'a','Ắ'=>'a','Ặ'=>'a','Ẳ'=>'a','Ẵ'=>'a',
        'È'=>'e','É'=>'e','Ẹ'=>'e','Ẻ'=>'e','Ẽ'=>'e','Ê'=>'e','Ề'=>'e','Ế'=>'e','Ệ'=>'e','Ể'=>'e','Ễ'=>'e',
        'Ì'=>'i','Í'=>'i','Ị'=>'i','Ỉ'=>'i','Ĩ'=>'i',
        'Ò'=>'o','Ó'=>'o','Ọ'=>'o','Ỏ'=>'o','Õ'=>'o','Ô'=>'o','Ồ'=>'o','Ố'=>'o','Ộ'=>'o','Ổ'=>'o','Ỗ'=>'o','Ơ'=>'o','Ờ'=>'o','Ớ'=>'o','Ợ'=>'o','Ở'=>'o','Ỡ'=>'a',
        'Ù'=>'u','Ú'=>'u','Ụ'=>'u','Ủ'=>'u','Ũ'=>'u','Ư'=>'u','Ừ'=>'u','Ứ'=>'u','Ự'=>'u','Ử'=>'u','Ữ'=>'u',
        'Ỳ'=>'y','Ý'=>'y','Ỵ'=>'y','Ỷ'=>'y','Ỹ'=>'y',
        'Đ'=>'d',
    ];
    $mapUpper['Ỡ'] = 'o';
    $str = strtr(trim($str), $mapUpper);
    $str = mb_strtolower($str, 'UTF-8');
    $mapLower = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y',
        'đ'=>'d',
    ];
    $normalized = strtr($str, $mapLower);
    $normalized = (string)preg_replace('/\s+/', ' ', $normalized);
    // Đồng nhất viết tắt phổ biến của TP.HCM để "Hồ Chí Minh" khớp cả "TP.HCM" / "TPHCM"
    $normalized = str_replace(['tp.hcm', 'tphcm', 'tp hcm'], 'thanh pho ho chi minh tphcm', $normalized);
    return trim($normalized);
}

/**
 * Kiểm tra xem 1 phòng có khớp với bộ tiêu chí `searchalert` hay không:
 * - Giá phòng (`price`) PHẢI BẰNG HOẶC THẤP HƠN mức giá trần đăng ký (`maxPrice`): `price <= maxPrice`
 * - Diện tích phòng (`area`) PHẢI BẰNG HOẶC CAO HƠN diện tích tối thiểu đăng ký (`minArea`): `area >= minArea`
 * - Địa điểm / Khu trọ / Tên phòng khớp từ khóa khu vực mong muốn (`desiredLocation`)
 */
function doesRoomMatchAlert(array $room, array $alert): bool
{
    $price = round((float)($room['price'] ?? 0), 2);
    $area = round((float)($room['area'] ?? 0), 2);
    $maxPrice = round((float)($alert['maxPrice'] ?? 0), 2);
    $minArea = round((float)($alert['minArea'] ?? 0), 2);

    // 1. Tiêu chí Giá thuê: Giá phòng phải bằng hoặc thấp hơn mức giá đăng ký (price <= maxPrice)
    if ($maxPrice > 0 && $price > $maxPrice) {
        return false;
    }

    // 2. Tiêu chí Diện tích: Diện tích phòng phải bằng hoặc cao hơn mức đăng ký (area >= minArea)
    if ($minArea > 0 && $area < $minArea) {
        return false;
    }

    // 3. Tiêu chí Khu vực: So khớp không phân biệt hoa thường / dấu trên Tên khu trọ + Địa chỉ + Tên phòng
    $desiredLoc = trim((string)($alert['desiredLocation'] ?? ''));
    if ($desiredLoc !== '') {
        $haystack = normalizeVnTextForAlert(
            ($room['motelName'] ?? '') . ' ' . ($room['address'] ?? '') . ' ' . ($room['roomName'] ?? '')
        );
        // Hỗ trợ người dùng nhập nhiều khu vực cách nhau bởi dấu phẩy (VD: "Quận 12, Gò Vấp, Thủ Đức")
        $keywords = array_filter(array_map('trim', explode(',', $desiredLoc)), static fn($s) => $s !== '');
        $locMatched = false;
        foreach ($keywords as $kw) {
            $normKw = normalizeVnTextForAlert($kw);
            if ($normKw === '') {
                continue;
            }
            if (strpos($haystack, $normKw) !== false) {
                $locMatched = true;
                break;
            }
            // Nếu người dùng nhập kèm tiền tố hành chính như "TP. Hồ Chí Minh" hoặc "Thành phố Thủ Đức", bỏ tiền tố để khớp linh hoạt
            $strippedKw = trim((string)preg_replace('/^(thanh pho|tp\.|tp|tinh)\s+/u', '', $normKw));
            if ($strippedKw !== '' && mb_strlen($strippedKw, 'UTF-8') >= 3 && strpos($haystack, $strippedKw) !== false) {
                $locMatched = true;
                break;
            }
        }
        if (!$locMatched) {
            return false;
        }
    }

    return true;
}

/**
 * Quét toàn bộ bảng `searchalert` khi 1 phòng ở trạng thái `available` tại khu trọ đã duyệt
 * (Hỗ trợ cả khi thêm/mở phòng mới LẪN khi Chủ trọ chỉnh sửa thông tin phòng như giảm giá / cập nhật diện tích)
 */
function dispatchRoomSearchAlerts(PDO $pdo, int $roomID, bool $isRoomInfoUpdated = false): int
{
    if ($roomID <= 0) {
        return 0;
    }

    $stmtRoom = $pdo->prepare("
        SELECT r.`roomID`, r.`motelID`, r.`roomName`, r.`price`, r.`area`, r.`status`, r.`deletedAt`,
               m.`motelName`, m.`address`, m.`approvalStatus`, m.`landlordID`,
               ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`
        FROM `room` r
        INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
        LEFT JOIN `user` ul ON ul.`userID` = m.`landlordID`
        WHERE r.`roomID` = ?
        LIMIT 1
    ");
    $stmtRoom->execute([$roomID]);
    $room = $stmtRoom->fetch();

    if (!$room || $room['deletedAt'] !== null || ($room['status'] ?? '') !== 'available' || ($room['approvalStatus'] ?? '') !== 'approved') {
        return 0;
    }

    $stmtAlerts = $pdo->query("
        SELECT sa.`alertID`, sa.`tenantID`, sa.`desiredLocation`, sa.`maxPrice`, sa.`minArea`,
               u.`fullName`, u.`email`, u.`status` AS `userStatus`
        FROM `searchalert` sa
        INNER JOIN `user` u ON u.`userID` = sa.`tenantID`
        WHERE u.`status` = 'active'
    ");
    $alerts = $stmtAlerts->fetchAll();
    if (empty($alerts)) {
        return 0;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = preg_replace('#/Src/Backend/api/.*$#i', '', $scriptName);
    if ($basePath === $scriptName) {
        $basePath = ($host === 'localhost' || str_starts_with($host, '127.0.0.1')) ? '/SecondHome' : '';
    }
    $roomUrl = "{$scheme}://{$host}{$basePath}/Src/Frontend/pages/home/room-detail.html?roomID={$roomID}";

    $priceFmt = number_format((float)$room['price'], 0, ',', '.') . ' đ/tháng';
    $areaFmt = $room['area'] . ' m²';

    $notifiedUsers = [];
    $sentCount = 0;

    foreach ($alerts as $alert) {
        $recipientID = (int)$alert['tenantID'];
        if (isset($notifiedUsers[$recipientID])) {
            continue; // Tránh gửi trùng 2 email cho cùng 1 người nếu họ lưu 2 bộ tiêu chí cùng khớp
        }

        if (!doesRoomMatchAlert($room, $alert)) {
            continue;
        }

        $notifiedUsers[$recipientID] = true;
        $sentCount++;

        // 1. Tạo thông báo trong chuông `notification` (gắn mã [ROOM:ID] để bấm vào mở thẳng trang chi tiết phòng)
        $notifTitle = $isRoomInfoUpdated
            ? "Phòng trống vừa cập nhật phù hợp: {$room['roomName']} ({$room['motelName']})"
            : "Phòng trống mới phù hợp: {$room['roomName']} ({$room['motelName']})";
        $notifContent = "Giá: {$priceFmt} · Diện tích: {$areaFmt} · Địa chỉ: {$room['address']}. Nhấn để xem chi tiết phòng! [ROOM:{$roomID}]";
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([$recipientID, $notifTitle, $notifContent]);

        // 2. Gửi Email HTML thật qua Gmail SMTP tới địa chỉ email tài khoản người đăng ký
        $toEmail = trim((string)($alert['email'] ?? ''));
        if ($toEmail !== '' && filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            $safeUser = htmlspecialchars((string)$alert['fullName'], ENT_QUOTES, 'UTF-8');
            $safeRoom = htmlspecialchars((string)$room['roomName'], ENT_QUOTES, 'UTF-8');
            $safeMotel = htmlspecialchars((string)$room['motelName'], ENT_QUOTES, 'UTF-8');
            $safeAddr = htmlspecialchars((string)$room['address'], ENT_QUOTES, 'UTF-8');
            $safeLoc = htmlspecialchars((string)($alert['desiredLocation'] ?: 'Mọi khu vực'), ENT_QUOTES, 'UTF-8');
            $maxPriceFmt = number_format((float)$alert['maxPrice'], 0, ',', '.') . ' đ';
            $minAreaFmt = $alert['minArea'] . ' m²';

            $subject = $isRoomInfoUpdated
                ? "[SecondHome] Phòng trống vừa cập nhật khớp tiêu chí của bạn: {$room['roomName']} - {$priceFmt}"
                : "[SecondHome] Phòng trống mới khớp tiêu chí của bạn: {$room['roomName']} - {$priceFmt}";
            $introText = $isRoomInfoUpdated
                ? "Chủ trọ vừa <strong>cập nhật thông tin phòng trống</strong> trên <strong>SecondHome</strong> và hiện phòng này hoàn toàn khớp với bộ tiêu chí bạn đã đăng ký"
                : "Hệ thống <strong>SecondHome</strong> vừa ghi nhận một <strong>phòng trống mới</strong> khớp với bộ tiêu chí đăng ký của bạn";

            $htmlBody = "
                <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #e5e7eb;border-radius:16px;overflow:hidden;background:#ffffff;color:#18181b;'>
                    <div style='background:linear-gradient(135deg,#7a1216,#a31621);color:#ffffff;padding:20px 24px;'>
                        <span style='font-size:11px;font-weight:700;letter-spacing:0.6px;color:#fde68a;'>THÔNG BÁO PHÒNG TRỐNG TỰ ĐỘNG SECONDHOME</span>
                        <h2 style='margin:6px 0 0;font-size:19px;'>Đã tìm thấy phòng trống phù hợp với bạn!</h2>
                    </div>
                    <div style='padding:24px;line-height:1.6;font-size:14px;'>
                        <p>Xin chào <strong>{$safeUser}</strong>,</p>
                        <p>{$introText} (Khu vực: <strong>{$safeLoc}</strong> · Giá ≤ <strong>{$maxPriceFmt}</strong> · Diện tích ≥ <strong>{$minAreaFmt}</strong>):</p>
                        <div style='background:#fdf8f8;border:1px solid #eed7d9;border-radius:12px;padding:16px;margin:16px 0;'>
                            <h3 style='margin:0 0 8px;color:#7a1216;font-size:17px;'>{$safeRoom} — {$safeMotel}</h3>
                            <div><strong>Giá thuê:</strong> <span style='color:#7a1216;font-weight:700;'>{$priceFmt}</span></div>
                            <div><strong>Diện tích:</strong> <strong>{$areaFmt}</strong></div>
                            <div><strong>Địa chỉ:</strong> {$safeAddr}</div>
                            <div><strong>Liên hệ Chủ trọ:</strong> " . htmlspecialchars((string)($room['landlordName'] ?? 'Chủ trọ')) . " (" . htmlspecialchars((string)($room['landlordPhone'] ?? '—')) . ")</div>
                        </div>
                        <div style='text-align:center;margin:22px 0 8px;'>
                            <a href='{$roomUrl}' style='display:inline-block;background:#7a1216;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:10px;'>Xem Chi Tiết Phòng Ngay</a>
                        </div>
                    </div>
                </div>
            ";
            logEmailToOutbox($toEmail, $subject, "ROOM#{$roomID}");
            sendCustomHtmlEmail($toEmail, (string)$alert['fullName'], $subject, $htmlBody);
        }
    }

    return $sentCount;
}

/**
 * Quét tất cả các phòng `available` thuộc 1 khu trọ vừa được Admin phê duyệt
 */
function dispatchMotelSearchAlerts(PDO $pdo, int $motelID): int
{
    if ($motelID <= 0) {
        return 0;
    }
    $stmt = $pdo->prepare("SELECT `roomID` FROM `room` WHERE `motelID` = ? AND `deletedAt` IS NULL AND `status` = 'available'");
    $stmt->execute([$motelID]);
    $total = 0;
    foreach ($stmt->fetchAll() as $r) {
        $total += dispatchRoomSearchAlerts($pdo, (int)$r['roomID']);
    }
    return $total;
}
