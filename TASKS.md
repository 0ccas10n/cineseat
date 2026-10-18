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
| 2.13 | Router hook `before(callable)` + short-circuit trả `Response` (mục 1 yêu cầu phiên 6) | ✅ | Phiên 6. `app/Core/Router::before()` chạy trước route handler; nếu hook trả `Response`, dispatch dừng ngay. `app/Core\Response` (status + headers + body) là hợp đồng phản hồi của dự án. Test: `tests/Unit/Core/{ResponseTest,RouterBeforeHookTest}.php` — 5 + 4 ca; xác minh hook trả null tiếp tục, trả Response dừng, nhiều hook chạy theo thứ tự, hook đầu trả Response short-circuit cả hook sau và handler. |
| 2.14 | `GET /health` Router → HealthController → HealthModel → View với `SELECT NOW()` (mục 3 yêu cầu phiên 6) | ✅ | Phiên 6. `app/Models/HealthModel.php` chạy `SELECT NOW()` (hoặc `datetime('now')` cho SQLite — chỉ phục vụ test). `app/Controllers/HealthController.php` gọi model, KHÔNG truy vấn DB. `app/Views/health/{index,unavailable}.php` chỉ render. `routes/web.php` đăng ký `GET /health`. Test: `tests/Unit/Controllers/HealthControllerTest.php` (3 ca) + `tests/Unit/Core/.../HealthModelTest.php` (2 ca) — 200 OK + 503 service unavailable KHÔNG lộ password/DSN/SQLSTATE/stack trace. Cú pháp tương thích MySQL+SQLite. |
| 2.15 | Cô lập test DB failure cho `/health` (không dừng/xóa DB đang dùng) | ✅ | Phiên 6. `app/Core/Database` chấp nhận inject PDO; test đơn vị dùng SQLite in-memory (success) + PDO cổng đóng 127.0.0.1:1 (failure) — MySQL container vẫn `Up + healthy` xuyên suốt. `scripts/health_fail_check.php` chạy từ container xác minh 503 + body sạch. `scripts/serve_health_fail.php` + PHP built-in server ở cổng 9090 xác minh end-to-end: HTTP 503, body không chứa `END-TO-END-FAIL-SECRET-XYZ`, `secret-db`, `SQLSTATE`, `PDOException`, `127.0.0.1`. |

## Giai đoạn 3 — Database

**Phạm vi & nguyên tắc chung**

- Toàn bộ schema tham chiếu `docs/database-design.md` (bản r2). Tài liệu đó là nguồn sự thật duy nhất cho tên bảng, cột, khóa ngoại, ràng buộc CHECK/UNIQUE, snapshot, chỉ số.
- Mọi thay đổi schema phải qua **migration** có version, có cặp `up` / `down` rõ ràng, **không sửa `docker/mysql/init.sql`** (file đó chỉ chạy khi volume `cinema_booking_mysql_data` rỗng — xem phiên 4).
- **MySQL DDL thực hiện implicit commit** trên `CREATE TABLE` / `ALTER TABLE` / `DROP TABLE` / `RENAME`; **không thể rollback bằng `ROLLBACK` SQL transaction**. Mọi down-script phải được viết tay và kiểm thử trên database test riêng trước khi áp dev.
- Công cụ migration: thuần PHP CLI chạy trong container `app` (`php bin/migrate.php up|down|status`), không phụ thuộc framework. Cấu hình DB lấy từ `config/database.php` (đã có ở giai đoạn 2) — hỗ trợ chuyển đổi giữa dev DB và test DB bằng env, **không hardcode** tên database trong code.
- **Tách bạch schema (migration) với seed (dữ liệu mẫu).** File seed không được chứa `CREATE TABLE`/`ALTER TABLE`. Mỗi file seed chỉ `INSERT` vào bảng đã có trong schema và phải khai báo rõ phụ thuộc (bảng cha, cột FK, giá trị enum hợp lệ).
- **Database test bắt buộc** cho mọi thử nghiệm up/down, FK, UNIQUE, CHECK, seed: tên `cinema_booking_test` (tách khỏi dev DB `cinema_booking`). Mọi script chạy migration/seed phải kiểm tra tên database qua biến cấu hình và từ chối thực thi nếu trỏ nhầm vào dev/prod (cơ chế guardrail: so sánh với danh sách cấm `['cinema_booking', 'mysql', 'information_schema', 'performance_schema', 'sys']`). **Không dùng `docker compose down -v`** để "reset" — sẽ mất dữ liệu dev; mọi reset phải qua lệnh `migrate down` đến mốc 0 rồi `migrate up` lại.
- **Mật khẩu seed KHÔNG bao giờ được log, in ra console, commit vào repo hay ghi vào tài liệu.** Mọi script seed mật khẩu phải đọc từ env, hash bằng `password_hash()` (PASSWORD_BCRYPT, cost ≥ 10), và verify mẫu chỉ bằng `password_verify()` ở test. Không tạo tài khoản mẫu trong môi trường production; seed chỉ chạy khi `CINEMA_APP_ENV ∈ {dev, test}`.
- Mọi test có dùng MySQL thật đặt trong nhóm `tests/Integration/` (PHPUnit group `integration`); unit test vẫn dùng SQLite in-memory như giai đoạn 2. **Tiêu chí nghiệm thu dựa trên hành vi dữ liệu và ràng buộc** (FK/UQ/CHECK bị vi phạm → exception đúng loại; rollback `migrate down` phục hồi đúng trạng thái trước up; seed chèn đúng số hàng, idempotent khi chạy lại, không vi phạm FK), **không đặt số lượng test tùy ý**.
- **Tổng số bảng vật lý sau 4 đợt:** `docs/database-design.md` định nghĩa **28 bảng nghiệp vụ** (đếm theo dictionary dòng 42–96, không tính `user_sessions` trùng v.v.). Ngoài ra, **migration tool tạo thêm 1 bảng metadata `schema_migrations`** (version, applied_at, checksum) để ghi vết các bản migration đã chạy — bảng này **không** nằm trong `database-design.md` và **không** tính vào 28 bảng nghiệp vụ. Vậy sau khi hoàn tất 4 đợt, database có **29 bảng vật lý** = 28 nghiệp vụ + 1 `schema_migrations`. Mọi ca test `SHOW TABLES` / `information_schema.tables` phải tính đúng con số này (vd. test đếm tổng số bảng = 29; test đếm bảng có trong `database-design.md` = 28).

