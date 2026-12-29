<?php
/**
 * SecondHome - SQL Backup, Restore & Scheduled Auto-Backup Engine
 * File: Src/Backend/config/auto_backup_runner.php
 * - Xuất toàn bộ 12 bảng của CSDL `secondhomenew` ra tệp `.sql` chuẩn MariaDB/MySQL lưu tại `Data/backups/`
 * - Tự động thực thi lịch trình sao lưu định kỳ (Hàng ngày / Hàng tuần / Hàng tháng) theo cấu hình `Data/backup_schedule.json`
 * - Tự động dọn các bản cũ vượt quá `retentionCopies`
 * - Thực thi khôi phục (Restore) CSDL an toàn từ tệp `.sql`
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * Danh sách 17 bảng chuẩn của `secondhomenew` theo thứ tự khóa ngoại an toàn
 */
function getSecondHomeTablesOrder(): array
{
    return [
        'role',
        'user',
        'landlord_bank',
        'landlord_payout',
        'amenity',
        'motel',
        'room',
        'room_amenity',
        'media',
        'contract',
        'invoice',
        'payment_transaction',
        'ticket',
        'searchalert',
        'review',
        'notification',
        'auditlog',
    ];
}

/**
 * Thư mục lưu trữ các bản sao lưu `.sql` trên máy chủ (`Data/backups/`)
 */
function getBackupsStorageDir(): string
{
    $dir = dirname(__DIR__, 3) . '/Data/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    // Chặn truy cập HTTP trực tiếp vào thư mục chứa file dump .sql nhạy cảm
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Order deny,allow\nDeny from all\n");
    }
    return $dir;
}

function getBackupScheduleFilePath(): string
{
    return dirname(__DIR__, 3) . '/Data/backup_schedule.json';
}

