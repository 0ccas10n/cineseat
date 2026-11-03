# HoldService — giữ ghế thật (Task 4.3, bước 6 integration plan) Implementation Plan

> **Cho agent thực thi:** làm tuần tự từng task, mỗi task một commit. Bước dùng checkbox (`- [ ]`). Docker/PHPUnit/migration/Git cần người dùng duyệt trong lượt (AGENTS.md 6.2). Mọi lệnh PHP chạy trong container `app` của verify stack, kèm `-e CINEMA_VERIFY_SERVER_UUID=<uuid>` và `MSYS_NO_PATHCONV=1` khi gọi từ Git Bash.

**Goal:** Khách (guest hoặc đã đăng nhập) giữ thật một tập ghế của một suất trong 5 phút, đổi tập ghế nguyên tử, bỏ giữ, và ghế tự trả về khi hết hạn — đúng dưới tranh chấp nhiều connection.

**Architecture:** `HoldService` chạy mỗi thao tác trong một transaction khóa theo thứ tự chuẩn showtime → seat_holds (id tăng) → showtime_seats (seat_id tăng); hết hạn được thu hồi ngay trong transaction (`HoldExpiry`), cron chỉ là dọn phụ. Owner là `user_sessions.id` từ session server, không bao giờ từ request body. API JSON POST theo kiểu API admin hiện có (Router khớp path chính xác, không path param).

**Tech Stack:** PHP 8.4 thuần MVC, PDO MySQL 8.4 InnoDB, PHPUnit 10.5, vanilla JS + jsdom harness (gitignored).

**Spec:** `docs/integration-plan.md` bước 6 + ca H01–H10, A01, A03, U02; `docs/database-design.md` mục 3 (state ghế), 6 (thứ tự khóa), B (giữ/thay tập), F (hết hạn), mục hiệu năng (availability GET không mutate); `docs/architecture.md` D2.

## Global Constraints

- D2 (chốt 03/11/2026): hold **5 phút**; `hard_expires_at` = min(created + **15 phút**, `sales_close_at`); thanh toán ≤ 10 phút và ngưỡng mở cổng **120 giây** thuộc bước 7–8, không làm ở đây; tối đa **8 ghế**/hold; đổi tập nguyên tử, **không gia hạn**.
- Một hold `active` / session / suất (UQ trên cột generated `active_session_id`).
- Mốc thời gian quyết định = `UTC_TIMESTAMP(6)` đọc **sau khi** khóa showtime; không dùng đồng hồ PHP.
- Thứ tự khóa: showtime → seat_holds (id ASC) → showtime_seats (seat_id ASC). Không khóa ghế trước showtime.
- Suất bán được: `status='open'` AND `sales_open_at <= now < sales_close_at` AND `starts_at > now` (giống `Showtime::findBookableById`).
- `public_code` = `bin2hex(random_bytes(24))` (48 ký tự hex thường) — cột VARCHAR(48) collation `ai_ci` nên chỉ dùng bảng chữ thường để so sánh không phụ thuộc hoa/thường.
- Hold của session khác trả **404** như không tồn tại (không lộ sự tồn tại).
- Response public không chứa `hold_id` nội bộ, `session_id` hay dữ liệu người khác.
- Không xóa hàng: hold chuyển `released`/`expired`, ghế về `available` bằng UPDATE có điều kiện (`WHERE status='held' AND hold_id=?`).
- Lỗi commit không xác định → `COMMIT_OUTCOME_UNKNOWN` → HTTP 503 `commit_outcome_unknown`, không retry (pattern `ShowtimeCanceller`).
- Comment tiếng Việt, tên tiếng Anh; PSR-12; mỗi file mới mở đầu bằng comment mục đích.

## Quyết định thiết kế cần người dùng duyệt

