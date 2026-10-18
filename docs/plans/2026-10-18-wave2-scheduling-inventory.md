# Wave 2 — Scheduling + Inventory (Implementation Plan, r2)

> **For agentic workers:** Phương án thực thi: agent chính (Cursor session) làm trực tiếp từng task theo từng step. Người dùng kiểm tra sau mỗi task. Tương ứng "Native" trong workflow `writing-plans`, nhưng **KHÔNG** tuyên bố dùng `superpowers:executing-plans` (skill chưa cài — xem `docs/ai-tooling.md` mục 3.4.2). Dựng theo cấu trúc `tests-first / red → green / commit` của skill `tdd` đã cài.

**Goal:** Triển khai 3 bảng nghiệp vụ đợt 2 theo `docs/database-design.md` (`showtimes`, `price_rules`, `showtime_seats`) + seed fixture 4 trạng thái suất chiếu. Phạm vi dừng ở DDL + seed + integration test trên `cinema_booking_test`. **KHÔNG** triển khai `ShowtimePublisher`/service/Controller/Route/View (thuộc bước 4 của `integration-plan.md`, chưa tới đợt 2). **KHÔNG** triển khai task 3.1.5 hay các đề xuất DDL chưa được duyệt.

**Architecture:**
- 1 file migration `database/migrations/2026_10_18_002_scheduling_inventory.{up,down}.sql` (DDL cho 3 bảng) chạy qua `bin/migrate.php` (đã có từ giai đoạn 1, đọc lại thực tế: dòng 25–37, 132–149, 228–301).
- 1 file seed mở rộng `database/seeds/dev/seed_runner.php` — thêm hàm `CinemaBooking\Seed\runWave2(PDO, string, string): int` (cách A: KHÔNG sửa `bin/seed.php`, giữ CLI cũ chỉ gọi `run()` cho đợt 1; test gọi `runWave2` trực tiếp giống pattern `Wave1SeedTest::runSeed` ở dòng 547–558). Seed dùng `INSERT ... SELECT ... FROM DUAL WHERE NOT EXISTS` (xem `seed_runner.php` dòng 138–154) để idempotent.
- Integration test `tests/Integration/Database/Wave2Test.php` (`@group integration`) kiểm tra DDL/FK/UQ/CHECK. Mở rộng `tests/Integration/Seed/Wave2SeedTest.php` (`@group integration`) kiểm tra seed. Pattern test lấy từ `Wave1Test.php` (12 bảng đợt 1 đã pass) + `Wave1SeedTest.php` (9 test pass).
- KHÔNG tạo `app/Services/ShowtimePublisher.php` hay bất kỳ service/Controller/Route/View nào ở đợt này. Có **đề xuất ngoài phạm vi** ở cuối plan (bước 4 `integration-plan.md`).

**Tech Stack:**
- PHP 8.4.13 CLI trong container `cinema_booking_app` (đã dựng ở giai đoạn 1).
- MySQL 8.4.11 trong container `cinema_booking_db`; DB test `cinema_booking_test` (đã tách ở phiên 8).
- `App\Core\Database` (signature `__construct(?array $config = null, ?PDO $pdoInject = null)` — đọc thực tế `app/Core/Database.php` dòng 35–42; service tương lai sẽ composition, KHÔNG kế thừa `App\Core\Model`).
- `App\Core\Model` (abstract; cung cấp `query/fetchOne/fetchAll/execute/lastInsertId`) — KHÔNG dùng cho đợt 2 vì không có service.
- PHPUnit 10.5.66 với 2 testsuite `unit` + `integration` (`phpunit.xml` đã có; integration chứa toàn bộ `tests/Integration/`).
- Composer PSR-4: `App\\` → `app/`, `App\Tests\\` → `tests/` (xem `composer.json`).

**Spec files (nguồn sự thật):**
- `docs/database-design.md` mục 1 quyết định nền tảng + mục 4 dictionary (3 bảng đợt 2 dòng 62–69) + mục 6 "Chuẩn khóa và phạm vi transaction" (dòng 110–120) + mục A "Công bố suất chiếu" (dòng 120–127) + mục 8 "Ví dụ kiểm chứng thiết kế" (ca D01, D02, D03, dòng 218–230).
- `docs/integration-plan.md` mục 1 "Phạm vi database & migration" (dòng 11–29) + mục 2 bước 2 "Database foundation" (dòng 26–33) + mục 4 ca D01/D02/D03 (dòng 64–69) + mục 7 "Các điều kiện cần trước triển khai thật".
- `docs/architecture.md` mục 3 kiến trúc + mục 5 invariant #1 (1 hàng/ghế/suất; giữ nhiều ghế all-or-nothing), #2 (lock theo thứ tự), #9 (khoảng chiếm phòng `[starts_at, occupied_until)`; khóa hàng room khi xếp lịch đồng thời).
- `docs/requirements.md` mục 1 (mục tiêu MVP: "khách xem danh sách phim và lịch chiếu") — chỉ reference, KHÔNG triển khai UI ở đợt 2.
- `TASKS.md` 3.2.1, 3.2.2, 3.2.3 (định nghĩa phạm vi đợt 2).
- `AGENTS.md` mục 3.4 (DB) + mục 5.2 (lệnh container).

---

## Global Constraints

(Trích nguyên văn hoặc diễn giải chính xác từ tài liệu dự án — mọi task tự động kế thừa.)

- **Nguồn sự thật schema:** `docs/database-design.md`. Mọi cột/kiểu/FK/UQ/CHECK/index phải khớp dictionary dòng 60–80. Nếu cần thêm/bớt, phải cập nhật `docs/database-design.md` trước rồi mới đổi migration.
- **MySQL DDL implicit commit:** `CREATE TABLE` / `ALTER TABLE` / `DROP TABLE` / `RENAME` chạy ngoài transaction ngầm; **không thể rollback bằng `ROLLBACK` SQL**. Mọi down-script viết tay theo thứ tự ngược phụ thuộc.
- **Database test bắt buộc** cho mọi thử nghiệm: tên `cinema_booking_test`, tách khỏi dev `cinema_booking`. Guardrail kế thừa `bin/migrate.php` (danh sách cấm `FORBIDDEN_DATABASES` dòng 63–69: `cinema_booking`, `mysql`, `information_schema`, `performance_schema`, `sys`) và `seed_runner.php::assertSeedEnv` (dòng 60–84). `bin/migrate.php` và `bin/seed.php` đã có; **KHÔNG sửa** trong đợt 2.
- **Tách DDL/DML:** file migration chỉ `CREATE/ALTER/DROP TABLE`; file seed chỉ `INSERT`. Seed đợt 2 tham chiếu bảng đã có ở đợt 1 (movies, rooms, cinemas, seat_types, seats) + 3 bảng mới tạo ở đợt 2. Mỗi INSERT dùng `INSERT ... SELECT ... FROM DUAL WHERE NOT EXISTS` (pattern `seed_runner.php` dòng 138–154).
- **Mật khẩu seed:** KHÔNG liên quan đợt 2 (không seed users).
- **Test có dùng MySQL thật thuộc nhóm `integration`** (PHPUnit `@group integration`). Mọi test DML chạy trong transaction, ROLLBACK trong `finally` (pattern `Wave1Test::testForeignKeyConstraintBlocksInvalidInsert` dòng 197–234). Dùng prefix `w2test-` cho mọi giá trị do test tạo tránh xung đột với seed đợt 1.
- **Tiêu chí nghiệm thu theo hành vi dữ liệu** (FK/UQ/CHECK bị vi phạm → `PDOException` đúng loại; `down` phục hồi đúng; seed idempotent khi chạy lại), **không đặt số lượng test cố định**.
- **Tổng số bảng vật lý sau đợt 2:** 11 (đợt 1) + 3 (đợt 2) = 14 bảng nghiệp vụ + 1 `schema_migrations` (metadata) = **15 bảng vật lý** trên `cinema_booking_test`. Mọi `SHOW TABLES` / `information_schema.tables` phải đếm đúng con số này (test `Wave1Test::testShowTablesCountsTwelveTablesExactly` dòng 101–116 là pattern).
- **Không tắt `foreign_key_checks` để che sai thứ tự FK** (lệnh cũ, vẫn giữ).
- **Không** dùng `docker compose down -v`; reset = `migrate down` → `migrate up` trên DB rỗng phụ. Không commit `.env` hay mật khẩu.
- **Không** triển khai task 3.1.5 (partial-failure detection) hay đề xuất DDL chưa được duyệt trong tài liệu.
- **Không** tạo `web.php` route / Controller / View / UI / service ở đợt 2.
- **Không** sửa `HANDOFF.md`, `TASKS.md` trong task này (chỉ người dùng commit ở phiên sau).
- **Giữ nguyên** `scripts/create_phase2.php` (bản nháp phiên 5, lệnh cũ) + `docs/plans/2026-10-18-wave1-seed.md` (plan đã dùng xong) — KHÔNG xóa, KHÔNG sửa, KHÔNG stage.
- **Giữ nguyên** `docs/plans/2026-10-18-wave2-scheduling-inventory.md` (bản r1, đã có) — file này sẽ bị thay thế bằng bản r2 (file hiện tại bạn đang đọc) theo quyết định của người dùng; không tự xóa bản r1.
- **Đợt 2 = DDL + seed + test, KHÔNG service.** `ShowtimePublisher`, race test, price_vnd lookup, CLI cho đợt 2 — ghi rõ là **đề xuất ngoài phạm vi** ở cuối plan, CHƯA được duyệt.

---

## Phạm vi đợt 2 đối chiếu tài liệu

| # | Việc | Tài liệu tham chiếu | Trong phạm vi đợt 2? |
|---|---|---|---|
| Migration DDL 3 bảng đợt 2 | `database-design.md` dòng 62–69 + `TASKS.md` 3.2.1 + `integration-plan.md` bước 2 dòng 26–33 | **CÓ** (task 3.2.1) |
| Seed fixture 4 trạng thái suất chiếu (open, draft, cancelled, closed) + showtime_seats cho 1 suất open | `TASKS.md` 3.2.2 + `integration-plan.md` mục 3 fixture tối thiểu dòng 47–50 | **CÓ** (task 3.2.2) |
| Integration test DDL/FK/UQ/CHECK + seed idempotent | `TASKS.md` 3.2.3 + `integration-plan.md` mục 4 ca D01–D03 dòng 64–69 | **CÓ** (task 3.2.3) |
| `ShowtimePublisher` service (create + publish + checkOverlap) | `integration-plan.md` **bước 4** dòng 33 ("publish showtime tạo inventory; mutex room; snapshot runtime/giá") — KHÔNG thuộc bước 2 | **KHÔNG** (ghi đề xuất) |
| Race test concurrent insert 2 connection | `integration-plan.md` ca D01 dòng 64–65 — ca D thuộc bước 4 | **KHÔNG** (ghi đề xuất) |
| `PriceRuleService` (reject rule cùng priority + khoảng trùng) | `database-design.md` dòng 65 ghi "Service reject..." — DB không chặn; service ở bước 4 | **KHÔNG** (ghi đề xuất) |
| `showtime_seats.price_vnd` lookup runtime | `database-design.md` dòng 80 "giá được chốt khi publish suất" — thuộc service publish | **KHÔNG** (chưa đủ quy tắc) |
| Controller/Route/View cho admin tạo suất | `integration-plan.md` bước 4 + 5 | **KHÔNG** (ghi đề xuất) |
| CLI command riêng cho đợt 2 | Không có trong tài liệu; `bin/seed.php` chỉ có `status`/`seed` cho đợt 1 | **KHÔNG** (ghi đề xuất) |
| Cột `code` cho `showtimes`/`price_rules` | `database-design.md` KHÔNG liệt kê | **KHÔNG** (ghi đề xuất) |
| FK `showtime_seats.hold_id`/`booking_id` | `database-design.md` dòng 67 (FK) — nhưng `seat_holds`/`bookings` chưa có (đợt 3 theo `TASKS.md` 3.3.1) | **CÓ schema, hoãn FK** (xem "Điểm cần chốt") |

**Kết luận phạm vi:** đợt 2 = 3 task (3.2.1, 3.2.2, 3.2.3) tương ứng 3 file tạo mới + 1 file seed runner sửa mở rộng. KHÔNG có service. Mọi đề xuất ngoài phạm vi ghi rõ ở cuối plan, cần người dùng chốt trước khi đưa vào đợt 2.

