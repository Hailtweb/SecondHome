# SecondHome — Hệ Thống Website Quản Lý Chuỗi Nhà Trọ

- **Tên đề tài**: Xây dựng website quản lý chuỗi nhà trọ **SecondHome**
- **Sinh viên thực hiện**: Nguyễn Trung Hải — **MSSV**: `2224802010805` (Lớp `D22CNTT02`)
- **Kiến trúc**: Tách biệt hoàn toàn **Frontend (`Src/Frontend/`)** và **Backend (`Src/Backend/`, PHP 8 + PDO MySQL `secondhomenew` — 17 bảng chuẩn 3NF)**; bảng màu 5 sắc (`#001C44`, `#0C5776`, `#2D99AE`, `#BCFEFE`, `#F8DAD0`) hỗ trợ đồng bộ Chế độ Sáng & Tối.

---

## 1. Tính Năng Chính Theo 3 Vai Trò

1. **Người thuê / Khách truy cập**:
   - Tìm kiếm & lọc phòng đa tiêu chí (từ khóa, khoảng giá, diện tích, trạng thái, 10 tiện ích), **So sánh trực quan 3 phòng** (đơn giá/m², đánh giá, tiện ích).
   - **Bản đồ & Chỉ đường thực tế** (Goong Maps API + Leaflet + OSRM vẽ tuyến đường & mở Google Maps dẫn đường).
   - **Trợ lý AI Tìm Phòng (Mini-RAG)** tích hợp Gemini trả về gợi ý phòng thật từ MySQL kèm thẻ xem chi tiết.
   - Đánh giá khu trọ 1–5 sao (có bộ lọc kiểm duyệt từ khóa vi phạm & báo cáo vi phạm), ký Hợp đồng điện tử (chữ ký tay Canvas + OTP Gmail + xuất PDF A4), thanh toán **VietQR SePay tự động gạch nợ**, gửi phiếu báo sự cố kèm ảnh, đăng ký nhận Email khi có phòng trống mới (`searchalert`).
2. **Chủ trọ**:
   - Nâng cấp tài khoản bằng xác minh **CCCD (hỗ trợ quét mã QR trên thẻ CCCD gắn chip)**.
   - Đăng/chỉnh sửa khu trọ kèm ghim tọa độ bản đồ & nhiều ảnh/video; quản lý phòng (xóa mềm/khôi phục, khóa chỉnh sửa khi đang có hợp đồng thuê).
   - Tạo, gia hạn, thanh lý 2 chiều Hợp đồng điện tử (chặn thanh lý khi còn hóa đơn nợ); **Chốt chỉ số điện nước & Lập hóa đơn hàng loạt** (tự kéo chỉ số kỳ trước, tự cộng dồn chi phí sửa chữa sự cố đã thỏa thuận, hỗ trợ thu tiền mặt & theo dõi lịch sử chi trả Payout).
   - Phản hồi đánh giá người thuê & đánh giá 2 chiều.
3. **Quản trị viên (Admin — 7 phân hệ bảo mật phiên 2 lớp)**:
   - Duyệt/từ chối khu trọ (xem ảnh/video Lightbox), duyệt nâng cấp CCCD & khóa/cấm tài khoản (gửi Email thông báo tự động).
   - Đối soát & chi trả tiền thu hộ cho Chủ trọ (**Payout VietQR động** theo % phí sàn + đính kèm ảnh Bill + gửi Email biên lai).
   - Thống kê trực quan **Chart.js** theo Tháng / Quý / Năm / Toàn thời gian.
   - Nhật ký lưu vết bảo mật (**Audit Log** + lọc báo cáo vi phạm + xuất CSV) và **Sao lưu / Khôi phục CSDL `.sql` 17/17 bảng** định kỳ & thủ công.

---

## 2. Cấu Trúc Thư Mục

```text
SecondHome/
├── Data/
│   ├── .htaccess                   # Chặn truy cập HTTP trực tiếp vào tệp SQL/log/cache
│   └── secondhomenew.sql           # CSDL chính thức (17 bảng chuẩn 3NF)
├── img/
│   ├── logo.jpg                    # Logo & Favicon toàn hệ thống
│   ├── ai-avatar.jpg               # Avatar Trợ lý AI SecondHome
│   └── uploads/                    # Ảnh khu trọ, phòng trọ, chữ ký, sự cố (có .htaccess chống PHP)
├── Src/
│   ├── Frontend/
│   │   ├── assets/
│   │   │   ├── css/                # Style từng phân hệ & shared-theme.css (Sáng/Tối)
│   │   │   └── js/                 # Logic từng phân hệ, shared-header.js & admin-theme.js
│   │   └── pages/
│   │       ├── auth/               # login.html, register.html, forgot-password.html
│   │       ├── home/               # index.html, motel-detail.html, room-detail.html, map-finder.html
│   │       ├── landlord/           # post-motel.html, manage-motel.html
│   │       ├── contracts/          # index.html
│   │       ├── invoices/           # index.html
│   │       ├── tickets/            # index.html
│   │       ├── profile/            # index.html
│   │       └── admin/              # index, approve-motel, payouts, statistics, manage-users, audit-log, backup-system
│   └── Backend/
│       ├── config/                 # .htaccess, db.php, secrets.example.php, mailer.php, google_oauth.php,
│       │                           # sepay_config.php, ai_config.php, rate_limiter.php, auto_backup_runner.php
│       └── api/                    # 18 REST API endpoints (auth, users, profile, motels, rooms, reviews,
│                                   # contracts, invoices, payment_gateway, sepay_webhook, payouts, tickets,
│                                   # search_alerts, geocode, ai_assistant, statistics, audit_logs, backups)
├── .htaccess                       # Chặn cache tĩnh cũ khi phát triển
├── .gitignore                      # Loại trừ file bí mật, log, backup và tài liệu nặng
├── index.html                      # Tự điều hướng vào Trang chủ Frontend
└── README.md                       # Tài liệu giới thiệu & hướng dẫn cài đặt
```

