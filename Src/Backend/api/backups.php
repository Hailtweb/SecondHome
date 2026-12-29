<?php
/**
 * SecondHome - Admin Database Backup & Restore API (`.sql`)
 * File: Src/Backend/api/backups.php
 * Hỗ trợ:
 * - `list`: Xem lịch sử các bản sao lưu thực tế trong `Data/backups/` & cấu hình lịch trình tự động
 * - `create_manual`: Kết xuất thực tế toàn bộ 12 bảng CSDL `secondhomenew` thành tệp `.sql`
 * - `preview`: Đọc nội dung mã SQL của tệp sao lưu trên máy chủ
 * - `download`: Tải tệp `.sql` về máy tính Quản trị viên
 * - `save_schedule`: Lưu cấu hình lịch sao lưu tự động định kỳ (`Data/backup_schedule.json`)
 * - `restore_server`: Khôi phục trực tiếp CSDL từ bản sao lưu trên máy chủ
 * - `restore_upload`: Khôi phục CSDL từ tệp `.sql` tải lên từ máy tính
 * - `delete`: Xóa bản sao lưu cũ trên máy chủ
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auto_backup_runner.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

$pdo = getDbConnection();
requireAdminSession($pdo);
$action = $_GET['action'] ?? ($_POST['action'] ?? 'list');

$rawBody = file_get_contents('php://input');
$jsonBody = [];
if (!empty($rawBody)) {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

function getBackupParam(string $key, array $jsonBody, $default = '')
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

function getCurrentAdminId(array $jsonBody): ?int
{
    if (!empty($_SESSION['user']['userID'])) {
        return (int)$_SESSION['user']['userID'];
    }
    $uid = (int)getBackupParam('userID', $jsonBody, 0);
    return $uid > 0 ? $uid : 1;
}

function resolveSafeBackupPath(string $rawFileName): string
{
    $cleanName = basename($rawFileName);
    if ($cleanName === '' || strtolower(pathinfo($cleanName, PATHINFO_EXTENSION)) !== 'sql') {
        jsonResponse(['success' => false, 'message' => 'Tên tệp sao lưu .sql không hợp lệ.'], 422);
    }
    $fullPath = getBackupsStorageDir() . '/' . $cleanName;
    if (!is_file($fullPath)) {
        jsonResponse(['success' => false, 'message' => 'Không tìm thấy tệp sao lưu trên máy chủ.'], 404);
    }
    return $fullPath;
}

switch ($action) {

    /* ==========================================================================
       1. LẤY TRẠNG THÁI CSDL, CẤU HÌNH LỊCH TỰ ĐỘNG & DANH SÁCH FILE .SQL (`list`)
       ========================================================================== */
    case 'list':
        $autoCreatedNow = checkAndRunScheduledAutoBackup($pdo);
        $schedule = getBackupScheduleConfig();
        $backups = listServerBackupFiles();

        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $pendingMotels = (int)$pdo->query("SELECT COUNT(*) FROM `motel` WHERE `approvalStatus` = 'pending'")->fetchColumn();

        jsonResponse([
            'success'        => true,
            'tableCount'     => count($tables),
            'pendingMotels'  => $pendingMotels,
            'schedule'       => $schedule,
            'autoCreatedNow' => $autoCreatedNow,
            'backups'        => $backups,
        ]);
        break;

    /* ==========================================================================
       2. TẠO BẢN SAO LƯU THỦ CÔNG TỨC THỜI (`create_manual`)
       ========================================================================== */
    case 'create_manual':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        try {
            $actorID = getCurrentAdminId($jsonBody);
            $meta = generateFullDatabaseSqlDump($pdo, 'manual');

            writeAuditLog(
                $pdo,
                $actorID,
                'CREATE_MANUAL_BACKUP_SQL',
                "Quản trị viên tạo bản sao lưu CSDL thủ công: {$meta['fileName']} (Mã #{$meta['backupID']}, {$meta['sizeText']}, {$meta['rowCount']} bản ghi)."
            );

            jsonResponse([
                'success' => true,
                'backup'  => $meta,
                'backups' => listServerBackupFiles(),
                'message' => "Đã kết xuất thành công CSDL secondhomenew ra tệp \"{$meta['fileName']}\" ({$meta['sizeText']})!",
            ]);
        } catch (Throwable $e) {
            jsonResponse(['success' => false, 'message' => 'Không thể tạo bản sao lưu: ' . $e->getMessage()], 500);
        }
        break;

    /* ==========================================================================
       3. XEM TRƯỚC NỘI DUNG MÃ NGUỒN FILE .SQL (`preview`)
       ========================================================================== */
    case 'preview':
        $fileName = (string)getBackupParam('fileName', $jsonBody, '');
        $fullPath = resolveSafeBackupPath($fileName);
        $meta = buildBackupFileMeta($fullPath);
        $content = (string)@file_get_contents($fullPath);

        // Giới hạn hiển thị preview mượt trên trình duyệt nếu file rất lớn (> 250 KB)
        $maxPreviewBytes = 256 * 1024;
        $truncated = false;
        if (strlen($content) > $maxPreviewBytes) {
            $content = substr($content, 0, $maxPreviewBytes) . "\n\n-- [... Nội dung hiển thị xem trước được rút gọn ở mức 256 KB. Hãy nhấn 'Tải Tệp .SQL' để tải trọn bộ ...]";
            $truncated = true;
        }

        jsonResponse([
            'success'    => true,
            'backup'     => $meta,
            'sqlContent' => $content,
            'truncated'  => $truncated,
        ]);
        break;

    /* ==========================================================================
       4. TẢI TỆP .SQL VỀ MÁY TÍNH QUẢN TRỊ VIÊN (`download`)
       ========================================================================== */
    case 'download':
        $fileName = (string)getBackupParam('fileName', $jsonBody, '');
        $fullPath = resolveSafeBackupPath($fileName);
        $cleanName = basename($fullPath);
        $actorID = getCurrentAdminId($jsonBody);

        writeAuditLog(
            $pdo,
            $actorID,
            'DOWNLOAD_BACKUP_SQL',
            "Quản trị viên tải tệp sao lưu CSDL \"{$cleanName}\" về máy tính."
        );

        header('Content-Description: File Transfer');
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $cleanName . '"');
        header('Content-Length: ' . (int)filesize($fullPath));
        header('Cache-Control: no-store');
        readfile($fullPath);
        exit;

    /* ==========================================================================
       5. LƯU CẤU HÌNH LỊCH TRÌNH SAO LƯU TỰ ĐỘNG (`save_schedule`)
       ========================================================================== */
    case 'save_schedule':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $actorID = getCurrentAdminId($jsonBody);
        $prevCfg = getBackupScheduleConfig();

        $enabled = filter_var(getBackupParam('enabled', $jsonBody, true), FILTER_VALIDATE_BOOLEAN);
        $frequency = (string)getBackupParam('frequency', $jsonBody, $prevCfg['frequency']);
        $time = (string)getBackupParam('time', $jsonBody, $prevCfg['time']);
        $retentionCopies = (int)getBackupParam('retentionCopies', $jsonBody, $prevCfg['retentionCopies']);

        $saved = saveBackupScheduleConfig([
            'enabled'         => $enabled,
            'frequency'       => $frequency,
            'time'            => $time,
            'retentionCopies' => $retentionCopies,
        ]);

        $nowTime = date('H:i');
        [$slotKey, $isRightDay] = computeAutoBackupSlotKey((string)$saved['frequency'], (string)$saved['time']);

        if ($saved['enabled']) {
            if ($saved['time'] > $nowTime || !$isRightDay) {
                // Giờ hẹn còn ở phía trước trong ngày (VD: đang 12:35 hẹn 12:37) -> Xóa khóa để đúng giờ hẹn sẽ tự động chạy!
                saveBackupScheduleConfig(['lastAutoPeriodKey' => '']);
            } elseif ($saved['time'] === $nowTime && $isRightDay) {
                // Đặt đúng phút hiện tại -> Cho phép chạy tự động ngay lập tức!
                saveBackupScheduleConfig(['lastAutoPeriodKey' => '']);
            } else {
                // Giờ hẹn đã qua trong ngày hôm nay (VD: đang 12:35 đặt 00:00 sáng) -> Đánh dấu kỳ hôm nay đã qua để chờ chu kỳ kế tiếp
                saveBackupScheduleConfig(['lastAutoPeriodKey' => $slotKey]);
            }
        }

        enforceBackupRetention((int)$saved['retentionCopies']);
        $autoCreated = $saved['enabled'] ? checkAndRunScheduledAutoBackup($pdo) : null;

        $stateLabel = $saved['enabled'] ? 'ĐANG BẬT' : 'TẠM TẮT';
        writeAuditLog(
            $pdo,
            $actorID,
            'UPDATE_BACKUP_SCHEDULE',
            "Cập nhật lịch trình sao lưu CSDL tự động: Trạng thái = {$stateLabel}, Chu kỳ = {$saved['frequency']}, Giờ thực thi = {$saved['time']}, Giữ tối đa = {$saved['retentionCopies']} bản."
        );

        if (!$saved['enabled']) {
            $msg = 'Đã tạm tắt chế độ sao lưu tự động định kỳ.';
        } elseif ($autoCreated !== null) {
            $msg = "Đã lưu lịch và tự động xuất ngay tệp \"{$autoCreated['fileName']}\" vào thư mục Data/backups/!";
        } elseif ($saved['time'] > $nowTime && $isRightDay) {
            $msg = "Đã lưu lịch ({$saved['frequency']} lúc {$saved['time']})! Đúng {$saved['time']} hôm nay hệ thống sẽ tự động xuất tệp .SQL vào Data/backups/.";
        } else {
            $msg = "Đã lưu lịch sao lưu tự động ({$saved['frequency']} lúc {$saved['time']}, giữ tối đa {$saved['retentionCopies']} bản)!";
        }

        jsonResponse([
            'success'        => true,
            'serverTime'     => $nowTime,
            'schedule'       => getBackupScheduleConfig(),
            'autoCreatedNow' => $autoCreated,
            'backups'        => listServerBackupFiles(),
            'message'        => $msg,
        ]);
        break;

    /* ==========================================================================
       6. KHÔI PHỤC CSDL TRỰC TIẾP TỪ BẢN SAO LƯU TRÊN MÁY CHỦ (`restore_server`)
       ========================================================================== */
    case 'restore_server':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $fileName = (string)getBackupParam('fileName', $jsonBody, '');
        $fullPath = resolveSafeBackupPath($fileName);
        $cleanName = basename($fullPath);
        $actorID = getCurrentAdminId($jsonBody);

        try {
            $sqlContent = (string)file_get_contents($fullPath);
            $executedCount = restoreDatabaseFromSqlString($pdo, $sqlContent);

            writeAuditLog(
                $pdo,
                $actorID,
                'RESTORE_DATABASE_SQL',
                "Khôi phục (Restore) thành công CSDL secondhomenew từ bản sao lưu máy chủ \"{$cleanName}\" ({$executedCount} câu lệnh SQL đã thực thi)."
            );

            jsonResponse([
                'success'       => true,
                'executedCount' => $executedCount,
                'message'       => "Đã khôi phục (Restore) thành công CSDL secondhomenew từ tệp \"{$cleanName}\" ({$executedCount} lệnh SQL)!",
            ]);
        } catch (Throwable $e) {
            jsonResponse([
                'success' => false,
                'message' => 'Khôi phục dữ liệu thất bại: ' . $e->getMessage(),
            ], 500);
        }
        break;

    /* ==========================================================================
       7. KHÔI PHỤC CSDL TỪ TỆP .SQL TẢI LÊN TỪ MÁY TÍNH (`restore_upload`)
       ========================================================================== */
    case 'restore_upload':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        if (empty($_FILES['sqlFile']) || ($_FILES['sqlFile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            jsonResponse(['success' => false, 'message' => 'Vui lòng chọn một tệp .SQL hợp lệ từ máy tính để phục hồi!'], 422);
        }

        $origName = (string)$_FILES['sqlFile']['name'];
        if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'sql') {
            jsonResponse(['success' => false, 'message' => 'Chỉ chấp nhận tệp định dạng .sql!'], 422);
        }

        $tmpPath = (string)$_FILES['sqlFile']['tmp_name'];
        $actorID = getCurrentAdminId($jsonBody);

        try {
            $sqlContent = (string)file_get_contents($tmpPath);
            $executedCount = restoreDatabaseFromSqlString($pdo, $sqlContent);

            // Lưu lại bản sao của tệp vừa upload phục hồi vào `Data/backups/` để quản lý lịch sử
            $stamp = date('Ymd_His');
            $archivedName = "secondhomenew_upload_{$stamp}.sql";
            @file_put_contents(getBackupsStorageDir() . '/' . $archivedName, $sqlContent);
            $cfg = getBackupScheduleConfig();
            enforceBackupRetention((int)($cfg['retentionCopies'] ?? 14));

            writeAuditLog(
                $pdo,
                $actorID,
                'RESTORE_DATABASE_UPLOAD_SQL',
                "Khôi phục (Restore) thành công CSDL secondhomenew từ tệp tải lên \"{$origName}\" (lưu trữ: {$archivedName}, {$executedCount} câu lệnh SQL)."
            );

            jsonResponse([
                'success'       => true,
                'executedCount' => $executedCount,
                'backups'       => listServerBackupFiles(),
                'message'       => "Đã khôi phục thành công CSDL từ tệp \"{$origName}\" ({$executedCount} lệnh SQL)!",
            ]);
        } catch (Throwable $e) {
            jsonResponse([
                'success' => false,
                'message' => 'Khôi phục từ tệp tải lên thất bại: ' . $e->getMessage(),
            ], 500);
        }
        break;

    /* ==========================================================================
       8. XÓA 1 BẢN SAO LƯU TRÊN MÁY CHỦ (`delete`)
       ========================================================================== */
    case 'delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            jsonResponse(['success' => false, 'message' => 'Phương thức không hợp lệ.'], 405);
        }

        $fileName = (string)getBackupParam('fileName', $jsonBody, '');
        $fullPath = resolveSafeBackupPath($fileName);
        $cleanName = basename($fullPath);
        $actorID = getCurrentAdminId($jsonBody);

        @unlink($fullPath);

        writeAuditLog(
            $pdo,
            $actorID,
            'DELETE_BACKUP_SQL',
            "Quản trị viên đã xóa bản sao lưu \"{$cleanName}\" khỏi thư mục lưu trữ máy chủ."
        );

        jsonResponse([
            'success' => true,
            'backups' => listServerBackupFiles(),
            'message' => "Đã xóa tệp sao lưu \"{$cleanName}\" khỏi máy chủ.",
        ]);
        break;

    default:
        jsonResponse(['success' => false, 'message' => 'Hành động không hợp lệ.'], 400);
}