1. **Tạo guest session cho người chưa đăng nhập:** giữ `GET /showtimes/seats` và `GET /api/showtime-seats` công khai, không cookie (hợp đồng Task 4.3 đã test). Thêm `GET /api/holds/current?showtime_id=N`: chỉ đọc session có sẵn; khi có `start=1` thì tạo guest session nếu chưa có (giống `GET /login`). JS chỉ gọi `start=1` khi khách bấm "Giữ ghế" lần đầu ⇒ khách chỉ xem không sinh hàng `user_sessions`.
2. **Idempotency (H04):** không dùng bảng `idempotency_keys` ở bước này. UQ một-hold-active đã làm POST tạo tự idempotent: gửi lại **cùng tập ghế** khi đã có hold active ⇒ trả lại chính hold đó (200, không gia hạn); **khác tập** ⇒ 409 `active_hold_exists`. `replace` và `release` tự idempotent theo trạng thái. shortcut: chưa có key theo header; cần nâng cấp ở bước 7 (booking/payment) nơi replay phải trả đúng resource tiền.
3. **Rate limit:** thêm action `hold` vào `config/app.php` cho `POST /api/holds` (tạo): `window_seconds` 900, `per_session` 20, `per_ip` 200. Không áp cho replace/release.
4. **Dọn định kỳ:** `bin/expire-holds.php` chạy được nhiều lần, an toàn khi restart; **chưa** gắn cron/scheduler. shortcut: cần nối scheduler trước khi chạy thật nhiều suất.
5. Booking (`consumed`), `pending_payment` hết hạn và thanh toán thuộc Task 4.4/6.x — ngoài phạm vi.

## Review Focus

1. **Hold hết hạn đúng lúc bấm đổi/bỏ giữ** — khách thấy báo "đã hết hạn" (410), ghế đã trả về, không được hồi sinh. Test: `testReplaceOnExpiredHoldReturnsExpiredAndFreesSeats` (Task 3).
2. **Đăng nhập giữa chừng** — hold của guest vẫn thuộc khách sau login (id session giữ nguyên), cookie cũ vô hiệu. Test: `testHoldSurvivesLoginRotation` (Task 6).
3. **Đồng hồ máy khách lệch** — đếm ngược dựa trên `server_now` trong response, không dựa giờ máy. Test jsdom: `countdown dùng server_now` (Task 8).
4. **Bảng ghế công khai trong lúc chưa ai dọn** — ghế `held` đã quá hạn hiển thị "Trống" và chọn được, dù chưa có request ghi nào chạy. Test: `testExpiredHeldSeatShowsAvailableWithoutMutation` (Task 7).
5. **Suất đóng bán khi đang giữ** — `expires_at` không vượt `sales_close_at`; giữ ghế sát giờ đóng bán thì hạn ngắn hơn 5 phút. Test: `testExpiryCappedBySalesClose` (Task 2).

---

### Task 1: Migration 007 — một hold active / session / suất

**Files:**
- Create: `database/migrations/2026_11_03_007_seat_holds_active_session.up.sql`, `.down.sql`
- Test: `tests/Integration/Database/HoldActiveSessionMigrationTest.php`

**Interfaces:**
- Produces: cột `seat_holds.active_session_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status = 'active', session_id, NULL)) STORED`; `UNIQUE KEY uq_seat_holds_showtime_active_session (showtime_id, active_session_id)`.

- [ ] **Step 1: Viết test** (theo protocol guard/lock/ownership của `AdminShowtimePageTest`): `testActiveSessionColumnIsGeneratedFromStatus` (information_schema: `GENERATION_EXPRESSION` chứa `active`, `EXTRA` = `STORED GENERATED`); `testSecondActiveHoldSameSessionShowtimeIsRejected` (INSERT hold active thứ hai cùng session+suất ⇒ PDOException SQLSTATE 23000); `testReleasedHoldDoesNotBlockNewActiveHold` (hold 1 `released` rồi hold 2 `active` ⇒ thành công); `testSameSessionDifferentShowtimeAllowed`.
- [ ] **Step 2: Chạy, kỳ vọng FAIL** (cột chưa có): `vendor/bin/phpunit tests/Integration/Database/HoldActiveSessionMigrationTest.php`
- [ ] **Step 3: Viết up/down.** Up: một `ALTER TABLE seat_holds ADD COLUMN … , ADD UNIQUE KEY …` (một câu, ghi chú implicit commit như migration 006). Down: `ALTER TABLE seat_holds DROP INDEX uq_seat_holds_showtime_active_session, DROP COLUMN active_session_id`.
- [ ] **Step 4: Áp lên verify DB (cần duyệt):** `php bin/migrate.php up` trong container verify; `php bin/migrate.php status` ⇒ 7 applied.
- [ ] **Step 5: Chạy test, kỳ vọng PASS**; chạy lại `tests/Integration/Database` không đỏ thêm.
- [ ] **Step 6: Commit** `feat(db): enforce one active hold per session and showtime`

