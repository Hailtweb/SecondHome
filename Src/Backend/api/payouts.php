<?php
/**
 * SecondHome - Admin Landlord Payout & Reconciliation API
 * File: Src/Backend/api/payouts.php
 * - Gom tự động các hóa đơn đã thu hộ qua SePay (loại trừ hóa đơn thu tiền mặt `CASH-*`) theo Chủ trọ & Tháng
 * - Tạo mã VietQR động chuyển tiền về STK Chủ trọ trong bảng `landlord_bank`
 * - Hỗ trợ % phí dịch vụ sàn (mặc định 0%) + đính kèm ảnh chụp biên lai chuyển khoản (`img/uploads/payouts/`)
 * - Chống chi trả trùng từng hóa đơn qua bảng `landlord_payout`, gửi Thông báo chuông (`notification`) & Email Gmail SMTP cho Chủ trọ
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/sepay_config.php';
require_once __DIR__ . '/../config/mailer.php';
require_once __DIR__ . '/../config/rate_limiter.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

$pdo = getDbConnection();
$action = $_GET['action'] ?? ($_POST['action'] ?? 'overview');

$rawBody = file_get_contents('php://input');
$jsonBody = [];
if (!empty($rawBody)) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

function getPayoutParam(string $key, array $jsonBody, $default = '')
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

function buildPayoutVietQrUrl(string $bankCode, string $accountNumber, float $amount, string $des): string
{
    $acc = rawurlencode(trim($accountNumber));
    $bank = rawurlencode(trim($bankCode));
    $intAmount = max(1000, (int)round($amount));
    $cleanDes = rawurlencode(trim($des));
    return "https://qr.sepay.vn/img?acc={$acc}&bank={$bank}&amount={$intAmount}&des={$cleanDes}&template=compact";
}

function getSettledInvoiceIdSet(PDO $pdo): array
{
    $set = [];
    $rows = $pdo->query("SELECT `invoiceIds` FROM `landlord_payout` WHERE `status` = 'completed'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $jsonStr) {
        $arr = json_decode((string)$jsonStr, true);
        if (is_array($arr)) {
            foreach ($arr as $id) {
                $iid = (int)$id;
                if ($iid > 0) {
                    $set[$iid] = true;
                }
            }
        }
    }
    return $set;
}

switch ($action) {

    /* ==========================================================================
       1. TỔNG QUAN CHI TRẢ CHỦ TRỌ CHO ADMIN (`overview`)
       ========================================================================== */
    case 'overview':
        requireAdminSession($pdo);
        $settledSet = getSettledInvoiceIdSet($pdo);

        // Lấy tất cả hóa đơn đã thanh toán qua cổng thu hộ (loại trừ `CASH-%` chủ trọ tự thu tiền mặt)
        $stmtInv = $pdo->query("
            SELECT
                i.`invoiceID`, i.`contractID`, i.`billingMonth`, i.`totalAmount`, i.`transactionCode`, i.`paidAt`,
                c.`landlordID`, c.`tenantID`,
                r.`roomName`, m.`motelName`,
                ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`, ul.`email` AS `landlordEmail`,
                ut.`fullName` AS `tenantName`
            FROM `invoice` i
            INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            INNER JOIN `user` ul ON ul.`userID` = c.`landlordID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE i.`status` = 'paid'
              AND (i.`transactionCode` IS NULL OR i.`transactionCode` NOT LIKE 'CASH-%')
            ORDER BY i.`billingMonth` DESC, i.`invoiceID` DESC
        ");
        $paidEscrowInvoices = $stmtInv->fetchAll();

        // Lấy toàn bộ tài khoản ngân hàng Chủ trọ (`landlord_bank`)
        $bankRows = $pdo->query("SELECT * FROM `landlord_bank`")->fetchAll();
        $bankByLandlord = [];
        foreach ($bankRows as $b) {
            $bankByLandlord[(int)$b['landlordID']] = [
                'bankCode'      => strtoupper((string)$b['bankCode']),
                'accountNumber' => (string)$b['accountNumber'],
                'accountName'   => strtoupper((string)$b['accountName']),
                'updatedAt'     => $b['updatedAt'],
            ];
        }

        // Gom các hóa đơn CHƯA được Admin chi trả theo (landlordID + billingMonth)
        $grouped = [];
        foreach ($paidEscrowInvoices as $inv) {
            $iid = (int)$inv['invoiceID'];
            if (!empty($settledSet[$iid])) {
                continue;
            }
            $lid = (int)$inv['landlordID'];
            $month = (string)$inv['billingMonth'];
            $key = $lid . '|' . $month;

            if (!isset($grouped[$key])) {
                $bankCfg = $bankByLandlord[$lid] ?? null;
                $grouped[$key] = [
                    'batchKey'      => $key,
                    'landlordID'    => $lid,
                    'landlordName'  => (string)$inv['landlordName'],
                    'landlordPhone' => (string)($inv['landlordPhone'] ?? ''),
                    'landlordEmail' => (string)($inv['landlordEmail'] ?? ''),
                    'billingMonth'  => $month,
                    'bank'          => $bankCfg,
                    'invoiceIds'    => [],
                    'invoices'      => [],
                    'grossAmount'   => 0.0,
                ];
            }

            $amt = (float)$inv['totalAmount'];
            $grouped[$key]['invoiceIds'][] = $iid;
            $grouped[$key]['grossAmount'] += $amt;
            $grouped[$key]['invoices'][] = [
                'invoiceID'       => $iid,
                'roomName'        => (string)$inv['roomName'],
                'motelName'       => (string)$inv['motelName'],
                'tenantName'      => (string)($inv['tenantName'] ?? 'Người thuê'),
                'totalAmount'     => $amt,
                'transactionCode' => (string)($inv['transactionCode'] ?? ''),
                'paidAt'          => (string)($inv['paidAt'] ?? ''),
            ];
        }

        $pendingPayouts = [];
        $totalPendingAmount = 0.0;
        $uniquePendingLandlords = [];
        foreach ($grouped as $g) {
            $g['invoiceCount'] = count($g['invoiceIds']);
            $monthCompact = preg_replace('/[^0-9]/', '', $g['billingMonth']);
            $transferDes = "SHPAYOUT T{$monthCompact} L{$g['landlordID']}";
            $g['defaultTransferContent'] = $transferDes;
            $g['qrUrl'] = $g['bank']
                ? buildPayoutVietQrUrl($g['bank']['bankCode'], $g['bank']['accountNumber'], $g['grossAmount'], $transferDes)
                : null;
            $totalPendingAmount += $g['grossAmount'];
            $uniquePendingLandlords[$g['landlordID']] = true;
            $pendingPayouts[] = $g;
        }

        // Lịch sử các đợt đã chi trả (`landlord_payout`)
        $stmtHist = $pdo->query("
            SELECT
                p.*,
                ul.`fullName` AS `landlordName`, ul.`phone` AS `landlordPhone`, ul.`email` AS `landlordEmail`,
                ua.`fullName` AS `adminName`
            FROM `landlord_payout` p
            INNER JOIN `user` ul ON ul.`userID` = p.`landlordID`
            LEFT JOIN `user` ua ON ua.`userID` = p.`paidByAdminID`
            ORDER BY p.`payoutID` DESC
        ");
        $histRows = $stmtHist->fetchAll();

        $payoutHistory = [];
        $totalPaidOutAmount = 0.0;
        $totalFeeCollected = 0.0;
        foreach ($histRows as $h) {
            $net = (float)$h['netAmount'];
            $fee = (float)$h['feeAmount'];
            $totalPaidOutAmount += $net;
            $totalFeeCollected += $fee;
            $decodedIds = json_decode((string)$h['invoiceIds'], true);
            $payoutHistory[] = [
                'payoutID'      => (int)$h['payoutID'],
                'landlordID'    => (int)$h['landlordID'],
                'landlordName'  => (string)$h['landlordName'],
                'landlordPhone' => (string)($h['landlordPhone'] ?? ''),
                'landlordEmail' => (string)($h['landlordEmail'] ?? ''),
                'billingMonth'  => (string)$h['billingMonth'],
                'invoiceIds'    => is_array($decodedIds) ? $decodedIds : [],
                'invoiceCount'  => (int)$h['invoiceCount'],
                'grossAmount'   => (float)$h['grossAmount'],
                'feePercent'    => (float)$h['feePercent'],
                'feeAmount'     => $fee,
                'netAmount'     => $net,
                'bankCode'      => (string)$h['bankCode'],
                'accountNumber' => (string)$h['accountNumber'],
                'accountName'   => (string)$h['accountName'],
                'transferRef'   => (string)($h['transferRef'] ?? ''),
                'receiptImage'  => $h['receiptImage'] ?: null,
                'note'          => (string)($h['note'] ?? ''),
                'adminName'     => (string)($h['adminName'] ?? 'Quản trị viên'),
                'paidAt'        => (string)$h['paidAt'],
                'status'        => (string)$h['status'],
            ];
        }

        // Thống kê thêm tổng tiền mặt Chủ trọ tự thu (để Admin nắm rõ không nhầm với tiền thu hộ)
        $cashCollectedTotal = (float)$pdo->query("
            SELECT COALESCE(SUM(`totalAmount`), 0)
            FROM `invoice`
            WHERE `status` = 'paid' AND `transactionCode` LIKE 'CASH-%'
        ")->fetchColumn();

        $pendingMotels = (int)$pdo->query("SELECT COUNT(*) FROM `motel` WHERE `approvalStatus` = 'pending'")->fetchColumn();

        jsonResponse([
            'success'        => true,
            'pendingMotels'  => $pendingMotels,
            'kpis'           => [
                'totalPendingAmount'     => $totalPendingAmount,
                'pendingBatchCount'      => count($pendingPayouts),
                'pendingLandlordCount'   => count($uniquePendingLandlords),
                'totalPaidOutAmount'     => $totalPaidOutAmount,
                'completedPayoutCount'   => count($payoutHistory),
                'totalFeeCollected'      => $totalFeeCollected,
                'cashCollectedTotal'     => $cashCollectedTotal,
            ],
            'pendingPayouts' => $pendingPayouts,
            'payoutHistory'  => $payoutHistory,
        ]);
        break;

    /* ==========================================================================
       2. ADMIN XÁC NHẬN ĐÃ CHUYỂN TIỀN CHO CHỦ TRỌ (`confirm_payout`)
       ========================================================================== */
    case 'confirm_payout':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }
        $adminRow = requireAdminSession($pdo);
        $adminID = (int)$adminRow['userID'];
        enforceRateLimit("payout_confirm_{$adminID}", 10, 60, 'Xác nhận chi trả Payout', $pdo, $adminID);
        $landlordID = (int)getPayoutParam('landlordID', $jsonBody, 0);
        $billingMonth = (string)getPayoutParam('billingMonth', $jsonBody, '');
        $feePercent = (float)getPayoutParam('feePercent', $jsonBody, 0);
        $feePercent = max(0.0, min(30.0, round($feePercent, 2)));
        $transferRef = trim((string)getPayoutParam('transferRef', $jsonBody, ''));
        $note = trim((string)getPayoutParam('note', $jsonBody, ''));

        $invoiceIdsRaw = getPayoutParam('invoiceIds', $jsonBody, '[]');
        $invoiceIds = is_array($invoiceIdsRaw) ? $invoiceIdsRaw : json_decode((string)$invoiceIdsRaw, true);
        if (!is_array($invoiceIds)) {
            $invoiceIds = [];
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds), static fn($v) => $v > 0)));

        if ($landlordID <= 0 || empty($cleanIds)) {
            jsonResponse(['success' => false, 'message' => 'Thiếu thông tin Chủ trọ hoặc danh sách hóa đơn cần chi trả.'], 422);
        }

        // Kiểm tra Chủ trọ & STK ngân hàng trong `landlord_bank`
        $stmtL = $pdo->prepare("SELECT `userID`, `fullName`, `email`, `phone` FROM `user` WHERE `userID` = ? LIMIT 1");
        $stmtL->execute([$landlordID]);
        $landlord = $stmtL->fetch();
        if (!$landlord) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy tài khoản Chủ trọ.'], 404);
        }

        $bankCfg = getLandlordBankConfig($landlordID, $pdo);
        if ($bankCfg === null) {
            jsonResponse(['success' => false, 'message' => 'Chủ trọ này chưa cập nhật tài khoản ngân hàng nhận chi trả trong bảng landlord_bank!'], 422);
        }

        // Bọc bước kiểm tra chống chi trả trùng + lưu `landlord_payout` trong Transaction (`FOR UPDATE`) chống Race Condition
        $pdo->beginTransaction();
        try {
            $lockedPayouts = $pdo->query("SELECT `invoiceIds` FROM `landlord_payout` WHERE `status` = 'completed' FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
            $settledSet = [];
            foreach ($lockedPayouts as $jStr) {
                $arr = json_decode((string)$jStr, true);
                if (is_array($arr)) {
                    foreach ($arr as $idItem) {
                        $settledSet[(int)$idItem] = true;
                    }
                }
            }
            foreach ($cleanIds as $cid) {
                if (!empty($settledSet[$cid])) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => "Hóa đơn #{$cid} đã được chi trả trong đợt trước đó! Vui lòng tải lại trang."], 409);
                }
            }

            $ph = implode(',', array_fill(0, count($cleanIds), '?'));
            $stmtVerify = $pdo->prepare("
                SELECT i.`invoiceID`, i.`billingMonth`, i.`totalAmount`, r.`roomName`, m.`motelName`
                FROM `invoice` i
                INNER JOIN `contract` c ON c.`contractID` = i.`contractID`
                INNER JOIN `room` r ON r.`roomID` = c.`roomID`
                INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
                WHERE i.`invoiceID` IN ({$ph})
                  AND c.`landlordID` = ?
                  AND i.`status` = 'paid'
                  AND (i.`transactionCode` IS NULL OR i.`transactionCode` NOT LIKE 'CASH-%')
                FOR UPDATE
            ");
            $stmtVerify->execute(array_merge($cleanIds, [$landlordID]));
            $validRows = $stmtVerify->fetchAll();

            if (count($validRows) !== count($cleanIds)) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'Có hóa đơn không hợp lệ, chưa thanh toán hoặc là hóa đơn thu tiền mặt.'], 422);
            }

            $grossAmount = 0.0;
            $verifiedIds = [];
            $invSummaryLines = [];
            foreach ($validRows as $vr) {
                $amt = (float)$vr['totalAmount'];
                $grossAmount += $amt;
                $verifiedIds[] = (int)$vr['invoiceID'];
                $invSummaryLines[] = "• Hóa đơn #{$vr['invoiceID']} ({$vr['roomName']} - {$vr['motelName']}): " . number_format($amt, 0, ',', '.') . 'đ';
            }
            if ($billingMonth === '' && !empty($validRows[0]['billingMonth'])) {
                $billingMonth = (string)$validRows[0]['billingMonth'];
            }

            $feeAmount = round($grossAmount * $feePercent / 100, 0);
            $netAmount = max(0.0, $grossAmount - $feeAmount);

            if ($transferRef === '') {
                $transferRef = 'PAYOUT-' . date('YmdHis') . '-L' . $landlordID;
            }

            // Xử lý upload ảnh biên lai chuyển khoản (tùy chọn)
            $receiptRelUrl = null;
            if (!empty($_FILES['receiptImage']['name']) && ($_FILES['receiptImage']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo((string)$_FILES['receiptImage']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'Ảnh biên lai chỉ hỗ trợ JPG, PNG, WEBP, GIF.'], 422);
                }
                if ((int)($_FILES['receiptImage']['size'] ?? 0) > 10 * 1024 * 1024) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'Ảnh biên lai tối đa 10MB.'], 422);
                }
                $uploadDir = dirname(__DIR__, 3) . '/img/uploads/payouts';
                if (!is_dir($uploadDir)) {
                    @mkdir($uploadDir, 0775, true);
                }
                $fname = 'payout_l' . $landlordID . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
                if (move_uploaded_file((string)$_FILES['receiptImage']['tmp_name'], $uploadDir . '/' . $fname)) {
                    $receiptRelUrl = 'img/uploads/payouts/' . $fname;
                }
            }

            // Lưu bản ghi chi trả vào `landlord_payout`
            $stmtIns = $pdo->prepare("
                INSERT INTO `landlord_payout`
                    (`landlordID`, `billingMonth`, `invoiceIds`, `invoiceCount`,
                     `grossAmount`, `feePercent`, `feeAmount`, `netAmount`,
                     `bankCode`, `accountNumber`, `accountName`,
                     `transferRef`, `receiptImage`, `note`, `paidByAdminID`, `paidAt`, `status`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'completed')
            ");
            $stmtIns->execute([
                $landlordID,
                $billingMonth,
                json_encode($verifiedIds),
                count($verifiedIds),
                $grossAmount,
                $feePercent,
                $feeAmount,
                $netAmount,
                $bankCfg['bankCode'],
                $bankCfg['accountNumber'],
                $bankCfg['accountName'],
                $transferRef,
                $receiptRelUrl,
                $note !== '' ? $note : null,
                $adminID > 0 ? $adminID : 1,
            ]);
            $payoutID = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(['success' => false, 'message' => 'Lỗi giao dịch chi trả: ' . $txErr->getMessage()], 500);
        }

        $grossFmt = number_format($grossAmount, 0, ',', '.') . 'đ';
        $feeFmt   = number_format($feeAmount, 0, ',', '.') . 'đ';
        $netFmt   = number_format($netAmount, 0, ',', '.') . 'đ';
        $timeStr  = date('d/m/Y H:i:s') . ' (GMT+7)';

        // 1. Đẩy Thông báo chuông (`notification`) cho Chủ trọ
        $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ")->execute([
            $landlordID,
            "Bạn đã nhận được {$netFmt} tiền chi trả kỳ {$billingMonth} từ SecondHome",
            "Quản trị viên đã chuyển khoản {$netFmt} (tổng thu hộ {$grossFmt}" . ($feeAmount > 0 ? ", phí sàn {$feePercent}%: {$feeFmt}" : '') . ", gồm " . count($verifiedIds) . " hóa đơn) về {$bankCfg['bankCode']} - STK {$bankCfg['accountNumber']}. Mã đối soát: {$transferRef}."
        ]);

        // 2. Gửi Email biên lai chi trả HTML qua Gmail SMTP cho Chủ trọ
        $emailSent = false;
        $toEmail = trim((string)($landlord['email'] ?? ''));
        if ($toEmail !== '' && filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            $safeName = htmlspecialchars((string)$landlord['fullName'], ENT_QUOTES, 'UTF-8');
            $safeRef  = htmlspecialchars($transferRef, ENT_QUOTES, 'UTF-8');
            $safeNote = htmlspecialchars($note, ENT_QUOTES, 'UTF-8');
            $invHtml  = implode('<br>', array_map(static fn($line) => htmlspecialchars($line, ENT_QUOTES, 'UTF-8'), $invSummaryLines));

            $htmlBody = "
                <div style='font-family:Inter,Arial,sans-serif;max-width:580px;margin:0 auto;border:1px solid #d2e6ed;border-radius:16px;overflow:hidden;background:#ffffff;color:#001C44;'>
                    <div style='background:linear-gradient(135deg,#001C44,#0C5776,#2D99AE);color:#ffffff;padding:22px 24px;'>
                        <div style='font-size:12px;letter-spacing:1px;text-transform:uppercase;color:#BCFEFE;font-weight:700;'>SecondHome · Biên Lai Chi Trả Chủ Trọ (Payout #{$payoutID})</div>
                        <h2 style='margin:6px 0 0;font-size:20px;'>Bạn vừa nhận được {$netFmt}</h2>
                    </div>
                    <div style='padding:22px 24px;font-size:14px;line-height:1.65;color:#1e293b;'>
                        <p style='margin-top:0;'>Xin chào <strong>{$safeName}</strong>,</p>
                        <p>Quản trị viên hệ thống <strong>SecondHome</strong> vừa hoàn tất chuyển khoản đối soát tiền phòng thu hộ kỳ <strong>{$billingMonth}</strong> về tài khoản ngân hàng của bạn:</p>
                        <div style='margin:14px 0;padding:14px 16px;background:#f0fdf4;border-left:4px solid #059669;border-radius:8px;'>
                            <p style='margin:0 0 6px;'><strong>Tổng tiền thu hộ (" . count($verifiedIds) . " hóa đơn):</strong> {$grossFmt}</p>
                            <p style='margin:0 0 6px;'><strong>Phí dịch vụ nền tảng ({$feePercent}%):</strong> -{$feeFmt}</p>
                            <p style='margin:0 0 8px;font-size:16px;color:#047857;'><strong>SỐ TIỀN THỰC NHẬN: {$netFmt}</strong></p>
                            <p style='margin:0 0 4px;'><strong>Ngân hàng nhận:</strong> {$bankCfg['bankCode']} — STK: <code>{$bankCfg['accountNumber']}</code> ({$bankCfg['accountName']})</p>
                            <p style='margin:0 0 4px;'><strong>Mã giao dịch đối soát:</strong> <code>{$safeRef}</code></p>
                            " . ($safeNote !== '' ? "<p style='margin:0 0 4px;'><strong>Ghi chú từ Admin:</strong> {$safeNote}</p>" : '') . "
                            <p style='margin:0;font-size:12px;color:#64748b;'><strong>Thời gian xác nhận:</strong> {$timeStr}</p>
                        </div>
                        <div style='margin:14px 0;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:13px;'>
                            <strong>Chi tiết các hóa đơn trong đợt chi trả:</strong><br>{$invHtml}
                        </div>
                        <p style='margin-bottom:0;color:#475569;font-size:13px;'>Bạn có thể vào mục <strong>Hóa đơn</strong> trên SecondHome để xem lại lịch sử chi trả và ảnh biên lai chuyển khoản bất cứ lúc nào.</p>
                    </div>
                    <div style='padding:14px 24px;background:#f1f5f9;font-size:12px;color:#64748b;text-align:center;'>
                        © 2026 SecondHome · Hệ thống Quản lý Chuỗi Nhà Trọ
                    </div>
                </div>
            ";
            $mailRes = sendCustomHtmlEmail($toEmail, (string)$landlord['fullName'], "[SecondHome] Đã chi trả {$netFmt} tiền phòng kỳ {$billingMonth} (Payout #{$payoutID})", $htmlBody);
            $emailSent = !empty($mailRes['sent']);
        }

        // 3. Ghi Audit Log
        writeAuditLog(
            $pdo,
            $adminID,
            'CONFIRM_LANDLORD_PAYOUT',
            "Admin xác nhận chi trả Payout #{$payoutID} kỳ {$billingMonth} cho Chủ trọ #{$landlordID} ({$landlord['fullName']}): Thực chuyển {$netFmt} (Thu hộ {$grossFmt}, phí {$feePercent}% = {$feeFmt}) về {$bankCfg['bankCode']} - {$bankCfg['accountNumber']} — Mã GD: {$transferRef}"
        );

        jsonResponse([
            'success'   => true,
            'payoutID'  => $payoutID,
            'emailSent' => $emailSent,
            'message'   => "Đã xác nhận chi trả {$netFmt} cho Chủ trọ {$landlord['fullName']}!" . ($emailSent ? " Đã gửi thông báo & Email biên lai tới {$toEmail}." : ' Đã gửi thông báo trên hệ thống.'),
        ]);
        break;

    /* ==========================================================================
       3. NHẮC CHỦ TRỌ CẬP NHẬT TÀI KHOẢN NGÂN HÀNG (`remind_bank`)
       ========================================================================== */
    case 'remind_bank':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }
        requireAdminSession($pdo);

        $landlordID = (int)getPayoutParam('landlordID', $jsonBody, 0);
        $amount = (float)getPayoutParam('amount', $jsonBody, 0);
        $billingMonth = (string)getPayoutParam('billingMonth', $jsonBody, '');

        $stmtL = $pdo->prepare("SELECT `userID`, `fullName`, `email` FROM `user` WHERE `userID` = ? LIMIT 1");
        $stmtL->execute([$landlordID]);
        $landlord = $stmtL->fetch();
        if (!$landlord) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy Chủ trọ.'], 404);
        }

        $amtFmt = number_format($amount, 0, ',', '.') . 'đ';
        $pdo->prepare("
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ")->execute([
            $landlordID,
            'Vui lòng cập nhật STK Ngân hàng để nhận tiền chi trả từ SecondHome',
            "Hệ thống đang có khoản tiền thu hộ {$amtFmt} (kỳ {$billingMonth}) chờ chuyển cho bạn. Hãy vào mục Hồ sơ cá nhân hoặc Hóa đơn để cập nhật Số tài khoản ngân hàng nhận tiền!"
        ]);

        $emailSent = false;
        $toEmail = trim((string)($landlord['email'] ?? ''));
        if ($toEmail !== '' && filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            $safeName = htmlspecialchars((string)$landlord['fullName'], ENT_QUOTES, 'UTF-8');
            $htmlBody = "
                <div style='font-family:Inter,Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #d2e6ed;border-radius:16px;overflow:hidden;background:#ffffff;color:#001C44;'>
                    <div style='background:linear-gradient(135deg,#001C44,#0C5776,#2D99AE);color:#ffffff;padding:20px 24px;'>
                        <h2 style='margin:0;font-size:19px;'>Nhắc nhở cập nhật Tài khoản Ngân hàng nhận tiền</h2>
                    </div>
                    <div style='padding:20px 24px;font-size:14px;line-height:1.65;color:#1e293b;'>
                        <p>Xin chào <strong>{$safeName}</strong>,</p>
                        <p>Quản trị viên SecondHome đang có khoản tiền phòng thu hộ <strong>{$amtFmt}</strong> (kỳ <strong>{$billingMonth}</strong>) chờ chuyển khoản cho bạn, nhưng tài khoản của bạn chưa khai báo Ngân hàng nhận tiền.</p>
                        <p>Vui lòng đăng nhập SecondHome → vào <strong>Hồ sơ cá nhân</strong> (hoặc mục <strong>Hóa đơn</strong>) để cập nhật Số tài khoản ngân hàng ngay nhé!</p>
                    </div>
                </div>
            ";
            $res = sendCustomHtmlEmail($toEmail, (string)$landlord['fullName'], '[SecondHome] Vui lòng cập nhật STK Ngân hàng để nhận tiền chi trả', $htmlBody);
            $emailSent = !empty($res['sent']);
        }

        jsonResponse([
            'success' => true,
            'message' => "Đã gửi thông báo" . ($emailSent ? " & Email tới {$toEmail}" : '') . " nhắc Chủ trọ {$landlord['fullName']} cập nhật STK ngân hàng!",
        ]);
        break;

    /* ==========================================================================
       4. CHỦ TRỌ XEM LỊCH SỬ ĐÃ NHẬN TIỀN CHI TRẢ (`my_payouts`)
       ========================================================================== */
    case 'my_payouts':
        $actor = requireLoggedInUser($pdo, 'Vui lòng đăng nhập để xem lịch sử chi trả.');
        $uid = (int)$actor['userID'];
        $roleID = (int)$actor['roleID'];

        if ($roleID === 1) {
            $stmt = $pdo->query("SELECT * FROM `landlord_payout` ORDER BY `payoutID` DESC LIMIT 50");
            $rows = $stmt->fetchAll();
        } else {
            $stmt = $pdo->prepare("SELECT * FROM `landlord_payout` WHERE `landlordID` = ? ORDER BY `payoutID` DESC LIMIT 50");
            $stmt->execute([$uid]);
            $rows = $stmt->fetchAll();
        }

        $payouts = [];
        foreach ($rows as $r) {
            $ids = json_decode((string)$r['invoiceIds'], true);
            $payouts[] = [
                'payoutID'      => (int)$r['payoutID'],
                'billingMonth'  => (string)$r['billingMonth'],
                'invoiceIds'    => is_array($ids) ? $ids : [],
                'invoiceCount'  => (int)$r['invoiceCount'],
                'grossAmount'   => (float)$r['grossAmount'],
                'feePercent'    => (float)$r['feePercent'],
                'feeAmount'     => (float)$r['feeAmount'],
                'netAmount'     => (float)$r['netAmount'],
                'bankCode'      => (string)$r['bankCode'],
                'accountNumber' => (string)$r['accountNumber'],
                'accountName'   => (string)$r['accountName'],
                'transferRef'   => (string)($r['transferRef'] ?? ''),
                'receiptImage'  => $r['receiptImage'] ?: null,
                'note'          => (string)($r['note'] ?? ''),
                'paidAt'        => (string)$r['paidAt'],
                'status'        => (string)$r['status'],
            ];
        }

        jsonResponse([
            'success' => true,
            'payouts' => $payouts,
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API chi trả không hợp lệ.'], 400);
}
