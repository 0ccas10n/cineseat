# TASKS.md

Danh sách công việc của dự án `cinema_booking`. Mỗi task có trạng thái rõ ràng. Cập nhật khi bắt đầu và kết thúc.

**Chú thích trạng thái:**
- ⬜ Chưa làm
- 🟡 Đang làm
- ✅ Xong
- ⛔ Bị chặn (ghi lý do)
- ❌ Hủy (ghi lý do)

---

## Giai đoạn 0 — Khởi tạo dự án

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 0.1 | Kiểm tra công cụ (Docker, Git, Node, PHP, Composer) | ✅ | Phiên 1. PHP/Composer thiếu nhưng sẽ dùng trong container. |
| 0.2 | Chốt phạm vi MVP với người dùng | ✅ | Phiên 1. PHP thuần, Bootstrap 5, mock payment, User+Admin. |
| 0.3 | Mở Docker Desktop, xác minh Engine | ✅ | Phiên 2. Engine chạy, context `desktop-linux` (Linux trên WSL2), v29.8.0, 16 CPUs, 15.28 GiB. Người dùng xác minh cuối bằng `docker info` vào cuối phiên 2. |
| 0.4 | `git init` thư mục dự án | ✅ | Phiên 2. |
| 0.5 | Tạo AGENTS.md | ✅ | Phiên 2. |
| 0.6 | Tạo TASKS.md | ✅ | Phiên 2. |
| 0.7 | Tạo HANDOFF.md | ✅ | Phiên 2. |
| 0.8 | Tạo docs/requirements.md | ✅ | Phiên 2. |
| 0.9 | Clone 3 repo tham khảo vào thư mục nghiên cứu tạm | ✅ | Phiên 2 — người dùng tự move zip vào `repo_clone/`. |
| 0.10 | Phân tích code 3 repo, kiểm tra LICENSE | ✅ | Phiên 2 — bản r1 của agent; **bản r2 (chất lượng cao hơn) do người dùng cung cấp**, di chuyển vào `docs/` ở cuối phiên 2. |
| 0.11 | Tạo 4 tài liệu trong `docs/`: `requirements.md`, `architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md` | ✅ | Phiên 2 — `requirements.md` do agent viết; 4 file còn lại do người dùng cung cấp (`architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md`, tất cả bản r2). |
| 0.12 | ~~Tạo `docs/reference-repositories.md`~~ | ⛔ | Bản r1 của agent đã xóa, nội dung được gộp vào `architecture.md` + `feature-mapping.md` (bản r2 của người dùng, chi tiết hơn). |
| 0.13 | Sắp xếp lại: di chuyển 4 file từ `New folder/` vào `docs/`, xóa thư mục `New folder/` | ✅ | Phiên 2 — do người dùng yêu cầu. |
| 0.14 | Cài 3 skill (`tdd`, `diagnosing-bugs`, `code-review`) từ `mattpocock/skills` v1.3.1 vào `.agents/skills/` | ✅ | Phiên 2 — ghi nguồn + license MIT trong `docs/ai-tooling.md`. **Trạng thái IDE tự phát hiện skill: chưa xác minh bằng UI** (cần mở Customize/Customizations để kiểm). |
| 0.15 | Xác minh tài liệu chính thức Cursor + Antigravity về vị trí `.agents/skills/` | ✅ | Phiên 2 — cả hai đều dùng `.agents/skills/` làm workspace skill dir; ghi trong `docs/ai-tooling.md` mục 6. |