---

## File Structure

| File | Trạng thái | Nhiệm vụ |
|---|---|---|
| `database/migrations/2026_10_18_002_scheduling_inventory.up.sql` | **TẠO MỚI** | DDL 3 bảng `showtimes`, `price_rules`, `showtime_seats`. InnoDB + utf8mb4 + utf8mb4_0900_ai_ci. `SET time_zone = '+00:00'` đầu file. `IF NOT EXISTS` cho mỗi CREATE TABLE (pattern `2026_10_17_001_init_identity_catalog.up.sql` dòng 49, 66, 82, 92, 109, 130, 153, 188, 206, 232, 264). Thứ tự: `showtimes` → `price_rules` → `showtime_seats`. |
| `database/migrations/2026_10_18_002_scheduling_inventory.down.sql` | **TẠO MỚI** | DROP theo thứ tự ngược phụ thuộc: `showtime_seats` → `price_rules` → `showtimes`. KHÔNG xóa `schema_migrations` (giữ metadata, pattern đợt 1 dòng 1–21). |
| `database/seeds/dev/seed_runner.php` | **SỬA (mở rộng)** | Thêm hàm `CinemaBooking\Seed\runWave2(PDO $pdo, string $dbName, string $appEnv): int` theo cùng pattern `run()` (dòng 93–133): guardrail `assertSeedEnv` (dòng 60–84) → 1 transaction → idempotent `INSERT ... SELECT ... FROM DUAL WHERE NOT EXISTS`. KHÔNG đụng hàm `run()` cũ (idempotent đợt 1). |
| `tests/Integration/Database/Wave2Test.php` | **TẠO MỚI** | `@group integration`. Pattern y hệt `Wave1Test.php`: setUp kiểm `SELECT DATABASE() = cinema_booking_test` (dòng 60–73) + `requireSchemaReady` đọc `schema_migrations` (dòng 81–98). Test: `SHOW TABLES` = 15; FK 8 ca; CHECK 14 ca; positive 3 ca; down+up cycle skip có lý do (dòng 533–548). Subprocess `bin/migrate.php up` qua `proc_open` (pattern dòng 583–603) — KHÔNG dùng `pcntl_fork`. |
| `tests/Integration/Seed/Wave2SeedTest.php` | **TẠO MỚI** | `@group integration`. Pattern y hệt `Wave1SeedTest.php` (dòng 1–60): setUp snapshot count; tearDown xoá ids do test tạo; `runWave2` gọi qua `require_once` rồi `\CinemaBooking\Seed\runWave2($pdo, 'cinema_booking_test', 'dev')` (pattern `runSeed` dòng 547–558). Test: counts, idempotent, không seed users, runner guard. |
| `tests/Integration/Database/Wave1Test.php` | **SỬA (assertion)** | Đổi `testShowTablesCountsTwelveTablesExactly` → `testWave1TablesAreSubsetOfCurrentSchema` (subset 12 bảng đợt 1 + 1 `schema_migrations`, `>= 12` cho phép schema đợt 2 chạy cùng). Vẫn xác minh đủ 12 bảng đợt 1 và constraint (FK 6/6, UQ 11/11, CHECK 5/5). |
| `TASKS.md` | **SỬA (cuối phiên)** | 3.2.1/3.2.2/3.2.3 ⬜ → ✅; ghi chú về `hold_id`/`booking_id` Option A (nullable, FK trì hoãn đợt 3); ghi chú nguyên tắc "không xác định được giá hợp lệ → chặn publish" (chưa code). |
| `HANDOFF.md` | **SỬA (cuối phiên)** | Thêm Phiên 11 ở "Bước tiếp theo" + "Lịch sử phiên". |
| `docs/plans/2026-10-18-wave2-scheduling-inventory.md` | **SỬA (bản này = r2)** | Sửa thứ tự `SET TRANSACTION ISOLATION LEVEL` trước `BEGIN` (mục "Application layer" dòng ~150 và mục "Trình tự khóa" dòng ~1306). Cập nhật danh sách file thực tế. |

**Tổng cộng:** **4 file mới** (`up.sql`, `down.sql`, `Wave2Test.php`, `Wave2SeedTest.php`) + **5 file sửa** (`seed_runner.php`, `Wave1Test.php`, `TASKS.md`, `HANDOFF.md`, plan này). **Không** sửa `bin/migrate.php`, `bin/seed.php`, migration đợt 1, `phpunit.xml`, `composer.json`, `config/database.php`, `app/Core/*`, `scripts/create_phase2.php`, `docs/plans/2026-10-18-wave1-seed.md`.

---

## Dictionary 3 bảng (chép từ `docs/database-design.md` dòng 62–69)

### showtimes
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `movie_id` FK movies; `room_id` FK rooms; `starts_at` DATETIME(6); `ends_at` DATETIME(6); `occupied_until` DATETIME(6); `sales_open_at` DATETIME(6) NULL; `sales_close_at` DATETIME(6) NULL; `movie_title_snapshot` VARCHAR(200); `duration_minutes_snapshot` SMALLINT UNSIGNED; `cleanup_minutes` SMALLINT UNSIGNED; `layout_version` INT; `format` VARCHAR(20); `language` VARCHAR(20); `status` VARCHAR(16) — allowlist `draft/open/closed/cancelled/completed`; `created_at` DATETIME(6) NULL DEFAULT NULL; `updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: `UQ(id, room_id)`. Index `(room_id, status, starts_at, occupied_until)`, `(movie_id, status, starts_at)`, `(status, starts_at)`.
- CHECK:
  - `starts_at < ends_at` (CHECK_1)
  - `ends_at <= occupied_until` (CHECK_2)
  - `sales_open_at IS NULL OR sales_open_at < sales_close_at` (CHECK_3)
  - `sales_close_at IS NULL OR sales_close_at <= starts_at` (CHECK_4)
  - `status IN ('draft','open','closed','cancelled','completed')` (CHECK_5)
  - `duration_minutes_snapshot > 0` (CHECK_6)
  - `cleanup_minutes >= 0` (CHECK_7)

### price_rules
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `cinema_id` FK cinemas; `seat_type_id` FK seat_types; `format` VARCHAR(20); `valid_from` DATETIME(6) NULL; `valid_until` DATETIME(6) NULL; `weekday_mask` SMALLINT UNSIGNED NULL; `local_start_time` TIME NULL; `local_end_time` TIME NULL; `price_vnd` BIGINT; `priority` INT; `is_active` TINYINT(1); `created_at`/`updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: `CHECK price_vnd >= 0` (CHECK_1). Index `(cinema_id, is_active, valid_from, valid_until)`.
- **DB KHÔNG chặn** overlap cùng `priority` — dictionary dòng 65 ghi "Service reject hai rule cùng ưu tiên có khoảng áp dụng trùng" → service kiểm. Đợt 2 chỉ tạo schema, KHÔNG viết service. (Ghi TODO trong comment file SQL.)