---

## 3. Cơ Sở Dữ Liệu (17 Bảng Chuẩn 3NF)

- **Tên CSDL**: `secondhomenew` (charset `utf8mb4_unicode_ci`)
- **17 bảng**: `role`, `user`, `motel`, `room`, `amenity`, `room_amenity`, `media`, `contract`, `invoice`, `payment_transaction`, `landlord_bank`, `landlord_payout`, `ticket`, `review`, `searchalert`, `notification`, `auditlog`.

---

## 4. Hướng Dẫn Cài Đặt & Sử Dụng (XAMPP)

### Yêu cầu môi trường
- **XAMPP** (PHP `>= 8.0`, Apache, MariaDB / MySQL)
- Trình duyệt hiện đại (Chrome / Edge / Firefox)

### Bước 1: Tải mã nguồn về `htdocs`
```bash
cd C:\xampp\htdocs
git clone <URL-repository-cua-ban> SecondHome
```

### Bước 2: Khởi tạo cơ sở dữ liệu MySQL
1. Mở **XAMPP Control Panel** và bấm **Start** cho **Apache** và **MySQL**.
2. Truy cập `http://localhost/phpmyadmin`, tạo cơ sở dữ liệu mới tên **`secondhomenew`** (Collation: `utf8mb4_unicode_ci`).
3. Chọn tab **Nhập (Import)** và tải lên tệp `Data/secondhomenew.sql`.
   *(Hệ thống trong `Src/Backend/config/db.php` tự động dò cả cổng MySQL `3308` và `3306` với tài khoản mặc định `root` / mật khẩu rỗng.)*

### Bước 3: Cấu hình khóa API (tùy chọn để chạy đầy đủ tính năng nâng cao)
1. Sao chép tệp mẫu `Src/Backend/config/secrets.example.php` thành **`Src/Backend/config/secrets.local.php`**.
2. Điền các khóa cần dùng vào `secrets.local.php`:
   - `SECONDHOME_GEMINI_API_KEY`: Khóa Google Gemini API cho **Trợ lý AI Tìm Phòng**.
   - `GOONG_API_KEY`: Khóa Goong Maps API cho tìm kiếm địa điểm Việt Nam *(nếu để trống, hệ thống tự động dùng tầng dự phòng OpenStreetMap/ArcGIS + kho địa danh tích hợp)*.
   - `SMTP_USERNAME` & `SMTP_APP_PASSWORD`: Tài khoản Gmail & Mật khẩu ứng dụng 16 ký tự để gửi OTP/thông báo thật.
   - `GOOGLE_CLIENT_ID` & `GOOGLE_CLIENT_SECRET`: Khóa Google OAuth 2.0 *(Redirect URI: `http://localhost/SecondHome/Src/Backend/api/auth.php?action=google_callback`)*.
   - `SEPAY_BANK_CODE`, `SEPAY_ACCOUNT_NUMBER`, `SEPAY_ACCOUNT_NAME`, `SEPAY_WEBHOOK_API_KEY`: Thông tin tài khoản nhận VietQR & Webhook SePay (`Src/Backend/api/sepay_webhook.php`).

### Bước 4: Truy cập & sử dụng website
- Mở trình duyệt và truy cập:
  **`http://localhost/SecondHome/`**
- **Tài khoản Quản trị viên (Admin) mặc định** *(hệ thống tự tạo sẵn nếu bảng `user` chưa có Admin)*:
  - **Tên đăng nhập**: `admin` *(hoặc Email: `admin@secondhome.vn`)*
  - **Mật khẩu**: `admin123`
- Từ giao diện Đăng nhập, bạn có thể nhấn kéo dây công tắc trên ngôi nhà **SecondHome** để bật đèn, chọn **Chế độ Sáng / Tối**, đăng ký tài khoản mới hoặc đăng nhập để trải nghiệm đầy đủ 3 phân hệ **Người thuê — Chủ trọ — Quản trị viên**.
