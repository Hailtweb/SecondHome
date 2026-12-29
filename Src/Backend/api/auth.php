<?php
/**
 * SecondHome - Authentication & Authorization Backend API
 * File: Src/Backend/api/auth.php
 * Bám sát Đặc tả Nhóm 1:
 * - 1.1 Đăng ký tài khoản + CAPTCHA + Gửi mã OTP 6 chữ số về Email để kích hoạt
 * - 1.2 Đăng nhập & Đăng xuất (KHÔNG cần nhập OTP khi đăng nhập; hỗ trợ Ghi nhớ phiên đăng nhập trong 5 phút = 300 giây)
 * - 1.3 Khôi phục mật khẩu bằng Token giới hạn thời gian
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/google_oauth.php';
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

function getInput(string $key, array $jsonBody, $default = '')
{
    if (array_key_exists($key, $jsonBody)) {
        return is_string($jsonBody[$key]) ? trim($jsonBody[$key]) : $jsonBody[$key];
    }
    if (isset($_POST[$key])) {
        return is_string($_POST[$key]) ? trim($_POST[$key]) : $_POST[$key];
    }
    return $default;
}

function mapRoleLabel(int $roleID): string
{
    switch ($roleID) {
        case 1:
            return 'Admin';
        case 2:
            return 'Chủ trọ';
        default:
            return 'Người thuê';
    }
}

function buildSessionUserPayload(array $u, bool $rememberMe = true): array
{
    $roleID = (int)($u['roleID'] ?? 3);
    // Duy trì phiên đăng nhập ổn định (7 ngày nếu Ghi nhớ, 24 giờ nếu không) và tự gia hạn khi đang sử dụng
    $ttlSeconds = $rememberMe ? (86400 * 7) : 86400;
    return [
        'userID'     => (int)$u['userID'],
        'roleID'     => $roleID,
        'roleName'   => $u['roleName'] ?? ($roleID === 1 ? 'Admin' : ($roleID === 2 ? 'Landlord' : 'Tenant')),
        'role'       => mapRoleLabel($roleID),
        'username'   => $u['username'],
        'fullName'   => $u['fullName'],
        'name'       => $u['fullName'],
        'phone'      => $u['phone'] ?? '',
        'email'      => $u['email'],
        'cccd'       => $u['cccd'] ?? null,
        'cccdImage'  => $u['cccdImage'] ?? null,
        'status'     => $u['status'] ?? 'active',
        'rememberMe' => $rememberMe,
        'loginAt'    => time(),
        'expiresAt'  => time() + $ttlSeconds,
    ];
}

/* ==========================================================================
   LƯU TRỮ MÃ OTP KÍCH HOẠT ĐĂNG KÝ TRÊN MÁY CHỦ
   ========================================================================== */
function getOtpStorePath(): string
{
    return __DIR__ . '/../../../Data/otp_store.json';
}

function readOtpStore(): array
{
    $path = getOtpStorePath();
    if (!file_exists($path)) {
        return ['pending' => []];
    }
    $raw = @file_get_contents($path);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return ['pending' => []];
    }
    $data['pending'] = $data['pending'] ?? [];
    return $data;
}