### Task 2: HoldService::create + HoldExpiry

**Files:**
- Create: `app/Services/HoldService.php`, `app/Services/HoldException.php`, `app/Services/HoldExpiry.php`, `app/Models/SeatHold.php`
- Modify: `app/Models/ShowtimeSeat.php` (thêm method khóa/gán/thả), `app/Models/Showtime.php` (thêm `lockBookableById` nếu `lockById` không đủ cột)
- Test: `tests/Integration/Hold/HoldServiceTest.php`

**Interfaces:**
- Produces:
  - `HoldService::__construct(Database $database)`; hằng `HOLD_SECONDS = 300`, `HARD_SECONDS = 900`, `MAX_SEATS = 8`.
  - `HoldService::create(int $sessionId, int $showtimeId, array $seatIds): array` — trả `HoldView` = `array{publicCode:string, showtimeId:int, seatIds:list<int>, status:string, expiresAt:string, hardExpiresAt:string, serverNow:string, outcome:'created'|'existing'}` (thời gian dạng `Y-m-d H:i:s.u` UTC).
  - `HoldException::reason(): string` với hằng: `INVALID_SEATS`, `SHOWTIME_NOT_ON_SALE`, `SEATS_UNAVAILABLE` (context `seat_ids` list<int> ghế bận), `ACTIVE_HOLD_EXISTS`, `HOLD_NOT_FOUND`, `HOLD_EXPIRED`, `HOLD_NOT_ACTIVE`, `CALLER_TRANSACTION`, `COMMIT_OUTCOME_UNKNOWN`, `ROLLBACK_FAILED`; `context(): array`.
  - `HoldExpiry::expireDue(int $showtimeId, string $now): int` — **phải gọi trong transaction đã khóa showtime**; khóa hold active `expires_at <= $now` của suất (id ASC, `FOR UPDATE`), thả ghế `held` đúng hold → `available` (null `hold_id`/`expires_at`, `version+1`), đặt hold `expired`; trả số hold đã expire.
  - `SeatHold`: `insertActive(array $row): int`, `lockActiveBySessionShowtime(int $sessionId, int $showtimeId): ?array`, `lockByPublicCode(string $code): ?array`, `lockDueActive(int $showtimeId, string $now): list<array>`, `markStatus(int $id, string $from, string $to): int`, `findCurrent(int $sessionId, int $showtimeId, string $now): ?array`.
  - `ShowtimeSeat`: `lockSeats(int $showtimeId, array $seatIds): list<array>` (`FOR UPDATE`, `ORDER BY seat_id`), `lockByHold(int $holdId): list<array>`, `assignHeld(int $showtimeId, array $seatIds, int $holdId, string $expiresAt): int`, `releaseHeld(int $showtimeId, array $seatIds, int $holdId): int`, `seatIdsOfHold(int $holdId): list<int>`.

- [ ] **Step 1: Viết test (MySQL thật, fixture suất `open` có inventory, protocol ownership):**
  - `testCreateHoldsAllSeatsAtomically`: 2 ghế available ⇒ hold `active`, cả 2 ghế `held` cùng `hold_id`, `expires_at` = now + 300s (±1s so `UTC_TIMESTAMP`), `hard_expires_at` = created + 900s, `publicCode` khớp `/\A[0-9a-f]{48}\z/`.
  - `testCreateRejectsWhenAnySeatTaken`: 1 ghế `sold` trong tập ⇒ `SEATS_UNAVAILABLE` với `seat_ids` = [ghế đó]; 0 hold mới, ghế còn lại vẫn `available`.
  - `testCreateValidatesSeatSet` (data provider): rỗng, trùng id, 9 ghế, id không thuộc suất, id ≤ 0 ⇒ `INVALID_SEATS`, 0 hàng mới (H03).
  - `testCreateRejectsShowtimeNotOnSale` (provider: draft, cancelled, chưa mở bán, đã đóng bán, đã bắt đầu) ⇒ `SHOWTIME_NOT_ON_SALE`.
  - `testExpiryCappedBySalesClose`: `sales_close_at` = now + 120s ⇒ `expiresAt` = `hardExpiresAt` = sales_close.
  - `testCreateSameSetReturnsExistingWithoutExtending`: tạo, rồi tạo lại cùng tập ⇒ `outcome='existing'`, cùng `publicCode`, `expiresAt` không đổi.
  - `testCreateDifferentSetWhileActiveIsRejected` ⇒ `ACTIVE_HOLD_EXISTS`.
  - `testCreateReclaimsExpiredHoldsUnderMutex` (H05): hold của session khác đã quá hạn giữ ghế A1 (UPDATE `expires_at` lùi) ⇒ create A1 thành công; hold cũ `expired`.
  - `testBlockedSeatIsUnavailable`.