**Phân đợt theo phụ thuộc (khóa ngoại)**

Bảng dưới đây ánh xạ từ `TASKS.md` 3.1 (mục gốc dùng tên `booking_seats`) sang tên chính thức trong `docs/database-design.md`. Lý do chuẩn hoá: `database-design.md` quy định hai bảng tách biệt — `booking_items` (1 hàng = 1 ghế, snapshot giá/tọa độ, **không có `quantity`**) và `booking_concessions` (1 hàng = 1 dòng đồ ăn, có `quantity 1..20`). Tên `booking_seats` trong `TASKS.md` 3.1 dễ hiểu nhầm là bảng danh sách ghế (n–m đơn thuần) và bỏ qua phần đồ ăn. Giữ nguyên ý nghĩa nghiệp vụ "ghế thuộc đơn" = `booking_items`; bổ sung `booking_concessions` vì cùng phụ thuộc `bookings` và đã được `database-design.md` định nghĩa.

| Bảng trong `TASKS.md` 3.1 (cũ) | Tên chính thức trong `database-design.md` | Đợt | Ghi chú |
|---|---|---|---|
| `users` | `users` | Đợt 1 | Có `password_hash` (không log). Identity controller/UI ở **giai đoạn 4.6**, không thuộc giai đoạn 3. |
| `movies` | `movies` | Đợt 1 | TMDB import thuộc giai đoạn 6 (bước 11 của `integration-plan.md`); giai đoạn 3 chỉ tạo schema + seed fixture nội bộ. |
| `rooms` | `rooms` | Đợt 1 | Phụ thuộc `cinemas`. Seed tối thiểu 1–2 phòng/rạp. |
| `seats` | `seats` | Đợt 1 | Phụ thuộc `rooms` + `seat_types`. Seed layout có hàng không đều để test giới hạn layout. |
| `showtimes` | `showtimes` | **Đợt 2** | Phụ thuộc `movies` + `rooms`. **Không seed ở đợt 1.** |
| `bookings` | `bookings` | **Đợt 3** | Phụ thuộc `users`/`user_sessions`/`showtimes`. **Không seed ở đợt 1 và 2.** |
| `booking_seats` (đổi tên) | `booking_items` | **Đợt 3** | Phụ thuộc `bookings` + `showtime_seats`. Mỗi hàng = 1 ghế đã chốt. |
| (bổ sung) | `booking_concessions` | **Đợt 3** | Phụ thuộc `bookings` + `concessions`. Có `quantity`. Cùng đợt với `booking_items` vì cùng phụ thuộc `bookings`. |
| (chưa có trong 3.1) | `roles`, `user_roles`, `user_sessions` | Đợt 1 | Cần cho `user_id` FK trong các bảng sau. Identity/session controller ở giai đoạn 4.6; đợt 1 chỉ tạo bảng. |
| (chưa có trong 3.1) | `cinemas`, `seat_types`, `genres`, `movie_genres` | Đợt 1 | Bảng catalog/danh mục cần cho FK. |
| (chưa có trong 3.1) | `price_rules`, `showtime_seats` | Đợt 2 | Phụ thuộc `showtimes` + `seats`. |
| (chưa có trong 3.1) | `seat_holds` | Đợt 3 | Phụ thuộc `user_sessions` + `showtimes`. |
| (chưa có trong 3.1) | `concessions` | Đợt 3 | Danh mục đồ ăn. |
| (chưa có trong 3.1) | `payment_transactions`, `payment_notifications`, `payment_reviews` (3 bảng payment_*) | **Đợt 4** | Phụ thuộc `bookings` (FK `confirmed_payment_id` thêm sau khi cả 2 bảng có). Mock payment UI ở giai đoạn 6. |
| (chưa có trong 3.1) | `refunds` (1 bảng refund riêng) | **Đợt 4** | Phụ thuộc `payment_transactions` + `payment_reviews`. Refund ledger tách khỏi 3 bảng payment_* vì có vòng đời (requested/approved/processing/...) riêng. |
| (chưa có trong 3.1) | `tickets`, `booking_access_tokens` | **Đợt 4** | Phụ thuộc `booking_items`. |
| (chưa có trong 3.1) | `outbox_messages`, `idempotency_keys`, `audit_logs` | **Đợt 4** | Không phụ thuộc FK nghiệp vụ, nhưng thuộc nhóm vận hành — để cùng đợt 4 để gom migration. |

