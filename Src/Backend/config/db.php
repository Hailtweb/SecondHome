<?php
/**
 * SecondHome - Database Connection & Schema Auto-Check (PDO MariaDB/MySQL)
 * File: Src/Backend/config/db.php
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Kết nối tới CSDL `secondhomenew`
 * - Tự động nhận diện biến môi trường Cloud/Railway (`MYSQLHOST`, `MYSQL_URL`, `DB_HOST`...)
 * - Khi chạy cục bộ trên XAMPP tự động thử port 3308 rồi 3306 với `secondhomenew` / `root`
 * - Tự động nạp `Data/secondhomenew.sql` nếu CSDL trên Cloud mới tinh chưa có bảng nào
 */
function getDbConnection(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $envHost = getenv('MYSQLHOST') ?: (getenv('DB_HOST') ?: '');
    $envUrl  = getenv('MYSQL_URL') ?: (getenv('DATABASE_URL') ?: '');

    if ($envHost !== '' || $envUrl !== '') {
        if ($envHost !== '') {
            $host   = $envHost;
            $port   = (int)(getenv('MYSQLPORT') ?: (getenv('DB_PORT') ?: 3306));
            $dbName = getenv('MYSQLDATABASE') ?: (getenv('DB_NAME') ?: 'railway');
            $dbUser = getenv('MYSQLUSER') ?: (getenv('DB_USER') ?: 'root');
            $dbPass = getenv('MYSQLPASSWORD');
            if ($dbPass === false) {
                $dbPass = getenv('DB_PASS') ?: '';
            }
        } else {
            $parts  = parse_url($envUrl);
            $host   = $parts['host'] ?? '127.0.0.1';
            $port   = isset($parts['port']) ? (int)$parts['port'] : 3306;
            $dbName = ltrim((string)($parts['path'] ?? 'railway'), '/');
            $dbUser = urldecode((string)($parts['user'] ?? 'root'));
            $dbPass = urldecode((string)($parts['pass'] ?? ''));
        }

        try {
            $dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 8,
            ]);
            autoSeedDatabaseIfEmpty($pdo);
            ensureBaseDataAndColumns($pdo);
            maybeRunLightweightAutoBackupCheck($pdo);
            return $pdo;
        } catch (PDOException $e) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => 'Không thể kết nối CSDL MySQL trên máy chủ Cloud. Vui lòng kiểm tra biến môi trường MYSQLHOST / MYSQLDATABASE.',
                'error'   => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $dbName = 'secondhomenew';
    $dbUser = 'root';
    $dbPass = '';
    // Trong file secondhomenew.sql trên XAMPP cấu hình port 3308; hệ thống thử 3308 trước rồi đến 3306
    $portsToTry = [3308, 3306];
    $lastException = null;

    foreach ($portsToTry as $port) {
        try {
            $dsn = "mysql:host=127.0.0.1;port={$port};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            ensureBaseDataAndColumns($pdo);
            maybeRunLightweightAutoBackupCheck($pdo);
            return $pdo;
        } catch (PDOException $e) {
            $lastException = $e;
        }
    }

    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'Không thể kết nối CSDL MySQL/MariaDB (secondhomenew). Vui lòng bật MySQL trong XAMPP và kiểm tra CSDL secondhomenew trong phpMyAdmin.',
        'error'   => $lastException ? $lastException->getMessage() : 'Unknown PDO Error'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Tự động nạp `Data/secondhomenew.sql` lần đầu tiên khi triển khai lên MySQL trống (Railway/Docker)
 */
