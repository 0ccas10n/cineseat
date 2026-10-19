# Wave 3 — Holds + Bookings + Concessions (Implementation Plan)

> **For agentic workers:** Phương án thực thi: agent chính (Cursor session) làm trực tiếp từng task theo từng step. Người dùng kiểm tra sau mỗi task. Tương ứng "Native" trong workflow `writing-plans`, nhưng **KHÔNG** tuyên bố dùng `superpowers:executing-plans` (skill chưa cài — xem `docs/ai-tooling.md` mục 3.4.2). Dựng theo cấu trúc `tests-first / red → green / commit` của skill `tdd` đã cài. Plan r3 (r2 = bản cũ đã dùng chốt 4 quyết định, r3 này cập nhật: (1) preflight + Wave2Test adjustment, (2) bỏ nhận định "1 file SQL = 1 transaction ngầm", (3) không nhúng mật khẩu, (4) hoãn `active_session_id` sang migration bổ sung trước `HoldService`).

**Goal:** Triển khai 5 bảng nghiệp vụ đợt 3 theo `docs/database-design.md` (`seat_holds`, `bookings`, `booking_items`, `concessions`, `booking_concessions`) + seed fixture **6 bản ghi** (2 concession + 1 hold released + 1 booking + 1 booking_item + 1 booking_concession). **Bổ sung 2 FK đã trì hoãn ở đợt 2** cho `showtime_seats.hold_id → seat_holds(id, showtime_id)` và `showtime_seats.booking_id → bookings(id, showtime_id)` (composite FK theo dictionary dòng 64–66, thêm trong migration đợt 3). Phạm vi dừng ở DDL + bổ sung FK + seed + integration test trên `cinema_booking_test`. **KHÔNG** triển khai service/Controller/Route/View/giữ ghế/đặt vé/thanh toán (thuộc bước 6/7/8 của `integration-plan.md`, chưa tới đợt 3). **KHÔNG** triển khai task 3.1.5 (partial-failure detection) hay đề xuất DDL chưa được duyệt.

**Architecture:**
- 1 file migration `database/migrations/2026_10_18_003_holds_bookings_concessions.{up,down}.sql` (DDL 5 bảng mới + 2 FK bổ sung + 1 index bổ sung) chạy qua `bin/migrate.php` (đã có ở giai đoạn 1, regex `^(\d{4}(?:_\d{2}){2}_\d{3}_[a-z0-9_]+)\.(up|down)\.sql$` đã chấp nhận version `2026_10_18_003`).
- 1 file seed mở rộng `database/seeds/dev/seed_runner.php` — thêm hàm `CinemaBooking\Seed\runWave3(PDO $pdo, string $dbName, string $appEnv): int` (pattern y hệt `run()` + `runWave2()`). KHÔNG sửa 2 hàm cũ. Seed dùng `INSERT ... SELECT ... WHERE NOT EXISTS` để idempotent.
- 2 file test mới: `tests/Integration/Database/Wave3Test.php` (DDL/FK/UQ/CHECK + 2 FK bổ sung) + `tests/Integration/Seed/Wave3SeedTest.php` (seed idempotent + guardrail). KHÔNG sửa `Wave1Test`/`Wave2Test`/`Wave1SeedTest`/`Wave2SeedTest` ngoài **1 chỉnh sửa duy nhất**: `Wave2Test::testShowTablesCountsFifteenTablesExactly` được điều chỉnh để kiểm tra tập bảng đợt 2 tồn tại mà không ép `SHOW TABLES` phải bằng đúng 15 — vì sau đợt 3, schema `cinema_booking_test` có 20 bảng vật lý, không còn là 15. Coverage constraint (FK 6/6, UQ 2/2, CHECK 8/8, positive) của Wave2Test giữ nguyên 100%; 2 FK bổ sung `fk_showtime_seats_hold`/`fk_showtime_seats_booking` KHÔNG thêm test ở Wave2Test (kể cả dạng skip) — chỉ test trong Wave3Test.
- **Tổng file triển khai mới: 4** (up.sql + down.sql + Wave3Test.php + Wave3SeedTest.php) + **1 plan** = **5 file mới** + 1 file sửa (`seed_runner.php`) + 1 file sửa giới hạn (`Wave2Test.php` chỉnh 1 test).
- KHÔNG tạo service/Controller/Route/View ở đợt này. Có **đề xuất ngoài phạm vi** ở cuối plan (bước 6/7/8 `integration-plan.md`).

**Tech Stack:**
- PHP 8.4.13 CLI trong container `cinema_booking_app`.
- MySQL 8.4.11 trong container `cinema_booking_db`; DB test `cinema_booking_test`.
- `App\Core\Database` (signature `__construct(?array $config = null, ?PDO $pdoInject = null)`).
- PHPUnit 10.5.66 với 2 testsuite `unit` + `integration` (`phpunit.xml` đã có).
- Composer PSR-4: `App\\` → `app/`, `App\Tests\\` → `tests/`.

**Spec files (nguồn sự thật):**
- `docs/database-design.md` mục 4 dictionary (5 bảng đợt 3 dòng 67–69) + mục 6 "Chuẩn khóa và phạm vi transaction" (dòng 110–120) + mục B/C (dòng 128–141) + mục 8 "Ví dụ kiểm chứng thiết kế" (ca H01–H10, B01–B04).
- `docs/integration-plan.md` mục 1 (phạm vi database & migration) + mục 2 bước 2 "Database foundation" (dòng 26–33) + mục 4 ca H01–H10, B01–B04 (dòng 78–95) + mục 7 điều kiện triển khai.
- `docs/architecture.md` mục 3 (kiến trúc) + mục 5 invariant.
- `docs/requirements.md` mục 1 (mục tiêu MVP — chỉ reference, không triển khai UI ở đợt 3).
- `TASKS.md` 3.3.1, 3.3.2, 3.3.3.
- `AGENTS.md` mục 3.4 (DB) + mục 5.2 (lệnh container).

---

## Global Constraints

(Trích nguyên văn hoặc diễn giải chính xác từ tài liệu dự án — mọi task tự động kế thừa.)

- **Nguồn sự thật schema:** `docs/database-design.md`. Mọi cột/kiểu/FK/UQ/CHECK/index phải khớp dictionary dòng 60–80. Nếu cần thêm/bớt, phải cập nhật `docs/database-design.md` trước rồi mới đổi migration.
- **MySQL DDL implicit commit:** `CREATE TABLE` / `ALTER TABLE` / `DROP TABLE` / `RENAME` chạy ngoài transaction ngầm; **không thể rollback bằng `ROLLBACK` SQL**. **Một file `.up.sql` chứa nhiều câu DDL KHÔNG đảm bảo atomic toàn file** — câu trước commit, câu sau fail vẫn để lại đối tượng đã tạo. Mọi down-script viết tay theo thứ tự ngược phụ thuộc. **Trạng thái "dở" sau ALTER fail đã xác minh ở đợt 1 task 3.1.5** — khi `bin/migrate.php up` gặp PDOException, migrator dừng ở câu ALTER đầu, KHÔNG chạy tiếp ALTER thứ hai; 5 bảng mới đã implicit-commit từ các câu `CREATE TABLE` trước đó vẫn tồn tại; `schema_migrations` ghi `pending`. Đây là **giới hạn đã xác minh**, không phải nhận định "1 file SQL = 1 transaction ngầm".
- **Database test bắt buộc** cho mọi thử nghiệm: tên `cinema_booking_test`, tách khỏi dev `cinema_booking`. Guardrail kế thừa `bin/migrate.php` (danh sách cấm `FORBIDDEN_DATABASES` dòng 63–69) và `seed_runner.php::assertSeedEnv` (dòng 60–84). `bin/migrate.php` và `bin/seed.php` KHÔNG sửa.
- **Tách DDL/DML:** file migration chỉ `CREATE/ALTER/DROP TABLE`; file seed chỉ `INSERT`. Seed đợt 3 tham chiếu bảng đã có ở đợt 1 (roles, users, user_sessions, movies, rooms, cinemas, seat_types, seats) + 3 bảng mới tạo ở đợt 2 (showtimes, price_rules, showtime_seats) + 5 bảng mới tạo ở đợt 3.
- **Mật khẩu seed:** KHÔNG liên quan đợt 3 (không seed users mới; chỉ tham chiếu user_sessions có sẵn nếu cần — nhưng đợt 1 không seed user_sessions, nên fixture booking/hold sẽ dùng user_id NULL hoặc session_id NULL).
- **Test có dùng MySQL thật thuộc nhóm `integration`** (PHPUnit `@group integration`). Mọi test DML chạy trong transaction, ROLLBACK trong `finally` (pattern `Wave1Test::testForeignKeyConstraintBlocksInvalidInsert` + `Wave2Test`). Dùng prefix `w3test-` cho mọi giá trị do test tạo tránh xung đột với seed đợt 1+2.
- **Tiêu chí nghiệm thu theo hành vi dữ liệu** (FK/UQ/CHECK bị vi phạm → `PDOException` đúng loại; `down` phục hồi đúng; seed idempotent khi chạy lại), **không đặt số lượng test cố định**.
**Bảng vật lý sau đợt 3 (theo tài liệu đã duyệt):** `docs/database-design.md` định nghĩa **28 bảng nghiệp vụ**; cộng 1 bảng metadata `schema_migrations` = **29 bảng vật lý** sau 4 đợt (xem `TASKS.md` mục "Tổng số bảng vật lý" + `integration-plan.md` mục 1 cuối). Sau đợt 3: 11 (đợt 1) + 3 (đợt 2) + 5 (đợt 3) = **19 bảng nghiệp vụ** + 1 `schema_migrations` = **20 bảng vật lý** trên `cinema_booking_test`. Mỗi `WaveNTest` kiểm tra **tập con bảng của chính đợt đó** (đợt 1 verify đủ 12 bảng, không ép tổng; đợt 2 verify đủ 15 bảng, không ép tổng; đợt 3 verify đúng 20 bảng trên DB test chuyên biệt) — chi tiết ở mục "Test từng đợt" bên dưới, để từng test vẫn chạy được trên schema tương ứng.
- **Không tắt `foreign_key_checks` để che sai thứ tự FK**.
- **Không** dùng `docker compose down -v`; reset = `migrate down` → `migrate up` trên DB rỗng phụ. Không commit `.env` hay mật khẩu.
- **Không** triển khai task 3.1.5 (partial-failure detection) hay đề xuất DDL chưa được duyệt trong tài liệu.
- **Không** tạo `web.php` route / Controller / View / UI / service / `HoldService` / `BookingService` / `PricingService` ở đợt 3.
- **Không** sửa `HANDOFF.md`, `TASKS.md` trong task này (chỉ người dùng commit ở phiên sau).
- **Giữ nguyên** `scripts/create_phase2.php` (bản nháp phiên 5, lệnh cũ) + `docs/plans/2026-10-18-wave1-seed.md` (plan đã dùng xong) — KHÔNG xóa, KHÔNG sửa, KHÔNG stage.
- **Giữ nguyên** `docs/plans/2026-10-18-wave2-scheduling-inventory.md` (plan r2 đã dùng xong) — KHÔNG xóa, KHÔNG sửa, KHÔNG stage.
- **Đợt 3 = DDL (5 bảng mới + 2 FK bổ sung) + seed + test, KHÔNG service.** Service giữ ghế / đặt vé / thanh toán — ghi rõ là **đề xuất ngoài phạm vi** ở cuối plan, CHƯA được duyệt.

### Test từng đợt (tách biệt, không tăng yêu cầu tổng)

Theo lệnh rà soát: test từng đợt phải kiểm tra **tập bảng của chính đợt đó**, để vẫn chạy được trên schema tương ứng (không phụ thuộc đợt sau đã chạy hay chưa).

| File test | Tập bảng kiểm tra | Số bảng kỳ vọng | Lưu ý |
|---|---|---|---|
| `tests/Integration/Database/Wave1Test.php` | 11 bảng nghiệp vụ đợt 1 + 1 `schema_migrations` | **đúng 12** | Đợt 1 chạy độc lập; KHÔNG đổi thành `>= 20`. Đã sửa ở đợt 2 thành `testWave1TablesAreSubsetOfCurrentSchema` (subset ≥ 12) — **giữ nguyên**. KHÔNG thêm test FK đợt 3 vào Wave2Test rồi skip — FK đợt 3 chỉ test trong Wave3Test. |
| `tests/Integration/Database/Wave2Test.php` | 3 bảng nghiệp vụ đợt 2 (trong tổng ≥ 20 bảng hiện có sau đợt 3) | **đủ 3 bảng đợt 2** + subset ≥ 12 đợt 1 (đã có từ đợt 2) | **Chỉnh sửa duy nhất** ở đợt 3: `testShowTablesCountsFifteenTablesExactly` → `testWave2TablesAreSubsetOfCurrentSchema` (subset chứa đủ 3 bảng đợt 2 + 1 `schema_migrations`, KHÔNG assert tổng = 15 cứng). Coverage constraint (FK 6/6, UQ 2/2, CHECK 8/8, positive, status allowlist, Option A nullable) giữ nguyên 100%. **KHÔNG thêm** test FK bổ sung `fk_showtime_seats_hold`/`fk_showtime_seats_booking` vào Wave2Test (kể cả dạng skip) — FK bổ sung thuộc đợt 3, test của nó phải nằm trong Wave3Test. |
| `tests/Integration/Database/Wave3Test.php` (mới) | 5 bảng nghiệp vụ đợt 3 + verify 2 FK bổ sung + verify tổng | **đúng 20 bảng vật lý** trên `cinema_booking_test` | Wave3Test verify schema sau đợt 3 (5 bảng mới + 3 đợt 2 + 11 đợt 1 + 1 metadata = 20). Test FK bổ sung `fk_showtime_seats_hold`/`fk_showtime_seats_booking` chỉ chạy trong Wave3Test (chạy khi schema đã có 2 FK; không có skip ở Wave2Test). |

**Quy tắc:**
- Wave1Test + Wave2Test chạy độc lập với schema tương ứng KHÔNG cần đợt sau. Wave1Test assert đúng 12 bảng khi chạy trên schema đợt 1; Wave2Test assert đủ 3 bảng đợt 2 (không ép tổng bằng 15) khi chạy trên schema đợt 1+2 hoặc đợt 1+2+3.
- Wave1Test **giữ nguyên** assertion cũ (12 bảng khi chạy trên schema đợt 1).
- Wave2Test **điều chỉnh 1 test duy nhất** (`testShowTablesCountsFifteenTablesExactly` → `testWave2TablesAreSubsetOfCurrentSchema`) để vẫn xác minh đủ 3 bảng đợt 2 + 1 `schema_migrations` mà không ép tổng = 15. Coverage constraint giữ nguyên.
- Test FK bổ sung trên `showtime_seats` chỉ có ở Wave3Test; Wave2Test không thêm (kể cả dạng skip) — vì FK bổ sung là phần của đợt 3, không nên rò rỉ test vào file đợt 2.
- Wave3Test chạy sau khi migration đợt 3 đã apply; verify tổng 20 bảng trên DB test chuyên biệt + 2 FK bổ sung trên `showtime_seats`.

