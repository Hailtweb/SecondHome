<?php
/**
 * SecondHome - Room Management API (Connected to MySQL `motel`, `room`, `media`, `contract`, `auditlog`)
 * File: Src/Backend/api/rooms.php
 * Bám sát Đặc tả Mục 2.2:
 * - Chủ trọ quản lý danh sách phòng thuộc khu trọ đã được duyệt
 * - Thêm/sửa phòng: Tên phòng, Giá thuê (tự gợi ý từ giá khu trọ nhưng sửa được), Diện tích (m²), Trạng thái, Ảnh/Video riêng từng phòng (`media.roomID`)
 * - Khóa đổi trạng thái / chặn xóa nếu phòng đang có Hợp đồng hiệu lực (`contract.status = 'active'`)
 * - Hỗ trợ Xóa mềm (`deletedAt = NOW()`) và Khôi phục (`deletedAt = NULL`)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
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

function getRoomParam(string $key, array $jsonBody, $default = '')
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

/**
 * Tách mức giá tham khảo từ cột `motel.description` (định dạng "[Giá tham khảo: ...]\n...")
 */
function unpackMotelDescForRoom(string $rawDesc): array
{
    $priceRange = '';
    $cleanDesc = $rawDesc;
    if (preg_match('/^\[Giá tham khảo:\s*(.+?)\]\r?\n?(.*)$/su', $rawDesc, $m)) {
        $priceRange = trim($m[1]);
        $cleanDesc = trim($m[2]);
    }
    return [$priceRange, $cleanDesc];
}

/**
 * Trích xuất số tiền mặc định (VNĐ) từ chuỗi giá tham khảo của khu trọ
 * VD: "3.000.000", "2.500.000 - 3.500.000 đ", "3,2 triệu", "3tr5" -> số nguyên VNĐ
 */
function parseSuggestedPriceFromRange(string $priceRange): ?int
{
    $raw = mb_strtolower(trim($priceRange), 'UTF-8');
    if ($raw === '') {
        return null;
    }

    // Dạng "3tr5" hoặc "3,5 triệu" hoặc "3.5tr"
    if (preg_match('/(\d+)(?:[.,](\d+))?\s*(?:triệu|tr)/u', $raw, $m)) {
        $whole = (int)$m[1];
        $frac = isset($m[2]) && $m[2] !== '' ? (float)('0.' . $m[2]) : 0.0;
        return (int)round(($whole + $frac) * 1000000);
    }

    // Dạng số có dấu chấm/phẩy: "3.000.000" hoặc "2,500,000 - 4,000,000"
    if (preg_match('/(\d{1,3}(?:[.,]\d{3})+|\d{5,9})/', $raw, $m)) {
        $digits = preg_replace('/[^0-9]/', '', $m[1]);
        $num = (int)$digits;
        if ($num >= 100000) {
            return $num;
        }
    }

    return null;
}

/**
 * Xác thực quyền sở hữu khu trọ (Chủ trọ sở hữu hoặc Admin)
 */
function verifyMotelOwnership(PDO $pdo, int $motelID, int $fallbackUserId = 0): array
{
    if ($motelID <= 0) {
        jsonResponse(['success' => false, 'message' => 'Thiếu mã khu trọ (motelID) hợp lệ.'], 422);
    }

    $actorRow = requireLoggedInUser($pdo, 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại!');
    $actorID = (int)$actorRow['userID'];
    $actorRole = (int)$actorRow['roleID'];

    if (!in_array($actorRole, [1, 2], true)) {
        jsonResponse(['success' => false, 'message' => 'Chỉ tài khoản Chủ trọ hoặc Quản trị viên mới được quản lý phòng trọ.'], 403);
    }

    $stmt = $pdo->prepare('SELECT * FROM `motel` WHERE `motelID` = ? LIMIT 1');
    $stmt->execute([$motelID]);
    $motel = $stmt->fetch();

    if (!$motel) {
        jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ trong cơ sở dữ liệu.'], 404);
    }

    if ($actorRole !== 1 && (int)$motel['landlordID'] !== $actorID) {
        jsonResponse(['success' => false, 'message' => 'Bạn không có quyền quản lý khu trọ của người khác.'], 403);
    }

    if (($motel['approvalStatus'] ?? '') !== 'approved' && $actorRole !== 1) {
        jsonResponse(['success' => false, 'message' => 'Khu trọ này chưa được Admin phê duyệt, chưa thể mở quản lý phòng trọ.'], 403);
    }

    return [$motel, $actorID, $actorRole];
}

/**
 * Kiểm tra xem phòng có đang có Hợp đồng hiệu lực hay không
 */
function roomHasActiveContract(PDO $pdo, int $roomID): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS cnt
        FROM `contract`
        WHERE `roomID` = ? AND `status` IN ('active', 'signed', 'termination_requested')
    ");
    $stmt->execute([$roomID]);
    $row = $stmt->fetch();
    return $row && (int)$row['cnt'] > 0;
}

