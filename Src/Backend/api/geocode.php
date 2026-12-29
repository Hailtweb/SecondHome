<?php
/**
 * SecondHome - Unified Vietnam Geocoding & Fuzzy Landmark Search API
 * File: Src/Backend/api/geocode.php
 * - Không phát sinh bảng CSDL mới (giữ nguyên 17 bảng 3NF), cache JSON tại Data/geocode_cache.json (đã chặn truy cập qua Data/.htaccess)
 * - Kết hợp 3 tầng:
 *   1. (Tùy chọn) Goong Maps API Việt Nam nếu cấu hình GOONG_API_KEY
 *   2. Kho địa danh trọng điểm Việt Nam tích hợp sẵn (65+ Trường ĐH & Cơ sở 1/2/3, Bệnh viện, KCN, TTTM, Bến xe, Sân bay) kèm Fuzzy sửa lỗi chính tả tiếng Việt
 *   3. Server-side OpenStreetMap Nominatim (có User-Agent chuẩn chính sách OSM, không bị chặn 429 ở trình duyệt) + ArcGIS Street/POI cho mọi tên đường & địa chỉ bất kỳ
 */

header('Content-Type: application/json; charset=UTF-8');

// Nạp Goong Maps REST API Key từ cấu hình cục bộ (để trống sẽ tự dùng tầng dự phòng OpenStreetMap/ArcGIS + Fuzzy)
if (is_file(__DIR__ . '/../config/secrets.local.php')) {
    require_once __DIR__ . '/../config/secrets.local.php';
}
if (!defined('GOONG_API_KEY')) {
    define('GOONG_API_KEY', getenv('GOONG_API_KEY') ?: '');
}

$cacheFile = dirname(__DIR__, 3) . '/Data/geocode_cache.json';