function getBackupScheduleConfig(): array
{
    $defaults = [
        'enabled'           => true,
        'frequency'         => 'Hàng ngày',
        'time'              => '00:00',
        'retentionCopies'   => 14,
        'lastAutoPeriodKey' => '',
        'lastAutoBackupAt'  => '',
    ];

    $path = getBackupScheduleFilePath();
    if (!is_file($path)) {
        @file_put_contents($path, json_encode($defaults, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        return $defaults;
    }

    $decoded = json_decode((string)@file_get_contents($path), true);
    if (!is_array($decoded)) {
        return $defaults;
    }

    return array_merge($defaults, $decoded);
}

function saveBackupScheduleConfig(array $cfg): array
{
    $merged = array_merge(getBackupScheduleConfig(), $cfg);
    $merged['enabled'] = (bool)$merged['enabled'];
    $merged['retentionCopies'] = max(1, min(100, (int)$merged['retentionCopies']));
    if (preg_match('/^(\d{1,2}):(\d{2})/', trim((string)$merged['time']), $tm)) {
        $h = max(0, min(23, (int)$tm[1]));
        $m = max(0, min(59, (int)$tm[2]));
        $merged['time'] = sprintf('%02d:%02d', $h, $m);
    } else {
        $merged['time'] = '00:00';
    }
    @file_put_contents(
        getBackupScheduleFilePath(),
        json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
    );
    return $merged;
}

/**
 * Tính mã khóa kỳ sao lưu kèm khung giờ hẹn (VD: `DAY-2026-12-03@12:27`)
 */
function computeAutoBackupSlotKey(string $freq, string $targetTime): array
{
    date_default_timezone_set('Asia/Ho_Chi_Minh');
    $targetTime = substr($targetTime, 0, 5);
    $isRightDay = true;

    if (stripos($freq, 'tuần') !== false) {
        $periodKey = 'WEEK-' . date('o-W') . '@' . $targetTime;
        if ((int)date('w') !== 0) {
            $isRightDay = false; // Chủ nhật hàng tuần
        }
    } elseif (stripos($freq, 'tháng') !== false) {
        $periodKey = 'MONTH-' . date('Y-m') . '@' . $targetTime;
        if (date('d') !== '01') {
            $isRightDay = false; // Ngày 01 hàng tháng
        }
    } else {
        $periodKey = 'DAY-' . date('Y-m-d') . '@' . $targetTime;
    }

    return [$periodKey, $isRightDay];
}

function formatSqlFileSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    return number_format(max(0.1, $bytes / 1024), 1) . ' KB';
}

/**
 * Chuyển đổi tên tệp `.sql` trên ổ đĩa thành object metadata chuẩn cho giao diện Admin
 */
function buildBackupFileMeta(string $fullPath): ?array
{
    if (!is_file($fullPath)) {
        return null;
    }
    $fileName = basename($fullPath);
    if (strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'sql') {
        return null;
    }

    $sizeBytes = (int)@filesize($fullPath);
    $mtime = (int)@filemtime($fullPath);

    $backupType = 'manual';
    if (strpos($fileName, '_auto_') !== false) {
        $backupType = 'auto';
    } elseif (strpos($fileName, '_upload_') !== false) {
        $backupType = 'upload';
    }

    // Tạo mã hiển thị ngắn gọn từ dấu thời gian trong tên tệp hoặc mtime
    if (preg_match('/(\d{8}_\d{6})/', $fileName, $m)) {
        $backupID = 'BK-' . str_replace('_', '-', $m[1]);
    } else {
        $backupID = 'BK-' . date('Ymd-His', $mtime ?: time());
    }

    $detectedTables = count(getSecondHomeTablesOrder());
    $headChunk = (string)@file_get_contents($fullPath, false, null, 0, 512);
    if (preg_match('/\((\d+)\s+bảng\)/u', $headChunk, $tm)) {
        $detectedTables = (int)$tm[1];
    }

    return [
        'backupID'   => $backupID,
        'fileName'   => $fileName,
        'createdAt'  => date('d/m/Y, H:i:s', $mtime ?: time()),
        'mtime'      => $mtime,
        'backupType' => $backupType,
        'sizeBytes'  => $sizeBytes,
        'sizeText'   => formatSqlFileSize($sizeBytes) . " ({$detectedTables} bảng)",
        'status'     => 'success',
    ];
}

/**
 * Liệt kê toàn bộ các bản sao lưu `.sql` thực tế trong `Data/backups/` (mới nhất lên đầu)
 */
function listServerBackupFiles(): array
{
    $dir = getBackupsStorageDir();
    $files = glob($dir . '/*.sql') ?: [];
    $items = [];
    foreach ($files as $f) {
        $meta = buildBackupFileMeta($f);
        if ($meta !== null) {
            $items[] = $meta;
        }
    }

    usort($items, static function (array $a, array $b): int {
        return ($b['mtime'] <=> $a['mtime']) ?: strcmp($b['fileName'], $a['fileName']);
    });

    return $items;
}

/**
 * Dọn dẹp các tệp sao lưu cũ nếu vượt quá giới hạn `retentionCopies`
 */
function enforceBackupRetention(int $retentionCopies): void
{
    $retentionCopies = max(1, $retentionCopies);
    $items = listServerBackupFiles();
    if (count($items) <= $retentionCopies) {
        return;
    }

    $dir = getBackupsStorageDir();
    $toDelete = array_slice($items, $retentionCopies);
    foreach ($toDelete as $old) {
        $path = $dir . '/' . basename((string)$old['fileName']);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Kết xuất thực tế toàn bộ cấu trúc & dữ liệu 12 bảng của CSDL `secondhomenew` ra tệp `.sql`
 */
function generateFullDatabaseSqlDump(PDO $pdo, string $backupType = 'manual'): array
{
    date_default_timezone_set('Asia/Ho_Chi_Minh');
    $dir = getBackupsStorageDir();
    $stamp = date('Ymd_His');
    $prefix = $backupType === 'auto' ? 'secondhomenew_auto_' : 'secondhomenew_manual_';
    $fileName = $prefix . $stamp . '.sql';
    $fullPath = $dir . '/' . $fileName;

    // Lấy danh sách bảng thực tế trong CSDL và sắp xếp ưu tiên theo thứ tự khóa ngoại chuẩn
    $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $orderedStandard = getSecondHomeTablesOrder();
    $tablesToDump = [];
    foreach ($orderedStandard as $tb) {
        if (in_array($tb, $existingTables, true)) {
            $tablesToDump[] = $tb;
        }
    }
    foreach ($existingTables as $tb) {
        if (!in_array($tb, $tablesToDump, true)) {
            $tablesToDump[] = $tb;
        }
    }

    $totalRows = 0;
    $createdHuman = date('d/m/Y H:i:s');
    $modeLabel = $backupType === 'auto' ? 'Tự động theo lịch trình (Scheduled Auto Backup)' : 'Sao lưu thủ công bởi Quản trị viên (Manual Backup)';

    $sql = [];
    $sql[] = '-- ============================================================================';
    $sql[] = '-- SecondHome Database Full SQL Backup Dump (MariaDB / MySQL)';
    $sql[] = "-- Tệp sao lưu : {$fileName}";
    $sql[] = "-- Loại sao lưu: {$modeLabel}";
    $sql[] = "-- Thời gian   : {$createdHuman} (GMT+7)";
    $sql[] = '-- Cơ sở dữ liệu: `secondhomenew` (' . count($tablesToDump) . ' bảng)';
    $sql[] = '-- ============================================================================';
    $sql[] = '';
    $sql[] = 'SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";';
    $sql[] = 'SET FOREIGN_KEY_CHECKS = 0;';
    $sql[] = 'SET time_zone = "+07:00";';
    $sql[] = 'SET NAMES utf8mb4;';
    $sql[] = '';

    foreach ($tablesToDump as $table) {
        $safeTable = str_replace('`', '``', (string)$table);
        $createRow = $pdo->query("SHOW CREATE TABLE `{$safeTable}`")->fetch(PDO::FETCH_NUM);
        $createSql = $createRow[1] ?? '';

        $sql[] = '-- ----------------------------------------------------------------------------';
        $sql[] = "-- Cấu trúc & dữ liệu cho bảng `{$safeTable}`";
        $sql[] = '-- ----------------------------------------------------------------------------';
        $sql[] = "DROP TABLE IF EXISTS `{$safeTable}`;";
        if ($createSql !== '') {
            $sql[] = $createSql . ';';
        }
        $sql[] = '';

        $rows = $pdo->query("SELECT * FROM `{$safeTable}`")->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rows)) {
            $totalRows += count($rows);
            $cols = array_keys($rows[0]);
            $colListSql = '`' . implode('`, `', array_map(static fn($c) => str_replace('`', '``', (string)$c), $cols)) . '`';

            // Chia lô 100 dòng mỗi câu lệnh INSERT để khôi phục nhanh và ổn định
            $chunks = array_chunk($rows, 100);
            foreach ($chunks as $chunk) {
                $valueLines = [];
                foreach ($chunk as $r) {
                    $vals = [];
                    foreach ($cols as $col) {
                        $val = $r[$col];
                        if ($val === null) {
                            $vals[] = 'NULL';
                        } elseif (is_int($val)) {
                            $vals[] = (string)$val;
                        } else {
                            $vals[] = $pdo->quote((string)$val);
                        }
                    }
                    $valueLines[] = '(' . implode(', ', $vals) . ')';
                }
                $sql[] = "INSERT INTO `{$safeTable}` ({$colListSql}) VALUES\n" . implode(",\n", $valueLines) . ';';
            }
        } else {
            $sql[] = "-- (Bảng `{$safeTable}` hiện có 0 bản ghi)";
        }
        $sql[] = '';
    }

    $sql[] = 'SET FOREIGN_KEY_CHECKS = 1;';
    $sql[] = '-- Kết thúc tệp sao lưu SecondHome';
    $sql[] = '';

    $content = implode("\n", $sql);
    file_put_contents($fullPath, $content);

    $cfg = getBackupScheduleConfig();
    enforceBackupRetention((int)($cfg['retentionCopies'] ?? 14));

    $meta = buildBackupFileMeta($fullPath) ?? [
        'backupID'   => 'BK-' . str_replace('_', '-', $stamp),
        'fileName'   => $fileName,
        'createdAt'  => date('d/m/Y, H:i:s'),
        'mtime'      => time(),
        'backupType' => $backupType,
        'sizeBytes'  => strlen($content),
        'sizeText'   => formatSqlFileSize(strlen($content)) . ' (' . count($tablesToDump) . ' bảng)',
        'status'     => 'success',
    ];
    $meta['tableCount'] = count($tablesToDump);
    $meta['rowCount'] = $totalRows;

    return $meta;
}

/**
 * Kiểm tra lịch trình sao lưu tự động (`Data/backup_schedule.json`):
 * Nếu đang bật (`enabled = true`) và kỳ hiện tại chưa có bản sao lưu tự động + đã tới giờ cấu hình,
 * hệ thống tự động xuất tệp `.sql` ngay lập tức và ghi vết vào `auditlog`.
 */
function checkAndRunScheduledAutoBackup(PDO $pdo): ?array
{
    static $createdInThisRequest = null;
    if ($createdInThisRequest !== null) {
        return $createdInThisRequest;
    }

    try {
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        getBackupsStorageDir(); // Đảm bảo thư mục `Data/backups/` luôn được khởi tạo sẵn
        $cfg = getBackupScheduleConfig();
        if (empty($cfg['enabled'])) {
            return null;
        }

        $nowTime = date('H:i');
        $targetTime = substr((string)($cfg['time'] ?? '00:00'), 0, 5);
        $freq = (string)($cfg['frequency'] ?? 'Hàng ngày');

        [$periodKey, $isRightDay] = computeAutoBackupSlotKey($freq, $targetTime);
        if (!$isRightDay) {
            return null;
        }

        if (($cfg['lastAutoPeriodKey'] ?? '') === $periodKey) {
            return null;
        }

        if ($nowTime < $targetTime) {
            return null;
        }

        $meta = generateFullDatabaseSqlDump($pdo, 'auto');
        saveBackupScheduleConfig([
            'lastAutoPeriodKey' => $periodKey,
            'lastAutoBackupAt'  => date('Y-m-d H:i:s'),
        ]);

        writeAuditLog(
            $pdo,
            isset($_SESSION['user']['userID']) ? (int)$_SESSION['user']['userID'] : null,
            'SYSTEM_AUTO_BACKUP_SQL',
            "Hệ thống tự động kết xuất CSDL theo lịch trình ({$freq} lúc {$targetTime}): {$meta['fileName']} ({$meta['sizeText']}, {$meta['rowCount']} bản ghi)."
        );

        $createdInThisRequest = $meta;
        return $meta;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Tách các câu lệnh SQL một cách an toàn (bỏ qua comment `--`, `#`, `/* ... *\/` và giữ nguyên dấu `;` nằm trong chuỗi)
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $len = strlen($sql);
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        // Bỏ qua comment dòng `-- ...` hoặc `# ...` khi đang ở ngoài chuỗi
        if (!$inSingle && !$inDouble && !$inBacktick) {
            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]) || $sql[$i + 2] === '-')) {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            // Comment khối `/* ... */` (trừ chỉ thị MySQL `/*!40101 ... */`)
            if ($ch === '/' && $next === '*' && ($i + 2 >= $len || $sql[$i + 2] !== '!')) {
                $i += 2;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i++;
                continue;
            }
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            if ($inSingle && $next === "'") {
                $buffer .= "''";
                $i++;
                continue;
            }
            $escaped = false;
            $k = $i - 1;
            while ($k >= 0 && $sql[$k] === '\\') {
                $escaped = !$escaped;
                $k--;
            }
            if (!$escaped) {
                $inSingle = !$inSingle;
            }
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $escaped = false;
            $k = $i - 1;
            while ($k >= 0 && $sql[$k] === '\\') {
                $escaped = !$escaped;
                $k--;
            }
            if (!$escaped) {
                $inDouble = !$inDouble;
            }
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

/**
 * Thực thi khôi phục CSDL `secondhomenew` từ nội dung tệp `.sql`
 */
function restoreDatabaseFromSqlString(PDO $pdo, string $sqlContent): int
{
    $statements = splitSqlStatements($sqlContent);
    if (empty($statements)) {
        throw new RuntimeException('Tệp .SQL rỗng hoặc không chứa câu lệnh hợp lệ.');
    }

    // Kiểm tra tối thiểu có chứa lệnh SQL cấu trúc hoặc dữ liệu hợp lệ
    $upperPreview = strtoupper(substr($sqlContent, 0, 12000));
    if (
        strpos($upperPreview, 'CREATE TABLE') === false &&
        strpos($upperPreview, 'INSERT INTO') === false &&
        strpos($upperPreview, 'DROP TABLE') === false
    ) {
        throw new RuntimeException('Tệp tải lên không phải là bản sao lưu SQL hợp lệ của MariaDB/MySQL.');
    }

    $executed = 0;
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ($statements as $stmtSql) {
            $upper = strtoupper(ltrim($stmtSql));
            // Bỏ qua START TRANSACTION / COMMIT lồng nhau vì DDL trong MySQL tự động implicit commit
            if ($upper === 'START TRANSACTION' || $upper === 'BEGIN' || $upper === 'COMMIT') {
                continue;
            }
            $pdo->exec($stmtSql);
            $executed++;
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    ensureBaseDataAndColumns($pdo);
    return $executed;
}