- [ ] **Step 2: Chạy, kỳ vọng FAIL** (class chưa có).
- [ ] **Step 3: Implement.** Trình tự trong `create`: kiểm tập ghế (sort, dedupe-check, 1..8, số nguyên dương) trước khi mở transaction → begin (ném `CALLER_TRANSACTION` nếu caller đang có transaction) → khóa showtime → đọc `UTC_TIMESTAMP(6)` → kiểm bán → `HoldExpiry::expireDue` → khóa hold active của session/suất (cùng tập ⇒ trả `existing`; khác ⇒ `ACTIVE_HOLD_EXISTS`) → `lockSeats` (thiếu hàng ⇒ `INVALID_SEATS`; không `available` ⇒ `SEATS_UNAVAILABLE`) → insert hold → `assignHeld` (rowCount phải = số ghế) → commit (pattern phân loại lỗi commit/rollback của `ShowtimeCanceller`).
- [ ] **Step 4: Chạy test, kỳ vọng PASS.**
- [ ] **Step 5: Commit** `feat(hold): create seat holds atomically with in-transaction expiry`

### Task 3: HoldService::replace, release, current

**Files:**
- Modify: `app/Services/HoldService.php`
- Test: `tests/Integration/Hold/HoldServiceTest.php`

**Interfaces:**
- Consumes: Task 2.
- Produces:
  - `replace(int $sessionId, string $publicCode, array $seatIds): array` (HoldView, `outcome:'replaced'|'unchanged'`).
  - `release(int $sessionId, string $publicCode): array{publicCode:string, status:'released'}`.
  - `current(int $sessionId, int $showtimeId): ?array` (HoldView hoặc null; chỉ đọc, hold quá hạn ⇒ null).

- [ ] **Step 1: Viết test:**
  - `testReplaceSwapsSetAtomicallyWithoutExtending`: A1+A2 → A1+A3 ⇒ A2 `available`, A3 `held`, `expiresAt`/`hardExpiresAt` không đổi.
  - `testReplaceKeepsOldSetWhenNewSeatTaken` (H09): A3 của session khác ⇒ `SEATS_UNAVAILABLE` [A3]; A1+A2 vẫn của hold, B không đổi.
  - `testReplaceSameSetIsUnchanged`.
  - `testReplaceOnExpiredHoldReturnsExpiredAndFreesSeats` ⇒ `HOLD_EXPIRED`; hold `expired`, ghế `available`.
  - `testReplaceOrReleaseOtherSessionsHoldIsNotFound` (H08) ⇒ `HOLD_NOT_FOUND`, ghế không đổi.
  - `testReleaseFreesOnlyThisHoldsSeats`; `testReleaseTwiceIsIdempotent` (lần 2 vẫn `released`, không lỗi); `testReleaseExpiredHoldReportsExpired` ⇒ `HOLD_EXPIRED`.
  - `testReplaceRejectsEmptySet` ⇒ `INVALID_SEATS` (tập rỗng dùng release).
  - `testCurrentReturnsNullAfterExpiryWithoutWriting`.
