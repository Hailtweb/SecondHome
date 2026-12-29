<?php
/**
 * SecondHome - SMTP Email Sender (Gửi mã OTP qua Gmail SMTP)
 * File: Src/Backend/config/mailer.php
 *
 * HƯỚNG DẪN CẤU HÌNH GỬI EMAIL THẬT QUA GMAIL TRÊN XAMPP:
 * 1. Vào tài khoản Google của bạn -> Bảo mật -> Bật "Xác minh 2 bước"
 * 2. Tìm mục "Mật khẩu ứng dụng" (App Passwords) -> Tạo mật khẩu ứng dụng 16 ký tự
 * 3. Điền địa chỉ Gmail của bạn vào `SMTP_USERNAME` và 16 ký tự đó vào `SMTP_APP_PASSWORD` bên dưới.
 */

declare(strict_types=1);

if (is_file(__DIR__ . '/secrets.local.php')) {
    require_once __DIR__ . '/secrets.local.php';
}

// ================= CẤU HÌNH GMAIL SMTP =================
if (!defined('SMTP_HOST')) {
    define('SMTP_HOST', 'smtp.gmail.com');
}
if (!defined('SMTP_PORT')) {
    define('SMTP_PORT', 465); // Cổng SSL 465 của Gmail
}
if (!defined('SMTP_USERNAME')) {
    define('SMTP_USERNAME', getenv('SMTP_USERNAME') ?: '');
}
if (!defined('SMTP_APP_PASSWORD')) {
    define('SMTP_APP_PASSWORD', getenv('SMTP_APP_PASSWORD') ?: '');
}
if (!defined('SMTP_FROM_NAME')) {
    define('SMTP_FROM_NAME', 'SecondHome - Hệ Thống Chuỗi Nhà Trọ');
}
if (!defined('MAIL_WEBHOOK_URL')) {
    define('MAIL_WEBHOOK_URL', getenv('MAIL_WEBHOOK_URL') ?: '');
}
if (!defined('MAIL_WEBHOOK_SECRET')) {
    define('MAIL_WEBHOOK_SECRET', getenv('MAIL_WEBHOOK_SECRET') ?: '');
}

/**
 * Gửi email chứa mã OTP 6 số tới người dùng qua giao thức Gmail SMTP (SSL Socket)
 */