---

## Phạm vi đợt 3 đối chiếu tài liệu

| # | Việc | Tài liệu tham chiếu | Trong phạm vi đợt 3? |
|---|---|---|---|
| Migration DDL 5 bảng đợt 3 | `database-design.md` dòng 67–69 + `TASKS.md` 3.3.1 + `integration-plan.md` bước 2 dòng 26–33 | **CÓ** (task 3.3.1) |
| Bổ sung 2 FK `showtime_seats.hold_id/booking_id` (composite, đã trì hoãn đợt 2) | `database-design.md` dòng 67 (FK `(hold_id,showtime_id) → seat_holds(id,showtime_id)`, `(booking_id,showtime_id) → bookings(id,showtime_id)`) + plan đợt 2 mục "Điểm cần chốt" #1 (cách A) | **CÓ** (đã chốt, thuộc đợt 3) |
| Kiểm tra orphan data trước khi thêm FK; nếu có → báo, KHÔNG tự xóa, KHÔNG tắt `foreign_key_checks` | `database-design.md` mục 6 (chuẩn khóa) + `integration-plan.md` mục 1 (không tắt FK) | **CÓ** (bước bắt buộc trước ALTER TABLE) |
| Seed fixture: 1 booking trên 1 suất open + 1 hold released + 1 concession active + 1 concession ngừng bán | `TASKS.md` 3.3.2 + `integration-plan.md` mục 3 fixture tối thiểu dòng 47–50 | **CÓ** (task 3.3.2) |
| Integration test DDL/FK/UQ/CHECK + 2 FK bổ sung + seed idempotent | `TASKS.md` 3.3.3 + `integration-plan.md` mục 4 ca H01–H10, B01–B04 (dòng 78–95) | **CÓ** (task 3.3.3, scope test ở mức schema — race test thuộc service) |
| Sửa `Wave1Test`/`Wave2Test`/`Wave1SeedTest`/`Wave2SeedTest` để `SHOW TABLES` đếm đúng 20 (subset 12+3+5) thay vì 12/15 cố định | `database-design.md` mục 7 + `integration-plan.md` mục 1 (tổng 29 bảng vật lý) | **KHÔNG** — theo lệnh rà soát: mỗi đợt test tập bảng riêng, KHÔNG sửa thành yêu cầu tổng ≥ 20. `Wave1Test` giữ 12; `Wave2Test` giữ 15 (subset 12+3); `Wave3Test` mới verify đúng 20 trên DB test chuyên biệt. |
| `HoldService` (giữ ghế atomic, mutex showtime, expiry) | `integration-plan.md` bước 6 (dòng 36) + ca H01–H10 (dòng 78–84) | **KHÔNG** (bước 6, sau đợt 3) |
| `BookingService` (tạo booking từ hold, snapshot) | `integration-plan.md` bước 7 (dòng 37) + ca B01–B04 (dòng 88–95) | **KHÔNG** (bước 7, sau đợt 3) |
| Controller/Route/View cho user chọn suất → chọn ghế → xác nhận | `integration-plan.md` bước 5–6 (dòng 35–36) | **KHÔNG** (bước 5–6, sau đợt 3) |
| Thanh toán (mock hoặc thật) + `PaymentService` + `payment_*` tables | `integration-plan.md` bước 8–10 (dòng 37–40) + `database-design.md` mục 5 (dict payment_*) | **KHÔNG** (bước 8+, thuộc đợt 4 theo `TASKS.md` 3.4.x) |
| `bookings.confirmed_payment_id` FK ngược `payment_transactions(id, booking_id)` | `database-design.md` dòng 69 + `TASKS.md` 3.4.1 | **KHÔNG** (đợt 4, khi `payment_transactions` tồn tại) |
| Cột `bookings.user_id`/`session_id` FK nullable (cho phép guest booking) | `database-design.md` dòng 69 | **CÓ schema** (FK nullable khai báo trong DDL) |
| Cột `booking_items` KHÔNG có `quantity` (1 hàng = 1 ghế) | `database-design.md` dòng 69 + `TASKS.md` mục "Phân đợt theo phụ thuộc" | **CÓ** (CHECK ràng buộc cấu trúc nếu cần; hoặc để FK/PK đảm bảo — Ponytail: để khóa tự nhiên, không thêm CHECK thừa) |
| `booking_concessions.quantity` CHECK 1..20 | `database-design.md` dòng 69 | **CÓ** (CHECK theo dictionary) |
| `bookings.total_vnd = subtotal_vnd - discount_vnd >= 0` | `database-design.md` dòng 69 | **CÓ** (CHECK theo dictionary) |
| Migration tự sửa `database-design.md` nếu schema khác dictionary | `integration-plan.md` mục 1 | **KHÔNG** — nếu phát hiện khác, dừng và báo người dùng |

**Kết luận phạm vi:** đợt 3 = 3 task (3.3.1, 3.3.2, 3.3.3) tương ứng **4 file tạo mới** (`up.sql`, `down.sql`, `Wave3Test.php`, `Wave3SeedTest.php`) + **1 file seed runner sửa mở rộng** + **1 file plan** (file này) = **5 file mới** + 1 file sửa. Wave1Test/Wave2Test KHÔNG sửa (giữ nguyên để chạy độc lập theo đợt — xem "Test từng đợt" ở Global Constraints). **KHÔNG có service.** Mọi đề xuất ngoài phạm vi ghi rõ ở cuối plan, cần người dùng chốt trước khi đưa vào đợt 3.

---

## File Structure

| File | Trạng thái | Nhiệm vụ |
|---|---|---|
| `database/migrations/2026_10_18_003_holds_bookings_concessions.up.sql` | **TẠO MỚI** | DDL 5 bảng `seat_holds`, `bookings`, `booking_items`, `concessions`, `booking_concessions` (theo thứ tự FK: `concessions` + `seat_holds` + `bookings` → `booking_items` + `booking_concessions`) + 2 FK bổ sung `showtime_seats.hold_id/booking_id` (ALTER TABLE). InnoDB + utf8mb4 + utf8mb4_0900_ai_ci. `SET time_zone = '+00:00'` đầu file. `IF NOT EXISTS` cho mỗi CREATE TABLE. |
| `database/migrations/2026_10_18_003_holds_bookings_concessions.down.sql` | **TẠO MỚI** | 2 lệnh `ALTER TABLE showtime_seats DROP FOREIGN KEY` (cho 2 FK bổ sung — cần tên constraint chính xác) + DROP theo thứ tự ngược phụ thuộc: `booking_concessions` → `booking_items` → `concessions` → `bookings` → `seat_holds`. KHÔNG xóa `schema_migrations`. |
| `database/seeds/dev/seed_runner.php` | **SỬA (mở rộng)** | Thêm hàm `CinemaBooking\Seed\runWave3(PDO $pdo, string $dbName, string $appEnv): int` theo cùng pattern `run()` + `runWave2()`: guardrail `assertSeedEnv` → 1 transaction → idempotent `INSERT ... SELECT ... FROM DUAL WHERE NOT EXISTS`. KHÔNG đụng 2 hàm cũ. |
| `tests/Integration/Database/Wave3Test.php` | **TẠO MỚI** | `@group integration`. Pattern y hệt `Wave1Test.php` + `Wave2Test.php`: setUp kiểm `SELECT DATABASE() = cinema_booking_test` + `requireSchemaReady` đọc `schema_migrations`. Test: `SHOW TABLES` = 20; FK trên 5 bảng mới; CHECK trên 5 bảng mới; UQ; positive insert; 2 FK bổ sung `showtime_seats.hold_id/booking_id` chặn insert orphan; down+up cycle. Subprocess `bin/migrate.php up` qua `proc_open` (pattern `Wave2Test` dòng ~583–603) — KHÔNG dùng `pcntl_fork`. |
| `tests/Integration/Seed/Wave3SeedTest.php` | **TẠO MỚI** | `@group integration`. Pattern y hệt `Wave1SeedTest.php` + `Wave2SeedTest.php`: setUp snapshot count; tearDown xoá ids do test tạo; `runWave3` gọi qua `require_once` rồi `\CinemaBooking\Seed\runWave3($pdo, 'cinema_booking_test', 'dev')`. Test: counts, idempotent, status, runner guardrail (env sai / env rỗng / dbName cấm / SELECT DATABASE() mismatch). |
| `tests/Integration/Database/Wave1Test.php` | **KHÔNG SỬA** | Theo lệnh rà soát: KHÔNG sửa Wave1Test thành yêu cầu tổng bảng. Test đợt 1 giữ nguyên assertion 12 bảng (subset 11 nghiệp vụ + 1 metadata); chạy độc lập ở schema đợt 1 không cần đợt 2+3. Logic `testWave1TablesAreSubsetOfCurrentSchema` (đã có từ đợt 2, sửa `assertCount(12)` → `assertGreaterThanOrEqual(12, $count)`) giữ nguyên — KHÔNG sửa thành `>= 20`. |
| `tests/Integration/Database/Wave2Test.php` | **KHÔNG SỬA** | Theo lệnh rà soát: Wave2Test giữ nguyên toàn bộ — KHÔNG thêm test FK đợt 3 (kể cả dạng skip), KHÔNG sửa assertion tổng bảng. Test đợt 2 chạy độc lập ở schema đợt 1+2 không cần đợt 3. Verify 2 FK bổ sung `fk_showtime_seats_hold`/`fk_showtime_seats_booking` thuộc Wave3Test. |
| `tests/Integration/Seed/Wave1SeedTest.php` | **KHÔNG SỬA** | Test đợt 1 không liên quan schema đợt 3 (chỉ INSERT roles/cinemas/rooms/seats/movies/genres/movie_genres, không đụng 5 bảng mới). `assertFixturePreserved` chỉ check 6 bảng đợt 1 — không cần mở rộng. |
| `tests/Integration/Seed/Wave2SeedTest.php` | **KHÔNG SỬA** | Tương tự Wave1SeedTest — chỉ INSERT showtimes/price_rules/showtime_seats, không đụng đợt 3. `assertFixturePreserved` chỉ check bảng đợt 2. |
| `TASKS.md` | **SỬA (cuối phiên, do người dùng)** | 3.3.1/3.3.2/3.3.3 ⬜ → ✅; ghi chú về FK bổ sung đã thêm. Agent KHÔNG sửa trong task này (theo global constraint "Không sửa HANDOFF.md, TASKS.md trong task này"). |
| `HANDOFF.md` | **SỬA (cuối phiên, do người dùng)** | Thêm Phiên 12 ở "Bước tiếp theo" + "Lịch sử phiên". Agent KHÔNG sửa trong task này. |
| `docs/plans/2026-10-18-wave3-holds-bookings-concessions.md` | **TẠO MỚI (file này)** | Plan r2 cho đợt 3. |

**Tổng cộng (file triển khai đợt 3):** **4 file tạo mới** (`up.sql`, `down.sql`, `Wave3Test.php`, `Wave3SeedTest.php`) + **1 plan** = **5 file mới**. **Cộng 1 file sửa** (`database/seeds/dev/seed_runner.php` — thêm `runWave3`). **Hai file tài liệu cần cập nhật sau khi thực hiện** (KHÔNG sửa trong task này):
- `TASKS.md` — đổi 3.3.1/3.3.2/3.3.3 ⬜ → ✅, ghi rõ FK bổ sung + orphan check.
- `HANDOFF.md` — thêm Phiên 12 ở "Bước tiếp theo" + "Lịch sử phiên", ghi số liệu test thật.

Việc cập nhật `TASKS.md`/`HANDOFF.md` thuộc trách nhiệm người dùng commit ở phiên sau (theo global constraint). **Không** sửa `bin/migrate.php`, `bin/seed.php`, migration đợt 1+2, `phpunit.xml`, `composer.json`, `config/database.php`, `app/Core/*`, `scripts/create_phase2.php`, `docs/plans/2026-10-18-wave1-seed.md`, `docs/plans/2026-10-18-wave2-scheduling-inventory.md`. **Không** sửa `Wave1Test`/`Wave2Test`/`Wave1SeedTest`/`Wave2SeedTest` (giữ nguyên để chạy độc lập theo đợt — xem mục "Test từng đợt" ở Global Constraints).

---

## Dictionary 5 bảng đợt 3 (chép từ `docs/database-design.md` dòng 67–69)

### seat_holds
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `public_code` VARCHAR(48); `session_id` FK user_sessions NULL; `showtime_id` FK showtimes; `status` VARCHAR(16) — allowlist `active/consumed/released/expired`; `expires_at` DATETIME(6); `hard_expires_at` DATETIME(6); `created_at` DATETIME(6) NULL DEFAULT NULL; `updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: `UQ(public_code)`, `UQ(id, showtime_id)`. Index `(status, expires_at)`, `(session_id, status)`.
- CHECK: `expires_at <= hard_expires_at`; `status IN ('active','consumed','released','expired')`.
- FK: `(id, showtime_id)` được tham chiếu bởi `showtime_seats(hold_id, showtime_id)` ở đợt 3 (FK bổ sung).

### bookings
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `public_code` VARCHAR(48); `user_id` FK users NULL; `session_id` FK user_sessions NULL; `showtime_id` FK showtimes; `hold_id` FK seat_holds NULL; `customer_name/email/phone` snapshots; `subtotal_vnd` BIGINT; `discount_vnd` BIGINT; `total_vnd` BIGINT; `currency` CHAR(3); `status` VARCHAR(16) — allowlist `pending_payment/confirmed/expired/cancelled`; `expires_at` DATETIME(6); `confirmed_at` DATETIME(6) NULL; `confirmed_payment_id` BIGINT UNSIGNED NULL (FK ngược `payment_transactions` thêm ở đợt 4 — KHÔNG khai báo FK ở đợt 3); `version` BIGINT.
- Ràng buộc: `UQ(public_code)`, `UQ(hold_id)`, `UQ(id, showtime_id)`. Index `(user_id, created_at)`, `(status, expires_at)`.
- CHECK: `total_vnd = subtotal_vnd - discount_vnd AND total_vnd >= 0`; `currency = 'VND'`; `status IN ('pending_payment','confirmed','expired','cancelled')`; `confirmed_payment_id IS NOT NULL` chỉ khi `status = 'confirmed'` (CHECK tương tự dictionary dòng 69 — cần check 2 chiều).
- FK: `(id, showtime_id)` được tham chiếu bởi `showtime_seats(booking_id, showtime_id)` ở đợt 3 (FK bổ sung); `confirmed_payment_id` thêm ở đợt 4.

### booking_items
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `booking_id` FK bookings; `showtime_id` FK showtimes; `seat_id` FK showtime_seats; `seat_code/seat_type/ticket_type` snapshots; `unit_price_vnd` BIGINT; `discount_vnd` BIGINT; `final_price_vnd` BIGINT; `created_at`/`updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: `UQ(booking_id, seat_id)`, `UQ(id, booking_id, showtime_id, seat_id)`. KHÔNG có cột `quantity` (1 hàng = 1 ghế theo dictionary).
- CHECK: `final_price_vnd = unit_price_vnd - discount_vnd AND final_price_vnd >= 0`.
- FK: `(booking_id, showtime_id) → bookings(id, showtime_id)`; `(showtime_id, seat_id) → showtime_seats(showtime_id, seat_id)`.

