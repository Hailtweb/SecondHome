<?php
/**
 * SecondHome - User Account Management & Landlord CCCD Upgrade API
 * File: Src/Backend/api/users.php
 * Bám sát Đặc tả Mục 4.1, 4.3 & bảng `user`, `role`, `notification`, `auditlog` trong CSDL `secondhomenew`:
 * - Người thuê gửi yêu cầu nâng cấp lên Chủ trọ:
 *   + Kiểm tra bắt buộc phải có Số điện thoại (`user.phone` - đặc biệt với tài khoản đăng nhập bằng Google)
 *   + Lưu Số CCCD (`user.cccd`) và tải tệp Ảnh chụp CCCD (`user.cccdImage`) lên máy chủ (`img/uploads/cccd/`)
 * - Admin quản lý & duyệt tài khoản:
 *   + Lấy danh sách tài khoản thực tế từ bảng `user`
 *   + Duyệt nâng cấp Chủ trọ (`roleID: 3 -> 2`) hoặc Từ chối kèm lý do (gửi thông báo vào bảng `notification`)
 *   + Khóa tạm thời (`status = 'locked'`), Cấm vĩnh viễn (`status = 'banned'`) hoặc Mở khóa (`status = 'active'`)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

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

function getParam(string $key, array $jsonBody, $default = '')
{
    if (array_key_exists($key, $jsonBody)) {
        return is_string($jsonBody[$key]) ? trim($jsonBody[$key]) : $jsonBody[$key];
    }
    if (isset($_POST[$key])) {
        return is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key];
    }
    return $default;
}

switch ($action) {

    /* ==========================================================================
       1. NGƯỜI THUÊ GỬI HỒ SƠ NÂNG CẤP TÀI KHOẢN LÊN CHỦ TRỌ (SĐT + SỐ CCCD + ẢNH CCCD)
       ========================================================================== */
    case 'request_upgrade':
        $userRow = requireLoggedInUser($pdo, 'Phiên đăng nhập không hợp lệ. Vui lòng đăng nhập lại trước khi nâng cấp tài khoản.');
        $userID = (int)$userRow['userID'];

        if (!$userRow) {
            jsonResponse([
                'success' => false,
                'message' => 'Không tìm thấy tài khoản người dùng trong CSDL.'
            ], 404);
        }

        if ((int)$userRow['roleID'] === 2) {
            jsonResponse([
                'success' => false,
                'message' => 'Tài khoản của bạn đã là Chủ trọ rồi!'
            ], 400);
        }

        $phone       = trim((string)($_POST['phone'] ?? getParam('phone', $jsonBody, $userRow['phone'] ?? '')));
        $cccd        = preg_replace('/[^0-9]/', '', (string)($_POST['cccd'] ?? getParam('cccd', $jsonBody, '')));
        $qrExtracted = trim((string)($_POST['qrInfo'] ?? getParam('qrInfo', $jsonBody, '')));

        // 1. Kiểm tra bắt buộc phải có Số điện thoại (đặc biệt khi đăng nhập bằng Google chưa có SĐT)
        if ($phone === '' || !preg_match('/^[0-9+\-\s]{9,15}$/', $phone)) {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng nhập Số điện thoại hợp lệ (9 - 11 chữ số) để nâng cấp tài khoản lên Chủ trọ!'
            ], 400);
        }

        // 2. Kiểm tra Số CCCD (9 số CMND cũ hoặc 12 số CCCD gắn chip)
        if ($cccd === '' || !in_array(strlen($cccd), [9, 12], true)) {
            jsonResponse([
                'success' => false,
                'message' => 'Số CCCD không hợp lệ. Vui lòng nhập đúng 12 chữ số CCCD (hoặc quét mã QR trên thẻ CCCD)!'
            ], 400);
        }

        // 2B. Kiểm tra không được trùng Số điện thoại và Số CCCD với tài khoản khác
        $stmtDupPhone = $pdo->prepare('SELECT `userID` FROM `user` WHERE `phone` = ? AND `userID` <> ? LIMIT 1');
        $stmtDupPhone->execute([$phone, $userID]);
        if ($stmtDupPhone->fetch()) {
            jsonResponse([
                'success' => false,
                'message' => "Số điện thoại \"{$phone}\" đã được sử dụng bởi một tài khoản khác!"
            ], 409);
        }

        $stmtDupCccd = $pdo->prepare('SELECT `userID` FROM `user` WHERE `cccd` = ? AND `userID` <> ? LIMIT 1');
        $stmtDupCccd->execute([$cccd, $userID]);
        if ($stmtDupCccd->fetch()) {
            jsonResponse([
                'success' => false,
                'message' => "Số CCCD \"{$cccd}\" đã được định danh trên một tài khoản khác trong hệ thống!"
            ], 409);
        }

        // 3. Xử lý tải lên tệp Ảnh chụp CCCD (`user.cccdImage`)
        $savedImagePath = $userRow['cccdImage'] ?? null;

        if (!empty($_FILES['cccdImage']) && $_FILES['cccdImage']['error'] === UPLOAD_ERR_OK) {
            $tmpName  = $_FILES['cccdImage']['tmp_name'];
            $origName = $_FILES['cccdImage']['name'];
            $fileSize = (int)$_FILES['cccdImage']['size'];

            if ($fileSize > 8 * 1024 * 1024) {
                jsonResponse([
                    'success' => false,
                    'message' => 'Kích thước ảnh CCCD không được vượt quá 8MB.'
                ], 400);
            }

            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
            if (!in_array($ext, $allowedExts, true)) {
                jsonResponse([
                    'success' => false,
                    'message' => 'Định dạng ảnh CCCD không hợp lệ. Chỉ chấp nhận JPG, PNG hoặc WEBP.'
                ], 400);
            }

            $uploadDir = __DIR__ . '/../../../img/uploads/cccd';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0777, true);
            }

            $newFileName = 'cccd_u' . $userID . '_' . time() . '.' . $ext;
            $destPath = $uploadDir . '/' . $newFileName;

            if (!move_uploaded_file($tmpName, $destPath)) {
                jsonResponse([
                    'success' => false,
                    'message' => 'Không thể lưu tệp ảnh CCCD lên máy chủ.'
                ], 500);
            }

            // Lưu đường dẫn tương đối từ thư mục gốc của dự án
            $oldCccdRel = (string)($userRow['cccdImage'] ?? '');
            $savedImagePath = 'img/uploads/cccd/' . $newFileName;

            // Tự động dọn ảnh CCCD cũ trên ổ cứng nếu không còn tài khoản nào khác tham chiếu
            if ($oldCccdRel !== '' && $oldCccdRel !== $savedImagePath && str_starts_with($oldCccdRel, 'img/uploads/cccd/')) {
                $stmtRef = $pdo->prepare('SELECT COUNT(*) FROM `user` WHERE `cccdImage` = ? AND `userID` <> ?');
                $stmtRef->execute([$oldCccdRel, $userID]);
                if ((int)$stmtRef->fetchColumn() === 0) {
                    $oldFullPath = __DIR__ . '/../../../' . $oldCccdRel;
                    if (is_file($oldFullPath)) {
                        @unlink($oldFullPath);
                    }
                }
            }
        }

        if (empty($savedImagePath)) {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng tải lên hình ảnh chụp mặt trước thẻ CCCD để Quản trị viên đối chiếu!'
            ], 400);
        }

        // 4. Cập nhật `phone`, `cccd`, `cccdImage` vào bảng `user` trong MySQL
        $stmtUpd = $pdo->prepare("
            UPDATE `user`
            SET `phone` = :phone,
                `cccd` = :cccd,
                `cccdImage` = :img
            WHERE `userID` = :uid
        ");
        $stmtUpd->execute([
            ':phone' => $phone,
            ':cccd'  => $cccd,
            ':img'   => $savedImagePath,
            ':uid'   => $userID,
        ]);

        // Cập nhật lại $_SESSION['user']
        if (isset($_SESSION['user']) && (int)$_SESSION['user']['userID'] === $userID) {
            $_SESSION['user']['phone']     = $phone;
            $_SESSION['user']['cccd']      = $cccd;
            $_SESSION['user']['cccdImage'] = $savedImagePath;
        }

        // Tạo thông báo xác nhận đã gửi hồ sơ trong bảng `notification`
        $stmtNotif = $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ");
        $stmtNotif->execute([
            ':uid'     => $userID,
            ':title'   => 'Đã gửi hồ sơ nâng cấp tài khoản Chủ trọ',
            ':content' => "Hệ thống đã ghi nhận Số điện thoại ({$phone}), Số CCCD ({$cccd}) và ảnh chụp CCCD của bạn. Hồ sơ đang chờ Quản trị viên phê duyệt.",
        ]);

        $qrLogNote = $qrExtracted !== '' ? " [Dữ liệu quét QR CCCD: {$qrExtracted}]" : '';
        writeAuditLog(
            $pdo,
            $userID,
            'USER_REQUEST_LANDLORD_UPGRADE',
            "Người thuê #{$userID} ({$userRow['fullName']}) gửi yêu cầu nâng cấp lên Chủ trọ. SĐT: {$phone}, Số CCCD: {$cccd}, Ảnh: {$savedImagePath}.{$qrLogNote}"
        );

        jsonResponse([
            'success'   => true,
            'message'   => 'Đã gửi hồ sơ nâng cấp Chủ trọ thành công! Vui lòng chờ Quản trị viên kiểm tra CCCD và phê duyệt.',
            'phone'     => $phone,
            'cccd'      => $cccd,
            'cccdImage' => $savedImagePath,
        ]);
        break;

    case 'check_admin_session':
        $adminRow = requireAdminSession($pdo);
        jsonResponse([
            'success' => true,
            'admin'   => [
                'userID'   => (int)$adminRow['userID'],
                'roleID'   => (int)$adminRow['roleID'],
                'username' => (string)$adminRow['username'],
                'fullName' => (string)$adminRow['fullName']
            ]
        ]);
        break;

    /* ==========================================================================
       2. LẤY DANH SÁCH TÀI KHOẢN & YÊU CẦU DUYỆT NÂNG CẤP CHỦ TRỌ (CHO TRANG ADMIN)
       ========================================================================== */
    case 'list_users':
        requireAdminSession($pdo);
        $stmt = $pdo->query("
            SELECT u.`userID`, u.`roleID`, r.`roleName`, u.`username`, u.`fullName`,
                   u.`phone`, u.`email`, u.`cccd`, u.`cccdImage`, u.`googleID`, u.`status`
            FROM `user` u
            LEFT JOIN `role` r ON u.`roleID` = r.`roleID`
            ORDER BY
                CASE WHEN (u.`roleID` = 3 AND u.`cccd` IS NOT NULL AND u.`cccd` != '' AND u.`cccdImage` IS NOT NULL AND u.`cccdImage` != '') THEN 0 ELSE 1 END,
                u.`userID` DESC
        ");
        $rows = $stmt->fetchAll();

        // Lấy thêm thông tin quét QR CCCD gần nhất từ bảng `auditlog` (nếu có) mà không cần thêm cột thừa vào bảng `user`
        $qrMap = [];
        try {
            $stmtQr = $pdo->query("
                SELECT `userID`, `changeDetails`
                FROM `auditlog`
                WHERE `action` = 'USER_REQUEST_LANDLORD_UPGRADE'
                ORDER BY `logID` DESC
            ");
            foreach ($stmtQr->fetchAll() as $logRow) {
                $lUid = (int)($logRow['userID'] ?? 0);
                if ($lUid > 0 && !isset($qrMap[$lUid])) {
                    if (preg_match('/\[Dữ liệu quét QR CCCD:\s*(.+?)\]/u', (string)$logRow['changeDetails'], $m)) {
                        $qrMap[$lUid] = trim($m[1]);
                    }
                }
            }
        } catch (Throwable $e) {}

        $users = [];
        foreach ($rows as $r) {
            $uid = (int)$r['userID'];
            $roleID = (int)$r['roleID'];
            $hasCccdRequest = (
                $roleID === 3 &&
                !empty($r['cccd']) &&
                !empty($r['cccdImage'])
            );

            $users[] = [
                'userID'         => $uid,
                'roleID'         => $roleID,
                'roleName'       => $r['roleName'] ?? ($roleID === 1 ? 'Admin' : ($roleID === 2 ? 'Landlord' : 'Tenant')),
                'username'       => $r['username'],
                'fullName'       => $r['fullName'],
                'phone'          => $r['phone'] ?? '',
                'email'          => $r['email'],
                'cccd'           => $r['cccd'] ?? null,
                'cccdImage'      => $r['cccdImage'] ?? null,
                'qrInfo'         => $qrMap[$uid] ?? null,
                'googleID'       => $r['googleID'] ?? null,
                'status'         => $r['status'] ?? 'active',
                'upgradeRequest' => $hasCccdRequest,
            ];
        }

        jsonResponse([
            'success' => true,
            'users'   => $users,
        ]);
        break;

    /* ==========================================================================
       3. ADMIN PHÊ DUYỆT NÂNG CẤP TÀI KHOẢN LÊN CHỦ TRỌ (`roleID: 3 -> 2`)
       ========================================================================== */
    case 'approve_upgrade':
        $adminRow = requireAdminSession($pdo);
        $targetUserID = (int)getParam('userID', $jsonBody, 0);
        if ($targetUserID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã người dùng (userID).'], 400);
        }

        $stmtFind = $pdo->prepare("SELECT * FROM `user` WHERE `userID` = :uid LIMIT 1");
        $stmtFind->execute([':uid' => $targetUserID]);
        $targetUser = $stmtFind->fetch();

        if (!$targetUser) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy tài khoản trong CSDL.'], 404);
        }

        // Cập nhật `roleID = 2` (Landlord) và `status = 'active'` trong bảng `user`
        $stmtApprove = $pdo->prepare("
            UPDATE `user`
            SET `roleID` = 2, `status` = 'active'
            WHERE `userID` = :uid
        ");
        $stmtApprove->execute([':uid' => $targetUserID]);

        // Nếu người đang đăng nhập trên cùng trình duyệt là user này thì đồng bộ luôn Session
        if (isset($_SESSION['user']) && (int)$_SESSION['user']['userID'] === $targetUserID) {
            $_SESSION['user']['roleID']   = 2;
            $_SESSION['user']['roleName'] = 'Landlord';
            $_SESSION['user']['role']     = 'Chủ trọ';
        }

        // Gửi thông báo vào bảng `notification`
        $stmtNotif = $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ");
        $stmtNotif->execute([
            ':uid'     => $targetUserID,
            ':title'   => 'Chúc mừng! Yêu cầu nâng cấp Chủ trọ đã được duyệt',
            ':content' => "Quản trị viên đã xác thực hồ sơ CCCD ({$targetUser['cccd']}) của bạn. Tài khoản của bạn đã chính thức trở thành Chủ trọ và có thể đăng khu trọ mới!",
        ]);

        $adminID = (int)($_SESSION['user']['userID'] ?? 1);
        writeAuditLog(
            $pdo,
            $adminID,
            'APPROVE_LANDLORD_UPGRADE',
            "Quản trị viên phê duyệt nâng cấp Chủ trọ (roleID: 3 -> 2) cho tài khoản #{$targetUserID} ({$targetUser['fullName']} - SĐT: {$targetUser['phone']} - CCCD: {$targetUser['cccd']})."
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã phê duyệt hồ sơ CCCD và nâng cấp \"{$targetUser['fullName']}\" lên Chủ trọ (roleID = 2)!"
        ]);
        break;

    /* ==========================================================================
       4. ADMIN TỪ CHỐI HỒ SƠ NÂNG CẤP CHỦ TRỌ (BẮT BUỘC NHẬP LÝ DO PHẢN HỒI)
       ========================================================================== */
    case 'reject_upgrade':
        $adminRow = requireAdminSession($pdo);
        $targetUserID = (int)getParam('userID', $jsonBody, 0);
        $reason       = (string)getParam('reason', $jsonBody, '');

        if ($targetUserID <= 0 || $reason === '') {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng nhập lý do từ chối hồ sơ CCCD để gửi thông báo cho người dùng.'
            ], 400);
        }

        $stmtFind = $pdo->prepare("SELECT * FROM `user` WHERE `userID` = :uid LIMIT 1");
        $stmtFind->execute([':uid' => $targetUserID]);
        $targetUser = $stmtFind->fetch();

        if (!$targetUser) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy tài khoản trong CSDL.'], 404);
        }

        // Xóa `cccdImage` khỏi bản ghi đang chờ để người dùng có thể gửi lại ảnh CCCD mới
        $stmtReject = $pdo->prepare("
            UPDATE `user`
            SET `cccdImage` = NULL
            WHERE `userID` = :uid
        ");
        $stmtReject->execute([':uid' => $targetUserID]);

        if (isset($_SESSION['user']) && (int)$_SESSION['user']['userID'] === $targetUserID) {
            $_SESSION['user']['cccdImage'] = null;
        }

        // Gửi thông báo kèm lý do từ chối vào bảng `notification`
        $stmtNotif = $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ");
        $stmtNotif->execute([
            ':uid'     => $targetUserID,
            ':title'   => 'Hồ sơ nâng cấp Chủ trọ bị từ chối',
            ':content' => "Yêu cầu nâng cấp Chủ trọ của bạn chưa được phê duyệt. Lý do từ Quản trị viên: \"{$reason}\". Vui lòng kiểm tra và gửi lại hồ sơ CCCD.",
        ]);

        $adminID = (int)($_SESSION['user']['userID'] ?? 1);
        writeAuditLog(
            $pdo,
            $adminID,
            'REJECT_LANDLORD_UPGRADE',
            "Từ chối yêu cầu nâng cấp Chủ trọ của tài khoản #{$targetUserID} ({$targetUser['fullName']}). Lý do: {$reason}"
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã từ chối hồ sơ nâng cấp của \"{$targetUser['fullName']}\" và gửi thông báo lý do phản hồi!"
        ]);
        break;

    /* ==========================================================================
       5. ADMIN KHÓA TẠM THỜI (`locked`), CẤM VĨNH VIỄN (`banned`) HOẶC MỞ KHÓA (`active`)
       ========================================================================== */
    case 'update_status':
        $adminRow = requireAdminSession($pdo);
        $targetUserID = (int)getParam('userID', $jsonBody, 0);
        $newStatus    = (string)getParam('status', $jsonBody, '');
        $reason       = (string)getParam('reason', $jsonBody, '');

        if ($targetUserID <= 0 || !in_array($newStatus, ['active', 'locked', 'banned'], true)) {
            jsonResponse([
                'success' => false,
                'message' => 'Thông tin cập nhật trạng thái tài khoản không hợp lệ.'
            ], 400);
        }

        $stmtFind = $pdo->prepare("SELECT * FROM `user` WHERE `userID` = :uid LIMIT 1");
        $stmtFind->execute([':uid' => $targetUserID]);
        $targetUser = $stmtFind->fetch();

        if (!$targetUser) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy tài khoản trong CSDL.'], 404);
        }

        if ((int)$targetUser['roleID'] === 1) {
            jsonResponse(['success' => false, 'message' => 'Không thể khóa hoặc cấm tài khoản Quản trị viên (Admin).'], 403);
        }

        $stmtUpdStatus = $pdo->prepare("UPDATE `user` SET `status` = :st WHERE `userID` = :uid");
        $stmtUpdStatus->execute([
            ':st'  => $newStatus,
            ':uid' => $targetUserID,
        ]);

        $adminID = (int)($_SESSION['user']['userID'] ?? 1);
        $safeName = htmlspecialchars((string)$targetUser['fullName'], ENT_QUOTES, 'UTF-8');
        $safeUsername = htmlspecialchars((string)$targetUser['username'], ENT_QUOTES, 'UTF-8');
        $safeReason = htmlspecialchars($reason !== '' ? $reason : 'Theo quyết định kiểm duyệt của Quản trị viên hệ thống.', ENT_QUOTES, 'UTF-8');
        $timeStr = date('d/m/Y H:i:s') . ' (GMT+7)';

        if ($newStatus === 'locked') {
            $actionCode = 'LOCK_USER_ACCOUNT';
            $logMsg = "Khóa tạm thời (status = 'locked') tài khoản #{$targetUserID} (@{$targetUser['username']} - {$targetUser['fullName']}). Lý do: {$reason}";
            $notifTitle = 'Tài khoản của bạn đã bị khóa tạm thời';
            $notifContent = "Tài khoản @{$targetUser['username']} đã chuyển sang trạng thái khóa tạm thời. Lý do: " . ($reason !== '' ? $reason : 'Vi phạm quy định hệ thống.');
            $mailSubject = '[SecondHome] Thông báo khóa tạm thời tài khoản của bạn';
            $mailHeadline = 'Tài khoản của bạn đã bị khóa tạm thời';
            $badgeBg = '#FEF3C7';
            $badgeColor = '#B45309';
            $statusLabel = 'KHÓA TẠM THỜI (LOCKED)';
            $mailNote = 'Trong thời gian bị khóa, bạn sẽ tạm thời không thể đăng nhập vào hệ thống SecondHome. Nếu cần hỗ trợ hoặc khiếu nại, vui lòng phản hồi lại Email này để Quản trị viên xem xét mở khóa.';
        } elseif ($newStatus === 'banned') {
            $actionCode = 'BAN_USER_ACCOUNT';
            $logMsg = "Cấm vĩnh viễn (status = 'banned') tài khoản #{$targetUserID} (@{$targetUser['username']} - {$targetUser['fullName']}). Lý do: {$reason}";
            $notifTitle = 'Tài khoản của bạn đã bị cấm vĩnh viễn';
            $notifContent = "Tài khoản @{$targetUser['username']} đã bị cấm vĩnh viễn khỏi hệ thống. Lý do: " . ($reason !== '' ? $reason : 'Vi phạm nghiêm trọng chính sách SecondHome.');
            $mailSubject = '[SecondHome] Thông báo cấm vĩnh viễn tài khoản';
            $mailHeadline = 'Tài khoản của bạn đã bị cấm vĩnh viễn';
            $badgeBg = '#FEE2E2';
            $badgeColor = '#B91C1C';
            $statusLabel = 'CẤM VĨNH VIỄN (BANNED)';
            $mailNote = 'Tài khoản này đã bị vô hiệu hóa vĩnh viễn trên hệ thống SecondHome do vi phạm chính sách. Nếu bạn cho rằng đây là nhầm lẫn, vui lòng liên hệ Quản trị viên qua Email này.';
        } else {
            $actionCode = 'UNLOCK_USER_ACCOUNT';
            $logMsg = "Mở khóa tài khoản #{$targetUserID} (@{$targetUser['username']} - {$targetUser['fullName']}) trở lại trạng thái hoạt động (status = 'active').";
            $notifTitle = 'Tài khoản của bạn đã được mở khóa hoạt động trở lại';
            $notifContent = "Quản trị viên đã mở khóa tài khoản @{$targetUser['username']}. Bạn có thể đăng nhập và sử dụng đầy đủ tính năng SecondHome bình thường.";
            $mailSubject = '[SecondHome] Thông báo mở khóa tài khoản thành công';
            $mailHeadline = 'Tài khoản của bạn đã được mở khóa trở lại';
            $badgeBg = '#D1FAE5';
            $badgeColor = '#047857';
            $statusLabel = 'ĐANG HOẠT ĐỘNG (ACTIVE)';
            $mailNote = 'Tài khoản của bạn đã được khôi phục trạng thái hoạt động bình thường. Bạn có thể đăng nhập lại vào SecondHome ngay bây giờ.';
        }

        // Lưu thông báo vào bảng `notification`
        $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ")->execute([
            ':uid'     => $targetUserID,
            ':title'   => $notifTitle,
            ':content' => $notifContent,
        ]);

        // Gửi Email thông báo thật về hộp thư của người dùng qua Gmail SMTP
        $emailSent = false;
        $targetEmail = trim((string)($targetUser['email'] ?? ''));
        if ($targetEmail !== '' && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            $reasonRowHtml = $newStatus !== 'active'
                ? "<p style='margin:0 0 8px;'><strong>Lý do từ Quản trị viên:</strong> {$safeReason}</p>"
                : ($reason !== '' ? "<p style='margin:0 0 8px;'><strong>Ghi chú từ Quản trị viên:</strong> {$safeReason}</p>" : '');

            $htmlBody = "
                <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #d2e6ed;border-radius:16px;overflow:hidden;background:#ffffff;color:#001C44;'>
                    <div style='background:linear-gradient(135deg,#001C44,#0C5776,#2D99AE);color:#ffffff;padding:22px 24px;'>
                        <div style='font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#BCFEFE;font-weight:700;'>SecondHome · Thông Báo Trạng Thái Tài Khoản</div>
                        <h2 style='margin:6px 0 0;font-size:20px;line-height:1.35;'>{$mailHeadline}</h2>
                    </div>
                    <div style='padding:22px 24px;font-size:14px;line-height:1.65;color:#1e293b;'>
                        <p style='margin-top:0;'>Xin chào <strong>{$safeName}</strong> (<code>@{$safeUsername}</code>),</p>
                        <div style='margin:14px 0;padding:14px 16px;background:#f8fafc;border-left:4px solid #0C5776;border-radius:8px;'>
                            <p style='margin:0 0 8px;'><strong>Trạng thái hiện tại:</strong>
                                <span style='display:inline-block;padding:3px 10px;border-radius:999px;background:{$badgeBg};color:{$badgeColor};font-weight:800;font-size:12px;'>{$statusLabel}</span>
                            </p>
                            {$reasonRowHtml}
                            <p style='margin:0;font-size:13px;color:#64748b;'><strong>Thời gian thực hiện:</strong> {$timeStr}</p>
                        </div>
                        <p style='margin-bottom:0;color:#475569;'>{$mailNote}</p>
                    </div>
                    <div style='padding:14px 24px;background:#f1f5f9;font-size:12px;color:#64748b;text-align:center;'>
                        © 2026 SecondHome · Hệ thống Quản lý Chuỗi Nhà Trọ
                    </div>
                </div>
            ";

            $mailRes = sendCustomHtmlEmail($targetEmail, (string)$targetUser['fullName'], $mailSubject, $htmlBody);
            $emailSent = !empty($mailRes['sent']);
        }

        writeAuditLog($pdo, $adminID, $actionCode, $logMsg . ($emailSent ? " [Đã gửi Email tới {$targetEmail}]" : ''));

        $mailSuffix = $emailSent
            ? " và đã gửi Email thông báo về {$targetEmail}!"
            : '!';

        jsonResponse([
            'success'   => true,
            'emailSent' => $emailSent,
            'message'   => "Đã cập nhật trạng thái tài khoản \"{$targetUser['fullName']}\" thành \"{$newStatus}\"{$mailSuffix}"
        ]);
        break;

    /* ==========================================================================
       6. LẤY DANH SÁCH THÔNG BÁO CỦA NGƯỜI DÙNG ĐANG ĐĂNG NHẬP (`notification`)
          Tự động gắn `targetUrl` & `actionLabel` cho TẤT CẢ loại thông báo để bấm vào chuyển tới đúng trang/vị trí xem ngay
       ========================================================================== */
    case 'my_notifications':
        $uid = (int)($_SESSION['user']['userID'] ?? 0);
        if ($uid <= 0) {
            jsonResponse(['success' => false, 'code' => 'UNAUTHORIZED', 'notifications' => [], 'unreadTotal' => 0], 401);
        }

        $roleID = (int)($_SESSION['user']['roleID'] ?? 0);
        if ($roleID <= 0) {
            $stmtRole = $pdo->prepare('SELECT `roleID` FROM `user` WHERE `userID` = ? LIMIT 1');
            $stmtRole->execute([$uid]);
            $roleID = (int)($stmtRole->fetchColumn() ?: 3);
        }

        // Tải danh sách tên khu trọ để ánh xạ chính xác motelID cho thông báo Đánh giá / Phản hồi / Duyệt trọ
        $stmtMotels = $pdo->query('SELECT `motelID`, `motelName`, `approvalStatus` FROM `motel` ORDER BY CHAR_LENGTH(`motelName`) DESC');
        $allMotels = $stmtMotels ? $stmtMotels->fetchAll() : [];

        $findMotelFromText = static function (string $haystack) use ($allMotels): ?array {
            if (preg_match('/\[MOTEL:(\d+)\]/', $haystack, $mm)) {
                $mid = (int)$mm[1];
                foreach ($allMotels as $m) {
                    if ((int)$m['motelID'] === $mid) {
                        return $m;
                    }
                }
            }
            $hayLower = mb_strtolower($haystack, 'UTF-8');
            foreach ($allMotels as $m) {
                $mName = trim((string)($m['motelName'] ?? ''));
                if ($mName !== '' && mb_stripos($hayLower, mb_strtolower($mName, 'UTF-8')) !== false) {
                    return $m;
                }
            }
            return null;
        };

        $stmtN = $pdo->prepare("
            SELECT `notifyID`, `recipientID`, `title`, `content`, `isRead`,
                   DATE_FORMAT(`createdAt`, '%d/%m/%Y %H:%i') AS `createdAt`
            FROM `notification`
            WHERE `recipientID` = :uid
            ORDER BY `notifyID` DESC
            LIMIT 25
        ");
        $stmtN->execute([':uid' => $uid]);
        $rawNotifs = $stmtN->fetchAll();

        $enrichedNotifs = [];
        foreach ($rawNotifs as $n) {
            $title = (string)($n['title'] ?? '');
            $content = (string)($n['content'] ?? '');
            $titleLower = mb_strtolower($title, 'UTF-8');
            $combined = $title . ' ' . $content;
            $combinedLower = mb_strtolower($combined, 'UTF-8');

            $targetUrl = '../home/index.html#motelsSection';
            $actionLabel = 'Xem chi tiết trên SecondHome →';
            $actionColor = '#0C5776';

            if (preg_match('/\[ROOM:(\d+)\]/', $content, $rm)) {
                $content = trim((string)preg_replace('/\s*\[ROOM:\d+\]/', '', $content));
                $targetUrl = '../home/room-detail.html?roomID=' . (int)$rm[1];
                $actionLabel = 'Xem chi tiết phòng trống mới →';
                $actionColor = '#d97706';
            } elseif (
                $roleID === 1 && (
                    str_contains($combinedLower, 'vi phạm') ||
                    str_contains($titleLower, '🚩') ||
                    str_contains($combinedLower, 'kiểm duyệt bình luận') ||
                    str_contains($combinedLower, 'bị chặn')
                )
            ) {
                $targetUrl = '../admin/audit-log.html';
                $actionLabel = 'Mở Lưu vết & Xử lý vi phạm →';
                $actionColor = '#dc2626';
            } elseif (
                str_contains($titleLower, 'hợp đồng') ||
                str_contains($titleLower, 'trả phòng') ||
                str_contains($titleLower, 'gia hạn') ||
                str_contains($titleLower, 'thanh lý')
            ) {
                $targetUrl = '../contracts/index.html';
                $actionLabel = 'Mở trang Hợp đồng →';
                $actionColor = '#059669';
            } elseif (
                str_contains($titleLower, 'sự cố') ||
                str_contains($titleLower, 'sửa chữa') ||
                str_contains($titleLower, 'bảo trì')
            ) {
                $targetUrl = '../tickets/index.html';
                $actionLabel = 'Mở trang Báo cáo Sự cố →';
                $actionColor = '#ea580c';
            } elseif (
                str_contains($titleLower, 'đánh giá') ||
                str_contains($titleLower, 'phản hồi') ||
                str_contains($titleLower, '★') ||
                str_contains($titleLower, 'sao')
            ) {
                $isTwoWayPeerReview = str_contains($titleLower, 'đánh giá bạn') || str_contains($titleLower, 'chủ trọ đã đánh giá');
                $matchedMotel = $isTwoWayPeerReview ? null : $findMotelFromText($combined);
                if ($matchedMotel) {
                    $targetUrl = '../home/motel-detail.html?motelID=' . (int)$matchedMotel['motelID'] . '#reviewsSection';
                    $actionLabel = 'Xem mục Đánh giá khu trọ →';
                    $actionColor = '#d97706';
                } else {
                    $targetUrl = '../contracts/index.html';
                    $actionLabel = 'Xem đánh giá tại Hợp đồng →';
                    $actionColor = '#059669';
                }
            } elseif (
                str_contains($titleLower, 'stk') ||
                str_contains($titleLower, 'ngân hàng') ||
                str_contains($titleLower, 'mật khẩu') ||
                str_contains($titleLower, 'email') ||
                str_contains($titleLower, 'hồ sơ') ||
                str_contains($titleLower, 'điện thoại') ||
                str_contains($titleLower, 'bảo mật')
            ) {
                $targetUrl = '../profile/index.html';
                $actionLabel = 'Mở Hồ sơ & Cài đặt →';
                $actionColor = '#0C5776';
            } elseif (
                str_contains($titleLower, 'chi trả') ||
                str_contains($titleLower, 'payout') ||
                str_contains($titleLower, 'đối soát')
            ) {
                $targetUrl = ($roleID === 1) ? '../admin/payouts.html' : '../invoices/index.html';
                $actionLabel = ($roleID === 1) ? 'Mở trang Chi trả Chủ trọ →' : 'Xem lịch sử Chi trả & Hóa đơn →';
                $actionColor = '#0C5776';
            } elseif (
                str_contains($titleLower, 'hóa đơn') ||
                str_contains($titleLower, 'vietqr') ||
                str_contains($titleLower, 'sepay') ||
                str_contains($titleLower, 'momo') ||
                str_contains($titleLower, 'thanh toán') ||
                str_contains($titleLower, 'thu tiền') ||
                str_contains($titleLower, 'nhận tiền') ||
                str_contains($titleLower, 'gạch nợ') ||
                str_contains($titleLower, 'chuyển thiếu')
            ) {
                $targetUrl = '../invoices/index.html';
                $actionLabel = 'Mở trang Hóa đơn & Thanh toán →';
                $actionColor = '#db2777';
            } elseif (
                str_contains($combinedLower, 'khu trọ') ||
                str_contains($combinedLower, 'duyệt trọ') ||
                str_contains($combinedLower, 'phê duyệt')
            ) {
                $matchedMotel = $findMotelFromText($combined);
                if ($roleID === 1 && (str_contains($combinedLower, 'chờ duyệt') || str_contains($combinedLower, 'mới đăng') || str_contains($combinedLower, 'yêu cầu'))) {
                    $targetUrl = '../admin/approve-motel.html';
                    $actionLabel = 'Mở trang Duyệt khu trọ →';
                    $actionColor = '#0C5776';
                } elseif ($matchedMotel && ($matchedMotel['approvalStatus'] ?? '') === 'approved') {
                    $targetUrl = '../home/motel-detail.html?motelID=' . (int)$matchedMotel['motelID'];
                    $actionLabel = 'Xem chi tiết Khu trọ →';
                    $actionColor = '#0C5776';
                } else {
                    $targetUrl = '../landlord/post-motel.html';
                    $actionLabel = 'Mở Quản lý khu trọ →';
                    $actionColor = '#0C5776';
                }
            } elseif (
                str_contains($combinedLower, 'chủ trọ') ||
                str_contains($combinedLower, 'nâng cấp') ||
                str_contains($combinedLower, 'cccd') ||
                str_contains($combinedLower, 'tài khoản bị') ||
                str_contains($combinedLower, 'mở khóa')
            ) {
                if ($roleID === 1) {
                    $targetUrl = '../admin/manage-users.html';
                    $actionLabel = 'Mở Quản lý Tài khoản & CCCD →';
                    $actionColor = '#0C5776';
                } elseif (str_contains($combinedLower, 'chúc mừng') || str_contains($combinedLower, 'đã được duyệt')) {
                    $targetUrl = '../landlord/post-motel.html';
                    $actionLabel = 'Bắt đầu đăng khu trọ ngay →';
                    $actionColor = '#059669';
                } else {
                    $targetUrl = '../profile/index.html';
                    $actionLabel = 'Mở Hồ sơ cá nhân →';
                    $actionColor = '#0C5776';
                }
            } elseif (str_contains($combinedLower, 'hợp đồng')) {
                $targetUrl = '../contracts/index.html';
                $actionLabel = 'Mở trang Hợp đồng →';
                $actionColor = '#059669';
            } elseif (str_contains($combinedLower, 'hóa đơn')) {
                $targetUrl = '../invoices/index.html';
                $actionLabel = 'Mở trang Hóa đơn & Thanh toán →';
                $actionColor = '#db2777';
            } elseif (str_contains($combinedLower, 'sự cố')) {
                $targetUrl = '../tickets/index.html';
                $actionLabel = 'Mở trang Báo cáo Sự cố →';
                $actionColor = '#ea580c';
            }

            $content = trim((string)preg_replace('/\s*\[MOTEL:\d+\]/', '', $content));
            $n['content'] = $content;
            $n['targetUrl'] = $targetUrl;
            $n['actionLabel'] = $actionLabel;
            $n['actionColor'] = $actionColor;
            $enrichedNotifs[] = $n;
        }

        $stmtUnread = $pdo->prepare("SELECT COUNT(*) FROM `notification` WHERE `recipientID` = :uid AND `isRead` = 0");
        $stmtUnread->execute([':uid' => $uid]);
        $unreadTotal = (int)$stmtUnread->fetchColumn();

        jsonResponse([
            'success'       => true,
            'unreadTotal'   => $unreadTotal,
            'notifications' => $enrichedNotifs,
        ]);
        break;

    case 'mark_single_notification_read':
        $actorN = requireLoggedInUser($pdo, 'Vui lòng đăng nhập để cập nhật thông báo.');
        $uid = (int)$actorN['userID'];
        $notifyID = (int)getParam('notifyID', $jsonBody, 0);
        if ($notifyID > 0) {
            $stmtOne = $pdo->prepare("UPDATE `notification` SET `isRead` = 1 WHERE `notifyID` = :nid AND `recipientID` = :uid");
            $stmtOne->execute([':nid' => $notifyID, ':uid' => $uid]);
        }
        jsonResponse(['success' => true]);
        break;

    case 'mark_notifications_read':
        $actorN = requireLoggedInUser($pdo, 'Vui lòng đăng nhập để cập nhật thông báo.');
        $uid = (int)$actorN['userID'];
        $stmtM = $pdo->prepare("UPDATE `notification` SET `isRead` = 1 WHERE `recipientID` = :uid");
        $stmtM->execute([':uid' => $uid]);
        jsonResponse(['success' => true]);
        break;

    default:
        jsonResponse([
            'success' => false,
            'message' => 'Hành động API không hợp lệ.'
        ], 400);
}
