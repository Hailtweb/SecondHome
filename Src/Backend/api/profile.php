<?php
/**
 * SecondHome - User Profile, Security Settings & Personal Activity API
 * File: Src/Backend/api/profile.php
 * - Xem thông tin cá nhân (`user` + `role`), trạng thái định danh CCCD, liên kết Google, thống kê theo vai trò & 15 hoạt động gần nhất (`auditlog`)
 * - Cập nhật Họ tên & Số điện thoại (tự động gửi Email thông báo bảo mật qua Gmail SMTP)
 * - Đổi Email mới có xác thực OTP 6 số (gửi cảnh báo bảo mật tới cả Email cũ & Email mới)
 * - Đổi mật khẩu (hỗ trợ cả tài khoản thường lẫn tài khoản Google OAuth xác thực qua OTP) + gửi Email thông báo
 * - Cài đặt Tài khoản Ngân hàng nhận chi trả (dành cho Chủ trọ) + gửi Email thông báo
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/sepay_config.php';
require_once __DIR__ . '/../config/rate_limiter.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

$pdo = getDbConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'me');

$rawBody = file_get_contents('php://input');
$jsonBody = [];
if (!empty($rawBody)) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

function getProfileParam(string $key, array $jsonBody, $default = '')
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

function getProfileActor(PDO $pdo, array $jsonBody): array
{
    return requireLoggedInUser($pdo, 'Vui lòng đăng nhập để xem và chỉnh sửa hồ sơ cá nhân.');
}

function syncSessionUserFromRow(array $u): array
{
    $roleID = (int)$u['roleID'];
    $roleLabel = 'Người thuê';
    if ($roleID === 1) {
        $roleLabel = 'Quản trị viên';
    } elseif ($roleID === 2) {
        $roleLabel = 'Chủ trọ';
    }

    $publicUser = [
        'userID'       => (int)$u['userID'],
        'roleID'       => $roleID,
        'roleName'     => $u['roleName'] ?? $roleLabel,
        'roleLabel'    => $roleLabel,
        'username'     => (string)$u['username'],
        'fullName'     => (string)$u['fullName'],
        'phone'        => (string)($u['phone'] ?? ''),
        'email'        => (string)$u['email'],
        'cccd'         => (string)($u['cccd'] ?? ''),
        'cccdImage'    => (string)($u['cccdImage'] ?? ''),
        'hasGoogleLink'=> !empty($u['googleID']),
        'status'       => (string)($u['status'] ?? 'active'),
    ];

    if (isset($_SESSION['user']) && (int)$_SESSION['user']['userID'] === (int)$u['userID']) {
        $_SESSION['user'] = array_merge($_SESSION['user'], $publicUser);
    }

    return $publicUser;
}

function getProfileOtpStorePath(): string
{
    return dirname(__DIR__, 3) . '/Data/otp_store.json';
}

function readProfileOtpStore(): array
{
    $path = getProfileOtpStorePath();
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string)@file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

function writeProfileOtpStore(array $store): void
{
    @file_put_contents(
        getProfileOtpStorePath(),
        json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );
}

/**
 * Gửi Email cảnh báo bảo mật HTML đồng bộ bảng màu SecondHome (#001C44 / #0C5776 / #2D99AE / #BCFEFE)
 */