**Đợt 1 — Identity + Catalog (nền tảng cho đợt 2/3/4)**

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 3.1.1 | Tạo tool `bin/migrate.php` + `bin/seed.php` chạy trong container `app`, có guardrail chống trỏ nhầm DB | ✅ (2/2) | Phiên 8 (`migrate.php`) + phiên 9 (`seed.php`). `bin/migrate.php`: up/down/status, --to=<v>, dùng `App\Core\Database` + bảng metadata `schema_migrations` (version, applied_at UTC, checksum SHA-256); từ chối up/down ở production; từ chối nếu `CINEMA_DB_NAME` ∈ {cinema_booking, mysql, information_schema, performance_schema, sys} (2/2 case). `bin/seed.php`: 2 subcommand `seed` (chạy fixture đợt 1 qua `database/seeds/dev/seed_runner.php`, 1 transaction, `INSERT ... SELECT ... WHERE NOT EXISTS` theo UQ, rollback nếu lỗi) + `status` (in `SELECT COUNT(*)` cho 8 bảng nghiệp vụ). **Guardrail `seed.php` theo lệnh phiên 9**: ENV check `CINEMA_APP_ENV ∈ {dev, test}` CHẠY TRƯỚC subcommand (từ chối giá trị thiếu/rỗng/khác, exit 4); kiểm tra `SELECT DATABASE()` trên kết nối thật phải bằng `cinema_booking_test` (không chỉ dựa vào `CINEMA_DB_NAME`); từ chối DB cấm (exit 3); từ chối kết nối fail (exit 6); thiếu schema → gợi ý migrate (exit 5). Hàm `assertSeedGuard()` exported để gọi từ test trực tiếp. Test: `tests/Integration/Seed/SeedCliGuardTest.php` 6 ca (5 pass + 1 skip khi schema đã sẵn sàng) — chạy thật trong container, không mock. |
| 3.1.2 | Tạo `database/migrations/2026_10_17_001_init_identity_catalog.sql` (roles, users, user_roles, user_sessions, cinemas, rooms, seat_types, seats, movies, genres, movie_genres) **+ bảng metadata `schema_migrations`** (version, applied_at, checksum) cho migrator | ✅ | Phiên 8. Tách 2 file: `.up.sql` + `.down.sql`. InnoDB + utf8mb4 + utf8mb4_0900_ai_ci; thứ tự tạo theo phụ thuộc FK (roles/cinemas/seat_types/genres → users/rooms/movies → user_roles/user_sessions → seats → movie_genres). Down theo thứ tự ngược phụ thuộc. Sau đợt 1, tổng bảng vật lý = 12 (11 nghiệp vụ + 1 metadata) — đã xác minh bằng `SHOW TABLES` trên `cinema_booking_test`. |
| 3.1.3 | Tạo `database/seeds/dev/` cho đợt 1: 1 admin role, 1 staff role, 1 customer role, 1 rạp, 2 phòng, layout ghế (một phòng có hàng không đều + 1 ghế blocked), 1 seat_type standard + 1 vip, 3 phim fixture | ✅ | Phiên 9. **`database/seeds/dev/seed_runner.php`** (file PHP — KHÔNG file SQL riêng, theo lệnh người dùng "không xây framework, dùng `INSERT ... SELECT ... WHERE NOT EXISTS` trên khóa UQ thực tế, không `INSERT IGNORE`"). **Hàm `CinemaBooking\Seed\run(PDO, dbName, appEnv): int`** exposed; gọi được từ `bin/seed.php seed` hoặc từ test trực tiếp (test dùng PDO inject). **Guardrail trong runner** (bổ sung phiên 9 sau rà soát): `assertSeedEnv()` chạy TRƯỚC `beginTransaction()`, trên CHÍNH `$pdo` sẽ ghi: (a) `appEnv ∈ {dev, test}`; (b) `dbName` không thuộc `SEED_FORBIDDEN_DATABASES_RUNNER`; (c) `SELECT DATABASE() === 'cinema_booking_test'` trên kết nối thật. Vi phạm → in STDERR + trả 1, KHÔNG mở transaction. Vi phạm trong transaction (PDOException) → rollback + trả 1. Mọi DML trong 1 transaction. Phạm vi fixture: 3 roles (admin/staff/customer), 1 cinema (code `FIXTURE-CINEMA`), 2 rooms (R1 = 80 ghế all standard; R2 = 46 ghế tổng: 5 hàng × 8 cột + hàng 6 × 6 cột; 1 ghế R2-6-3 is_active=0 vẫn dùng seat_type standard, 1 ghế R2-5-8 dùng seat_type vip), 2 seat_types (standard/vip), 3 fixture movies (slug `fixture-*`, **tmdb_id = NULL** vì TMDB import thuộc giai đoạn 6, **cả 3 đều status='published'** theo lệnh người dùng phiên 9 chốt, duration > 0), 3 fixture genres (name `fixture-genre-action/drama/history`, **tmdb_id = NULL** vì schema không có UQ name — idempotency ổn định nhờ `WHERE NOT EXISTS (... WHERE name = ?)` ở app-level, KHÔNG dựa vào `tmdb_id` nullable), 4 movie_genres. **KHÔNG seed users/user_roles/user_sessions/password** (theo lệnh người dùng). Idempotency: mỗi INSERT dùng `INSERT ... SELECT ... WHERE NOT EXISTS` theo khoá ổn định thực tế (roles.code, rooms(cinema_id,code), seats(room_id,row_index,col_index), movies.slug, genres.name, movie_genres PK). Test: `tests/Integration/Seed/Wave1SeedTest.php` **15 ca — 15 pass** (gồm 4 ca mới cho runner guardrail: env sai / env rỗng / dbName cấm / SELECT DATABASE() mismatch; 2 ca mới cho status: `testNewFixtureMoviesDefaultToPublished` cô lập trong transaction (xoá pre-existing + chạy seed + ROLLBACK) để xác minh cả 3 fixture mới đều `status='published'`, `testSeedRunDoesNotOverwriteExistingStatus` xác minh chạy seed lần 2 KHÔNG ghi đè status người dùng đã sửa). Mỗi test track id do chính nó tạo (array_diff before/after) + chỉ xóa id đó theo thứ tự FK (seats → movie_genres+movies → genres → rooms → cinemas → roles). Test `SeedCliGuardTest.php` 6 ca (5 pass + 1 skip khi schema đã sẵn sàng). Tổng **52 tests = 51 passed, 1 skipped, 0 failed; integration = 20 passed, 1 skipped** (165 assertion). **Skip KHÔNG tính là pass.** |
| 3.1.4 | Integration test đợt 1: `up` thành công; FK chặn insert vi phạm (user thiếu role, seat ngoài room, movie_genres trùng); UNIQUE chặn trùng email/slug/tọa độ; `down` xoá sạch; chạy `up` lại idempotent; `SHOW TABLES` đếm đúng 12 bảng; `schema_migrations` ghi đúng version/Applied_at | ✅ | **Phiên 10 — test PHPUnit tự động** (`tests/Integration/Database/Wave1Test.php`, 28 pass + 1 skip, 109 assertion). Coverage: `SHOW TABLES`=12; `schema_migrations` ghi version `2026_10_17_001_init_identity_catalog` + applied_at UTC + checksum SHA-256; `bin/migrate.php up` idempotent (no-op, exit 0); FK 6/6 SQLSTATE 23000/1452; UQ 11/11 SQLSTATE 23000/1062; CHECK 5/5 SQLSTATE HY000/3819; Positive 3/3. Non-destructive: mọi test DML chạy trong transaction, ROLLBACK trong `finally`; dùng prefix `w1test-` tránh xung đột. Cô lập: verify `SELECT DATABASE() === 'cinema_booking_test'` trong setUp. **Coverage còn thiếu** (ghi rõ): `down + up` cycle cần DB rỗng, `cinema_booking_test` hiện có seed → test `testDownAndUpCycleRequiresEmptyDatabase` skipped + đề xuất cách cô lập (tạo `cinema_booking_w1test` rỗng qua root). Tổng dự án: **81 tests = 79 passed, 2 skipped, 0 failed; integration = 48 passed, 2 skipped**. Skip KHÔNG tính là pass. |
| 3.1.5 | **Phát hiện partial / interrupted migration bên trong một file `.up.sql`** | ⬜ | **CHƯA ĐẠT** (xác minh sau commit `9a40b36`). Migrator hiện chỉ ghi `pending` cho version chưa ghi metadata; **không** chủ động cảnh báo "đối tượng DDL đã tồn tại, migration đang dở" khi re-run. Test thực tế với file 2-câu-DDL (câu 1 commit ngầm + câu 2 fail FK): 4 lần `up` liên tiếp đều fail với cùng `PDOException code=HY000`, bảng `__partial_s1__` còn tồn tại, version không có trong `schema_migrations`. **Đây là giới hạn đã xác minh, KHÔNG phải yêu cầu cải tiến đã duyệt.** Các phương án kỹ thuật dưới đây chỉ mang tính **tham khảo** (gợi ý của phiên ghi tài liệu, người dùng chưa chốt): cột `ddl_objects TEXT` trên `schema_migrations`, hoặc bảng phụ `schema_migration_ddl_log(version, object_kind, object_name, created_at)` ghi sau mỗi câu DDL thành công; khi re-run version `pending`, đối chiếu danh sách với `information_schema` để cảnh báo. **KHÔNG tự triển khai các phương án này**; **KHÔNG coi là yêu cầu bắt buộc trước đợt 2**. Nếu người dùng muốn xử lý, sẽ tạo task mới với phạm vi + tiêu chí rõ ràng sau khi chốt phương án. Tài liệu: `HANDOFF.md` mục "Xác minh partial failure — không chủ động". |