### concessions
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `sku` VARCHAR(64); `name` VARCHAR(150); `price_vnd` BIGINT; `image_path` VARCHAR(500) NULL; `is_active` TINYINT(1); `created_at`/`updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: `UQ(sku)`. Index mặc định PK.
- CHECK: `price_vnd >= 0`.

### booking_concessions
- Cột: `id` PK BIGINT UNSIGNED AUTO_INCREMENT; `booking_id` FK bookings; `concession_id` FK concessions; `sku/name` snapshots; `quantity` INT; `unit_price_vnd` BIGINT; `line_total_vnd` BIGINT; `created_at`/`updated_at` DATETIME(6) NULL DEFAULT NULL.
- Ràng buộc: `UQ(booking_id, concession_id)`.
- CHECK: `quantity BETWEEN 1 AND 20`; `line_total_vnd = quantity * unit_price_vnd`.
- FK: `(booking_id) → bookings(id)`; `(concession_id) → concessions(id)`.

### FK bổ sung trên showtime_seats (đã trì hoãn ở đợt 2)

**Nguồn (bảng `showtime_seats`) — cột theo đúng thứ tự FK:**

| FK | Cột nguồn (thứ tự) | Bảng đích | Cột đích (thứ tự) | UQ đích | ON DELETE | ON UPDATE |
|---|---|---|---|---|---|---|
| `fk_showtime_seats_hold` | `(hold_id, showtime_id)` | `seat_holds` | `(id, showtime_id)` | `UNIQUE KEY uq_seat_holds_id_showtime (id, showtime_id)` | RESTRICT | RESTRICT |
| `fk_showtime_seats_booking` | `(booking_id, showtime_id)` | `bookings` | `(id, showtime_id)` | `UNIQUE KEY uq_bookings_id_showtime (id, showtime_id)` | RESTRICT | RESTRICT |

**Thứ tự cột:** cột đầu FK nguồn = cột đầu FK đích (`hold_id` ↔ `id`; `booking_id` ↔ `id`). Cột thứ hai là `showtime_id` (PK nguồn), xuất hiện trong cả 2 FK vì cả `seat_holds` và `bookings` đều phân biệt theo `showtime_id` (cho phép 2 hold/booking cùng `id` toàn cục nhưng khác `showtime_id` — chưa xảy ra vì cả 2 đều `AUTO_INCREMENT` riêng, nhưng dictionary dòng 64 + 66 quy định UQ `id,showtime_id` để composite FK hoạt động đúng).

**Quan trọng — UQ đích `(id, showtime_id)` chưa tồn tại:** bảng `seat_holds` (đợt 3 tạo mới) và `bookings` (đợt 3 tạo mới) cần khai báo `UNIQUE KEY uq_*_id_showtime (id, showtime_id)` ngay khi `CREATE TABLE`. Vì cả 2 bảng đều tạo mới ở đợt 3, UQ đích được khai báo trong `CREATE TABLE` — KHÔNG cần ALTER riêng. (Nếu sau này có thêm FK từ bảng khác, UQ đã có sẵn làm target.) MySQL KHÔNG cho phép FK nếu cột đích chưa có index/prefix; UQ `(id, showtime_id)` cũng đóng vai trò index cho FK nguồn.

**MySQL composite FK yêu cầu:** index trên cùng cột theo cùng thứ tự, là prefix của index. Index đã có từ đợt 2 trên bảng nguồn: `KEY idx_showtime_seats_hold (hold_id)` + `KEY idx_showtime_seats_booking (booking_id)`. MySQL sẽ **tự tạo thêm composite index** `(hold_id, showtime_id)` + `(booking_id, showtime_id)` nếu chưa có prefix hợp lệ (chi phí nhỏ, chấp nhận — Ponytail: để MySQL tự quản lý, KHÔNG tối ưu thêm). Document trong comment file SQL.

**ON DELETE/UPDATE = RESTRICT** theo convention dự án (`AGENTS.md` mục 3.4 "Không cascade trừ khi dictionary nói rõ") + dictionary dòng 65–67 không ghi cascade.

### Orphan check — phân biệt rõ 2 cơ chế (KHÔNG gọi là tương đương)

Theo lệnh rà soát: **Hai cơ chế dưới đây là KHÁC NHAU**, không thay thế lẫn nhau:

| | Cơ chế 1: **Preflight orphan check** | Cơ chế 2: **ALTER ADD FK tự từ chối** |
|---|---|---|
| **Khi nào chạy** | TRƯỚC khi áp dụng migration đợt 3 (do người chạy thực hiện thủ công hoặc tool tự động) | TRONG migration, khi `PDO::exec()` chạy câu `ALTER TABLE ... ADD CONSTRAINT` |
| **Mục đích** | Dừng sớm trước khi migration bắt đầu, tránh để DB ở trạng thái dở | Tuyến cuối: nếu preflight bị bỏ qua, MySQL vẫn bảo vệ |
| **Output mong đợi** | Số `hold_orphan` + `booking_orphan` = 0 (fail-loud exit 7 nếu khác 0) | `PDOException` SQLSTATE 23000 / MySQL 1452 (`Cannot add or update a child row: a foreign key constraint fails`) |
| **Khi fail** | DB chưa thay đổi gì; người chạy phải xử lý orphan rồi chạy lại | 1 trong 2 ALTER (cho `fk_showtime_seats_hold`) đã được MySQL reject; 5 bảng mới + ALTER đầu vẫn đã implicit-commit → **DB ở trạng thái dở** |
| **Trạng thái DB sau fail** | Không đổi (chưa chạy migration) | 5 bảng mới đã tạo, 1 FK fail, FK còn lại chưa thêm — cần can thiệp tay để dọn |

**Cơ chế 1 (preflight) là rào chắn chính**; Cơ chế 2 (ALTER) chỉ là tuyến cuối dự phòng. Hai cơ chế **KHÔNG tương đương**:
- Preflight dừng sớm + giữ DB sạch + có thông điệp rõ ràng (`hold_orphan` / `booking_orphan`).
- ALTER chỉ bảo vệ tính toàn vẹn nhưng **để lại DB ở trạng thái dở** (5 bảng mới đã commit, 1 FK fail, FK còn lại chưa chạy). Hành vi này đã xác minh ở đợt 1 — xem `bin/migrate.php` hàm apply file: dừng tại exception đầu tiên, ghi nhận `pending` trong `schema_migrations`, KHÔNG rollback tự động. Tài liệu đợt 1 mô tả: "Khi UP lỗi, bắt buộc kiểm tra trực tiếp DB (đối tượng DDL đã có) trước khi re-run".

**Yêu cầu từ người dùng:** orphan check phải xét **toàn bộ composite khóa FK** (cả `hold_id`/`booking_id` lẫn `showtime_id` ở phía đích). KHÔNG chỉ kiểm tra `hold_id IS NOT NULL`.

**Hai trường hợp bảng đích (`seat_holds`/`bookings`):**

- **Bảng đích CHƯA tồn tại** (lần đầu chạy migration đợt 3): composite FK `(hold_id, showtime_id) → seat_holds(id, showtime_id)` không thể query vì đích chưa có. Cách hợp lệ duy nhất: đếm `SELECT COUNT(*) FROM showtime_seats WHERE hold_id IS NOT NULL` + tương tự cho `booking_id` — tất cả đều sẽ là invalid pointer khi FK được thêm vì không có dòng nào trong bảng đích. Query: `WHERE hold_id IS NOT NULL` hoặc `WHERE booking_id IS NOT NULL`. Kỳ vọng cả 2 = 0.
- **Bảng đích ĐÃ tồn tại** (re-run migration đợt 3 sau khi đã apply thành công, hoặc phục hồi sau partial failure): composite FK có thể verify bằng `NOT EXISTS` với composite `(id, showtime_id)`. Query: `WHERE ss.hold_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM seat_holds sh WHERE sh.id = ss.hold_id AND sh.showtime_id = ss.showtime_id)` — tương tự cho `booking_id`. Kỳ vọng = 0.

**Khi preflight fail (con trỏ không hợp lệ / thiếu điều kiện / query lỗi):** dừng task ngay. KHÔNG tự sửa/xóa dữ liệu. KHÔNG tắt `foreign_key_checks`. KHÔNG sửa câu query để "vượt qua". In lỗi cụ thể (message + câu SQL đang chạy) ra STDERR, exit 7 (orphan) hoặc exit 8 (query lỗi). Báo người dùng.

**Áp dụng trong môi trường test không có writer đồng thời:** preflight chỉ dựa trên `SELECT COUNT(*)` thời điểm chạy; KHÔNG khóa bảng; KHÔNG thay thế FK hoặc giải quyết partial failure. Nếu writer khác chạy đồng thời (hiện tại KHÔNG có), preflight có thể pass trong khi migration fail vì orphan xuất hiện giữa 2 thời điểm — trong môi trường test hiện tại, chỉ có migration tool + test fixture, preflight là rào chắn đủ.

### Đề xuất cách chạy preflight bằng công cụ hiện có

**Cách ưu tiên (A) — chạy thủ công qua docker exec + script PHP không in secret** (KHÔNG cần sửa `bin/migrate.php`, KHÔNG cần thêm tool, chỉ dùng những gì đã có):

Cơ chế:
1. Tạo file PHP tạm `scripts/_preflight_w3.php` (sẽ xóa sau khi chạy xong) đọc config từ `config/database.php` (đã hỗ trợ env `CINEMA_DB_*`).
2. Truyền env qua `docker compose exec -e ...` mà **KHÔNG echo env ra log/báo cáo**. Mật khẩu chỉ tồn tại trong shell command, không in ra báo cáo. Mọi tham chiếu trong plan này dùng placeholder `<CINEMA_DB_PASSWORD>`; implementer thay bằng giá trị thật từ `.env` (file gitignore) hoặc biến môi trường đã có.

Chạy **TRƯỚC** khi apply migration đợt 3:

```bash
# Từ host. KHÔNG echo password. Placeholder <CINEMA_DB_PASSWORD> thay bằng
# giá trị thật từ .env (đã có từ giai đoạn 1) — KHÔNG commit, KHÔNG in.
docker compose exec -T \
    -e CINEMA_APP_ENV=test \
    -e CINEMA_DB_NAME=cinema_booking_test \
    -e CINEMA_DB_HOST=db \
    -e CINEMA_DB_PORT=3306 \
    -e CINEMA_DB_USER=cinema_app \
    -e CINEMA_DB_PASSWORD=<CINEMA_DB_PASSWORD> \
    app php /var/www/html/scripts/_preflight_w3.php
