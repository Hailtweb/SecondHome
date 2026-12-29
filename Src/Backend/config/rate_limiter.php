<?php
/**
 * SecondHome - API Rate Limiter & Brute-Force Protection Engine
 * File: Src/Backend/config/rate_limiter.php
 * - Lưu trữ trượt cửa sổ thời gian (Sliding Window) bằng tệp khóa đồng bộ `flock()` tại `Data/rate_limits.json`
 * - Tự động dọn các bản ghi hết hạn để tệp luôn nhỏ gọn, không làm chậm hệ thống
 * - Cung cấp:
 *   1. `enforceRateLimit(...)`: Chặn spam gửi OTP, đăng ký, báo cáo sự cố, đánh giá... (HTTP 429 + Retry-After)
 *   2. `checkLoginBruteForce(...)` / `recordLoginFailure(...)` / `clearLoginFailures(...)`: Chống dò mật khẩu đăng nhập (sai quá 5 lần khóa 5 phút)
 */

declare(strict_types=1);

function getClientIpForRateLimit(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    return preg_replace('/[^0-9a-fA-F:.,]/', '', (string)$ip) ?: '127.0.0.1';
}

function getRateLimitStorePath(): string
{
    return dirname(__DIR__, 3) . '/Data/rate_limits.json';
}

/**
 * Thực thi thao tác đọc-sửa-ghi an toàn đa luồng (`flock`) trên `Data/rate_limits.json`
 */
function withRateLimitStore(callable $callback)
{
    $path = getRateLimitStorePath();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    $fp = @fopen($path, 'c+');
    if (!$fp) {
        $empty = [];
        return $callback($empty);
    }

    @flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $store = ($raw !== false && $raw !== '') ? json_decode($raw, true) : [];
    if (!is_array($store)) {
        $store = [];
    }

    // Dọn rác tự động các bucket đã quá hạn > 2 giờ
    $now = time();
    foreach ($store as $k => $entry) {
        if (!is_array($entry)) {
            unset($store[$k]);
            continue;
        }
        $lastTs = (int)($entry['updatedAt'] ?? 0);
        if ($now - $lastTs > 7200) {
            unset($store[$k]);
        }
    }

    $result = $callback($store);

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($store, JSON_UNESCAPED_UNICODE));
    fflush($fp);
    @flock($fp, LOCK_UN);
    fclose($fp);

    return $result;
}

/**
 * Giới hạn tần suất gọi API theo Sliding Window.
 * Nếu vượt ngưỡng -> trả ngay HTTP 429 Too Many Requests kèm `Retry-After` và thông báo tiếng Việt.
 */
function enforceRateLimit(
    string $bucketKey,
    int $maxHits,
    int $windowSeconds,
    string $friendlyLabel = 'thao tác này',
    ?PDO $pdo = null,
    ?int $userID = null
): void {
    $now = time();
    $safeKey = 'rl_' . md5($bucketKey);

    $check = withRateLimitStore(static function (array &$store) use ($safeKey, $maxHits, $windowSeconds, $now): array {
        $entry = $store[$safeKey] ?? ['hits' => [], 'lastLogAt' => 0, 'updatedAt' => $now];
        $hits = array_values(array_filter(
            (array)($entry['hits'] ?? []),
            static fn($ts) => ($now - (int)$ts) < $windowSeconds
        ));

        if (count($hits) >= $maxHits) {
            $oldest = (int)$hits[0];
            $retryAfter = max(1, $windowSeconds - ($now - $oldest));
            $shouldLog = ($now - (int)($entry['lastLogAt'] ?? 0)) >= 60;
            if ($shouldLog) {
                $entry['lastLogAt'] = $now;
            }
            $entry['hits'] = $hits;
            $entry['updatedAt'] = $now;
            $store[$safeKey] = $entry;
            return ['allowed' => false, 'retryAfter' => $retryAfter, 'shouldLog' => $shouldLog];
        }

        $hits[] = $now;
        $entry['hits'] = $hits;
        $entry['updatedAt'] = $now;
        $store[$safeKey] = $entry;
        return ['allowed' => true, 'retryAfter' => 0, 'shouldLog' => false];
    });

    if (!$check['allowed']) {
        $wait = (int)$check['retryAfter'];
        if ($pdo !== null && !empty($check['shouldLog']) && function_exists('writeAuditLog')) {
            writeAuditLog(
                $pdo,
                $userID,
                'RATE_LIMIT_BLOCKED',
                "Chặn spam ({$friendlyLabel}) từ IP " . getClientIpForRateLimit() . " — Vượt giới hạn {$maxHits} lần / {$windowSeconds}s (khóa {$wait}s)."
            );
        }
        header('Retry-After: ' . $wait);
        jsonResponse([
            'success'    => false,
            'rateLimited'=> true,
            'retryAfter' => $wait,
            'message'    => "Bạn thao tác quá nhanh ở mục {$friendlyLabel}! Vui lòng đợi {$wait} giây rồi thử lại.",
        ], 429);
    }
}