**Đợt 2 — Scheduling + Inventory**

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 3.2.1 | Tạo `database/migrations/2026_10_16_002_scheduling_inventory.sql` (showtimes, price_rules, showtime_seats) | ⬜ | Snapshot `movie_title_snapshot` + `duration_minutes_snapshot` trên `showtimes`. `showtime_seats` tạo 1 hàng/ghế khi publish. |
| 3.2.2 | Tạo `database/seeds/dev/` cho đợt 2: 1 suất gần `sales_close_at`, 1 suất qua 00:00, 1 suất cancelled, 1 suất đã đóng bán; seed chèn `showtime_seats` cho mỗi suất open | ⬜ | Không seed booking/hold (chưa đến đợt 3). |
| 3.2.3 | Integration test đợt 2: `starts_at < ends_at <= occupied_until`; `sales_open_at < sales_close_at <= starts_at`; FK chặn suất trùng phòng; `down` xoá sạch; idempotent | ⬜ | Test trên `cinema_booking_test`. |

**Đợt 3 — Holds + Bookings + Concessions**

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 3.3.1 | Tạo `database/migrations/2026_10_16_003_holds_bookings_concessions.sql` (seat_holds, bookings, booking_items, concessions, booking_concessions) | ⬜ | Lưu ý `bookings.confirmed_payment_id` thêm ở đợt 4 (khi `payment_transactions` có FK ngược). |
| 3.3.2 | Tạo `database/seeds/dev/` cho đợt 3: 1 booking fixture trên 1 suất open, 1 hold released, 1 concession active + 1 ngừng bán | ⬜ | Chỉ seed sau khi đợt 2 đã có suất open. |
| 3.3.3 | Integration test đợt 3: FK/UQ `booking_items` (1 hàng = 1 ghế, không quantity); `booking_concessions.quantity 1..20`; `total = subtotal - discount >= 0`; UQ `bookings(hold_id)`; `down` xoá sạch; idempotent | ⬜ | Test trên `cinema_booking_test`. |

**Đợt 4 — Payments + Tickets + Operations**

| # | Task | Trạng thái | Ghi chú |
|---|---|---|---|
| 3.4.1 | Tạo `database/migrations/2026_10_16_004_payments_tickets_operations.sql` (payment_transactions, payment_notifications, payment_reviews, refunds, tickets, booking_access_tokens, outbox_messages, idempotency_keys, audit_logs) | ⬜ | Migration cuối cùng thêm FK `bookings.confirmed_payment_id → payment_transactions(id, booking_id)` (theo `database-design.md` dòng 66). |
| 3.4.2 | Tạo `database/seeds/dev/` cho đợt 4 (nếu cần): ví dụ vài payment_review `open`, vài outbox `pending` | ⬜ | Không seed payment thật; chỉ fixture phục vụ test. |
| 3.4.3 | Integration test đợt 4: FK/UQ/CHECK trên payment ledger; FK ngược `bookings.confirmed_payment_id`; refund amount ≤ captured_amount_vnd; ticket UQ `(showtime_id, seat_id)`; idempotency key UQ; audit log append-only | ⬜ | Test trên `cinema_booking_test`. |
| 3.4.4 | Tạo Model PHP tương ứng từng bảng (User, Movie, Room, Seat, Cinema, SeatType, Showtime, PriceRule, ShowtimeSeat, SeatHold, Booking, BookingItem, BookingConcession, Concession, PaymentTransaction, PaymentNotification, PaymentReview, Refund, Ticket, BookingAccessToken, OutboxMessage, IdempotencyKey, AuditLog, Role, UserRole, UserSession, Genre, MovieGenre) | ⬜ | Kế thừa `App\Core\Model` (đã có ở giai đoạn 2). Model chỉ truy cập dữ liệu; controller gọi qua model; không echo. |
| 3.4.5 | Test Model tích hợp MySQL: mỗi Model có ≥1 test ghi/đọc qua `cinema_booking_test`, xác minh ràng buộc (FK/UQ/CHECK) bị vi phạm → `PDOException` đúng loại | ⬜ | Không đếm số lượng test cố định; tiêu chí là hành vi dữ liệu đúng. |

