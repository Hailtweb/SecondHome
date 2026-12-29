<?php
/**
 * SecondHome - Trợ Lý AI Tìm Phòng & Hỏi Đáp (Mini-RAG)
 * File: Src/Backend/api/ai_assistant.php
 * - Giữ nguyên 17 bảng CSDL chuẩn 3NF (không tạo thêm bảng mới)
 * - Đọc trực tiếp dữ liệu Khu trọ, Phòng trọ, Tiện ích, Đánh giá thật từ MySQL (RAG)
 * - Gọi Gemini API (hỗ trợ cả Google AI Studio `AIza...` & Vertex Express `AQ...`) kèm JSON Schema trả về lời giải đáp + danh sách `recommendedRoomIds` có thật
 * - Có bộ lọc NLP dự phòng cục bộ khi mất mạng / hết quota nên tuyệt đối không bao giờ lỗi trắng
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/ai_config.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Chỉ hỗ trợ phương thức POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Chống spam bảo vệ quota Gemini API: tối đa 20 câu hỏi / phút / IP
enforceRateLimit('ai_assistant_chat', 20, 60);

$rawBody = file_get_contents('php://input');
$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Dữ liệu gửi lên không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$userMessage = trim((string)($payload['message'] ?? ''));
$history = is_array($payload['history'] ?? null) ? array_slice($payload['history'], -8) : [];

if ($userMessage === '' || mb_strlen($userMessage, 'UTF-8') > 800) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Vui lòng nhập câu hỏi ngắn gọn (tối đa 800 ký tự).'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 1. TRUY XUẤT DỮ LIỆU THẬT TỪ MYSQL (RAG CONTEXT)
 */
function fetchLiveSecondHomeInventory(PDO $pdo): array
{
    $sql = "
        SELECT
            r.roomID,
            r.motelID,
            r.roomName,
            r.price,
            r.area,
            r.status AS roomStatus,
            m.motelName,
            m.address,
            m.latitude,
            m.longitude,
            (
                SELECT GROUP_CONCAT(a.amenityName SEPARATOR ', ')
                FROM room_amenity ra
                INNER JOIN amenity a ON a.amenityID = ra.amenityID
                WHERE ra.roomID = r.roomID
            ) AS amenitiesText,
            (
                SELECT md.fileUrl
                FROM media md
                WHERE md.roomID = r.roomID AND md.fileType <> 'video'
                ORDER BY md.isThumbnail DESC, md.mediaID ASC
                LIMIT 1
            ) AS roomThumb,
            (
                SELECT md2.fileUrl
                FROM media md2
                WHERE md2.motelID = m.motelID AND md2.roomID IS NULL AND md2.fileType <> 'video'
                ORDER BY md2.isThumbnail DESC, md2.mediaID ASC
                LIMIT 1
            ) AS motelThumb,
            (
                SELECT ROUND(AVG(rv.rating), 1)
                FROM review rv
                WHERE rv.motelID = m.motelID
            ) AS avgRating,
            (
                SELECT COUNT(*)
                FROM review rv2
                WHERE rv2.motelID = m.motelID
            ) AS reviewCount
        FROM room r
        INNER JOIN motel m ON m.motelID = r.motelID
        WHERE m.approvalStatus = 'approved'
          AND r.deletedAt IS NULL
        ORDER BY (r.status = 'available') DESC, r.price ASC
        LIMIT 80
    ";
    $stmt = $pdo->query($sql);
    $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    $roomsById = [];
    $compactLines = [];

    foreach ($rows as $row) {
        $rid = (int)$row['roomID'];
        $statusVi = match ($row['roomStatus']) {
            'available' => 'Còn trống',
            'occupied', 'rented' => 'Đang thuê',
            'maintenance' => 'Đang bảo trì',
            default => (string)$row['roomStatus']
        };
        $priceVnd = (int)$row['price'];
        $areaM2 = (float)$row['area'];
        $ratingStr = ((int)$row['reviewCount'] > 0 && $row['avgRating'] !== null)
            ? ($row['avgRating'] . '★ (' . $row['reviewCount'] . ' đánh giá)')
            : 'Chưa có đánh giá';
        $amStr = $row['amenitiesText'] ?: 'Cơ bản';
        $thumb = $row['roomThumb'] ?: ($row['motelThumb'] ?: 'img/logo.jpg');

        $roomsById[$rid] = [
            'roomID' => $rid,
            'motelID' => (int)$row['motelID'],
            'roomName' => (string)$row['roomName'],
            'motelName' => (string)$row['motelName'],
            'address' => (string)$row['address'],
            'price' => $priceVnd,
            'area' => $areaM2,
            'status' => (string)$row['roomStatus'],
            'statusLabel' => $statusVi,
            'amenities' => $amStr,
            'avgRating' => $row['avgRating'] !== null ? (float)$row['avgRating'] : null,
            'reviewCount' => (int)$row['reviewCount'],
            'thumbnail' => (string)$thumb
        ];

        $compactLines[] = sprintf(
            '- [roomID=%d] %s | Khu: %s | Đ/c: %s | Giá: %s đ/tháng | DT: %s m² | Trạng thái: %s | Đánh giá: %s | Tiện ích: %s',
            $rid,
            $row['roomName'],
            $row['motelName'],
            $row['address'],
            number_format($priceVnd, 0, ',', '.'),
            rtrim(rtrim(number_format($areaM2, 1, '.', ''), '0'), '.'),
            $statusVi,
            $ratingStr,
            $amStr
        );
    }

    return [
        'roomsById' => $roomsById,
        'inventoryText' => implode("\n", $compactLines)
    ];
}

