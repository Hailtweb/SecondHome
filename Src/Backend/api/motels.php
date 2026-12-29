<?php
/**
 * SecondHome - Motel Management & Admin Approval API (Connected to MySQL `motel`, `media`, `notification`, `auditlog`)
 * File: Src/Backend/api/motels.php
 * Bám sát Đặc tả Mục 2.1 (Quản lý khu trọ + ghim bản đồ + tải ảnh/video) & Mục 4.1 (Admin duyệt / từ chối kèm lý do)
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

function getMotelParam(string $key, array $jsonBody, $default = '')
{
    if (array_key_exists($key, $jsonBody)) {
        return is_string($jsonBody[$key]) ? trim($jsonBody[$key]) : $jsonBody[$key];
    }
    if (isset($_POST[$key])) {
        return is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key];
    }
    return $default;
}

/**
 * Tách dòng "[Giá tham khảo: ...]" khỏi description để không cần thêm cột thừa ngoài 12 bảng ERD
 */
function unpackMotelDescription(string $rawDesc): array
{
    $priceRange = '';
    $cleanDesc = $rawDesc;
    if (preg_match('/^\[Giá tham khảo:\s*(.+?)\]\r?\n?(.*)$/su', $rawDesc, $m)) {
        $priceRange = trim($m[1]);
        $cleanDesc = trim($m[2]);
    }
    return [$priceRange, $cleanDesc];
}

function packMotelDescription(string $priceRange, string $desc): string
{
    $priceRange = trim($priceRange);
    $desc = trim($desc);
    if ($priceRange === '') {
        return $desc;
    }
    return "[Giá tham khảo: {$priceRange}]\n{$desc}";
}

/**
 * Lấy danh sách media (ảnh & video) của danh sách motelID
 */