**Đợt 3 hoàn tất khi cả 3.1.x, 3.2.x, 3.3.x, 3.4.x đều ✅.** Trong quá trình làm, từng task cập nhật trạng thái riêng; **không** đánh dấu cả giai đoạn 3 xong khi mới chỉ xong đợt 1.

**Lưu ý kiến trúc session (giữ nguyên từ `database-design.md` dòng 45 + 106 + `architecture.md` dòng 220)**

Bảng `user_sessions` cần phân biệt rõ **4 tình huống** ảnh hưởng đến `id` (PK nội bộ) so với `secret`/`sid_hash`:

1. **Guest session hoạt động bình thường:** cột `user_id` NULL; `payload` chỉ chứa CSRF + client fingerprint. Cookie giữ `secret` ngẫu nhiên; server hash thành `sid_hash BINARY(32)` để tra cứu. `user_sessions.id` chỉ được bind vào `seat_holds.session_id` / `bookings.session_id` ở service giữ ghế/đặt vé.
2. **Guest session được nâng thành authenticated session lúc login:** cùng một hàng `user_sessions`, **`user_sessions.id` được giữ nguyên** để `seat_holds.session_id` / `bookings.session_id` không đổi owner; gán `user_id` mới, cập nhật `payload`. Đồng thời **rotate `secret` cookie và `sid_hash`** (cập nhật `rotated_at = NOW()`). `revoked_at` vẫn NULL. Lý do rotate: chống session fixation — secret cũ bị vô hiệu hoá để attacker không replay cookie cũ sau khi user đã đăng nhập.
3. **Logout / thu hồi cưỡng bức:** cập nhật `revoked_at = NOW()` trên hàng hiện tại. Secret cũ vô hiệu ngay. Không xoá hàng; `audit_logs` và `seat_holds` vẫn tham chiếu được để truy vết. Không mở quyền bằng email sau logout.
4. **Một lần đăng nhập độc lập sau khi session cũ đã revoke** (vd. user logout xong, đăng nhập lại trong cùng tab/trình duyệt khác): **tạo hàng `user_sessions` mới**, sinh `id` mới, `secret` mới, `sid_hash` mới, `rotated_at` NULL. **KHÔNG ghi chung rằng `user_sessions.id` "giữ nguyên kể cả khi đăng nhập lại"** — chỉ giữ nguyên trong trường hợp (2) guest→auth liền mạch; trường hợp (4) tạo id mới là bình thường.

**Tóm tắt chính xác (ghi trong báo cáo, test fixture và code):**