function autoSeedDatabaseIfEmpty(PDO $pdo): void
{
    try {
        $hasUserTable = $pdo->query("SHOW TABLES LIKE 'user'")->fetchColumn();
        if ($hasUserTable) {
            return;
        }

        $sqlFile = dirname(__DIR__, 3) . '/Data/secondhomenew.sql';
        if (!is_file($sqlFile)) {
            return;
        }

        $lockPath = dirname(__DIR__, 3) . '/Data/.db_seed.lock';
        $fp = @fopen($lockPath, 'c+');
        if ($fp) {
            flock($fp, LOCK_EX);
        }

        try {
            if ($pdo->query("SHOW TABLES LIKE 'user'")->fetchColumn()) {
                return;
            }
            require_once __DIR__ . '/auto_backup_runner.php';
            $sql = (string)file_get_contents($sqlFile);
            $stmts = function_exists('splitSqlStatements') ? splitSqlStatements($sql) : [];
            if (!empty($stmts)) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                foreach ($stmts as $st) {
                    $trimmed = trim($st);
                    if ($trimmed === '' || preg_match('/^(CREATE\s+DATABASE|USE\s+)/i', $trimmed)) {
                        continue;
                    }
                    $pdo->exec($trimmed);
                }
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        } finally {
            if ($fp) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
    } catch (Throwable $e) {
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } catch (Throwable $ignored) {
        }
    }
}

/**
 * Đảm bảo bảng `role` có đủ 3 vai trò mặc định, cột mới đã được cập nhật và có sẵn tài khoản Admin mặc định
 */