- [ ] **Step 2: Chạy, kỳ vọng FAIL.**
- [ ] **Step 3: Implement.** `replace`: khóa showtime → now → expireDue → `lockByPublicCode` (không thấy hoặc khác session ⇒ `HOLD_NOT_FOUND`; `expired` ⇒ `HOLD_EXPIRED`; khác `active` ⇒ `HOLD_NOT_ACTIVE`) → khóa hợp tập cũ ∪ mới theo `seat_id` một lần → mọi ghế mới phải `available` hoặc `held` bởi chính hold → `releaseHeld` ghế bỏ + `assignHeld` ghế thêm với **expires_at cũ** → commit. Không kiểm "đang bán" ở release (bỏ giữ luôn được phép).
- [ ] **Step 4: Chạy test, kỳ vọng PASS.**
- [ ] **Step 5: Commit** `feat(hold): replace and release holds without extending expiry`

### Task 4: Race test nhiều connection

**Files:**
- Create: `tests/Support/hold_worker.php` (theo `tests/Support/showtime_publish_worker.php`: barrier file, password từ env, kết quả JSON)
- Test: `tests/Integration/Hold/HoldServiceRaceTest.php`

**Interfaces:**
- Consumes: `HoldService::create/replace` (Task 2–3). Worker argv: `<dsn> <user> <op:create|replace> <session_id> <showtime_id> <seat_ids_csv> <public_code|-> <barrier> <ready> <result>`.

- [ ] **Step 1: Viết test:**
  - `testTwentySessionsRaceForOneSeat` (H01): 20 worker, 20 session khác nhau, cùng ghế ⇒ đúng 1 `created`, 19 `SEATS_UNAVAILABLE`; đọc DB: 1 hold active, ghế `held` đúng hold đó.
  - `testOverlappingSetsOneWinsCompletely` (H02): A {A1,A2} vs B {A2,A3} ⇒ một bên thắng toàn bộ; bên thua 0 ghế; không ghế nào `held` bởi hold không tồn tại.
  - `testConcurrentReplacesSerialize` (H10): hai `replace` cùng hold khác tập ⇒ trạng thái cuối bằng đúng một trong hai tập, `expires_at` không đổi.
- [ ] **Step 2: Chạy** — các test này kiểm code đã có; nếu PASS ngay, đảo tạm thứ tự khóa (khóa ghế trước showtime) trong `create` để thấy test bắt được, rồi khôi phục; ghi output cả hai lần vào HANDOFF.
- [ ] **Step 3: Commit** `test(hold): prove hold allocation under concurrent connections`

### Task 5: Dọn hold hết hạn bằng CLI

**Files:**
- Create: `bin/expire-holds.php`
- Modify: `app/Models/SeatHold.php` (`findShowtimesWithDueHolds(string $now, int $limit): list<int>`)
- Test: `tests/Integration/Hold/ExpireHoldsCliTest.php`

**Interfaces:**
- Consumes: `HoldExpiry::expireDue` (Task 2).
- Produces: CLI `php bin/expire-holds.php [--limit=N]` (mặc định 100 suất/lần) — in `expired_holds=<n> showtimes=<m>`, exit 0; lỗi DB exit 1. Mỗi suất một transaction riêng: khóa showtime → now → expireDue → commit.

- [ ] **Step 1: Viết test:** `testCliExpiresDueHoldsAndIsIdempotent` (H07): 2 hold quá hạn + 1 còn hạn ⇒ lần 1 `expired_holds=2`, lần 2 `expired_holds=0`; hold còn hạn giữ nguyên. `testStaleExpiryDoesNotFreeSeatOfNewHold` (H06): hold A quá hạn, request của B đã thu hồi và giữ lại ghế đó, rồi chạy CLI ⇒ ghế vẫn `held` bởi B, hold B `active`. Chạy CLI bằng `proc_open` với env verify.
- [ ] **Step 2: FAIL → implement → PASS.**
- [ ] **Step 3: Commit** `feat(hold): add CLI to expire due holds`

### Task 6: API giữ ghế + session + CSRF + rate limit

**Files:**
- Create: `app/Controllers/HoldController.php`
- Modify: `routes/web.php` (factory, before-hook nhánh `/api/holds`, 4 route), `config/app.php` (`rate_limit.hold`), `app/Services/RateLimitService.php` (bỏ qua scope thiếu `per_<scope>` trong config nếu hiện chưa)
- Test: `tests/Integration/Hold/HoldApiTest.php`