/**
 * Kiểm tra tài khoản/IP có đang bị tạm khóa do nhập sai mật khẩu quá 5 lần / 5 phút không
 */
function checkLoginBruteForce(string $identifier): void
{
    $now = time();
    $normId = mb_strtolower(trim($identifier), 'UTF-8');
    $safeKey = 'bf_' . md5(getClientIpForRateLimit() . '|' . $normId);

    $lockInfo = withRateLimitStore(static function (array &$store) use ($safeKey, $now): array {
        $entry = $store[$safeKey] ?? null;
        if (!$entry) {
            return ['locked' => false, 'retryAfter' => 0];
        }
        $lockedUntil = (int)($entry['lockedUntil'] ?? 0);
        if ($lockedUntil > $now) {
            return ['locked' => true, 'retryAfter' => $lockedUntil - $now];
        }
        return ['locked' => false, 'retryAfter' => 0];
    });

    if ($lockInfo['locked']) {
        $wait = (int)$lockInfo['retryAfter'];
        $mins = (int)floor($wait / 60);
        $secs = $wait % 60;
        $timeText = $mins > 0 ? "{$mins} phút {$secs} giây" : "{$secs} giây";
        header('Retry-After: ' . $wait);
        jsonResponse([
            'success'    => false,
            'rateLimited'=> true,
            'retryAfter' => $wait,
            'message'    => "Bạn đã nhập sai mật khẩu quá 5 lần liên tiếp! Tạm khóa đăng nhập trong {$timeText} để bảo vệ tài khoản.",
        ], 429);
    }
}

/**
 * Ghi nhận 1 lần đăng nhập sai mật khẩu; trả về số lần thử còn lại trước khi bị khóa tạm 5 phút
 */
function recordLoginFailure(string $identifier, ?PDO $pdo = null, ?int $userID = null): int
{
    $now = time();
    $maxAttempts = 5;
    $windowSeconds = 300; // 5 phút
    $lockSeconds = 300;   // Khóa tạm 5 phút
    $normId = mb_strtolower(trim($identifier), 'UTF-8');
    $safeKey = 'bf_' . md5(getClientIpForRateLimit() . '|' . $normId);

    $res = withRateLimitStore(static function (array &$store) use ($safeKey, $now, $maxAttempts, $windowSeconds, $lockSeconds): array {
        $entry = $store[$safeKey] ?? ['fails' => [], 'lockedUntil' => 0, 'updatedAt' => $now];
        $fails = array_values(array_filter(
            (array)($entry['fails'] ?? []),
            static fn($ts) => ($now - (int)$ts) < $windowSeconds
        ));
        $fails[] = $now;
        $justLocked = false;
        if (count($fails) >= $maxAttempts) {
            $entry['lockedUntil'] = $now + $lockSeconds;
            $entry['fails'] = [];
            $justLocked = true;
        } else {
            $entry['fails'] = $fails;
        }
        $entry['updatedAt'] = $now;
        $store[$safeKey] = $entry;
        return [
            'remaining'  => max(0, $maxAttempts - count($fails)),
            'justLocked' => $justLocked,
        ];
    });

    if (!empty($res['justLocked']) && $pdo !== null && function_exists('writeAuditLog')) {
        writeAuditLog(
            $pdo,
            $userID,
            'LOGIN_BRUTEFORCE_BLOCKED',
            "Tạm khóa đăng nhập 5 phút do nhập sai mật khẩu 5 lần liên tiếp cho tài khoản \"{$identifier}\" từ IP " . getClientIpForRateLimit()
        );
    }

    return (int)$res['remaining'];
}

/**
 * Xóa bộ đếm sai khi đăng nhập thành công
 */
function clearLoginFailures(string $identifier): void
{
    $normId = mb_strtolower(trim($identifier), 'UTF-8');
    $safeKey = 'bf_' . md5(getClientIpForRateLimit() . '|' . $normId);

    withRateLimitStore(static function (array &$store) use ($safeKey): void {
        unset($store[$safeKey]);
    });
}