function normalizeSearchVn(string $str): string
{
    $str = mb_strtolower($str, 'UTF-8');
    $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y',
        'đ'=>'d'
    ];
    return trim((string)preg_replace('/\s+/', ' ', strtr($str, $map)));
}

/**
 * 2. GỌI GEMINI API (TỰ ĐỘNG CHỌN ENDPOINT PHÙ HỢP VỚI LOẠI KEY `AQ...` / `AIza...`)
 */
function callGeminiAssistant(string $apiKey, array $models, string $systemPrompt, array $history, string $userMessage): array
{
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'Chưa cấu hình API Key'];
    }

    $contents = [];
    foreach ($history as $turn) {
        $role = ($turn['role'] ?? '') === 'model' ? 'model' : 'user';
        $text = trim((string)($turn['text'] ?? ''));
        if ($text !== '') {
            $contents[] = [
                'role' => $role,
                'parts' => [['text' => mb_substr($text, 0, 1000, 'UTF-8')]]
            ];
        }
    }
    $contents[] = [
        'role' => 'user',
        'parts' => [['text' => $userMessage]]
    ];

    $requestBody = [
        'systemInstruction' => [
            'parts' => [['text' => $systemPrompt]]
        ],
        'contents' => $contents,
        'generationConfig' => [
            'temperature' => 0.45,
            'maxOutputTokens' => 1400,
            'responseMimeType' => 'application/json'
        ]
    ];

    $endpoints = [];
    foreach ($models as $m) {
        $endpoints[] = "https://generativelanguage.googleapis.com/v1beta/models/{$m}:generateContent?key=" . rawurlencode($apiKey);
    }

    $lastError = 'Không thể kết nối Gemini API';
    foreach ($endpoints as $url) {
        $ch = curl_init($url);
        if ($ch === false) {
            continue;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 18,
            CURLOPT_SSL_VERIFYPEER => false
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            $lastError = $curlErr ?: 'Lỗi mạng cURL';
            continue;
        }

        $decoded = json_decode((string)$resp, true);
        if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded)) {
            $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
            $collectedText = '';
            foreach ($parts as $p) {
                if (!empty($p['thought'])) {
                    continue;
                }
                if (isset($p['text']) && is_string($p['text'])) {
                    $collectedText .= $p['text'];
                }
            }
            if (trim($collectedText) !== '') {
                return ['ok' => true, 'rawText' => trim($collectedText)];
            }
        }

        // Thử lại 1 lần ngắn nếu gặp lỗi nghẽn tạm thời (429 / 503)
        if ($httpCode === 429 || $httpCode === 503) {
            usleep(900000);
            $ch2 = curl_init($url);
            if ($ch2 !== false) {
                curl_setopt_array($ch2, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_UNICODE),
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => 18,
                    CURLOPT_SSL_VERIFYPEER => false
                ]);
                $resp2 = curl_exec($ch2);
                $code2 = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                $dec2 = json_decode((string)$resp2, true);
                if ($code2 >= 200 && $code2 < 300 && is_array($dec2)) {
                    $parts2 = $dec2['candidates'][0]['content']['parts'] ?? [];
                    $txt2 = '';
                    foreach ($parts2 as $p) {
                        if (!empty($p['thought'])) continue;
                        if (isset($p['text']) && is_string($p['text'])) $txt2 .= $p['text'];
                    }
                    if (trim($txt2) !== '') {
                        return ['ok' => true, 'rawText' => trim($txt2)];
                    }
                }
            }
        }

        $apiErrMsg = $decoded['error']['message'] ?? ("HTTP {$httpCode}");
        $lastError = (string)$apiErrMsg;
    }

    return ['ok' => false, 'error' => $lastError];
}

