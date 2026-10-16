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
| 1.1 | Tạo `docker-compose.yml` (php, mysql, phpmyadmin tuỳ chọn) | ⬜ | |
| 1.2 | Tạo `docker/php/Dockerfile` (PHP 8.2 + Apache + pdo_mysql) | ⬜ | |
| 1.3 | Tạo `docker/apache/000-default.conf` | ⬜ | |
| 1.4 | Tạo `docker/mysql/init.sql` (schema rỗng ban đầu) | ⬜ | |
| 1.5 | Tạo `.gitignore` | ⬜ | |
| 1.6 | Kiểm tra `docker compose up -d --build` chạy thành công | ⬜ | |
| 1.7 | Tạo trang `public/index.php` đơn giản, truy cập `http://localhost:8080` thấy "OK" | ⬜ | |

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
- **Phiên 2 (17:00–hiện tại):** Docker Engine, git init, tài liệu, nghiên cứu repo, gộp `New folder/` vào `docs/`, cài 3 skill AI (chưa xác minh UI).
