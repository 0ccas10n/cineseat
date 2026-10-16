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
| 2.1 | Tạo `app/Core/Router.php` | ✅ | Phiên 5. exact match theo (method, path); 404/405/Allow đúng hợp đồng; **không** instantiate tùy ý từ user input. |
| 2.2 | Tạo `app/Core/Controller.php` (base class) | ⬜ | Tạm không cần ở giai đoạn 2: chỉ có 1 controller đơn giản (`HomeController`); sẽ bổ sung khi có ≥2 controller cần dùng chung. |
| 2.3 | Tạo `app/Core/Model.php` (base class, PDO) | ✅ | Phiên 6. `app/Core/Model.php` cung cấp helper prepared statement: `query()`, `fetchOne()`, `fetchAll()`, `execute()`, `lastInsertId()`. PDO lấy qua `App\Core\Database` (xem 2.5). Test ở `tests/Unit/Core/{DatabaseTest,ModelTest,FakeModel}.php`: 3 + 2 ca, đạt 100% với SQLite in-memory (test cô lập, không đụng MySQL thật). |
| 2.4 | Tạo `app/Core/View.php` | ✅ | Phiên 5. Layout dùng chung, helper `escape()`/`e()` (`htmlspecialchars(ENT_QUOTES, 'UTF-8')`); render trả chuỗi (không echo), test đơn vị xác nhận. |
| 2.5 | Tạo `app/Core/Database.php` (PDO singleton) | ✅ | Phiên 6. `app/Core/Database.php`: lazy PDO từ config (mảng hoặc env `CINEMA_DB_*`); validate thiếu key (đặc biệt `password`) → `RuntimeException` fail-loud; cho phép inject PDO qua constructor (test cô lập). Test ở `tests/Unit/Core/DatabaseTest.php`: 5 ca (config thiếu password, thiếu key khác, PDO inject, DSN sai, không leak password). |
| 2.6 | Tạo `routes/web.php` | ✅ | Phiên 5, cập nhật phiên 6. Closure trả Router đã đăng ký `GET /` + `GET /health` (phiên 6) + handler 404/405. |
| 2.7 | Tạo `config/app.php`, `config/database.php` | ✅ | Phiên 5 tạo `config/app.php` (5 key, đã sửa BOM + BEL). Phiên 6 thêm `config/database.php` (host/port/name/user/password/charset/timeout) — toàn bộ đọc từ env, không có secret hardcode. |
| 2.8 | Tạo `public/.htaccess` (rewrite) | ✅ | Phiên 5. `RewriteCond %{REQUEST_FILENAME} -f [OR] -d` → serve static; còn lại `index.php [QSA,L]`. Cấm đọc file ẩn qua `<FilesMatch "^\.">`. |
| 2.9 | Test 1 controller + 1 view + 1 model mẫu | ✅ | Phiên 5 (HomeController + View) + Phiên 6 (HealthController + HealthModel + Database + Model + Response). Tổng 31 test / 83 assertion, OK. |
| 2.10 | Sửa `docker/php/Dockerfile` cài extension `zip` + `git` + `unzip` cho Composer | ✅ | Phiên 5. Thêm `libzip-dev` + `docker-php-ext-install zip` (Composer ưu tiên ext-zip hơn lệnh `unzip` để download dist). Build lại không cache; 26 packages cài xong, `phpunit/phpunit 10.5.66` sẵn sàng. |
| 2.11 | `composer.json` + `composer.lock` + `phpunit.xml` | ✅ | Phiên 5. PSR-4 `App\` → `app/`, `App\Tests\` → `tests/`; PHPUnit 10.5 (công cụ tối thiểu cho PHP 8.4). `vendor/` + `composer.lock` đã `.gitignore`. |
| 2.12 | TDD cho `App\Core\Router::dispatch()` (4 ca) | ✅ | Phiên 5. Có bằng chứng red → green: 4 errors "Class not found" → 2 failures về hợp đồng → sửa test + Router → 4/4 OK. Thêm test View (5 ca) + HomeController (3 ca) = tổng 12 test / 28 assertion. |
| 2.13 | Router hook `before(callable)` + short-circuit trả `Response` (mục 1 yêu cầu phiên 6) | ✅ | Phiên 6. `app/Core/Router::before()` chạy trước route handler; nếu hook trả `Response`, dispatch dừng ngay. `app/Core/Response` (status + headers + body) là hợp đồng phản hồi của dự án. Test: `tests/Unit/Core/{ResponseTest,RouterBeforeHookTest}.php` — 5 + 4 ca; xác minh hook trả null tiếp tục, trả Response dừng, nhiều hook chạy theo thứ tự, hook đầu trả Response short-circuit cả hook sau và handler. |
| 2.14 | `GET /health` Router → HealthController → HealthModel → View với `SELECT NOW()` (mục 3 yêu cầu phiên 6) | ✅ | Phiên 6. `app/Models/HealthModel.php` chạy `SELECT NOW()` (hoặc `datetime('now')` cho SQLite — chỉ phục vụ test). `app/Controllers/HealthController.php` gọi model, KHÔNG truy vấn DB. `app/Views/health/{index,unavailable}.php` chỉ render. `routes/web.php` đăng ký `GET /health`. Test: `tests/Unit/Controllers/HealthControllerTest.php` (3 ca) + `tests/Unit/Core/.../HealthModelTest.php` (2 ca) — 200 OK + 503 service unavailable KHÔNG lộ password/DSN/SQLSTATE/stack trace. Cú pháp tương thích MySQL+SQLite. |
| 2.15 | Cô lập test DB failure cho `/health` (không dừng/xóa DB đang dùng) | ✅ | Phiên 6. `app/Core/Database` chấp nhận inject PDO; test đơn vị dùng SQLite in-memory (success) + PDO cổng đóng 127.0.0.1:1 (failure) — MySQL container vẫn `Up + healthy` xuyên suốt. `scripts/health_fail_check.php` chạy từ container xác minh 503 + body sạch. `scripts/serve_health_fail.php` + PHP built-in server ở cổng 9090 xác minh end-to-end: HTTP 503, body không chứa `END-TO-END-FAIL-SECRET-XYZ`, `secret-db`, `SQLSTATE`, `PDOException`, `127.0.0.1`. |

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
- **Phiên 5 (20:58 → 22:23):** Triển khai giai đoạn 2 (Minimal MVC Core).
  - **Diagnose (skill `diagnosing-bugs`):** `composer install` fail vì container thiếu `git`/`unzip`/ext-zip. Đã đọc lỗi thật, thêm `libzip-dev` + `docker-php-ext-install zip` vào `docker/php/Dockerfile`, build lại `--no-cache`, chạy `composer install` từ lock — 26/26 packages cài xong, `phpunit/phpunit 10.5.66` sẵn sàng.
  - **TDD cho Router (skill `tdd`):** 4 ca test (`RouterTest.php`) có bằng chứng red → green rõ ràng trong cùng phiên: 4 errors "Class not found" → 2 failures về hợp đồng → sửa test + Router → 4/4 OK. Thêm test View (5 ca) + HomeController (3 ca) → tổng 12 test / 28 assertion.
  - **Triển khai (giữ bản nháp chỗ dùng được, viết lại chỗ sai):** `composer.json` (PSR-4, PHPUnit 10.5), `config/app.php` (đã rewrite sạch BOM + ký tự BEL `^G` hỏng 3 key), `app/Core/{Request,Router,View}.php`, `app/Controllers/HomeController.php`, `app/Views/{home/index,errors/404,errors/405,layouts/main}.php`, `routes/web.php`, `public/.htaccess`, `public/index.php` (front controller), `public/assets/{css/app.css,js/app.js}`. **KHÔNG chạy `scripts/create_phase2.php`** (bản nháp có `View::resolve` sai + không có test + BOM); vẫn giữ file để có thể xóa ở phiên sau.
  - **Test HTTP thực tế qua Apache:**
    - `GET /` → 200, `text/html; charset=UTF-8`, body 2219 bytes chứa "Cinema Booking" + "Chào mừng".
    - `GET /?test=1` → 200, giống `GET /` (query không phá match).
    - `GET /khong-ton-tai` → 404, `text/html`, body 275 bytes (trang lỗi).
    - `POST /` → 405 + header `Allow: GET`, body trang lỗi.
    - `GET /assets/css/app.css` → 200, `text/css`. `GET /assets/js/app.js` → 200, `text/javascript`.
    - `GET /.env` → 403 (cấm file ẩn), `GET /vendor/`, `/app/`, `/scripts/`, `/composer.json` → 404 (DocumentRoot ngoài `public/`).
    - `php scripts/db_check.php` → `PDO kết nối MySQL OK / Server 8.4.11 / SELECT 1 = 1` (giữ được hợp đồng giai đoạn 1).
  - **Code-review (skill `code-review`):** sub-agent `Task` bị lỗi tool wrapper trong phiên này (`CallDynamicTool` yêu cầu `namespace`/`toolName`); đã xin ý kiến người dùng, chọn **self-review thủ công** theo 2 trục Standards + Spec. Kết quả: PASS toàn bộ 9 mục yêu cầu gốc + các tiêu chuẩn AGENTS.md/architecture.md, không có blocker; 5 cảnh báo nhỏ ghi trong HANDOFF.
  - **Chưa commit** (theo yêu cầu).
- **Phiên 6 (22:36):** Đối chiếu code thực tế với 3 mục yêu cầu bổ sung cho giai đoạn 2 (Router hook before + Response short-circuit; Model base PDO + helper prepared; `GET /health` Router→HealthController→HealthModel→View với `SELECT NOW()`). Bổ sung tối giản (không tạo lớp trừu tượng ngoài nhu cầu):
  - **`app/Core/Response.php`** (mới): hợp đồng phản hồi HTTP (status + headers + body) + factory `ok/serviceUnavailable/notFound/methodNotAllowed` + `withHeader/withBody` immutable.
  - **`app/Core/Router.php`**: thêm `before(callable): self`; `dispatch()` chạy hook trước route, nếu hook trả `Response` thì dừng ngay. Hợp đồng cũ (test 12/12) không phá vỡ.
  - **`app/Core/Database.php`** (mới): lazy PDO từ config (mảng hoặc env `CINEMA_DB_*`); validate thiếu key (đặc biệt `password`) → `RuntimeException` fail-loud; hỗ trợ inject PDO (test cô lập, không dừng/xóa DB thật).
  - **`app/Core/Model.php`** (mới): abstract base, nhận `Database` qua constructor; helper `query()` / `fetchOne()` / `fetchAll()` / `execute()` / `lastInsertId()` — tất cả qua prepared statement.
  - **`app/Models/HealthModel.php`** (mới): chạy `SELECT NOW()` (hoặc `datetime('now')` cho SQLite — chỉ phục vụ test đơn vị). Ném `PDOException` khi DB thất bại.
  - **`app/Controllers/HealthController.php`** (mới): nhận `View` + `HealthModel`; KHÔNG truy vấn DB. Trả `Response` 200 + HTML render từ `health/index` (DB OK) hoặc 503 + HTML ngắn từ `health/unavailable` (DB fail). Bắt `PDOException` + mọi `Throwable`, log nội bộ qua `error_log`, KHÔNG đẩy password/DSN/stack trace ra body.
  - **`app/Views/health/{index,unavailable}.php`** (mới): chỉ render, escape bằng `$this->escape()`.
  - **`config/database.php`** (mới): đọc từ env, không secret hardcode.
  - **`routes/web.php`** (cập nhật): thêm `GET /health`.
  - **`public/index.php`** (cập nhật): ghi `Response` ra SAPI (status + headers + body) khi dispatch trả `Response`.
  - **Test mới (skill `tdd`):** `tests/Unit/Core/ResponseTest.php` (5 ca), `RouterBeforeHookTest.php` (4 ca), `DatabaseTest.php` (5 ca), `ModelTest.php` (2 ca) + `FakeModel.php` (subclass cho test Model). `tests/Unit/Controllers/HealthControllerTest.php` (3 ca) + `HealthModelTest.php` (2 ca). Tổng 31 test / 83 assertion, OK. Test cô lập: SQLite in-memory cho success path, PDO cổng đóng (127.0.0.1:1) cho failure path — MySQL container KHÔNG bị dừng/xóa.
  - **Test end-to-end `/health` fail (script):** `scripts/health_fail_check.php` (gọi controller trực tiếp) + `scripts/serve_health_fail.php` (chạy PHP built-in server ở cổng 9090 với env sai, xác minh HTTP 503 + body sạch qua curl). Cả hai đều chạy trong container `app`, không tác động MySQL.
  - **Test HTTP thật qua Apache:**
    - `GET /` → 200, `text/html; charset=UTF-8`, 2219 bytes.
    - `GET /health` → 200, body có "OK" + `2026-10-16 15:37:53` từ `SELECT NOW()`.
    - `GET /?test=1` → 200; `POST /` → 405 + `Allow: GET`; `GET /khong-ton-tai` → 404.
    - `GET /.env` → 403; `GET /docker/`, `/app/` → 404 (DocumentRoot giới hạn `public/`).
  - **`git diff --check`:** PASS (không có whitespace error). Untracked đã rà soát: 16 file mới (5 file chính `app/{Core,Controllers,Models,Views,config}`, 6 file test, 3 script tạm + 2 script helper; 1 file trong đó là `scripts/create_phase2.php` — bản nháp PHIÊN 5, **giữ theo lệnh người dùng**, không dùng, không xóa).
  - **Review giai đoạn 2 hiện tại:** **self-review thủ công** theo skill `code-review` (sub-agent `Task` tiếp tục bị lỗi tool wrapper trong phiên này, giống phiên 5). Đã đối chiếu từng mục với tài liệu `docs/{architecture,integration-plan,requirements}.md`: 3 mục yêu cầu KHÔNG có trong tài liệu hiện hành (architecture chỉ nói middleware ở bước 2, integration-plan bước 1 chỉ có PDO, không nói hook trước, không nói `/health` HTTP). Triển khai theo đúng yêu cầu người dùng đối chiếu, không tự ý tạo thêm lớp trừu tượng. **Chưa commit, chưa push** (theo yêu cầu).