/**
 * Lấy danh mục toàn bộ tiện ích chuẩn từ bảng `amenity`
 */
function getAllAmenitiesCatalog(PDO $pdo): array
{
    try {
        $stmt = $pdo->query('SELECT `amenityID`, `amenityName`, `iconClass`, `sortOrder` FROM `amenity` ORDER BY `sortOrder` ASC, `amenityID` ASC');
        $list = [];
        foreach ($stmt->fetchAll() as $row) {
            $list[] = [
                'amenityID'   => (int)$row['amenityID'],
                'amenityName' => (string)$row['amenityName'],
                'iconClass'   => (string)$row['iconClass'],
                'sortOrder'   => (int)$row['sortOrder'],
            ];
        }
        return $list;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Gắn danh sách media (`media.roomID`), tiện ích (`room_amenity` + `amenity`) và trạng thái hợp đồng hiệu lực vào danh sách phòng
 */
function hydrateRooms(PDO $pdo, array $rooms): array
{
    if (empty($rooms)) {
        return [];
    }

    $roomIds = array_map(static fn($r) => (int)$r['roomID'], $rooms);
    $placeholders = implode(',', array_fill(0, count($roomIds), '?'));

    // 1. Lấy media của từng phòng
    $stmtMedia = $pdo->prepare("
        SELECT `mediaID`, `roomID`, `fileType`, `fileUrl`, `isThumbnail`, `uploadedAt`
        FROM `media`
        WHERE `roomID` IN ({$placeholders})
        ORDER BY `isThumbnail` DESC, `mediaID` ASC
    ");
    $stmtMedia->execute($roomIds);

    $mediaByRoom = [];
    foreach ($stmtMedia->fetchAll() as $m) {
        $rid = (int)$m['roomID'];
        $mediaByRoom[$rid][] = [
            'mediaID'     => (int)$m['mediaID'],
            'roomID'      => $rid,
            'fileType'    => $m['fileType'],
            'fileUrl'     => $m['fileUrl'],
            'isThumbnail' => (int)$m['isThumbnail'],
            'uploadedAt'  => $m['uploadedAt'],
        ];
    }

    // 2. Lấy danh sách phòng đang có hợp đồng hiệu lực
    $stmtContracts = $pdo->prepare("
        SELECT `roomID`, COUNT(*) AS cnt
        FROM `contract`
        WHERE `roomID` IN ({$placeholders}) AND `status` IN ('active', 'signed', 'termination_requested')
        GROUP BY `roomID`
    ");
    $stmtContracts->execute($roomIds);
    $activeContractMap = [];
    foreach ($stmtContracts->fetchAll() as $c) {
        $activeContractMap[(int)$c['roomID']] = ((int)$c['cnt']) > 0;
    }

    // 3. Lấy danh sách tiện ích N-N (`room_amenity` JOIN `amenity`) của từng phòng
    $amenitiesByRoom = [];
    try {
        $stmtAm = $pdo->prepare("
            SELECT ra.`roomID`, a.`amenityID`, a.`amenityName`, a.`iconClass`
            FROM `room_amenity` ra
            INNER JOIN `amenity` a ON a.`amenityID` = ra.`amenityID`
            WHERE ra.`roomID` IN ({$placeholders})
            ORDER BY a.`sortOrder` ASC, a.`amenityID` ASC
        ");
        $stmtAm->execute($roomIds);
        foreach ($stmtAm->fetchAll() as $am) {
            $rid = (int)$am['roomID'];
            $amenitiesByRoom[$rid][] = [
                'amenityID'   => (int)$am['amenityID'],
                'amenityName' => (string)$am['amenityName'],
                'iconClass'   => (string)$am['iconClass'],
            ];
        }
    } catch (Throwable $e) {
    }

    $result = [];
    foreach ($rooms as $r) {
        $rid = (int)$r['roomID'];
        $ams = $amenitiesByRoom[$rid] ?? [];
        $result[] = [
            'roomID'            => $rid,
            'motelID'           => (int)$r['motelID'],
            'roomName'          => $r['roomName'],
            'price'             => (float)$r['price'],
            'area'              => (float)$r['area'],
            'status'            => $r['status'] ?? 'available',
            'deletedAt'         => $r['deletedAt'],
            'hasActiveContract' => !empty($activeContractMap[$rid]),
            'media'             => $mediaByRoom[$rid] ?? [],
            'amenities'         => $ams,
            'amenityIds'        => array_map(static fn($x) => (int)$x['amenityID'], $ams),
        ];
    }

    return $result;
}

switch ($action) {

    case 'amenities_list':
        jsonResponse([
            'success'   => true,
            'amenities' => getAllAmenitiesCatalog($pdo),
        ]);
        break;

    /* ==========================================================================
       1. LẤY CHI TIẾT KHU TRỌ & DANH SÁCH PHÒNG TRỌ THUỘC KHU TRỌ ĐÓ
       ========================================================================== */
    case 'motel_detail':
        $motelID = (int)getRoomParam('motelID', $jsonBody, 0);
        $fallbackUserId = (int)getRoomParam('landlordID', $jsonBody, 0);

        [$motel, $actorID, $actorRole] = verifyMotelOwnership($pdo, $motelID, $fallbackUserId);

        [$priceRange, $cleanDesc] = unpackMotelDescForRoom((string)($motel['description'] ?? ''));
        $suggestedPrice = parseSuggestedPriceFromRange($priceRange);

        // Lấy ảnh đại diện khu trọ
        $stmtThumb = $pdo->prepare("
            SELECT `fileUrl`
            FROM `media`
            WHERE `motelID` = ? AND `fileType` != 'video'
            ORDER BY `isThumbnail` DESC, `mediaID` ASC
            LIMIT 1
        ");
        $stmtThumb->execute([$motelID]);
        $thumbRow = $stmtThumb->fetch();

        // Lấy danh sách phòng (cả đang hoạt động và đã xóa mềm để quản lý Thùng rác)
        $stmtRooms = $pdo->prepare('
            SELECT `roomID`, `motelID`, `roomName`, `price`, `area`, `status`, `deletedAt`
            FROM `room`
            WHERE `motelID` = ?
            ORDER BY `deletedAt` IS NOT NULL ASC, `roomID` DESC
        ');
        $stmtRooms->execute([$motelID]);
        $rooms = hydrateRooms($pdo, $stmtRooms->fetchAll());

        jsonResponse([
            'success' => true,
            'motel'   => [
                'motelID'        => (int)$motel['motelID'],
                'landlordID'     => (int)$motel['landlordID'],
                'motelName'      => $motel['motelName'],
                'address'        => $motel['address'],
                'priceRange'     => $priceRange,
                'suggestedPrice' => $suggestedPrice,
                'description'    => $cleanDesc,
                'approvalStatus' => $motel['approvalStatus'],
                'thumbnailUrl'   => $thumbRow ? $thumbRow['fileUrl'] : null,
            ],
            'rooms'            => $rooms,
            'amenitiesCatalog' => getAllAmenitiesCatalog($pdo),
        ]);
        break;

    /* ==========================================================================
       2. THÊM PHÒNG MỚI HOẶC CẬP NHẬT THÔNG TIN PHÒNG + TẢI ẢNH/VIDEO RIÊNG TỪNG PHÒNG
       ========================================================================== */
    case 'create_or_update':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $motelID = (int)getRoomParam('motelID', $jsonBody, 0);
        $roomID = (int)getRoomParam('roomID', $jsonBody, 0);
        $fallbackUserId = (int)getRoomParam('landlordID', $jsonBody, 0);

        [$motel, $actorID, $actorRole] = verifyMotelOwnership($pdo, $motelID, $fallbackUserId);

        $roomName = (string)getRoomParam('roomName', $jsonBody, '');
        $priceRaw = preg_replace('/[^0-9.]/', '', (string)getRoomParam('price', $jsonBody, ''));
        $areaRaw = str_replace(',', '.', (string)getRoomParam('area', $jsonBody, ''));
        $status = (string)getRoomParam('status', $jsonBody, 'available');

        $price = is_numeric($priceRaw) ? (float)$priceRaw : 0.0;
        $area = is_numeric($areaRaw) ? (float)$areaRaw : 0.0;

        if ($roomName === '') {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Tên / Số phòng (VD: Phòng 101).'], 422);
        }

        // Kiểm tra trùng tên phòng đang hoạt động trong cùng 1 khu trọ
        $stmtDupRoom = $pdo->prepare('
            SELECT `roomID`
            FROM `room`
            WHERE `motelID` = ? AND LOWER(TRIM(`roomName`)) = LOWER(TRIM(?)) AND `deletedAt` IS NULL AND `roomID` <> ?
            LIMIT 1
        ');
        $stmtDupRoom->execute([$motelID, $roomName, $roomID]);
        if ($stmtDupRoom->fetch()) {
            jsonResponse([
                'success' => false,
                'message' => "Khu trọ này đã có phòng mang tên \"{$roomName}\". Vui lòng đặt tên/số phòng khác!"
            ], 409);
        }
        if ($price <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Tiền phòng hợp lệ (lớn hơn 0 VNĐ).'], 422);
        }
        if ($area <= 0) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập Diện tích phòng hợp lệ (lớn hơn 0 m²).'], 422);
        }

        $allowedStatuses = ['available', 'occupied', 'maintenance'];
        if (!in_array($status, $allowedStatuses, true)) {
            $status = 'available';
        }

        $isEdit = false;

        if ($roomID > 0) {
            $stmtCheck = $pdo->prepare('SELECT * FROM `room` WHERE `roomID` = ? AND `motelID` = ? LIMIT 1');
            $stmtCheck->execute([$roomID, $motelID]);
            $existingRoom = $stmtCheck->fetch();

            if (!$existingRoom) {
                jsonResponse(['success' => false, 'message' => 'Không tìm thấy phòng cần chỉnh sửa trong khu trọ này.'], 404);
            }

            // Theo đặc tả Mục 2.2: Khóa thay đổi trạng thái phòng nếu đang có hợp đồng hiệu lực
            if (($existingRoom['status'] ?? '') !== $status && roomHasActiveContract($pdo, $roomID)) {
                jsonResponse([
                    'success' => false,
                    'message' => 'Phòng này đang có Hợp đồng hiệu lực nên hệ thống khóa không cho đổi trạng thái phòng!',
                ], 409);
            }

            $wasAlreadyAvailable = (($existingRoom['status'] ?? '') === 'available');

            $stmtUpd = $pdo->prepare('
                UPDATE `room`
                SET `roomName` = ?, `price` = ?, `area` = ?, `status` = ?
                WHERE `roomID` = ? AND `motelID` = ?
            ');
            $stmtUpd->execute([$roomName, $price, $area, $status, $roomID, $motelID]);
            $isEdit = true;
        } else {
            $wasAlreadyAvailable = false;
            $stmtIns = $pdo->prepare('
                INSERT INTO `room` (`motelID`, `roomName`, `price`, `area`, `status`, `deletedAt`)
                VALUES (?, ?, ?, ?, ?, NULL)
            ');
            $stmtIns->execute([$motelID, $roomName, $price, $area, $status]);
            $roomID = (int)$pdo->lastInsertId();
        }

        // Lưu danh sách tiện ích phòng (`room_amenity` quan hệ N-N)
        $amenityIdsRaw = getRoomParam('amenityIds', $jsonBody, null);
        if ($amenityIdsRaw !== null) {
            $parsedAmenityIds = [];
            if (is_array($amenityIdsRaw)) {
                $parsedAmenityIds = $amenityIdsRaw;
            } elseif (is_string($amenityIdsRaw) && $amenityIdsRaw !== '') {
                $decAm = json_decode($amenityIdsRaw, true);
                if (is_array($decAm)) {
                    $parsedAmenityIds = $decAm;
                }
            }
            $cleanAmenityIds = array_values(array_unique(array_filter(array_map('intval', $parsedAmenityIds), static fn($v) => $v > 0)));
            $pdo->prepare('DELETE FROM `room_amenity` WHERE `roomID` = ?')->execute([$roomID]);
            if (!empty($cleanAmenityIds)) {
                $stmtInsRa = $pdo->prepare('INSERT IGNORE INTO `room_amenity` (`roomID`, `amenityID`) VALUES (?, ?)');
                foreach ($cleanAmenityIds as $aid) {
                    $stmtInsRa->execute([$roomID, $aid]);
                }
            }
        }

        // Xử lý giữ lại các ảnh/video cũ của phòng khi chỉnh sửa
        $keepIdsRaw = (string)getRoomParam('keepMediaIds', $jsonBody, '');
        $keepIds = [];
        if ($keepIdsRaw !== '') {
            $decodedIds = json_decode($keepIdsRaw, true);
            if (is_array($decodedIds)) {
                $keepIds = array_values(array_filter(array_map('intval', $decodedIds), static fn($v) => $v > 0));
            }
        }

        if ($isEdit) {
            if (!empty($keepIds)) {
                $ph = implode(',', array_fill(0, count($keepIds), '?'));
                $params = array_merge([$roomID], $keepIds);
                $pdo->prepare("DELETE FROM `media` WHERE `roomID` = ? AND `mediaID` NOT IN ({$ph})")->execute($params);
            } else {
                $pdo->prepare('DELETE FROM `media` WHERE `roomID` = ?')->execute([$roomID]);
            }
        }

        // Xử lý upload nhiều tệp Ảnh & Video riêng cho phòng (`img/uploads/rooms/`)
        $uploadDir = dirname(__DIR__, 3) . '/img/uploads/rooms';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0775, true);
        }

        $allowedImageExt = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        $allowedVideoExt = ['mp4', 'webm', 'mov'];

        if (!empty($_FILES['roomMedia']['name'])) {
            $names = (array)$_FILES['roomMedia']['name'];
            $tmpNames = (array)$_FILES['roomMedia']['tmp_name'];
            $errors = (array)$_FILES['roomMedia']['error'];
            $sizes = (array)$_FILES['roomMedia']['size'];

            $stmtInsMedia = $pdo->prepare('
                INSERT INTO `media` (`motelID`, `roomID`, `ticketID`, `fileType`, `fileUrl`, `isThumbnail`)
                VALUES (NULL, ?, NULL, ?, ?, 0)
            ');

            for ($i = 0; $i < count($names); $i++) {
                if (($errors[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                if (($sizes[$i] ?? 0) > 40 * 1024 * 1024) {
                    continue;
                }

                $ext = strtolower(pathinfo((string)$names[$i], PATHINFO_EXTENSION));
                $fileType = null;
                if (in_array($ext, $allowedImageExt, true)) {
                    $fileType = 'image';
                } elseif (in_array($ext, $allowedVideoExt, true)) {
                    $fileType = 'video';
                } else {
                    continue;
                }

                $fileName = 'room_r' . $roomID . '_' . time() . '_' . $i . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                $destPath = $uploadDir . '/' . $fileName;

                if (move_uploaded_file((string)$tmpNames[$i], $destPath)) {
                    $relUrl = 'img/uploads/rooms/' . $fileName;
                    $stmtInsMedia->execute([$roomID, $fileType, $relUrl]);
                }
            }
        }

        // Đặt 1 ảnh làm Ảnh đại diện (`isThumbnail = 1`) cho phòng
        $thumbIndex = (int)getRoomParam('thumbnailIndex', $jsonBody, 0);
        $stmtRoomMedia = $pdo->prepare('SELECT `mediaID`, `fileType` FROM `media` WHERE `roomID` = ? ORDER BY `mediaID` ASC');
        $stmtRoomMedia->execute([$roomID]);
        $allRoomMedia = $stmtRoomMedia->fetchAll();

        if (!empty($allRoomMedia)) {
            $pdo->prepare('UPDATE `media` SET `isThumbnail` = 0 WHERE `roomID` = ?')->execute([$roomID]);
            $targetThumbId = null;
            if (isset($allRoomMedia[$thumbIndex])) {
                $targetThumbId = (int)$allRoomMedia[$thumbIndex]['mediaID'];
            } else {
                foreach ($allRoomMedia as $mItem) {
                    if ($mItem['fileType'] === 'image') {
                        $targetThumbId = (int)$mItem['mediaID'];
                        break;
                    }
                }
                if ($targetThumbId === null) {
                    $targetThumbId = (int)$allRoomMedia[0]['mediaID'];
                }
            }
            $pdo->prepare('UPDATE `media` SET `isThumbnail` = 1 WHERE `mediaID` = ?')->execute([$targetThumbId]);
        }

        writeAuditLog(
            $pdo,
            $actorID,
            $isEdit ? 'UPDATE_ROOM' : 'CREATE_ROOM',
            ($isEdit ? 'Cập nhật phòng #' : 'Thêm phòng mới #') . "{$roomID} ({$roomName}) tại khu trọ #{$motelID} — Giá: " . number_format($price, 0, ',', '.') . "đ, Diện tích: {$area}m², Trạng thái: {$status}"
        );

        // Tự động gửi Email + Notification cho người đăng ký `searchalert` khi phòng ở trạng thái `available`
        // (Áp dụng cho cả thêm phòng mới, mở lại phòng trống VÀ khi Chủ trọ chỉnh sửa thông tin phòng như giá/diện tích/tên phòng)
        $alertSent = ($status === 'available')
            ? dispatchRoomSearchAlerts($pdo, $roomID, $isEdit && $wasAlreadyAvailable)
            : 0;
        $alertNote = $alertSent > 0
            ? " (Đã tự động gửi thông báo & Email cho {$alertSent} người đăng ký tìm phòng phù hợp!)"
            : '';

        jsonResponse([
            'success'          => true,
            'roomID'           => $roomID,
            'alertsDispatched' => $alertSent,
            'message'          => $isEdit
                ? "Đã cập nhật thông tin phòng \"{$roomName}\" thành công!{$alertNote}"
                : "Đã thêm phòng \"{$roomName}\" vào khu trọ \"{$motel['motelName']}\" thành công!{$alertNote}",
        ]);
        break;

    /* ==========================================================================
       3. ĐỔI NHANH TRẠNG THÁI PHÒNG TRỌ (`available` / `maintenance` / `occupied`)
       ========================================================================== */
    case 'change_status':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $motelID = (int)getRoomParam('motelID', $jsonBody, 0);
        $roomID = (int)getRoomParam('roomID', $jsonBody, 0);
        $status = (string)getRoomParam('status', $jsonBody, '');
        $fallbackUserId = (int)getRoomParam('landlordID', $jsonBody, 0);

        [$motel, $actorID, $actorRole] = verifyMotelOwnership($pdo, $motelID, $fallbackUserId);

        if ($roomID <= 0 || !in_array($status, ['available', 'occupied', 'maintenance'], true)) {
            jsonResponse(['success' => false, 'message' => 'Tham số phòng hoặc trạng thái không hợp lệ.'], 422);
        }

        if (roomHasActiveContract($pdo, $roomID)) {
            jsonResponse([
                'success' => false,
                'message' => 'Phòng này đang có Hợp đồng hiệu lực nên không thể tự ý đổi trạng thái phòng!',
            ], 409);
        }

        $stmt = $pdo->prepare('UPDATE `room` SET `status` = ? WHERE `roomID` = ? AND `motelID` = ? AND `deletedAt` IS NULL');
        $stmt->execute([$status, $roomID, $motelID]);

        writeAuditLog($pdo, $actorID, 'UPDATE_ROOM_STATUS', "Đổi trạng thái phòng #{$roomID} (khu trọ #{$motelID}) sang {$status}");

        $alertSent = ($status === 'available') ? dispatchRoomSearchAlerts($pdo, $roomID) : 0;

        jsonResponse([
            'success'          => true,
            'alertsDispatched' => $alertSent,
            'message'          => 'Đã cập nhật trạng thái phòng thành công!' . ($alertSent > 0 ? " (Đã gửi Email báo phòng trống cho {$alertSent} người đăng ký!)" : ''),
        ]);
        break;

    /* ==========================================================================
       4. XÓA MỀM PHÒNG TRỌ (`deletedAt = NOW()`) & KHÔI PHỤC (`deletedAt = NULL`)
       ========================================================================== */
    case 'soft_delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $motelID = (int)getRoomParam('motelID', $jsonBody, 0);
        $roomID = (int)getRoomParam('roomID', $jsonBody, 0);
        $fallbackUserId = (int)getRoomParam('landlordID', $jsonBody, 0);

        [$motel, $actorID, $actorRole] = verifyMotelOwnership($pdo, $motelID, $fallbackUserId);

        if ($roomID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã phòng cần xóa.'], 422);
        }

        if (roomHasActiveContract($pdo, $roomID)) {
            jsonResponse([
                'success' => false,
                'message' => 'Không thể xóa phòng đang có Hợp đồng thuê còn hiệu lực!',
            ], 409);
        }

        $pdo->prepare('UPDATE `room` SET `deletedAt` = NOW() WHERE `roomID` = ? AND `motelID` = ?')->execute([$roomID, $motelID]);

        writeAuditLog($pdo, $actorID, 'DELETE_ROOM_SOFT', "Xóa mềm phòng #{$roomID} thuộc khu trọ #{$motelID} ({$motel['motelName']})");

        jsonResponse([
            'success' => true,
            'message' => 'Đã chuyển phòng vào Thùng rác (Xóa mềm). Bạn có thể khôi phục bất cứ lúc nào!',
        ]);
        break;

    case 'restore':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $motelID = (int)getRoomParam('motelID', $jsonBody, 0);
        $roomID = (int)getRoomParam('roomID', $jsonBody, 0);
        $fallbackUserId = (int)getRoomParam('landlordID', $jsonBody, 0);

        [$motel, $actorID, $actorRole] = verifyMotelOwnership($pdo, $motelID, $fallbackUserId);

        if ($roomID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã phòng cần khôi phục.'], 422);
        }

        $pdo->prepare('UPDATE `room` SET `deletedAt` = NULL WHERE `roomID` = ? AND `motelID` = ?')->execute([$roomID, $motelID]);

        writeAuditLog($pdo, $actorID, 'RESTORE_ROOM', "Khôi phục phòng #{$roomID} từ Thùng rác thuộc khu trọ #{$motelID}");
        dispatchRoomSearchAlerts($pdo, $roomID);

        jsonResponse([
            'success' => true,
            'message' => 'Đã khôi phục phòng trọ hoạt động trở lại!',
        ]);
        break;

    /* ==========================================================================
       5. DANH SÁCH PHÒNG TRỌ CÔNG KHAI CHO TRANG CHỦ TÌM KIẾM (`public_rooms`)
       ========================================================================== */
    case 'public_rooms':
        $stmt = $pdo->query("
            SELECT
                r.`roomID`, r.`motelID`, r.`roomName`, r.`price`, r.`area`, r.`status`, r.`deletedAt`,
                m.`motelName`, m.`address`, m.`latitude`, m.`longitude`,
                u.`fullName` AS `landlordName`, u.`phone` AS `landlordPhone`
            FROM `room` r
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` u ON u.`userID` = m.`landlordID`
            WHERE r.`deletedAt` IS NULL
              AND m.`approvalStatus` = 'approved'
            ORDER BY (r.`status` = 'available') DESC, r.`roomID` DESC
        ");
        $rows = $stmt->fetchAll();

        $hydrated = hydrateRooms($pdo, $rows);
        $metaByRoom = [];
        $motelIds = [];
        foreach ($rows as $row) {
            $rid = (int)$row['roomID'];
            $mid = (int)$row['motelID'];
            $motelIds[$mid] = true;
            $metaByRoom[$rid] = [
                'motelName'     => $row['motelName'],
                'address'       => $row['address'],
                'latitude'      => $row['latitude'],
                'longitude'     => $row['longitude'],
                'landlordName'  => $row['landlordName'] ?? null,
                'landlordPhone' => $row['landlordPhone'] ?? null,
            ];
        }

        // Lấy ảnh đại diện khu trọ & điểm đánh giá trung bình khu trọ
        $motelThumbs = [];
        $motelRatings = [];
        if (!empty($motelIds)) {
            $mIds = array_keys($motelIds);
            $ph = implode(',', array_fill(0, count($mIds), '?'));
            $stmtMT = $pdo->prepare("
                SELECT `motelID`, `fileUrl`
                FROM `media`
                WHERE `motelID` IN ({$ph}) AND `fileType` != 'video'
                ORDER BY `isThumbnail` DESC, `mediaID` ASC
            ");
            $stmtMT->execute($mIds);
            foreach ($stmtMT->fetchAll() as $mt) {
                $mid = (int)$mt['motelID'];
                if (!isset($motelThumbs[$mid])) {
                    $motelThumbs[$mid] = $mt['fileUrl'];
                }
            }

            $stmtMR = $pdo->prepare("
                SELECT `motelID`, ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
                FROM `review`
                WHERE `motelID` IN ({$ph})
                GROUP BY `motelID`
            ");
            $stmtMR->execute($mIds);
            foreach ($stmtMR->fetchAll() as $mr) {
                $motelRatings[(int)$mr['motelID']] = [
                    'avgRating'   => (float)$mr['avgRating'],
                    'reviewCount' => (int)$mr['reviewCount'],
                ];
            }
        }

        $publicRooms = [];
        foreach ($hydrated as $item) {
            $rid = $item['roomID'];
            $mid = $item['motelID'];
            $meta = $metaByRoom[$rid] ?? [];
            $rStat = $motelRatings[$mid] ?? ['avgRating' => null, 'reviewCount' => 0];
            $publicRooms[] = array_merge($item, $meta, [
                'motelThumbnailUrl' => $motelThumbs[$mid] ?? null,
                'avgRating'         => $rStat['avgRating'],
                'reviewCount'       => $rStat['reviewCount'],
            ]);
        }

        jsonResponse([
            'success'          => true,
            'rooms'            => $publicRooms,
            'amenitiesCatalog' => getAllAmenitiesCatalog($pdo),
        ]);
        break;

    /* ==========================================================================
       6. XEM CHI TIẾT CÔNG KHAI 1 PHÒNG TRỌ (KÈM KHU TRỌ, CHỦ TRỌ, ẢNH PHÒNG & PHÒNG KHÁC)
       ========================================================================== */
    case 'public_room_detail':
        $roomID = (int)getRoomParam('roomID', $jsonBody, 0);
        if ($roomID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã phòng trọ hợp lệ.'], 422);
        }

        $stmt = $pdo->prepare("
            SELECT
                r.`roomID`, r.`motelID`, r.`roomName`, r.`price`, r.`area`, r.`status`, r.`deletedAt`,
                m.`landlordID`, m.`motelName`, m.`address`, m.`latitude`, m.`longitude`, m.`description` AS `motelDescription`,
                u.`fullName` AS `landlordName`, u.`phone` AS `landlordPhone`, u.`email` AS `landlordEmail`
            FROM `room` r
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` u ON u.`userID` = m.`landlordID`
            WHERE r.`roomID` = ?
              AND r.`deletedAt` IS NULL
              AND m.`approvalStatus` = 'approved'
            LIMIT 1
        ");
        $stmt->execute([$roomID]);
        $row = $stmt->fetch();

        if (!$row) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy phòng trọ hoặc phòng đã bị gỡ.'], 404);
        }

        $hydratedArr = hydrateRooms($pdo, [$row]);
        $roomDetail = $hydratedArr[0];
        $motelID = (int)$row['motelID'];
        [$priceRange, $cleanMotelDesc] = unpackMotelDescForRoom((string)($row['motelDescription'] ?? ''));

        // Lấy ảnh/video chung của khu trọ
        $stmtMotelMedia = $pdo->prepare("
            SELECT `mediaID`, `motelID`, `fileType`, `fileUrl`, `isThumbnail`
            FROM `media`
            WHERE `motelID` = ?
            ORDER BY `isThumbnail` DESC, `mediaID` ASC
        ");
        $stmtMotelMedia->execute([$motelID]);
        $motelMedia = [];
        foreach ($stmtMotelMedia->fetchAll() as $mm) {
            $motelMedia[] = [
                'mediaID'     => (int)$mm['mediaID'],
                'fileType'    => $mm['fileType'],
                'fileUrl'     => $mm['fileUrl'],
                'isThumbnail' => (int)$mm['isThumbnail'],
            ];
        }

        // Lấy các phòng khác cùng khu trọ
        $stmtOthers = $pdo->prepare("
            SELECT `roomID`, `motelID`, `roomName`, `price`, `area`, `status`, `deletedAt`
            FROM `room`
            WHERE `motelID` = ? AND `roomID` != ? AND `deletedAt` IS NULL
            ORDER BY (`status` = 'available') DESC, `roomID` ASC
            LIMIT 8
        ");
        $stmtOthers->execute([$motelID, $roomID]);
        $otherRooms = hydrateRooms($pdo, $stmtOthers->fetchAll());

        // Lấy điểm uy tín cá nhân của Chủ trọ từ đánh giá 2 chiều Hợp đồng (`motelID IS NULL`)
        $stmtLRep = $pdo->prepare("
            SELECT ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
            FROM `review`
            WHERE `targetUserID` = ? AND `motelID` IS NULL
        ");
        $stmtLRep->execute([(int)$row['landlordID']]);
        $lRepRow = $stmtLRep->fetch();

        jsonResponse([
            'success'    => true,
            'room'       => $roomDetail,
            'motel'      => [
                'motelID'            => $motelID,
                'landlordID'         => (int)$row['landlordID'],
                'landlordName'       => $row['landlordName'] ?? 'Chủ trọ SecondHome',
                'landlordPhone'      => $row['landlordPhone'] ?? '',
                'landlordEmail'      => $row['landlordEmail'] ?? '',
                'landlordReputation' => [
                    'avgRating'   => $lRepRow && $lRepRow['avgRating'] !== null ? (float)$lRepRow['avgRating'] : null,
                    'reviewCount' => $lRepRow ? (int)$lRepRow['reviewCount'] : 0,
                ],
                'motelName'     => $row['motelName'],
                'address'       => $row['address'],
                'latitude'      => $row['latitude'],
                'longitude'     => $row['longitude'],
                'priceRange'    => $priceRange,
                'description'   => $cleanMotelDesc,
                'media'         => $motelMedia,
            ],
            'otherRooms' => $otherRooms,
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API phòng trọ không được hỗ trợ.'], 400);
}
