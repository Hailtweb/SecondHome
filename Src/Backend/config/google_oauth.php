<?php
/**
 * SecondHome - Cấu hình Google OAuth 2.0 Thật (accounts.google.com)
 * File: Src/Backend/config/google_oauth.php
 *
 * HƯỚNG DẪN LẤY CLIENT ID & CLIENT SECRET TRÊN GOOGLE CLOUD (1 PHÚT):
 * 1. Truy cập: https://console.cloud.google.com/apis/credentials
 * 2. Bấm "+ CREATE CREDENTIALS" -> Chọn "OAuth client ID"
 *    (Nếu lần đầu tạo, bấm Configure Consent Screen -> Chọn External -> Điền tên app "SecondHome" và email của bạn rồi Save)
 * 3. Ở mục Application type: Chọn "Web application"
 * 4. Ở mục "Authorized redirect URIs", bấm "+ ADD URI" và dán chính xác đường dẫn này vào:
 *    http://localhost/SecondHome/Src/Backend/api/auth.php?action=google_callback
 * 5. Bấm "Create" -> Copy "Client ID" và "Client Secret" gửi cho AI hoặc dán vào 2 dòng bên dưới:
 */

declare(strict_types=1);

if (is_file(__DIR__ . '/secrets.local.php')) {
    require_once __DIR__ . '/secrets.local.php';
}
if (!defined('GOOGLE_CLIENT_ID')) {
    define('GOOGLE_CLIENT_ID', getenv('GOOGLE_CLIENT_ID') ?: '');
}
if (!defined('GOOGLE_CLIENT_SECRET')) {
    define('GOOGLE_CLIENT_SECRET', getenv('GOOGLE_CLIENT_SECRET') ?: '');
}
if (!defined('GOOGLE_REDIRECT_URI')) {
    $envRedirect = getenv('GOOGLE_REDIRECT_URI') ?: '';
    if ($envRedirect !== '') {
        define('GOOGLE_REDIRECT_URI', $envRedirect);
    } else {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        $scheme = $isHttps ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $basePath = preg_replace('#/Src/Backend/api/.*$#i', '', $scriptName);
        if ($basePath === $scriptName) {
            $basePath = ($host === 'localhost' || str_starts_with($host, '127.0.0.1')) ? '/SecondHome' : '';
        }
        define('GOOGLE_REDIRECT_URI', "{$scheme}://{$host}{$basePath}/Src/Backend/api/auth.php?action=google_callback");
    }
}