function sendProfileSecurityEmail(string $toEmail, string $fullName, string $subject, string $headline, string $bodyLinesHtml): void
{
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $safeName = htmlspecialchars($fullName, ENT_QUOTES, 'UTF-8');
    $safeHeadline = htmlspecialchars($headline, ENT_QUOTES, 'UTF-8');
    $timeStr = date('d/m/Y H:i:s') . ' (GMT+7)';
    $ipStr = htmlspecialchars((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), ENT_QUOTES, 'UTF-8');

    $html = "
        <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #d2e6ed;border-radius:16px;overflow:hidden;background:#ffffff;color:#001C44;'>
            <div style='background:linear-gradient(135deg,#001C44,#0C5776,#2D99AE);color:#ffffff;padding:22px 24px;'>
                <span style='font-size:11px;font-weight:700;letter-spacing:0.8px;color:#BCFEFE;'>CẢNH BÁO BẢO MẬT TÀI KHOẢN SECONDHOME</span>
                <h2 style='margin:6px 0 0;font-size:19px;'>{$safeHeadline}</h2>
            </div>
            <div style='padding:24px;line-height:1.65;font-size:14px;'>
                <p>Xin chào <strong>{$safeName}</strong>,</p>
                {$bodyLinesHtml}
                <div style='background:#F2F8FA;border:1px solid #D2E6ED;border-radius:12px;padding:14px 16px;margin:16px 0;font-size:13px;color:#274963;'>
                    <div><strong>Thời gian thực hiện:</strong> {$timeStr}</div>
                    <div><strong>Địa chỉ IP:</strong> {$ipStr}</div>
                </div>
                <p style='font-size:12.5px;color:#5C7B91;margin-top:16px;'>Nếu bạn không thực hiện thay đổi này, hãy lập tức đổi lại mật khẩu hoặc liên hệ tổng đài SecondHome (<strong>0962019517</strong>) để được hỗ trợ khóa tài khoản kịp thời.</p>
            </div>
        </div>
    ";

    logEmailToOutbox($toEmail, $subject, $headline);
    sendCustomHtmlEmail($toEmail, $fullName, $subject, $html);
}

function pushProfileNotification(PDO $pdo, int $uid, string $title, string $content): void
{
    try {
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([$uid, $title, $content]);
    } catch (Throwable $e) {}
}