**Interfaces:**
- Consumes: `HoldService` (Task 2–3), `AppContext::loadSession/refreshSession/createGuestSession/csrf`, `RateLimitMiddleware::handle($request, 'hold', $sessionRow)`.
- Produces (JSON `application/json; charset=utf-8`, thời gian RFC 3339 `…Z` microsecond như API admin):
  - `GET /api/holds/current?showtime_id=N[&start=1]` ⇒ 200 `{ok:true, csrf_token:string|null, server_now, hold: HoldJson|null}`; không session và không `start` ⇒ `csrf_token:null`, không Set-Cookie; `start=1` ⇒ tạo guest + Set-Cookie.
  - `POST /api/holds` (`showtime_id`, `seat_ids[]`) ⇒ 201 (`created`) / 200 (`existing`) `{ok:true, outcome, hold: HoldJson, server_now}`.
  - `POST /api/holds/replace` (`code`, `seat_ids[]`) ⇒ 200.
  - `POST /api/holds/release` (`code`) ⇒ 200 `{ok:true, status:'released'}`.
  - `HoldJson` = `{code, showtime_id, seat_ids:list<int>, status, expires_at, hard_expires_at}`.
  - Lỗi: không session ⇒ 401 `no_session`; CSRF sai ⇒ 403 `invalid_csrf`; input sai ⇒ 422 `invalid_request`; `INVALID_SEATS` ⇒ 422 `invalid_seats`; `SHOWTIME_NOT_ON_SALE` ⇒ 409 `showtime_not_on_sale`; `SEATS_UNAVAILABLE` ⇒ 409 `seats_unavailable` + `seat_ids`; `ACTIVE_HOLD_EXISTS` ⇒ 409 `active_hold_exists` + `hold`; `HOLD_NOT_FOUND` ⇒ 404 `hold_not_found`; `HOLD_EXPIRED` ⇒ 410 `hold_expired`; `HOLD_NOT_ACTIVE` ⇒ 409 `hold_not_active`; rate limit ⇒ 429; `COMMIT_OUTCOME_UNKNOWN` ⇒ 503 `commit_outcome_unknown`; khác ⇒ 503 `service_unavailable`.

- [ ] **Step 1: Viết test (qua `routes/web.php` thật):**
  - `testCurrentWithoutSessionDoesNotCreateOne` (đếm `user_sessions` trước/sau, không Set-Cookie); `testCurrentStartCreatesGuestAndToken`.
  - `testCreateWithoutCsrfIsForbidden` (A03) và `testCreateWithoutSessionIsUnauthorized` — 0 hold mới.
  - `testCreateReplaceReleaseRoundTrip` — mã HTTP và JSON đúng hợp đồng; không có khóa `hold_id`/`session_id` trong body.
  - `testErrorMapping` (provider theo bảng trên, mỗi reason một ca).
  - `testHoldSurvivesLoginRotation` (A01): guest giữ ghế → `POST /login` → `current` bằng cookie mới thấy cùng hold; cookie cũ ⇒ `csrf_token:null`, `hold:null`.
  - `testCreateIsRateLimitedPerSession`: request thứ 21 trong cửa sổ ⇒ 429, không tạo hold.
  - `testSeatPagesStayPublic`: `GET /showtimes/seats` và `GET /api/showtime-seats` vẫn 0 query `user_sessions` (giữ test cũ xanh).
- [ ] **Step 2: Chạy, kỳ vọng FAIL.**
- [ ] **Step 3: Implement.** Before-hook: path `/api/holds` hoặc tiền tố `/api/holds/` ⇒ load → refresh; POST cần session (401) + CSRF qua header `X-CSRF-Token` (403); `POST /api/holds` thêm rate limit `hold`. `seat_ids[]` parse như `integer()` của `AdminShowtimeController` (chuỗi canonical, ≤ PHP_INT_MAX, mảng ≤ 8 phần tử trước khi gọi service).
- [ ] **Step 4: PASS**; chạy lại `tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php` và `tests/Integration/Auth` không đỏ.
- [ ] **Step 5: Commit** `feat(hold): expose hold API with session, CSRF and rate limit`

### Task 7: Bảng ghế công khai hiểu hold đã hết hạn

**Files:**
- Modify: `app/Models/ShowtimeSeat.php::findByShowtime`, `app/Controllers/ShowtimeController.php` (nếu cần nhận `server_now`)
- Test: `tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php`

