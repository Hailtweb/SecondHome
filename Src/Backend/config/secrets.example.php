<?php
/**
 * SecondHome - Template Cấu Hình Khóa Bí Mật (MẪU ĐỂ CÀI ĐẶT)
 * File: Src/Backend/config/secrets.example.php
 *
 * HƯỚNG DẪN:
 * 1. Sao chép file này thành `Src/Backend/config/secrets.local.php`
 * 2. Điền các khóa API / mật khẩu ứng dụng của bạn vào bên dưới.
 *    (File `secrets.local.php` đã được khai báo trong `.gitignore` nên không bị đẩy lên Git.)
 */

declare(strict_types=1);

// 1. Gemini AI API Key (lấy miễn phí tại https://aistudio.google.com/apikey)
if (!defined('SECONDHOME_GEMINI_API_KEY')) {
    define('SECONDHOME_GEMINI_API_KEY', '');
}

// 2. Goong Maps REST API Key (tùy chọn — để trống sẽ dùng tầng dự phòng OpenStreetMap/ArcGIS)
if (!defined('GOONG_API_KEY')) {
    define('GOONG_API_KEY', '');
}

// 3. Google OAuth 2.0 (tạo tại https://console.cloud.google.com/apis/credentials)
if (!defined('GOOGLE_CLIENT_ID')) {
    define('GOOGLE_CLIENT_ID', '');
}
if (!defined('GOOGLE_CLIENT_SECRET')) {
    define('GOOGLE_CLIENT_SECRET', '');
}
if (!defined('GOOGLE_REDIRECT_URI')) {
    define('GOOGLE_REDIRECT_URI', 'http://localhost/SecondHome/Src/Backend/api/auth.php?action=google_callback');
}

// 4. Gmail SMTP App Password (16 ký tự từ Google Account -> Security -> App Passwords)
if (!defined('SMTP_USERNAME')) {
    define('SMTP_USERNAME', '');
}
if (!defined('SMTP_APP_PASSWORD')) {
    define('SMTP_APP_PASSWORD', '');
}
// Tùy chọn cho Cloud (Railway/Render chặn cổng SMTP 465): Cầu nối Google Apps Script HTTPS
if (!defined('MAIL_WEBHOOK_URL')) {
    define('MAIL_WEBHOOK_URL', '');
}
if (!defined('MAIL_WEBHOOK_SECRET')) {
    define('MAIL_WEBHOOK_SECRET', '');
}

// 5. SePay VietQR & Webhook (https://my.sepay.vn)
if (!defined('SEPAY_BANK_CODE')) {
    define('SEPAY_BANK_CODE', 'BIDV');
}
if (!defined('SEPAY_ACCOUNT_NUMBER')) {
    define('SEPAY_ACCOUNT_NUMBER', '');
}
if (!defined('SEPAY_ACCOUNT_NAME')) {
    define('SEPAY_ACCOUNT_NAME', '');
}
if (!defined('SEPAY_WEBHOOK_API_KEY')) {
    define('SEPAY_WEBHOOK_API_KEY', 'CHANGE_ME_SEPAY_WEBHOOK_KEY');
}