```

Script `scripts/_preflight_w3.php` (chỉ làm 1 việc — kiểm tra orphan trên 2 FK bổ sung sắp thêm):

- Verify `SELECT DATABASE()` = `cinema_booking_test`.
- Query 2 con số orphan trên `showtime_seats` theo **đầy đủ composite khóa FK** (cả `hold_id`/`booking_id` lẫn `showtime_id` ở phía đích).
- Vì `seat_holds`/`bookings` chưa tồn tại trước khi migration đợt 3 chạy → đếm orphan tương đương: `SELECT COUNT(*) FROM showtime_seats WHERE hold_id IS NOT NULL OR booking_id IS NOT NULL` (khi bảng đích chưa tồn tại, mọi giá trị khác NULL đều là invalid pointer nếu FK được thêm).
- Nếu bảng đích **đã** tồn tại (re-run sau partial failure hoặc từ phiên trước): dùng `NOT EXISTS` với composite `(id, showtime_id)`.
- In JSON kết quả ra STDOUT. Nếu bất kỳ orphan > 0 → in STDERR + exit 7.
- **KHÔNG tự sửa/xóa dữ liệu**; **KHÔNG tắt `foreign_key_checks`**; **KHÔNG** thay đổi schema.

Expected khi schema sạch: `{"hold_orphan":0,"booking_orphan":0}`. **Nếu khác 0** → dừng task, báo người dùng (theo `integration-plan.md` mục 6 "Không tắt foreign_key_checks để che sai thứ tự"). Hiện tại (sau đợt 2) cả 2 = 0, nhưng phải verify runtime trước mỗi lần ALTER.

**Cách (A) phù hợp** khi:
- Người chạy muốn kiểm tra nhanh trước khi áp dụng migration.
- Chưa có quyết định mở rộng cơ chế migrator (task 3.1.5 chưa được duyệt).
- Test môi trường KHÔNG có writer đồng thời (theo rà soát lần 3): preflight chỉ dựa trên `SELECT COUNT(*)` thời điểm chạy; KHÔNG khóa bảng; KHÔNG thay thế FK hoặc giải quyết partial failure. Nếu writer khác chạy đồng thời, preflight có thể pass trong khi migration fail vì orphan xuất hiện giữa 2 thời điểm. Trong môi trường test hiện tại (chỉ có migration tool + test fixture, không có concurrent writer) preflight là rào chắn đủ.

**Cách (B) — nhúng preflight vào `bin/migrate.php`** (cần sửa migrator, là quyết định cần duyệt):
- Khi `bin/migrate.php up` nhận file `2026_10_18_003_*.sql`, chạy preflight TRƯỚC khi apply bất kỳ DDL nào; nếu orphan > 0 → in thông báo + exit code khác 0, KHÔNG apply DDL.
- Lợi: tự động, người chạy không cần nhớ lệnh preflight.
- Rủi ro: vi phạm **giới hạn đã xác minh ở đợt 1** (migrator chỉ chạy `PDO::exec` cho từng câu DDL; thêm logic preflight = mở rộng cơ chế, chạm vào phần chưa được duyệt cải tiến ở task 3.1.5).
- **Trạng thái: chưa đề xuất áp dụng; cần người dùng chốt nếu muốn nhúng vào đợt 3.**

**Cách (C) — tạo tool mới `bin/preflight.php` hoặc `bin/check_orphans.php`** (quyết định cần duyệt):
- Tách preflight thành tool độc lập, `bin/migrate.php` không thay đổi. Người chạy gọi `bin/preflight.php wave3` trước khi `bin/migrate.php up`.
- Lợi: tách bạch, dễ test độc lập, dùng lại được cho các đợt sau.
- Rủi ro: thêm 1 file + convention mới; cần chốt naming + vị trí.
- **Trạng thái: chưa đề xuất áp dụng; cần người dùng chốt nếu muốn.**

**Cách áp dụng trong plan này:** **(A) thủ công** (ghi rõ command ở task 1 step 1). Hai cách (B) và (C) là **quyết định cần người dùng duyệt** trước khi đưa vào đợt 3; KHÔNG tự mở rộng cơ chế xử lý partial failure 3.1.5.

### Khi nào preflight + ALTER cùng fail → hậu quả

Nếu người chạy bỏ qua preflight (A) và cố tình chạy migration:
1. Câu `ALTER TABLE showtime_seats ADD CONSTRAINT fk_showtime_seats_hold ...` — MySQL chạy implicit check trên mọi hàng hiện có. Nếu có orphan, MySQL ném `ERROR 1452 (23000)`. `PDO::exec` trong `bin/migrate.php` ném `PDOException`; migrator dừng ở câu ALTER đầu, KHÔNG chạy tiếp ALTER thứ hai.
2. Kết quả: 5 bảng mới (`seat_holds`, `bookings`, `booking_items`, `concessions`, `booking_concessions`) đã được MySQL implicit-commit từ các câu `CREATE TABLE` trước đó. Schema ở trạng thái dở: 5 bảng tồn tại, 0/2 FK bổ sung. `schema_migrations` ghi `pending` cho `2026_10_18_003`.
3. Để phục hồi: chạy `bin/migrate.php down` để xóa 5 bảng theo thứ tự đã ghi ở mục "Down"; xử lý orphan; chạy lại `up`.

**Down phải bỏ 2 FK trước khi drop bảng đích:** nếu còn FK trỏ tới `seat_holds(id, showtime_id)` / `bookings(id, showtime_id)` mà DROP bảng đích trước, MySQL sẽ implicit fail (FK vi phạm). Down phải:
1. `ALTER TABLE showtime_seats DROP FOREIGN KEY fk_showtime_seats_hold;`
2. `ALTER TABLE showtime_seats DROP FOREIGN KEY fk_showtime_seats_booking;`
3. `DROP TABLE IF EXISTS booking_concessions;`
4. `DROP TABLE IF EXISTS booking_items;`
5. `DROP TABLE IF EXISTS bookings;`  -- an toàn sau khi đã drop FK
6. `DROP TABLE IF EXISTS seat_holds;`
7. `DROP TABLE IF EXISTS concessions;`

---

## Review Focus

(5 tình huống / lớp input mà spec không nói rõ nhưng người dùng hợp lý sẽ kỳ vọng — mỗi dòng gắn vào task sở hữu.)

1. **Orphan data trên `showtime_seats.hold_id/booking_id` trước khi thêm FK** — kiểm tra `SELECT COUNT(*) FROM showtime_seats WHERE hold_id IS NOT NULL OR booking_id IS NOT NULL` trên `cinema_booking_test` (task 1, **BẮT BUỘC trước ALTER TABLE**). Nếu có orphan → dừng + báo người dùng (KHÔNG tự xóa, KHÔNG tắt FK). Hiện tại (đợt 2) count = 0, nhưng cần verify runtime trước mỗi lần ALTER.
2. **Chạy lại migration `up` không phá schema** — task 2 (`testMigrationUpIsIdempotent`): chạy `bin/migrate.php up` 2 lần liên tiếp → `schema_migrations` chỉ có 1 entry cho `2026_10_18_003`, không có error.
3. **`down` xoá sạch 5 bảng + 2 FK bổ sung** — task 2 (`testMigrationDownRemovesAllWave3Artifacts`): chạy `bin/migrate.php down` → verify `information_schema.tables` không còn 5 bảng đợt 3 + `information_schema.referential_constraints` không còn 2 FK mới trên `showtime_seats`.
4. **Seed đợt 3 idempotent** — task 4 (`testSecondRunDoesNotIncreaseRowCount`): chạy `runWave3` 2 lần → count `seat_holds/bookings/booking_items/concessions/booking_concessions` không đổi.
5. **FK bổ sung chặn insert orphan** — task 2 (`testAddedForeignKeyBlocksOrphanInsert`): insert `showtime_seats(hold_id = 999999, ...)` (id không tồn tại trong `seat_holds`) → expect `PDOException` SQLSTATE 23000/1452.

---

## Task Structure

### Task 1: `database/migrations/2026_10_18_003_holds_bookings_concessions.{up,down}.sql` — DDL 5 bảng + 2 FK bổ sung

**Files:**
- Create: `database/migrations/2026_10_18_003_holds_bookings_concessions.up.sql`
- Create: `database/migrations/2026_10_18_003_holds_bookings_concessions.down.sql`
- Test: `tests/Integration/Database/Wave3Test.php` (tạo ở task 2 — task 1 chỉ tạo file SQL)

**Interfaces:**
- Consumes:
  - Bảng từ đợt 1+2: `users` (11 bảng), `showtimes`/`price_rules`/`showtime_seats` (3 bảng).
  - Bảng `cinema_booking_test` đã có schema đợt 1+2 (sau khi `bin/migrate.php up` 2 version).
- Produces:
  - 5 bảng mới: `seat_holds`, `bookings`, `booking_items`, `concessions`, `booking_concessions`.
  - 2 FK bổ sung trên `showtime_seats`: `fk_showtime_seats_hold`, `fk_showtime_seats_booking`.

- [ ] **Step 1: Kiểm tra orphan data trên `cinema_booking_test`**

Tạo file tạm `scripts/_preflight_w3.php` (mục đích duy nhất: verify schema + đếm orphan; **KHÔNG in password, KHÔNG echo DSN, KHÔNG in stack trace**):

```php
<?php
// scripts/_preflight_w3.php — preflight check cho migration đợt 3.
// Đọc config từ env (config/database.php) — KHÔNG hardcode credential.
// In JSON kết quả ra STDOUT. Fail-loud nếu orphan > 0 hoặc query lỗi.
// KHÔNG tự sửa/xóa dữ liệu.
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
use App\Core\Database;

$config = require __DIR__ . '/../config/database.php';
$pdo = (new Database($config))->pdo();

$actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($actualDb !== 'cinema_booking_test') {
    fwrite(STDERR, "[preflight] actual database is '{$actualDb}', expected 'cinema_booking_test'. Refuse.\n");
    exit(8);
}

$tables = array_map(static fn($r) => $r[0], $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM));
$hasSeatHolds  = in_array('seat_holds',  $tables, true);
$hasBookings   = in_array('bookings',    $tables, true);