- **Cái rotate khi login/session regeneration (trường hợp 2):** `secret` cookie + `sid_hash` (lookup key); cột `user_sessions.rotated_at` ghi timestamp rotate gần nhất. **`user_sessions.id` giữ nguyên** vì guest session đã gắn vào `seat_holds`/`bookings` trước đó.
- **Cái KHÔNG rotate ở trường hợp (2):** `user_sessions.id` (PK).
- **Cái tạo mới ở trường hợp (4):** cả `user_sessions.id`, `secret`, `sid_hash` đều mới; `rotated_at` NULL vì chưa qua lần rotate nào.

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
- **Phiên 8 (16:55, ngày 17/10/2026):** Triển khai migration đợt 1 theo tài liệu đã duyệt. Phạm vi: chỉ migration DDL + hạ tầng migrator + test chứng minh ràng buộc có tác dụng. KHÔNG làm seed (thuộc 3.1.3, phiên sau).
  - **Hạ tầng migrator (`bin/migrate.php`):** PHP CLI trong container `app`; hỗ trợ `up`, `down`, `status`, `--to=<version>`. Đọc config từ `config/database.php` (đã có ở phiên 6). Bảng metadata `schema_migrations` (version VARCHAR(64) PK, applied_at DATETIME(6) UTC dùng `UTC_TIMESTAMP(6)`, checksum CHAR(64) SHA-256) — tạo trước khi chạy lệnh. Ghi metadata SAU khi DDL OK. Guardrail từ chối nếu `CINEMA_DB_NAME` ∈ {cinema_booking, mysql, information_schema, performance_schema, sys} — đã test 2/2 case (exit 3). Từ chối up/down ở production. Tên file: `YYYY_MM_DD_NNN_name.up.sql` / `.down.sql` (regex đã sửa từ `\d{8}` thành `\d{4}(_\d{2}){2}` để khớp format phiên 7). KHÔNG tự ý tạo thêm lớp trừu tượng ngoài `App\Core\Database` đã có.
  - **Migration đợt 1 (`database/migrations/2026_10_17_001_init_identity_catalog.{up,down}.sql`):** 11 bảng nghiệp vụ theo `docs/database-design.md` mục 3 dictionary. InnoDB + utf8mb4 + utf8mb4_0900_ai_ci. Mỗi bảng có `id` PK `BIGINT UNSIGNED AUTO_INCREMENT`, `created_at` + `updated_at` DATETIME(6) NULL. Thứ tự tạo theo phụ thuộc FK (cha trước, con sau): roles → cinemas → seat_types → genres → users → rooms → movies → user_roles → user_sessions → seats → movie_genres. Tất cả FK dùng `ON DELETE RESTRICT ON UPDATE RESTRICT` (trừ `movie_genres.movie_id` cascade vì dictionary ghi "không tái sử dụng…"; thực tế `movie_genres` nối N–N không có chứng từ, cascade OK). CHECK allowlist cho `users.status` ∈ {active, locked}, `movies.status` ∈ {draft, published, archived}; CHECK `movies.duration_minutes > 0`, `seats.coords > 0`, `rooms.row_count > 0`. Index theo dictionary.
  - **Chuẩn bị DB test:** Tạo `cinema_booking_test` bằng root (1 lần); cấp quyền SELECT/INSERT/UPDATE/DELETE/CREATE/ALTER/DROP/INDEX/REFERENCES/CREATE VIEW/SHOW VIEW/CREATE ROUTINE/ALTER ROUTINE/EXECUTE/EVENT/TRIGGER cho `cinema_app@%` **chỉ trên `cinema_booking_test`**. Quyền trên `cinema_booking` (dev) giữ nguyên `ALL PRIVILEGES` (không đụng). Không chạm volume, không xóa dữ liệu. Lệnh dùng: `docker compose exec db mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "..."`. PowerShell cần load `.env` trước; mật khẩu chỉ ở env, không in ra báo cáo.
  - **Kiểm chứng thực tế (chạy trong container `app`, trên `cinema_booking_test`):**
    - `bin/migrate.php status` (lần đầu) → 1 file `pending`, `SHOW TABLES` rỗng.
    - `bin/migrate.php up` → `[up] applied 2026_10_17_001_init_identity_catalog`.
    - `bin/migrate.php status` (sau up) → `applied` + checksum SHA-256.
    - `SHOW TABLES` trên `cinema_booking_test` → đếm đúng 12 bảng (11 nghiệp vụ + 1 `schema_migrations`); `SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'cinema_booking_test'` = 12.
    - `bin/migrate.php up` (lần 2) → idempotent: không tạo bảng trùng, không apply lại; `SHOW TABLES` vẫn 12. **Phạm vi idempotent: chỉ áp dụng khi UP thành công toàn bộ file (câu DDL dùng `CREATE TABLE IF NOT EXISTS`); KHÔNG đảm bảo re-run an toàn khi UP fail giữa chừng — xem mục "Xác minh partial failure" bên dưới và task 3.1.5.**
    - `bin/migrate.php down` → xoá 11 bảng nghiệp vụ; `schema_migrations` được GIỮ (là metadata của migrator, không tính trong 28 nghiệp vụ); `SHOW TABLES` còn 1.
    - `bin/migrate.php up` (sau down) → áp lại OK.
    - Test ràng buộc qua script tạm `_check_constraints.php` (đã xóa trước khi commit): **25/25 OK** — FK (6 ca vi phạm `parent missing` → SQLSTATE 23000 driver 1452), UQ (11 ca vi phạm `duplicate` → SQLSTATE 23000 driver 1062), CHECK (5 ca vi phạm → SQLSTATE HY000 driver 3819), positive (3 ca).
    - Guardrail: `CINEMA_DB_NAME=cinema_booking` → `[migrate] Refusing to migrate against forbidden database` (exit 3); `CINEMA_DB_NAME=mysql` → cùng thông báo (exit 3).
    - DB dev `cinema_booking` KHÔNG bị ảnh hưởng: `SHOW TABLES` trên `cinema_booking` rỗng (chưa có schema nghiệp vụ — đúng kỳ vọng; dev sẽ được migrate khi người dùng cho phép).
  - **Xác minh partial failure bên trong cùng một migration (bổ sung sau commit, trước khi push):** tạo migration tạm `2099_01_01_900_partial_failure_s1.up.sql` gồm 2 câu DDL (câu 1 `CREATE TABLE IF NOT EXISTS __partial_s1__` OK + câu 2 `ALTER TABLE __partial_s1__ ADD CONSTRAINT FK` tham chiếu bảng không tồn tại → fail). Chạy `up` 4 lần liên tiếp không sửa SQL, không dọn bảng: tất cả đều fail với `PDOException code=HY000` (error 1824, FK reference, **không phải** error 1050 "table already exists"); bảng `__partial_s1__` còn tồn tại; version không có trong `schema_migrations`. MySQL `general_log` xác nhận câu 2 luôn fail tại cùng vị trí, không có lỗi "table already exists" nào phát sinh. **Kết luận:** migrator hiện **KHÔNG** chủ động phát hiện partial failure; `pending` chỉ có nghĩa "chưa ghi metadata thành công", **không** đồng nghĩa "DB sạch". Khi UP lỗi, **bắt buộc** kiểm tra trực tiếp DB (đối tượng DDL đã có) trước khi re-run; không mặc định rerun an toàn. Cải tiến snapshot đối tượng DDL — task 3.1.5. Dọn dẹp: xoá 2 file sentinel, drop bảng `__partial_s1__`; DB test về 12 bảng / 1 version; DB dev không bị ảnh hưởng.
  - **PHP unit test cũ (31/31 pass, 83 assertion) — KHÔNG bị ảnh hưởng.**
  - **Chưa có file test PHPUnit group `integration` chính thức** (`tests/Integration/Database/Wave1Test.php`); việc kiểm chứng ràng buộc trong phiên này dùng script tạm + `bin/migrate.php` CLI. Bước sau sẽ viết test PHPUnit group `integration` chạy trên `cinema_booking_test` để khớp tiêu chí `TASKS.md` 3.1.4.
  - **Git cuối phiên 8 (sau commit `9a40b36`):** `git status --short` chỉ có untracked `scripts/create_phase2.php` (bản nháp phiên 5, giữ nguyên theo lệnh người dùng); `git diff --check` PASS; commit `9a40b36` chưa push.
  - **Điểm cần người dùng chốt cho phiên sau:** (1) Triển khai `bin/seed.php` + seed đợt 1 (3.1.3); (2) Viết test PHPUnit group `integration` cho đợt 1 (3.1.4 còn 🟡); (3) Push commit `9a40b36` lên `main` (chưa push theo yêu cầu phiên 8); (4) Có nên dùng `CINEMA_DB_NAME=cinema_booking_test` làm mặc định khi chạy migration trong container `app` (cần đổi `compose.yaml` để truyền biến mới, hoặc chỉ truyền qua `-e` khi chạy)?; (5) Có muốn xử lý giới hạn phát hiện partial failure (ghi trong 3.1.5) không — nếu có, cần chốt phương án cụ thể (cột `ddl_objects`, bảng phụ `schema_migration_ddl_log`, hoặc cách khác) trước khi giao task. **Các phương án kỹ thuật ghi trong tài liệu hiện chỉ là tham khảo, KHÔNG tự triển khai, KHÔNG coi là yêu cầu bắt buộc trước đợt 2.**