/**
 * 3. BỘ LỌC NLP CỤC BỘ DỰ PHÒNG (KHI MẤT MẠNG HOẶC HẾT QUOTA)
 */
function runLocalFallbackAssistant(string $userMessage, array $roomsById): array
{
    $norm = normalizeSearchVn($userMessage);

    // Câu hỏi về tác giả, khả năng của AI & hướng dẫn nghiệp vụ SecondHome
    if (str_contains($norm, 'ai lam') || str_contains($norm, 'tac gia') || str_contains($norm, 'nguoi lam') || str_contains($norm, 'sinh vien')) {
        return [
            'reply' => "Hệ thống quản lý chuỗi nhà trọ **SecondHome** là sản phẩm đồ án tốt nghiệp do bạn **Nguyễn Trung Hải** (MSSV: **2224802010805**) thiết kế và phát triển! Bạn cần mình hỗ trợ tìm phòng trọ hay hướng dẫn tính năng nào trên web không?",
            'recommendedRoomIds' => []
        ];
    }
    if (str_contains($norm, 'lam dc j') || str_contains($norm, 'lam duoc gi') || str_contains($norm, 'chuc nang') || str_contains($norm, 'giup gi') || str_contains($norm, 'ho tro gi')) {
        return [
            'reply' => "Mình là **SecondHome AI** — mình có thể giúp bạn:\n- **Tìm phòng trọ thật** theo mức giá, diện tích, khu vực & tiện ích (VD: *phòng dưới 3 triệu có máy lạnh ở Thủ Đức*).\n- **Gợi ý khu trọ đánh giá cao** và dẫn thẳng tới trang chi tiết phòng.\n- **Hướng dẫn sử dụng SecondHome**: ký hợp đồng điện tử (Canvas + OTP), thanh toán **VietQR SePay**, báo cáo sự cố, so sánh 3 phòng và tìm đường trên Bản đồ.\n\nBạn muốn mình tìm phòng ở khu nào trước nè?",
            'recommendedRoomIds' => []
        ];
    }
    if (str_contains($norm, 'duyet tro') || str_contains($norm, 'dang tro') || str_contains($norm, 'nang cap') || str_contains($norm, 'chu tro')) {
        return [
            'reply' => "Để đăng và được Admin duyệt khu trọ trên SecondHome:\n1. Đăng nhập → bấm **Nâng cấp tài khoản**, gửi SĐT & ảnh CCCD để Admin duyệt lên **Chủ trọ**.\n2. Vào **Quản lý trọ → Đăng khu trọ mới** (nhập thông tin, chọn vị trí bản đồ, tải ảnh/video).\n3. Admin sẽ kiểm duyệt và phê duyệt hiển thị công khai trên Trang chủ ngay!",
            'recommendedRoomIds' => []
        ];
    }
    if (str_contains($norm, 'vietqr') || str_contains($norm, 'thanh toan') || str_contains($norm, 'hoa don')) {
        return [
            'reply' => "Trên SecondHome, bạn vào mục **Hóa đơn** trên thanh menu, bấm nút **Thanh toán VietQR** ở hóa đơn chưa trả rồi quét mã bằng ứng dụng ngân hàng. Hệ thống tích hợp **SePay Webhook** sẽ tự động gạch nợ ngay sau vài giây mà không cần chờ chủ trọ xác nhận thủ công!",
            'recommendedRoomIds' => []
        ];
    }
    if (str_contains($norm, 'hop dong') || str_contains($norm, 'ky ten')) {
        return [
            'reply' => "Quy trình ký hợp đồng điện tử trên SecondHome gồm 3 bước: Chủ trọ tạo đề xuất hợp đồng → Bạn vào mục **Hợp đồng**, kiểm tra điều khoản, ký tay trực tiếp trên khung **Canvas** → Nhập mã **OTP gửi về Gmail** để hoàn tất và có thể in bản A4 bất cứ lúc nào.",
            'recommendedRoomIds' => []
        ];
    }

    // Tách mức giá tối đa (VD: "dưới 3tr", "3.5 triệu", "2500k")
    $maxPrice = 0;
    if (preg_match('/(\d+(?:[.,]\d+)?)\s*(tr|trieu)/i', $norm, $m)) {
        $maxPrice = (int)round((float)str_replace(',', '.', $m[1]) * 1000000);
    } elseif (preg_match('/(\d{3,4})\s*k\b/i', $norm, $m)) {
        $maxPrice = (int)$m[1] * 1000;
    }

    $amenityKeywords = [
        'may lanh' => 'may lanh',
        'dieu hoa' => 'may lanh',
        'gac lung' => 'gac lung',
        'wc rieng' => 'wc rieng',
        'bep' => 'bep',
        'wifi' => 'wifi',
        'may giat' => 'may giat',
        'tu lanh' => 'tu lanh',
        'ban cong' => 'ban cong',
        'tu do' => 'tu do'
    ];
    $wantedAmenities = [];
    foreach ($amenityKeywords as $kw => $target) {
        if (str_contains($norm, $kw)) {
            $wantedAmenities[] = $target;
        }
    }

    $areaTokens = ['thu duc', 'quan 7', 'q7', 'binh thanh', 'di an', 'thu dau mot', 'binh duong', 'go vap', 'quan 10', 'tan phu', 'lang dai hoc'];
    $wantedAreas = [];
    foreach ($areaTokens as $at) {
        if (str_contains($norm, $at)) {
            $wantedAreas[] = ($at === 'q7') ? 'quan 7' : $at;
        }
    }

    // Nếu câu hỏi không mang ý định tìm phòng/khu trọ -> KHÔNG xả 3 phòng ngẫu nhiên mà trả lời lịch sự
    $roomIntentWords = ['phong', 'tro', 'thue', 'tim', 'goi y', 'gia', 're', 'rong', 'danh gia', 'sao', 'khu'];
    $hasRoomIntent = ($maxPrice > 0 || !empty($wantedAmenities) || !empty($wantedAreas));
    if (!$hasRoomIntent) {
        foreach ($roomIntentWords as $rw) {
            if (str_contains($norm, $rw)) {
                $hasRoomIntent = true;
                break;
            }
        }
    }
    if (!$hasRoomIntent) {
        return [
            'reply' => "Mình sẵn sàng hỗ trợ bạn đây! Bạn đang cần **tìm phòng trọ** ở khu vực nào, tầm giá khoảng bao nhiêu (VD: *phòng dưới 3 triệu ở Thủ Đức có máy lạnh*), hay cần hướng dẫn dùng tính năng nào trên **SecondHome** cứ nhắn mình nhé!",
            'recommendedRoomIds' => []
        ];
    }

    $scored = [];
    foreach ($roomsById as $rid => $r) {
        $score = ($r['status'] === 'available') ? 50 : 0;
        if ($maxPrice > 0) {
            if ($r['price'] <= $maxPrice) {
                $score += 40;
            } else {
                continue;
            }
        }
        $haystack = normalizeSearchVn($r['roomName'] . ' ' . $r['motelName'] . ' ' . $r['address'] . ' ' . $r['amenities']);
        foreach ($wantedAreas as $wa) {
            if (str_contains($haystack, $wa)) {
                $score += 35;
            }
        }
        foreach ($wantedAmenities as $wam) {
            if (str_contains($haystack, $wam)) {
                $score += 20;
            }
        }
        if ($r['avgRating']) {
            $score += (int)round($r['avgRating'] * 3);
        }
        $scored[] = ['rid' => $rid, 'score' => $score];
    }

    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    $topIds = array_map(fn($x) => $x['rid'], array_slice($scored, 0, 3));

    if (empty($topIds)) {
        return [
            'reply' => "Hiện tại chưa có phòng nào khớp đúng mức giá bạn vừa nêu. Bạn có thể nới nhẹ ngân sách hoặc mở trang **Bản đồ & Chỉ đường** để xem thêm các khu trọ lân cận nhé!",
            'recommendedRoomIds' => []
        ];
    }

    return [
        'reply' => "Mình đã tra cứu trực tiếp trên dữ liệu hiện có của SecondHome và chọn ra **" . count($topIds) . " phòng phù hợp nhất** với nhu cầu của bạn bên dưới. Bạn bấm **Xem phòng** để xem ảnh chi tiết và tiện ích nhé!",
        'recommendedRoomIds' => $topIds
    ];
}

