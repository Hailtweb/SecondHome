<?php
/**
 * SecondHome - SePay Real-Time Payment Webhook Receiver
 * File: Src/Backend/api/sepay_webhook.php
 * URL cấu hình trên my.sepay.vn: https://<your-domain-or-ngrok>/SecondHome/Src/Backend/api/sepay_webhook.php
 *
 * Tự động nhận thông báo tiền vào từ SePay (khi Người thuê quét VietQR bằng App MoMo thật hoặc App Ngân hàng),
 * tách mã hóa đơn `SHHD{invoiceID}` từ nội dung chuyển khoản, đối soát số tiền và tự động cập nhật
 * `invoice.status = 'paid'`, `transactionCode`, `paidAt = NOW()` trong MySQL!
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/sepay_config.php';

$rawBody = file_get_contents('php://input');
$logLine = '[' . date('Y-m-d H:i:s') . '] ' . ($_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN') . ' | ' . $rawBody . PHP_EOL;
@file_put_contents(dirname(__DIR__, 3) . '/Data/sepay_webhook.log', $logLine, FILE_APPEND);

// Cho phép test nhanh GET để kiểm tra endpoint đã thông qua ngrok/HTTPS chưa
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    jsonResponse([
        'success'    => true,
        'service'    => 'SecondHome SePay Webhook Receiver',
        'configured' => isSepayConfigured(),
        'message'    => 'Webhook endpoint đang hoạt động bình thường!',
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
}

// 1. Xác thực API Key nếu có cấu hình SEPAY_WEBHOOK_API_KEY
$expectedKey = trim(SEPAY_WEBHOOK_API_KEY);
if ($expectedKey !== '') {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($authHeader === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $authHeader = (string)$v;
                break;
            }
        }
    }

    $providedKey = '';
    if (preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', trim($authHeader), $m)) {
        $providedKey = trim($m[1]);
    }

    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        jsonResponse(['success' => false, 'message' => 'Invalid SePay API Key'], 401);
    }
}

$data = json_decode((string)$rawBody, true);
if (!is_array($data)) {
    jsonResponse(['success' => false, 'message' => 'Invalid JSON payload'], 400);
}

// 2. Chỉ xử lý giao dịch tiền vào (`transferType === 'in'`)
$transferType = strtolower((string)($data['transferType'] ?? 'in'));
if ($transferType !== 'in') {
    jsonResponse(['success' => true, 'ignored' => true, 'message' => 'Bỏ qua giao dịch tiền ra.']);
}

$transferAmount = (float)($data['transferAmount'] ?? 0);
$gateway = (string)($data['gateway'] ?? 'Ngân hàng / MoMo');
$referenceCode = trim((string)($data['referenceCode'] ?? ''));
$sepayTxId = (string)($data['id'] ?? time());
$contentText = trim((string)($data['content'] ?? '') . ' ' . (string)($data['code'] ?? '') . ' ' . (string)($data['description'] ?? ''));

// 3. Tìm mã hóa đơn `SHHD12` (không phân biệt hoa thường, cho phép có khoảng trắng hoặc gạch ngang)
$invoiceID = 0;
if (preg_match('/SHHD[\s\-_]*(\d+)/i', $contentText, $m)) {
    $invoiceID = (int)$m[1];
}

if ($invoiceID <= 0) {
    jsonResponse([
        'success' => true,
        'matched' => false,
        'message' => 'Không tìm thấy mã hóa đơn dạng SHHD{ID} trong nội dung chuyển khoản.',
    ]);
}

$pdo = getDbConnection();
// Khóa dòng `invoice` trong Transaction (`FOR UPDATE`) chống trùng lặp khi 2 Webhook bắn vào cùng 1 mili-giây (Race Condition)
$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare("
        SELECT i.*, c.`landlordID`, c.`tenantID`, r.`roomName`, m.`motelName`, ut.`fullName` AS `tenantName`
        FROM `invoice` i
        INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
        INNER JOIN `room` r ON r.`roomID` = c.`roomID`
        INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
        LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
        WHERE i.`invoiceID` = ?
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$invoiceID]);
    $inv = $stmt->fetch();

    if (!$inv) {
        $pdo->rollBack();
        jsonResponse(['success' => true, 'matched' => false, 'message' => "Không tìm thấy Hóa đơn #{$invoiceID}."]);
    }

    if (($inv['status'] ?? '') === 'paid') {
        $pdo->rollBack();
        jsonResponse(['success' => true, 'alreadyPaid' => true, 'message' => "Hóa đơn #{$invoiceID} đã được thanh toán trước đó."]);
    }

    // 4. Đối soát số tiền & chống xử lý trùng mã giao dịch (Idempotency theo transactionCode)
    $expectedAmount = (float)$inv['totalAmount'];
    $txCode = 'SEPAY-' . ($referenceCode !== '' ? $referenceCode : $sepayTxId) . '-HD' . $invoiceID;
    $txCode = substr($txCode, 0, 98);
    $cleanContent = mb_substr($contentText, 0, 250, 'UTF-8');

    $dupStmt = $pdo->prepare('SELECT `transactionID`, `status` FROM `payment_transaction` WHERE `transactionCode` = ? LIMIT 1');
    $dupStmt->execute([$txCode]);
    if ($dupRow = $dupStmt->fetch()) {
        $pdo->rollBack();
        jsonResponse([
            'success'         => true,
            'duplicateTx'     => true,
            'transactionCode' => $txCode,
            'message'         => "Mã giao dịch {$txCode} đã được ghi nhận trước đó (trạng thái: {$dupRow['status']}).",
        ]);
    }

    if ($transferAmount + 1 < $expectedAmount) {
        $pdo->prepare("
            INSERT INTO `payment_transaction`
                (`invoiceID`, `gateway`, `transactionCode`, `transferAmount`, `transferContent`, `status`, `rawPayload`, `createdAt`)
            VALUES (?, ?, ?, ?, ?, 'underpaid', ?, NOW())
        ")->execute([$invoiceID, $gateway, $txCode, $transferAmount, $cleanContent, (string)$rawBody]);

        $shortFmt = number_format($transferAmount, 0, ',', '.') . 'đ';
        $expFmt = number_format($expectedAmount, 0, ',', '.') . 'đ';
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$inv['landlordID'],
            "Giao dịch chuyển thiếu tiền — Hóa đơn #{$invoiceID} ({$inv['roomName']})",
            "Hệ thống ghi nhận khoản chuyển {$shortFmt} (cần {$expFmt}) qua {$gateway}. Đã lưu vào lịch sử đối soát (`payment_transaction` — Mã: {$txCode})."
        ]);

        $pdo->commit();

        writeAuditLog(
            $pdo,
            (int)$inv['tenantID'],
            'SEPAY_UNDERPAID_TX',
            "Ghi nhận giao dịch chuyển thiếu cho Hóa đơn #{$invoiceID}: Nhận {$shortFmt} / Cần {$expFmt} — Mã GD: {$txCode}"
        );

        jsonResponse([
            'success' => true,
            'matched' => false,
            'message' => "Số tiền chuyển ({$transferAmount}đ) nhỏ hơn tổng hóa đơn ({$expectedAmount}đ). Đã ghi nhận lịch sử giao dịch để đối soát.",
        ]);
    }

    // 5. Cập nhật tự động Hóa đơn -> `paid`, phân biệt thanh toán khớp (`success`) và chuyển thừa (`overpaid`) để đối soát hoàn/khấu trừ
    $overpaidAmount = max(0.0, $transferAmount - $expectedAmount);
    $txStatus = ($overpaidAmount >= 1000.0) ? 'overpaid' : 'success';

    $pdo->prepare("
        INSERT INTO `payment_transaction`
            (`invoiceID`, `gateway`, `transactionCode`, `transferAmount`, `transferContent`, `status`, `rawPayload`, `createdAt`)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
    ")->execute([$invoiceID, $gateway, $txCode, $transferAmount, $cleanContent, $txStatus, (string)$rawBody]);

    $pdo->prepare("
        UPDATE `invoice`
        SET `status` = 'paid', `transactionCode` = ?, `paidAt` = NOW()
        WHERE `invoiceID` = ?
    ")->execute([$txCode, $invoiceID]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    jsonResponse(['success' => false, 'message' => 'Lỗi xử lý giao dịch đối soát: ' . $e->getMessage()], 500);
}

$amountFmt = number_format($transferAmount, 0, ',', '.') . 'đ';
$overpaidNote = ($overpaidAmount >= 1000.0)
    ? (' (Chuyển thừa ' . number_format($overpaidAmount, 0, ',', '.') . 'đ — cần đối soát khấu trừ/hoàn lại)')
    : '';

$pdo->prepare('
    INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
    VALUES (?, ?, ?, 0, NOW())
')->execute([
    (int)$inv['landlordID'],
    "Nhận tiền thật qua SePay — Hóa đơn #{$invoiceID} ({$inv['roomName']})",
    "Đã nhận {$amountFmt}{$overpaidNote} qua {$gateway} cho hóa đơn tháng {$inv['billingMonth']} của {$inv['tenantName']}. Mã giao dịch đối soát: {$txCode}."
]);

if ((int)$inv['tenantID'] !== (int)$inv['landlordID']) {
    $pdo->prepare('
        INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
        VALUES (?, ?, ?, 0, NOW())
    ')->execute([
        (int)$inv['tenantID'],
        "Thanh toán thành công Hóa đơn #{$invoiceID} ({$inv['roomName']})",
        "Hệ thống đã tự động xác nhận khoản chuyển {$amountFmt}{$overpaidNote} qua {$gateway}. Mã đối soát: {$txCode}."
    ]);
}

writeAuditLog(
    $pdo,
    (int)$inv['tenantID'],
    ($txStatus === 'overpaid') ? 'PAY_INVOICE_SEPAY_OVERPAID' : 'PAY_INVOICE_SEPAY_REAL',
    "Webhook SePay tự động xác nhận thanh toán ({$txStatus}, {$gateway}) Hóa đơn #{$invoiceID} ({$inv['roomName']}) số tiền {$amountFmt}{$overpaidNote} — Mã GD: {$txCode}"
);

jsonResponse([
    'success'         => true,
    'matched'         => true,
    'invoiceID'       => $invoiceID,
    'transactionCode' => $txCode,
    'txStatus'        => $txStatus,
    'overpaidAmount'  => $overpaidAmount,
    'message'         => "Đã tự động gạch nợ Hóa đơn #{$invoiceID} qua SePay!" . $overpaidNote,
]);