- **Phiên 9 (00:55, 18/10/2026 → 01:35, 18/10/2026):** Triển khai seed đợt 1 theo phạm vi đã duyệt trong plan `docs/plans/2026-10-18-wave1-seed.md` (task 1-4) với 5 điều chỉnh bắt buộc của người dùng. Tất cả lệnh PHP/Composer/test chạy trong container `app` qua Docker. **Rà soát cuối trước commit (cùng phiên, sau phần triển khai):** 5 mục yêu cầu của người dùng, sửa tối thiểu không mở rộng phạm vi. **Chốt cuối (cùng phiên, sau rà soát):** 6 mục yêu cầu của người dùng — sửa status 3 phim fixture về 'published' (bỏ draft/archived), bổ sung 2 test cho status, stage riêng 6 file, commit local.
  - **Trước khi code:** đọc thực tế `database/migrations/2026_10_17_001_init_identity_catalog.up.sql` (xác nhận: UQ seats(room_id,row_index,col_index), UQ rooms(cinema_id,code), UQ roles/cinemas/seat_types code, CHECK seats(row_index>0 AND col_index>0), CHECK movies.status allowlist, CHECK duration_minutes>0, FK toàn RESTRICT trừ movie_genres CASCADE) + `phpunit.xml` (chỉ có testsuite `unit`, thiếu `integration`).
  - **`bin/seed.php`** (mới, ~140 dòng): CLI 2 subcommand `status` + `seed`. ENV check `CINEMA_APP_ENV ∈ {dev, test}` CHẠY TRƯỚC subcommand (từ chối thiếu/rỗng/khác, exit 4) — đảm bảo ENV fail sớm ngay cả khi gõ subcommand sai. Tiếp theo: `SELECT DATABASE()` trên kết nối thật phải bằng `cinema_booking_test` (không chỉ dựa `CINEMA_DB_NAME`); DB cấm → từ chối (exit 3); kết nối fail → từ chối (exit 6); thiếu schema → gợi ý `bin/migrate.php up` (exit 5). Hàm `assertSeedGuard()` exported để test gọi trực tiếp (theo yêu cầu "áp dụng cả khi gọi seed runner trực tiếp"). Status dùng `SHOW TABLES` (cinema_app user không có quyền SELECT trên `information_schema.tables`, xác minh runtime).
  - **`database/seeds/dev/seed_runner.php`** (mới, ~280 dòng, namespace `CinemaBooking\Seed`): 1 transaction; mỗi INSERT dùng `INSERT ... SELECT ... WHERE NOT EXISTS` theo UQ thực tế (KHÔNG `INSERT IGNORE`); PDOException → rollback toàn bộ + exit 1, KHÔNG nuốt lỗi. **Guardrail trong runner** (bổ sung rà soát cuối): `assertSeedEnv()` chạy TRƯỚC `beginTransaction()`, trên CHÍNH `$pdo` sẽ ghi: (a) `appEnv ∈ {dev, test}`; (b) `dbName` không thuộc `SEED_FORBIDDEN_DATABASES_RUNNER`; (c) `SELECT DATABASE() === 'cinema_booking_test'`. Vi phạm → in STDERR + trả 1. Phạm vi fixture: 3 roles (admin/staff/customer), 1 cinema (code `FIXTURE-CINEMA`), 2 rooms (R1 80 ghế = 8×10 all standard; R2 46 ghế tổng = 5×8 + 6×6; 1 ghế R2-6-3 is_active=0 seat_type=standard; 1 ghế R2-5-8 seat_type=vip), 2 seat_types, 3 fixture movies (slug `fixture-*`, **tmdb_id = NULL** theo plan "TMDB import thuộc giai đoạn 6", **cả 3 đều status='published'** theo lệnh người dùng phiên 9 chốt, duration > 0), 3 fixture genres (name `fixture-genre-action/drama/history`, **tmdb_id = NULL** theo plan; schema `genres` chỉ có UNIQUE trên `tmdb_id` (nullable) — idempotency ổn định nhờ `WHERE NOT EXISTS (... WHERE name = ?)` ở app-level, không bịa TMDB ID, không sửa schema), 4 movie_genres. KHÔNG seed users/user_roles/user_sessions/password.
  - **`tests/Integration/Seed/SeedCliGuardTest.php`** (mới, 6 ca — 5 pass + 1 skip): test gọi `bin/seed.php` qua `proc_open` subprocess (exit code + stderr thật). ENV rỗng, ENV=staging, DB cấm, connection fail, schema-missing skip khi schema đã sẵn, status OK trên test DB.
  - **`tests/Integration/Seed/Wave1SeedTest.php`** (mới, **15 ca — 15 pass** sau chốt cuối): test inject PDO thẳng vào `\CinemaBooking\Seed\run()` (theo yêu cầu test gọi seed runner trực tiếp). Mỗi test track id do CHÍNH NÓ tạo (array_diff before/after) và CHỈ xóa id đó theo thứ tự FK (seats → movie_genres+movies → genres → rooms → cinemas → roles) — KHÔNG reset DB. Bắt cảnh báo "row count dropped" nếu cleanup lỡ tay xóa dữ liệu có sẵn. **4 ca mới** (rà soát cuối) cho runner guardrail: `testRunnerRefusesInvalidAppEnvDirectly` (env=staging), `testRunnerRefusesEmptyAppEnvDirectly` (env=''), `testRunnerRefusesForbiddenDbNameDirectly` (dbName=cinema_booking), `testRunnerRefusesWrongActualDatabaseOnPdo` (PDO trỏ cinema_booking nhưng nói test → SELECT DATABASE() mismatch). **2 ca mới** (chốt cuối) cho status: `testNewFixtureMoviesDefaultToPublished` (xoá pre-existing fixture-movie trong transaction, chạy seed, verify cả 3 = 'published', ROLLBACK phục hồi DB — non-destructive), `testSeedRunDoesNotOverwriteExistingStatus` (đổi status phim thành 'archived', chạy seed, verify vẫn 'archived' — idempotency chỉ INSERT khi chưa có, KHÔNG UPDATE).
  - **`phpunit.xml`** (sửa nhỏ): thêm `<testsuite name="integration"><directory>tests/Integration</directory></testsuite>`. KHÔNG sửa `bin/migrate.php`, KHÔNG sửa migration đã commit, KHÔNG sửa `HANDOFF.md`, KHÔNG sửa `scripts/create_phase2.php`.
  - **Kết quả test (chạy trong container `app` qua Docker):** `vendor/bin/phpunit` — **52 tests = 51 passed, 1 skipped, 0 failed; integration suite = 20 passed, 1 skipped** (165 assertion, tăng từ 158). Unit suite 31/31 không đổi. **Test schema-missing skip** (`SeedCliGuardTest::testSeedRefusesIfSchemaMissing`) vì schema `cinema_booking_test` đã sẵn sàng; KHÔNG phá schema hiện tại chỉ để chạy ca đó. **Skip KHÔNG tính là pass** (theo lệnh người dùng). `git diff --check` PASS. Schema `cinema_booking_test` thêm 1 cinema, 2 rooms, 126 seats (1 inactive), 3 roles, 3 fixture movies (cả 3 'published' cho row mới tạo; row pre-existing giữ status cũ do idempotency), 3 fixture genres, 4 fixture movie_genres.
  - **End-to-end CLI thật (`bin/seed.php seed`) trên `cinema_booking_test`:** chạy 2 lần liên tiếp qua `docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ...`. Snapshot row counts: trước/sau lần 1/sau lần 2 đều = `roles=3, cinemas=1, rooms=2, seats=126, movies=3, genres=6, movie_genres=8, seat_types=2` (genres/movie_genres=6/8 gồm 3 fixture mới `fixture-genre-*` + 3 cũ từ phiên trước; KHÔNG tăng giữa 2 lần). Seats chi tiết: 125 active + **đúng 1 blocked** (R2-6-3). `bin/seed.php status` chạy OK sau 2 lần seed. DB dev `cinema_booking` KHÔNG bị động vào. KHÔNG `docker compose down -v`, KHÔNG reset, KHÔNG xóa dữ liệu có sẵn.
  - **Dữ liệu fixture thực sự nằm ở `database/seeds/dev/seed_runner.php` (KHÔNG có `database/seeds/dev/wave1.sql`).** Plan có đề cập `wave1.sql` nhưng báo cáo trước chỉ liệt kê `seed_runner.php`; file SQL KHÔNG tồn tại trong repo (xác minh bằng `ls database/seeds/` chỉ có `dev/seed_runner.php`). Không tạo file SQL chỉ để khớp tên plan — DML đã có trong PHP, idempotent theo UQ thực tế.
  - **Stage riêng 6 file, commit local:** `bin/seed.php`, `database/seeds/dev/seed_runner.php`, `tests/Integration/Seed/SeedCliGuardTest.php`, `tests/Integration/Seed/Wave1SeedTest.php`, `phpunit.xml`, `TASKS.md`. KHÔNG stage `HANDOFF.md`, `docs/plans/`, `scripts/create_phase2.php`. Commit message: `feat: add wave one fixtures and seed integration tests`. `git diff --cached --check` PASS. KHÔNG push.
  - **Giữ nguyên diff có sẵn trong `HANDOFF.md`, `docs/plans/`, `scripts/create_phase2.php`.** Không sửa `bin/migrate.php` / migration / composer.