## Giai đoạn 1 — Hạ tầng Docker

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 1.1 | Tạo `docker-compose.yml` (php, mysql, phpmyadmin tuỳ chọn) | ✅ | Phiên 3. Dùng `compose.yaml` (chuẩn V2 chấp nhận tên này); có mount `init.sql` ở giai đoạn sau. |
| 1.2 | Tạo `docker/php/Dockerfile` (PHP 8.2 + Apache + pdo_mysql) | ✅ | Phiên 3. Base `php:8.4.13-apache` (PHP 8.4, còn được hỗ trợ đến 12/2027 — xem https://www.php.net/supported-versions.php), Composer 2.8 copy từ image chính thức. |
| 1.3 | Tạo `docker/apache/000-default.conf` | ✅ | Phiên 3. DocumentRoot = `public/`, `<Directory /var/www/html> Require all denied` để chặn mọi đường dẫn ngoài `public/` (ca O02). |
| 1.4 | Tạo `docker/mysql/init.sql` (schema rỗng ban đầu) | ✅ | Phiên 3 tạo file placeholder rỗng có comment; phiên 4 bổ sung ghi chú rõ trong `README.md` rằng script chỉ chạy lần đầu khi volume `cinema_booking_mysql_data` rỗng, mọi schema sau giai đoạn 3 phải qua migration, không xóa volume. |
| 1.5 | Tạo `.gitignore` | ✅ | Phiên 2 (đã có sẵn, dùng chung cho các giai đoạn). |
| 1.6 | Kiểm tra `docker compose up -d --build` chạy thành công | ✅ | Phiên 3. Build thành công (~6.5 phút từ đầu, gồm apt-get + docker-php-ext-install pdo_mysql + copy Composer + a2enmod). Cả 2 container `cinema_booking_app` (Up) + `cinema_booking_db` (Up + healthy). |
| 1.7 | Tạo trang `public/index.php` đơn giản, truy cập `http://localhost:8080` thấy "OK" | ✅ | Phiên 3. HTTP 200, Content-Type `text/html; charset=utf-8`, body chứa `<h1>Cinema Booking</h1>` (UTF-8 hiển thị đúng khi decode bằng PowerShell 7 hoặc trình duyệt thật). |
| 1.8 | Chốt web server (Apache + mod_php) và sửa `docs/architecture.md` + `docs/integration-plan.md` cho khớp | ✅ | Phiên 4. Đã thay "Nginx + PHP-FPM" → "Apache 2.4 + mod_php" ở `architecture.md` mục 3 (bảng HTTP, Nền, Dev, đoạn đóng gói, đoạn upload) và `integration-plan.md` mục 2 bước 1. Bỏ ghi chú mâu thuẫn trong `README.md` + `HANDOFF.md`. HTTPS vẫn là yêu cầu môi trường triển khai. |
| 1.9 | Pin Composer 2.8.12 chính xác trong `Dockerfile` | ✅ | Phiên 4. Nâng `COPY --from=composer:2.8` → `composer:2.8.12@sha256:5248900ab8b5f7f880c2d62180e40960cd87f60149ec9a1abfd62ac72a02577c`. Tag `2.8.12` xác minh trên Docker Hub API (tag_status=active, last_pushed 2025-10-27). Digest trùng digest đã pull ở phiên 3. Build lại image + chạy lại 6 ca test — đều đạt. Không nâng phiên bản khác. |

## Giai đoạn 2 — Lõi MVC

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 2.1 | Tạo `app/Core/Router.php` | ⬜ | |
| 2.2 | Tạo `app/Core/Controller.php` (base class) | ⬜ | |
| 2.3 | Tạo `app/Core/Model.php` (base class, PDO) | ⬜ | |
| 2.4 | Tạo `app/Core/View.php` | ⬜ | |
| 2.5 | Tạo `app/Core/Database.php` (PDO singleton) | ⬜ | |
| 2.6 | Tạo `routes/web.php` | ⬜ | |
| 2.7 | Tạo `config/app.php`, `config/database.php` | ⬜ | |
| 2.8 | Tạo `public/.htaccess` (rewrite) | ⬜ | |
| 2.9 | Test 1 controller + 1 view + 1 model mẫu | ⬜ | |

## Giai đoạn 3 — Database

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 3.1 | Thiết kế schema: users, movies, rooms, seats, showtimes, bookings, booking_seats | ⬜ | |
| 3.2 | Viết migration SQL | ⬜ | |
| 3.3 | Tạo seed data mẫu (vài phim, vài suất chiếu, admin user) | ⬜ | |
| 3.4 | Tạo Model PHP tương ứng từng bảng | ⬜ | |

## Giai đoạn 4 — Tính năng User

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 4.1 | Trang chủ: danh sách phim đang chiếu | ⬜ | |
| 4.2 | Trang chi tiết phim + lịch chiếu | ⬜ | |
| 4.3 | Chọn suất chiếu → chọn ghế (sơ đồ) | ⬜ | |
| 4.4 | Xác nhận đặt vé, lưu DB | ⬜ | |
| 4.5 | Trang "Vé của tôi" (cần đăng nhập) | ⬜ | |
| 4.6 | Đăng ký, đăng nhập, đăng xuất (session) | ⬜ | |

## Giai đoạn 5 — Tính năng Admin

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 5.1 | Trang dashboard admin | ⬜ | |
| 5.2 | CRUD phim | ⬜ | |
| 5.3 | CRUD phòng + sơ đồ ghế | ⬜ | |
| 5.4 | CRUD suất chiếu | ⬜ | |
| 5.5 | Xem danh sách đặt vé | ⬜ | |

## Giai đoạn 6 — Thanh toán (mock)

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 6.1 | Tạo bảng `payments` (mock) | ⬜ | |
| 6.2 | Trang thanh toán giả lập | ⬜ | |
| 6.3 | Cập nhật trạng thái booking sau "thanh toán" | ⬜ | |

## Giai đoạn 7 — Hoàn thiện

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 7.1 | Validate form, báo lỗi | ⬜ | |
| 7.2 | CSRF token | ⬜ | |
| 7.3 | Flash message | ⬜ | |
| 7.4 | Phân trang | ⬜ | |
| 7.5 | Test thủ công toàn bộ luồng | ⬜ | |
| 7.6 | Viết README hướng dẫn chạy | ⬜ | |

---

## Ghi chú tiến độ

- **Phiên 1 (15:50):** Kiểm tra công cụ, chốt phạm vi.
- **Phiên 2 (17:00):** Docker Engine, git init, tài liệu, nghiên cứu repo, gộp `New folder/` vào `docs/`, cài 3 skill AI (chưa xác minh UI).
- **Phiên 3 (19:11):** Dựng môi trường Docker tối thiểu (PHP 8.4 + Apache + MySQL 8.4 + Composer 2). Tạo `Dockerfile`, `compose.yaml`, `.env.example`, `.dockerignore`, `docker/apache/000-default.conf`, `public/index.php`, `scripts/db_check.php`, `README.md`, `docker/mysql/init.sql` (placeholder). Build & chạy thực tế, xác minh 6 ca test (PDO/SELECT 1, HTTP 200, file nhạy cảm 404). Sửa `HANDOFF.md` để bỏ điều kiện "xác minh UI mới được dựng Docker". **Trạng thái IDE tự phát hiện skill: chưa xác minh bằng UI** — không chặn giai đoạn 1.
- **Phiên 4 (19:29):** Chốt **Apache + mod_php** cho toàn bộ dự án; sửa `docs/architecture.md` mục 3 + `docs/integration-plan.md` mục 2 bước 1 cho khớp; bỏ ghi chú mâu thuẫn trong `README.md`/`HANDOFF.md`; thêm ghi chú schema/migration (init.sql chỉ chạy lần đầu, không xóa volume) và HTTPS. Pin `composer:2.8.12@sha256:5248900a…` trong `Dockerfile` (tag đã xác minh trên Docker Hub). Build lại + chạy lại 6 ca test. Tạo commit `chore: bootstrap Docker development environment`. **Giai đoạn 1 hoàn tất.** Sẵn sàng giai đoạn 2 (lõi MVC).