function loadGeocodeCache(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $raw = @file_get_contents($file);
    if (!$raw) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function saveGeocodeCache(string $file, array $cache): void
{
    if (count($cache) > 1200) {
        $cache = array_slice($cache, -1000, null, true);
    }
    @file_put_contents($file, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

function normalizeVn(string $str): string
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
    $str = strtr($str, $map);
    $str = preg_replace('/[^a-z0-9\s]/', ' ', $str);
    $str = preg_replace('/\s+/', ' ', $str);
    return trim((string)$str);
}

function expandAbbrevVn(string $q): string
{
    $q = trim($q);
    $q = preg_replace('/^(đh|dh)\b/iu', 'Đại học', $q);
    $q = preg_replace('/^(cđ|cd)\b/iu', 'Cao đẳng', $q);
    $q = preg_replace('/^(hv)\b/iu', 'Học viện', $q);
    $q = preg_replace('/^(kcn)\b/iu', 'Khu công nghiệp', $q);
    $q = preg_replace('/^(bv)\b/iu', 'Bệnh viện', $q);
    $q = preg_replace('/\bcs\s*([1-9])\b/iu', 'cơ sở $1', $q);
    return trim((string)$q);
}

function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $R = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * (sin($dLng / 2) ** 2);
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

function httpGetJson(string $url, int $timeoutSec = 3): ?array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => $timeoutSec,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Accept-Language: vi,en;q=0.8'
        ],
        CURLOPT_USERAGENT => 'SecondHome-BoardingHouseApp/1.0 (contact: support@secondhome.local)'
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $code < 200 || $code >= 300) {
        return null;
    }
    $decoded = json_decode((string)$body, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Danh mục Địa danh Trọng điểm (Trường ĐH đủ các cơ sở, Bệnh viện, KCN, TTTM, Bến xe, Sân bay)
 * Hỗ trợ tìm tức thì (0ms) + chịu được lỗi gõ nhầm chính tả tiếng Việt (VD: "thủ lợi" -> "Thủy Lợi")
 */
function getVietnamCuratedLandmarks(): array
{
    return [
        // === BÌNH DƯƠNG ===
        ['title' => 'Trường Đại học Bình Dương (BDU)', 'subtitle' => '504 Đại lộ Bình Dương, Hiệp Thành, TP. Thủ Dầu Một, Bình Dương', 'lat' => 10.9912, 'lng' => 106.6558, 'aliases' => 'bdu dai hoc binh duong'],
        ['title' => 'Trường Đại học Thủ Dầu Một (TDMU)', 'subtitle' => '06 Trần Văn Ơn, Phú Hòa, TP. Thủ Dầu Một, Bình Dương', 'lat' => 10.9805, 'lng' => 106.6745, 'aliases' => 'tdmu dai hoc thu dau mot'],
        ['title' => 'Trường Đại học Quốc tế Miền Đông (EIU)', 'subtitle' => 'Nam Kỳ Khởi Nghĩa, Hòa Phú, Thành phố mới Bình Dương', 'lat' => 11.0531, 'lng' => 106.6661, 'aliases' => 'eiu quoc te mien dong'],
        ['title' => 'Trường Đại học Việt Đức (VGU)', 'subtitle' => 'Đường Vành Đai 4, Thới Hòa, Bến Cát, Bình Dương', 'lat' => 11.1075, 'lng' => 106.6143, 'aliases' => 'vgu dai hoc viet duc'],
        ['title' => 'Trường Đại học Kinh tế - Kỹ thuật Bình Dương (BETU)', 'subtitle' => '333 Thuận Giao 16, Thuận Giao, Thuận An, Bình Dương', 'lat' => 10.9576, 'lng' => 106.7118, 'aliases' => 'betu kinh te ky thuat binh duong'],
        ['title' => 'Trường Đại học Thủy Lợi - Cơ sở Bình Dương', 'subtitle' => 'An Thạnh, TP. Thuận An, Bình Dương', 'lat' => 10.9495, 'lng' => 106.6915, 'aliases' => 'thuy loi binh duong thu loi binh duong'],
        ['title' => 'Bệnh viện Quốc tế Becamex (BIH)', 'subtitle' => 'Đại lộ Bình Dương, Gò Cát, Lái Thiêu, Thuận An, Bình Dương', 'lat' => 10.9068, 'lng' => 106.7019, 'aliases' => 'benh vien becamex bih becamex international hospital'],
        ['title' => 'Tòa nhà Becamex Tower', 'subtitle' => '230 Đại lộ Bình Dương, Phú Hòa, TP. Thủ Dầu Một, Bình Dương', 'lat' => 10.9774, 'lng' => 106.6703, 'aliases' => 'becamex tower trung tam thuong mai becamex'],
        ['title' => 'Bệnh viện Đa khoa Mỹ Phước (Becamex)', 'subtitle' => 'Đường TC3, Mỹ Phước, Bến Cát, Bình Dương', 'lat' => 11.1168, 'lng' => 106.6097, 'aliases' => 'benh vien my phuoc becamex'],
        ['title' => 'Bệnh viện Đa khoa Tỉnh Bình Dương', 'subtitle' => '05 Phạm Ngọc Thạch, Hiệp Thành, TP. Thủ Dầu Một, Bình Dương', 'lat' => 10.9972, 'lng' => 106.6572, 'aliases' => 'benh vien tinh binh duong da khoa binh duong'],
        ['title' => 'AEON Mall Bình Dương Canary', 'subtitle' => '01 Đại lộ Bình Dương, Thuận Giao, Thuận An, Bình Dương', 'lat' => 10.9315, 'lng' => 106.7126, 'aliases' => 'aeon binh duong sieu thi aeon'],
        ['title' => 'Khu công nghiệp VSIP 1 Bình Dương', 'subtitle' => 'Số 8 Hữu Nghị, Bình Hòa, Thuận An, Bình Dương', 'lat' => 10.9235, 'lng' => 106.7261, 'aliases' => 'kcn vsip 1 viet nam singapore'],
        ['title' => 'Khu công nghiệp VSIP 2 Bình Dương', 'subtitle' => 'Hòa Phú, Thủ Dầu Một / Tân Uyên, Bình Dương', 'lat' => 11.0694, 'lng' => 106.6872, 'aliases' => 'kcn vsip 2'],
        ['title' => 'Khu công nghiệp Sóng Thần 1 & 2', 'subtitle' => 'TP. Dĩ An, Bình Dương', 'lat' => 10.8936, 'lng' => 106.7463, 'aliases' => 'kcn song than di an'],
        ['title' => 'Khu công nghiệp Mỹ Phước 1 - 2 - 3', 'subtitle' => 'TX. Bến Cát, Bình Dương', 'lat' => 11.1197, 'lng' => 106.6085, 'aliases' => 'kcn my phuoc ben cat becamex'],

        // === TP. HỒ CHÍ MINH — CÁC TRƯỜNG ĐẠI HỌC & HỌC VIỆN ===
        ['title' => 'Trường Đại học Thủy Lợi - Phân hiệu TP.HCM (Cơ sở 2)', 'subtitle' => '02 Trường Sa, Phường 17, Quận Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.7932, 'lng' => 106.7051, 'aliases' => 'tlu dai hoc thuy loi co so 2 dai hoc thu loi co so 2 phan hieu thuy loi'],
        ['title' => 'Trường Đại học Tôn Đức Thắng (TDTU - Cơ sở Quận 7)', 'subtitle' => '19 Nguyễn Hữu Thọ, Tân Phong, Quận 7, TP. Hồ Chí Minh', 'lat' => 10.7326, 'lng' => 106.6997, 'aliases' => 'tdtu ton duc thang quan 7'],
        ['title' => 'Trường Đại học RMIT Việt Nam (Cơ sở Nam Sài Gòn)', 'subtitle' => '702 Nguyễn Văn Linh, Tân Phong, Quận 7, TP. Hồ Chí Minh', 'lat' => 10.7294, 'lng' => 106.6939, 'aliases' => 'rmit quan 7 nam sai gon'],
        ['title' => 'Trường Đại học Công nghệ TP.HCM (HUTECH - Cơ sở Bình Thạnh)', 'subtitle' => '475A Điện Biên Phủ, Phường 25, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.8017, 'lng' => 106.7144, 'aliases' => 'hutech binh thanh saigon campus co so 1'],
        ['title' => 'Trường Đại học Công nghệ TP.HCM (HUTECH - Khu CNC Thủ Đức)', 'subtitle' => 'Xa lộ Hà Nội, Khu Công nghệ cao, Hiệp Phú, TP. Thủ Đức', 'lat' => 10.8552, 'lng' => 106.7854, 'aliases' => 'hutech thu duc khu cnc co so 2 thu duc campus'],
        ['title' => 'Trường Đại học FPT TP.HCM', 'subtitle' => 'Đường D1, Khu Công nghệ cao, Long Thạnh Mỹ, TP. Thủ Đức', 'lat' => 10.8412, 'lng' => 106.8099, 'aliases' => 'fptu dai hoc fpt thu duc khu cnc'],
        ['title' => 'Trường Đại học Giao thông Vận tải TP.HCM (UTH - Cơ sở 1)', 'subtitle' => '02 Võ Oanh, Phường 25, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.8045, 'lng' => 106.7166, 'aliases' => 'uth gtvt giao thong van tai binh thanh'],
        ['title' => 'Phân hiệu Trường ĐH Giao thông Vận tải tại TP.HCM (UTC2)', 'subtitle' => '450-451 Lê Văn Việt, Tăng Nhơn Phú A, TP. Thủ Đức', 'lat' => 10.8456, 'lng' => 106.7946, 'aliases' => 'utc2 gtvt co so 2 thu duc le van viet'],
        ['title' => 'Trường Đại học Ngoại thương Cơ sở II (FTU2)', 'subtitle' => '15 Đường D5, Phường 25, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.8068, 'lng' => 106.7131, 'aliases' => 'ftu2 ngoai thuong co so 2 binh thanh'],
        ['title' => 'Trường Đại học Kinh tế - Tài chính TP.HCM (UEF)', 'subtitle' => '141-145 Điện Biên Phủ, Phường 15, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.7975, 'lng' => 106.7037, 'aliases' => 'uef kinh te tai chinh'],
        ['title' => 'Trường Đại học Quốc tế Hồng Bàng (HIU)', 'subtitle' => '215 Điện Biên Phủ, Phường 15, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.7997, 'lng' => 106.7069, 'aliases' => 'hiu quoc te hong bang'],
        ['title' => 'Trường Đại học Văn Lang (Cơ sở 3)', 'subtitle' => '69/68 Đặng Thùy Trâm, Phường 13, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.8275, 'lng' => 106.6997, 'aliases' => 'vlu van lang co so 3 binh thanh go vap'],
        ['title' => 'Trường Đại học Công nghiệp TP.HCM (IUH)', 'subtitle' => '12 Nguyễn Văn Bảo, Phường 4, Gò Vấp, TP. Hồ Chí Minh', 'lat' => 10.8222, 'lng' => 106.6875, 'aliases' => 'iuh cong nghiep go vap'],
        ['title' => 'Trường Đại học Bách Khoa - ĐHQG TP.HCM (Cơ sở 1 Quận 10)', 'subtitle' => '268 Lý Thường Kiệt, Phường 14, Quận 10, TP. Hồ Chí Minh', 'lat' => 10.7721, 'lng' => 106.6579, 'aliases' => 'hcmut bach khoa quan 10 co so 1 ly thuong kiet'],
        ['title' => 'Trường Đại học Bách Khoa - ĐHQG TP.HCM (Cơ sở 2 Làng ĐH)', 'subtitle' => 'Khu đô thị ĐHQG, Đông Hòa, Dĩ An / TP. Thủ Đức', 'lat' => 10.8806, 'lng' => 106.8054, 'aliases' => 'hcmut bach khoa co so 2 di an lang dai hoc'],
        ['title' => 'Trường Đại học Công nghệ Thông tin - ĐHQG TP.HCM (UIT)', 'subtitle' => 'Khu phố 6, Linh Trung, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8700, 'lng' => 106.8031, 'aliases' => 'uit cong nghe thong tin lang dai hoc'],
        ['title' => 'Trường Đại học Khoa học Tự nhiên - ĐHQG TP.HCM (Cơ sở 1 Quận 5)', 'subtitle' => '227 Nguyễn Văn Cừ, Phường 4, Quận 5, TP. Hồ Chí Minh', 'lat' => 10.7629, 'lng' => 106.6822, 'aliases' => 'hcmus khoa hoc tu nhien co so 1 quan 5'],
        ['title' => 'Trường Đại học Khoa học Tự nhiên - ĐHQG TP.HCM (Cơ sở 2 Thủ Đức)', 'subtitle' => 'Khu đô thị ĐHQG, Linh Trung, TP. Thủ Đức', 'lat' => 10.8758, 'lng' => 106.7991, 'aliases' => 'hcmus khoa hoc tu nhien co so 2 lang dai hoc'],
        ['title' => 'Trường Đại học KHXH & Nhân văn - ĐHQG TP.HCM (Cơ sở 1 Quận 1)', 'subtitle' => '10-12 Đinh Tiên Hoàng, Bến Nghé, Quận 1, TP. Hồ Chí Minh', 'lat' => 10.7859, 'lng' => 106.7027, 'aliases' => 'ussh nhan van co so 1 quan 1'],
        ['title' => 'Trường Đại học KHXH & Nhân văn - ĐHQG TP.HCM (Cơ sở 2 Thủ Đức)', 'subtitle' => 'Khu đô thị ĐHQG, Linh Trung, TP. Thủ Đức', 'lat' => 10.8731, 'lng' => 106.8021, 'aliases' => 'ussh nhan van co so 2 lang dai hoc'],
        ['title' => 'Trường Đại học Quốc tế - ĐHQG TP.HCM (HCMIU)', 'subtitle' => 'Khu phố 6, Linh Trung, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8776, 'lng' => 106.8016, 'aliases' => 'hcmiu dai hoc quoc te lang dai hoc'],
        ['title' => 'Trường Đại học Kinh tế - Luật - ĐHQG TP.HCM (UEL)', 'subtitle' => '669 Quốc lộ 1A, Linh Xuân, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8708, 'lng' => 106.7782, 'aliases' => 'uel kinh te luat thu duc'],
        ['title' => 'Trường Đại học Nông Lâm TP.HCM (NLU)', 'subtitle' => 'Khu phố 6, Linh Trung, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8712, 'lng' => 106.7918, 'aliases' => 'nlu nong lam thu duc'],
        ['title' => 'Trường Đại học Sư phạm Kỹ thuật TP.HCM (HCMUTE)', 'subtitle' => '01 Võ Văn Ngân, Linh Chiểu, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8507, 'lng' => 106.7719, 'aliases' => 'hcmute spkt su pham ky thuat vo van ngan'],
        ['title' => 'Trường Đại học Ngân hàng TP.HCM (HUB - Cơ sở Thủ Đức)', 'subtitle' => '56 Hoàng Diệu 2, Linh Chiểu, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8591, 'lng' => 106.7634, 'aliases' => 'hub ngan hang thu duc hoang dieu 2'],
        ['title' => 'Học viện Công nghệ Bưu chính Viễn thông Cơ sở TP.HCM (PTIT)', 'subtitle' => '97 Man Thiện, Hiệp Phú, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8479, 'lng' => 106.7866, 'aliases' => 'ptit buu chinh vien thong man thien co so 2'],
        ['title' => 'Trường Đại học Kinh tế TP.HCM (UEH - Cơ sở Quận 10)', 'subtitle' => '279 Nguyễn Tri Phương, Phường 5, Quận 10, TP. Hồ Chí Minh', 'lat' => 10.7611, 'lng' => 106.6683, 'aliases' => 'ueh kinh te tphcm co so b quan 10'],
        ['title' => 'Trường Đại học Kinh tế TP.HCM (UEH - Cơ sở Quận 3)', 'subtitle' => '59C Nguyễn Đình Chiểu, Quận 3, TP. Hồ Chí Minh', 'lat' => 10.7826, 'lng' => 106.6948, 'aliases' => 'ueh kinh te tphcm co so a quan 3'],
        ['title' => 'Trường Đại học Kinh tế TP.HCM (UEH - Cơ sở Nguyễn Văn Linh)', 'subtitle' => 'Khu chức năng 15, Phong Phú, Bình Chánh, TP. Hồ Chí Minh', 'lat' => 10.7063, 'lng' => 106.6416, 'aliases' => 'ueh nguyen van linh co so n'],
        ['title' => 'Trường Đại học Mở TP.HCM (OU)', 'subtitle' => '97 Võ Văn Tần, Quận 3 / 371 Nguyễn Kiệm, Gò Vấp', 'lat' => 10.7763, 'lng' => 106.6903, 'aliases' => 'ou dai hoc mo tphcm'],
        ['title' => 'Trường Đại học Sư phạm TP.HCM (HCMUE)', 'subtitle' => '280 An Dương Vương, Phường 4, Quận 5, TP. Hồ Chí Minh', 'lat' => 10.7613, 'lng' => 106.6822, 'aliases' => 'hcmue su pham tphcm quan 5'],
        ['title' => 'Trường Đại học Sài Gòn (SGU)', 'subtitle' => '273 An Dương Vương, Phường 3, Quận 5, TP. Hồ Chí Minh', 'lat' => 10.7599, 'lng' => 106.6822, 'aliases' => 'sgu dai hoc sai gon'],
        ['title' => 'Trường Đại học Y Dược TP.HCM (UMP)', 'subtitle' => '217 Hồng Bàng, Phường 11, Quận 5, TP. Hồ Chí Minh', 'lat' => 10.7554, 'lng' => 106.6646, 'aliases' => 'ump dai hoc y duoc quan 5'],
        ['title' => 'Trường Đại học Y khoa Phạm Ngọc Thạch (PNTU)', 'subtitle' => '02 Dương Quang Trung, Phường 12, Quận 10, TP. Hồ Chí Minh', 'lat' => 10.7728, 'lng' => 106.6656, 'aliases' => 'pntu y khoa pham ngoc thach'],
        ['title' => 'Trường Đại học Luật TP.HCM (ULAW - Cơ sở Quận 4)', 'subtitle' => '02 Nguyễn Tất Thành, Phường 13, Quận 4, TP. Hồ Chí Minh', 'lat' => 10.7674, 'lng' => 106.7064, 'aliases' => 'ulaw dai hoc luat co so 1 quan 4'],
        ['title' => 'Trường Đại học Luật TP.HCM (ULAW - Cơ sở Bình Triệu)', 'subtitle' => '123 Quốc lộ 13, Hiệp Bình Chánh, TP. Thủ Đức', 'lat' => 10.8307, 'lng' => 106.7214, 'aliases' => 'ulaw dai hoc luat co so 2 binh trieu thu duc'],
        ['title' => 'Trường Đại học Tài chính - Marketing (UFM)', 'subtitle' => '778 Nguyễn Kiệm, Phường 4, Phú Nhuận, TP. Hồ Chí Minh', 'lat' => 10.8132, 'lng' => 106.6791, 'aliases' => 'ufm tai chinh marketing'],
        ['title' => 'Trường Đại học Công Thương TP.HCM (HUIT)', 'subtitle' => '140 Lê Trọng Tấn, Tây Thạnh, Tân Phú, TP. Hồ Chí Minh', 'lat' => 10.8062, 'lng' => 106.6288, 'aliases' => 'huit hufi cong thuong cong nghiep thuc pham tan phu'],
        ['title' => 'Trường Đại học Nguyễn Tất Thành (NTTU - Quận 4)', 'subtitle' => '300A Nguyễn Tất Thành, Phường 13, Quận 4, TP. Hồ Chí Minh', 'lat' => 10.7610, 'lng' => 106.7106, 'aliases' => 'nttu nguyen tat thanh quan 4'],
        ['title' => 'Trường Đại học Nguyễn Tất Thành (NTTU - Quận 12)', 'subtitle' => '331 Quốc lộ 1A, An Phú Đông, Quận 12, TP. Hồ Chí Minh', 'lat' => 10.8601, 'lng' => 106.6948, 'aliases' => 'nttu nguyen tat thanh quan 12 an phu dong'],
        ['title' => 'Trường Đại học Ngoại ngữ - Tin học TP.HCM (HUFLIT)', 'subtitle' => '828 Sư Vạn Hạnh, Phường 13, Quận 10, TP. Hồ Chí Minh', 'lat' => 10.7762, 'lng' => 106.6675, 'aliases' => 'huflit ngoai ngu tin hoc su van hanh'],
        ['title' => 'Trường Đại học Hoa Sen (HSU)', 'subtitle' => '08 Nguyễn Văn Tráng, Bến Thành, Quận 1, TP. Hồ Chí Minh', 'lat' => 10.7704, 'lng' => 106.6924, 'aliases' => 'hsu dai hoc hoa sen'],
        ['title' => 'Trường Đại học Văn Hiến (VHU)', 'subtitle' => '613 Âu Cơ, Phú Trung, Tân Phú, TP. Hồ Chí Minh', 'lat' => 10.7834, 'lng' => 106.6426, 'aliases' => 'vhu dai hoc van hien'],
        ['title' => 'Trường Đại học Tài nguyên và Môi trường TP.HCM', 'subtitle' => '236B Lê Văn Sỹ, Phường 1, Tân Bình, TP. Hồ Chí Minh', 'lat' => 10.7966, 'lng' => 106.6669, 'aliases' => 'hcmunre tai nguyen moi truong'],
        ['title' => 'Học viện Hàng không Việt Nam (VAA)', 'subtitle' => '104 Nguyễn Văn Trỗi, Phú Nhuận / 18A Cộng Hòa, Tân Bình', 'lat' => 10.7995, 'lng' => 106.6749, 'aliases' => 'vaa hoc vien hang khong'],
        ['title' => 'Cao đẳng FPT Polytechnic TP.HCM', 'subtitle' => 'Công viên Phần mềm Quang Trung, Quận 12, TP. Hồ Chí Minh', 'lat' => 10.8538, 'lng' => 106.6278, 'aliases' => 'fpoly cao dang fpt quang trung'],
        ['title' => 'Cao đẳng Kỹ thuật Cao Thắng', 'subtitle' => '65 Huỳnh Thúc Kháng, Bến Nghé, Quận 1, TP. Hồ Chí Minh', 'lat' => 10.7716, 'lng' => 106.7013, 'aliases' => 'cao thang quan 1'],
        ['title' => 'Ký túc xá Khu A - ĐHQG TP.HCM', 'subtitle' => 'Khu đô thị ĐHQG, Đông Hòa, Dĩ An / Thủ Đức', 'lat' => 10.8781, 'lng' => 106.8063, 'aliases' => 'ktx khu a lang dai hoc'],
        ['title' => 'Ký túc xá Khu B - ĐHQG TP.HCM', 'subtitle' => 'Khu đô thị ĐHQG, Đông Hòa, Dĩ An / Thủ Đức', 'lat' => 10.8832, 'lng' => 106.7825, 'aliases' => 'ktx khu b lang dai hoc'],

        // === ĐỒNG NAI ===
        ['title' => 'Trường Đại học Lạc Hồng (LHU)', 'subtitle' => '10 Huỳnh Văn Nghệ, Bửu Long, TP. Biên Hòa, Đồng Nai', 'lat' => 10.9597, 'lng' => 106.7972, 'aliases' => 'lhu dai hoc lac hong bien hoa'],
        ['title' => 'Trường Đại học Công nghệ Đồng Nai (DNTU)', 'subtitle' => 'Nguyễn Khuyến, Trảng Dài, TP. Biên Hòa, Đồng Nai', 'lat' => 10.9854, 'lng' => 106.8632, 'aliases' => 'dntu cong nghe dong nai'],
        ['title' => 'Trường Đại học Đồng Nai (DNU)', 'subtitle' => '04 Lê Quý Đôn, Tân Hiệp, TP. Biên Hòa, Đồng Nai', 'lat' => 10.9531, 'lng' => 106.8495, 'aliases' => 'dnu dai hoc dong nai'],

        // === BỆNH VIỆN, KCN, TTTM, ĐẦU MỐI GIAO THÔNG LỚN TP.HCM ===
        ['title' => 'Bệnh viện Chợ Rẫy', 'subtitle' => '201B Nguyễn Chí Thanh, Phường 12, Quận 5, TP. Hồ Chí Minh', 'lat' => 10.7577, 'lng' => 106.6596, 'aliases' => 'bv cho ray'],
        ['title' => 'Bệnh viện Quân y 175', 'subtitle' => '786 Nguyễn Kiệm, Phường 3, Gò Vấp, TP. Hồ Chí Minh', 'lat' => 10.8178, 'lng' => 106.6795, 'aliases' => 'bv 175 quan y 175'],
        ['title' => 'Bệnh viện Từ Dũ', 'subtitle' => '284 Cống Quỳnh, Phạm Ngũ Lão, Quận 1, TP. Hồ Chí Minh', 'lat' => 10.7681, 'lng' => 106.6845, 'aliases' => 'bv tu du'],
        ['title' => 'Bệnh viện Nhân dân Gia Định', 'subtitle' => '01 Nơ Trang Long, Phường 7, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.8035, 'lng' => 106.6943, 'aliases' => 'bv gia dinh'],
        ['title' => 'Bệnh viện Đa khoa Khu vực Thủ Đức', 'subtitle' => '64 Lê Văn Chí, Linh Trung, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8580, 'lng' => 106.7745, 'aliases' => 'bv thu duc'],
        ['title' => 'Landmark 81 (Vinhomes Central Park)', 'subtitle' => '720A Điện Biên Phủ, Phường 22, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.7950, 'lng' => 106.7218, 'aliases' => 'landmark 81 vinhomes binh thanh'],
        ['title' => 'Khu Công nghệ cao TP.HCM (SHTP)', 'subtitle' => 'Xa lộ Hà Nội, Hiệp Phú, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8522, 'lng' => 106.7972, 'aliases' => 'khu cnc thu duc shtp'],
        ['title' => 'Công viên Phần mềm Quang Trung (QTSC)', 'subtitle' => 'Tân Chánh Hiệp, Quận 12, TP. Hồ Chí Minh', 'lat' => 10.8551, 'lng' => 106.6285, 'aliases' => 'qtsc phan mem quang trung'],
        ['title' => 'Sân bay Quốc tế Tân Sơn Nhất', 'subtitle' => 'Đường Trường Sơn, Phường 2, Tân Bình, TP. Hồ Chí Minh', 'lat' => 10.8158, 'lng' => 106.6641, 'aliases' => 'san bay tan son nhat tsn'],
        ['title' => 'Bến xe Miền Đông Mới', 'subtitle' => '501 Hoàng Hữu Nam, Long Bình, TP. Thủ Đức, TP. Hồ Chí Minh', 'lat' => 10.8789, 'lng' => 106.8148, 'aliases' => 'bx mien dong moi'],
        ['title' => 'Bến xe Miền Đông Cũ (Bình Thạnh)', 'subtitle' => '292 Đinh Bộ Lĩnh, Phường 26, Bình Thạnh, TP. Hồ Chí Minh', 'lat' => 10.8146, 'lng' => 106.7112, 'aliases' => 'bx mien dong cu binh thanh'],
        ['title' => 'Bến xe Miền Tây', 'subtitle' => '395 Kinh Dương Vương, An Lạc, Bình Tân, TP. Hồ Chí Minh', 'lat' => 10.7411, 'lng' => 106.6186, 'aliases' => 'bx mien tay'],
        ['title' => 'AEON Mall Tân Phú Celadon', 'subtitle' => '30 Tân Thắng, Sơn Kỳ, Tân Phú, TP. Hồ Chí Minh', 'lat' => 10.8015, 'lng' => 106.6177, 'aliases' => 'aeon tan phu'],
        ['title' => 'AEON Mall Bình Tân', 'subtitle' => 'Số 1 Đường số 17A, Bình Trị Đông B, Bình Tân, TP. Hồ Chí Minh', 'lat' => 10.7430, 'lng' => 106.6122, 'aliases' => 'aeon binh tan'],
        ['title' => 'TTTM Gigamall Thủ Đức', 'subtitle' => '240-242 Phạm Văn Đồng, Hiệp Bình Chánh, TP. Thủ Đức', 'lat' => 10.8277, 'lng' => 106.7214, 'aliases' => 'gigamall pham van dong']
    ];
}

/**
 * So khớp mờ (Fuzzy Token Match) chịu được sai 1 ký tự chính tả tiếng Việt (VD: "thu" ~ "thuy")
 */
function tokenMatchesFuzzy(string $qToken, array $targetWords): int
{
    $qLen = strlen($qToken);
    foreach ($targetWords as $w) {
        if ($w === $qToken) {
            return 2; // Khớp chính xác
        }
        if ($qLen >= 3 && str_starts_with($w, $qToken)) {
            return 2;
        }
    }
    // Khớp mờ sửa lỗi chính tả 1 ký tự: bắt buộc cùng chữ cái đầu và độ dài từ >= 4 (VD: "thu" <-> "thuy", không khớp nhầm "van" <-> "tan")
    if ($qLen >= 3) {
        foreach ($targetWords as $w) {
            $wLen = strlen($w);
            if (max($qLen, $wLen) >= 4 && $qToken[0] === $w[0] && abs($wLen - $qLen) <= 1 && levenshtein($qToken, $w) <= 1) {
                return 1;
            }
        }
    }
    return 0;
}

function searchCuratedLandmarksFuzzy(string $expandedQuery): array
{
    $normQ = normalizeVn($expandedQuery);
    $qTokens = array_values(array_filter(explode(' ', $normQ), fn($t) => strlen($t) >= 1));
    if (empty($qTokens)) {
        return [];
    }

    $matched = [];
    foreach (getVietnamCuratedLandmarks() as $lm) {
        $normTitle = normalizeVn($lm['title'] . ' ' . ($lm['aliases'] ?? ''));
        $normAll = normalizeVn($lm['title'] . ' ' . $lm['subtitle'] . ' ' . ($lm['aliases'] ?? ''));
        $titleWords = array_values(array_filter(explode(' ', $normTitle)));
        $allWords = array_values(array_filter(explode(' ', $normAll)));

        $exactHits = 0;
        $fuzzyHits = 0;
        $titleHits = 0;

        foreach ($qTokens as $qt) {
            $tMatch = tokenMatchesFuzzy($qt, $titleWords);
            $aMatch = $tMatch > 0 ? $tMatch : tokenMatchesFuzzy($qt, $allWords);
            if ($tMatch > 0) {
                $titleHits++;
            }
            if ($aMatch === 2) {
                $exactHits++;
            } elseif ($aMatch === 1) {
                $fuzzyHits++;
            }
        }

        $totalHits = $exactHits + $fuzzyHits;
        $ratio = $totalHits / count($qTokens);
        if ($ratio < 0.75 || $titleHits === 0) {
            continue;
        }

        // Phải có ít nhất một nửa số từ khớp vào Tên/Bí danh địa danh (tránh gõ tên đường mà nhảy ra địa danh khác chỉ vì trùng chữ "Bình Dương" ở địa chỉ)
        if (count($qTokens) >= 3 && $titleHits < 2) {
            continue;
        }

        $score = 130 + ($exactHits * 30) + ($fuzzyHits * 18) + ($titleHits * 24);
        if (str_contains(normalizeVn($lm['title']), $normQ) || str_contains($normTitle, $normQ)) {
            $score += 95;
        }
        if ($totalHits === count($qTokens)) {
            $score += 55;
        }

        $matched[] = [
            'title' => $lm['title'],
            'subtitle' => $lm['subtitle'],
            'lat' => (float)$lm['lat'],
            'lng' => (float)$lm['lng'],
            '_score' => $score
        ];
    }

    usort($matched, fn($a, $b) => $b['_score'] <=> $a['_score']);
    return array_slice($matched, 0, 5);
}

// ==================== XỬ LÝ REVERSE GEOCODING (CHẤM TRÊN BẢN ĐỒ) ====================
$action = $_GET['action'] ?? 'search';
if ($action === 'reverse') {
    $lat = (float)($_GET['lat'] ?? 0);
    $lng = (float)($_GET['lng'] ?? 0);
    if ($lat === 0.0 || $lng === 0.0) {
        echo json_encode(['success' => false, 'label' => 'Vị trí không hợp lệ']);
        exit;
    }

    $cache = loadGeocodeCache($cacheFile);
    $revKey = 'rev_' . number_format($lat, 4, '.', '') . '_' . number_format($lng, 4, '.', '');
    if (isset($cache[$revKey]['label']) && (time() - (int)($cache[$revKey]['ts'] ?? 0)) < 1209600) {
        echo json_encode(['success' => true, 'cached' => true, 'label' => (string)$cache[$revKey]['label']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $label = sprintf('Vị trí đã chấm (%.4f, %.4f)', $lat, $lng);
    $foundLabel = false;
    if (GOONG_API_KEY !== '') {
        $gRevUrl = 'https://rsapi.goong.io/Geocode?latlng=' . rawurlencode($lat . ',' . $lng) . '&api_key=' . rawurlencode(GOONG_API_KEY);
        $gRev = httpGetJson($gRevUrl, 3);
        if ($gRev && !empty($gRev['results'][0]['formatted_address'])) {
            $label = (string)$gRev['results'][0]['formatted_address'];
            $foundLabel = true;
        }
    }
    if (!$foundLabel) {
        $url = 'https://nominatim.openstreetmap.org/reverse?format=json&accept-language=vi&lat=' . rawurlencode((string)$lat) . '&lon=' . rawurlencode((string)$lng);
        $data = httpGetJson($url, 3);
        if ($data && !empty($data['display_name'])) {
            $parts = array_values(array_filter(array_map('trim', explode(',', (string)$data['display_name']))));
            $label = implode(', ', array_slice($parts, 0, 3));
            $foundLabel = true;
        }
    }
    if ($foundLabel) {
        $cache[$revKey] = ['ts' => time(), 'label' => $label];
        saveGeocodeCache($cacheFile, $cache);
    }
    echo json_encode(['success' => true, 'cached' => false, 'label' => $label], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==================== XỬ LÝ LẤY TỌA ĐỘ CHI TIẾT KHI NGƯỜI DÙNG CHỌN GỢI Ý (LAZY PLACE DETAIL) ====================
if ($action === 'place_detail') {
    $placeId = trim((string)($_GET['place_id'] ?? ''));
    if ($placeId === '') {
        echo json_encode(['success' => false, 'message' => 'Thiếu mã địa điểm (place_id).'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $cache = loadGeocodeCache($cacheFile);
    $pdKey = 'pd_' . md5($placeId);
    if (isset($cache[$pdKey]['detail']) && is_array($cache[$pdKey]['detail'])) {
        if ((time() - (int)($cache[$pdKey]['ts'] ?? 0)) < 1209600) {
            $d = $cache[$pdKey]['detail'];
            echo json_encode([
                'success' => true,
                'cached' => true,
                'lat' => (float)$d['lat'],
                'lng' => (float)$d['lng'],
                'title' => (string)($d['title'] ?? ''),
                'subtitle' => (string)($d['subtitle'] ?? '')
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    if (GOONG_API_KEY !== '') {
        $gDetailUrl = 'https://rsapi.goong.io/Place/Detail?api_key=' . rawurlencode(GOONG_API_KEY)
            . '&place_id=' . rawurlencode($placeId);
        $gDetail = httpGetJson($gDetailUrl, 3);
        $loc = $gDetail['result']['geometry']['location'] ?? null;
        if ($loc && isset($loc['lat'], $loc['lng'])) {
            $detailItem = [
                'lat' => (float)$loc['lat'],
                'lng' => (float)$loc['lng'],
                'title' => (string)($gDetail['result']['name'] ?? ''),
                'subtitle' => (string)($gDetail['result']['formatted_address'] ?? '')
            ];
            $cache[$pdKey] = [
                'ts' => time(),
                'detail' => $detailItem
            ];
            saveGeocodeCache($cacheFile, $cache);
            echo json_encode([
                'success' => true,
                'cached' => false,
                'lat' => $detailItem['lat'],
                'lng' => $detailItem['lng'],
                'title' => $detailItem['title'],
                'subtitle' => $detailItem['subtitle']
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    echo json_encode(['success' => false, 'message' => 'Không lấy được tọa độ chi tiết cho địa điểm này.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==================== XỬ LÝ TÌM ĐỊA ĐIỂM TỰ DO (SEARCH) ====================
$rawQ = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($rawQ, 'UTF-8') < 2) {
    echo json_encode(['success' => true, 'results' => []]);
    exit;
}

$expandedQ = expandAbbrevVn($rawQ);
$cacheKey = 'ac_' . normalizeVn($expandedQ);
$cache = loadGeocodeCache($cacheFile);

if (isset($cache[$cacheKey]) && is_array($cache[$cacheKey]['results'] ?? null)) {
    // Cache còn hạn 14 ngày
    if ((time() - (int)($cache[$cacheKey]['ts'] ?? 0)) < 1209600) {
        $cachedResults = $cache[$cacheKey]['results'];
        // Đính kèm luôn lat/lng nếu placeId đã được cache ở lần bấm trước
        foreach ($cachedResults as &$cr) {
            if ((!isset($cr['lat']) || $cr['lat'] === null) && !empty($cr['placeId'])) {
                $pdKey = 'pd_' . md5((string)$cr['placeId']);
                if (isset($cache[$pdKey]['detail']['lat'], $cache[$pdKey]['detail']['lng'])) {
                    $cr['lat'] = (float)$cache[$pdKey]['detail']['lat'];
                    $cr['lng'] = (float)$cache[$pdKey]['detail']['lng'];
                }
            }
        }
        unset($cr);
        echo json_encode(['success' => true, 'cached' => true, 'results' => $cachedResults], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$candidates = searchCuratedLandmarksFuzzy($expandedQ);

// Tầng ưu tiên #1: Goong Maps API Việt Nam (CHỈ gọi 1 lượt Place/AutoComplete khi đang gõ; chỉ gọi Place/Detail khi người dùng thực sự click chọn -> tiết kiệm ~85% hạn mức & nhanh hơn gấp đôi)
if (GOONG_API_KEY !== '') {
    $gAutoUrl = 'https://rsapi.goong.io/Place/AutoComplete?api_key=' . rawurlencode(GOONG_API_KEY)
        . '&location=10.8231,106.6297&radius=80&limit=6&input=' . rawurlencode($expandedQ);
    $gAuto = httpGetJson($gAutoUrl, 3);
    if ($gAuto && !empty($gAuto['predictions']) && is_array($gAuto['predictions'])) {
        $preds = array_slice($gAuto['predictions'], 0, 6);
        $goongResults = [];
        foreach ($preds as $pred) {
            $pid = (string)($pred['place_id'] ?? '');
            if ($pid === '') {
                continue;
            }
            $title = $pred['structured_formatting']['main_text'] ?? ($pred['description'] ?? $expandedQ);
            $sub = $pred['structured_formatting']['secondary_text'] ?? ($pred['description'] ?? '');
            $lat = null;
            $lng = null;
            // Nếu địa điểm này đã từng được lấy tọa độ trước đó, dùng luôn từ cache (0 lượt gọi thêm)
            $pdKey = 'pd_' . md5($pid);
            if (isset($cache[$pdKey]['detail']['lat'], $cache[$pdKey]['detail']['lng']) && (time() - (int)($cache[$pdKey]['ts'] ?? 0)) < 1209600) {
                $lat = (float)$cache[$pdKey]['detail']['lat'];
                $lng = (float)$cache[$pdKey]['detail']['lng'];
            }
            $goongResults[] = [
                'title' => (string)$title,
                'subtitle' => (string)$sub,
                'placeId' => $pid,
                'lat' => $lat,
                'lng' => $lng
            ];
        }
        if (!empty($goongResults)) {
            $cache[$cacheKey] = [
                'ts' => time(),
                'results' => $goongResults
            ];
            saveGeocodeCache($cacheFile, $cache);
            echo json_encode([
                'success' => true,
                'source' => 'goong',
                'cached' => false,
                'results' => $goongResults
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

function httpGetMultiJson(array $namedUrls, float $timeoutSec = 2.4): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($namedUrls as $key => $url) {
        $ch = curl_init($url);
        if ($ch === false) {
            continue;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => (int)round($timeoutSec * 1000),
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Accept-Language: vi,en;q=0.8'
            ],
            CURLOPT_USERAGENT => 'SecondHome-BoardingHouseApp/1.0 (contact: support@secondhome.local)'
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$key] = $ch;
    }

    $running = null;
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 0.05);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $out = [];
    foreach ($handles as $key => $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $body = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        if ($body && $code >= 200 && $code < 300) {
            $decoded = json_decode((string)$body, true);
            $out[$key] = is_array($decoded) ? $decoded : null;
        } else {
            $out[$key] = null;
        }
    }
    curl_multi_close($mh);
    return $out;
}
// Tầng Live: Gọi SONG SONG 3 kênh (Nominatim + ArcGIS Street + ArcGIS POI) qua curl_multi
$hasStrongCurated = !empty($candidates) && (($candidates[0]['_score'] ?? 0) >= 280);
$liveTimeout = $hasStrongCurated ? 1.1 : 2.6;

$nomQuery = preg_match('/^Đại học\s+/iu', $expandedQ) ? ('Trường ' . $expandedQ) : $expandedQ;
$nomUrl = 'https://nominatim.openstreetmap.org/search?format=json&addressdetails=1&countrycodes=vn&limit=10&accept-language=vi&q=' . rawurlencode($nomQuery);

$arcBase = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates';
$arcCommon = '&countryCode=VNM&location=106.6297,10.8231&outFields=PlaceName,Place_addr,StAddr,City,Region,Addr_type&f=json';

// Tách dấu phẩy trước tên Quận/Tỉnh cho kênh tìm đường phố (VD: "trần văn ơn bình dương" -> "Đường Trần Văn Ơn, Bình Dương")
$streetFormattedQ = preg_replace(
    '/\s+(quận\s+\d+|quận\s+\S+\s*\S*|thủ\s+đức|thủ\s+dầu\s+một|thuận\s+an|dĩ\s+an|bến\s+cát|tân\s+uyên|bình\s+dương|đồng\s+nai|biên\s+hòa|tp\.?\s*hcm|hồ\s+chí\s+minh|hà\s+nội|đà\s+nẵng)$/iu',
    ', $1',
    $expandedQ
);
if (!preg_match('/^(đường|phố|đại lộ|hẻm|ngõ|quốc lộ|tỉnh lộ|\d+)/iu', (string)$streetFormattedQ)) {
    $streetFormattedQ = 'Đường ' . $streetFormattedQ;
}

$arcStreetUrl = $arcBase . '?SingleLine=' . rawurlencode((string)$streetFormattedQ)
    . '&category=' . rawurlencode('Street Name,Street Address,Point Address,Intersection')
    . '&maxLocations=6' . $arcCommon;
$arcPoiUrl = $arcBase . '?SingleLine=' . rawurlencode($expandedQ)
    . '&category=POI&maxLocations=6' . $arcCommon;

$liveResponses = httpGetMultiJson([
    'nom' => $nomUrl,
    'arc_street' => $arcStreetUrl,
    'arc_poi' => $arcPoiUrl
], $liveTimeout);

$nomRows = $liveResponses['nom'] ?? null;
if (is_array($nomRows)) {
    foreach ($nomRows as $r) {
        if (!isset($r['lat'], $r['lon'])) {
            continue;
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', (string)($r['display_name'] ?? '')))));
        $candidates[] = [
            'title' => !empty($r['name']) ? (string)$r['name'] : ($parts[0] ?? $expandedQ),
            'subtitle' => implode(', ', array_slice($parts, 1, 4)),
            'lat' => (float)$r['lat'],
            'lng' => (float)$r['lon'],
            '_isStreet' => (($r['class'] ?? '') === 'highway'),
            '_score' => 0
        ];
    }
}

foreach (['arc_street' => true, 'arc_poi' => false] as $respKey => $isStreetChan) {
    $arcData = $liveResponses[$respKey] ?? null;
    if ($arcData && !empty($arcData['candidates']) && is_array($arcData['candidates'])) {
        foreach ($arcData['candidates'] as $c) {
            $loc = $c['location'] ?? null;
            if (!$loc || !isset($loc['x'], $loc['y'])) {
                continue;
            }
            $attrs = $c['attributes'] ?? [];
            $addrParts = array_values(array_filter(array_map('trim', explode(',', (string)($c['address'] ?? '')))));
            $title = !empty($attrs['PlaceName']) ? (string)$attrs['PlaceName'] : (!empty($attrs['StAddr']) ? (string)$attrs['StAddr'] : ($addrParts[0] ?? $expandedQ));
            $sub = !empty($attrs['Place_addr']) ? (string)$attrs['Place_addr'] : implode(', ', array_slice($addrParts, 1));
            if ($sub === $title) {
                $sub = implode(', ', array_filter([$attrs['City'] ?? '', $attrs['Region'] ?? '']));
            }
            $candidates[] = [
                'title' => $title,
                'subtitle' => $sub,
                'lat' => (float)$loc['y'],
                'lng' => (float)$loc['x'],
                '_isStreet' => $isStreetChan,
                '_score' => 0
            ];
        }
    }
}

// Xếp hạng & khử trùng lặp toàn bộ kết quả
$normFull = normalizeVn($expandedQ);
$coreQ = preg_replace('/^(truong\s+)?(dai hoc|cao dang|hoc vien|benh vien|phong kham|khu cong nghiep|sieu thi|cho|ben xe|san bay|toa nha|chung cu|duong|pho|dai lo)\s+/i', '', $normFull);
$coreQ = trim((string)$coreQ);
if ($coreQ === '') {
    $coreQ = $normFull;
}
$coreTokens = array_values(array_filter(explode(' ', $coreQ), fn($t) => strlen($t) >= 2));

$final = [];
foreach ($candidates as $item) {
    $lat = (float)$item['lat'];
    $lng = (float)$item['lng'];
    if ($lat < 8.0 || $lat > 24.0 || $lng < 102.0 || $lng > 110.0) {
        continue;
    }
    $normTitle = normalizeVn((string)$item['title']);
    $normSub = normalizeVn((string)$item['subtitle']);
    $normAll = trim($normTitle . ' ' . $normSub);
    $allWords = array_values(array_filter(explode(' ', $normAll)));
    $titleWords = array_values(array_filter(explode(' ', $normTitle)));

    $score = (int)($item['_score'] ?? 0);
    if ($score === 0) {
        // Kiểm tra khớp từ khóa tên riêng (có hỗ trợ khớp mờ 1 ký tự)
        if (!empty($coreTokens)) {
            $hits = 0;
            $tHits = 0;
            foreach ($coreTokens as $ct) {
                $tm = tokenMatchesFuzzy($ct, $titleWords);
                $am = $tm > 0 ? $tm : tokenMatchesFuzzy($ct, $allWords);
                if ($tm > 0) {
                    $tHits++;
                    $score += ($tm === 2 ? 32 : 18);
                } elseif ($am > 0) {
                    $score += ($am === 2 ? 12 : 7);
                }
                if ($am > 0) {
                    $hits++;
                }
            }
            if ($hits === 0) {
                continue;
            }
            if (count($coreTokens) >= 2 && $hits < (int)ceil(count($coreTokens) * 0.5)) {
                continue;
            }
            if ($tHits === count($coreTokens)) {
                $score += 65;
            }
        }

        if ($normTitle === $normFull) {
            $score += 180;
        } elseif (str_contains($normTitle, $normFull)) {
            $score += 140;
        } elseif (strlen($coreQ) >= 3 && str_contains($normTitle, $coreQ)) {
            $score += 95;
        }
        if (!empty($item['_isStreet'])) {
            $score += 35;
        }
    }

    if (haversineKm(10.8231, 106.6297, $lat, $lng) <= 85.0) {
        $score += 15;
    }

    // Khử trùng lặp trong bán kính 220m nếu tên tương đương
    $isDup = false;
    foreach ($final as &$ex) {
        if (haversineKm($ex['lat'], $ex['lng'], $lat, $lng) < 0.25) {
            $exNorm = normalizeVn($ex['title']);
            if ($exNorm === $normTitle || str_contains($exNorm, $normTitle) || str_contains($normTitle, $exNorm)) {
                if ($score > $ex['_score']) {
                    $ex['title'] = $item['title'];
                    $ex['subtitle'] = $item['subtitle'];
                    $ex['lat'] = $lat;
                    $ex['lng'] = $lng;
                    $ex['_score'] = $score;
                }
                $isDup = true;
                break;
            }
        }
    }
    unset($ex);

    if (!$isDup) {
        $final[] = [
            'title' => (string)$item['title'],
            'subtitle' => (string)$item['subtitle'],
            'lat' => $lat,
            'lng' => $lng,
            '_score' => $score
        ];
    }
}

usort($final, fn($a, $b) => $b['_score'] <=> $a['_score']);
$cleanResults = array_map(fn($x) => [
    'title' => $x['title'],
    'subtitle' => $x['subtitle'],
    'lat' => $x['lat'],
    'lng' => $x['lng']
], array_slice($final, 0, 8));

if (!empty($cleanResults)) {
    $cache[$cacheKey] = [
        'ts' => time(),
        'results' => $cleanResults
    ];
    saveGeocodeCache($cacheFile, $cache);
}

echo json_encode([
    'success' => true,
    'cached' => false,
    'results' => $cleanResults
], JSON_UNESCAPED_UNICODE);