### showtime_seats
- Cột: `showtime_id` PK; `seat_id` PK; `room_id` (denormalize, BIGINT UNSIGNED); `seat_type_id` FK seat_types; `seat_code_snapshot` VARCHAR(16); `row_label_snapshot` VARCHAR(8); `col_index_snapshot` SMALLINT; `seat_type_snapshot` VARCHAR(50); `price_vnd` BIGINT; `status` VARCHAR(16) — allowlist `available/held/pending_payment/sold/blocked`; `hold_id` BIGINT UNSIGNED NULL; `booking_id` BIGINT UNSIGNED NULL; `expires_at` DATETIME(6) NULL; `version` BIGINT; `created_at`/`updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: PK `(showtime_id, seat_id)`. FK `(showtime_id, room_id) → showtimes(id, room_id)`; FK `(seat_id, room_id) → seats(id, room_id)`; FK `seat_type_id → seat_types(id)`. Index `(status, expires_at)`, `(hold_id)`, `(booking_id)`.
- CHECK:
  - `status IN ('available','held','pending_payment','sold','blocked')` (CHECK_1)
  - `price_vnd >= 0` (CHECK_2)
  - **Điều kiện state NULL** (theo dictionary dòng 73):
    - `available`: `hold_id IS NULL AND booking_id IS NULL AND expires_at IS NULL` (CHECK_3)
    - `blocked`: `hold_id IS NULL AND booking_id IS NULL AND expires_at IS NULL` (CHECK_4 — trùng available, nhưng dictionary ghi riêng cho "blocked" vẫn phải enforce)
    - `held`: `hold_id IS NOT NULL AND booking_id IS NULL AND expires_at IS NOT NULL` (CHECK_5)
    - `pending_payment`: `hold_id IS NOT NULL AND booking_id IS NOT NULL AND expires_at IS NOT NULL` (CHECK_6)
    - `sold`: `booking_id IS NOT NULL AND expires_at IS NULL` (CHECK_7)
- **Quan trọng cho đợt 2:** `hold_id` và `booking_id` FK tới `seat_holds`/`bookings` — nhưng 2 bảng đó chưa có (đợt 3 theo `TASKS.md` 3.3.1). Xử lý: **Cách A (đề xuất)** — tạo 2 cột BIGINT UNSIGNED NULL **không FK** ở đợt 2. Thêm FK trong migration đợt 3 hoặc migration bổ sung đợt 3b. Xem chi tiết "Điểm cần chốt #1".

---

## Thứ tự migration up/down

### UP (theo phụ thuộc FK — phải khớp thứ tự file dòng 28–36 đợt 1)
1. `CREATE TABLE IF NOT EXISTS showtimes` (FK tới `movies`, `rooms` — đã có đợt 1).
2. `CREATE TABLE IF NOT EXISTS price_rules` (FK tới `cinemas`, `seat_types` — đã có đợt 1).
3. `CREATE TABLE IF NOT EXISTS showtime_seats` (FK tới `showtimes`, `seats`, `seat_types`; **KHÔNG** FK tới `seat_holds`/`bookings` ở đợt 2 — xem "Điểm cần chốt #1").

### DOWN (thứ tự ngược phụ thuộc)
1. `DROP TABLE IF EXISTS showtime_seats`.
2. `DROP TABLE IF EXISTS price_rules`.
3. `DROP TABLE IF EXISTS showtimes`.
4. **KHÔNG** xóa `schema_migrations` (giữ metadata, pattern `2026_10_17_001_init_identity_catalog.down.sql` dòng 1–21).

### Tổng bảng vật lý sau đợt 2 trên `cinema_booking_test`
- 11 bảng nghiệp vụ đợt 1 (`roles`, `users`, `user_roles`, `user_sessions`, `cinemas`, `rooms`, `seat_types`, `seats`, `movies`, `genres`, `movie_genres`) + 3 bảng đợt 2 (`showtimes`, `price_rules`, `showtime_seats`) = 14 nghiệp vụ + 1 `schema_migrations` = **15 bảng vật lý**.

---

## Cơ chế chống overlap lịch (phân biệt rõ DB vs Application)

### Database layer (đợt 2)
- DB **KHÔNG có UQ/FK/CHECK** nào chống 2 suất cùng phòng overlap thời gian. Dictionary dòng 65 không liệt kê constraint overlap.
- Lý do: MySQL không có EXCLUDE constraint (PostgreSQL mới có). Range overlap phải dùng trigger hoặc tách thành cột rời (over-engineer).
- ⇒ **Ràng buộc overlap là logic ứng dụng**, không phải schema. Đợt 2 KHÔNG đề xuất trigger hay EXCLUDE.

### Application layer (ĐỀ XUẤT ngoài phạm vi đợt 2 — mô tả để bước 4 tham khảo)
- **Trình tự khóa theo `database-design.md` mục 6 dòng 110–120:**
  1. `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` (dictionary mục 6 chốt) — phải đặt **trước** `BEGIN` vì chỉ áp dụng cho transaction kế tiếp.
  2. `BEGIN` (transaction ngắn).
  3. `SELECT id FROM rooms WHERE id = ? FOR UPDATE` — **khóa hàng room**. Bước này **đảm bảo tuần tự hóa 2 yêu cầu đồng thời cho cùng phòng ngay cả khi chưa có suất chiếu nào** — vì lock là trên bản ghi `rooms` (đã có từ đợt 1), không phụ thuộc vào việc có dữ liệu `showtimes`. Hai transaction cùng `SELECT ... FOR UPDATE` cùng `room_id` thì 1 phải chờ commit transaction kia.
  4. `SELECT id, starts_at, occupied_until FROM showtimes WHERE room_id = ? AND status NOT IN ('cancelled', 'completed') FOR UPDATE` — khóa các suất hiện tại trong cùng phòng. Khi `showtimes` rỗng (chưa có suất nào) thì SELECT trả rỗng → không có gì để overlap → insert OK.
  5. Với mỗi hàng: nếu `new.starts_at < existing.occupied_until AND new.occupied_until > existing.starts_at` → throw `ShowtimeOverlapException`. **Công thức range** theo dictionary mục A.2: khoảng `[starts_at, occupied_until)`. So sánh dùng DATETIME đầy đủ (cross-midnight tự xử lý vì `starts_at`/`occupied_until` là DATETIME, không phải TIME).
  6. `INSERT INTO showtimes (...)` (status='draft').
  7. `COMMIT`.
- **Cross-midnight + cleanup_minutes:** `occupied_until = ends_at + cleanup_minutes` (tính từ snapshot `duration_minutes_snapshot` + `cleanup_minutes`, không từ runtime metadata). Ví dụ: suất 23:00 + duration 120 + cleanup 30 → `ends_at` = 01:00 (hôm sau), `occupied_until` = 01:30. Suất kế tiếp bắt đầu lúc 01:30 là hợp lệ (touch boundary OK); 01:00 là không hợp lệ (vì `01:00 < 01:30` ⇒ overlap với suất trước).
- **Concurrent insert cùng phòng cùng khung giờ:** cả 2 transaction cùng `SELECT ... FOR UPDATE` room → 1 transaction phải đợi transaction kia commit. Khi transaction 1 commit xong, transaction 2 đọc lại → thấy hàng mới → phát hiện overlap → throw. Race test thuộc **bước 4** (đề xuất ngoài phạm vi).
- **Publish idempotent** (một suất draft publish 2 lần): service khóa hàng `showtimes` (`SELECT ... FOR UPDATE WHERE id = ?`) khi publish, kiểm đã có `showtime_seats.showtime_id` thì return (không tạo lại). Cái này thuộc service, đề xuất ngoài phạm vi.

### Lưu ý cho bước 4 (đề xuất ngoài phạm vi)
- Service `publish(int $id)` chưa có. Khi bước 4 bắt đầu, dùng cùng pattern transaction + khóa row.
- `price_vnd` lookup: **chưa đủ quy tắc** (xem "Điểm cần chốt #2") → đề xuất chặn publish khi không xác định được giá hợp lệ, KHÔNG tự tạo quy tắc mới.

---

## Test cần có

### Test 1 — Schema DDL, trong `tests/Integration/Database/Wave2Test.php`
- `testShowTablesCountsFifteenTablesExactly`: `SHOW TABLES` = 15, tên đúng 14 bảng nghiệp vụ + `schema_migrations` (pattern `Wave1Test::testShowTablesCountsTwelveTablesExactly` dòng 101–116).
- `testSchemaMigrationsHasWave2VersionWithAppliedAtAndChecksum`: version `2026_10_18_002_scheduling_inventory`, applied_at NOT NULL, `LENGTH(checksum) = 64` (pattern dòng 122–133).
- `testBinMigrateUpIsIdempotentOnAlreadyAppliedVersion`: subprocess `proc_open('php bin/migrate.php up', ...)` (pattern dòng 583–603) exit 0, stdout không chứa `[up]   applied 2026_10_18_002_scheduling_inventory`.
- **FK vi phạm 7 ca** (SQLSTATE 23000, driver code 1452, pattern dòng 197–234):
  1. `showtimes.movie_id` không tồn tại.
  2. `showtimes.room_id` không tồn tại.
  3. `price_rules.cinema_id` không tồn tại.
  4. `price_rules.seat_type_id` không tồn tại.
  5. `showtime_seats(showtime_id, room_id)` mismatch — showtime_id thuộc room A, room_id gán room B.
  6. `showtime_seats(seat_id, room_id)` mismatch — seat_id thuộc room A, room_id gán room B.
  7. `showtime_seats.seat_type_id` không tồn tại.
- **CHECK vi phạm 14 ca** (SQLSTATE HY000, error 3819, pattern dòng 376–446):
  - showtimes: 7 ca (`starts_at >= ends_at`, `ends_at > occupied_until`, `sales_open_at >= sales_close_at`, `sales_close_at > starts_at`, `status = 'invalid'`, `duration_minutes_snapshot = 0`, `cleanup_minutes = -1` vượt SMALLINT UNSIGNED).
  - price_rules: 1 ca (`price_vnd = -1`).
  - showtime_seats: 6 ca — 1 cho status invalid + 1 cho price_vnd âm + 4 cho state NULL (available violated, held violated, pending_payment violated, sold violated). Lưu ý `blocked` có cùng NULL pattern với `available` nên 1 CHECK đủ; nhưng dictionary ghi riêng thì 1 CHECK riêng cho `blocked` cũng OK (cùng điều kiện).
- **Positive 3 ca** (pattern dòng 448–524): insert 1 showtime hợp lệ (status draft); insert 1 price_rule hợp lệ; insert 1 showtime_seats (status available). Mỗi ca trong transaction + ROLLBACK.
- **Skip có lý do** (pattern dòng 533–548): `testDownAndUpCycleRequiresEmptyDatabase` — DB hiện có seed, không thể down+up không phá dữ liệu. Cần DB rỗng `cinema_booking_w2test` (chưa có).
- **KHÔNG test UQ** vì dictionary dòng 65 liệt kê `UQ(id, room_id)` cho showtimes, nhưng `id` là AUTO_INCREMENT nên không thể tự nhiên trùng — tương tự `Wave1Test` cũng không test UQ `seats(id, room_id)` (dòng 222–232 chỉ test 11 UQ khác). Dictionary dòng 65 cũng liệt kê `idx_*/status_starts_at/...` (index, không UQ) — không test riêng.

### Test 2 — Seed, trong `tests/Integration/Seed/Wave2SeedTest.php`
Pattern y hệt `Wave1SeedTest` (dòng 60–660). Test tối thiểu:
- `testRunWave2SeededFourPriceRulesAndFourShowtimes`: chạy `runWave2` 1 lần; assert 4 price_rules (theo lookup cinema+seat_type+priority hoặc chuẩn bị fixture codes); 4 showtimes (1 draft, 1 open, 1 cancelled, 1 closed); 1 showtime open có showtime_seats > 0.
- `testRunWave2IsIdempotentSecondRunDoesNotIncreaseCount`: chạy 2 lần liên tiếp; count các bảng đợt 2 không đổi.
- `testRunWave2DoesNotOverwriteExistingStatus`: sửa status 1 showtime thành `cancelled`; chạy `runWave2`; status vẫn `cancelled` (idempotency chỉ INSERT khi chưa có, KHÔNG UPDATE).
- `testRunWave2DoesNotSeedBookingsOrHolds`: assert `seat_holds`/`bookings` vẫn rỗng (chưa tới đợt 3).
- `testRunnerRefusesInvalidAppEnvDirectly`: gọi `\CinemaBooking\Seed\runWave2($pdo, 'cinema_booking_test', 'staging')` → trả 1, DB không đổi (pattern `Wave1SeedTest::testRunnerRefusesInvalidAppEnvDirectly` dòng 491–504).
- `testRunnerRefusesWrongActualDatabaseOnPdo`: gọi với PDO trỏ `cinema_booking` nhưng truyền `dbName='cinema_booking_test'` → trả 1 (pattern dòng 517–542).

### Lệnh kiểm tra (chạy trong container `app`)
```bash
# Audit DB test
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_DB_NAME=cinema_booking_test app \
  php -r '$pdo=new PDO("mysql:host=db;dbname=cinema_booking_test;charset=utf8mb4","cinema_app",getenv("CINEMA_DB_PASSWORD"));' \
       'echo "tables=".count($pdo->query("SHOW TABLES")->fetchAll())."\n";'
# Expected: tables=15

# Chạy migration
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  -e CINEMA_DB_PASSWORD="$PASSWORD" app php bin/migrate.php status
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  -e CINEMA_DB_PASSWORD="$PASSWORD" app php bin/migrate.php up
# Expected: [up] applied 2026_10_18_002_scheduling_inventory

# Chạy integration test đợt 2
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox --filter 'Wave2Test|Wave2SeedTest'
# Expected: tất cả pass (trừ 1 skip down+up). Output phải ghi số liệu thật.

# Verify tổng (sau khi áp đợt 2)
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_DB_NAME=cinema_booking_test app \
  php -r '$pdo=new PDO("mysql:host=db;dbname=cinema_booking_test;charset=utf8mb4","cinema_app",getenv("CINEMA_DB_PASSWORD"));' \
       '$t=$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=\"cinema_booking_test\"")->fetchColumn();' \
       'echo "tables=$t\n";'
# Expected: tables=15

# Chạy lại integration test đợt 1 để chắc chắn không phá
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox --filter 'Wave1Test|Wave1SeedTest'
# Expected: tất cả pass như trước (đợt 1 không vỡ).
```

---

## Review Focus

(5 tình huống / lớp input mà spec không nói rõ nhưng người dùng hợp lý sẽ kỳ vọng — mỗi dòng gắn vào task sở hữu. **Lưu ý: đợt 2 KHÔNG có service, nên 3/5 tình huống thuộc "đề xuất ngoài phạm vi đợt 2" và sẽ gắn vào task bước 4 khi có service.**)

1. **Hai admin đồng thời tạo suất cùng phòng, khung giờ trùng** — ca D01, `integration-plan.md` mục 4. Kỳ vọng: chỉ 1 thắng; cái kia nhận `ShowtimeOverlapException` hoặc `PDOException` SQLSTATE 23000/1062 (nếu service thêm UQ phụ). Test: 2 connection PHP song song. **Thuộc đề xuất ngoài phạm vi** (bước 4).
2. **Suất qua nửa đêm + buffer; suất sát ranh `occupied_until`** — ca D02. Kỳ vọng: tiếp giáp đúng ranh `[starts_at, occupied_until)` được phép; overlap 1 giây bị chặn. **Thuộc đề xuất ngoài phạm vi** (bước 4). Đợt 2 chỉ verify schema CHECK `ends_at <= occupied_until` + `starts_at < ends_at` cho phép cross-midnight.
3. **Giá `price_rules` overlap cùng `priority` + cùng `cinema_id` + `seat_type_id` + khoảng thời gian chồng** — `database-design.md` dòng 65 ghi "Service reject hai rule cùng ưu tiên có khoảng áp dụng trùng". Kỳ vọng: insert được (DB không chặn), nhưng service `PriceRuleService::validate()` (chưa triển khai ở đợt 2, chỉ ghi TODO ở comment file SQL) sẽ kiểm khi dùng. Phân biệt ranh giới rõ: **DB KHÔNG chặn; service chặn — đây là quyết định kiến trúc đã chốt**. Đợt 2: chỉ test CHECK `price_vnd >= 0` (1 ca), KHÔNG test overlap cùng priority.
4. **`showtime_seats` PK trùng khi publish 2 lần** — test bằng cách publish cùng showtime draft 2 lần qua 2 connection. Kỳ vọng: 1 thắng (chèn đủ N hàng); cái kia phát hiện đã có showtime_seats → idempotent hoặc exception. **Thuộc đề xuất ngoài phạm vi** (bước 4).
5. **Cross-midnight ở schema level** — kỳ vọng CHECK `ends_at <= occupied_until` + `starts_at < ends_at` cho phép suất qua 00:00. Đợt 2 verify bằng test CHECK vi phạm: insert 1 showtime với `starts_at = 23:00`, `ends_at = 01:00` (hôm sau), `occupied_until = 01:30` → OK (qua midnight). Insert `starts_at = 23:00`, `ends_at = 23:30`, `occupied_until = 22:00` (vi phạm `ends_at <= occupied_until`) → fail CHECK. **Thuộc task 3.2.3 (test 1, CHECK vi phạm showtimes).**

---

## Task Structure

### Task 1 (TASKS.md 3.2.1): DDL 3 bảng

**Files:**
- Create: `database/migrations/2026_10_18_002_scheduling_inventory.up.sql`
- Create: `database/migrations/2026_10_18_002_scheduling_inventory.down.sql`

**Interfaces:**
- Consumes: `bin/migrate.php` đã có ở giai đoạn 1 (`status`/`up`/`down`/`--to=`, đọc thực tế dòng 25–37, 132–149, 228–301). Version `2026_10_18_002_scheduling_inventory` (đúng regex `\d{4}(_\d{2}){2}_\d{3}_[a-z0-9_]+` dòng 142). 11 bảng đợt 1 đã có trên `cinema_booking_test`.
- Produces: 3 bảng mới trên `cinema_booking_test` theo dictionary ở trên; `schema_migrations` ghi thêm 1 version; `SHOW TABLES` = 15.

- [ ] **Step 1: Viết `2026_10_18_002_scheduling_inventory.up.sql`**

Đầu file (mở đầu + SET time_zone, pattern dòng 1–42 đợt 1):
```sql
-- database/migrations/2026_10_18_002_scheduling_inventory.up.sql
--
-- Đợt 2 — Scheduling + Inventory (theo docs/database-design.md mục 4, dòng 62-69).
-- 3 bảng nghiệp vụ: showtimes, price_rules, showtime_seats.
--
-- Quy tắc (AGENTS.md mục 3.4 + docs/integration-plan.md mục 1):
-- - InnoDB, charset utf8mb4, collation utf8mb4_0900_ai_ci.
-- - id PK BIGINT UNSIGNED AUTO_INCREMENT; created_at + updated_at DATETIME(6) NULL.
-- - FK cùng kiểu dữ liệu, có index.
-- - Không cascade trừ khi dictionary nói rõ (mặc định ON DELETE RESTRICT).
--
-- Thứ tự tạo theo phụ thuộc FK (cha trước, con sau):
--   1. showtimes        (FK → movies, rooms)
--   2. price_rules      (FK → cinemas, seat_types)
--   3. showtime_seats   (FK → showtimes, seats, seat_types)
--
-- Lưu ý MySQL DDL implicit commit: từng CREATE TABLE là 1 transaction.
-- Lưu ý FK hold_id/booking_id: hoãn thêm ở đợt 2 — xem "Điểm cần chốt #1"
-- trong docs/plans/2026-10-18-wave2-scheduling-inventory.md (bản r2).
-- Lưu ý PriceRule overlap: DB KHÔNG chặn; PriceRuleService (đợt 4) sẽ
-- reject hai rule cùng priority + khoảng trùng (database-design.md dòng 65).