function sendOtpEmail(string $toEmail, string $toName, string $otpCode, string $purpose = 'activation'): array
{
    if ($purpose === 'reset') {
        $subject     = "[SecondHome] Mã Token khôi phục mật khẩu của bạn: {$otpCode}";
        $actionTitle = 'Khôi phục Mật khẩu Tài khoản';
        $codeLabel   = 'Mã Token khôi phục mật khẩu';
    } elseif ($purpose === 'contract') {
        $subject     = "[SecondHome] Mã OTP ký Hợp đồng điện tử của bạn: {$otpCode}";
        $actionTitle = 'Xác thực Ký Hợp Đồng Điện Tử';
        $codeLabel   = 'Mã OTP ký hợp đồng gồm 6 chữ số';
    } elseif ($purpose === 'login') {
        $subject     = "[SecondHome] Mã OTP xác thực đăng nhập của bạn: {$otpCode}";
        $actionTitle = 'Xác thực Đăng nhập Hệ thống';
        $codeLabel   = 'Mã OTP gồm 6 chữ số';
    } else {
        $subject     = "[SecondHome] Mã OTP kích hoạt tài khoản của bạn: {$otpCode}";
        $actionTitle = 'Kích hoạt Tài khoản Mới';
        $codeLabel   = 'Mã OTP kích hoạt gồm 6 chữ số';
    }

    $htmlBody = "
    <div style='font-family:Inter,Arial,sans-serif;max-width:540px;margin:0 auto;padding:24px;border:1px solid #e2e8f0;border-radius:16px;background:#ffffff;color:#0f172a;'>
        <h2 style='color:#7a1216;margin:0 0 8px;'>SecondHome - {$actionTitle}</h2>
        <p style='font-size:14px;color:#334155;'>Xin chào <strong>" . htmlspecialchars($toName) . "</strong>,</p>
        <p style='font-size:14px;color:#334155;line-height:1.6;'>
            Bạn vừa yêu cầu xác thực trên hệ thống Quản lý chuỗi nhà trọ <strong>SecondHome</strong>.
            {$codeLabel} của bạn là:
        </p>
        <div style='margin:20px 0;padding:16px;background:#fef2f2;border:2px dashed #7a1216;border-radius:12px;text-align:center;'>
            <span style='font-family:monospace;font-size:30px;font-weight:800;letter-spacing:8px;color:#7a1216;'>{$otpCode}</span>
        </div>
        <p style='font-size:13px;color:#64748b;line-height:1.5;'>
            * Mã OTP có hiệu lực trong vòng <strong>10 phút</strong>.<br>
            * Sau khi xác thực đăng nhập thành công, trong vòng <strong>5 phút</strong> tiếp theo nếu bạn đăng xuất và đăng nhập lại vào tài khoản này sẽ không cần nhập lại mã OTP.
        </p>
        <hr style='border:none;border-top:1px solid #e2e8f0;margin:20px 0;'>
        <small style='color:#94a3b8;font-size:12px;'>© 2026 SecondHome · Hệ thống Quản lý Chuỗi Nhà Trọ</small>
    </div>";

    // Luôn ghi nhật ký email ra file `Data/mail_outbox.log` để kiểm tra khi cần
    logEmailToOutbox($toEmail, $subject, $otpCode);

    return sendCustomHtmlEmail($toEmail, $toName, $subject, $htmlBody);
}

/**
 * Gửi email HTML tùy chỉnh qua Gmail SMTP SSL (dùng chung cho OTP, Hợp đồng & Thông báo phòng mới `searchalert`)
 */