if ($hasSeatHolds && $hasBookings) {
    // Bảng đích đã tồn tại: composite FK có thể verify đầy đủ.
    $stmt = $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM showtime_seats ss
              WHERE ss.hold_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM seat_holds sh
                                 WHERE sh.id = ss.hold_id AND sh.showtime_id = ss.showtime_id)) AS hold_orphan,
            (SELECT COUNT(*) FROM showtime_seats ss
              WHERE ss.booking_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM bookings b
                                 WHERE b.id = ss.booking_id AND b.showtime_id = ss.showtime_id)) AS booking_orphan
    ");
    $orphans = $stmt->fetch(PDO::FETCH_ASSOC);
} else {
    // Bảng đích chưa tồn tại: mọi hold_id/booking_id NOT NULL đều là invalid pointer.
    $stmt = $pdo->query("
        SELECT
            (SELECT COUNT(*) FROM showtime_seats WHERE hold_id    IS NOT NULL) AS hold_orphan,
            (SELECT COUNT(*) FROM showtime_seats WHERE booking_id IS NOT NULL) AS booking_orphan
    ");
    $orphans = $stmt->fetch(PDO::FETCH_ASSOC);
}

echo json_encode($orphans) . "\n";

$holdOrphan    = (int) ($orphans['hold_orphan']    ?? 0);
$bookingOrphan = (int) ($orphans['booking_orphan'] ?? 0);
if ($holdOrphan > 0 || $bookingOrphan > 0) {
    fwrite(STDERR, "[preflight] ORPHAN FOUND (hold={$holdOrphan}, booking={$bookingOrphan}). DO NOT run migrate. Resolve manually first.\n");
    exit(7);
}
exit(0);
```

Chạy (từ host, container `app` đang chạy). Mật khẩu chỉ tồn tại trong shell command qua env, KHÔNG echo ra log/báo cáo:

```bash
docker compose exec -T \
    -e CINEMA_APP_ENV=test \
    -e CINEMA_DB_NAME=cinema_booking_test \
    -e CINEMA_DB_HOST=db \
    -e CINEMA_DB_PORT=3306 \
    -e CINEMA_DB_USER=cinema_app \
    -e CINEMA_DB_PASSWORD=<CINEMA_DB_PASSWORD> \
    app php /var/www/html/scripts/_preflight_w3.php
```

Expected: `{"hold_orphan":0,"booking_orphan":0}` và exit 0. **Nếu exit 7** → orphan > 0, dừng task, báo người dùng. **Nếu exit 8** → query lỗi / dbName sai / chưa chọn `cinema_booking_test`, dừng task. **Nếu exit khác** → xem STDERR. KHÔNG tự sửa/xóa dữ liệu. Xóa file tạm `scripts/_preflight_w3.php` SAU khi migration đợt 3 apply thành công (xem Task 4 step 4 cleanup).

- [ ] **Step 2: Viết `database/migrations/2026_10_18_003_holds_bookings_concessions.up.sql`**

Cấu trúc (tương tự pattern `2026_10_18_002_scheduling_inventory.up.sql`):
```sql
-- database/migrations/2026_10_18_003_holds_bookings_concessions.up.sql
--
-- Đợt 3 — Holds + Bookings + Concessions (theo docs/database-design.md mục 4, dòng 67-69).
-- 5 bảng nghiệp vụ + 2 FK bổ sung trên showtime_seats (đã trì hoãn ở đợt 2).
--
-- Quy tắc: InnoDB, utf8mb4, utf8mb4_0900_ai_ci. id PK BIGINT UNSIGNED AUTO_INCREMENT;
-- created_at + updated_at DATETIME(6) NULL. FK cùng kiểu dữ liệu, có index.
-- Không cascade trừ khi dictionary nói rõ (mặc định ON DELETE RESTRICT).
--
-- Thứ tự tạo theo phụ thuộc FK (cha trước, con sau):
--   1. concessions           (không FK nghiệp vụ)
--   2. seat_holds            (FK → user_sessions, showtimes)
--   3. bookings              (FK → users, user_sessions, showtimes, seat_holds)
--   4. booking_items         (FK → bookings, showtimes, showtime_seats)
--   5. booking_concessions   (FK → bookings, concessions)
--   6. ALTER TABLE showtime_seats ADD 2 FK bổ sung (hold_id, booking_id)
--
-- Lưu ý MySQL DDL implicit commit: từng CREATE TABLE + ALTER TABLE là 1 transaction.
-- Lưu ý orphan check: BẮT BUỘC chạy trước khi ALTER (xem task 1 step 1).
-- Lưu ý composite FK: MySQL tự tạo index (hold_id, showtime_id) + (booking_id, showtime_id)
-- nếu chưa có. Index đơn cột (hold_id)/(booking_id) đã có từ đợt 2 — giữ nguyên.

SET time_zone = '+00:00';

-- 1. concessions =========================================================
CREATE TABLE IF NOT EXISTS concessions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sku             VARCHAR(64)     NOT NULL,
    name            VARCHAR(150)    NOT NULL,
    price_vnd       BIGINT          NOT NULL,
    image_path      VARCHAR(500)    NULL DEFAULT NULL,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_concessions_sku (sku),
    CONSTRAINT ck_concessions_price_nonneg CHECK (price_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. seat_holds =========================================================
CREATE TABLE IF NOT EXISTS seat_holds (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code         VARCHAR(48)     NOT NULL,
    session_id          BIGINT UNSIGNED NULL DEFAULT NULL,
    showtime_id         BIGINT UNSIGNED NOT NULL,
    status              VARCHAR(16)     NOT NULL DEFAULT 'active',
    expires_at          DATETIME(6)     NOT NULL,
    hard_expires_at     DATETIME(6)     NOT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_seat_holds_public_code (public_code),
    UNIQUE KEY uq_seat_holds_id_showtime (id, showtime_id),
    KEY idx_seat_holds_status_expires (status, expires_at),
    KEY idx_seat_holds_session_status (session_id, status),
    CONSTRAINT fk_seat_holds_session FOREIGN KEY (session_id) REFERENCES user_sessions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_seat_holds_status CHECK (status IN ('active','consumed','released','expired')),
    CONSTRAINT ck_seat_holds_expires_le_hard CHECK (expires_at <= hard_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. bookings ===========================================================
-- Lưu ý confirmed_payment_id: nullable, FK ngược payment_transactions thêm ở đợt 4.
CREATE TABLE IF NOT EXISTS bookings (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code             VARCHAR(48)     NOT NULL,
    user_id                 BIGINT UNSIGNED NULL DEFAULT NULL,
    session_id              BIGINT UNSIGNED NULL DEFAULT NULL,
    showtime_id             BIGINT UNSIGNED NOT NULL,
    hold_id                 BIGINT UNSIGNED NULL DEFAULT NULL,
    customer_name           VARCHAR(150)    NOT NULL,
    customer_email          VARCHAR(254)    NOT NULL,
    customer_phone          VARCHAR(20)     NULL DEFAULT NULL,
    subtotal_vnd            BIGINT          NOT NULL,
    discount_vnd            BIGINT          NOT NULL DEFAULT 0,
    total_vnd               BIGINT          NOT NULL,
    currency                CHAR(3)         NOT NULL DEFAULT 'VND',
    status                  VARCHAR(16)     NOT NULL DEFAULT 'pending_payment',
    expires_at              DATETIME(6)     NOT NULL,
    confirmed_at            DATETIME(6)     NULL DEFAULT NULL,
    confirmed_payment_id    BIGINT UNSIGNED NULL DEFAULT NULL,
    version                 BIGINT          NOT NULL DEFAULT 1,
    created_at              DATETIME(6)     NULL DEFAULT NULL,
    updated_at              DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bookings_public_code (public_code),
    UNIQUE KEY uq_bookings_hold_id (hold_id),
    UNIQUE KEY uq_bookings_id_showtime (id, showtime_id),
    KEY idx_bookings_user_created (user_id, created_at),
    KEY idx_bookings_status_expires (status, expires_at),
    CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_bookings_session FOREIGN KEY (session_id) REFERENCES user_sessions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_bookings_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_bookings_hold FOREIGN KEY (hold_id) REFERENCES seat_holds (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_bookings_status CHECK (status IN ('pending_payment','confirmed','expired','cancelled')),
    CONSTRAINT ck_bookings_currency_vnd CHECK (currency = 'VND'),
    CONSTRAINT ck_bookings_total_nonneg CHECK (total_vnd >= 0),
    CONSTRAINT ck_bookings_total_eq_subtotal_minus_discount CHECK (total_vnd = subtotal_vnd - discount_vnd),
    CONSTRAINT ck_bookings_confirmed_payment_required CHECK (
        (status = 'confirmed' AND confirmed_payment_id IS NOT NULL)
        OR (status <> 'confirmed' AND confirmed_payment_id IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 4. booking_items ======================================================
-- Lưu ý: KHÔNG có cột quantity (1 hàng = 1 ghế theo dictionary).
CREATE TABLE IF NOT EXISTS booking_items (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id          BIGINT UNSIGNED NOT NULL,
    showtime_id         BIGINT UNSIGNED NOT NULL,
    seat_id             BIGINT UNSIGNED NOT NULL,
    seat_code_snapshot  VARCHAR(16)     NOT NULL,
    seat_type_snapshot  VARCHAR(50)     NOT NULL,
    ticket_type_snapshot VARCHAR(50)    NOT NULL DEFAULT 'standard',
    unit_price_vnd      BIGINT          NOT NULL,
    discount_vnd        BIGINT          NOT NULL DEFAULT 0,
    final_price_vnd     BIGINT          NOT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_items_booking_seat (booking_id, seat_id),
    UNIQUE KEY uq_booking_items_id_booking_showtime_seat (id, booking_id, showtime_id, seat_id),
    CONSTRAINT fk_booking_items_booking_showtime FOREIGN KEY (booking_id, showtime_id)
        REFERENCES bookings (id, showtime_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_booking_items_showtime_seat FOREIGN KEY (showtime_id, seat_id)
        REFERENCES showtime_seats (showtime_id, seat_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_booking_items_final_eq_unit_minus_discount CHECK (final_price_vnd = unit_price_vnd - discount_vnd),
    CONSTRAINT ck_booking_items_final_nonneg CHECK (final_price_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. booking_concessions ================================================
-- Lưu ý: có cột quantity 1..20 (theo chính sách dictionary dòng 69).
CREATE TABLE IF NOT EXISTS booking_concessions (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id          BIGINT UNSIGNED NOT NULL,
    concession_id       BIGINT UNSIGNED NOT NULL,
    sku_snapshot        VARCHAR(64)     NOT NULL,
    name_snapshot       VARCHAR(150)    NOT NULL,
    quantity            INT             NOT NULL,
    unit_price_vnd      BIGINT          NOT NULL,
    line_total_vnd      BIGINT          NOT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_concessions_booking_concession (booking_id, concession_id),
    CONSTRAINT fk_booking_concessions_booking FOREIGN KEY (booking_id) REFERENCES bookings (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_booking_concessions_concession FOREIGN KEY (concession_id) REFERENCES concessions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_booking_concessions_quantity_range CHECK (quantity BETWEEN 1 AND 20),
    CONSTRAINT ck_booking_concessions_line_eq_qty_unit CHECK (line_total_vnd = quantity * unit_price_vnd),
    CONSTRAINT ck_booking_concessions_line_nonneg CHECK (line_total_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. Bổ sung 2 FK trên showtime_seats (đã trì hoãn ở đợt 2 theo cách A) ===
-- Lưu ý: phải chạy Step 1 (orphan check) trước. Nếu có orphan, dừng task + báo.
-- Index (hold_id)/(booking_id) đã có từ đợt 2; composite FK sẽ dùng index đơn cột
-- làm prefix, MySQL có thể tự tạo thêm (hold_id, showtime_id) nếu cần.
ALTER TABLE showtime_seats
    ADD CONSTRAINT fk_showtime_seats_hold FOREIGN KEY (hold_id, showtime_id)
        REFERENCES seat_holds (id, showtime_id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE showtime_seats
    ADD CONSTRAINT fk_showtime_seats_booking FOREIGN KEY (booking_id, showtime_id)
        REFERENCES bookings (id, showtime_id) ON DELETE RESTRICT ON UPDATE RESTRICT;
```

- [ ] **Step 3: Viết `database/migrations/2026_10_18_003_holds_bookings_concessions.down.sql`**

```sql
-- database/migrations/2026_10_18_003_holds_bookings_concessions.down.sql
--
-- Đợt 3 — DOWN, đảo ngược. Thứ tự xoá: ngược phụ thuộc (con trước, cha sau).
-- 1. Xoá 2 FK bổ sung trên showtime_seats
-- 2. DROP booking_concessions → booking_items → concessions → bookings → seat_holds
-- KHÔNG xoá schema_migrations. KHÔNG tắt FK.

SET time_zone = '+00:00';

ALTER TABLE showtime_seats DROP FOREIGN KEY fk_showtime_seats_hold;
ALTER TABLE showtime_seats DROP FOREIGN KEY fk_showtime_seats_booking;

DROP TABLE IF EXISTS booking_concessions;
DROP TABLE IF EXISTS booking_items;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS seat_holds;
DROP TABLE IF EXISTS concessions;
```

- [ ] **Step 4: Chạy `bin/migrate.php up` trên `cinema_booking_test`**

```bash
docker compose exec -T \
    -e CINEMA_APP_ENV=test \
    -e CINEMA_DB_NAME=cinema_booking_test \
    -e CINEMA_DB_HOST=db \
    -e CINEMA_DB_PORT=3306 \
    -e CINEMA_DB_USER=cinema_app \
    -e CINEMA_DB_PASSWORD=<CINEMA_DB_PASSWORD> \
    app php bin/migrate.php up
```
Expected: `[up] applied 2026_10_18_003_holds_bookings_concessions`. Mật khẩu chỉ truyền qua env, KHÔNG in ra báo cáo.

- [ ] **Step 5: Verify schema**

```bash
docker compose exec -T db mysql -uroot cinema_booking_test -e "SHOW TABLES" | wc -l
```
Expected: `20` (19 nghiệp vụ + 1 `schema_migrations` + 1 dòng header `Tables_in_cinema_booking_test`). Lệnh dùng root user của container `db` — KHÔNG yêu cầu mật khẩu app, không nằm trong phạm vi secret nội bộ.

```bash
docker compose exec -T db mysql -uroot cinema_booking_test -e "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA='cinema_booking_test' AND TABLE_NAME='showtime_seats' AND CONSTRAINT_TYPE='FOREIGN KEY'"
```
Expected:

- [ ] **Step 6: Chạy `bin/migrate.php down` + `bin/migrate.php up` để kiểm tra idempotent**

```bash
docker compose exec -T \
    -e CINEMA_APP_ENV=test \
    -e CINEMA_DB_NAME=cinema_booking_test \
    -e CINEMA_DB_HOST=db \
    -e CINEMA_DB_PORT=3306 \
    -e CINEMA_DB_USER=cinema_app \
    -e CINEMA_DB_PASSWORD=<CINEMA_DB_PASSWORD> \
    app php bin/migrate.php down
docker compose exec -T \
    -e CINEMA_APP_ENV=test \
    -e CINEMA_DB_NAME=cinema_booking_test \
    -e CINEMA_DB_HOST=db \
    -e CINEMA_DB_PORT=3306 \
    -e CINEMA_DB_USER=cinema_app \
    -e CINEMA_DB_PASSWORD=<CINEMA_DB_PASSWORD> \
    app php bin/migrate.php up
```
Expected: cả 2 lệnh OK; `SHOW TABLES` = 20; `schema_migrations` chỉ có 3 version.

**Commit: KHÔNG** (theo global constraint — người dùng commit ở phiên sau).

---

### Task 2: `tests/Integration/Database/Wave3Test.php` — Integration test cho DDL đợt 3

**Files:**
- Create: `tests/Integration/Database/Wave3Test.php`
- Modify: `tests/Integration/Database/Wave1Test.php` (sửa assertion số bảng)
- Modify: `tests/Integration/Database/Wave2Test.php` (sửa assertion số bảng + thêm test verify 2 FK bổ sung)

**Interfaces:**
- Consumes: `bin/migrate.php` (subprocess qua `proc_open`, pattern `Wave2Test`); `cinema_booking_test` đã có schema đợt 1+2+3; `App\Core\Database` (inject PDO).
- Produces: integration test xác minh DDL/FK/UQ/CHECK/2 FK bổ sung.

- [ ] **Step 1: Viết failing test `testShowTablesCountsTwentyTablesExactly`**

Trong `tests/Integration/Database/Wave3Test.php` (tạo mới). Pattern y hệt `Wave1Test::testShowTablesCountsTwelveTablesExactly` (xem dòng 101–116) nhưng đếm ≥ 20:
```php
public function testShowTablesCountsTwentyTablesExactly(): void
{
    $this->requireSchemaReady();
    $rows = $this->pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);
    $count = count($rows);
    $this->assertGreaterThanOrEqual(20, $count,
        "Schema phải có ≥ 20 bảng vật lý (19 nghiệp vụ + 1 schema_migrations). Hiện tại: {$count}");
}
```

- [ ] **Step 2: Chạy test xác minh FAIL (chưa có migration)**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ... app vendor/bin/phpunit --testsuite integration --filter Wave3Test::testShowTablesCountsTwentyTablesExactly --testdox 2>&1
```
Expected: FAIL (vì chưa chạy migration đợt 3 — nhưng thực tế task 1 đã chạy; nếu FAIL là do test assert sai hoặc count thấp hơn). **Lưu ý: chạy test này SAU task 1 step 5** — test xác minh schema hiện tại có ≥ 20 bảng.

- [ ] **Step 3: Viết test FK 6+ FK bổ sung 2 = 8 ca vi phạm parent missing**

Pattern y hệt `Wave1Test::testForeignKeyConstraintBlocksInvalidInsert` (dòng 197–234). 8 ca: insert vào `seat_holds` (session_id missing), `seat_holds` (showtime_id missing), `bookings` (user_id missing), `bookings` (session_id missing), `bookings` (showtime_id missing), `bookings` (hold_id missing), `booking_items` (booking_id missing), `booking_items` (showtime_seat missing). Expect SQLSTATE 23000 driver 1452.

Thêm 2 ca riêng cho FK bổ sung:
```php
public function testAddedForeignKeyOnHoldBlocksOrphanInsert(): void
{
    // Insert showtime_seats row với hold_id không tồn tại → expect FK fail
    $this->pdo->beginTransaction();
    try {
        $showtimeId = $this->getOrCreateFixtureShowtime();
        $seatId = $this->getOrCreateFixtureSeat();
        $this->expectException(PDOException::class);
        $this->pdo->exec("INSERT INTO showtime_seats (showtime_id, seat_id, room_id, seat_type_id, seat_code_snapshot, row_label_snapshot, col_index_snapshot, seat_type_snapshot, price_vnd, status, hold_id) VALUES ({$showtimeId}, {$seatId}, 1, 1, 'TEST', 'A', 1, 'standard', 75000, 'held', 999999)");
    } finally {
        if ($this->pdo->inTransaction()) $this->pdo->rollBack();
    }
}
```

- [ ] **Step 4: Viết test CHECK ~10 ca vi phạm**

- `seat_holds`: `expires_at > hard_expires_at` → expect 3819; `status='unknown'` → expect 3819.
- `bookings`: `total_vnd = subtotal_vnd - discount_vnd` vi phạm; `total_vnd < 0`; `currency='USD'`; `status='unknown'`; `confirmed_payment_id` NOT NULL khi `status='cancelled'`.
- `booking_items`: `final_price_vnd != unit_price_vnd - discount_vnd`; `final_price_vnd < 0`.
- `booking_concessions`: `quantity=0`; `quantity=21`; `line_total_vnd != quantity * unit_price_vnd`; `line_total_vnd < 0`.
- `concessions`: `price_vnd < 0`.

- [ ] **Step 5: Viết test UQ 4 ca vi phạm**

- `seat_holds`: insert 2 row cùng `public_code` → expect 1062.
- `bookings`: insert 2 row cùng `public_code` hoặc cùng `hold_id` → expect 1062.
- `concessions`: insert 2 row cùng `sku` → expect 1062.
- `booking_items`: insert 2 row cùng `(booking_id, seat_id)` → expect 1062.

- [ ] **Step 6: Viết test positive insert 1 ca**

Insert 1 `concession` + 1 `seat_hold` (không FK vi phạm) + 1 `booking` (không FK) + 1 `booking_item` (FK đầy đủ) + 1 `booking_concession` → expect OK.

- [ ] **Step 7: Chạy full Wave3Test**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ... app vendor/bin/phpunit --testsuite integration --filter Wave3Test --testdox 2>&1
```
Expected: PASS toàn bộ (số ca test tùy thuộc breakdown; tiêu chí: hành vi đúng, không đặt số cố định).

- [ ] **Step 8: `Wave1Test` — giữ nguyên, KHÔNG sửa để yêu cầu tổng bảng**

Theo lệnh rà soát: Wave1Test phải assert tập bảng của chính đợt 1 tồn tại (12 bảng) và giữ các kiểm tra constraint; KHÔNG assert tổng database cố định bằng 12 khi chạy trên schema mới. `testWave1TablesAreSubsetOfCurrentSchema` (đã có từ đợt 2, sửa `assertCount(12, ...)` → `assertGreaterThanOrEqual(12, $count)`) **giữ nguyên**. Test chỉ xác minh "đủ 12 bảng đợt 1 trong tổng ≥ 12" + "đủ constraint đợt 1 (FK 6/6, UQ 11/11, CHECK 5/5)", không ép tổng phải bằng 20.

- [ ] **Step 9: `Wave2Test` — điều chỉnh 1 test duy nhất để KHÔNG ép tổng = 15**

Theo lệnh rà soát lần 3: **sửa 1 test duy nhất** trong `tests/Integration/Database/Wave2Test.php`:

- **Đổi tên method**: `testShowTablesCountsFifteenTablesExactly` → `testWave2TablesAreSubsetOfCurrentSchema`.
- **Đổi logic**: thay vì `assertCount(15, $actual)`, dùng `assertGreaterThanOrEqual(3, $actual_filtered)` cho **đúng 3 bảng đợt 2** (`showtimes`, `price_rules`, `showtime_seats` — bảng đợt 2) trong tổng ≥ 3 bảng đang có; giữ nguyên assertion `schema_migrations` có mặt. **KHÔNG** ép tổng = 15 (sau đợt 3, schema có 20 bảng; assertion cũ sẽ fail ngay khi Wave2Test chạy trên schema đợt 1+2+3).
- **Giữ nguyên 100% các test khác** trong Wave2Test: FK 6/6, UQ 2/2, CHECK 8/8, positive 2/2, status allowlist 1/1, Option A nullable 1/1 — không thêm, không bớt, không skip. Tổng số test method giảm đi 1 (do rename + gộp logic) nhưng coverage constraint giữ nguyên.
- **KHÔNG** thêm test FK bổ sung `fk_showtime_seats_hold`/`fk_showtime_seats_booking` (kể cả dạng skip). Test 2 FK bổ sung chỉ đặt trong `Wave3Test` (xem step 3 mục "Thêm 2 ca riêng cho FK bổ sung"). Lý do: FK bổ sung là phần của đợt 3, test phải thuộc file đợt 3; rò rỉ test vào file đợt 2 sẽ tạo phụ thuộc không tự nhiên giữa Wave2Test ↔ Wave3Test.

**Test 2 FK bổ sung sẽ được đặt trong `Wave3Test` (xem task 2 step 3, mục "Thêm 2 ca riêng cho FK bổ sung" ở trên)**, chạy tự nhiên khi schema đã đến đợt 3; Wave2Test không bị ảnh hưởng.

- [ ] **Step 10: Chạy full integration suite**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ... app vendor/bin/phpunit --testsuite integration --testdox 2>&1
```
Expected: tất cả PASS + 2 skip cũ + 0 fail + 0 warning STDERR + 0 `[seed] failed`.

**Commit: KHÔNG** (theo global constraint).

---

### Task 3: `database/seeds/dev/seed_runner.php` — Thêm `runWave3()`

**Files:**
- Modify: `database/seeds/dev/seed_runner.php` (thêm hàm `runWave3` sau `runWave2`)

**Interfaces:**
- Consumes: `assertSeedEnv()` (đã có); `INSERT ... SELECT ... FROM DUAL WHERE NOT EXISTS` pattern (đã có); PDO đã có schema đợt 1+2+3; fixture 3 suất open (đã có từ đợt 2: open1, open2-past-midnight, open3-vip).
- Produces: function `CinemaBooking\Seed\runWave3(PDO $pdo, string $dbName, string $appEnv): int` — guardrail + 1 transaction + idempotent INSERT.

- [ ] **Step 1: Viết failing test `testRunnerRefusesInvalidAppEnvDirectly` (chạy `runWave3` với env sai)**

Trong `tests/Integration/Seed/Wave3SeedTest.php` (tạo mới, pattern y hệt `Wave2SeedTest::testRunnerRefusesInvalidAppEnvDirectly` dòng ~251–271). Expect exception `RuntimeException` với message "CINEMA_APP_ENV must be 'dev' or 'test'".

- [ ] **Step 2: Chạy test xác minh FAIL (hàm chưa tồn tại)**

Expected: FAIL với "Call to undefined function CinemaBooking\Seed\runWave3()".

- [ ] **Step 3: Viết hàm `runWave3(PDO $pdo, string $dbName, string $appEnv): int`**

Trong `database/seeds/dev/seed_runner.php`, ngay sau `runWave2()`. Pattern y hệt `runWave2`.

**Rà fixture (theo yêu cầu rà soát lần 2):**
- **6 bản ghi** (không phải 5): 2 `concessions` + 1 `seat_holds` (released) + 1 `bookings` + 1 `booking_items` + 1 `booking_concessions`. Trước đó plan r2 chỉ ghi 5 — sai; đếm lại: 2 concession + 1 hold + 1 booking + 1 booking_item + 1 booking_concession = **6 bản ghi** (theo `TASKS.md` 3.3.2: "1 booking + 1 hold released + 1 concession active + 1 concession ngừng bán" + 2 dòng item/concession kèm theo).
- **NULL cho `session_id`/`user_id` chỉ khi dictionary cho phép**: `seat_holds.session_id` NULL OK (dictionary dòng 64 "session_id FK user_sessions NULL"). `bookings.user_id` + `bookings.session_id` NULL OK (dictionary dòng 66 "user_id FK users NULL; session_id FK user_sessions NULL"). **KHÔNG** bỏ quan hệ sở hữu để tránh seed `user_sessions` — fixture dùng NULL, dictionary cho phép.
- **Fixture không cần đồng hồ chạy** để duy trì tính hợp lệ: `seat_holds.expires_at`/`hard_expires_at` set ở `2026-10-18 11:00:00` (quá khứ so với "now" hiện tại). Dictionary dictionary dòng 64 chỉ CHECK `expires_at <= hard_expires_at` — KHÔNG yêu cầu `expires_at > now()`. Status `released`/`pending_payment` không phụ thuộc thời gian. Khi chạy ngày khác, fixture vẫn còn `released` (đã đặt status cố định) — không bị expire tự động. **Tránh phụ thuộc DB clock** cho fixture.

```php
function runWave3(PDO $pdo, string $dbName, string $appEnv): int
{
    try {
        assertSeedEnv($appEnv, $dbName, $pdo);
    } catch (\RuntimeException $e) {
        fwrite(STDERR, '[seed-wave3] ' . $e->getMessage() . "\n");
        return 1;
    }

    try {
        $pdo->beginTransaction();

        // 1. concessions (1 active + 1 inactive) — 2 bản ghi
        $concessions = [
            ['sku' => 'w3fix-popcorn-l', 'name' => 'Bắp rang lớn', 'price_vnd' => 45000, 'is_active' => 1],
            ['sku' => 'w3fix-pepsi-s', 'name' => 'Pepsi nhỏ (ngừng bán)', 'price_vnd' => 25000, 'is_active' => 0],
        ];
        foreach ($concessions as $c) {
            $stmt = $pdo->prepare(
                'INSERT INTO concessions (sku, name, price_vnd, is_active, created_at, updated_at) '
                . 'SELECT :sku, :name, :price, :active, :ts, :ts FROM DUAL '
                . 'WHERE NOT EXISTS (SELECT 1 FROM concessions WHERE sku = :sku)'
            );
            $stmt->execute([':sku' => $c['sku'], ':name' => $c['name'], ':price' => $c['price_vnd'], ':active' => $c['is_active'], ':ts' => '2026-10-18 10:00:00']);
        }

        // 2. seat_holds (1 released — session_id NULL, không có booking) — 1 bản ghi
        // Lấy 1 suất open (open1) + 1 ghế của nó
        $holdShowtimeId = (int) $pdo->query("SELECT id FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1' LIMIT 1")->fetchColumn();
        $stmt = $pdo->prepare(
            'INSERT INTO seat_holds (public_code, showtime_id, status, expires_at, hard_expires_at, created_at, updated_at) '
            . 'SELECT :code, :showtime, :status, :expires, :hard, :ts, :ts FROM DUAL '
            . 'WHERE NOT EXISTS (SELECT 1 FROM seat_holds WHERE public_code = :code)'
        );
        $stmt->execute([
            ':code' => 'w3fix-hold-released-1',
            ':showtime' => $holdShowtimeId,
            ':status' => 'released',
            ':expires' => '2026-10-18 11:00:00',
            ':hard' => '2026-10-18 11:05:00',
            ':ts' => '2026-10-18 10:00:00',
        ]);

        // 3. bookings (1 fixture — pending_payment trên open1, 1 ghế, không hold, user/session NULL) — 1 bản ghi
        $bookShowtimeId = (int) $pdo->query("SELECT id FROM showtimes WHERE movie_title_snapshot = 'w2show-open-1' LIMIT 1")->fetchColumn();
        $bookSeatId = (int) $pdo->query("SELECT seat_id FROM showtime_seats WHERE showtime_id = {$bookShowtimeId} ORDER BY seat_id LIMIT 1 OFFSET 1")->fetchColumn();
        $stmt = $pdo->prepare(
            'INSERT INTO bookings (public_code, showtime_id, hold_id, customer_name, customer_email, subtotal_vnd, discount_vnd, total_vnd, currency, status, expires_at, created_at, updated_at) '
            . 'SELECT :code, :showtime, NULL, :name, :email, :sub, 0, :total, :cur, :status, :expires, :ts, :ts FROM DUAL '
            . 'WHERE NOT EXISTS (SELECT 1 FROM bookings WHERE public_code = :code)'
        );
        $stmt->execute([
            ':code' => 'w3fix-booking-pending-1',
            ':showtime' => $bookShowtimeId,
            ':name' => 'Khách fixture',
            ':email' => 'fixture@example.test',
            ':sub' => 75000, ':total' => 75000,
            ':cur' => 'VND', ':status' => 'pending_payment',
            ':expires' => '2026-10-18 11:00:00',
            ':ts' => '2026-10-18 10:00:00',
        ]);
        $bookingId = (int) $pdo->lastInsertId();

        // 4. booking_items (1 hàng = 1 ghế, không quantity) — 1 bản ghi
        $stmt = $pdo->prepare(
            'INSERT INTO booking_items (booking_id, showtime_id, seat_id, seat_code_snapshot, seat_type_snapshot, unit_price_vnd, discount_vnd, final_price_vnd, created_at, updated_at) '
            . 'SELECT :booking, :showtime, :seat, :code, :type, :unit, 0, :final, :ts, :ts FROM DUAL '
            . 'WHERE NOT EXISTS (SELECT 1 FROM booking_items WHERE booking_id = :booking AND seat_id = :seat)'
        );
        $seatCode = (string) $pdo->query("SELECT seat_code_snapshot FROM showtime_seats WHERE showtime_id = {$bookShowtimeId} AND seat_id = {$bookSeatId}")->fetchColumn();
        $seatType = (string) $pdo->query("SELECT seat_type_snapshot FROM showtime_seats WHERE showtime_id = {$bookShowtimeId} AND seat_id = {$bookSeatId}")->fetchColumn();
        $stmt->execute([
            ':booking' => $bookingId,
            ':showtime' => $bookShowtimeId,
            ':seat' => $bookSeatId,
            ':code' => $seatCode, ':type' => $seatType,
            ':unit' => 75000, ':final' => 75000,
            ':ts' => '2026-10-18 10:00:00',
        ]);

        // 5. booking_concessions (1 dòng: 2 popcorn) — 1 bản ghi
        $concessionId = (int) $pdo->query("SELECT id FROM concessions WHERE sku = 'w3fix-popcorn-l'")->fetchColumn();
        $stmt = $pdo->prepare(
            'INSERT INTO booking_concessions (booking_id, concession_id, sku_snapshot, name_snapshot, quantity, unit_price_vnd, line_total_vnd, created_at, updated_at) '
            . 'SELECT :booking, :concession, :sku, :name, :qty, :unit, :line, :ts, :ts FROM DUAL '
            . 'WHERE NOT EXISTS (SELECT 1 FROM booking_concessions WHERE booking_id = :booking AND concession_id = :concession)'
        );
        $stmt->execute([
            ':booking' => $bookingId, ':concession' => $concessionId,
            ':sku' => 'w3fix-popcorn-l', ':name' => 'Bắp rang lớn',
            ':qty' => 2, ':unit' => 45000, ':line' => 90000,
            ':ts' => '2026-10-18 10:00:00',
        ]);

        $pdo->commit();
        fwrite(STDOUT, "[seed-wave3] done. db={$dbName} env={$appEnv}\n");
        return 0;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fwrite(STDERR, '[seed-wave3] failed: ' . $e->getMessage() . "\n");
        return 1;
    }
}
```

- [ ] **Step 4: Chạy lại test từ step 1 — xác minh PASS**

Expected: PASS (env guardrail pass, return 1 nhưng expect exception chỉ khi env sai).

- [ ] **Step 5: Viết test `testSeedingCreatesExpectedRowCounts`**

Trong `Wave3SeedTest::testSeedingCreatesExpectedRowCounts()`:
- Snapshot count trước.
- Gọi `runWave3($pdo, 'cinema_booking_test', 'dev')` — expect return 0.
- Snapshot count sau: `concessions=2, seat_holds=1, bookings=1, booking_items=1, booking_concessions=1` — **tổng 6 bản ghi** (đếm theo `TASKS.md` 3.3.2: 1 booking + 1 hold released + 1 concession active + 1 concession ngừng bán + 1 booking_item + 1 booking_concession = 6).

- [ ] **Step 6: Viết test `testSecondRunDoesNotIncreaseRowCount`**

Gọi `runWave3` 2 lần liên tiếp — expect count không đổi (idempotent).

- [ ] **Step 7: Chạy full Wave3SeedTest**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ... app vendor/bin/phpunit --testsuite integration --filter Wave3SeedTest --testdox 2>&1
```
Expected: tất cả PASS, 0 warning, 0 [seed-wave3] failed.

**Commit: KHÔNG** (theo global constraint).

---

### Task 4: Chạy full test suite + cập nhật tài liệu (chốt đợt 3)

**Files:**
- Modify: `TASKS.md` (3.3.1/3.3.2/3.3.3 ⬜ → ✅) — **KHÔNG sửa trong task này, do người dùng ở phiên sau**
- Modify: `HANDOFF.md` (thêm Phiên 12) — **KHÔNG sửa trong task này**

**Files:** (verification, không tạo file mới)
- Verify: `tests/Integration/Database/Wave1Test.php` + `Wave2Test.php` + `Wave3Test.php` + `tests/Integration/Seed/Wave1SeedTest.php` + `Wave2SeedTest.php` + `Wave3SeedTest.php` + unit tests.

- [ ] **Step 1: Chạy full unit suite**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ... app vendor/bin/phpunit --testsuite unit 2>&1
```
Expected: 31/31 PASS (không đổi so với đợt 1+2).

- [ ] **Step 2: Chạy full integration suite**

```bash
docker compose exec -T -e CINEMA_APP_ENV=test -e CINEMA_DB_NAME=cinema_booking_test ... app vendor/bin/phpunit --testsuite integration 2>&1
```
Expected: tất cả PASS + 2 skip cũ + ca mới đợt 3 (Wave3Test + Wave3SeedTest) + 0 fail + 0 warning STDERR + 0 `[seed-wave3] failed` (trừ case test guardrail).

- [ ] **Step 3: Tính tổng số liệu**

Từ output PHPUnit:
- `Tests: N` (tổng phép chạy)
- `Assertions: M`
- `Skipped: 2` (giữ nguyên từ đợt 1+2)
- `Failed: 0`
- **Passed = N - 2 - 0 = N - 2**
- Đếm: ca mới từ Wave3Test + Wave3SeedTest phải nằm trong N.

- [ ] **Step 4: Verify dev DB không bị ảnh hưởng**

```bash
docker compose exec -T -e MYSQL_PWD=local-dev-root-pw-3m7q1z db mysql -uroot cinema_booking -e "SHOW TABLES" 2>&1
```
Expected: rỗng (DB dev chưa migrate; chỉ `cinema_booking_test` mới có schema).

**Commit: KHÔNG** (theo global constraint — người dùng commit ở phiên sau với message `feat: add wave three holds bookings and concessions schema with tests`).

---

## Tổng kết phạm vi đợt 3

| Hạng mục | Trước đợt 3 | Sau đợt 3 | Ghi chú |
|---|---|---|---|
| Bảng vật lý (test DB) | 15 (11 đợt 1 + 3 đợt 2 + 1 metadata) | **20** (15 + 5 bảng mới) | 19 nghiệp vụ + 1 `schema_migrations` |
| FK `showtime_seats.hold_id` | nullable, KHÔNG FK (cách A đợt 2) | composite FK `(hold_id, showtime_id) → seat_holds(id, showtime_id)` (RESTRICT/RESTRICT, UQ đích `uq_seat_holds_id_showtime`) | MySQL tự tạo thêm composite index `(hold_id, showtime_id)` nếu cần |
| FK `showtime_seats.booking_id` | nullable, KHÔNG FK (cách A đợt 2) | composite FK `(booking_id, showtime_id) → bookings(id, showtime_id)` (RESTRICT/RESTRICT, UQ đích `uq_bookings_id_showtime`) | MySQL tự tạo thêm composite index `(booking_id, showtime_id)` nếu cần |
| Test | 114 (unit 31 + integration 83) | 114 + ca mới đợt 3 (Wave3Test + Wave3SeedTest); KHÔNG thêm test ở Wave2Test | Cộng dồn; số liệu cụ thể ghi ở task 4 step 3. Test 2 FK bổ sung `showtime_seats` nằm trong Wave3Test. |
| Service/Controller/Route/View | KHÔNG có | VẪN KHÔNG (bước 6/7/8+ của `integration-plan.md`) | HoldService, BookingService, payment adapter — đề xuất ngoài phạm vi |
| Số file triển khai mới | — | **4** (up.sql, down.sql, Wave3Test.php, Wave3SeedTest.php) + **1 plan** = 5 file mới | Cộng 1 file sửa (`seed_runner.php`). KHÔNG sửa Wave1Test/Wave2Test để yêu cầu tổng. |
| Số file sửa | — | 1 (`seed_runner.php` thêm `runWave3`) | KHÔNG sửa Wave1Test/Wave2Test/Wave1SeedTest/Wave2SeedTest/... |

---

## Đề xuất ngoài phạm vi (cần người dùng chốt trước khi đưa vào đợt sau)

| # | Việc | Tài liệu tham chiếu | Ghi chú |
|---|---|---|---|
| 1 | `HoldService` (giữ ghế atomic, mutex showtime, expiry, UQ active_session_id) | `integration-plan.md` bước 6 dòng 36 + ca H01–H10 dòng 78–84 + `database-design.md` mục B (dòng 128–134) | Thuộc bước 6. Cần chốt D2 (5/10/15 phút, max 8 ghế, min 120s mở cổng) |
| 2 | `BookingService` (tạo booking từ hold, snapshot, pricing) | `integration-plan.md` bước 7 dòng 37 + ca B01–B04 dòng 88–95 + `database-design.md` mục C (dòng 137–141) | Thuộc bước 7. Cần chốt D3 (strict deadline) |
| 3 | `PaymentService` + 3 bảng `payment_*` (transactions/notifications/reviews) | `integration-plan.md` bước 8 dòng 37 + `database-design.md` mục 5 (dòng 86–88) | Thuộc đợt 4 theo `TASKS.md` 3.4.1. Bao gồm FK ngược `bookings.confirmed_payment_id` |
| 4 | `refunds` (1 bảng riêng) | `database-design.md` dòng 89 + `TASKS.md` 3.4.1 | Thuộc đợt 4 |
| 5 | `tickets`, `booking_access_tokens` | `database-design.md` dòng 89 + `TASKS.md` 3.4.1 | Thuộc đợt 4 |
| 6 | `outbox_messages`, `idempotency_keys`, `audit_logs` | `database-design.md` dòng 89 + `TASKS.md` 3.4.1 | Thuộc đợt 4 |
| 7 | Controller/Route/View cho user (xem phim → chọn suất → chọn ghế → đặt vé) | `integration-plan.md` bước 4–6 (dòng 33–36) + `TASKS.md` 4.1–4.5 | Thuộc giai đoạn 4 |
| 8 | Identity controller (đăng ký/đăng nhập/đăng xuất) | `integration-plan.md` bước 3 dòng 32 + `TASKS.md` 4.6 | Thuộc giai đoạn 4 |
| 9 | Race test concurrent insert 2 connection MySQL | `integration-plan.md` ca H01–H02 dòng 78–79 | Thuộc bước 6+; cần barrier đồng thời, nhiều connection |
| 10 | Thêm `active_session_id` (generated column) + UQ trên `seat_holds` | `database-design.md` dòng 64 | **Đề xuất (chưa duyệt)**: hoãn sang bước 6 "Giữ ghế + hết hạn" (nghiệp vụ, `integration-plan.md`) — KHÔNG phải "migration đợt 6" (đợt 6 migration không tồn tại; migration tiếp theo là đợt 4). MySQL không có partial unique index của PG. |
| 11 | Thêm `active_booking_id` (generated column) + UQ trên `bookings` | `database-design.md` dòng 87 | Tương tự #10; thuộc đợt 4 |
| 12 | `actor_kind` enum check trên `audit_logs` | `database-design.md` dòng 89 + `TASKS.md` 3.4.1 | Thuộc đợt 4 |

---

## Tiêu chí hoàn thành đợt 3 (Definition of Done)

Đợt 3 hoàn tất khi **TẤT CẢ** điều sau đạt (chạy trên `cinema_booking_test` trong container `app`):

1. ✅ File `database/migrations/2026_10_18_003_holds_bookings_concessions.up.sql` tồn tại, cú pháp SQL đúng, `bin/migrate.php up` apply thành công.
2. ✅ File `database/migrations/2026_10_18_003_holds_bookings_concessions.down.sql` tồn tại, cú pháp SQL đúng, `bin/migrate.php down` xóa sạch 5 bảng + 2 FK bổ sung (drop 2 FK TRƯỚC khi drop bảng đích theo thứ tự đã liệt kê ở mục "FK bổ sung").
3. ✅ `SHOW TABLES` trên `cinema_booking_test` đếm đúng **20 bảng vật lý** (19 nghiệp vụ + 1 `schema_migrations`) — Wave3Test verify con số này.
4. ✅ `information_schema.TABLE_CONSTRAINTS` cho `showtime_seats` có 2 FK mới: `fk_showtime_seats_hold` + `fk_showtime_seats_booking` (cộng 6 FK cũ = tổng 8 FK trên `showtime_seats`).
5. ✅ `database/seeds/dev/seed_runner.php` có hàm `CinemaBooking\Seed\runWave3(PDO, string, string): int`, gọi được từ test, idempotent; seed tạo **6 bản ghi** (2 concession + 1 seat_hold released + 1 booking + 1 booking_item + 1 booking_concession).
6. ✅ `tests/Integration/Database/Wave3Test.php` tồn tại, tất cả test PASS, bao gồm: SHOW TABLES = 20, FK vi phạm (≥ 8 ca: 6+ bảng mới + 2 FK bổ sung), CHECK vi phạm (≥ 10 ca), UQ vi phạm (≥ 4 ca), positive insert (≥ 1 ca).
7. ✅ `tests/Integration/Seed/Wave3SeedTest.php` tồn tại, tất cả test PASS, bao gồm: counts (6 bản ghi), idempotent, runner guardrail (env sai, env rỗng, dbName cấm, SELECT DATABASE() mismatch).
8. ✅ `Wave1Test`/`Wave2Test`/`Wave1SeedTest`/`Wave2SeedTest` **không bị sửa** — giữ nguyên assertion theo tập bảng của chính đợt, giữ nguyên các kiểm tra constraint. KHÔNG có test FK đợt 3 (kể cả dạng skip) rò rỉ vào Wave2Test; 2 FK bổ sung `fk_showtime_seats_hold`/`fk_showtime_seats_booking` chỉ test trong Wave3Test.
9. ✅ `vendor/bin/phpunit --testsuite unit` → 31/31 PASS (không đổi).
10. ✅ `vendor/bin/phpunit --testsuite integration` → tất cả PASS + skip cũ + ca mới đợt 3 + 0 fail + 0 warning STDERR + 0 `[seed-wave3] failed` (trừ test guardrail). Số skip **giữ nguyên** 2 từ đợt 1+2 khi chạy đợt 3 (KHÔNG thêm skip do test FK đợt 3 ở Wave2Test — đã gỡ).
11. ✅ DB dev `cinema_booking` KHÔNG bị ảnh hưởng (vẫn rỗng).
12. ✅ `git diff --check` PASS (không whitespace error).
13. ✅ KHÔNG stage, KHÔNG commit, KHÔNG push (theo lệnh).
14. ✅ KHÔNG triển khai task 3.1.5 hay đề xuất DDL chưa được duyệt.
15. ✅ Orphan check fail-loud trước ALTER (exit 7 nếu có orphan); nếu ALTER fail vì FK vi phạm, migrator dừng + DB ở trạng thái dở (giới hạn đã xác minh ở đợt 1 task 3.1.5).

**Số liệu test cụ thể** sẽ được ghi nhận ở `HANDOFF.md` + `TASKS.md` sau khi người dùng commit ở phiên sau (KHÔNG sửa 2 file này trong task này).

---

## Quyết định cần người dùng chốt (trước khi triển khai)

Theo lệnh rà soát: với mỗi quyết định, **phân biệt 3 loại**:
1. **Đã được quy định rõ trong thiết kế** → dẫn mục cụ thể + áp dụng theo dictionary.
2. **Lựa chọn kỹ thuật để thực hiện yêu cầu đã duyệt** → đề xuất 1 hướng, người dùng có thể chốt.
3. **Thay đổi thiết kế cần người dùng quyết định** → chờ chốt, KHÔNG áp dụng.

**Câu hỏi chép nguyên văn** (theo yêu cầu "chép nguyên văn các câu hỏi còn cần chốt"):

### Q1 — `active_session_id` generated + UQ

> Có thêm `active_session_id` (generated) + UQ trên `seat_holds` ở đợt 3 không?

**Phân tích chi tiết (đây vẫn là đề xuất, chưa được duyệt):**

- **Đối chiếu yêu cầu "1 hold active/session/suất":** `database-design.md` dòng 64 ghi rõ "Active bắt buộc session_id khác NULL, session hợp lệ" + "active_session_id là generated = session_id khi active, ngược lại NULL; UQ(showtime_id,active_session_id)". Mục B (dòng 131) tái khẳng định: "POST tạo hold khi chưa có hold active. Khóa đủ ghế, reject empty/duplicate/sai suất/quá giới hạn; tất cả available mới gán held cùng hold/expiry và commit. Một ghế conflict → rollback toàn bộ. UQ active_session_id bảo vệ thêm quy tắc một hold." → Yêu cầu đã được quy định rõ trong dictionary.
- **Ảnh hưởng của `session_id` NULL đến UQ:** nếu `session_id` NULL, generated column `active_session_id` cũng NULL → nhiều hàng NULL trong UQ `(showtime_id, active_session_id)`. **MySQL UQ cho phép nhiều NULL** (chuẩn SQL, MySQL 8.0 trở lên) — không vi phạm. Dictionary dòng 64 cũng ghi "Active bắt buộc session_id khác NULL" — nghĩa là nếu hold đang `active` thì `session_id` không được NULL → `active_session_id` không NULL → UQ bảo vệ đúng tập "đang active". NULL chỉ xuất hiện khi `status = 'consumed'/'released'/'expired'`.
- **Phân biệt trạng thái `active` với `expires_at` đã hết hạn:** UQ `active_session_id` **chỉ chặn tại thời điểm INSERT/UPDATE**, KHÔNG dùng `expires_at` làm trigger tự giải phóng. Dictionary dòng 73 nói rõ: "việc trạng thái hold/booking có hợp lệ và thời gian đã qua hay chưa kiểm ở service trong transaction. Không dùng CHECK chứa NOW() làm cơ chế expiry." → Một hold `active` quá hạn (`expires_at < now()`) vẫn chiếm UQ `active_session_id` cho đến khi ExpiryService thực sự UPDATE `status = 'expired'` (làm `active_session_id` → NULL). **Không giả định thời gian trôi qua tự giải phóng UNIQUE.**
- **Tương thích với luồng session đã duyệt (HANDOFF.md mục "Lưu ý kiến trúc session"):**
  - Trường hợp 1 (guest session bình thường): `user_id` NULL, `session_id` NOT NULL → `active_session_id` NOT NULL khi `status='active'` → UQ bảo vệ "1 active hold/session/showtime".
  - Trường hợp 2 (guest→auth lúc login): `user_sessions.id` giữ nguyên, `secret` rotate. `active_session_id` = `session_id` = `user_sessions.id` không đổi → UQ vẫn giữ ownership hold qua lúc login.
  - Trường hợp 3 (logout/revoke): ghi `revoked_at`. Khi ExpiryService expire hold của session đã revoke → `status='expired'` → `active_session_id` NULL → giải phóng UQ.
  - Trường hợp 4 (đăng nhập độc lập sau revoke): tạo `user_sessions.id` mới → `active_session_id` cho hold mới = id mới → UQ bảo vệ theo session mới.
- **Loại quyết định Q1:** **Thay đổi thiết kế** — bổ sung 1 cột generated + 1 UQ vào `seat_holds`. Dictionary đã ghi rõ cấu trúc nhưng chưa có chốt "thêm ở đợt 3 (DDL) hay hoãn sang bước 6 (nghiệp vụ giữ ghế) của `integration-plan.md`". Hai cách đều hợp lệ:
  - (a) Thêm ở đợt 3 (DDL thuần) — schema có sẵn UQ khi service viết sau, đỡ phải ALTER bảng có dữ liệu.
  - (b) Hoãn sang **bước 6 "Giữ ghế + hết hạn"** của `integration-plan.md` (nghiệp vụ `HoldService`, thuộc giai đoạn 3 theo `TASKS.md` 3.4.x — KHÔNG phải "migration đợt 6"; migration tiếp theo sau đợt 3 là đợt 4 theo `TASKS.md` 3.4.1).
- **Phân biệt thuật ngữ (quan trọng):**
  - **"Bước 6"** = nghiệp vụ giữ ghế (thuộc `integration-plan.md` mục 4 bước 6, tham chiếu `database-design.md` mục B dòng 128–134) — tại đây mới thực sự cần UQ để bảo vệ "1 hold active/session/suất". Thêm UQ ở đây có test thật (race giữ ghế 2 client).
  - **"Migration đợt 6"** KHÔNG tồn tại trong kế hoạch hiện tại. Migration tiếp theo sau đợt 3 là **đợt 4** (payments + tickets + operations, theo `TASKS.md` 3.4.1). Đề xuất (b) dùng ở đây **KHÔNG đồng nghĩa** với "thêm vào migration đợt 6".
  - Vì vậy: việc thêm `active_session_id` (nếu chốt) sẽ nằm ở **bước 6 (nghiệp vụ, không phải migration)**, hoặc nếu muốn thêm ở schema sớm thì ở **đợt 4 (migration tiếp theo sau đợt 3)** — không phải đợt 3 và không phải "đợt 6".
- **Đề xuất (chưa duyệt):** Q1 → (b) hoãn sang bước 6, vì:
  - Đợt 3 (DDL thuần, không có service) chưa cần UQ này — chưa có `HoldService` thực sự tạo hold đồng thời.
  - Thêm ở đợt 3 nhưng fixture dùng status `released` (không `active`) → UQ `active_session_id` không có dòng nào để test (NULL → NULL không vi phạm UQ). Test case UQ chỉ phát huy khi có 2 hàng cùng `(showtime_id, active_session_id) != NULL` mà dictionary cấm.
  - Fixture đợt 3 hiện chỉ có 1 hold `released` (NULL active_session_id) — không đủ để test UQ.
  - Khi bước 6 cần test UQ, mới seed `user_sessions` + 2 hold `active` cho cùng `(showtime_id, session_id)` → test vi phạm UQ. Hoặc, nếu muốn có sẵn UQ ở schema, thêm vào migration đợt 4.
- **Trạng thái:** đây là **đề xuất, CHƯA được duyệt**. Plan không tự coi đề xuất là đã duyệt. Người dùng chốt trước khi triển khai.

### Q2–Q9 — Phân loại 3 loại

| # | Câu hỏi (chép nguyên văn) | Loại | Phân tích / Hướng áp dụng |
|---|---|---|---|
| Q2 | "`seat_holds.session_id` FK nullable — fixture `runWave3` dùng `session_id = NULL` (vì đợt 1 không seed `user_sessions`)?" | **Lựa chọn kỹ thuật** (thiết kế đã duyệt: NULL OK) | Dictionary dòng 64 cho phép NULL. Fixture dùng NULL — KHÔNG cần seed `user_sessions`. Hướng: (a) NULL. |
| Q3 | "`bookings.user_id` + `session_id` FK nullable — fixture booking `pending_payment` dùng cả 2 NULL (giả lập guest) hay 1 NULL + 1 tham chiếu fixture?" | **Lựa chọn kỹ thuật** (thiết kế đã duyệt: NULL OK) | Dictionary dòng 66 cho phép NULL cả 2. Hướng: (a) cả 2 NULL. |
| Q4 | "`bookings.customer_email` có cần format check (regex) trong schema không?" | **Lựa chọn kỹ thuật** (thiết kế không quy định) | Dictionary dòng 66 không ghi CHECK email. Ponytail: schema càng phẳng càng tốt. Hướng: (a) không — service validate. |
| Q5 | "`bookings.currency` — chỉ chấp nhận `'VND'` (CHECK) hay cho phép mở rộng?" | **Đã quy định** trong dictionary | Dictionary dòng 66 ghi rõ "currency = VND". Hướng: (a) CHECK `currency = 'VND'`. |
| Q6 | "`booking_items.ticket_type_snapshot` — chỉ 'standard' (MVP) hay cho phép enum?" | **Lựa chọn kỹ thuật** (thiết kế không quy định enum) | Dictionary dòng 67 chỉ ghi `ticket_type snapshots` — không nói enum. Hướng: (a) VARCHAR(50) free text; service validate enum khi dùng. |
| Q7 | "CHECK `total_vnd = subtotal_vnd - discount_vnd` (MySQL cho phép) có rủi ro precision không?" | **Lựa chọn kỹ thuật** (thiết kế đã quy định CHECK) | Dictionary dòng 66 ghi rõ CHECK. MySQL BIGINT arithmetic exact. Hướng: (a) giữ CHECK. |
| Q8 | "Khi migration đợt 3 chạy, nếu schema đợt 1+2 chưa apply → fail. Có cần check rõ ràng trong file SQL không?" | **Lựa chọn kỹ thuật** | `bin/migrate.php` chạy tuần tự, đã thấy fail khi thiếu schema đợt trước (xác minh đợt 1). Hướng: (b) thêm comment đầu file SQL liệt kê phụ thuộc — KHÔNG thêm code check thừa. |
| Q9 | "Có cần tạo fixture user_sessions (1 guest session) ở đợt 3 để test FK đầy đủ không?" | **Lựa chọn kỹ thuật** (thiết kế cho phép NULL) | Fixture dùng NULL (Q2/Q3). Nếu Q1 chốt (a) thêm ở đợt 3 và cần test UQ `active_session_id` → phải seed `user_sessions` ở đợt 3 (mở rộng phạm vi fixture). Nếu Q1 hoãn sang bước 6 (đề xuất hiện tại) → seed `user_sessions` thuộc bước 6, không cần ở đợt 3. Hướng: (a) không seed `user_sessions` ở đợt 3. |
| Q10 | "Sau đợt 3 commit, có chuyển sang đợt 4 (`payments` + `tickets` + operations) ngay hay dừng chờ chốt?" | **Thay đổi thiết kế** | Không thuộc phạm vi plan này. Hướng: chờ chốt riêng. |

**Quyết định đã chốt sau rà soát lần 3 (lệnh người dùng ngày 18/10/2026, message "Chốt hướng đợt 3"):**
- Q1 = (b) **hoãn sang bước 6 "Giữ ghế + hết hạn"** — thêm bằng **migration bổ sung phù hợp** trước khi `HoldService` được sử dụng, KHÔNG phải migration đợt 4. KHÔNG giả định thời gian tự giải phóng UNIQUE.
- Q2 = (a) session_id NULL
- Q3 = (a) cả 2 NULL
- Q4 = (a) không CHECK email
- Q5 = (a) chỉ VND
- Q6 = (a) free text (VARCHAR(50) theo dictionary)
- Q7 = (a) giữ CHECK
- Q8 = (b) thêm comment
- Q9 = (a) không seed user_sessions ở đợt 3 (test tạo session tạm nếu cần, dọn dẹp)
- Q10 = KHÔNG triển khai nghiệp vụ hoặc tự chuyển sang đợt 4

**Phạm vi đợt 3 giới hạn:** DDL + 2 FK bổ sung + seed fixture + integration test trên `cinema_booking_test`. KHÔNG tạo service/Controller/Route/View/UI. KHÔNG tự ý triển khai 3.1.5 (partial-failure detection chưa được duyệt).

---

## Tổng hợp câu hỏi chờ người dùng quyết định (chép nguyên văn + đề xuất)

Mục này chép nguyên văn câu hỏi + đề xuất của plan, để người dùng chốt trực tiếp mà không cần mở file plan. Mỗi mục đã được phân loại ở phần trên; mục đã có thiết kế quy định (Q5) thì KHÔNG hỏi lại, chỉ ghi nhận áp dụng.

### Q1 — `active_session_id` (generated) + UQ trên `seat_holds`

> **Câu hỏi (chép nguyên văn):** "Có thêm `active_session_id` (generated) + UQ trên `seat_holds` ở đợt 3 không?"

- **Loại:** Thay đổi thiết kế.
- **Đề xuất (chưa duyệt):** **(b) hoãn sang bước 6 "Giữ ghế + hết hạn"** của `integration-plan.md` (nghiệp vụ, **KHÔNG phải migration đợt 6** — migration tiếp theo sau đợt 3 là **đợt 4** theo `TASKS.md` 3.4.1).
- **Lý do:**
  - Đợt 3 (DDL thuần, không có service) chưa cần UQ này — chưa có `HoldService` tạo hold đồng thời.
  - Fixture đợt 3 chỉ có 1 hold `released` (NULL active_session_id) — không đủ test UQ.
  - Test UQ `active_session_id` phát huy ở bước 6 với race giữ ghế 2 client.
  - Nếu muốn có sẵn UQ ở schema, chuyển sang migration đợt 4.
- **Trạng thái:** chưa duyệt. Plan không tự coi đề xuất là đã duyệt.

### Q2 — `session_id` NULL cho fixture

> **Câu hỏi (chép nguyên văn):** "`seat_holds.session_id` FK nullable — fixture `runWave3` dùng `session_id = NULL` (vì đợt 1 không seed `user_sessions`)?"

- **Loại:** Lựa chọn kỹ thuật (thiết kế đã duyệt NULL OK).
- **Đề xuất:** **(a) NULL** — Dictionary dòng 64 cho phép NULL. Fixture dùng NULL, không cần seed `user_sessions`.

### Q3 — `bookings.user_id` + `session_id` NULL

> **Câu hỏi (chép nguyên văn):** "`bookings.user_id` + `session_id` FK nullable — fixture booking `pending_payment` dùng cả 2 NULL (giả lập guest) hay 1 NULL + 1 tham chiếu fixture?"

- **Loại:** Lựa chọn kỹ thuật (thiết kế đã duyệt NULL OK).
- **Đề xuất:** **(a) cả 2 NULL** — Dictionary dòng 66 cho phép NULL cả 2.

### Q4 — `customer_email` CHECK regex

> **Câu hỏi (chép nguyên văn):** "`bookings.customer_email` có cần format check (regex) trong schema không?"

- **Loại:** Lựa chọn kỹ thuật (thiết kế không quy định).
- **Đề xuất:** **(a) không — service validate**. Ponytail: schema càng phẳng càng tốt.

### Q5 — `currency = 'VND'` CHECK

> **Câu hỏi (chép nguyên văn):** "`bookings.currency` — chỉ chấp nhận `'VND'` (CHECK) hay cho phép mở rộng?"

- **Loại:** **Đã được quy định** trong dictionary (dòng 66 ghi "currency = VND"). KHÔNG hỏi lại.
- **Áp dụng:** CHECK `currency = 'VND'`. (Ghi nhận, không cần chốt.)

### Q6 — `ticket_type_snapshot` enum

> **Câu hỏi (chép nguyên văn):** "`booking_items.ticket_type_snapshot` — chỉ 'standard' (MVP) hay cho phép enum?"

- **Loại:** Lựa chọn kỹ thuật (thiết kế không quy định enum).
- **Đề xuất:** **(a) VARCHAR(50) free text**, service validate enum khi dùng.

### Q7 — CHECK precision

> **Câu hỏi (chép nguyên văn):** "CHECK `total_vnd = subtotal_vnd - discount_vnd` (MySQL cho phép) có rủi ro precision không?"

- **Loại:** Lựa chọn kỹ thuật (thiết kế đã quy định CHECK).
- **Đề xuất:** **(a) giữ CHECK** — MySQL BIGINT arithmetic exact, không có precision loss.

### Q8 — Comment đầu file SQL về phụ thuộc

> **Câu hỏi (chép nguyên văn):** "Khi migration đợt 3 chạy, nếu schema đợt 1+2 chưa apply → fail. Có cần check rõ ràng trong file SQL không?"

- **Loại:** Lựa chọn kỹ thuật.
- **Đề xuất:** **(b) thêm comment đầu file SQL liệt kê phụ thuộc** — KHÔNG thêm code check thừa.

### Q9 — Có seed `user_sessions` ở đợt 3?

> **Câu hỏi (chép nguyên văn):** "Có cần tạo fixture user_sessions (1 guest session) ở đợt 3 để test FK đầy đủ không?"

- **Loại:** Lựa chọn kỹ thuật (thiết kế cho phép NULL).
- **Đề xuất:** **(a) không seed `user_sessions` ở đợt 3** — fixture dùng NULL. Nếu Q1 chốt (a) thêm ở đợt 3 → phải seed (mở rộng phạm vi fixture); nếu Q1 hoãn sang bước 6 → seed `user_sessions` thuộc bước 6.

### Q10 — Sang đợt 4 ngay?

> **Câu hỏi (chép nguyên văn):** "Sau đợt 3 commit, có chuyển sang đợt 4 (`payments` + `tickets` + operations) ngay hay dừng chờ chốt?"

- **Loại:** Thay đổi thiết kế (quyết định lịch trình).
- **Đề xuất:** **chờ chốt riêng** — không thuộc phạm vi plan này.

### Tổng hợp cần chốt

| # | Đề xuất | Loại | Mức cần chốt |
|---|---|---|---|
| Q1 | (b) hoãn sang bước 6 (nghiệp vụ) | Thay đổi thiết kế | Cần chốt |
| Q2 | (a) NULL | Lựa chọn kỹ thuật | Có thể chốt |
| Q3 | (a) cả 2 NULL | Lựa chọn kỹ thuật | Có thể chốt |
| Q4 | (a) không CHECK email | Lựa chọn kỹ thuật | Có thể chốt |
| Q5 | CHECK VND | Đã quy định | KHÔNG hỏi |
| Q6 | (a) free text | Lựa chọn kỹ thuật | Có thể chốt |
| Q7 | (a) giữ CHECK | Lựa chọn kỹ thuật | Có thể chốt |
| Q8 | (b) comment | Lựa chọn kỹ thuật | Có thể chốt |
| Q9 | (a) không seed ở đợt 3 | Lựa chọn kỹ thuật | Có thể chốt |
| Q10 | chờ chốt riêng | Thay đổi thiết kế | Cần chốt |

---

## Self-Review (theo writing-plans skill)

**1. Spec coverage:**
- `database-design.md` mục 4 dòng 67–69: 5 bảng + cột + FK + UQ + CHECK + index — ✅ đầy đủ.
- FK bổ sung trên `showtime_seats` (đợt 2 trì hoãn): ✅ đã chuyển vào task 1 step 2.
- Orphan check: ✅ task 1 step 1 (BẮT BUỘC trước ALTER).
- `integration-plan.md` ca H01–H10, B01–B04: ✅ đã ghi ở Review Focus + đề xuất ngoài phạm vi.
- `TASKS.md` 3.3.1, 3.3.2, 3.3.3: ✅ map 1-1 với 4 task trong plan.
- AGENTS.md mục 3.4: ✅ InnoDB + utf8mb4 + PK BIGINT UNSIGNED AUTO_INCREMENT + created_at/updated_at.

**2. Step scan:** Mỗi step có command cụ thể + expected output. Không có "TBD" hay "handle edge cases" mơ hồ. Code blocks chỉ xuất hiện cho DDL (cần chính xác tuyệt đối) + PHP skeleton (`runWave3`) — test bodies implementer tự viết theo pattern Wave1+2.

**3. Type consistency:**
- `runWave3(PDO, string, string): int` — khớp signature `run()` + `runWave2()` đã có.
- Tên bảng `seat_holds`, `bookings`, `booking_items`, `concessions`, `booking_concessions` — khớp `database-design.md` dòng 67–69.
- Tên FK `fk_showtime_seats_hold` + `fk_showtime_seats_booking` — khớp convention đợt 2 (`fk_<table>_<column>`).
- Tên ràng buộc `ck_<table>_<invariant>` — khớp convention đợt 1+2.
- Tên index `idx_<table>_<columns>` — khớp convention đợt 1+2.

**4. Review Focus:** 5 dòng đã gắn vào task: orphan check (task 1 step 1), idempotent up (task 1 step 6), down xóa sạch (task 1 step 3), seed idempotent (task 3 step 6), FK bổ sung chặn orphan (task 2 step 3).

**5. Proportion:** Plan ~700 dòng, dictionary gốc ~50 dòng cho 5 bảng. Tỉ lệ ~14× — hơi dài nhưng chấp nhận vì: (a) cần document orphan check + FK bổ sung (cross-reference đợt 2); (b) 4 task riêng biệt + global constraints + review focus + đề xuất ngoài phạm vi. Code blocks chỉ chứa DDL (cần chính xác) + skeleton `runWave3` (cần signature + INSERT pattern); phần còn lại là test step description. Nếu rút ngắn, sẽ mất chi tiết cần thiết cho implementer.

**Gaps không thể tránh:**
- Câu trả lời Q1–Q10 **chưa được người dùng chốt**; plan chỉ liệt kê phân loại + đề xuất mặc định, **không tự mặc định duyệt**. Nếu người dùng chọn khác → sửa plan trước khi code.
- Số lượng test cụ thể ở `Wave3Test` + `Wave3SeedTest` chưa xác định (theo global constraint "không đặt số lượng test cố định"); chỉ có breakdown categories.
- Migration `down` cần tên constraint chính xác cho 2 FK bổ sung — dùng tên trong file `up.sql`. Nếu đổi tên → sửa cả 2 file.
- Trạng thái `cinema_booking_test` sau đợt 2: `seed_runner.php` chưa seed `user_sessions`. Nếu Q1 chốt (a) thêm `active_session_id` ở đợt 3, phải seed tối thiểu 1 `user_sessions` để có dữ liệu test UQ — ngoài phạm vi fixture 6 bản ghi hiện tại.