SET time_zone = '+00:00';

-- 1. showtimes ==========================================================
CREATE TABLE IF NOT EXISTS showtimes (
    id                          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    movie_id                    BIGINT UNSIGNED NOT NULL,
    room_id                     BIGINT UNSIGNED NOT NULL,
    starts_at                   DATETIME(6)     NOT NULL,
    ends_at                     DATETIME(6)     NOT NULL,
    occupied_until              DATETIME(6)     NOT NULL,
    sales_open_at               DATETIME(6)     NULL DEFAULT NULL,
    sales_close_at              DATETIME(6)     NULL DEFAULT NULL,
    movie_title_snapshot        VARCHAR(200)    NOT NULL,
    duration_minutes_snapshot   SMALLINT UNSIGNED NOT NULL,
    cleanup_minutes             SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    layout_version              INT             NOT NULL DEFAULT 1,
    format                      VARCHAR(20)     NOT NULL DEFAULT '2D',
    language                    VARCHAR(20)     NOT NULL DEFAULT 'vi',
    status                      VARCHAR(16)     NOT NULL DEFAULT 'draft',
    created_at                  DATETIME(6)     NULL DEFAULT NULL,
    updated_at                  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_showtimes_id_room (id, room_id),
    KEY idx_showtimes_room_window (room_id, status, starts_at, occupied_until),
    KEY idx_showtimes_movie_starts (movie_id, status, starts_at),
    KEY idx_showtimes_status_starts (status, starts_at),
    CONSTRAINT fk_showtimes_movie FOREIGN KEY (movie_id) REFERENCES movies (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_showtimes_room FOREIGN KEY (room_id) REFERENCES rooms (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_showtimes_starts_lt_ends CHECK (starts_at < ends_at),
    CONSTRAINT ck_showtimes_ends_le_occupied CHECK (ends_at <= occupied_until),
    CONSTRAINT ck_showtimes_sales_open_lt_close CHECK (sales_open_at IS NULL OR sales_open_at < sales_close_at),
    CONSTRAINT ck_showtimes_sales_close_le_starts CHECK (sales_close_at IS NULL OR sales_close_at <= starts_at),
    CONSTRAINT ck_showtimes_status CHECK (status IN ('draft','open','closed','cancelled','completed')),
    CONSTRAINT ck_showtimes_duration_pos CHECK (duration_minutes_snapshot > 0),
    CONSTRAINT ck_showtimes_cleanup_nonneg CHECK (cleanup_minutes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. price_rules =======================================================
CREATE TABLE IF NOT EXISTS price_rules (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cinema_id       BIGINT UNSIGNED NOT NULL,
    seat_type_id    BIGINT UNSIGNED NOT NULL,
    format          VARCHAR(20)     NOT NULL DEFAULT '2D',
    valid_from      DATETIME(6)     NULL DEFAULT NULL,
    valid_until     DATETIME(6)     NULL DEFAULT NULL,
    weekday_mask    SMALLINT UNSIGNED NULL DEFAULT NULL,
    local_start_time TIME           NULL DEFAULT NULL,
    local_end_time  TIME            NULL DEFAULT NULL,
    price_vnd       BIGINT          NOT NULL,
    priority        INT             NOT NULL DEFAULT 0,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_price_rules_cinema_active_window (cinema_id, is_active, valid_from, valid_until),
    CONSTRAINT fk_price_rules_cinema FOREIGN KEY (cinema_id) REFERENCES cinemas (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_price_rules_seat_type FOREIGN KEY (seat_type_id) REFERENCES seat_types (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_price_rules_price_nonneg CHECK (price_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. showtime_seats ====================================================
-- Lưu ý: KHÔNG FK trên hold_id/booking_id — chờ bảng seat_holds/bookings
-- ở đợt 3 (TASKS.md 3.3.1). Sẽ thêm FK ở migration bổ sung đợt 3 hoặc
-- đợt 3b (xem "Điểm cần chốt #1" trong plan).
CREATE TABLE IF NOT EXISTS showtime_seats (
    showtime_id            BIGINT UNSIGNED NOT NULL,
    seat_id                BIGINT UNSIGNED NOT NULL,
    room_id                BIGINT UNSIGNED NOT NULL,
    seat_type_id           BIGINT UNSIGNED NOT NULL,
    seat_code_snapshot     VARCHAR(16)     NOT NULL,
    row_label_snapshot     VARCHAR(8)      NOT NULL,
    col_index_snapshot     SMALLINT        NOT NULL,
    seat_type_snapshot     VARCHAR(50)     NOT NULL,
    price_vnd              BIGINT          NOT NULL DEFAULT 0,
    status                 VARCHAR(16)     NOT NULL DEFAULT 'available',
    hold_id                BIGINT UNSIGNED NULL DEFAULT NULL,
    booking_id             BIGINT UNSIGNED NULL DEFAULT NULL,
    expires_at             DATETIME(6)     NULL DEFAULT NULL,
    version                BIGINT          NOT NULL DEFAULT 1,
    created_at             DATETIME(6)     NULL DEFAULT NULL,
    updated_at             DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (showtime_id, seat_id),
    KEY idx_showtime_seats_status_expires (status, expires_at),
    KEY idx_showtime_seats_hold (hold_id),
    KEY idx_showtime_seats_booking (booking_id),
    CONSTRAINT fk_showtime_seats_showtime_room FOREIGN KEY (showtime_id, room_id)
        REFERENCES showtimes (id, room_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_showtime_seats_seat_room FOREIGN KEY (seat_id, room_id)
        REFERENCES seats (id, room_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_showtime_seats_seat_type FOREIGN KEY (seat_type_id) REFERENCES seat_types (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_showtime_seats_status CHECK (status IN ('available','held','pending_payment','sold','blocked')),
    CONSTRAINT ck_showtime_seats_price_nonneg CHECK (price_vnd >= 0),
    CONSTRAINT ck_showtime_seats_available_nulls CHECK (
        (status = 'available' AND hold_id IS NULL AND booking_id IS NULL AND expires_at IS NULL)
        OR status <> 'available'
    ),
    CONSTRAINT ck_showtime_seats_blocked_nulls CHECK (
        (status = 'blocked' AND hold_id IS NULL AND booking_id IS NULL AND expires_at IS NULL)
        OR status <> 'blocked'
    ),
    CONSTRAINT ck_showtime_seats_held_nulls CHECK (
        (status = 'held' AND hold_id IS NOT NULL AND booking_id IS NULL AND expires_at IS NOT NULL)
        OR status <> 'held'
    ),
    CONSTRAINT ck_showtime_seats_pending_nulls CHECK (
        (status = 'pending_payment' AND hold_id IS NOT NULL AND booking_id IS NOT NULL AND expires_at IS NOT NULL)
        OR status <> 'pending_payment'
    ),
    CONSTRAINT ck_showtime_seats_sold_nulls CHECK (
        (status = 'sold' AND booking_id IS NOT NULL AND expires_at IS NULL)
        OR status <> 'sold'
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

- [ ] **Step 2: Viết `2026_10_18_002_scheduling_inventory.down.sql`**

```sql
-- database/migrations/2026_10_18_002_scheduling_inventory.down.sql
--
-- Đợt 2 — Scheduling + Inventory (DOWN, đảo ngược).
-- Thứ tự xoá: ngược phụ thuộc (con trước, cha sau).
-- MySQL DDL implicit commit — từng DROP TABLE là 1 transaction.
-- KHÔNG dùng `SET FOREIGN_KEY_CHECKS=0` để "che" sai thứ tự.
-- KHÔNG xoá schema_migrations (giữ metadata, pattern đợt 1).

SET time_zone = '+00:00';

DROP TABLE IF EXISTS showtime_seats;
DROP TABLE IF EXISTS price_rules;
DROP TABLE IF EXISTS showtimes;
```

- [ ] **Step 3: Chạy `php -l` cho cả 2 file (chỉ áp dụng cho file PHP; file SQL bỏ qua)**

Bỏ qua bước này cho file SQL (đã là pattern đợt 1 — không có bước syntax check cho SQL).

- [ ] **Step 4: Apply migration trên `cinema_booking_test`**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  -e CINEMA_DB_PASSWORD="$PASSWORD" app php bin/migrate.php status
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  -e CINEMA_DB_PASSWORD="$PASSWORD" app php bin/migrate.php up
```

Expected: status in ra 2 file (1 wave 1 đã apply + 1 wave 2 pending). Up in ra `[up]   applied 2026_10_18_002_scheduling_inventory` rồi `[up] done.`. `SHOW TABLES` = 15.

- [ ] **Step 5: Verify ràng buộc cơ bản bằng audit nhanh**

```bash
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_DB_NAME=cinema_booking_test app \
  php -r '$pdo=new PDO("mysql:host=db;dbname=cinema_booking_test;charset=utf8mb4","cinema_app",getenv("CINEMA_DB_PASSWORD"));' \
       'echo "tables=".count($pdo->query("SHOW TABLES")->fetchAll())."\n";' \
       'foreach($pdo->query("SHOW CREATE TABLE showtimes")->fetchAll() as $r){echo $r[1]."\n";}'
```

Expected: `tables=15`. `SHOW CREATE TABLE showtimes` in ra DDL với các CHECK (7 CHECK cho showtimes).

- [ ] **Step 6: Verify down**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  -e CINEMA_DB_PASSWORD="$PASSWORD" app php bin/migrate.php down
```

Expected: `[down] rolled back 2026_10_18_002_scheduling_inventory`. `SHOW TABLES` = 12 (3 bảng đợt 2 bị xóa; `schema_migrations` giữ; 11 bảng nghiệp vụ đợt 1 còn).

- [ ] **Step 7: Apply lại**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  -e CINEMA_DB_PASSWORD="$PASSWORD" app php bin/migrate.php up
```

Expected: `[up]   applied 2026_10_18_002_scheduling_inventory`. `SHOW TABLES` = 15. `schema_migrations` có 2 version.

- [ ] **Step 8: CHƯA commit. Báo cáo cho người dùng kết quả 3 bước (up, down, up). Người dùng duyệt xong mới stage + commit.**

---

### Task 2 (TASKS.md 3.2.3): Integration test DDL

**Files:**
- Create: `tests/Integration/Database/Wave2Test.php`

**Interfaces:**
- Consumes: `App\Core\Database` (signature `__construct(?array $config = null, ?PDO $pdoInject = null)`, đọc thực tế `app/Core/Database.php` dòng 35–42 — KHÔNG dùng cho test, test mở PDO trực tiếp theo pattern `Wave1Test` dòng 55–73). 11 bảng đợt 1 + 3 bảng đợt 2 đã apply trên `cinema_booking_test`. `bin/migrate.php` (đã có) gọi qua `proc_open` (pattern `Wave1Test::runMigrate` dòng 583–603).
- Produces: PHPUnit class `App\Tests\Integration\Database\Wave2Test` với `@group integration`; verify `SHOW TABLES` = 15; FK 7 ca; CHECK 14 ca; positive 3 ca; 1 skip down+up.

- [ ] **Step 1: Viết test class skeleton + setUp guard y hệt `Wave1Test`**

```php
<?php
declare(strict_types=1);

namespace App\Tests\Integration\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test integration migration đợt 2 (database/migrations/2026_10_18_002_scheduling_inventory.*.sql).
 * Tiêu chí nghiệm thu theo TASKS.md 3.2.3:
 *   - SHOW TABLES = 15 (14 nghiệp vụ + 1 metadata)
 *   - schema_migrations có version đợt 2
 *   - bin/migrate.php up idempotent
 *   - FK chặn insert vi phạm; CHECK chặn giá trị sai
 *   - Down/up cycle: 12 → 15 (skip nếu DB có data — cần DB rỗng)
 *
 * Phạm vi test DML (FK/CHECK) chạy trong transaction, ROLLBACK trong
 * `finally` (non-destructive). Dùng prefix 'w2test-' cho mọi giá trị
 * do test tạo tránh xung đột với seed.
 *
 * KHÔNG test UQ (id AUTO_INCREMENT đảm bảo duy nhất) — pattern giống
 * Wave1Test cũng bỏ qua UQ seats(id, room_id).
 *
 * KHÔNG test showtime_seats PK(showtime_id, seat_id) trùng ở schema level:
 * publish 2 lần cùng showtime là logic service (bước 4). Đợt 2 chỉ test
 * schema invariants.
 */
final class Wave2Test extends TestCase
{
    private const WAVE2_VERSION = '2026_10_18_002_scheduling_inventory';
    private const WAVE2_TABLES = ['showtimes', 'price_rules', 'showtime_seats'];
    private PDO $pdo;

    protected function setUp(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $this->pdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $actualDb = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSame('cinema_booking_test', $actualDb,
            'BẮT BUỘC chạy trên cinema_booking_test. Đang ở: ' . $actualDb);

        $this->requireSchemaReady();
    }

    private function requireSchemaReady(): void
    {
        $row = $this->fetchOne(
            "SELECT version, applied_at FROM schema_migrations WHERE version = ?",
            [self::WAVE2_VERSION]
        );
        if ($row === null) {
            $this->fail(
                'Schema chưa migrate đợt 2. Cần chạy `php bin/migrate.php up` '
                . "trên CINEMA_DB_NAME=cinema_booking_test trước khi chạy test này."
            );
        }
    }

    // tests ở các step dưới

    /**
     * @param array<int, scalar>|array<string, scalar> $params
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @return array<string, string>
     */
    private function buildMigrateEnv(): array
    {
        return [
            'CINEMA_APP_ENV'    => 'test',
            'CINEMA_DB_NAME'    => 'cinema_booking_test',
            'CINEMA_DB_USER'    => getenv('CINEMA_DB_USER') ?: 'cinema_app',
            'CINEMA_DB_PASSWORD' => getenv('CINEMA_DB_PASSWORD') ?: '',
            'CINEMA_DB_HOST'    => getenv('CINEMA_DB_HOST') ?: 'db',
            'CINEMA_DB_PORT'    => getenv('CINEMA_DB_PORT') ?: '3306',
            'PATH'              => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ];
    }

    /**
     * @param array<int, string> $argv
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runMigrate(array $argv, array $env): array
    {
        $script = '/var/www/html/bin/migrate.php';
        $cmd = 'php ' . escapeshellarg($script) . ' ' . implode(' ', array_map('escapeshellarg', $argv));
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, '/var/www/html', $env);
        $this->assertNotFalse($proc, 'proc_open phải khởi tạo được');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
```

- [ ] **Step 2: Thêm test `testShowTablesCountsFifteenTablesExactly`**

Tương tự `Wave1Test::testShowTablesCountsTwelveTablesExactly` (dòng 101–116). Expected: 11 bảng đợt 1 + 3 bảng đợt 2 + `schema_migrations` = 15.

- [ ] **Step 3: Thêm test `testSchemaMigrationsHasWave2VersionWithAppliedAtAndChecksum`**

Tương tự `Wave1Test::testSchemaMigrationsHasWave1VersionWithAppliedAtAndChecksum` (dòng 122–133). Assert version = `2026_10_18_002_scheduling_inventory`, applied_at NOT NULL, `LENGTH(checksum) = 64`.

- [ ] **Step 4: Thêm test `testBinMigrateUpIsIdempotentOnAlreadyAppliedVersion`**

Tương tự `Wave1Test::testBinMigrateUpIsIdempotentOnAlreadyAppliedVersion` (dòng 138–152). Gọi `proc_open` exit 0, stdout không chứa `[up]   applied 2026_10_18_002_scheduling_inventory`.

- [ ] **Step 5: Thêm test FK violation 7 ca**

Pattern y hệt `Wave1Test::testForeignKeyConstraintBlocksInvalidInsert` (dòng 197–234) + provider `fkViolationProvider` (dòng 157–194). 7 ca:
1. `showtimes.movie_id` không tồn tại.
2. `showtimes.room_id` không tồn tại.
3. `price_rules.cinema_id` không tồn tại.
4. `price_rules.seat_type_id` không tồn tại.
5. `showtime_seats (showtime_id, room_id)` mismatch — showtime thuộc room A; insert showtime_seats với showtime_id đó + room_id của room B. FK composite sẽ fail.
6. `showtime_seats (seat_id, room_id)` mismatch — seat thuộc room A; insert showtime_seats với seat_id đó + room_id của room B. FK composite sẽ fail.
7. `showtime_seats.seat_type_id` không tồn tại.

Lưu ý: cần setup fixture trước (transaction chứa 1 showtime hợp lệ + 1 seat hợp lệ) cho ca 5, 6, 7.

- [ ] **Step 6: Thêm test CHECK violation 14 ca**

Pattern y hệt `Wave1Test::testCheckConstraintBlocksInvalidValue` (dòng 404–445) + provider `checkViolationProvider` (dòng 376–402). 14 ca:
- **showtimes 7 ca** (test transaction tạo 1 showtime hợp lệ trước, UPDATE trực tiếp sang giá trị vi phạm):
  1. `starts_at >= ends_at` — update `ends_at = starts_at`.
  2. `ends_at > occupied_until` — update `occupied_until = ends_at - 1 minute`.
  3. `sales_open_at >= sales_close_at` — update cả 2 = same timestamp.
  4. `sales_close_at > starts_at` — update `sales_close_at = starts_at + 1 hour`.
  5. `status = 'invalid'`.
  6. `duration_minutes_snapshot = 0`.
  7. `cleanup_minutes = -1` — sẽ bị MySQL reject do SMALLINT UNSIGNED (cũng pass test "CHECK" vì chính kiểu cũng vi phạm).
- **price_rules 1 ca**:
  8. `price_vnd = -1` — update trên row hợp lệ.
- **showtime_seats 6 ca** (test transaction tạo 1 showtime + 1 showtime_seats trước, UPDATE trực tiếp):
  9. `status = 'invalid'`.
  10. `price_vnd = -1`.
  11. available violated — `hold_id = 999`, vẫn status='available' → CHECK fail.
  12. held violated — `status='held', expires_at = NULL` → CHECK fail.
  13. pending_payment violated — `status='pending_payment', booking_id = NULL` → CHECK fail.
  14. sold violated — `status='sold', expires_at = NOT NULL` → CHECK fail.

- [ ] **Step 7: Thêm test positive 3 ca**

Pattern y hệt `Wave1Test::testPositiveInsertRole`/`testPositiveInsertCinemaRoomSeat`/`testPositiveInsertUserAndUserRoles` (dòng 448–524). 3 ca:
1. Insert 1 showtime hợp lệ (status draft, cross-midnight OK: starts_at = 23:00, ends_at = 01:00 hôm sau, occupied_until = 01:30 hôm sau).
2. Insert 1 price_rule hợp lệ (price_vnd = 50000, is_active = 1).
3. Insert 1 showtime_seats (status = 'available', tất cả snapshot field đầy đủ). Cần insert 1 showtime trước (FK).

- [ ] **Step 8: Thêm test `testDownAndUpCycleRequiresEmptyDatabase` (skip có lý do)**

Y hệt `Wave1Test::testDownAndUpCycleRequiresEmptyDatabase` (dòng 533–548). Skip + ghi rõ cần DB rỗng `cinema_booking_w2test` (chưa có).

- [ ] **Step 9: Chạy test**

```bash
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox --filter Wave2Test
```

Expected: tất cả pass (trừ 1 skip down+up). Ghi output thật. Nếu fail, đọc message, sửa SQL hoặc test, chạy lại. KHÔNG dùng kết quả mơ hồ.

- [ ] **Step 10: Chạy lại test đợt 1 để chắc chắn không phá**

```bash
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox --filter 'Wave1Test|Wave1SeedTest'
```

Expected: tất cả test đợt 1 vẫn pass (đợt 2 không vỡ đợt 1).

- [ ] **Step 11: CHƯA commit. Báo cáo cho người dùng số liệu test thật.**

---

### Task 3 (TASKS.md 3.2.2): Seed runner mở rộng + test seed

**Files:**
- Modify: `database/seeds/dev/seed_runner.php` (thêm `runWave2`)
- Create: `tests/Integration/Seed/Wave2SeedTest.php`

**Interfaces:**
- Consumes: `bin/seed.php` chỉ gọi `run()` cho đợt 1 (đọc thực tế dòng 139–141, KHÔNG sửa). `CinemaBooking\Seed\runWave2(PDO, string, string): int` mới, signature giống `run()` (dòng 93–133). Guardrail `assertSeedEnv` (dòng 60–84) dùng chung. Fixture cần: `cinemas(FIXTURE-CINEMA)` + `seat_types(standard, vip)` + `rooms(R1, R2)` + `movies(fixture-loc-phuong-2026, fixture-ve-sau-cuoc-chien, fixture-mat-vuong-hau)` — tất cả đã có từ seed đợt 1.
- Produces: 4 `price_rules` (2 standard + 2 vip, 1 cinema, 2 priority khác nhau — gắn với 2 format '2D'/'3D'), 4 `showtimes` (1 draft + 1 open + 1 cancelled + 1 closed; theo `TASKS.md` 3.2.2), showtime_seats cho 1 showtime open. Idempotent theo khóa tự nhiên (idempotency chỉ INSERT khi chưa có).

- [ ] **Step 1: Viết test failing trước (file `Wave2SeedTest.php`)**

```php
<?php
declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 *
 * Test fixture đợt 2 (CinemaBooking\Seed\runWave2):
 *  - 4 price_rules (2 standard + 2 vip).
 *  - 4 showtimes: 1 draft, 1 open, 1 cancelled, 1 closed.
 *  - showtime_seats cho 1 showtime open (≥1 row, status available/blocked).
 *  - KHÔNG seed seat_holds / bookings / users.
 *
 * Idempotency: gọi runWave2 2 lần — counts không đổi.
 * Non-destructive: mỗi test ghi nhận bản ghi do chính nó tạo ra (qua
 * SELECT id sau seed) và dọn trong tearDown. Khi test không thể chạy
 * vì dữ liệu sẵn có, báo skip.
 *
 * Pattern y hệt Wave1SeedTest.php.
 */
final class Wave2SeedTest extends TestCase
{
    private const ROOM_CODES = ['R1', 'R2'];
    private const SEAT_TYPE_CODES = ['standard', 'vip'];

    private PDO $pdo;
    private array $beforeCounts = [];
    private array $createdPriceRuleIds = [];
    private array $createdShowtimeIds = [];
    private array $createdShowtimeSeatIds = [];

    protected function setUp(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking_test;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        $this->pdo = new PDO(
            $dsn,
            getenv('CINEMA_DB_USER') ?: 'cinema_app',
            getenv('CINEMA_DB_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $this->beforeCounts = $this->snapshotTableCounts();
    }

    protected function tearDown(): void
    {
        if (!$this->pdo instanceof PDO) return;
        $this->pdo->beginTransaction();
        try {
            // Order: con trước, cha sau (FK RESTRICT).
            if ($this->createdShowtimeSeatIds) {
                $in = implode(',', array_map('intval', $this->createdShowtimeSeatIds));
                $this->pdo->exec("DELETE FROM showtime_seats WHERE showtime_id IN ({$in})");
            }
            if ($this->createdShowtimeIds) {
                $in = implode(',', array_map('intval', $this->createdShowtimeIds));
                $this->pdo->exec("DELETE FROM showtimes WHERE id IN ({$in})");
            }
            if ($this->createdPriceRuleIds) {
                $in = implode(',', array_map('intval', $this->createdPriceRuleIds));
                $this->pdo->exec("DELETE FROM price_rules WHERE id IN ({$in})");
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            fwrite(STDERR, '[test] cleanup failed: ' . $e->getMessage() . "\n");
        }
    }

    public function testRunWave2SeededFourPriceRulesAndFourShowtimes(): void
    {
        $this->captureIdsBefore();
        $this->runWave2();
        $this->captureIdsAfter();

        $priceRules = (int) $this->fetchOne("SELECT COUNT(*) AS n FROM price_rules")['n'];
        $this->assertGreaterThanOrEqual(4, $priceRules,
            'Cần ≥ 4 price_rules (test idempotent có thể đã seed từ trước)');

        $showtimes = (int) $this->fetchOne("SELECT COUNT(*) AS n FROM showtimes")['n'];
        $this->assertGreaterThanOrEqual(4, $showtimes,
            'Cần ≥ 4 showtimes (test idempotent có thể đã seed từ trước)');

        $statuses = array_column(
            $this->fetchAll("SELECT DISTINCT status FROM showtimes WHERE id IN ("
                . implode(',', array_map('intval', $this->createdShowtimeIds ?: [0]))
                . ")"),
            'status'
        );
        sort($statuses);
        $this->assertSame(['cancelled', 'closed', 'draft', 'open'], $statuses,
            '4 showtimes phải có đủ 4 status draft/open/cancelled/closed');
    }

    public function testRunWave2CreatesShowtimeSeatsForOpenShowtime(): void
    {
        $this->captureIdsBefore();
        $this->runWave2();
        $this->captureIdsAfter();

        $openSeats = (int) $this->fetchOne(
            "SELECT COUNT(*) AS n FROM showtime_seats ss
             JOIN showtimes s ON s.id = ss.showtime_id
             WHERE s.status = 'open' AND s.id IN ("
             . implode(',', array_map('intval', $this->createdShowtimeIds ?: [0])) . ")"
        )['n'];
        $this->assertGreaterThan(0, $openSeats,
            'Showtime open phải có ≥ 1 showtime_seats (≥ 1 seat được gán)');
    }

    public function testRunWave2IsIdempotentSecondRunDoesNotIncreaseCount(): void
    {
        $this->captureIdsBefore();
        $this->runWave2();
        $first = $this->snapshotTableCounts();
        $this->captureIdsAfter();

        $this->runWave2();
        $second = $this->snapshotTableCounts();

        foreach (['price_rules', 'showtimes', 'showtime_seats'] as $t) {
            $this->assertSame($first[$t], $second[$t],
                "Bảng {$t}: chạy runWave2 2 lần liên tiếp phải có cùng số bản ghi");
        }
    }

    public function testRunWave2DoesNotOverwriteExistingStatus(): void
    {
        $this->captureIdsBefore();
        $this->runWave2();
        $this->captureIdsAfter();
        $this->assertNotEmpty($this->createdShowtimeIds, 'Cần có showtime fixture để test');

        $target = $this->fetchOne(
            "SELECT id, status FROM showtimes WHERE id = ? LIMIT 1",
            [(int) $this->createdShowtimeIds[0]]
        );
        $this->assertNotEmpty($target, 'showtime id đầu tiên phải tồn tại');
        $targetId = (int) $target['id'];
        $originalStatus = $target['status'];

        try {
            $upd = $this->pdo->prepare('UPDATE showtimes SET status = ? WHERE id = ?');
            $upd->execute(['cancelled', $targetId]);

            $this->runWave2();

            $after = $this->fetchOne('SELECT status FROM showtimes WHERE id = ?', [$targetId]);
            $this->assertSame('cancelled', $after['status'],
                'Idempotency KHÔNG được ghi đè status đã sửa');
        } finally {
            $restore = $this->pdo->prepare('UPDATE showtimes SET status = ? WHERE id = ?');
            $restore->execute([$originalStatus, $targetId]);
        }
    }

    public function testRunWave2DoesNotSeedBookingsOrHolds(): void
    {
        $this->runWave2();
        $after = $this->snapshotTableCounts();
        // seat_holds + bookings chưa tồn tại ở đợt 2 → SHOW TABLES có thể
        // không list ra. Test bằng cách truy vấn information_schema.
        $h = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = 'cinema_booking_test' AND table_name = 'seat_holds'"
        )->fetchColumn();
        $b = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = 'cinema_booking_test' AND table_name = 'bookings'"
        )->fetchColumn();
        $this->assertSame(0, $h, 'seat_holds chưa tồn tại ở đợt 2');
        $this->assertSame(0, $b, 'bookings chưa tồn tại ở đợt 2');
    }

    public function testRunnerRefusesInvalidAppEnvDirectly(): void
    {
        $before = $this->snapshotTableCounts();
        $exit = \CinemaBooking\Seed\runWave2($this->pdo, 'cinema_booking_test', 'staging');
        $this->assertSame(1, $exit, 'runWave2 phải trả 1 khi appEnv sai');
        $this->assertSame($before, $this->snapshotTableCounts(), 'DB không đổi khi guard fail');
    }

    public function testRunnerRefusesWrongActualDatabaseOnPdo(): void
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=cinema_booking;charset=utf8mb4',
            getenv('CINEMA_DB_HOST') ?: 'db',
            getenv('CINEMA_DB_PORT') ?: '3306'
        );
        try {
            $devPdo = new PDO($dsn,
                getenv('CINEMA_DB_USER') ?: 'cinema_app',
                getenv('CINEMA_DB_PASSWORD') ?: '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Không kết nối được cinema_booking để test mismatch: ' . $e->getMessage());
        }
        $exit = \CinemaBooking\Seed\runWave2($devPdo, 'cinema_booking_test', 'dev');
        $this->assertSame(1, $exit, 'runWave2 phải trả 1 khi SELECT DATABASE() != cinema_booking_test');
    }

    // ---- helpers ----

    private function runWave2(): void
    {
        $this->requireSchemaReady();
        require_once __DIR__ . '/../../../database/seeds/dev/seed_runner.php';
        \CinemaBooking\Seed\runWave2($this->pdo, 'cinema_booking_test', 'dev');
    }

    private function requireSchemaReady(): void
    {
        $n = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = 'cinema_booking_test' AND table_name = 'showtimes'"
        )->fetchColumn();
        if ($n === 0) {
            $this->fail('Schema đợt 2 chưa migrate. Chạy `php bin/migrate.php up` trước.');
        }
    }

    private function snapshotTableCounts(): array
    {
        $out = [];
        foreach (['price_rules', 'showtimes', 'showtime_seats'] as $t) {
            $out[$t] = (int) $this->pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
        }
        return $out;
    }

    private function captureIdsBefore(): void
    {
        $this->createdPriceRuleIds = array_column(
            $this->fetchAll("SELECT id FROM price_rules"), 'id'
        );
        $this->createdShowtimeIds = array_column(
            $this->fetchAll("SELECT id FROM showtimes"), 'id'
        );
    }

    private function captureIdsAfter(): void
    {
        $afterPriceRuleIds = array_column(
            $this->fetchAll("SELECT id FROM price_rules"), 'id'
        );
        $this->createdPriceRuleIds = array_values(array_diff($afterPriceRuleIds, $this->createdPriceRuleIds));

        $afterShowtimeIds = array_column(
            $this->fetchAll("SELECT id FROM showtimes"), 'id'
        );
        $this->createdShowtimeIds = array_values(array_diff($afterShowtimeIds, $this->createdShowtimeIds));

        $this->createdShowtimeSeatIds = [];
        if ($this->createdShowtimeIds) {
            $in = implode(',', array_map('intval', $this->createdShowtimeIds));
            $this->createdShowtimeSeatIds = array_column(
                $this->fetchAll("SELECT showtime_id, seat_id FROM showtime_seats WHERE showtime_id IN ({$in})"),
                'showtime_id'
            );
        }
    }

    private function fetchOne(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? [] : $row;
    }

    private function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
```

- [ ] **Step 2: Chạy test → expect fail "function runWave2 not found"**

```bash
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox --filter Wave2SeedTest
```

Expected: fail vì chưa có `runWave2`. Đây là bước `red` của TDD.

- [ ] **Step 3: Implement `runWave2` trong `seed_runner.php`**

Thêm vào cuối file (sau hàm `seedMovieGenres`), giữ nguyên `run()` cũ:

```php
/**
 * Chạy fixture đợt 2 trong transaction. Trả về 0 nếu thành công, 1 nếu lỗi.
 * Cùng pattern CinemaBooking\Seed\run() (dòng 93-133) cho đợt 1.
 *
 * Phạm vi đợt 2 (theo TASKS.md 3.2.2):
 *  - 4 price_rules (2 standard + 2 vip, 1 cinema, 2 format).
 *  - 4 showtimes: 1 draft, 1 open, 1 cancelled, 1 closed.
 *  - showtime_seats cho 1 showtime open (copy từ seats của room R1).
 *  - KHÔNG seed seat_holds / bookings / users / payments (đợt 3+).
 *
 * Idempotency: mỗi INSERT dùng INSERT ... SELECT ... FROM DUAL WHERE
 * NOT EXISTS trên khóa tự nhiên. price_rules dùng lookup
 * (cinema_id, seat_type_id, format) làm khoá vì không có UQ; showtimes
 * dùng (movie_id, room_id, starts_at) làm khoá vì không có UQ.
 */
function runWave2(PDO $pdo, string $dbName, string $appEnv): int
{
    try {
        assertSeedEnv($appEnv, $dbName, $pdo);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, "[seed] " . $e->getMessage() . "\n");
        return 1;
    }

    try {
        $pdo->beginTransaction();

        $standardId = (int) $pdo->query("SELECT id FROM seat_types WHERE code = 'standard'")->fetchColumn();
        $vipId      = (int) $pdo->query("SELECT id FROM seat_types WHERE code = 'vip'")->fetchColumn();
        $cinemaId   = (int) $pdo->query("SELECT id FROM cinemas WHERE code = " . $pdo->quote(FIXTURE_CINEMA_CODE))->fetchColumn();
        $room1Id    = (int) $pdo->query("SELECT id FROM rooms WHERE cinema_id = {$cinemaId} AND code = 'R1'")->fetchColumn();
        $room2Id    = (int) $pdo->query("SELECT id FROM rooms WHERE cinema_id = {$cinemaId} AND code = 'R2'")->fetchColumn();
        $movieIds   = [];
        foreach (['fixture-loc-phuong-2026', 'fixture-ve-sau-cuoc-chien', 'fixture-mat-vuong-hau'] as $slug) {
            $movieIds[] = (int) $pdo->query("SELECT id FROM movies WHERE slug = " . $pdo->quote($slug))->fetchColumn();
        }

        seedPriceRules($pdo, $cinemaId, $standardId, $vipId);
        $openId = seedShowtimes($pdo, $movieIds, [$room1Id, $room2Id]);
        if ($openId !== null) {
            seedShowtimeSeatsForOpen($pdo, $openId, $room1Id);
        }

        $pdo->commit();
        fwrite(STDOUT, "[seed] done wave 2. db={$dbName} env={$appEnv}\n");
        return 0;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, "[seed] failed wave 2: " . $e->getMessage() . "\n");
        return 1;
    }
}

/**
 * Seed 4 price_rules. Idempotent: lookup trước insert.
 */
function seedPriceRules(PDO $pdo, int $cinemaId, int $standardId, int $vipId): void
{
    $rules = [
        // [seat_type_id, format, priority, price_vnd]
        [$standardId, '2D', 0, 75000],
        [$standardId, '3D', 10, 100000],
        [$vipId,      '2D', 0, 120000],
        [$vipId,      '3D', 10, 150000],
    ];
    $sql = "INSERT INTO price_rules
                (cinema_id, seat_type_id, format, price_vnd, priority, is_active, created_at, updated_at)
            SELECT :cinema_id, :seat_type_id, :format, :price_vnd, :priority, 1,
                   UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
            FROM DUAL
            WHERE NOT EXISTS (
                SELECT 1 FROM price_rules
                WHERE cinema_id = :c_check AND seat_type_id = :s_check
                  AND format = :f_check AND priority = :p_check
            )";
    $stmt = $pdo->prepare($sql);
    foreach ($rules as $r) {
        $stmt->execute([
            ':cinema_id' => $cinemaId,
            ':seat_type_id' => $r[0],
            ':format' => $r[1],
            ':price_vnd' => $r[2],
            ':priority' => $r[3],
            ':c_check' => $cinemaId,
            ':s_check' => $r[0],
            ':f_check' => $r[1],
            ':p_check' => $r[3],
        ]);
    }
}

/**
 * Seed 4 showtimes: 1 draft, 1 open, 1 cancelled, 1 closed.
 * Idempotent: lookup (movie_id, room_id, starts_at) trước insert.
 * Trả về id của showtime open (hoặc null nếu đã tồn tại).
 */
function seedShowtimes(PDO $pdo, array $movieIds, array $roomIds): ?int
{
    // Lấy thời điểm neo: now + N ngày. Mỗi showtime cách nhau 6 tiếng để
    // tránh overlap (xem dictionary mục A.2).
    $base = new DateTimeImmutable('+1 day 10:00:00', new DateTimeZone('UTC'));
    $specs = [
        // [movie_idx, room_idx, status, offset_hours, duration_min]
        [0, 0, 'draft',     0,  120],  // draft
        [1, 0, 'open',      6,  120],  // open → sẽ tạo showtime_seats
        [2, 1, 'cancelled', 0,  110],  // cancelled
        [0, 1, 'closed',    12,  90],  // closed
    ];
    $openId = null;
    foreach ($specs as $i => [$mIdx, $rIdx, $status, $offsetH, $dur]) {
        $startsAt = $base->modify("+{$offsetH} hours");
        $endsAt   = $startsAt->modify("+{$dur} minutes");
        $occupiedUntil = $endsAt->modify('+30 minutes');  // cleanup_minutes = 30

        $movieId = $movieIds[$mIdx];
        $roomId  = $roomIds[$rIdx];

        // Lookup idempotency: nếu đã có (movie_id, room_id, starts_at) thì bỏ.
        $check = $pdo->prepare(
            "SELECT id, status FROM showtimes
             WHERE movie_id = ? AND room_id = ? AND starts_at = ? LIMIT 1"
        );
        $check->execute([$movieId, $roomId, $startsAt->format('Y-m-d H:i:s.u')]);
        $existing = $check->fetch(PDO::FETCH_ASSOC);
        if ($existing !== false) {
            if ($status === 'open') {
                $openId = (int) $existing['id'];
            }
            continue;
        }

        $ins = $pdo->prepare(
            "INSERT INTO showtimes
                (movie_id, room_id, starts_at, ends_at, occupied_until,
                 movie_title_snapshot, duration_minutes_snapshot,
                 cleanup_minutes, format, language, status, created_at, updated_at)
             SELECT m.title, ?, ?, ?, ?, ?, ?, ?, '2D', 'vi', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
             FROM movies m WHERE m.id = ?"
        );
        // (Lưu ý: placeholder ORDER ở trên không khớp. Sửa lại dùng execute trực tiếp.)
        $sql = "INSERT INTO showtimes
                    (movie_id, room_id, starts_at, ends_at, occupied_until,
                     movie_title_snapshot, duration_minutes_snapshot,
                     cleanup_minutes, format, language, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?,
                        (SELECT title FROM movies WHERE id = ?),
                        (SELECT duration_minutes FROM movies WHERE id = ?),
                        30, '2D', 'vi', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $movieId,
            $roomId,
            $startsAt->format('Y-m-d H:i:s.u'),
            $endsAt->format('Y-m-d H:i:s.u'),
            $occupiedUntil->format('Y-m-d H:i:s.u'),
            $movieId,
            $movieId,
            $status,
        ]);
        $id = (int) $pdo->lastInsertId();
        if ($status === 'open') {
            $openId = $id;
        }
    }
    return $openId;
}

/**
 * Copy từ seats của room → showtime_seats cho 1 showtime open.
 * Idempotent: nếu đã có showtime_seats thì bỏ.
 * Pattern: status='blocked' nếu seat is_active=0, 'available' nếu active.
 * price_vnd = 0 (TODO bước 4 — PriceRuleService lookup).
 */
function seedShowtimeSeatsForOpen(PDO $pdo, int $showtimeId, int $roomId): void
{
    $check = $pdo->prepare('SELECT COUNT(*) FROM showtime_seats WHERE showtime_id = ?');
    $check->execute([$showtimeId]);
    if ((int) $check->fetchColumn() > 0) {
        return;
    }
    $seats = $pdo->prepare(
        "SELECT s.id, s.seat_type_id, s.code, s.row_label, s.col_index, s.is_active,
                st.code AS seat_type_code
         FROM seats s JOIN seat_types st ON st.id = s.seat_type_id
         WHERE s.room_id = ?"
    );
    $seats->execute([$roomId]);
    $ins = $pdo->prepare(
        "INSERT INTO showtime_seats
           (showtime_id, seat_id, room_id, seat_type_id,
            seat_code_snapshot, row_label_snapshot, col_index_snapshot,
            seat_type_snapshot, price_vnd, status, version)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 1)"
    );
    foreach ($seats->fetchAll(PDO::FETCH_ASSOC) as $seat) {
        $status = (int) $seat['is_active'] === 1 ? 'available' : 'blocked';
        $ins->execute([
            $showtimeId, $seat['id'], $roomId, $seat['seat_type_id'],
            $seat['code'], $seat['row_label'], $seat['col_index'],
            $seat['seat_type_code'],
            $status,
        ]);
    }
}
```

**Lưu ý quan trọng:** snippet trên có 1 chỗ lỗi (placeholder order) trong nhánh đầu của `seedShowtimes` — implementer phải dùng `INSERT ... VALUES` với subquery (đã sửa ở nhánh thứ 2). Xóa nhánh thứ 1 trước khi commit.

- [ ] **Step 4: Chạy test → expect pass**

```bash
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox --filter Wave2SeedTest
```

Expected: tất cả pass. Nếu fail, đọc message, sửa runner. KHÔNG dùng kết quả mơ hồ.

- [ ] **Step 5: CHƯA commit. Báo cáo cho người dùng số liệu test thật.**

---

### Task 4 (rà lại cuối): Verify tổng + cập nhật tài liệu (sau khi mọi task trên pass)

**Files:**
- Modify: `TASKS.md` (3.2.1, 3.2.2, 3.2.3 từ ⬜ → ✅; ghi rõ số liệu test thật)
- Modify: `HANDOFF.md` (snapshot phiên mới + lịch sử phiên)

**Interfaces:**
- Consumes: output thật của unit + integration test sau khi chạy task 1–3.
- Produces: `TASKS.md` + `HANDOFF.md` phản ánh đúng trạng thái.

- [ ] **Step 1: Chạy lại toàn bộ test, ghi output thật**

```bash
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" app vendor/bin/phpunit --testsuite unit
docker compose exec -T -e CINEMA_DB_PASSWORD="$PASSWORD" -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test \
  app vendor/bin/phpunit --testsuite integration --testdox
```

Ghi số liệu thật (KHÔNG diễn tả suông). Test đợt 1 vẫn pass nguyên + test đợt 2 mới pass.

- [ ] **Step 2: Verify tổng bảng = 15 trên `cinema_booking_test`** (lệnh đã có ở "Lệnh kiểm tra").

- [ ] **Step 3: Sửa `TASKS.md`**

Theo nguyên tắc đợt 1: chỉ đổi trạng thái 3.2.x khi có output thật; không tự đánh ✅ nếu chưa chạy.

- [ ] **Step 4: Sửa `HANDOFF.md`**

Snapshot phiên + lịch sử phiên (giống pattern phiên 10).

- [ ] **Step 5: Stage riêng từng nhóm (DDL riêng, test riêng, seed riêng, doc riêng) — theo lệnh người dùng**

`git diff --cached --check` PASS. Commit message: `feat: add wave two scheduling and inventory migration and seed`.

---

## Self-Review (đối chiếu spec)

1. **Phạm vi đợt 2:** schema 3 bảng + seed fixture 4 trạng thái + test DDL/seed. Đúng theo `TASKS.md` 3.2.1/3.2.2/3.2.3 + `integration-plan.md` bước 2 mô tả. ShowtimePublisher, race test, PriceRuleService, Controller/Route/View — KHÔNG thuộc đợt 2 (bước 4+).
2. **Step scan:** mỗi step có 1 hành động duy nhất. Không "TBD", "handle edge cases". Test step có code cụ thể (assert + SQL).
3. **Type consistency:** `CinemaBooking\Seed\runWave2(PDO, string, string): int` xuyên suốt. Cùng guardrail `assertSeedEnv` từ đợt 1.
4. **Review Focus:** 5 tình huống pin đúng task:
   - D01 concurrent → đề xuất ngoài phạm vi (bước 4).
   - D02 cross-midnight → test CHECK vi phạm showtimes task 2 (ca 1: `ends_at < starts_at` ở schema) + đề xuất ngoài phạm vi (bước 4).
   - Price rule overlap → comment SQL ghi rõ DB không chặn + đề xuất ngoài phạm vi (bước 4).
   - Publish idempotent → đề xuất ngoài phạm vi (bước 4).
   - CHECK vi phạm → task 2 step 6 (14 ca).
5. **Proportion:** plan ~700 dòng, body code là SQL + test signatures + seed runner sketch. Có thể giảm bằng cách bỏ comment dài trong test; nhưng cần giữ để implementer biết quyết định thiết kế.
6. **Khớp tài liệu:** `database-design.md` dòng 62–69 dictionary khớp 1:1. `integration-plan.md` ca D01/D02/D03 thuộc bước 4 (không bắt buộc đợt 2). `TASKS.md` 3.2.x khớp.
7. **API/giả định đã đối chiếu thực tế:**
   - `bin/migrate.php` thực tế: dòng 25–37, 132–149, 228–301 (status/up/down/--to, version regex, idempotent up).
   - `bin/seed.php` thực tế: dòng 24–32 (subcommand), 38–47 (forbidden DB), 49–62 (allowed envs), 134–141 (dispatch). CHỈ gọi `run()` cho đợt 1.
   - `seed_runner.php` thực tế: dòng 60–84 (assertSeedEnv), 93–133 (run), 138–154 (pattern INSERT idempotent).
   - `App\Core\Database` thực tế: dòng 35–42 (constructor signature).
   - `phpunit.xml` thực tế: 2 testsuite (unit + integration), không có group filter mặc định.
   - `Wave1Test` thực tế: pattern test ở dòng 60–73, 197–234, 376–445, 448–524, 533–548, 583–603.
   - `Wave1SeedTest` thực tế: pattern ở dòng 60–73, 547–558 (runSeed), 491–504 (guard).
   - Migration thực tế: `IF NOT EXISTS`, `BIGINT UNSIGNED`, `SET time_zone = '+00:00'` đầu file, `KEY` không `INDEX`, `CONSTRAINT` cho FK/CHECK với prefix `ck_`/`fk_`/`uq_`, `DEFAULT NULL` cho timestamp.

---

## Lưu ý vận hành

- **Không** sửa `HANDOFF.md` trong task 1–3; chỉ sửa ở task 4.
- **Không** xóa `scripts/create_phase2.php` + `docs/plans/2026-10-18-wave1-seed.md` (giữ theo lệnh cũ).
- **Có thể** thay thế `docs/plans/2026-10-18-wave2-scheduling-inventory.md` (bản r1) bằng file này (bản r2) khi người dùng duyệt — quyết định của người dùng.
- **Không** sửa `bin/migrate.php`, `bin/seed.php`, migration đợt 1, `phpunit.xml`, `composer.json`, `config/database.php`, `app/Core/*`.
- **Không** chạy trên `cinema_booking` (dev DB) — guardrail chặn.
- **Task 3.1.5** (partial-failure detection): chưa được duyệt; KHÔNG tự triển khai; KHÔNG coi là điều kiện bắt buộc trước đợt 2.
- **ShowtimePublisher** + **race test** + **PriceRuleService** + **Controller/Route/View** + **CLI cho đợt 2** + **cột `code`**: đều là đề xuất ngoài phạm vi đợt 2. KHÔNG triển khai ở phiên này. Mô tả chi tiết ở cuối plan để bước 4 tham khảo.

---

## Đề xuất ngoài phạm vi (CHƯA được duyệt)

Những đề xuất này thuộc các bước sau trong `integration-plan.md`, KHÔNG phải đợt 2. Ghi ở đây để bước 4 tham khảo khi đến lúc. Mọi thay đổi cần người dùng chốt trước khi triển khai.

### A. `App\Services\ShowtimePublisher` (PHP thuần) — bước 4 dòng 33

**Trách nhiệm:** `create(array $input): int` validate + insert showtime draft; `publish(int $id): void` chuyển draft→open + tạo showtime_seats; `checkOverlap(int $roomId, DateTimeImmutable $start, DateTimeImmutable $occupiedUntil): void` throw `ShowtimeOverlapException` nếu trùng.

**Trình tự khóa** (chi tiết ở mục "Cơ chế chống overlap lịch"):
1. `SET TRANSACTION ISOLATION LEVEL READ COMMITTED` (đặt **trước** `BEGIN` — chỉ áp dụng cho transaction kế tiếp).
2. `BEGIN`.
3. `SELECT id FROM rooms WHERE id = ? FOR UPDATE` (khóa room — đảm bảo tuần tự hóa 2 yêu cầu đồng thời cho cùng phòng NGAY CẢ KHI showtimes rỗng).
4. `SELECT id, starts_at, occupied_until FROM showtimes WHERE room_id = ? AND status NOT IN ('cancelled', 'completed') FOR UPDATE` (khóa showtime hiện tại; có thể rỗng nếu chưa có suất nào).
5. Check overlap công thức `new.starts_at < existing.occupied_until AND new.occupied_until > existing.starts_at`. Khoảng `[starts_at, occupied_until)` cross-midnight OK.
6. INSERT showtimes status='draft' (hoặc update sang 'open' + insert showtime_seats nếu publish).

**Công thức `occupied_until = ends_at + cleanup_minutes` (tính từ snapshot `duration_minutes_snapshot` + `cleanup_minutes`).**

### B. Race test concurrent insert — ca D01

**Môi trường cần kiểm tra trước:**
- Có `pcntl` extension không? (`docker compose exec app php -m | grep pcntl`).
- Nếu có → dùng `pcntl_fork` 2 child process, dùng `flock` trên file làm barrier (mỗi child lock file → write "ready" → wait until other child ready → unlock → chạy `create()`).
- Nếu không → dùng `proc_open` 2 subprocess `php -r '...'`, mỗi subprocess nhận env `CINEMA_DB_NAME=cinema_booking_test` + `CINEMA_DB_PASSWORD`, dùng socketpair hoặc file `flock` làm barrier.

**KHÔNG dùng `sleep` để sync** — phải có barrier rõ ràng (file `flock` hoặc socket).

**Kỳ vọng:** 1 child thành công, 1 child throw `ShowtimeOverlapException`. Verify bằng `SELECT COUNT(*)` từ connection thứ 3.

### C. `PriceRuleService::resolve(cinemaId, seatTypeId, format, datetime): int` — bước 4

**Quyết định hiện tại (theo lệnh người dùng yêu cầu r2):**
- **Chưa đủ quy tắc** để chọn giá tự động:
  - Dictionary dòng 65 chỉ ghi "MVP có thể dùng một giá/loại ghế".
  - Các cột `valid_from/valid_until/weekday_mask/local_start_time/local_end_time` có nhưng chưa có quy tắc cụ thể (chọn giá theo weekday? theo khung giờ? theo priority cao nhất? ưu tiên `valid_from/valid_until` hay `priority`?).
- ⇒ **KHÔNG tự tạo quy tắc giá mới** (lệnh người dùng).
- ⇒ **ĐỀ XUẤT chặn publish** khi không xác định được giá hợp lệ. Cụ thể khi bước 4 triển khai: `ShowtimePublisher::publish()` sẽ resolve giá cho từng (showtime, seat) → nếu thiếu rule hoặc có ≥2 rule cùng priority trùng khoảng → throw `IndeterminatePriceException` + ROLLBACK.

**Khi nào nới lỏng:** người dùng chốt quy tắc (vd: ưu tiên `priority DESC`, sau đó `valid_from/valid_until` overlap, ignore `weekday_mask` ở MVP). Sau đó `PriceRuleService::resolve()` mới implement được.

### D. CLI cho đợt 2

**Hiện tại:** `bin/seed.php` chỉ gọi `run()` cho đợt 1. Seed đợt 2 phải gọi qua test (pattern `Wave1SeedTest::runSeed` dòng 547–558) hoặc qua PHP CLI một-liner: `php -r 'require "vendor/autoload.php"; require "database/seeds/dev/seed_runner.php"; (new PDO(...))->...; echo \CinemaBooking\Seed\runWave2($pdo, "cinema_booking_test", "dev");'`.

**Đề xuất (ngoài phạm vi):** thêm subcommand `php bin/seed.php seed-wave2` nếu người dùng muốn. Cách này cần sửa `bin/seed.php` dòng 30–32 (thêm `'seed-wave2'` vào allowlist) + dispatch. KHÔNG triển khai ở đợt 2 nếu người dùng chưa chốt.

### E. Cột `code` cho `showtimes`/`price_rules`

**Hiện tại:** `database-design.md` KHÔNG liệt kê. Idempotency cho seed dùng composite key tự nhiên (`(movie_id, room_id, starts_at)` cho showtimes, `(cinema_id, seat_type_id, format, priority)` cho price_rules).

**Đề xuất (ngoài phạm vi):** nếu admin cần tra cứu nhanh, có thể thêm cột `code VARCHAR(64)` + UQ trong migration bổ sung (đợt 2b hoặc đợt 3). KHÔNG tự thêm ở đợt 2 — phải cập nhật `docs/database-design.md` trước.

### F. Controller/Route/View

**Đề xuất (ngoài phạm vi):** thuộc bước 4 dòng 33 + bước 5 (`integration-plan.md` mục 2). KHÔNG triển khai ở đợt 2.

---

## Điểm cần người dùng chốt trước khi triển khai

Các quyết định thật sự còn thiếu, ảnh hưởng trực tiếp đến DDL đợt 2. Mỗi câu có phương án đề xuất + ảnh hưởng.

### 1. FK `showtime_seats.hold_id` / `booking_id` (ĐÃ chốt ngầm trong plan, cần xác nhận)

**Bối cảnh:**
- Dictionary dòng 67 liệt kê FK `(hold_id, showtime_id) → seat_holds(id, showtime_id)` và `(booking_id, showtime_id) → bookings(id, showtime_id)`.
- `seat_holds` + `bookings` chưa có — chúng thuộc đợt 3 theo `TASKS.md` 3.3.1.

**Phương án đề xuất (Cách A):**
- Đợt 2: tạo 2 cột `BIGINT UNSIGNED NULL` không FK (kèm KEY index để query nhanh).
- Đợt 3: sửa migration 3.3.1 thêm FK trên 2 cột này (bảng `seat_holds` + `bookings` đã có).
- **KHÔNG** tắt `foreign_key_checks`. **KHÔNG** tạo bảng stub.

**Ảnh hưởng nếu chọn khác:**
- Cách B (stub `seat_holds`/`bookings` rỗng ở đợt 2): vi phạm tinh thần "không trộn đợt" + khó drop ở down.
- Cách C (bỏ cả 2 cột ở đợt 2, ALTER TABLE thêm ở đợt 3): cần thay đổi `database-design.md` (vốn yêu cầu cột ở đợt 2).
- Cách D (FK ảo `FOREIGN KEY (hold_id) REFERENCES seat_holds(id) ...` nhưng `seat_holds` chưa tồn tại): KHÔNG thể — MySQL sẽ reject khi CREATE TABLE.

**Test cho cả 3 phương án:** đợt 2 KHÔNG test FK hold/booking vì chưa có bảng đích. Đợt 3 sẽ test FK tự động khi `seat_holds`/`bookings` được tạo + FK được thêm (sửa `TASKS.md` 3.3.1 để bao gồm cả việc thêm FK vào `showtime_seats`).

### 2. Phạm vi đợt 2 có bao gồm `ShowtimePublisher` không?

**Phương án đề xuất:** KHÔNG. Đợt 2 = DDL + seed + test (đúng `TASKS.md` 3.2.x). `ShowtimePublisher` thuộc bước 4 `integration-plan.md` dòng 33.

**Ảnh hưởng:**
- Nếu KHÔNG: đợt 2 chỉ có 3 task (3.2.1, 3.2.2, 3.2.3) như plan hiện tại.
- Nếu CÓ: thêm 1-2 task (service + test service + race test), kéo dài 1 phiên, vi phạm ranh giới tích hợp trong `integration-plan.md`.

### 3. Có cần thêm CLI riêng cho `runWave2` không?

**Phương án đề xuất:** KHÔNG cần ở đợt 2. Seed đợt 2 chỉ chạy qua test (pattern `Wave1SeedTest::runSeed`).

**Ảnh hưởng:**
- Nếu KHÔNG: plan gọn, không sửa `bin/seed.php`.
- Nếu CÓ: thêm 1 task phụ + sửa `bin/seed.php` dòng 30–32 + 134–141. Test idempotent CLI tương tự `SeedCliGuardTest.php` (file đã có).

### 4. Phương án chặn publish khi không xác định được giá (liên quan đợt 4, ghi ở đây để khỏi quên)

**Phương án đề xuất khi đợt 4 đến:** `ShowtimePublisher::publish()` sẽ resolve giá cho từng (showtime, seat) → nếu thiếu rule hoặc có ≥2 rule cùng priority trùng khoảng → throw `IndeterminatePriceException` + ROLLBACK (không tạo showtime_seats). KHÔNG tự tạo quy tắc giá mới (lệnh người dùng yêu cầu r2).

**Ảnh hưởng:** người dùng cần cung cấp (a) quy tắc lựa chọn giá cụ thể (vd: ưu tiên `priority DESC` + `valid_from/valid_until` overlap), (b) quyết định về `weekday_mask`/`local_start_time`/`local_end_time` (dùng hay bỏ ở MVP), trước khi đợt 4 bắt đầu.

---

## Bước tiếp theo sau plan (chờ người dùng duyệt)

- Người dùng đọc plan, duyệt phạm vi + cách tiếp cận.
- Chốt 4 câu hỏi ở mục trên.
- Nếu duyệt → triển khai task 1 → 2 → 3 → 4. Mỗi task báo cáo kết quả thật, KHÔNG tự commit. Người dùng stage/commit sau khi review.
- Sau task 4: cập nhật `TASKS.md` + `HANDOFF.md` ở **phiên kế tiếp** (sau khi commit xong), KHÔNG trong phiên này.
- Có thể thay thế `docs/plans/2026-10-18-wave2-scheduling-inventory.md` (bản r1) bằng bản r2 này khi người dùng duyệt — quyết định của người dùng.