**Interfaces:**
- Produces: `findByShowtime` trả thêm `effective_status` = `available` khi `status IN ('held','pending_payment') AND expires_at <= UTC_TIMESTAMP(6)`, ngược lại = `status`; controller dùng `effective_status` cho `status`/`selectable`. API thêm `server_now`.

- [ ] **Step 1: Viết test** `testExpiredHeldSeatShowsAvailableWithoutMutation`: ghế `held` quá hạn ⇒ JSON `status:'available'`, `selectable:true`; DB vẫn `held` (GET không ghi). `testActiveHeldSeatStaysLocked`.
- [ ] **Step 2: FAIL → implement → PASS**; chạy lại `tests/Unit/Controllers/ShowtimeControllerTest.php` (SQLite: biểu thức thời gian phải chạy được hoặc truyền `now` từ controller — chọn truyền `$now` đọc 1 lần từ DB để cả hai engine dùng chung).
- [ ] **Step 3: Commit** `feat(seats): treat expired holds as available in public seat map`

### Task 8: UI giữ ghế trong sơ đồ

**Files:**
- Modify: `public/assets/js/seat-map.js`, `public/assets/css/seat-map.css`, `app/Views/showtimes/seats.php`, `ShowtimeController::seatsPage` (thêm `data-hold-api`)
- Test: jsdom harness `storage/logs/jsdom/seat-hold.harness.mjs` (gitignored) + mở rộng PHPUnit view nếu đổi markup.

**Interfaces:**
- Consumes: API Task 6, `server_now` Task 7.

- [ ] **Step 1: Viết harness (fetch giả):** chưa có hold ⇒ bấm "Giữ ghế" gọi `current?start=1` rồi `POST /api/holds` với header CSRF; 201 ⇒ ghế hiện "Bạn đang giữ", đếm ngược = `expires_at − server_now` (đặt đồng hồ máy lệch 10 phút vẫn đúng); đổi lựa chọn khi đang giữ ⇒ `replace`; "Bỏ giữ" ⇒ `release`; 409 `seats_unavailable` ⇒ báo tên ghế bận, tải lại sơ đồ, giữ nguyên hold cũ; 410 ⇒ báo hết hạn, xóa trạng thái giữ, tải lại; hết giờ đếm ⇒ tải lại `current` (không tự gửi lại); mất mạng/503 `commit_outcome_unknown` ⇒ khóa nút, gợi ý tải lại; một request ghi mỗi lần; khi tải trang có hold sẵn (`current`) ⇒ hiện lại hold. Chỉ báo "đang giữ" sau phản hồi thành công.
- [ ] **Step 2: Chạy harness, kỳ vọng FAIL.**
- [ ] **Step 3: Implement** (vanilla `fetch`, `textContent`, không `hidden` trên phần tử có class `d-*`; nút là `<button>`, trạng thái qua `aria-live`).
- [ ] **Step 4: Harness PASS**; PHPUnit `tests/Integration/Showtime` + `tests/Unit/Controllers` xanh.
- [ ] **Step 5: Commit** `feat(seats): hold, change and release seats from the seat map`

### Task 9: Kiểm tra trình duyệt, tài liệu, đóng Task 4.3

**Files:** `TASKS.md`, `HANDOFF.md`, `docs/architecture.md` (D2 đã chốt — đã ghi khi duyệt plan)

- [ ] **Step 1:** Áp migration 007 lên DB dev (cần duyệt) hoặc dùng container tạm trên verify DB như Phiên 45.
- [ ] **Step 2:** Người dùng kiểm tra: hai trình duyệt (thường + ẩn danh) tranh một ghế ⇒ một bên báo bận; giữ → đổi → bỏ giữ; để hết 5 phút ⇒ ghế về trống; giữ khi chưa login rồi login ⇒ hold còn; mobile/bàn phím.
- [ ] **Step 3:** Regression: `tests/Integration/Hold`, `tests/Integration/Showtime`, `tests/Integration/Auth`, `tests/Integration/Admin`, `tests/Unit`.
- [ ] **Step 4:** Cập nhật TASKS (4.3 ✅ nếu đạt), HANDOFF; commit `docs: close Task 4.3 seat holds`.