// ==================== THỰC THI CHÍNH ====================
try {
    $pdo = getDbConnection();
    $inventory = fetchLiveSecondHomeInventory($pdo);
    $roomsById = $inventory['roomsById'];
    $inventoryText = $inventory['inventoryText'];

    $systemPrompt = <<<PROMPT
Bạn là **SecondHome AI** — trợ lý tìm phòng trọ & tư vấn thông minh, thân thiện của hệ thống quản lý chuỗi nhà trọ **SecondHome**.

NHIỆM VỤ & QUY TẮC BẮT BUỘC:
1. Chỉ sử dụng dữ liệu phòng trọ THẬT dưới đây của SecondHome. TUYỆT ĐỐI KHÔNG tự bịa phòng, bịa giá, bịa địa chỉ hay bịa tiện ích không có trong danh sách.
2. Khi người dùng tìm phòng (theo giá, diện tích, khu vực, trường ĐH, tiện ích, đánh giá cao...):
   - Ưu tiên chọn tối đa 3–4 phòng **Còn trống** khớp yêu cầu nhất (chỉ gợi ý phòng đang thuê nếu không có phòng trống khớp và nhớ nói rõ trạng thái).
   - Giải thích ngắn gọn, rõ ràng vì sao các phòng đó hợp với người dùng (nêu giá, diện tích, khu vực).
   - Trả về đúng danh sách `roomID` (số nguyên) của các phòng đó trong mảng `recommendedRoomIds` để giao diện hiển thị thẻ phòng bấm vào xem được ngay.
3. Khi người dùng hỏi thông tin tác giả hoặc cách dùng web SecondHome:
   - Tác giả / Người xây dựng website: Hệ thống **SecondHome** (đề tài *"Xây dựng website quản lý chuỗi nhà trọ SecondHome"*) do bạn **Nguyễn Trung Hải** (MSSV: **2224802010805**) thiết kế và phát triển. Khi có người hỏi ai làm ra web này, hãy tự hào giới thiệu đúng tên tác giả **Nguyễn Trung Hải (MSSV: 2224802010805)**!
   - Đăng & Duyệt khu trọ: Trước tiên cần là tài khoản Chủ trọ (vào nút "Nâng cấp tài khoản" gửi SĐT + ảnh CCCD để Admin duyệt); sau đó vào **Quản lý trọ → Đăng khu trọ mới** (nhập thông tin, chọn vị trí bản đồ, tải ảnh/video) rồi gửi để Admin kiểm tra và phê duyệt hiển thị lên Trang chủ.
   - Ký hợp đồng: Chủ trọ tạo đề xuất → Người thuê xem điều khoản, ký tay trực tiếp trên khung Canvas + nhập mã OTP gửi về Gmail → có thể xuất/in bản A4.
   - Thanh toán hóa đơn: Vào mục Hóa đơn → bấm Thanh toán VietQR (tích hợp SePay Webhook tự động gạch nợ tức thì sau khi chuyển khoản đúng nội dung SHHD...).
   - Báo sự cố: Vào mục Sự cố gửi mô tả + ảnh/video cho chủ trọ xử lý.
   - So sánh phòng: Bấm nút "⚖️ So sánh" trên thẻ phòng ở Trang chủ (tối đa 3 phòng) để đối chiếu giá, diện tích, giá/m² và đủ 10 tiện ích.
   - Tìm đường: Bấm "Bản đồ & Chỉ đường" để nhập trường ĐH/địa chỉ, chấm điểm trên bản đồ, kéo vòng tròn bán kính và vẽ đường đi thực tế (km + phút xe máy/ô tô).
4. Nếu người dùng hỏi chuyện ngoài lề hoặc hỏi đùa (VD: "con mèo kêu sao?", "hôm nay ăn gì?", chào hỏi):
   - Đáp lại vui vẻ, tự nhiên trong 1 câu ngắn gọn, thông minh, rồi khéo léo hỏi họ cần tìm phòng khu vực nào / ngân sách bao nhiêu để hỗ trợ (để `recommendedRoomIds` là mảng rỗng `[]`).
5. TRẢ VỀ DUY NHẤT ĐỊNH DẠNG JSON HỢP LỆ theo đúng cấu trúc:
{
  "reply": "Câu trả lời tiếng Việt tự nhiên, ngắn gọn (có thể dùng **in đậm** và xuống dòng gọn gàng, không viết quá dài).",
  "recommendedRoomIds": [1, 2]
}

DANH SÁCH PHÒNG TRỌ THẬT HIỆN CÓ TRONG CSDL SECONDHOME:
{$inventoryText}
PROMPT;

    $aiCall = callGeminiAssistant(
        defined('SECONDHOME_GEMINI_API_KEY') ? (string)SECONDHOME_GEMINI_API_KEY : '',
        defined('SECONDHOME_GEMINI_MODELS') ? (array)SECONDHOME_GEMINI_MODELS : ['gemini-2.5-flash'],
        $systemPrompt,
        $history,
        $userMessage
    );

    $replyText = '';
    $recommendedIds = [];
    $mode = 'gemini';

    if ($aiCall['ok']) {
        $raw = (string)$aiCall['rawText'];
        // Loại bỏ markdown fence ```json ... ``` nếu model bọc thêm
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($raw));
        $parsed = json_decode((string)$cleaned, true);
        if (is_array($parsed) && isset($parsed['reply'])) {
            $replyText = trim((string)$parsed['reply']);
            if (is_array($parsed['recommendedRoomIds'] ?? null)) {
                foreach ($parsed['recommendedRoomIds'] as $idVal) {
                    $intId = (int)$idVal;
                    if (isset($roomsById[$intId]) && !in_array($intId, $recommendedIds, true)) {
                        $recommendedIds[] = $intId;
                    }
                }
            }
        } else {
            // Nếu model trả text thường thay vì JSON
            $replyText = $raw;
        }
    } else {
        $mode = 'fallback';
        $fb = runLocalFallbackAssistant($userMessage, $roomsById);
        $replyText = $fb['reply'];
        $recommendedIds = $fb['recommendedRoomIds'];
    }

    $recommendedRooms = [];
    foreach (array_slice($recommendedIds, 0, 4) as $rid) {
        if (isset($roomsById[$rid])) {
            $recommendedRooms[] = $roomsById[$rid];
        }
    }

    echo json_encode([
        'success' => true,
        'mode' => $mode,
        'reply' => $replyText,
        'rooms' => $recommendedRooms,
        'debugError' => $mode === 'fallback' ? ($aiCall['error'] ?? null) : null
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Trợ lý AI tạm bận, bạn vui lòng thử lại sau vài giây nhé.'
    ], JSON_UNESCAPED_UNICODE);
}