function ensureBaseDataAndColumns(PDO $pdo): void
{
    try {
        // 1. Đảm bảo 3 vai trò chuẩn trong bảng `role`
        $pdo->exec("
            INSERT IGNORE INTO `role` (`roleID`, `roleName`) VALUES
            (1, 'Admin'),
            (2, 'Landlord'),
            (3, 'Tenant')
        ");

        // 2. Nếu bảng `user` trên phpMyAdmin của bạn vẫn còn tên cột cũ `businessLicense` thì tự động đổi sang `cccdImage`
        $cols = $pdo->query("SHOW COLUMNS FROM `user`")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('businessLicense', $cols, true) && !in_array('cccdImage', $cols, true)) {
            $pdo->exec("ALTER TABLE `user` CHANGE `businessLicense` `cccdImage` VARCHAR(255) DEFAULT NULL");
        }

        // 3. Đảm bảo bảng `contract` có cột `paymentCycle`
        $contractCols = $pdo->query("SHOW COLUMNS FROM `contract`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('paymentCycle', $contractCols, true)) {
            $pdo->exec("ALTER TABLE `contract` ADD COLUMN `paymentCycle` INT(11) NOT NULL DEFAULT 1 AFTER `rentPrice`");
        }

        // 4. Đảm bảo bảng `invoice` có cột `transactionCode` và `paidAt`
        $invoiceCols = $pdo->query("SHOW COLUMNS FROM `invoice`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('transactionCode', $invoiceCols, true)) {
            $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `transactionCode` VARCHAR(100) DEFAULT NULL AFTER `qrMomoUrl`");
        }
        if (!in_array('paidAt', $invoiceCols, true)) {
            $pdo->exec("ALTER TABLE `invoice` ADD COLUMN `paidAt` DATETIME DEFAULT NULL AFTER `transactionCode`");
        }

        // 5. Tạo tài khoản Admin mặc định nếu trong bảng `user` chưa có Admin nào (username: admin / mật khẩu: admin123)
        $stmtAdmin = $pdo->query("SELECT COUNT(*) FROM `user` WHERE `roleID` = 1");
        if ((int)$stmtAdmin->fetchColumn() === 0) {
            $adminHash = password_hash('admin123', PASSWORD_DEFAULT);
            $ins = $pdo->prepare("
                INSERT INTO `user` (`roleID`, `username`, `password`, `fullName`, `phone`, `email`, `status`)
                VALUES (1, 'admin', :pwd, 'Quản Trị Viên SecondHome', '0901000111', 'admin@secondhome.vn', 'active')
            ");
            $ins->execute([':pwd' => $adminHash]);
        }

        // 6. Đảm bảo 4 bảng mở rộng chuẩn 3NF tồn tại (`landlord_bank`, `amenity`, `room_amenity`, `payment_transaction`) -> Đủ 16 bảng CSDL
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `landlord_bank` (
              `bankConfigID` int(11) NOT NULL AUTO_INCREMENT,
              `landlordID` int(11) NOT NULL,
              `bankCode` varchar(30) NOT NULL,
              `accountNumber` varchar(50) NOT NULL,
              `accountName` varchar(150) NOT NULL DEFAULT '',
              `updatedAt` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`bankConfigID`),
              UNIQUE KEY `uq_landlord_bank_owner` (`landlordID`),
              CONSTRAINT `fk_landlord_bank_user` FOREIGN KEY (`landlordID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `amenity` (
              `amenityID` int(11) NOT NULL AUTO_INCREMENT,
              `amenityName` varchar(100) NOT NULL,
              `iconClass` varchar(80) NOT NULL DEFAULT 'fa-solid fa-circle-check',
              `sortOrder` int(11) NOT NULL DEFAULT 0,
              PRIMARY KEY (`amenityID`),
              UNIQUE KEY `uq_amenity_name` (`amenityName`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            INSERT IGNORE INTO `amenity` (`amenityID`, `amenityName`, `iconClass`, `sortOrder`) VALUES
            (1, 'Máy lạnh', 'fa-solid fa-snowflake', 1),
            (2, 'Gác lửng', 'fa-solid fa-layer-group', 2),
            (3, 'WC riêng', 'fa-solid fa-bath', 3),
            (4, 'Kệ bếp nấu ăn', 'fa-solid fa-kitchen-set', 4),
            (5, 'Wifi tốc độ cao', 'fa-solid fa-wifi', 5),
            (6, 'Máy giặt', 'fa-solid fa-soap', 6),
            (7, 'Tủ lạnh', 'fa-solid fa-temperature-low', 7),
            (8, 'Ban công / Cửa sổ', 'fa-solid fa-wind', 8),
            (9, 'Chỗ để xe rộng', 'fa-solid fa-motorcycle', 9),
            (10, 'Giờ giấc tự do', 'fa-solid fa-clock', 10)
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `room_amenity` (
              `roomID` int(11) NOT NULL,
              `amenityID` int(11) NOT NULL,
              PRIMARY KEY (`roomID`, `amenityID`),
              KEY `fk_ra_amenity` (`amenityID`),
              CONSTRAINT `fk_ra_room` FOREIGN KEY (`roomID`) REFERENCES `room` (`roomID`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_ra_amenity` FOREIGN KEY (`amenityID`) REFERENCES `amenity` (`amenityID`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `payment_transaction` (
              `transactionID` int(11) NOT NULL AUTO_INCREMENT,
              `invoiceID` int(11) NOT NULL,
              `gateway` varchar(60) NOT NULL DEFAULT 'SePay',
              `transactionCode` varchar(100) NOT NULL,
              `transferAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
              `transferContent` varchar(255) DEFAULT NULL,
              `status` varchar(30) NOT NULL DEFAULT 'success',
              `rawPayload` text DEFAULT NULL,
              `createdAt` datetime DEFAULT current_timestamp(),
              PRIMARY KEY (`transactionID`),
              KEY `fk_pt_invoice` (`invoiceID`),
              KEY `idx_pt_tx_code` (`transactionCode`),
              KEY `idx_pt_status` (`status`),
              CONSTRAINT `fk_pt_invoice` FOREIGN KEY (`invoiceID`) REFERENCES `invoice` (`invoiceID`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `landlord_payout` (
              `payoutID` int(11) NOT NULL AUTO_INCREMENT,
              `landlordID` int(11) NOT NULL,
              `billingMonth` varchar(20) NOT NULL,
              `invoiceIds` text NOT NULL,
              `invoiceCount` int(11) NOT NULL DEFAULT 0,
              `grossAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
              `feePercent` decimal(5,2) NOT NULL DEFAULT 0.00,
              `feeAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
              `netAmount` decimal(15,2) NOT NULL DEFAULT 0.00,
              `bankCode` varchar(30) NOT NULL,
              `accountNumber` varchar(50) NOT NULL,
              `accountName` varchar(150) NOT NULL DEFAULT '',
              `transferRef` varchar(120) DEFAULT NULL,
              `receiptImage` varchar(255) DEFAULT NULL,
              `note` text DEFAULT NULL,
              `paidByAdminID` int(11) DEFAULT NULL,
              `paidAt` datetime DEFAULT current_timestamp(),
              `status` varchar(30) NOT NULL DEFAULT 'completed',
              PRIMARY KEY (`payoutID`),
              KEY `fk_payout_landlord` (`landlordID`),
              KEY `fk_payout_admin` (`paidByAdminID`),
              KEY `idx_payout_month` (`billingMonth`),
              CONSTRAINT `fk_payout_landlord` FOREIGN KEY (`landlordID`) REFERENCES `user` (`userID`) ON DELETE CASCADE ON UPDATE CASCADE,
              CONSTRAINT `fk_payout_admin` FOREIGN KEY (`paidByAdminID`) REFERENCES `user` (`userID`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 7. Tự động di chuyển dữ liệu cũ từ `Data/landlord_banks.json` (nếu còn) vào bảng `landlord_bank` rồi dọn file JSON
        $legacyBankJson = dirname(__DIR__, 3) . '/Data/landlord_banks.json';
        if (is_file($legacyBankJson)) {
            $decodedBanks = json_decode((string)@file_get_contents($legacyBankJson), true);
            if (is_array($decodedBanks)) {
                $stmtChkUser = $pdo->prepare("SELECT `userID` FROM `user` WHERE `userID` = ? LIMIT 1");
                $stmtMigBank = $pdo->prepare("
                    INSERT INTO `landlord_bank` (`landlordID`, `bankCode`, `accountNumber`, `accountName`, `updatedAt`)
                    VALUES (:lid, :code, :acc, :name, :upd)
                    ON DUPLICATE KEY UPDATE
                        `bankCode` = VALUES(`bankCode`),
                        `accountNumber` = VALUES(`accountNumber`),
                        `accountName` = VALUES(`accountName`),
                        `updatedAt` = VALUES(`updatedAt`)
                ");
                foreach ($decodedBanks as $lidStr => $bInfo) {
                    $lid = (int)$lidStr;
                    if ($lid <= 0 || !is_array($bInfo)) {
                        continue;
                    }
                    $stmtChkUser->execute([$lid]);
                    if (!$stmtChkUser->fetch()) {
                        continue;
                    }
                    $bCode = strtoupper(trim((string)($bInfo['bankCode'] ?? '')));
                    $bAcc  = preg_replace('/[^0-9A-Za-z]/', '', (string)($bInfo['accountNumber'] ?? ''));
                    $bName = strtoupper(trim((string)($bInfo['accountName'] ?? '')));
                    $bUpd  = !empty($bInfo['updatedAt']) ? (string)$bInfo['updatedAt'] : date('Y-m-d H:i:s');
                    if ($bCode !== '' && $bAcc !== '') {
                        $stmtMigBank->execute([
                            ':lid'  => $lid,
                            ':code' => $bCode,
                            ':acc'  => $bAcc,
                            ':name' => $bName,
                            ':upd'  => $bUpd,
                        ]);
                    }
                }
            }
            @unlink($legacyBankJson);
        }

        // 8. Đồng bộ bổ sung bản ghi `payment_transaction` cho các hóa đơn đã `paid` trước đó (nếu chưa có)
        $pdo->exec("
            INSERT INTO `payment_transaction` (`invoiceID`, `gateway`, `transactionCode`, `transferAmount`, `transferContent`, `status`, `createdAt`)
            SELECT
                i.`invoiceID`,
                CASE WHEN i.`transactionCode` LIKE 'SEPAY-%' THEN 'SePay VietQR' ELSE 'MoMo / Chuyển khoản' END,
                COALESCE(NULLIF(i.`transactionCode`, ''), CONCAT('INV-PAID-', i.`invoiceID`)),
                i.`totalAmount`,
                CONCAT('SHHD', i.`invoiceID`),
                'success',
                COALESCE(i.`paidAt`, NOW())
            FROM `invoice` i
            LEFT JOIN `payment_transaction` pt ON pt.`invoiceID` = i.`invoiceID` AND pt.`status` = 'success'
            WHERE i.`status` = 'paid' AND pt.`transactionID` IS NULL
        ");
    } catch (Throwable $e) {
        // Bỏ qua nếu bảng chưa được import đầy đủ
    }
}

/**
 * Hàm tiện ích ghi nhận Lưu vết hệ thống vào bảng `auditlog`
 */
function writeAuditLog(PDO $pdo, ?int $userID, string $action, string $changeDetails): void
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $stmt = $pdo->prepare("
            INSERT INTO `auditlog` (`userID`, `action`, `ipAddress`, `changeDetails`, `timestamp`)
            VALUES (:uid, :act, :ip, :details, NOW())
        ");
        $stmt->execute([
            ':uid'     => $userID,
            ':act'     => $action,
            ':ip'      => $ip,
            ':details' => $changeDetails,
        ]);
    } catch (Throwable $e) {
        // Không làm gián đoạn luồng chính nếu lỗi ghi log
    }
}

/**
 * Kiểm tra siêu nhẹ lịch sao lưu tự động (`Data/backup_schedule.json`) trên mọi request kết nối CSDL
 * để dù Admin đang mở bất kỳ trang nào (hoặc người dùng đang truy cập hệ thống), đúng giờ hẹn vẫn tự động xuất file `.sql`
 */
function maybeRunLightweightAutoBackupCheck(PDO $pdo): void
{
    static $checkedInRequest = false;
    if ($checkedInRequest) {
        return;
    }
    $checkedInRequest = true;

    try {
        $schedFile = dirname(__DIR__, 3) . '/Data/backup_schedule.json';
        if (!is_file($schedFile)) {
            return;
        }
        $cfg = json_decode((string)@file_get_contents($schedFile), true);
        if (!is_array($cfg) || empty($cfg['enabled'])) {
            return;
        }
        date_default_timezone_set('Asia/Ho_Chi_Minh');
        $targetTime = substr((string)($cfg['time'] ?? '00:00'), 0, 5);
        if (date('H:i') < $targetTime) {
            return;
        }
        require_once __DIR__ . '/auto_backup_runner.php';
        if (function_exists('checkAndRunScheduledAutoBackup')) {
            checkAndRunScheduledAutoBackup($pdo);
        }
    } catch (Throwable $e) {
        // Không làm ảnh hưởng luồng chính
    }
}

/**
 * Kiểm tra độ mạnh mật khẩu chuẩn bảo mật:
 * - Tối thiểu 8 ký tự
 * - Có ít nhất 1 chữ in hoa (A-Z), 1 chữ in thường (a-z), 1 chữ số (0-9) và 1 ký tự đặc biệt (!@#$%...)
 * Trả về `null` nếu hợp lệ, hoặc chuỗi thông báo lỗi cụ thể nếu chưa đạt.
 */
function validateStrongPassword(string $password): ?string
{
    $missing = [];
    if (mb_strlen($password, 'UTF-8') < 8) {
        $missing[] = 'tối thiểu 8 ký tự';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $missing[] = 'ít nhất 1 chữ in hoa (A-Z)';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $missing[] = 'ít nhất 1 chữ in thường (a-z)';
    }
    if (!preg_match('/[0-9]/', $password)) {
        $missing[] = 'ít nhất 1 chữ số (0-9)';
    }
    if (!preg_match('/[^A-Za-z0-9\s]/', $password)) {
        $missing[] = 'ít nhất 1 ký tự đặc biệt (!@#$%^&*...)';
    }

    if (!empty($missing)) {
        return 'Mật khẩu chưa đủ mạnh — cần có: ' . implode(', ', $missing) . '.';
    }
    return null;
}

/**
 * Bảo vệ tuyệt đối mọi API yêu cầu đăng nhập (Chống IDOR / giả mạo `userID` qua GET/POST):
 * - CHỈ chấp nhận phiên đăng nhập thật `$_SESSION['user']['userID']` phía Server
 * - Đối chiếu trực tiếp trong MySQL để đảm bảo tài khoản còn tồn tại và đang `active`
 */
function requireLoggedInUser(PDO $pdo, string $unauthMsg = 'Vui lòng đăng nhập tài khoản để sử dụng chức năng này!'): array
{
    $uid = (int)($_SESSION['user']['userID'] ?? 0);
    if ($uid <= 0) {
        jsonResponse([
            'success' => false,
            'code'    => 'UNAUTHORIZED',
            'message' => $unauthMsg
        ], 401);
    }

    $stmt = $pdo->prepare('
        SELECT u.*, r.`roleName`
        FROM `user` u
        LEFT JOIN `role` r ON r.`roleID` = u.`roleID`
        WHERE u.`userID` = ?
        LIMIT 1
    ');
    $stmt->execute([$uid]);
    $user = $stmt->fetch();

    if (!$user) {
        unset($_SESSION['user']);
        jsonResponse([
            'success' => false,
            'code'    => 'UNAUTHORIZED',
            'message' => 'Tài khoản không tồn tại hoặc phiên đăng nhập đã hết hạn.'
        ], 401);
    }

    if (($user['status'] ?? 'active') !== 'active') {
        unset($_SESSION['user']);
        jsonResponse([
            'success' => false,
            'code'    => 'ACCOUNT_DISABLED',
            'message' => 'Tài khoản của bạn hiện đang bị khóa hoặc tạm ngưng hoạt động.'
        ], 403);
    }

    return $user;
}

/**
 * Bảo vệ tuyệt đối mọi API thuộc khu vực Quản trị (Admin):
 * - Bắt buộc tồn tại phiên PHP `$_SESSION['user']` (cookie HttpOnly phía server)
 * - Đối chiếu trực tiếp trong CSDL MySQL đảm bảo `roleID = 1` (Admin) và `status = 'active'`
 * - Chặn triệt để truy cập trái phép khi copy link sang trình duyệt/tài khoản khác hoặc giả mạo localStorage
 */
function requireAdminSession(PDO $pdo): array
{
    $sessUser = $_SESSION['user'] ?? null;
    $uid = (int)($sessUser['userID'] ?? 0);
    if ($uid <= 0) {
        jsonResponse([
            'success' => false,
            'code'    => 'UNAUTHORIZED',
            'message' => 'Phiên đăng nhập Quản trị viên không tồn tại hoặc đã hết hạn. Vui lòng đăng nhập tài khoản Admin!'
        ], 401);
    }

    $stmt = $pdo->prepare('SELECT `userID`, `roleID`, `status`, `username`, `fullName` FROM `user` WHERE `userID` = ? LIMIT 1');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();

    if (!$row || (int)$row['roleID'] !== 1 || ($row['status'] ?? '') !== 'active') {
        jsonResponse([
            'success' => false,
            'code'    => 'FORBIDDEN',
            'message' => 'Truy cập bị từ chối! Khu vực này chỉ dành riêng cho Quản trị viên hệ thống (Admin).'
        ], 403);
    }

    return $row;
}

/**
 * Hàm tiện ích trả về JSON chuẩn cho Frontend (chống cache trình duyệt)
 */
function jsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