switch ($action) {

    /* ==========================================================================
       1. TẢI ĐẦY ĐỦ HỒ SƠ CÁ NHÂN, THỐNG KÊ THEO VAI TRÒ & LỊCH SỬ HOẠT ĐỘNG (`me`)
       ========================================================================== */
    case 'me':
        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];
        $roleID = (int)$user['roleID'];
        $profile = syncSessionUserFromRow($user);

        // Thống kê cá nhân theo đúng vai trò
        $roleStats = [];
        $payoutBank = null;
        $searchAlerts = [];

        if ($roleID === 2) {
            // Chủ trọ
            $motelCount = (int)$pdo->query("SELECT COUNT(*) FROM `motel` WHERE `landlordID` = {$uid}")->fetchColumn();
            $roomStats = $pdo->query("
                SELECT COUNT(*) AS `total`,
                       SUM(CASE WHEN r.`status` IN ('occupied','rented') THEN 1 ELSE 0 END) AS `occupied`,
                       SUM(CASE WHEN r.`status` = 'available' THEN 1 ELSE 0 END) AS `avail`
                FROM `room` r
                INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
                WHERE m.`landlordID` = {$uid} AND r.`deletedAt` IS NULL
            ")->fetch();
            $paidRev = (float)$pdo->query("
                SELECT COALESCE(SUM(i.`totalAmount`), 0)
                FROM `invoice` i
                INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
                WHERE c.`landlordID` = {$uid} AND i.`status` = 'paid'
            ")->fetchColumn();
            $revAgg = $pdo->query("
                SELECT COUNT(*) AS `cnt`, AVG(rv.`rating`) AS `avgR`
                FROM `review` rv
                INNER JOIN `motel` m ON m.`motelID` = rv.`motelID`
                WHERE m.`landlordID` = {$uid}
            ")->fetch();

            $roleStats = [
                ['label' => 'Khu trọ sở hữu', 'value' => (string)$motelCount, 'icon' => 'fa-building'],
                ['label' => 'Phòng đang thuê', 'value' => ((int)($roomStats['occupied'] ?? 0)) . ' / ' . ((int)($roomStats['total'] ?? 0)), 'icon' => 'fa-door-closed'],
                ['label' => 'Doanh thu đã thu', 'value' => number_format($paidRev, 0, ',', '.') . ' đ', 'icon' => 'fa-coins'],
                ['label' => 'Điểm đánh giá TB', 'value' => ((int)($revAgg['cnt'] ?? 0) > 0 ? number_format((float)$revAgg['avgR'], 1) . ' ★' : 'Chưa có'), 'icon' => 'fa-star'],
            ];
            $payoutBank = getLandlordBankConfig($uid);
        } elseif ($roleID === 1) {
            // Quản trị viên
            $totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM `user`")->fetchColumn();
            $totalMotels = (int)$pdo->query("SELECT COUNT(*) FROM `motel`")->fetchColumn();
            $pendingMotels = (int)$pdo->query("SELECT COUNT(*) FROM `motel` WHERE `approvalStatus` = 'pending'")->fetchColumn();
            $totalRooms = (int)$pdo->query("SELECT COUNT(*) FROM `room` WHERE `deletedAt` IS NULL")->fetchColumn();

            $roleStats = [
                ['label' => 'Tổng tài khoản', 'value' => (string)$totalUsers, 'icon' => 'fa-users'],
                ['label' => 'Tổng khu trọ', 'value' => (string)$totalMotels, 'icon' => 'fa-building'],
                ['label' => 'Khu trọ chờ duyệt', 'value' => (string)$pendingMotels, 'icon' => 'fa-hourglass-half'],
                ['label' => 'Tổng số phòng', 'value' => (string)$totalRooms, 'icon' => 'fa-bed'],
            ];
        } else {
            // Người thuê
            $activeContracts = (int)$pdo->query("SELECT COUNT(*) FROM `contract` WHERE `tenantID` = {$uid} AND `status` = 'active'")->fetchColumn();
            $unpaidInvoices = (int)$pdo->query("
                SELECT COUNT(*)
                FROM `invoice` i
                INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
                WHERE c.`tenantID` = {$uid} AND i.`status` <> 'paid'
            ")->fetchColumn();
            $ticketCount = (int)$pdo->query("SELECT COUNT(*) FROM `ticket` WHERE `tenantID` = {$uid}")->fetchColumn();

            $stmtAlerts = $pdo->prepare('SELECT `alertID`, `desiredLocation`, `maxPrice`, `minArea` FROM `searchalert` WHERE `tenantID` = ? ORDER BY `alertID` DESC');
            $stmtAlerts->execute([$uid]);
            $searchAlerts = $stmtAlerts->fetchAll();

            $roleStats = [
                ['label' => 'Hợp đồng đang thuê', 'value' => (string)$activeContracts, 'icon' => 'fa-file-signature'],
                ['label' => 'Hóa đơn chưa trả', 'value' => (string)$unpaidInvoices, 'icon' => 'fa-file-invoice-dollar'],
                ['label' => 'Sự cố đã báo', 'value' => (string)$ticketCount, 'icon' => 'fa-screwdriver-wrench'],
                ['label' => 'Tiêu chí canh phòng', 'value' => (string)count($searchAlerts), 'icon' => 'fa-bell'],
            ];
        }

        // 15 hoạt động gần nhất của chính tài khoản trong `auditlog`
        $stmtLogs = $pdo->prepare("
            SELECT `logID`, `action`, `ipAddress`, `changeDetails`,
                   DATE_FORMAT(`timestamp`, '%d/%m/%Y %H:%i:%s') AS `formattedTime`
            FROM `auditlog`
            WHERE `userID` = ?
            ORDER BY `logID` DESC
            LIMIT 15
        ");
        $stmtLogs->execute([$uid]);
        $recentActivities = $stmtLogs->fetchAll();

        // Điểm uy tín & danh sách đánh giá 2 chiều cá nhân (`review.motelID IS NULL`)
        $stmtPeerRev = $pdo->prepare("
            SELECT rv.`reviewID`, rv.`rating`, rv.`comment`,
                   DATE_FORMAT(rv.`createdAt`, '%d/%m/%Y %H:%i') AS `createdAt`,
                   u.`fullName` AS `reviewerName`, u.`roleID` AS `reviewerRoleID`
            FROM `review` rv
            LEFT JOIN `user` u ON u.`userID` = rv.`reviewerID`
            WHERE rv.`targetUserID` = ? AND rv.`motelID` IS NULL
            ORDER BY rv.`createdAt` DESC, rv.`reviewID` DESC
            LIMIT 20
        ");
        $stmtPeerRev->execute([$uid]);
        $peerReviews = $stmtPeerRev->fetchAll();
        $repAvg = null;
        if (!empty($peerReviews)) {
            $s = 0;
            foreach ($peerReviews as $pr) {
                $s += (int)$pr['rating'];
            }
            $repAvg = round($s / count($peerReviews), 1);
        }

        jsonResponse([
            'success'          => true,
            'profile'          => $profile,
            'roleStats'        => $roleStats,
            'payoutBank'       => $payoutBank,
            'searchAlerts'     => $searchAlerts,
            'recentActivities' => $recentActivities,
            'reputation'       => [
                'avgRating'   => $repAvg,
                'reviewCount' => count($peerReviews),
                'reviews'     => $peerReviews,
            ],
        ]);
        break;

    /* ==========================================================================
       2. CẬP NHẬT HỌ TÊN & SỐ ĐIỆN THOẠI (GỬI EMAIL THÔNG BÁO BẢO MẬT)
       ========================================================================== */
    case 'update_info':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];

        $fullName = trim((string)getProfileParam('fullName', $jsonBody, ''));
        $phone = preg_replace('/\s+/', '', (string)getProfileParam('phone', $jsonBody, ''));

        if (mb_strlen($fullName, 'UTF-8') < 2) {
            jsonResponse(['success' => false, 'message' => 'Họ và tên cần có ít nhất 2 ký tự.'], 422);
        }
        if ($phone !== '' && !preg_match('/^(0|\+84)[0-9]{8,10}$/', $phone)) {
            jsonResponse(['success' => false, 'message' => 'Số điện thoại không đúng định dạng Việt Nam (VD: 0909123456).'], 422);
        }

        $oldName = (string)$user['fullName'];
        $oldPhone = (string)($user['phone'] ?? '');

        if ($fullName === $oldName && $phone === $oldPhone) {
            jsonResponse(['success' => true, 'profile' => syncSessionUserFromRow($user), 'message' => 'Không có thay đổi nào cần lưu.']);
        }

        // Kiểm tra trùng SĐT nếu có nhập mới
        if ($phone !== '' && $phone !== $oldPhone) {
            $stmtChk = $pdo->prepare('SELECT `userID` FROM `user` WHERE `phone` = ? AND `userID` <> ? LIMIT 1');
            $stmtChk->execute([$phone, $uid]);
            if ($stmtChk->fetch()) {
                jsonResponse(['success' => false, 'message' => 'Số điện thoại này đã được sử dụng bởi một tài khoản khác!'], 409);
            }
        }

        $pdo->prepare('UPDATE `user` SET `fullName` = ?, `phone` = ? WHERE `userID` = ?')
            ->execute([$fullName, $phone !== '' ? $phone : null, $uid]);

        $changes = [];
        if ($fullName !== $oldName) {
            $changes[] = "Họ tên: \"{$oldName}\" → \"{$fullName}\"";
        }
        if ($phone !== $oldPhone) {
            $changes[] = 'Số điện thoại: "' . ($oldPhone ?: 'Chưa có') . '" → "' . ($phone ?: 'Đã xóa') . '"';
        }
        $changeSummary = implode('; ', $changes);

        writeAuditLog($pdo, $uid, 'UPDATE_PROFILE_INFO', "Cập nhật thông tin cá nhân: {$changeSummary}");
        pushProfileNotification($pdo, $uid, 'Cập nhật thông tin cá nhân thành công', $changeSummary);

        $safeChanges = htmlspecialchars($changeSummary, ENT_QUOTES, 'UTF-8');
        sendProfileSecurityEmail(
            (string)$user['email'],
            $fullName,
            '[SecondHome] Thông báo cập nhật thông tin cá nhân',
            'Thông tin cá nhân của bạn vừa được cập nhật',
            "<p>Tài khoản <strong>@" . htmlspecialchars((string)$user['username']) . "</strong> vừa cập nhật thông tin hồ sơ:</p>
             <p style='background:#EAF6F9;border-left:4px solid #0C5776;padding:12px 14px;border-radius:8px;font-weight:600;color:#001C44;'>{$safeChanges}</p>"
        );

        $user['fullName'] = $fullName;
        $user['phone'] = $phone;
        $updatedProfile = syncSessionUserFromRow($user);

        jsonResponse([
            'success' => true,
            'profile' => $updatedProfile,
            'message' => 'Đã cập nhật thông tin cá nhân và gửi Email thông báo bảo mật về hộp thư của bạn!',
        ]);
        break;

    /* ==========================================================================
       3. YÊU CẦU MÃ OTP 6 SỐ ĐỂ ĐỔI EMAIL MỚI (`request_email_otp`)
       ========================================================================== */
    case 'request_email_otp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];
        enforceRateLimit("profile_email_otp_cd_{$uid}", 1, 60, 'Gửi mã OTP đổi Email', $pdo, $uid);
        enforceRateLimit("profile_email_otp_15m_{$uid}", 5, 900, 'Gửi mã OTP đổi Email', $pdo, $uid);
        $newEmail = strtolower(trim((string)getProfileParam('newEmail', $jsonBody, '')));

        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            jsonResponse(['success' => false, 'message' => 'Địa chỉ Email mới không hợp lệ!'], 422);
        }
        if (strtolower((string)$user['email']) === $newEmail) {
            jsonResponse(['success' => false, 'message' => 'Email mới đang trùng với Email hiện tại của bạn.'], 422);
        }

        $stmtDup = $pdo->prepare('SELECT `userID` FROM `user` WHERE LOWER(`email`) = ? AND `userID` <> ? LIMIT 1');
        $stmtDup->execute([$newEmail, $uid]);
        if ($stmtDup->fetch()) {
            jsonResponse(['success' => false, 'message' => 'Email này đã được đăng ký bởi một tài khoản khác!'], 409);
        }

        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $store = readProfileOtpStore();
        $store["email_change_{$uid}"] = [
            'otp'       => $otp,
            'newEmail'  => $newEmail,
            'expiresAt' => time() + 600,
        ];
        writeProfileOtpStore($store);

        sendProfileSecurityEmail(
            $newEmail,
            (string)$user['fullName'],
            "[SecondHome] Mã OTP xác thực đổi Email: {$otp}",
            'Xác thực địa chỉ Email mới của bạn',
            "<p>Bạn vừa yêu cầu đổi Email tài khoản SecondHome sang địa chỉ này. Vui lòng nhập mã OTP 6 số bên dưới (hiệu lực 10 phút):</p>
             <div style='text-align:center;margin:18px 0;'><span style='display:inline-block;font-size:28px;font-weight:800;letter-spacing:8px;background:#001C44;color:#BCFEFE;padding:12px 26px;border-radius:12px;'>{$otp}</span></div>"
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã gửi mã OTP 6 số tới {$newEmail}. Vui lòng kiểm tra hộp thư để xác nhận!",
        ]);
        break;

    /* ==========================================================================
       4. XÁC NHẬN OTP & LƯU EMAIL MỚI (`confirm_email_change`)
       ========================================================================== */
    case 'confirm_email_change':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];
        $otpInput = preg_replace('/\s+/', '', (string)getProfileParam('otp', $jsonBody, ''));
        $newEmailInput = strtolower(trim((string)getProfileParam('newEmail', $jsonBody, '')));

        $store = readProfileOtpStore();
        $entry = $store["email_change_{$uid}"] ?? null;
        if (!$entry || ($entry['expiresAt'] ?? 0) < time()) {
            jsonResponse(['success' => false, 'message' => 'Mã OTP đã hết hạn hoặc chưa được yêu cầu. Vui lòng gửi lại mã mới!'], 422);
        }
        if ((string)$entry['otp'] !== $otpInput || ($newEmailInput !== '' && $newEmailInput !== (string)$entry['newEmail'])) {
            jsonResponse(['success' => false, 'message' => 'Mã OTP không chính xác! Vui lòng kiểm tra lại Email mới.'], 422);
        }

        $oldEmail = (string)$user['email'];
        $confirmedEmail = (string)$entry['newEmail'];

        $pdo->prepare('UPDATE `user` SET `email` = ? WHERE `userID` = ?')->execute([$confirmedEmail, $uid]);
        unset($store["email_change_{$uid}"]);
        writeProfileOtpStore($store);

        writeAuditLog($pdo, $uid, 'CHANGE_EMAIL', "Đổi địa chỉ Email tài khoản từ \"{$oldEmail}\" → \"{$confirmedEmail}\" (đã xác thực OTP).");
        pushProfileNotification($pdo, $uid, 'Đã cập nhật địa chỉ Email tài khoản', "Email của bạn đã được đổi sang {$confirmedEmail}.");

        $msgHtml = "<p>Địa chỉ Email tài khoản SecondHome của bạn vừa được thay đổi từ <strong>" . htmlspecialchars($oldEmail) . "</strong> sang <strong>" . htmlspecialchars($confirmedEmail) . "</strong>.</p>";
        sendProfileSecurityEmail($oldEmail, (string)$user['fullName'], '[SecondHome] Cảnh báo: Email tài khoản của bạn đã bị thay đổi', 'Địa chỉ Email tài khoản vừa thay đổi', $msgHtml);
        sendProfileSecurityEmail($confirmedEmail, (string)$user['fullName'], '[SecondHome] Xác nhận đổi Email tài khoản thành công', 'Đổi Email tài khoản thành công', $msgHtml);

        $user['email'] = $confirmedEmail;
        jsonResponse([
            'success' => true,
            'profile' => syncSessionUserFromRow($user),
            'message' => "Đã đổi Email thành công sang {$confirmedEmail} và gửi thông báo về cả Email cũ & mới!",
        ]);
        break;

    /* ==========================================================================
       5. GỬI OTP ĐẶT MẬT KHẨU (HỖ TRỢ TÀI KHOẢN GOOGLE OAUTH CHƯA NHỚ MẬT KHẨU)
       ========================================================================== */
    case 'request_pwd_otp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];
        enforceRateLimit("profile_pwd_otp_cd_{$uid}", 1, 60, 'Gửi mã OTP đổi mật khẩu', $pdo, $uid);
        enforceRateLimit("profile_pwd_otp_15m_{$uid}", 5, 900, 'Gửi mã OTP đổi mật khẩu', $pdo, $uid);
        $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $store = readProfileOtpStore();
        $store["pwd_change_{$uid}"] = [
            'otp'       => $otp,
            'expiresAt' => time() + 600,
        ];
        writeProfileOtpStore($store);

        sendProfileSecurityEmail(
            (string)$user['email'],
            (string)$user['fullName'],
            "[SecondHome] Mã OTP đổi mật khẩu: {$otp}",
            'Mã xác thực đổi / tạo mật khẩu mới',
            "<p>Bạn vừa yêu cầu mã OTP để đặt mật khẩu mới cho tài khoản SecondHome (hiệu lực 10 phút):</p>
             <div style='text-align:center;margin:18px 0;'><span style='display:inline-block;font-size:28px;font-weight:800;letter-spacing:8px;background:#001C44;color:#BCFEFE;padding:12px 26px;border-radius:12px;'>{$otp}</span></div>"
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã gửi mã OTP 6 số tới {$user['email']}!",
        ]);
        break;

    /* ==========================================================================
       6. ĐỔI MẬT KHẨU (MẬT KHẨU CŨ HOẶC OTP GMAIL) + GỬI EMAIL BẢO MẬT
       ========================================================================== */
    case 'change_password':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];

        $verifyMode = (string)getProfileParam('verifyMode', $jsonBody, 'password'); // 'password' | 'otp'
        $currentPassword = (string)getProfileParam('currentPassword', $jsonBody, '');
        $otpCode = preg_replace('/\s+/', '', (string)getProfileParam('otpCode', $jsonBody, ''));
        $newPassword = (string)getProfileParam('newPassword', $jsonBody, '');

        $pwdErr = validateStrongPassword($newPassword);
        if ($pwdErr !== null) {
            jsonResponse(['success' => false, 'message' => $pwdErr], 422);
        }

        if ($verifyMode === 'otp') {
            $store = readProfileOtpStore();
            $entry = $store["pwd_change_{$uid}"] ?? null;
            if (!$entry || ($entry['expiresAt'] ?? 0) < time() || (string)$entry['otp'] !== $otpCode) {
                jsonResponse(['success' => false, 'message' => 'Mã OTP không chính xác hoặc đã hết hạn!'], 422);
            }
            unset($store["pwd_change_{$uid}"]);
            writeProfileOtpStore($store);
        } else {
            if ($currentPassword === '' || !password_verify($currentPassword, (string)$user['password'])) {
                jsonResponse(['success' => false, 'message' => 'Mật khẩu hiện tại không chính xác! (Nếu bạn đăng nhập bằng Google, hãy chọn xác thực bằng OTP Gmail).'], 422);
            }
            if ($currentPassword === $newPassword) {
                jsonResponse(['success' => false, 'message' => 'Mật khẩu mới không được trùng với mật khẩu hiện tại.'], 422);
            }
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE `user` SET `password` = ? WHERE `userID` = ?')->execute([$newHash, $uid]);

        writeAuditLog($pdo, $uid, 'CHANGE_PASSWORD', 'Người dùng đã đổi mật khẩu tài khoản thành công (xác thực qua ' . ($verifyMode === 'otp' ? 'OTP Gmail' : 'Mật khẩu hiện tại') . ').');
        pushProfileNotification($pdo, $uid, 'Đổi mật khẩu thành công', 'Mật khẩu tài khoản của bạn vừa được cập nhật an toàn.');

        sendProfileSecurityEmail(
            (string)$user['email'],
            (string)$user['fullName'],
            '[SecondHome] Thông báo đổi mật khẩu thành công',
            'Mật khẩu tài khoản của bạn vừa được thay đổi',
            '<p>Mật khẩu đăng nhập tài khoản <strong>SecondHome</strong> của bạn vừa được thay đổi thành công.</p>'
        );

        jsonResponse([
            'success' => true,
            'message' => 'Đổi mật khẩu thành công! Hệ thống đã gửi Email thông báo bảo mật về hộp thư của bạn.',
        ]);
        break;

    /* ==========================================================================
       7. LƯU TÀI KHOẢN NGÂN HÀNG NHẬN CHI TRẢ DÀNH CHO CHỦ TRỌ (`save_payout_bank`)
       ========================================================================== */
    case 'save_payout_bank':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $user = getProfileActor($pdo, $jsonBody);
        $uid = (int)$user['userID'];
        if ((int)$user['roleID'] !== 2) {
            jsonResponse(['success' => false, 'message' => 'Chỉ tài khoản Chủ trọ mới cần thiết lập tài khoản ngân hàng nhận chi trả.'], 403);
        }

        $bankCode = strtoupper(trim((string)getProfileParam('bankCode', $jsonBody, '')));
        $accountNumber = preg_replace('/[^0-9A-Za-z]/', '', (string)getProfileParam('accountNumber', $jsonBody, ''));
        $accountName = strtoupper(trim((string)getProfileParam('accountName', $jsonBody, '')));

        if ($bankCode === '' || strlen($accountNumber) < 5 || $accountName === '') {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập đầy đủ Ngân hàng, Số tài khoản và Tên chủ tài khoản!'], 422);
        }

        saveLandlordBankConfig($uid, $bankCode, $accountNumber, $accountName);
        $savedBank = getLandlordBankConfig($uid);

        writeAuditLog($pdo, $uid, 'UPDATE_LANDLORD_BANK', "Chủ trọ cập nhật STK nhận chi trả: {$bankCode} - {$accountNumber} ({$accountName}).");
        pushProfileNotification($pdo, $uid, 'Đã cập nhật STK nhận chi trả Chủ trọ', "Ngân hàng: {$bankCode} · STK: {$accountNumber} · Chủ TK: {$accountName}");

        sendProfileSecurityEmail(
            (string)$user['email'],
            (string)$user['fullName'],
            '[SecondHome] Thông báo cập nhật tài khoản ngân hàng nhận chi trả',
            'Tài khoản ngân hàng nhận chi trả vừa được cập nhật',
            "<p>Thông tin tài khoản ngân hàng đối soát nhận tiền thuê phòng của bạn vừa được cập nhật:</p>
             <p style='background:#EAF6F9;border-left:4px solid #0C5776;padding:12px 14px;border-radius:8px;color:#001C44;'>
                <strong>Ngân hàng:</strong> " . htmlspecialchars($bankCode) . "<br>
                <strong>Số tài khoản:</strong> " . htmlspecialchars($accountNumber) . "<br>
                <strong>Chủ tài khoản:</strong> " . htmlspecialchars($accountName) . "
             </p>"
        );

        jsonResponse([
            'success'    => true,
            'payoutBank' => $savedBank,
            'message'    => 'Đã lưu tài khoản ngân hàng nhận chi trả và gửi Email thông báo xác nhận!',
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động không hợp lệ.'], 400);
}
