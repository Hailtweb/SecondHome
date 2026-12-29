<?php
/**
 * SecondHome - VietQR Session & Real-time Payment Status API (SePay Auto-Reconcile)
 * File: Src/Backend/api/payment_gateway.php
 * Cung cấp phiên mã QR chuyển khoản VietQR chuẩn SePay (`qr.sepay.vn`) cho Modal thanh toán hóa đơn
 * và lắng nghe trạng thái gạch nợ tự động (`check_status`) sau khi `sepay_webhook.php` xác nhận tiền về.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/sepay_config.php';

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

function getGwParam(string $key, array $jsonBody, $default = '')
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

function requireInvoiceViewer(PDO $pdo, int $landlordID, int $tenantID): void
{
    $sessionUser = $_SESSION['user'] ?? null;
    $uid = $sessionUser ? (int)$sessionUser['userID'] : 0;
    $roleID = $sessionUser ? (int)$sessionUser['roleID'] : 0;

    if ($uid <= 0) {
        jsonResponse(['success' => false, 'message' => 'Vui lòng đăng nhập để xem thông tin thanh toán hóa đơn!'], 401);
    }
    if ($roleID !== 1 && $uid !== $landlordID && $uid !== $tenantID) {
        jsonResponse(['success' => false, 'message' => 'Bạn không có quyền xem phiên thanh toán của hóa đơn này!'], 403);
    }
}

switch ($action) {

    /* ==========================================================================
       1. LẤY PHIÊN MÃ QR VIETQR (SEPAY) CHO MODAL THANH TOÁN HÓA ĐƠN
       ========================================================================== */
    case 'get_qr_session':
        $invoiceID = (int)getGwParam('invoiceID', $jsonBody, 0);
        if ($invoiceID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã hóa đơn.'], 422);
        }

        $stmt = $pdo->prepare("
            SELECT i.*, c.`landlordID`, c.`tenantID`,
                   r.`roomName`, m.`motelName`,
                   ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`,
                   ut.`fullName` AS `tenantName`
            FROM `invoice` i
            INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE i.`invoiceID` = ?
            LIMIT 1
        ");
        $stmt->execute([$invoiceID]);
        $inv = $stmt->fetch();

        if (!$inv) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hóa đơn.'], 404);
        }

        requireInvoiceViewer($pdo, (int)$inv['landlordID'], (int)$inv['tenantID']);

        $bankCfg = resolveEffectiveBankForLandlord((int)$inv['landlordID']);
        $useSepayReal = $bankCfg !== null;
        $qrImageUrl = $useSepayReal
            ? buildSepayVietQrUrl($invoiceID, (float)$inv['totalAmount'], $bankCfg['bankCode'], $bankCfg['accountNumber'])
            : '';

        jsonResponse([
            'success'          => true,
            'invoiceID'        => $invoiceID,
            'status'           => $inv['status'],
            'transactionCode'  => $inv['transactionCode'],
            'paidAt'           => $inv['paidAt'],
            'totalAmount'      => (float)$inv['totalAmount'],
            'billingMonth'     => $inv['billingMonth'],
            'roomName'         => $inv['roomName'],
            'motelName'        => $inv['motelName'],
            'landlordName'     => $inv['landlordName'] ?? 'Chủ trọ',
            'landlordPhone'    => $inv['landlordPhone'] ?? '',
            'tenantName'       => $inv['tenantName'] ?? 'Người thuê',
            'isSepayRealQr'    => $useSepayReal,
            'bankSource'       => $useSepayReal ? $bankCfg['source'] : null,
            'sepayBankCode'    => $useSepayReal ? $bankCfg['bankCode'] : null,
            'sepayAccountNo'   => $useSepayReal ? $bankCfg['accountNumber'] : null,
            'sepayAccountName' => $useSepayReal ? $bankCfg['accountName'] : null,
            'transferContent'  => 'SHHD' . $invoiceID,
            'qrImageUrl'       => $qrImageUrl,
        ]);
        break;

    /* ==========================================================================
       2. KIỂM TRA TRẠNG THÁI THANH TOÁN TỰ ĐỘNG (POLLING 2 GIÂY TỪ MODAL QR)
       ========================================================================== */
    case 'check_status':
        $invoiceID = (int)getGwParam('invoiceID', $jsonBody, 0);
        if ($invoiceID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã hóa đơn.'], 422);
        }

        $stmt = $pdo->prepare("
            SELECT i.`invoiceID`, i.`status`, i.`transactionCode`, i.`paidAt`, c.`landlordID`, c.`tenantID`
            FROM `invoice` i
            INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
            WHERE i.`invoiceID` = ?
            LIMIT 1
        ");
        $stmt->execute([$invoiceID]);
        $inv = $stmt->fetch();
        if (!$inv) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hóa đơn.'], 404);
        }

        requireInvoiceViewer($pdo, (int)$inv['landlordID'], (int)$inv['tenantID']);

        jsonResponse([
            'success'         => true,
            'invoiceID'       => (int)$inv['invoiceID'],
            'paid'            => ($inv['status'] ?? '') === 'paid',
            'status'          => $inv['status'],
            'transactionCode' => $inv['transactionCode'],
            'paidAt'          => $inv['paidAt'],
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động không hợp lệ.'], 400);
}