- **Phiên 10 (18:15, ngày 18/10/2026) — Chốt đợt 1 (test verification + handoff):** Rà soát ngắn gọn trạng thái đợt 1 (git log, working tree, container, DB test). Phát hiện `tests/Integration/Database/Wave1Test.php` (28 ca, 109 assertion) đã viết và chạy pass thực tế từ phiên 10 trước nhưng chưa nằm trong commit nào. Người dùng chốt phương án 1: review file + commit cùng `HANDOFF.md` + `TASKS.md`. **Code-review self-run (skill `code-review`, sub-agent `Task` tiếp tục lỗi tool wrapper):** 6 tiêu chí người dùng — guard xác nhận `cinema_booking_test`, assertion FK 6/6 + UQ 11/11 + CHECK 5/5 + idempotent, cô lập transaction + ROLLBACK trong `finally`, không chạy down/up trên DB có dữ liệu (skip), 2 skip mô tả đúng, không tính pass — **tất cả PASS**. **Không sửa code** (đã pass thực tế; theo lệnh "Chỉ sửa lỗi cụ thể nếu phát hiện"). **Kết quả test thật (chạy lại trong container `app`):** unit **31/31 pass, 83 assertion**; integration **50 = 48 passed + 2 skipped + 0 failed, 191 assertion** (Wave1Test 28+1skip, Wave1SeedTest 15, SeedCliGuardTest 5+1skip). Tổng dự án: **81 tests = 79 passed + 2 skipped + 0 failed** (274 assertion). DB dev `cinema_booking` không bị ảnh hưởng. **Cập nhật tài liệu:** `TASKS.md` 3.1.4 từ 🟡 → ✅ (số liệu test thật, 2 skip mô tả rõ; 3.1.5 vẫn ⬜ chưa được duyệt); `HANDOFF.md` thêm Phiên 10 ở "Bước tiếp theo" + "Lịch sử phiên". **Stage riêng 3 file:** `tests/Integration/Database/Wave1Test.php`, `HANDOFF.md`, `TASKS.md`. Commit `test: finalize wave one database verification and handoff`. `git diff --cached --check` PASS. **Không amend commit cũ. Không push. Không triển khai đợt 2. Giữ `scripts/create_phase2.php` + `docs/plans/2026-10-18-wave1-seed.md`** (giữ theo lệnh cũ).
