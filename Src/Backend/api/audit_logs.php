<?php
/**
 * SecondHome - Admin System Audit Log API (`auditlog`)
 * File: Src/Backend/api/audit_logs.php
 * Truy vấn trực tiếp bảng `auditlog` kết hợp `user` & `role` trong MySQL `secondhomenew`
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/auto_backup_runner.php';

date_default_timezone_set('Asia/Ho_Chi_Minh');

$pdo = getDbConnection();
requireAdminSession($pdo);
checkAndRunScheduledAutoBackup($pdo);

$action = $_GET['action'] ?? 'list';

if ($action !== 'list') {
    jsonResponse(['success' => false, 'message' => 'Hành động không hợp lệ.'], 400);
}

try {
    $pendingMotels = (int)$pdo->query("SELECT COUNT(*) FROM `motel` WHERE `approvalStatus` = 'pending'")->fetchColumn();

    $stmt = $pdo->query("
        SELECT l.`logID`,
               l.`userID`,
               l.`action`,
               l.`ipAddress`,
               l.`changeDetails`,
               l.`timestamp`,
               DATE_FORMAT(l.`timestamp`, '%d/%m/%Y, %H:%i:%s') AS `formattedTime`,
               u.`fullName`,
               u.`username`,
               u.`roleID`,
               r.`roleName`
        FROM `auditlog` l
        LEFT JOIN `user` u ON u.`userID` = l.`userID`
        LEFT JOIN `role` r ON r.`roleID` = u.`roleID`
        ORDER BY l.`logID` DESC
        LIMIT 1000
    ");
    $rows = $stmt->fetchAll();

    $logs = [];
    foreach ($rows as $row) {
        $roleVn = '';
        $rid = (int)($row['roleID'] ?? 0);
        if ($rid === 1) {
            $roleVn = 'Admin';
        } elseif ($rid === 2) {
            $roleVn = 'Chủ trọ';
        } elseif ($rid === 3) {
            $roleVn = 'Người thuê';
        }

        if ($row['userID'] === null) {
            $actorName = 'Hệ thống Tự động (System)';
        } elseif (!empty($row['fullName'])) {
            $actorName = $row['fullName'] . ($roleVn !== '' ? " ({$roleVn})" : '');
        } else {
            $actorName = 'Tài khoản #' . (int)$row['userID'];
        }

        $logs[] = [
            'logID'         => (int)$row['logID'],
            'userID'        => $row['userID'] !== null ? (int)$row['userID'] : null,
            'actorName'     => $actorName,
            'username'      => $row['username'] ?? '',
            'action'        => (string)$row['action'],
            'ipAddress'     => (string)($row['ipAddress'] ?: '127.0.0.1'),
            'changeDetails' => (string)($row['changeDetails'] ?? ''),
            'timestamp'     => (string)($row['formattedTime'] ?: $row['timestamp']),
            'rawTimestamp'  => (string)$row['timestamp'],
        ];
    }

    $totalInDb = (int)$pdo->query("SELECT COUNT(*) FROM `auditlog`")->fetchColumn();

    jsonResponse([
        'success'       => true,
        'totalInDb'     => $totalInDb,
        'pendingMotels' => $pendingMotels,
        'logs'          => $logs,
    ]);
} catch (Throwable $e) {
    jsonResponse([
        'success' => false,
        'message' => 'Lỗi khi tải nhật ký lưu vết hệ thống: ' . $e->getMessage(),
    ], 500);
}