function sendCustomHtmlEmail(string $toEmail, string $toName, string $subject, string $htmlBody): array
{
    // Tầng ưu tiên Cloud (Railway/Render chặn cổng SMTP 465/587): Gửi qua cầu nối HTTPS cổng 443 (Google Apps Script Web App)
    $webhookUrl = trim((string)MAIL_WEBHOOK_URL);
    if ($webhookUrl !== '' && function_exists('curl_init')) {
        $payload = json_encode([
            'secret'   => (string)MAIL_WEBHOOK_SECRET,
            'to'       => $toEmail,
            'toName'   => $toName,
            'fromName' => SMTP_FROM_NAME,
            'subject'  => $subject,
            'htmlBody' => $htmlBody,
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init($webhookUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 14,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=UTF-8'],
        ]);
        $respBody = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($respBody !== false && $httpCode >= 200 && $httpCode < 400) {
            $decoded = json_decode((string)$respBody, true);
            if (is_array($decoded) && !empty($decoded['success'])) {
                return [
                    'sent'       => true,
                    'configured' => true,
                    'error'      => null,
                ];
            }
            $errMsg = is_array($decoded) && !empty($decoded['error']) ? (string)$decoded['error'] : "HTTP {$httpCode}";
            return [
                'sent'       => false,
                'configured' => true,
                'error'      => 'Lỗi gửi Email qua HTTPS Relay: ' . $errMsg,
            ];
        }
        return [
            'sent'       => false,
            'configured' => true,
            'error'      => 'Không thể kết nối Email HTTPS Relay: ' . ($curlErr ?: "HTTP {$httpCode}"),
        ];
    }

    $user = trim(SMTP_USERNAME);
    $pass = str_replace(' ', '', trim(SMTP_APP_PASSWORD));

    // Nếu chưa điền SMTP_USERNAME / SMTP_APP_PASSWORD thì thử hàm mail() mặc định của PHP
    if ($user === '' || $pass === '') {
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-type: text/html; charset=UTF-8\r\n";
        $headers .= "From: " . SMTP_FROM_NAME . " <no-reply@secondhome.local>\r\n";
        $sent = @mail($toEmail, '=?UTF-8?B?' . base64_encode($subject) . '?=', $htmlBody, $headers);
        return [
            'sent'       => (bool)$sent,
            'configured' => false,
            'error'      => $sent ? null : 'Chưa cấu hình Gmail SMTP (SMTP_USERNAME & SMTP_APP_PASSWORD) trong Src/Backend/config/mailer.php'
        ];
    }

    // Kết nối trực tiếp tới Gmail SMTP qua SSL port 465
    $context = stream_context_create([
        'ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
        ]
    ]);

    $socket = @stream_socket_client(
        'ssl://' . SMTP_HOST . ':' . SMTP_PORT,
        $errno,
        $errstr,
        12,
        STREAM_CLIENT_CONNECT,
        $context
    );

    if (!$socket) {
        return [
            'sent'       => false,
            'configured' => true,
            'error'      => "Không thể kết nối SMTP: {$errstr} ({$errno})"
        ];
    }

    $readResponse = static function ($fp): string {
        $data = '';
        while ($str = fgets($fp, 515)) {
            $data .= $str;
            if (isset($str[3]) && $str[3] === ' ') {
                break;
            }
        }
        return $data;
    };

    $sendCmd = static function ($fp, string $cmd) use ($readResponse): string {
        fwrite($fp, $cmd . "\r\n");
        return $readResponse($fp);
    };

    $readResponse($socket);
    $sendCmd($socket, 'EHLO localhost');
    $sendCmd($socket, 'AUTH LOGIN');
    $sendCmd($socket, base64_encode($user));
    $authResp = $sendCmd($socket, base64_encode($pass));

    if (strpos($authResp, '235') === false) {
        fclose($socket);
        return [
            'sent'       => false,
            'configured' => true,
            'error'      => 'Xác thực Gmail SMTP thất bại. Vui lòng kiểm tra lại SMTP_USERNAME và Mật khẩu ứng dụng 16 ký tự.'
        ];
    }

    $sendCmd($socket, "MAIL FROM:<{$user}>");
    $sendCmd($socket, "RCPT TO:<{$toEmail}>");
    $sendCmd($socket, 'DATA');

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $encodedFromName = '=?UTF-8?B?' . base64_encode(SMTP_FROM_NAME) . '?=';

    $rawEmail  = "From: {$encodedFromName} <{$user}>\r\n";
    $rawEmail .= "To: <{$toEmail}>\r\n";
    $rawEmail .= "Subject: {$encodedSubject}\r\n";
    $rawEmail .= "MIME-Version: 1.0\r\n";
    $rawEmail .= "Content-Type: text/html; charset=UTF-8\r\n";
    $rawEmail .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $rawEmail .= chunk_split(base64_encode($htmlBody)) . "\r\n.";

    $dataResp = $sendCmd($socket, $rawEmail);
    $sendCmd($socket, 'QUIT');
    fclose($socket);

    $ok = strpos($dataResp, '250') !== false;
    return [
        'sent'       => $ok,
        'configured' => true,
        'error'      => $ok ? null : 'Lỗi gửi nội dung SMTP: ' . trim($dataResp)
    ];
}

/**
 * Ghi log mã OTP ra file `Data/mail_outbox.log` trên máy chủ để Admin/Dev đối chiếu khi chạy offline
 */
function logEmailToOutbox(string $toEmail, string $subject, string $otpCode): void
{
    try {
        $logFile = __DIR__ . '/../../../Data/mail_outbox.log';
        $line = sprintf(
            "[%s] TO: %s | OTP: %s | SUBJECT: %s\n",
            date('Y-m-d H:i:s'),
            $toEmail,
            $otpCode,
            $subject
        );
        @file_put_contents($logFile, $line, FILE_APPEND);
    } catch (Throwable $e) {
    }
}
