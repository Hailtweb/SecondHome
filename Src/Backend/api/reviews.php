<?php
/**
 * SecondHome - Motel Review & 5-Star Rating API (Connected to MySQL `review`, `motel`, `notification`, `auditlog`)
 * File: Src/Backend/api/reviews.php
 * Bám sát Đặc tả Mục 3.1 (Đánh giá khu trọ 1 - 5 sao) & bảng `review` trong `Data/secondhomenew.sql`
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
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

function getReviewParam(string $key, array $jsonBody, $default = '')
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

function normalizeViModeration(string $text): string
{
    $s = mb_strtolower($text, 'UTF-8');
    $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d',
    ];
    return strtr($s, $map);
}

/**
 * Tự động quét nội dung đánh giá vi phạm tiêu chuẩn cộng đồng (ngôn từ thô tục, xúc phạm, spam link/cờ bạc)
 * Trả về lý do vi phạm hoặc null nếu nội dung sạch.
 */
function detectReviewPolicyViolation(string $comment): ?string
{
    $norm = normalizeViModeration($comment);

    if (preg_match('/(https?:\/\/|www\.|bit\.ly|tinyurl\.com|t\.me\/)/i', $comment)) {
        return 'chứa đường dẫn quảng cáo/spam không được phép';
    }

    $bannedPatterns = [
        '/\b(dm|dmm|dcm|dcmm|dkm|cmm|cmn|vkl|vcl|vl|vcc|cc|cl|clm|clmm|loz|dit|du ma|du me|deo me|con me may|me may|bo may|cha may|ma may|chet me|con cho|thang cho|do cho|lu cho|cho de|oc cho|con di|thang ngu|con ngu|do ngu|ngu nhu|ngu vl|ngu vkl|mat day|khon nan|suc vat|cut di|fuck|shit|bitch|asshole)\b/i'
            => 'chứa ngôn từ thô tục hoặc xúc phạm',
        '/\b(ca do|nha cai|tai xiu|no hu|vay nong|tin dung den|sex|porn|xxx)\b/i'
            => 'chứa nội dung quảng cáo cấm / nhạy cảm',
    ];

    foreach ($bannedPatterns as $pattern => $reason) {
        if (preg_match($pattern, $norm)) {
            return $reason;
        }
    }
    return null;
}

function notifyAllAdmins(PDO $pdo, string $title, string $content): void
{
    try {
        $admins = $pdo->query("SELECT `userID` FROM `user` WHERE `roleID` = 1 AND `status` = 'active'")->fetchAll(PDO::FETCH_COLUMN);
        if (empty($admins)) {
            $admins = [1];
        }
        $stmtN = $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ');
        foreach ($admins as $aid) {
            $stmtN->execute([(int)$aid, $title, $content]);
        }
    } catch (Throwable $e) {
        // Không làm gián đoạn luồng chính
    }
}