function attachMediaToMotels(PDO $pdo, array $motels): array
{
    if (empty($motels)) {
        return [];
    }

    $ids = array_map(static fn($m) => (int)$m['motelID'], $motels);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmtMedia = $pdo->prepare("
        SELECT `mediaID`, `motelID`, `fileType`, `fileUrl`, `isThumbnail`, `uploadedAt`
        FROM `media`
        WHERE `motelID` IN ({$placeholders})
        ORDER BY `isThumbnail` DESC, `mediaID` ASC
    ");
    $stmtMedia->execute($ids);

    $mediaByMotel = [];
    foreach ($stmtMedia->fetchAll() as $row) {
        $mid = (int)$row['motelID'];
        $mediaByMotel[$mid][] = [
            'mediaID'     => (int)$row['mediaID'],
            'motelID'     => $mid,
            'fileType'    => $row['fileType'],
            'fileUrl'     => $row['fileUrl'],
            'isThumbnail' => (int)$row['isThumbnail'],
            'uploadedAt'  => $row['uploadedAt'],
        ];
    }

    // Lấy điểm đánh giá trung bình & tổng số đánh giá từ bảng `review`
    $stmtRev = $pdo->prepare("
        SELECT `motelID`, ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
        FROM `review`
        WHERE `motelID` IN ({$placeholders})
        GROUP BY `motelID`
    ");
    $stmtRev->execute($ids);
    $reviewStatsByMotel = [];
    foreach ($stmtRev->fetchAll() as $rvRow) {
        $reviewStatsByMotel[(int)$rvRow['motelID']] = [
            'avgRating'   => (float)$rvRow['avgRating'],
            'reviewCount' => (int)$rvRow['reviewCount'],
        ];
    }

    $result = [];
    foreach ($motels as $m) {
        $mid = (int)$m['motelID'];
        [$priceRange, $cleanDesc] = unpackMotelDescription((string)($m['description'] ?? ''));
        $rvStat = $reviewStatsByMotel[$mid] ?? ['avgRating' => null, 'reviewCount' => 0];

        $result[] = [
            'motelID'        => $mid,
            'landlordID'     => (int)$m['landlordID'],
            'landlordName'   => $m['landlordName'] ?? null,
            'landlordPhone'  => $m['landlordPhone'] ?? null,
            'landlordEmail'  => $m['landlordEmail'] ?? null,
            'motelName'      => $m['motelName'],
            'priceRange'     => $priceRange,
            'address'        => $m['address'],
            'latitude'       => $m['latitude'],
            'longitude'      => $m['longitude'],
            'description'    => $cleanDesc,
            'approvalStatus' => $m['approvalStatus'] ?? 'pending',
            'rejectReason'   => $m['rejectReason'] ?? null,
            'avgRating'      => $rvStat['avgRating'],
            'reviewCount'    => $rvStat['reviewCount'],
            'media'          => $mediaByMotel[$mid] ?? [],
        ];
    }

    return $result;
}

switch ($action) {

    /* ==========================================================================
       1. CHỦ TRỌ ĐĂNG KHU TRỌ MỚI HOẶC CHỈNH SỬA KHU TRỌ (`motel` + `media`)
       ========================================================================== */
    case 'create_or_update':
        $owner = requireLoggedInUser($pdo, 'Vui lòng đăng nhập bằng tài khoản Chủ trọ trước khi đăng khu trọ.');
        $landlordID = (int)$owner['userID'];
        if (!in_array((int)$owner['roleID'], [1, 2], true)) {
            jsonResponse([
                'success' => false,
                'message' => 'Tài khoản của bạn chưa được cấp quyền Chủ trọ. Vui lòng nâng cấp tài khoản trước!'
            ], 403);
        }

        $motelID     = (int)($_POST['motelID'] ?? 0);
        $motelName   = trim((string)($_POST['motelName'] ?? ''));
        $priceRange  = trim((string)($_POST['priceRange'] ?? ''));
        $address     = trim((string)($_POST['address'] ?? ''));
        $latitude    = trim((string)($_POST['latitude'] ?? '10.86512000'));
        $longitude   = trim((string)($_POST['longitude'] ?? '106.60085000'));
        $description = trim((string)($_POST['description'] ?? ''));
        $thumbIndex  = (int)($_POST['thumbnailIndex'] ?? 0);
        $keepIdsRaw  = (string)($_POST['keepMediaIds'] ?? '[]');
        $keepIds     = json_decode($keepIdsRaw, true);
        if (!is_array($keepIds)) {
            $keepIds = [];
        }

        if ($motelName === '' || $address === '' || $description === '') {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng nhập đầy đủ Tên khu trọ, Địa chỉ khu trọ và Mô tả chi tiết!'
            ], 400);
        }

        $packedDesc = packMotelDescription($priceRange, $description);
        $latFloat = is_numeric($latitude) ? (float)$latitude : 10.86512;
        $lngFloat = is_numeric($longitude) ? (float)$longitude : 106.60085;

        $isEdit = false;
        if ($motelID > 0) {
            // Chỉnh sửa khu trọ -> Tự động đưa lại về trạng thái `pending` chờ Admin phê duyệt lại
            $stmtChk = $pdo->prepare("SELECT `motelID` FROM `motel` WHERE `motelID` = :mid AND `landlordID` = :lid LIMIT 1");
            $stmtChk->execute([':mid' => $motelID, ':lid' => $landlordID]);
            if (!$stmtChk->fetch()) {
                jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ hoặc bạn không có quyền chỉnh sửa.'], 403);
            }

            $stmtUpd = $pdo->prepare("
                UPDATE `motel`
                SET `motelName` = :name,
                    `address` = :addr,
                    `latitude` = :lat,
                    `longitude` = :lng,
                    `description` = :desc,
                    `approvalStatus` = 'pending',
                    `rejectReason` = NULL
                WHERE `motelID` = :mid
            ");
            $stmtUpd->execute([
                ':name' => $motelName,
                ':addr' => $address,
                ':lat'  => $latFloat,
                ':lng'  => $lngFloat,
                ':desc' => $packedDesc,
                ':mid'  => $motelID,
            ]);

            // Xóa các media cũ mà người dùng đã bấm xóa trên giao diện chỉnh sửa
            $keepIntIds = array_values(array_filter(array_map('intval', $keepIds), static fn($v) => $v > 0));
            if (empty($keepIntIds)) {
                $pdo->prepare("DELETE FROM `media` WHERE `motelID` = :mid")->execute([':mid' => $motelID]);
            } else {
                $inClause = implode(',', array_fill(0, count($keepIntIds), '?'));
                $stmtDel = $pdo->prepare("DELETE FROM `media` WHERE `motelID` = ? AND `mediaID` NOT IN ({$inClause})");
                $stmtDel->execute(array_merge([$motelID], $keepIntIds));
            }
            $isEdit = true;
        } else {
            // Thêm mới khu trọ -> Trạng thái mặc định `pending`
            $stmtIns = $pdo->prepare("
                INSERT INTO `motel` (`landlordID`, `motelName`, `address`, `latitude`, `longitude`, `description`, `approvalStatus`, `rejectReason`)
                VALUES (:lid, :name, :addr, :lat, :lng, :desc, 'pending', NULL)
            ");
            $stmtIns->execute([
                ':lid'  => $landlordID,
                ':name' => $motelName,
                ':addr' => $address,
                ':lat'  => $latFloat,
                ':lng'  => $lngFloat,
                ':desc' => $packedDesc,
            ]);
            $motelID = (int)$pdo->lastInsertId();
        }

        // Xử lý lưu các tệp Ảnh & Video tải lên vào thư mục `img/uploads/motels/` và bảng `media`
        $uploadDir = __DIR__ . '/../../../img/uploads/motels';
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0777, true);
        }

        if (!empty($_FILES['mediaFiles']) && is_array($_FILES['mediaFiles']['name'])) {
            $fileCount = count($_FILES['mediaFiles']['name']);
            $allowedImg = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $allowedVid = ['mp4', 'webm', 'mov'];

            $stmtInsMedia = $pdo->prepare("
                INSERT INTO `media` (`motelID`, `roomID`, `ticketID`, `fileType`, `fileUrl`, `isThumbnail`, `uploadedAt`)
                VALUES (:mid, NULL, NULL, :ftype, :furl, :isThumb, NOW())
            ");

            for ($i = 0; $i < $fileCount; $i++) {
                if ($_FILES['mediaFiles']['error'][$i] !== UPLOAD_ERR_OK) {
                    continue;
                }
                $tmpPath  = $_FILES['mediaFiles']['tmp_name'][$i];
                $origName = (string)$_FILES['mediaFiles']['name'][$i];
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

                $fileType = null;
                if (in_array($ext, $allowedImg, true)) {
                    $fileType = 'image';
                } elseif (in_array($ext, $allowedVid, true)) {
                    $fileType = 'video';
                } else {
                    continue;
                }

                $safeName = 'motel_' . $motelID . '_' . time() . '_' . $i . '.' . $ext;
                $destPath = $uploadDir . '/' . $safeName;
                if (move_uploaded_file($tmpPath, $destPath)) {
                    $relativeUrl = 'img/uploads/motels/' . $safeName;
                    $stmtInsMedia->execute([
                        ':mid'     => $motelID,
                        ':ftype'   => $fileType,
                        ':furl'    => $relativeUrl,
                        ':isThumb' => 0,
                    ]);
                }
            }
        }

        // Đảm bảo có đúng 1 ảnh đại diện (`isThumbnail = 1`) cho khu trọ
        $stmtAllM = $pdo->prepare("SELECT `mediaID`, `fileType` FROM `media` WHERE `motelID` = :mid ORDER BY `mediaID` ASC");
        $stmtAllM->execute([':mid' => $motelID]);
        $allMediaRows = $stmtAllM->fetchAll();

        if (!empty($allMediaRows)) {
            $pdo->prepare("UPDATE `media` SET `isThumbnail` = 0 WHERE `motelID` = :mid")->execute([':mid' => $motelID]);
            $chosenMediaId = null;
            if (isset($allMediaRows[$thumbIndex])) {
                $chosenMediaId = (int)$allMediaRows[$thumbIndex]['mediaID'];
            } else {
                foreach ($allMediaRows as $row) {
                    if ($row['fileType'] === 'image') {
                        $chosenMediaId = (int)$row['mediaID'];
                        break;
                    }
                }
                if ($chosenMediaId === null) {
                    $chosenMediaId = (int)$allMediaRows[0]['mediaID'];
                }
            }
            $pdo->prepare("UPDATE `media` SET `isThumbnail` = 1 WHERE `mediaID` = :id")->execute([':id' => $chosenMediaId]);
        }

        // Ghi vết vào bảng `auditlog`
        writeAuditLog(
            $pdo,
            $landlordID,
            $isEdit ? 'UPDATE_MOTEL' : 'CREATE_MOTEL',
            ($isEdit ? 'Chỉnh sửa' : 'Đăng mới') . " khu trọ #{$motelID} (\"{$motelName}\" - Địa chỉ: {$address}). Trạng thái: pending."
        );

        jsonResponse([
            'success' => true,
            'motelID' => $motelID,
            'message' => $isEdit
                ? "Đã cập nhật khu trọ \"{$motelName}\"! Trạng thái đã đưa về Chờ Quản trị viên phê duyệt lại."
                : "Đã đăng khu trọ \"{$motelName}\" thành công vào CSDL! Hiện đang ở trạng thái Chờ Quản trị viên phê duyệt.",
        ]);
        break;

    /* ==========================================================================
       2. LẤY DANH SÁCH KHU TRỌ CỦA CHỦ TRỌ ĐANG ĐĂNG NHẬP (`post-motel.html`)
       ========================================================================== */
    case 'my_motels':
        $ownerRow = requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản Chủ trọ để xem danh sách khu trọ của bạn.');
        $landlordID = (int)$ownerRow['userID'];

        $stmt = $pdo->prepare("
            SELECT m.*, u.`fullName` AS `landlordName`, u.`phone` AS `landlordPhone`, u.`email` AS `landlordEmail`
            FROM `motel` m
            LEFT JOIN `user` u ON m.`landlordID` = u.`userID`
            WHERE m.`landlordID` = :lid
            ORDER BY m.`motelID` DESC
        ");
        $stmt->execute([':lid' => $landlordID]);
        $motels = attachMediaToMotels($pdo, $stmt->fetchAll());

        jsonResponse([
            'success' => true,
            'motels'  => $motels,
        ]);
        break;

    /* ==========================================================================
       3. LẤY TOÀN BỘ KHU TRỌ CHO TRANG ADMIN KIỂM DUYỆT (`approve-motel.html`, `admin/index.html`)
       ========================================================================== */
    case 'admin_list':
        requireAdminSession($pdo);
        $stmt = $pdo->query("
            SELECT m.*, u.`fullName` AS `landlordName`, u.`phone` AS `landlordPhone`, u.`email` AS `landlordEmail`
            FROM `motel` m
            LEFT JOIN `user` u ON m.`landlordID` = u.`userID`
            ORDER BY
                CASE WHEN m.`approvalStatus` = 'pending' THEN 0 ELSE 1 END,
                m.`motelID` DESC
        ");
        $motels = attachMediaToMotels($pdo, $stmt->fetchAll());

        jsonResponse([
            'success' => true,
            'motels'  => $motels,
        ]);
        break;

    /* ==========================================================================
       4. LẤY CÁC KHU TRỌ ĐÃ ĐƯỢC PHÊ DUYỆT CÔNG KHAI CHO TRANG CHỦ (`home/index.html`)
       ========================================================================== */
    case 'public_list':
        $stmt = $pdo->query("
            SELECT m.*, u.`fullName` AS `landlordName`, u.`phone` AS `landlordPhone`, u.`email` AS `landlordEmail`
            FROM `motel` m
            LEFT JOIN `user` u ON m.`landlordID` = u.`userID`
            WHERE m.`approvalStatus` = 'approved'
            ORDER BY m.`motelID` DESC
        ");
        $motels = attachMediaToMotels($pdo, $stmt->fetchAll());

        jsonResponse([
            'success' => true,
            'motels'  => $motels,
        ]);
        break;

    /* ==========================================================================
       5. ADMIN PHÊ DUYỆT KHU TRỌ (`approvalStatus = 'approved'`)
       ========================================================================== */
    case 'approve':
        $adminRow = requireAdminSession($pdo);
        $motelID = (int)getMotelParam('motelID', $jsonBody, 0);
        if ($motelID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã khu trọ (motelID).'], 400);
        }

        $stmtFind = $pdo->prepare("SELECT * FROM `motel` WHERE `motelID` = :mid LIMIT 1");
        $stmtFind->execute([':mid' => $motelID]);
        $motel = $stmtFind->fetch();

        if (!$motel) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ trong CSDL.'], 404);
        }

        $stmtApprove = $pdo->prepare("
            UPDATE `motel`
            SET `approvalStatus` = 'approved', `rejectReason` = NULL
            WHERE `motelID` = :mid
        ");
        $stmtApprove->execute([':mid' => $motelID]);

        // Gửi thông báo phê duyệt cho Chủ trọ vào bảng `notification`
        $stmtNotif = $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ");
        $stmtNotif->execute([
            ':uid'     => (int)$motel['landlordID'],
            ':title'   => "Khu trọ \"{$motel['motelName']}\" đã được phê duyệt!",
            ':content' => "Quản trị viên đã phê duyệt khu trọ \"{$motel['motelName']}\" ({$motel['address']}). Khu trọ hiện đã hiển thị công khai trên Trang chủ cho người thuê tìm kiếm.",
        ]);

        $adminID = (int)($_SESSION['user']['userID'] ?? 1);
        writeAuditLog(
            $pdo,
            $adminID,
            'APPROVE_MOTEL',
            "Phê duyệt công khai khu trọ #{$motelID} (\"{$motel['motelName']}\" - Địa chỉ: {$motel['address']})."
        );
        dispatchMotelSearchAlerts($pdo, $motelID);

        jsonResponse([
            'success' => true,
            'message' => "Đã phê duyệt khu trọ \"{$motel['motelName']}\"! Hiện đã hiển thị công khai trên Trang chủ.",
        ]);
        break;

    /* ==========================================================================
       6. ADMIN TỪ CHỐI KHU TRỌ (BẮT BUỘC NHẬP LÝ DO `rejectReason`)
       ========================================================================== */
    case 'reject':
        $adminRow = requireAdminSession($pdo);
        $motelID = (int)getMotelParam('motelID', $jsonBody, 0);
        $reason  = (string)getMotelParam('rejectReason', $jsonBody, '');

        if ($motelID <= 0 || $reason === '') {
            jsonResponse([
                'success' => false,
                'message' => 'Bắt buộc phải nhập lý do từ chối (rejectReason) để gửi thông báo phản hồi cho Chủ trọ!'
            ], 400);
        }

        $stmtFind = $pdo->prepare("SELECT * FROM `motel` WHERE `motelID` = :mid LIMIT 1");
        $stmtFind->execute([':mid' => $motelID]);
        $motel = $stmtFind->fetch();

        if (!$motel) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ trong CSDL.'], 404);
        }

        $stmtReject = $pdo->prepare("
            UPDATE `motel`
            SET `approvalStatus` = 'rejected', `rejectReason` = :reason
            WHERE `motelID` = :mid
        ");
        $stmtReject->execute([
            ':reason' => $reason,
            ':mid'    => $motelID,
        ]);

        // Đóng gói lý do thành thông báo đẩy vào bảng `notification` cho Chủ trọ
        $stmtNotif = $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ");
        $stmtNotif->execute([
            ':uid'     => (int)$motel['landlordID'],
            ':title'   => "Khu trọ \"{$motel['motelName']}\" bị từ chối kiểm duyệt",
            ':content' => "Lý do phản hồi từ Quản trị viên: \"{$reason}\". Vui lòng chỉnh sửa lại thông tin khu trọ và gửi duyệt lại.",
        ]);

        $adminID = (int)($_SESSION['user']['userID'] ?? 1);
        writeAuditLog(
            $pdo,
            $adminID,
            'REJECT_MOTEL',
            "Từ chối phê duyệt khu trọ #{$motelID} (\"{$motel['motelName']}\"). Lý do phản hồi (rejectReason): {$reason}"
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã từ chối khu trọ \"{$motel['motelName']}\" và gửi thông báo lý do cho Chủ trọ!",
        ]);
        break;

    /* ==========================================================================
       6. XEM CHI TIẾT CÔNG KHAI 1 KHU TRỌ (KÈM CHỦ TRỌ, ẢNH/VIDEO, PHÒNG TRỌ, ĐÁNH GIÁ)
       ========================================================================== */
    case 'public_detail':
        $motelID = (int)($_GET['motelID'] ?? 0);
        if ($motelID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã khu trọ hợp lệ.'], 422);
        }

        $stmt = $pdo->prepare("
            SELECT m.*, u.`fullName` AS `landlordName`, u.`phone` AS `landlordPhone`, u.`email` AS `landlordEmail`
            FROM `motel` m
            LEFT JOIN `user` u ON m.`landlordID` = u.`userID`
            WHERE m.`motelID` = ? AND m.`approvalStatus` = 'approved'
            LIMIT 1
        ");
        $stmt->execute([$motelID]);
        $row = $stmt->fetch();

        if (!$row) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ hoặc khu trọ chưa được phê duyệt công khai.'], 404);
        }

        $motelList = attachMediaToMotels($pdo, [$row]);
        $motelDetail = $motelList[0];

        // Lấy danh sách phòng đang hoạt động thuộc khu trọ này
        $stmtRooms = $pdo->prepare("
            SELECT `roomID`, `motelID`, `roomName`, `price`, `area`, `status`
            FROM `room`
            WHERE `motelID` = ? AND `deletedAt` IS NULL
            ORDER BY (`status` = 'available') DESC, `roomID` ASC
        ");
        $stmtRooms->execute([$motelID]);
        $roomRows = $stmtRooms->fetchAll();

        $roomMediaMap = [];
        $roomAmenityMap = [];
        if (!empty($roomRows)) {
            $rIds = array_map(static fn($r) => (int)$r['roomID'], $roomRows);
            $ph = implode(',', array_fill(0, count($rIds), '?'));
            $stmtRM = $pdo->prepare("
                SELECT `mediaID`, `roomID`, `fileType`, `fileUrl`, `isThumbnail`
                FROM `media`
                WHERE `roomID` IN ({$ph})
                ORDER BY `isThumbnail` DESC, `mediaID` ASC
            ");
            $stmtRM->execute($rIds);
            foreach ($stmtRM->fetchAll() as $rm) {
                $rid = (int)$rm['roomID'];
                $roomMediaMap[$rid][] = [
                    'mediaID'     => (int)$rm['mediaID'],
                    'fileType'    => $rm['fileType'],
                    'fileUrl'     => $rm['fileUrl'],
                    'isThumbnail' => (int)$rm['isThumbnail'],
                ];
            }

            try {
                $stmtRA = $pdo->prepare("
                    SELECT ra.`roomID`, a.`amenityID`, a.`amenityName`, a.`iconClass`
                    FROM `room_amenity` ra
                    INNER JOIN `amenity` a ON a.`amenityID` = ra.`amenityID`
                    WHERE ra.`roomID` IN ({$ph})
                    ORDER BY a.`sortOrder` ASC, a.`amenityID` ASC
                ");
                $stmtRA->execute($rIds);
                foreach ($stmtRA->fetchAll() as $ra) {
                    $rid = (int)$ra['roomID'];
                    $roomAmenityMap[$rid][] = [
                        'amenityID'   => (int)$ra['amenityID'],
                        'amenityName' => (string)$ra['amenityName'],
                        'iconClass'   => (string)$ra['iconClass'],
                    ];
                }
            } catch (Throwable $e) {
            }
        }

        $rooms = [];
        foreach ($roomRows as $rr) {
            $rid = (int)$rr['roomID'];
            $rooms[] = [
                'roomID'    => $rid,
                'motelID'   => (int)$rr['motelID'],
                'roomName'  => $rr['roomName'],
                'price'     => (float)$rr['price'],
                'area'      => (float)$rr['area'],
                'status'    => $rr['status'] ?? 'available',
                'media'     => $roomMediaMap[$rid] ?? [],
                'amenities' => $roomAmenityMap[$rid] ?? [],
            ];
        }

        // Lấy đánh giá (review) của khu trọ
        $stmtReviews = $pdo->prepare("
            SELECT rv.`reviewID`, rv.`reviewerID`, rv.`rating`, rv.`comment`, rv.`landlordReply`, rv.`repliedAt`, rv.`createdAt`, u.`fullName` AS `reviewerName`
            FROM `review` rv
            LEFT JOIN `user` u ON rv.`reviewerID` = u.`userID`
            WHERE rv.`motelID` = ?
            ORDER BY rv.`createdAt` DESC, rv.`reviewID` DESC
            LIMIT 30
        ");
        $stmtReviews->execute([$motelID]);
        $reviews = $stmtReviews->fetchAll();

        $avgRating = null;
        if (!empty($reviews)) {
            $sum = 0;
            foreach ($reviews as $rv) {
                $sum += (int)$rv['rating'];
            }
            $avgRating = round($sum / count($reviews), 1);
        }

        // Lấy điểm uy tín cá nhân của Chủ trọ từ đánh giá 2 chiều Hợp đồng (`motelID IS NULL`)
        $stmtLRep = $pdo->prepare("
            SELECT ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
            FROM `review`
            WHERE `targetUserID` = ? AND `motelID` IS NULL
        ");
        $stmtLRep->execute([(int)$motelDetail['landlordID']]);
        $lRepRow = $stmtLRep->fetch();
        $motelDetail['landlordReputation'] = [
            'avgRating'   => $lRepRow && $lRepRow['avgRating'] !== null ? (float)$lRepRow['avgRating'] : null,
            'reviewCount' => $lRepRow ? (int)$lRepRow['reviewCount'] : 0,
        ];

        jsonResponse([
            'success'   => true,
            'motel'     => $motelDetail,
            'rooms'     => $rooms,
            'reviews'   => $reviews,
            'avgRating' => $avgRating,
        ]);
        break;

    default:
        jsonResponse([
            'success' => false,
            'message' => 'Hành động API khu trọ không hợp lệ.'
        ], 400);
}