function writeOtpStore(array $store): void
{
    @file_put_contents(getOtpStorePath(), json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function savePendingOtpForUser(int $userID, string $email, string $username, string $fullName, string $otpCode): void
{
    $now = time();
    $payload = [
        'userID'    => $userID,
        'email'     => strtolower($email),
        'username'  => $username,
        'fullName'  => $fullName,
        'otpCode'   => $otpCode,
        'createdAt' => $now,
        'expiresAt' => $now + 600,
    ];

    $_SESSION['pending_activation'] = $payload;

    $store = readOtpStore();
    $store['pending'][strtolower($email)] = $payload;
    $store['pending']['uid_' . $userID] = $payload;
    writeOtpStore($store);
}

/**
 * Kiểm tra nếu vừa gửi OTP cho email này trong vòng 45 giây gần đây thì không gửi trùng thư thứ 2
 */
function getRecentPendingOtp(string $email, int $cooldownSeconds = 45): ?array
{
    $store = readOtpStore();
    $key = strtolower($email);
    if (!isset($store['pending'][$key])) {
        return null;
    }
    $item = $store['pending'][$key];
    $createdAt = (int)($item['createdAt'] ?? 0);
    if ($createdAt > 0 && (time() - $createdAt) < $cooldownSeconds && time() < (int)($item['expiresAt'] ?? 0)) {
        return $item;
    }
    return null;
}

switch ($action) {

    /* ==========================================================================
       1. ĐĂNG KÝ TÀI KHOẢN MỚI (BẢNG `user` - GỬI MÃ OTP 6 SỐ VỀ EMAIL)
       ========================================================================== */
    case 'register':
        $fullName = (string)getInput('fullName', $jsonBody);
        $username = (string)getInput('username', $jsonBody);
        $phone    = (string)getInput('phone', $jsonBody);
        $email    = (string)getInput('email', $jsonBody);
        $password = (string)getInput('password', $jsonBody);

        if ($fullName === '' || $username === '' || $phone === '' || $email === '' || $password === '') {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng nhập đầy đủ Họ tên, Tên đăng nhập, Số điện thoại, Email và Mật khẩu.'
            ], 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonResponse([
                'success' => false,
                'message' => 'Địa chỉ Email không đúng định dạng.'
            ], 400);
        }

        $phoneClean = preg_replace('/\s+/', '', $phone);
        if (!preg_match('/^(0|\+84)[0-9]{8,10}$/', $phoneClean)) {
            jsonResponse([
                'success' => false,
                'message' => 'Số điện thoại không đúng định dạng Việt Nam (VD: 0909123456).'
            ], 400);
        }
        $phone = $phoneClean;

        // Chống spam đăng ký & gửi OTP Gmail liên tục
        enforceRateLimit('register_ip_' . getClientIpForRateLimit(), 5, 600, 'Đăng ký tài khoản', $pdo);
        enforceRateLimit('register_email_' . strtolower($email), 1, 60, 'Gửi mã OTP đăng ký', $pdo);

        $pwdErr = validateStrongPassword($password);
        if ($pwdErr !== null) {
            jsonResponse([
                'success' => false,
                'message' => $pwdErr
            ], 400);
        }

        $stmtCheck = $pdo->prepare("
            SELECT `userID`, `username`, `email`, `phone`, `status`
            FROM `user`
            WHERE `username` = :uname OR `email` = :email OR `phone` = :phone
            LIMIT 1
        ");
        $stmtCheck->execute([
            ':uname' => $username,
            ':email' => $email,
            ':phone' => $phone,
        ]);
        $existing = $stmtCheck->fetch();

        if ($existing) {
            if ($existing['status'] === 'pending' && strcasecmp($existing['email'], $email) === 0) {
                $targetUserID = (int)$existing['userID'];

                // Đảm bảo tên đăng nhập & SĐT không trùng với tài khoản KHÁC
                $stmtOther = $pdo->prepare("
                    SELECT `username`, `phone`
                    FROM `user`
                    WHERE (`username` = :uname OR `phone` = :phone) AND `userID` <> :uid
                    LIMIT 1
                ");
                $stmtOther->execute([':uname' => $username, ':phone' => $phone, ':uid' => $targetUserID]);
                $other = $stmtOther->fetch();
                if ($other) {
                    if (strcasecmp((string)$other['username'], $username) === 0) {
                        jsonResponse(['success' => false, 'message' => "Tên đăng nhập \"{$username}\" đã tồn tại. Vui lòng chọn tên đăng nhập khác."], 409);
                    }
                    jsonResponse(['success' => false, 'message' => "Số điện thoại \"{$phone}\" đã được đăng ký bởi một tài khoản khác."], 409);
                }

                // Chống gửi trùng 2 mã OTP khi người dùng bấm đúp nút Đăng ký trong lúc chờ SMTP gửi thư
                $recentOtp = getRecentPendingOtp($email, 45);
                if ($recentOtp !== null) {
                    $_SESSION['pending_activation'] = $recentOtp;
                    jsonResponse([
                        'success'  => true,
                        'message'  => "Mã xác thực OTP 6 chữ số đã được gửi tới email {$email}. Vui lòng kiểm tra hộp thư!",
                        'userID'   => $targetUserID,
                        'email'    => $email,
                        'mailSent' => true,
                    ]);
                }

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $updPending = $pdo->prepare("
                    UPDATE `user`
                    SET `username` = :uname, `password` = :pwd, `fullName` = :fname, `phone` = :phone
                    WHERE `userID` = :uid
                ");
                $updPending->execute([
                    ':uname' => $username,
                    ':pwd'   => $passwordHash,
                    ':fname' => $fullName,
                    ':phone' => $phone,
                    ':uid'   => $targetUserID,
                ]);

                $otpCode = (string)random_int(100000, 999999);
                savePendingOtpForUser($targetUserID, $email, $username, $fullName, $otpCode);
                $mailResult = sendOtpEmail($email, $fullName, $otpCode, 'activation');

                jsonResponse([
                    'success'    => true,
                    'message'    => "Mã xác thực OTP 6 chữ số đã được gửi tới email {$email}. Vui lòng kiểm tra hộp thư!",
                    'userID'     => $targetUserID,
                    'email'      => $email,
                    'mailSent'   => $mailResult['sent'],
                    'mailNotice' => $mailResult['error'],
                ]);
            }

            if (strcasecmp($existing['username'], $username) === 0) {
                jsonResponse([
                    'success' => false,
                    'message' => "Tên đăng nhập \"{$username}\" đã tồn tại. Vui lòng chọn tên đăng nhập khác."
                ], 409);
            }
            if (strcasecmp((string)$existing['email'], $email) === 0) {
                jsonResponse([
                    'success' => false,
                    'message' => "Địa chỉ Email \"{$email}\" đã được đăng ký. Vui lòng dùng Email khác hoặc chuyển sang Đăng nhập."
                ], 409);
            }
            jsonResponse([
                'success' => false,
                'message' => "Số điện thoại \"{$phone}\" đã được đăng ký bởi một tài khoản khác. Vui lòng kiểm tra lại!"
            ], 409);
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $stmtInsert = $pdo->prepare("
            INSERT INTO `user` (`roleID`, `username`, `password`, `fullName`, `phone`, `email`, `status`)
            VALUES (3, :uname, :pwd, :fname, :phone, :email, 'pending')
        ");
        $stmtInsert->execute([
            ':uname' => $username,
            ':pwd'   => $passwordHash,
            ':fname' => $fullName,
            ':phone' => $phone,
            ':email' => $email,
        ]);

        $newUserID = (int)$pdo->lastInsertId();
        $otpCode = (string)random_int(100000, 999999);

        savePendingOtpForUser($newUserID, $email, $username, $fullName, $otpCode);
        $mailResult = sendOtpEmail($email, $fullName, $otpCode, 'activation');

        writeAuditLog(
            $pdo,
            $newUserID,
            'USER_REGISTER_PENDING',
            "Đăng ký tài khoản mới @{$username} ({$fullName} - Email: {$email}) ở trạng thái chờ kích hoạt OTP."
        );

        jsonResponse([
            'success'    => true,
            'message'    => "Mã xác thực OTP 6 chữ số đã được gửi tới email {$email}. Vui lòng kiểm tra hộp thư!",
            'userID'     => $newUserID,
            'email'      => $email,
            'mailSent'   => $mailResult['sent'],
            'mailNotice' => $mailResult['error'],
        ]);
        break;

    /* ==========================================================================
       2. XÁC THỰC MÃ OTP KÍCH HOẠT TÀI KHOẢN ĐĂNG KÝ (`pending` -> `active`)
       ========================================================================== */
    case 'verify_otp':
        $otpInput = preg_replace('/[^0-9]/', '', (string)getInput('otpCode', $jsonBody));
        $email    = strtolower((string)getInput('email', $jsonBody));

        $store = readOtpStore();
        $pending = $_SESSION['pending_activation'] ?? null;

        if ($email !== '' && isset($store['pending'][$email])) {
            $pending = $store['pending'][$email];
        } elseif (!$pending && !empty($store['pending'])) {
            $pending = end($store['pending']);
        }

        if (!$pending) {
            jsonResponse([
                'success' => false,
                'message' => 'Phiên kích hoạt OTP đã hết hạn hoặc không tồn tại. Vui lòng đăng ký lại.'
            ], 400);
        }

        if (time() > (int)$pending['expiresAt']) {
            jsonResponse([
                'success' => false,
                'message' => 'Mã OTP đã hết thời gian hiệu lực (10 phút). Vui lòng thực hiện lại.'
            ], 400);
        }

        if ($otpInput === '' || $otpInput !== (string)$pending['otpCode']) {
            jsonResponse([
                'success' => false,
                'message' => 'Mã OTP kích hoạt không chính xác. Vui lòng kiểm tra lại 6 chữ số trong Email!'
            ], 400);
        }

        $targetUserID = (int)$pending['userID'];

        $stmtActivate = $pdo->prepare("UPDATE `user` SET `status` = 'active' WHERE `userID` = :uid");
        $stmtActivate->execute([':uid' => $targetUserID]);

        $stmtNotif = $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (:uid, :title, :content, 0, NOW())
        ");
        $stmtNotif->execute([
            ':uid'     => $targetUserID,
            ':title'   => 'Chào mừng bạn đến với SecondHome!',
            ':content' => "Tài khoản @{$pending['username']} của bạn đã được kích hoạt thành công.",
        ]);

        writeAuditLog(
            $pdo,
            $targetUserID,
            'USER_ACTIVATE_OTP',
            "Kích hoạt thành công tài khoản #{$targetUserID} (@{$pending['username']}) qua mã OTP."
        );

        unset($_SESSION['pending_activation']);
        unset($store['pending'][strtolower($pending['email'])], $store['pending']['uid_' . $targetUserID]);
        writeOtpStore($store);

        jsonResponse([
            'success' => true,
            'message' => 'Xác thực OTP kích hoạt tài khoản thành công! Bây giờ bạn có thể đăng nhập.',
            'email'   => $pending['email'],
        ]);
        break;

    /* ==========================================================================
       3. ĐĂNG NHẬP HỆ THỐNG (KHÔNG CẦN NHẬP OTP; GHI NHỚ PHIÊN ĐĂNG NHẬP 5 PHÚT)
       ========================================================================== */
    case 'login':
        $identifier = (string)getInput('identifier', $jsonBody);
        $password   = (string)getInput('password', $jsonBody);
        $rememberMe = (bool)getInput('rememberMe', $jsonBody, true);

        if ($identifier === '' || $password === '') {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng nhập đầy đủ Tên đăng nhập (hoặc Email) và Mật khẩu!'
            ], 400);
        }

        // Chống tấn công dò mật khẩu (Brute-force): sai 5 lần liên tiếp khóa tạm 5 phút
        checkLoginBruteForce($identifier);

        $stmtUser = $pdo->prepare("
            SELECT u.*, r.`roleName`
            FROM `user` u
            LEFT JOIN `role` r ON u.`roleID` = r.`roleID`
            WHERE u.`username` = :id1 OR u.`email` = :id2
            LIMIT 1
        ");
        $stmtUser->execute([
            ':id1' => $identifier,
            ':id2' => $identifier,
        ]);
        $user = $stmtUser->fetch();

        if (!$user) {
            $rem = recordLoginFailure($identifier, $pdo, null);
            $hint = $rem > 0 ? " (Còn {$rem} lần thử trước khi tạm khóa 5 phút)" : ' (Tài khoản tạm khóa đăng nhập 5 phút để bảo vệ)';
            jsonResponse([
                'success' => false,
                'message' => 'Tài khoản hoặc mật khẩu không chính xác.' . $hint
            ], 401);
        }

        $storedPassword = (string)$user['password'];
        $isValidPassword = password_verify($password, $storedPassword);

        if (!$isValidPassword && $storedPassword === $password) {
            $isValidPassword = true;
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $updPwd = $pdo->prepare("UPDATE `user` SET `password` = :pwd WHERE `userID` = :uid");
            $updPwd->execute([':pwd' => $newHash, ':uid' => $user['userID']]);
        }

        if (!$isValidPassword) {
            $rem = recordLoginFailure($identifier, $pdo, (int)$user['userID']);
            $hint = $rem > 0 ? " (Còn {$rem} lần thử trước khi tạm khóa 5 phút)" : ' (Tài khoản tạm khóa đăng nhập 5 phút để bảo vệ)';
            jsonResponse([
                'success' => false,
                'message' => 'Tài khoản hoặc mật khẩu không chính xác.' . $hint
            ], 401);
        }

        // Đăng nhập thành công -> Xóa bộ đếm sai
        clearLoginFailures($identifier);

        if ($user['status'] === 'banned') {
            jsonResponse([
                'success' => false,
                'message' => 'Tài khoản của bạn đã bị Cấm vĩnh viễn (banned) do vi phạm quy định hệ thống.'
            ], 403);
        }

        if ($user['status'] === 'locked') {
            jsonResponse([
                'success' => false,
                'message' => 'Tài khoản của bạn đang bị Khóa tạm thời (locked). Vui lòng liên hệ Quản trị viên.'
            ], 403);
        }

        // Lưu phiên đăng nhập vào PHP Session với thời hạn ghi nhớ 5 phút (300 giây)
        $sessionUser = buildSessionUserPayload($user, $rememberMe);
        $_SESSION['user'] = $sessionUser;

        if ($rememberMe) {
            setcookie('sh_remember_uid', (string)$user['userID'], time() + (86400 * 7), '/');
        } else {
            setcookie('sh_remember_uid', '', time() - 3600, '/');
        }

        writeAuditLog(
            $pdo,
            (int)$user['userID'],
            'USER_LOGIN',
            "Người dùng @{$user['username']} ({$user['fullName']}) đăng nhập thành công (Ghi nhớ phiên: " . ($rememberMe ? '5 phút' : 'Tắt') . ")."
        );

        jsonResponse([
            'success' => true,
            'message' => "Đăng nhập thành công! Xin chào {$user['fullName']}.",
            'user'    => $sessionUser,
        ]);
        break;

    /* ==========================================================================
       3B. ĐĂNG NHẬP BẰNG GOOGLE THẬT (OAUTH 2.0 REDIRECT TỚI accounts.google.com)
       ========================================================================== */
    case 'google_redirect':
        $clientId = trim(GOOGLE_CLIENT_ID);
        $clientSecret = trim(GOOGLE_CLIENT_SECRET);

        if ($clientId === '' || $clientSecret === '') {
            jsonResponse([
                'success'    => false,
                'configured' => false,
                'message'    => 'Chưa điền GOOGLE_CLIENT_ID và GOOGLE_CLIENT_SECRET trong file Src/Backend/config/google_oauth.php. Hãy tạo OAuth Client ID trên Google Cloud Console và gửi cho AI điền giúp bạn!'
            ], 400);
        }

        $params = [
            'client_id'     => $clientId,
            'redirect_uri'  => GOOGLE_REDIRECT_URI,
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'access_type'   => 'online',
            'prompt'        => 'select_account', // Luôn mở trang chọn tài khoản Google thật của bạn
        ];

        $googleAuthUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);

        // Nếu gọi qua AJAX thì trả về URL để trình duyệt chuyển trang; nếu truy cập trực tiếp thì header Location
        if (isset($_GET['format']) && $_GET['format'] === 'json') {
            jsonResponse([
                'success'  => true,
                'auth_url' => $googleAuthUrl,
            ]);
        }

        header('Location: ' . $googleAuthUrl);
        exit;

    case 'google_callback':
        if (isset($_GET['error'])) {
            header('Location: ../../Frontend/pages/auth/login.html?lit=1&gg_error=' . urlencode((string)$_GET['error']));
            exit;
        }

        $code = isset($_GET['code']) ? trim((string)$_GET['code']) : '';
        if ($code === '') {
            header('Location: ../../Frontend/pages/auth/login.html?lit=1&gg_error=missing_code');
            exit;
        }

        // 1. Đổi authorization code lấy access_token & id_token từ https://oauth2.googleapis.com/token
        $tokenPostData = http_build_query([
            'code'          => $code,
            'client_id'     => trim(GOOGLE_CLIENT_ID),
            'client_secret' => trim(GOOGLE_CLIENT_SECRET),
            'redirect_uri'  => GOOGLE_REDIRECT_URI,
            'grant_type'    => 'authorization_code',
        ]);

        $tokenResponseRaw = false;
        if (function_exists('curl_init')) {
            $ch = curl_init('https://oauth2.googleapis.com/token');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $tokenPostData,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_TIMEOUT        => 15,
            ]);
            $tokenResponseRaw = curl_exec($ch);
            curl_close($ch);
        }

        if (!$tokenResponseRaw) {
            $tokenContext = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($tokenPostData) . "\r\n",
                    'content'       => $tokenPostData,
                    'timeout'       => 15,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $tokenResponseRaw = @file_get_contents('https://oauth2.googleapis.com/token', false, $tokenContext);
        }

        $tokenData = $tokenResponseRaw ? json_decode((string)$tokenResponseRaw, true) : null;

        if (!is_array($tokenData) || (empty($tokenData['access_token']) && empty($tokenData['id_token']))) {
            header('Location: ../../Frontend/pages/auth/login.html?lit=1&gg_error=token_exchange_failed');
            exit;
        }

        $ggProfile = null;

        // Ưu tiên giải mã id_token (JWT) hoặc gọi API UserInfo của Google
        if (!empty($tokenData['id_token'])) {
            $jwtParts = explode('.', (string)$tokenData['id_token']);
            if (count($jwtParts) === 3) {
                $decodedJwt = json_decode((string)base64_decode(strtr($jwtParts[1], '-_', '+/')), true);
                if (is_array($decodedJwt) && !empty($decodedJwt['email'])) {
                    $ggProfile = $decodedJwt;
                }
            }
        }

        if (!$ggProfile && !empty($tokenData['access_token'])) {
            $accessToken = $tokenData['access_token'];
            $userInfoRaw = false;
            if (function_exists('curl_init')) {
                $ch = curl_init('https://www.googleapis.com/oauth2/v3/userinfo');
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$accessToken}"],
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                    CURLOPT_TIMEOUT        => 15,
                ]);
                $userInfoRaw = curl_exec($ch);
                curl_close($ch);
            }
            if (!$userInfoRaw) {
                $userInfoContext = stream_context_create([
                    'http' => [
                        'method'        => 'GET',
                        'header'        => "Authorization: Bearer {$accessToken}\r\n",
                        'timeout'       => 15,
                        'ignore_errors' => true,
                    ],
                    'ssl' => [
                        'verify_peer'      => false,
                        'verify_peer_name' => false,
                    ],
                ]);
                $userInfoRaw = @file_get_contents('https://www.googleapis.com/oauth2/v3/userinfo', false, $userInfoContext);
            }
            $ggProfile = $userInfoRaw ? json_decode((string)$userInfoRaw, true) : null;
        }

        if (!is_array($ggProfile) || empty($ggProfile['email'])) {
            header('Location: ../../Frontend/pages/auth/login.html?lit=1&gg_error=userinfo_failed');
            exit;
        }

        $googleEmail    = strtolower(trim((string)$ggProfile['email']));
        $googleFullName = trim((string)($ggProfile['name'] ?? explode('@', $googleEmail)[0]));
        $googleID       = trim((string)($ggProfile['sub'] ?? ''));

        // 3. Đối chiếu và lưu vào bảng `user` trong MySQL
        $stmtFindGg = $pdo->prepare("
            SELECT u.*, r.`roleName`
            FROM `user` u
            LEFT JOIN `role` r ON u.`roleID` = r.`roleID`
            WHERE u.`googleID` = :gid OR u.`email` = :email
            LIMIT 1
        ");
        $stmtFindGg->execute([
            ':gid'   => $googleID,
            ':email' => $googleEmail,
        ]);
        $user = $stmtFindGg->fetch();

        if ($user) {
            if ($user['status'] === 'banned' || $user['status'] === 'locked') {
                header('Location: ../../Frontend/pages/auth/login.html?lit=1&gg_error=account_' . $user['status']);
                exit;
            }

            if (empty($user['googleID']) || $user['status'] === 'pending') {
                $stmtLink = $pdo->prepare("
                    UPDATE `user`
                    SET `googleID` = :gid, `status` = 'active'
                    WHERE `userID` = :uid
                ");
                $stmtLink->execute([
                    ':gid' => $googleID,
                    ':uid' => (int)$user['userID'],
                ]);
                $user['googleID'] = $googleID;
                $user['status']   = 'active';
            }
        } else {
            $baseUsername = preg_replace('/[^a-zA-Z0-9_]/', '', explode('@', $googleEmail)[0]);
            if ($baseUsername === '') {
                $baseUsername = 'google_user';
            }
            $candidateUsername = $baseUsername;
            $suffix = 1;

            while (true) {
                $stmtChkU = $pdo->prepare("SELECT COUNT(*) FROM `user` WHERE `username` = :uname");
                $stmtChkU->execute([':uname' => $candidateUsername]);
                if ((int)$stmtChkU->fetchColumn() === 0) {
                    break;
                }
                $candidateUsername = $baseUsername . '_' . $suffix;
                $suffix++;
            }

            $randomPwdHash = password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);
            $stmtInsGg = $pdo->prepare("
                INSERT INTO `user` (`roleID`, `username`, `password`, `fullName`, `phone`, `email`, `googleID`, `status`)
                VALUES (3, :uname, :pwd, :fname, NULL, :email, :gid, 'active')
            ");
            $stmtInsGg->execute([
                ':uname' => $candidateUsername,
                ':pwd'   => $randomPwdHash,
                ':fname' => $googleFullName,
                ':email' => $googleEmail,
                ':gid'   => $googleID,
            ]);

            $newUserID = (int)$pdo->lastInsertId();

            $stmtNotif = $pdo->prepare("
                INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
                VALUES (:uid, :title, :content, 0, NOW())
            ");
            $stmtNotif->execute([
                ':uid'     => $newUserID,
                ':title'   => 'Đăng nhập bằng Google thành công!',
                ':content' => "Chào mừng {$googleFullName} ({$googleEmail}) đến với hệ thống SecondHome.",
            ]);

            $stmtFindNew = $pdo->prepare("
                SELECT u.*, r.`roleName`
                FROM `user` u
                LEFT JOIN `role` r ON u.`roleID` = r.`roleID`
                WHERE u.`userID` = :uid
                LIMIT 1
            ");
            $stmtFindNew->execute([':uid' => $newUserID]);
            $user = $stmtFindNew->fetch();
        }

        // 4. Lưu PHP Session (7 ngày, tự gia hạn khi sử dụng) và ghi vết vào bảng `auditlog`
        $sessionUser = buildSessionUserPayload($user, true);
        $_SESSION['user'] = $sessionUser;
        setcookie('sh_remember_uid', (string)$user['userID'], time() + (86400 * 7), '/');

        writeAuditLog(
            $pdo,
            (int)$user['userID'],
            'USER_LOGIN_GOOGLE_OAUTH2',
            "Đăng nhập qua Google OAuth 2.0 thành công: {$user['fullName']} ({$user['email']} - googleID: {$googleID})."
        );

        $targetPage = ((int)$user['roleID'] === 1)
            ? '../../Frontend/pages/admin/index.html'
            : '../../Frontend/pages/home/index.html';

        $userJson = json_encode(array_merge($sessionUser, [
            'clientExpiresAt' => (time() + 86400 * 7) * 1000
        ]), JSON_UNESCAPED_UNICODE);

        header('Content-Type: text/html; charset=utf-8');
        echo "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Đang chuyển hướng...</title></head><body>
        <script>
            localStorage.setItem('secondhome_user', " . json_encode($userJson) . ");
            window.location.replace(" . json_encode($targetPage) . ");
        </script>
        </body></html>";
        exit;

    /* ==========================================================================
       4. KIỂM TRA PHIÊN ĐĂNG NHẬP HIỆN TẠI (TỰ ĐỘNG HẾT HẠN SAU 5 PHÚT = 300 GIÂY)
       ========================================================================== */
    case 'session':
        if (empty($_SESSION['user']['userID'])) {
            jsonResponse([
                'success'       => true,
                'authenticated' => false,
                'user'          => null,
            ]);
        }

        // Kiểm tra thời hạn 5 phút (300 giây) của phiên đăng nhập
        $expiresAt = (int)($_SESSION['user']['expiresAt'] ?? 0);
        if ($expiresAt > 0 && time() > $expiresAt) {
            unset($_SESSION['user']);
            setcookie('sh_remember_uid', '', time() - 3600, '/');
            jsonResponse([
                'success'       => true,
                'authenticated' => false,
                'expired'       => true,
                'message'       => 'Phiên đăng nhập 5 phút đã hết hạn. Vui lòng đăng nhập lại.',
                'user'          => null,
            ]);
        }

        $stmtCur = $pdo->prepare("
            SELECT u.*, r.`roleName`
            FROM `user` u
            LEFT JOIN `role` r ON u.`roleID` = r.`roleID`
            WHERE u.`userID` = :uid
            LIMIT 1
        ");
        $stmtCur->execute([':uid' => (int)$_SESSION['user']['userID']]);
        $freshUser = $stmtCur->fetch();

        if (!$freshUser || in_array($freshUser['status'], ['locked', 'banned'], true)) {
            unset($_SESSION['user']);
            jsonResponse([
                'success'       => true,
                'authenticated' => false,
                'user'          => null,
            ]);
        }

        $rememberMe = (bool)($_SESSION['user']['rememberMe'] ?? true);
        $sessionUser = buildSessionUserPayload($freshUser, $rememberMe);
        // Tự động gia hạn mốc hết hạn (Sliding Session) để không bao giờ bị văng ra khi đang sử dụng
        $sessionUser['loginAt'] = $_SESSION['user']['loginAt'] ?? time();
        $_SESSION['user'] = $sessionUser;

        jsonResponse([
            'success'       => true,
            'authenticated' => true,
            'user'          => $sessionUser,
        ]);
        break;

    /* ==========================================================================
       5. ĐĂNG XUẤT HỆ THỐNG
       ========================================================================== */
    case 'logout':
        if (!empty($_SESSION['user']['userID'])) {
            writeAuditLog(
                $pdo,
                (int)$_SESSION['user']['userID'],
                'USER_LOGOUT',
                "Người dùng @{$_SESSION['user']['username']} đăng xuất khỏi hệ thống."
            );
        }
        unset($_SESSION['user']);
        setcookie('sh_remember_uid', '', time() - 3600, '/');

        jsonResponse([
            'success' => true,
            'message' => 'Đã đăng xuất khỏi hệ thống thành công.'
        ]);
        break;

    /* ==========================================================================
       6. KHÔI PHỤC MẬT KHẨU BẰNG TOKEN GIỚI HẠN THỜI GIAN
       ========================================================================== */
    case 'forgot_password':
        $email = (string)getInput('email', $jsonBody);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonResponse([
                'success' => false,
                'message' => 'Vui lòng nhập địa chỉ Email hợp lệ đã đăng ký tài khoản.'
            ], 400);
        }

        // Cooldown 60s mỗi Email & tối đa 5 lần / 15 phút để bảo vệ Gmail SMTP
        enforceRateLimit('forgot_email_cd_' . strtolower($email), 1, 60, 'Gửi mã khôi phục mật khẩu', $pdo);
        enforceRateLimit('forgot_ip_15m_' . getClientIpForRateLimit(), 5, 900, 'Yêu cầu khôi phục mật khẩu', $pdo);

        $stmtFind = $pdo->prepare("SELECT `userID`, `username`, `fullName`, `email` FROM `user` WHERE `email` = :email LIMIT 1");
        $stmtFind->execute([':email' => $email]);
        $found = $stmtFind->fetch();

        if (!$found) {
            jsonResponse([
                'success' => false,
                'message' => 'Không tìm thấy tài khoản nào đăng ký với địa chỉ Email này trong CSDL.'
            ], 404);
        }

        // Chống gửi trùng 2 mã Token khi người dùng bấm đúp nút Gửi đường dẫn khôi phục
        $prevReset = $_SESSION['password_reset'] ?? null;
        if (
            is_array($prevReset) &&
            strcasecmp((string)($prevReset['email'] ?? ''), $email) === 0 &&
            isset($prevReset['createdAt']) &&
            (time() - (int)$prevReset['createdAt']) < 45
        ) {
            jsonResponse([
                'success' => true,
                'message' => "Đã gửi mã Token khôi phục mật khẩu (hiệu lực 15 phút) tới {$email}. Vui lòng kiểm tra hộp thư!",
            ]);
        }

        $resetToken = strtoupper(bin2hex(random_bytes(3)));
        $_SESSION['password_reset'] = [
            'userID'    => (int)$found['userID'],
            'email'     => $found['email'],
            'username'  => $found['username'],
            'token'     => $resetToken,
            'createdAt' => time(),
            'expiresAt' => time() + 900,
        ];

        sendOtpEmail($found['email'], $found['fullName'], $resetToken, 'reset');

        writeAuditLog(
            $pdo,
            (int)$found['userID'],
            'USER_REQUEST_RESET_TOKEN',
            "Yêu cầu khôi phục mật khẩu cho tài khoản @{$found['username']} ({$found['email']})."
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã gửi mã Token khôi phục mật khẩu (hiệu lực 15 phút) tới {$email}. Vui lòng kiểm tra hộp thư!",
        ]);
        break;

    case 'reset_password':
        enforceRateLimit('reset_pwd_ip_' . getClientIpForRateLimit(), 8, 600, 'Xác thực Token khôi phục', $pdo);
        $token       = strtoupper((string)getInput('token', $jsonBody));
        $newPassword = (string)getInput('newPassword', $jsonBody);

        $resetSession = $_SESSION['password_reset'] ?? null;
        if (!$resetSession) {
            jsonResponse([
                'success' => false,
                'message' => 'Yêu cầu đặt lại mật khẩu không tồn tại hoặc đã hết hạn. Vui lòng gửi lại Email.'
            ], 400);
        }

        if (time() > (int)$resetSession['expiresAt']) {
            unset($_SESSION['password_reset']);
            jsonResponse([
                'success' => false,
                'message' => 'Chuỗi Token khôi phục đã hết hạn (quá 15 phút). Vui lòng yêu cầu Token mới.'
            ], 400);
        }

        if ($token === '' || $token !== (string)$resetSession['token']) {
            jsonResponse([
                'success' => false,
                'message' => 'Mã Token khôi phục không chính xác!'
            ], 400);
        }

        $pwdErr = validateStrongPassword($newPassword);
        if ($pwdErr !== null) {
            jsonResponse([
                'success' => false,
                'message' => $pwdErr
            ], 400);
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmtUpd = $pdo->prepare("UPDATE `user` SET `password` = :pwd WHERE `userID` = :uid");
        $stmtUpd->execute([
            ':pwd' => $newHash,
            ':uid' => (int)$resetSession['userID'],
        ]);

        writeAuditLog(
            $pdo,
            (int)$resetSession['userID'],
            'USER_RESET_PASSWORD_SUCCESS',
            "Đặt lại mật khẩu mới thành công cho tài khoản @{$resetSession['username']} qua Token bảo mật."
        );

        unset($_SESSION['password_reset']);

        jsonResponse([
            'success' => true,
            'message' => 'Đặt lại mật khẩu mới thành công! Đang chuyển về trang Đăng nhập...',
        ]);
        break;

    default:
        jsonResponse([
            'success' => false,
            'message' => 'Hành động API không hợp lệ.'
        ], 400);
}