switch ($action) {

    /* ==========================================================================
       1. GỬI HOẶC CẬP NHẬT ĐÁNH GIÁ 1-5 SAO CHO KHU TRỌ (`review`)
       ========================================================================== */
    case 'submit_motel_review':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $reviewerRow = requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản để gửi đánh giá khu trọ!');
        $reviewerID = (int)$reviewerRow['userID'];
        enforceRateLimit("review_submit_{$reviewerID}", 6, 300, 'Gửi đánh giá khu trọ', $pdo, $reviewerID);

        $motelID = (int)getReviewParam('motelID', $jsonBody, 0);
        $rating = (int)getReviewParam('rating', $jsonBody, 0);
        $comment = (string)getReviewParam('comment', $jsonBody, '');

        if ($motelID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã khu trọ hợp lệ.'], 422);
        }
        if ($rating < 1 || $rating > 5) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn số sao đánh giá từ 1 đến 5 sao!'], 422);
        }
        if (mb_strlen($comment, 'UTF-8') < 3) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập nội dung nhận xét (tối thiểu 3 ký tự)!'], 422);
        }

        // Tự động quét bình luận vi phạm tiêu chuẩn cộng đồng & cảnh báo Admin
        $violationReason = detectReviewPolicyViolation($comment);
        if ($violationReason !== null) {
            $actorName = (string)($sessionUser['fullName'] ?? ('User #' . $reviewerID));
            $actorUname = (string)($sessionUser['username'] ?? ('u' . $reviewerID));
            writeAuditLog(
                $pdo,
                $reviewerID,
                'REVIEW_POLICY_VIOLATION',
                "Chặn đánh giá vi phạm ({$violationReason}) của @{$actorUname} tại khu trọ #{$motelID}: \"{$comment}\""
            );
            notifyAllAdmins(
                $pdo,
                "Cảnh báo bình luận vi phạm từ @{$actorUname}",
                "Tài khoản #{$reviewerID} ({$actorName}) vừa cố đăng đánh giá vi phạm ({$violationReason}) tại Khu trọ #{$motelID}: \"{$comment}\". Bạn có thể kiểm tra tại mục Lưu vết / Quản lý tài khoản để xử lý."
            );
            jsonResponse([
                'success' => false,
                'message' => "Nội dung đánh giá {$violationReason}. Hệ thống đã tự động chặn và gửi cảnh báo tới Quản trị viên!",
            ], 422);
        }

        // Kiểm tra khu trọ tồn tại và đã được duyệt
        $stmtMotel = $pdo->prepare("SELECT `motelID`, `landlordID`, `motelName` FROM `motel` WHERE `motelID` = ? AND `approvalStatus` = 'approved' LIMIT 1");
        $stmtMotel->execute([$motelID]);
        $motel = $stmtMotel->fetch();
        if (!$motel) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ hoặc khu trọ chưa được duyệt công khai.'], 404);
        }

        // Kiểm tra xem người dùng này đã đánh giá khu trọ này chưa (1 người / 1 đánh giá cho mỗi khu trọ -> cập nhật lại nếu gửi tiếp)
        $stmtExisting = $pdo->prepare('SELECT `reviewID` FROM `review` WHERE `reviewerID` = ? AND `motelID` = ? LIMIT 1');
        $stmtExisting->execute([$reviewerID, $motelID]);
        $existing = $stmtExisting->fetch();

        $isUpdated = false;
        if ($existing) {
            $stmtUpd = $pdo->prepare('
                UPDATE `review`
                SET `rating` = ?, `comment` = ?, `createdAt` = NOW()
                WHERE `reviewID` = ?
            ');
            $stmtUpd->execute([$rating, $comment, (int)$existing['reviewID']]);
            $savedReviewID = (int)$existing['reviewID'];
            $isUpdated = true;
        } else {
            $stmtIns = $pdo->prepare('
                INSERT INTO `review` (`reviewerID`, `motelID`, `targetUserID`, `rating`, `comment`, `createdAt`)
                VALUES (?, ?, ?, ?, ?, NOW())
            ');
            $stmtIns->execute([$reviewerID, $motelID, (int)$motel['landlordID'], $rating, $comment]);
            $savedReviewID = (int)$pdo->lastInsertId();
        }

        // Gửi thông báo cho Chủ trọ nếu người đánh giá không phải chính Chủ trọ đó
        if ((int)$motel['landlordID'] !== $reviewerID) {
            $reviewerName = $sessionUser['fullName'] ?? 'Người thuê';
            $stmtNotif = $pdo->prepare('
                INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
                VALUES (?, ?, ?, 0, NOW())
            ');
            $stmtNotif->execute([
                (int)$motel['landlordID'],
                "Đánh giá {$rating}★ mới tại \"{$motel['motelName']}\"",
                "{$reviewerName} vừa đánh giá {$rating}/5 sao: \"{$comment}\""
            ]);
        }

        $commentSnippet = mb_strlen($comment, 'UTF-8') > 160 ? (mb_substr($comment, 0, 160, 'UTF-8') . '...') : $comment;

        writeAuditLog(
            $pdo,
            $reviewerID,
            $isUpdated ? 'UPDATE_MOTEL_REVIEW' : 'CREATE_MOTEL_REVIEW',
            ($isUpdated ? 'Cập nhật' : 'Gửi') . " đánh giá #{$savedReviewID} ({$rating}★) tại khu trọ #{$motelID} ({$motel['motelName']}) — Nội dung: \"{$commentSnippet}\""
        );

        // Trả về danh sách đánh giá mới nhất & số sao trung bình
        $stmtList = $pdo->prepare("
            SELECT rv.`reviewID`, rv.`reviewerID`, rv.`rating`, rv.`comment`, rv.`landlordReply`, rv.`repliedAt`, rv.`createdAt`, u.`fullName` AS `reviewerName`
            FROM `review` rv
            LEFT JOIN `user` u ON rv.`reviewerID` = u.`userID`
            WHERE rv.`motelID` = ?
            ORDER BY rv.`createdAt` DESC, rv.`reviewID` DESC
        ");
        $stmtList->execute([$motelID]);
        $reviews = $stmtList->fetchAll();

        $avgRating = null;
        if (!empty($reviews)) {
            $sum = 0;
            foreach ($reviews as $rv) {
                $sum += (int)$rv['rating'];
            }
            $avgRating = round($sum / count($reviews), 1);
        }

        jsonResponse([
            'success'     => true,
            'message'     => $isUpdated
                ? 'Đã cập nhật đánh giá của bạn thành công!'
                : 'Cảm ơn bạn đã gửi đánh giá cho khu trọ!',
            'reviews'     => $reviews,
            'avgRating'   => $avgRating,
            'reviewCount' => count($reviews),
        ]);
        break;

    /* ==========================================================================
       2. ĐÁNH GIÁ 2 CHIỀU TRÊN HỢP ĐỒNG: CHỦ TRỌ ↔ NGƯỜI THUÊ (`motelID = NULL`)
       ========================================================================== */
    case 'submit_user_review':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $reviewerRow = requireLoggedInUser($pdo, 'Vui lòng đăng nhập để thực hiện đánh giá!');
        $reviewerID = (int)$reviewerRow['userID'];
        enforceRateLimit("user_review_{$reviewerID}", 6, 300, 'Gửi đánh giá 2 chiều', $pdo, $reviewerID);

        $contractID = (int)getReviewParam('contractID', $jsonBody, 0);
        $rating = (int)getReviewParam('rating', $jsonBody, 0);
        $comment = (string)getReviewParam('comment', $jsonBody, '');

        if ($contractID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã hợp đồng hợp lệ.'], 422);
        }
        if ($rating < 1 || $rating > 5) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn số sao từ 1 đến 5 sao!'], 422);
        }
        if (mb_strlen($comment, 'UTF-8') < 3) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập nhận xét tối thiểu 3 ký tự!'], 422);
        }

        $violationReason = detectReviewPolicyViolation($comment);
        if ($violationReason !== null) {
            $actorName = (string)($sessionUser['fullName'] ?? ('User #' . $reviewerID));
            $actorUname = (string)($sessionUser['username'] ?? ('u' . $reviewerID));
            writeAuditLog(
                $pdo,
                $reviewerID,
                'REVIEW_POLICY_VIOLATION',
                "Chặn đánh giá 2 chiều vi phạm ({$violationReason}) của @{$actorUname} tại HĐ #{$contractID}: \"{$comment}\""
            );
            notifyAllAdmins(
                $pdo,
                "Cảnh báo đánh giá 2 chiều vi phạm từ @{$actorUname}",
                "Tài khoản #{$reviewerID} ({$actorName}) vừa cố gửi đánh giá vi phạm ({$violationReason}) trên Hợp đồng #{$contractID}: \"{$comment}\"."
            );
            jsonResponse([
                'success' => false,
                'message' => "Nội dung nhận xét {$violationReason}. Hệ thống đã tự động chặn và gửi cảnh báo tới Quản trị viên!",
            ], 422);
        }

        $stmtC = $pdo->prepare("
            SELECT c.`contractID`, c.`landlordID`, c.`tenantID`, c.`status`,
                   r.`roomName`, m.`motelName`,
                   ul.`fullName` AS `landlordName`, ut.`fullName` AS `tenantName`
            FROM `contract` c
            INNER JOIN `room` r ON r.`roomID` = c.`roomID`
            INNER JOIN `motel` m ON m.`motelID` = r.`motelID`
            LEFT JOIN `user` ul ON ul.`userID` = c.`landlordID`
            LEFT JOIN `user` ut ON ut.`userID` = c.`tenantID`
            WHERE c.`contractID` = ?
            LIMIT 1
        ");
        $stmtC->execute([$contractID]);
        $c = $stmtC->fetch();
        if (!$c) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy hợp đồng tương ứng.'], 404);
        }
        if (!in_array((string)$c['status'], ['active', 'terminated', 'ended', 'signed'], true)) {
            jsonResponse(['success' => false, 'message' => 'Chỉ có thể đánh giá đối tác sau khi hợp đồng đã được ký hiệu lực hoặc kết thúc!'], 422);
        }

        $landlordID = (int)$c['landlordID'];
        $tenantID = (int)$c['tenantID'];
        if ($reviewerID === $landlordID) {
            $targetUserID = $tenantID;
            $reviewerRoleLabel = 'Chủ trọ';
            $targetRoleLabel = 'Người thuê';
            $reviewerName = (string)($c['landlordName'] ?? 'Chủ trọ');
            $targetName = (string)($c['tenantName'] ?? 'Người thuê');
        } elseif ($reviewerID === $tenantID) {
            $targetUserID = $landlordID;
            $reviewerRoleLabel = 'Người thuê';
            $targetRoleLabel = 'Chủ trọ';
            $reviewerName = (string)($c['tenantName'] ?? 'Người thuê');
            $targetName = (string)($c['landlordName'] ?? 'Chủ trọ');
        } else {
            jsonResponse(['success' => false, 'message' => 'Bạn không phải là bên tham gia hợp đồng này!'], 403);
        }

        if ($targetUserID === $reviewerID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không thể tự đánh giá chính tài khoản của mình.'], 422);
        }

        // 1 người / 1 đánh giá cá nhân (`motelID IS NULL`) cho mỗi đối tác -> cập nhật nếu đã từng đánh giá
        $stmtEx = $pdo->prepare('
            SELECT `reviewID` FROM `review`
            WHERE `reviewerID` = ? AND `targetUserID` = ? AND `motelID` IS NULL
            LIMIT 1
        ');
        $stmtEx->execute([$reviewerID, $targetUserID]);
        $ex = $stmtEx->fetch();

        $isUpdated = false;
        if ($ex) {
            $pdo->prepare('UPDATE `review` SET `rating` = ?, `comment` = ?, `createdAt` = NOW() WHERE `reviewID` = ?')
                ->execute([$rating, $comment, (int)$ex['reviewID']]);
            $savedUserReviewID = (int)$ex['reviewID'];
            $isUpdated = true;
        } else {
            $pdo->prepare('
                INSERT INTO `review` (`reviewerID`, `motelID`, `targetUserID`, `rating`, `comment`, `createdAt`)
                VALUES (?, NULL, ?, ?, ?, NOW())
            ')->execute([$reviewerID, $targetUserID, $rating, $comment]);
            $savedUserReviewID = (int)$pdo->lastInsertId();
        }

        // Thông báo cho người được đánh giá
        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            $targetUserID,
            "{$reviewerRoleLabel} {$reviewerName} vừa đánh giá bạn {$rating}★",
            "Từ Hợp đồng #{$contractID} ({$c['roomName']} - {$c['motelName']}): \"{$comment}\""
        ]);

        $commentSnippet2 = mb_strlen($comment, 'UTF-8') > 160 ? (mb_substr($comment, 0, 160, 'UTF-8') . '...') : $comment;

        writeAuditLog(
            $pdo,
            $reviewerID,
            $isUpdated ? 'UPDATE_USER_REVIEW' : 'SUBMIT_USER_REVIEW',
            "{$reviewerRoleLabel} #{$reviewerID} " . ($isUpdated ? 'cập nhật' : 'gửi') . " đánh giá #{$savedUserReviewID} ({$rating}★) cho {$targetRoleLabel} #{$targetUserID} ({$targetName}) qua HĐ #{$contractID} — Nội dung: \"{$commentSnippet2}\""
        );

        // Tính lại điểm uy tín mới nhất của đối tác (`motelID IS NULL`)
        $stmtStat = $pdo->prepare('
            SELECT ROUND(AVG(`rating`), 1) AS `avgRating`, COUNT(*) AS `reviewCount`
            FROM `review`
            WHERE `targetUserID` = ? AND `motelID` IS NULL
        ');
        $stmtStat->execute([$targetUserID]);
        $stRow = $stmtStat->fetch();

        jsonResponse([
            'success'    => true,
            'message'    => $isUpdated
                ? "Đã cập nhật đánh giá {$rating}★ cho {$targetRoleLabel} {$targetName}!"
                : "Đã gửi đánh giá {$rating}★ cho {$targetRoleLabel} {$targetName} thành công!",
            'reputation' => [
                'avgRating'   => $stRow && $stRow['avgRating'] !== null ? (float)$stRow['avgRating'] : null,
                'reviewCount' => $stRow ? (int)$stRow['reviewCount'] : 0,
            ],
        ]);
        break;

    /* ==========================================================================
       3. LẤY ĐIỂM UY TÍN & NHẬN XÉT CÁ NHÂN CỦA 1 NGƯỜI DÙNG (`user_reputation`)
       ========================================================================== */
    case 'user_reputation':
        $targetUserID = (int)getReviewParam('targetUserID', $jsonBody, 0);
        if ($targetUserID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã người dùng.'], 422);
        }

        $stmtList = $pdo->prepare("
            SELECT rv.`reviewID`, rv.`reviewerID`, rv.`rating`, rv.`comment`,
                   DATE_FORMAT(rv.`createdAt`, '%d/%m/%Y %H:%i') AS `createdAt`,
                   u.`fullName` AS `reviewerName`, u.`roleID` AS `reviewerRoleID`
            FROM `review` rv
            LEFT JOIN `user` u ON u.`userID` = rv.`reviewerID`
            WHERE rv.`targetUserID` = ? AND rv.`motelID` IS NULL
            ORDER BY rv.`createdAt` DESC, rv.`reviewID` DESC
            LIMIT 30
        ");
        $stmtList->execute([$targetUserID]);
        $list = $stmtList->fetchAll();

        $avg = null;
        if (!empty($list)) {
            $sum = 0;
            foreach ($list as $item) {
                $sum += (int)$item['rating'];
            }
            $avg = round($sum / count($list), 1);
        }

        jsonResponse([
            'success'     => true,
            'avgRating'   => $avg,
            'reviewCount' => count($list),
            'reviews'     => $list,
        ]);
        break;

    /* ==========================================================================
       4. BÁO CÁO VI PHẠM KHU TRỌ HOẶC BÌNH LUẬN/ĐÁNH GIÁ (KHÔNG TẠO BẢNG MỚI — LƯU AUDITLOG + THÔNG BÁO ADMIN)
       ========================================================================== */
    case 'report_content':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $reporterRow = requireLoggedInUser($pdo, 'Vui lòng đăng nhập tài khoản để gửi báo cáo vi phạm!');
        $reporterID = (int)$reporterRow['userID'];

        $targetType = (string)getReviewParam('targetType', $jsonBody, '');
        $targetID = (int)getReviewParam('targetID', $jsonBody, 0);
        $reason = (string)getReviewParam('reason', $jsonBody, '');
        $details = (string)getReviewParam('details', $jsonBody, '');

        if (!in_array($targetType, ['motel', 'review'], true) || $targetID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Đối tượng báo cáo không hợp lệ.'], 422);
        }
        if ($reason === '') {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn lý do báo cáo vi phạm!'], 422);
        }

        // Chống spam báo cáo (tối đa 5 lần / 5 phút và không báo cáo trùng cùng 1 mục trong 1 giờ)
        enforceRateLimit("report_user_{$reporterID}", 5, 300, 'Gửi báo cáo vi phạm', $pdo, $reporterID);
        enforceRateLimit("report_dup_{$reporterID}_{$targetType}_{$targetID}", 1, 3600, 'Báo cáo trùng cùng một nội dung', $pdo, $reporterID);

        $stmtRep = $pdo->prepare('SELECT `userID`, `username`, `fullName` FROM `user` WHERE `userID` = ? LIMIT 1');
        $stmtRep->execute([$reporterID]);
        $reporter = $stmtRep->fetch();
        $repName = (string)($reporter['fullName'] ?? 'Người dùng');
        $repUname = (string)($reporter['username'] ?? ('u' . $reporterID));
        $extraNote = $details !== '' ? " | Ghi chú: \"{$details}\"" : '';

        if ($targetType === 'motel') {
            $stmtM = $pdo->prepare('
                SELECT m.`motelID`, m.`motelName`, m.`landlordID`, u.`fullName` AS `landlordName`, u.`username` AS `landlordUsername`
                FROM `motel` m
                LEFT JOIN `user` u ON u.`userID` = m.`landlordID`
                WHERE m.`motelID` = ?
                LIMIT 1
            ');
            $stmtM->execute([$targetID]);
            $m = $stmtM->fetch();
            if (!$m) {
                jsonResponse(['success' => false, 'message' => 'Không tìm thấy khu trọ cần báo cáo.'], 404);
            }

            writeAuditLog(
                $pdo,
                $reporterID,
                'REPORT_MOTEL',
                "Báo cáo khu trọ #{$targetID} ({$m['motelName']} — Chủ trọ @{$m['landlordUsername']}) bởi @{$repUname} | Lý do: {$reason}{$extraNote}"
            );
            notifyAllAdmins(
                $pdo,
                "🚩 Báo cáo vi phạm Khu trọ #{$targetID} ({$m['motelName']})",
                "Người dùng {$repName} (@{$repUname}) vừa báo cáo khu trọ \"{$m['motelName']}\" (Chủ trọ: {$m['landlordName']}). Lý do: {$reason}{$extraNote}. Vui lòng kiểm tra tại mục Duyệt trọ / Lưu vết hệ thống!"
            );

            jsonResponse([
                'success' => true,
                'message' => 'Đã gửi báo cáo vi phạm khu trọ tới Quản trị viên SecondHome. Cảm ơn bạn đã góp phần bảo vệ cộng đồng!',
            ]);
        }

        // targetType === 'review'
        $stmtRv = $pdo->prepare('
            SELECT rv.`reviewID`, rv.`reviewerID`, rv.`motelID`, rv.`rating`, rv.`comment`,
                   u.`fullName` AS `authorName`, u.`username` AS `authorUsername`,
                   m.`motelName`
            FROM `review` rv
            LEFT JOIN `user` u ON u.`userID` = rv.`reviewerID`
            LEFT JOIN `motel` m ON m.`motelID` = rv.`motelID`
            WHERE rv.`reviewID` = ?
            LIMIT 1
        ');
        $stmtRv->execute([$targetID]);
        $rv = $stmtRv->fetch();
        if (!$rv) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy bình luận / đánh giá cần báo cáo.'], 404);
        }
        if ((int)$rv['reviewerID'] === $reporterID) {
            jsonResponse(['success' => false, 'message' => 'Bạn không thể tự báo cáo đánh giá của chính mình.'], 422);
        }

        $motelCtx = !empty($rv['motelName']) ? "tại \"{$rv['motelName']}\"" : 'trên hợp đồng';
        writeAuditLog(
            $pdo,
            $reporterID,
            'REPORT_REVIEW',
            "Báo cáo đánh giá #{$targetID} của @{$rv['authorUsername']} ({$motelCtx}: \"{$rv['comment']}\") bởi @{$repUname} | Lý do: {$reason}{$extraNote}"
        );
        notifyAllAdmins(
            $pdo,
            "🚩 Báo cáo bình luận vi phạm #{$targetID} (@{$rv['authorUsername']})",
            "Người dùng {$repName} (@{$repUname}) vừa báo cáo đánh giá {$rv['rating']}★ của {$rv['authorName']} (@{$rv['authorUsername']}) {$motelCtx}: \"{$rv['comment']}\". Lý do: {$reason}{$extraNote}. Vào Quản lý tài khoản / Lưu vết để xử lý!"
        );

        jsonResponse([
            'success' => true,
            'message' => 'Đã gửi báo cáo bình luận vi phạm tới Quản trị viên. Cảm ơn bạn đã phản hồi!',
        ]);
        break;

    /* ==========================================================================
       5. ADMIN GỠ BỎ BÌNH LUẬN / ĐÁNH GIÁ VI PHẠM (`admin_delete_review`)
       ========================================================================== */
    case 'admin_delete_review':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $adminRow = requireAdminSession($pdo);
        $adminID = (int)$adminRow['userID'];

        $reviewID = (int)getReviewParam('reviewID', $jsonBody, 0);
        if ($reviewID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã bình luận cần gỡ bỏ.'], 422);
        }

        $stmtRv = $pdo->prepare('
            SELECT rv.*, u.`fullName` AS `authorName`, u.`username` AS `authorUsername`
            FROM `review` rv
            LEFT JOIN `user` u ON u.`userID` = rv.`reviewerID`
            WHERE rv.`reviewID` = ?
            LIMIT 1
        ');
        $stmtRv->execute([$reviewID]);
        $rv = $stmtRv->fetch();
        if (!$rv) {
            jsonResponse(['success' => false, 'message' => "Bình luận #{$reviewID} đã được gỡ bỏ trước đó hoặc không còn tồn tại."], 404);
        }

        $pdo->prepare('DELETE FROM `review` WHERE `reviewID` = ?')->execute([$reviewID]);

        $pdo->prepare('
            INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
            VALUES (?, ?, ?, 0, NOW())
        ')->execute([
            (int)$rv['reviewerID'],
            "Đánh giá #{$reviewID} của bạn đã bị Quản trị viên gỡ bỏ",
            "Bình luận \"{$rv['comment']}\" của bạn đã bị gỡ bỏ do vi phạm tiêu chuẩn cộng đồng SecondHome. Vui lòng tuân thủ quy định để tránh bị khóa tài khoản."
        ]);

        writeAuditLog(
            $pdo,
            $adminID,
            'ADMIN_DELETE_REVIEW',
            "Quản trị viên gỡ bỏ bình luận vi phạm #{$reviewID} của @{$rv['authorUsername']} (Nội dung cũ: \"{$rv['comment']}\")"
        );

        jsonResponse([
            'success' => true,
            'message' => "Đã gỡ bỏ bình luận vi phạm #{$reviewID} của @{$rv['authorUsername']} và gửi thông báo nhắc nhở!",
        ]);
        break;

    /* ==========================================================================
       6. CHỦ TRỌ PHẢN HỒI ĐÁNH GIÁ CỦA NGƯỜI THUÊ (KIỂU CH PLAY / GOOGLE MAPS)
       ========================================================================== */
    case 'reply_motel_review':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actorRow = requireLoggedInUser($pdo, 'Vui lòng đăng nhập để phản hồi đánh giá!');
        $actorID = (int)$actorRow['userID'];
        enforceRateLimit("reply_review_{$actorID}", 10, 300, 'Phản hồi đánh giá khu trọ', $pdo, $actorID);

        $reviewID = (int)getReviewParam('reviewID', $jsonBody, 0);
        $replyText = (string)getReviewParam('reply', $jsonBody, '');
        if ($reviewID <= 0) {
            jsonResponse(['success' => false, 'message' => 'Thiếu mã đánh giá cần phản hồi.'], 422);
        }
        if (mb_strlen($replyText, 'UTF-8') < 2) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng nhập nội dung phản hồi (tối thiểu 2 ký tự)!'], 422);
        }

        $violationReason = detectReviewPolicyViolation($replyText);
        if ($violationReason !== null) {
            jsonResponse([
                'success' => false,
                'message' => "Nội dung phản hồi {$violationReason}. Vui lòng chỉnh sửa lịch sự hơn!",
            ], 422);
        }

        $stmtActor = $pdo->prepare('SELECT `userID`, `roleID`, `fullName`, `username` FROM `user` WHERE `userID` = ? LIMIT 1');
        $stmtActor->execute([$actorID]);
        $actorRow = $stmtActor->fetch();
        if (!$actorRow) {
            jsonResponse(['success' => false, 'message' => 'Tài khoản không tồn tại.'], 401);
        }

        $stmtRv = $pdo->prepare('
            SELECT rv.*, m.`landlordID`, m.`motelName`
            FROM `review` rv
            INNER JOIN `motel` m ON m.`motelID` = rv.`motelID`
            WHERE rv.`reviewID` = ? AND rv.`motelID` IS NOT NULL
            LIMIT 1
        ');
        $stmtRv->execute([$reviewID]);
        $rv = $stmtRv->fetch();
        if (!$rv) {
            jsonResponse(['success' => false, 'message' => 'Không tìm thấy đánh giá khu trọ tương ứng.'], 404);
        }

        $isAdmin = ((int)$actorRow['roleID'] === 1);
        if (!$isAdmin && (int)$rv['landlordID'] !== $actorID) {
            jsonResponse(['success' => false, 'message' => 'Chỉ Chủ trọ sở hữu khu trọ này mới có quyền phản hồi đánh giá!'], 403);
        }

        $pdo->prepare('UPDATE `review` SET `landlordReply` = ?, `repliedAt` = NOW() WHERE `reviewID` = ?')
            ->execute([$replyText, $reviewID]);

        if ((int)$rv['reviewerID'] !== $actorID) {
            $pdo->prepare('
                INSERT INTO `notification` (`recipientID`, `title`, `content`, `isRead`, `createdAt`)
                VALUES (?, ?, ?, 0, NOW())
            ')->execute([
                (int)$rv['reviewerID'],
                "Chủ trọ vừa phản hồi đánh giá của bạn tại \"{$rv['motelName']}\"",
                "{$actorRow['fullName']} phản hồi: \"{$replyText}\""
            ]);
        }

        $replySnippet = mb_strlen($replyText, 'UTF-8') > 140 ? (mb_substr($replyText, 0, 140, 'UTF-8') . '...') : $replyText;
        writeAuditLog(
            $pdo,
            $actorID,
            'REPLY_MOTEL_REVIEW',
            "Chủ trọ #{$actorID} phản hồi đánh giá #{$reviewID} tại \"{$rv['motelName']}\" — Nội dung: \"{$replySnippet}\""
        );

        $motelID = (int)$rv['motelID'];
        $stmtList = $pdo->prepare("
            SELECT rv.`reviewID`, rv.`reviewerID`, rv.`rating`, rv.`comment`, rv.`landlordReply`, rv.`repliedAt`, rv.`createdAt`, u.`fullName` AS `reviewerName`
            FROM `review` rv
            LEFT JOIN `user` u ON rv.`reviewerID` = u.`userID`
            WHERE rv.`motelID` = ?
            ORDER BY rv.`createdAt` DESC, rv.`reviewID` DESC
        ");
        $stmtList->execute([$motelID]);
        $reviews = $stmtList->fetchAll();

        $avgRating = null;
        if (!empty($reviews)) {
            $sum = 0;
            foreach ($reviews as $item) {
                $sum += (int)$item['rating'];
            }
            $avgRating = round($sum / count($reviews), 1);
        }

        jsonResponse([
            'success'     => true,
            'message'     => 'Đã gửi phản hồi của Chủ trọ thành công!',
            'reviews'     => $reviews,
            'avgRating'   => $avgRating,
            'reviewCount' => count($reviews),
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động API đánh giá không được hỗ trợ.'], 400);
}
