<?php
/**
 * SecondHome - SePay Real Bank / MoMo VietQR & Webhook Configuration
 * File: Src/Backend/config/sepay_config.php
 *
 * HƯỚNG DẪN ĐIỀN THÔNG TIN:
 * 1. SEPAY_BANK_CODE: Mã ngân hàng viết tắt chuẩn SePay (VD: 'MB', 'VCB', 'TPB', 'ACB', 'BIDV', 'ICB', 'TCB', 'VPB', 'OCB'...)
 * 2. SEPAY_ACCOUNT_NUMBER: Số tài khoản ngân hàng bạn đã liên kết trên my.sepay.vn
 * 3. SEPAY_ACCOUNT_NAME: Tên chủ tài khoản (IN HOA KHÔNG DẤU, VD: 'NGUYEN TRUNG HAI')
 * 4. SEPAY_WEBHOOK_API_KEY: Chuỗi bí mật trùng khớp với mục "API Key" khi bạn thêm Webhook trên my.sepay.vn
 *    (Để trống '' nếu bạn chọn kiểu chứng thực "Không cần chứng thực" khi test)
 */

declare(strict_types=1);

if (is_file(__DIR__ . '/secrets.local.php')) {
    require_once __DIR__ . '/secrets.local.php';
}

if (!defined('SEPAY_BANK_CODE')) {
    define('SEPAY_BANK_CODE', getenv('SEPAY_BANK_CODE') ?: 'BIDV');
}
if (!defined('SEPAY_ACCOUNT_NUMBER')) {
    define('SEPAY_ACCOUNT_NUMBER', getenv('SEPAY_ACCOUNT_NUMBER') ?: '');
}
if (!defined('SEPAY_ACCOUNT_NAME')) {
    define('SEPAY_ACCOUNT_NAME', getenv('SEPAY_ACCOUNT_NAME') ?: '');
}
if (!defined('SEPAY_WEBHOOK_API_KEY')) {
    define('SEPAY_WEBHOOK_API_KEY', getenv('SEPAY_WEBHOOK_API_KEY') ?: '');
}

function isSepayConfigured(): bool
{
    return trim(SEPAY_BANK_CODE) !== '' && trim(SEPAY_ACCOUNT_NUMBER) !== '';
}

/**
 * Đọc cấu hình Ngân hàng nhận chi trả riêng của từng Chủ trọ từ bảng MySQL `landlord_bank`
 */
function getLandlordBankConfig(int $landlordID, ?PDO $pdo = null): ?array
{
    if ($landlordID <= 0) {
        return null;
    }
    try {
        if ($pdo === null) {
            require_once __DIR__ . '/db.php';
            $pdo = getDbConnection();
        }
        $stmt = $pdo->prepare('
            SELECT `bankConfigID`, `landlordID`, `bankCode`, `accountNumber`, `accountName`, `updatedAt`
            FROM `landlord_bank`
            WHERE `landlordID` = ?
            LIMIT 1
        ');
        $stmt->execute([$landlordID]);
        $cfg = $stmt->fetch();
        if (!$cfg || empty($cfg['bankCode']) || empty($cfg['accountNumber'])) {
            return null;
        }
        return [
            'bankConfigID'  => (int)$cfg['bankConfigID'],
            'landlordID'    => (int)$cfg['landlordID'],
            'bankCode'      => strtoupper(trim((string)$cfg['bankCode'])),
            'accountNumber' => preg_replace('/[^0-9A-Za-z]/', '', (string)$cfg['accountNumber']),
            'accountName'   => strtoupper(trim((string)($cfg['accountName'] ?? ''))),
            'updatedAt'     => $cfg['updatedAt'] ?? null,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Lưu / cập nhật cấu hình Ngân hàng nhận chi trả của Chủ trọ vào bảng MySQL `landlord_bank`
 */
function saveLandlordBankConfig(int $landlordID, string $bankCode, string $accountNumber, string $accountName, ?PDO $pdo = null): bool
{
    if ($landlordID <= 0) {
        return false;
    }
    try {
        if ($pdo === null) {
            require_once __DIR__ . '/db.php';
            $pdo = getDbConnection();
        }
        $cleanBank = strtoupper(trim($bankCode));
        $cleanAcc  = preg_replace('/[^0-9A-Za-z]/', '', $accountNumber);
        $cleanName = strtoupper(trim($accountName));

        $stmt = $pdo->prepare('
            INSERT INTO `landlord_bank` (`landlordID`, `bankCode`, `accountNumber`, `accountName`, `updatedAt`)
            VALUES (:lid, :code, :acc, :name, NOW())
            ON DUPLICATE KEY UPDATE
                `bankCode` = VALUES(`bankCode`),
                `accountNumber` = VALUES(`accountNumber`),
                `accountName` = VALUES(`accountName`),
                `updatedAt` = NOW()
        ');
        return $stmt->execute([
            ':lid'  => $landlordID,
            ':code' => $cleanBank,
            ':acc'  => $cleanAcc,
            ':name' => $cleanName,
        ]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Lấy tài khoản thu hộ tự động của nền tảng SecondHome (ưu tiên tài khoản SePay trung gian
 * để 100% hóa đơn tự động nhận Webhook gạch nợ, sau đó đối soát chi trả Payout về STK Chủ trọ).
 */
function resolveEffectiveBankForLandlord(int $landlordID): ?array
{
    if (isSepayConfigured()) {
        return [
            'bankCode'      => strtoupper(trim(SEPAY_BANK_CODE)),
            'accountNumber' => trim(SEPAY_ACCOUNT_NUMBER),
            'accountName'   => strtoupper(trim(SEPAY_ACCOUNT_NAME)),
            'source'        => 'platform_escrow',
        ];
    }
    $own = getLandlordBankConfig($landlordID);
    if ($own !== null) {
        return array_merge($own, ['source' => 'landlord']);
    }
    return null;
}

/**
 * Tạo URL ảnh VietQR chuẩn SePay (quét được bằng cả App MoMo thật & mọi App Ngân hàng)
 */
function buildSepayVietQrUrl(int $invoiceID, float $amount, ?string $bankCode = null, ?string $accountNumber = null): string
{
    $acc = rawurlencode(trim($accountNumber ?? SEPAY_ACCOUNT_NUMBER));
    $bank = rawurlencode(trim($bankCode ?? SEPAY_BANK_CODE));
    $intAmount = max(1000, (int)round($amount));
    $des = rawurlencode('SHHD' . $invoiceID);
    return "https://qr.sepay.vn/img?acc={$acc}&bank={$bank}&amount={$intAmount}&des={$des}&template=compact";
}
