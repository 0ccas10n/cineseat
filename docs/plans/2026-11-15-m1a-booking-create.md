# M1a — Tạo đơn chờ thanh toán từ hold (TASKS 8.1 + phần 8.4) Implementation Plan

> **Cho agent thực thi:** vertical slice TDD (skill `tdd`): một test đỏ → code tối thiểu → xanh → slice kế. Writer duy nhất là Sol (ngoài phiên Opus); Opus review từng bước và chạy runtime đã được người dùng duyệt **trong lượt**; Codex review read-only cuối batch. Docker/DB/PHPUnit/Git mỗi lần cần duyệt riêng (`AGENTS.md` 6.2). Không stage/commit khi chưa được duyệt.

**Goal:** Khách đã đăng nhập đang giữ ghế gọi `POST /api/bookings` ⇒ có đơn `pending_payment` từ đúng các ghế của hold (giá đọc dưới khóa), đọc lại/hủy được đơn của mình; đơn quá hạn tự trả ghế — trong mọi request trên suất và qua job scheduler `expire-bookings`.

**Architecture:** `BookingService` sở hữu transaction như `HoldService`: khóa `showtimes` (mutex suất) → `UTC_TIMESTAMP(6)` → thu hồi hạn (`HoldExpiry` rồi `BookingExpiry`) → khóa hold → khóa ghế (`seat_id` ASC) → ghi. `BookingExpiry` cùng khuôn `HoldExpiry`, được gọi từ `HoldService`, `BookingService` và CLI `bin/expire-bookings.php` (job scheduler F1d). API JSON qua `routes/web.php`, guard session/CSRF ở before-hook `/api/bookings`.

**Tech Stack:** PHP 8.4 MVC thuần, PDO MySQL 8.4 InnoDB, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (DB `cinema_booking_test`).

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục 6 M1 + Global Constraints + Review Focus 2; `TASKS.md` 8.1, 8.4; `docs/database-design.md` mục 3, 6, C, F; `docs/requirements.md` mục 7 (Q4, Q10). Tham khảo (không phải spec): `docs/plans/2026-11-04-m1-booking-pending-payment.md` (plan nháp MVP nhỏ, dùng lại thuật toán và slice còn đúng).

**Bản:** r2 (15/11/2026) — sửa thứ tự cleanup D10 theo FK migration 003:145 (Sol phát hiện trước khi ghi).
**r3 (15/11/2026):** Task 4 — "DB không đổi" qua HTTP = `databaseState()` sau khi chuẩn hóa `expires_at`/`updated_at` của đúng session gửi request (before-hook refresh session hợp lệ); mọi cột/bảng khác phải nguyên (Sol phát hiện trước khi ghi).

**Nền:** branch mới `feature/m1a-booking-create` tách từ `main` = `fd8f93ab2ca1370080b722a8868be34956c310f4` (F1d C2). Không migration (schema `bookings`/`booking_items` có từ 003).

## Global Constraints

- D2: thanh toán tối đa 10 phút; `bookings.expires_at = min(DB now + 600 s, hold.hard_expires_at, showtimes.sales_close_at)`; thời điểm quyết định = `UTC_TIMESTAMP(6)` đọc **sau** khi khóa suất; bằng hạn = hết hạn (`expires_at <= now`).
- Thứ tự khóa: `showtimes` → `seat_holds` → `bookings` → `showtime_seats` (`seat_id` ASC). Không khóa ghế trước suất.
- Giá, tổng, số ghế chỉ lấy từ `showtime_seats` dưới khóa; không đọc giá/tổng/owner từ request (B02).
- Không DELETE booking/ghế; đổi trạng thái bằng UPDATE có điều kiện trạng thái cũ, `version = version + 1`.
- Đơn/hold của người khác, mã sai dạng, không tồn tại ⇒ 404 như nhau (A04).
- Commit không xác nhận sau khi đã ghi ⇒ 503 `commit_outcome_unknown`, không retry (pattern `HoldService::transaction`).
- `bookings.public_code` = `bin2hex(random_bytes(24))` (48 hex thường), như hold. Response không chứa id nội bộ.
- Thời gian trong JSON: `YYYY-MM-DDTHH:MM:SS.uuuuuuZ` (như `HoldController::rfc3339`).
- Comment tiếng Việt, tên tiếng Anh, PSR-12, không dependency mới, LF.

## Quyết định cần người dùng duyệt

| # | Quyết định | Lý do |
|---|---|---|
| D1 | **8.1 chỉ cho user đã đăng nhập**; session guest gọi API booking ⇒ 401 `login_required`. Guest checkout (Q4) + form liên hệ vào **8.2**. Ghi `shortcut:` trong `BookingController`. | `bookings.customer_name/email` NOT NULL; guest chưa có form liên hệ cho tới 8.2. |
| D2 | Chữ ký 8.1 tối thiểu: `createFromHold(int $sessionId, int $userId, string $holdCode)`. 8.2 nới thành chữ ký roadmap (`?int $userId, array $contact, array $concessions, ?IdempotencyClaim $claim`). | YAGNI; 8.2 có test riêng cho phần mở rộng. |
| D3 | `BookingExpiry` theo khuôn `HoldExpiry`: `Database` ở constructor, `expireDue(int $showtimeId, string $now): int` (roadmap ghi `(PDO $tx, int $showtimeId)`). | Cùng pattern, cùng `$now` với `HoldExpiry` trong một transaction. |
| D4 | Thu hồi đơn quá hạn ở 3 nơi: `HoldService::expireDue()` (mọi thao tác hold), `BookingService` (create/cancel), CLI `bin/expire-bookings.php` đăng ký job `expire-bookings` **sau** `expire-holds` trong `config/scheduler.php`. | Roadmap Q10 + Review Focus: ghế của đơn bỏ dở không được kẹt. |
| D5 | Hold `consumed` (B01): luôn trả `existing` = booking của hold đó (đúng session + user), **kèm trạng thái hiện tại** (kể cả `cancelled`/`expired`); không bao giờ tạo đơn thứ hai từ một hold. | `uq_bookings_hold_id`; client double-click thấy cùng đơn. |
| D6 | Hủy: `pending_payment` ⇒ `cancelled`; đã `cancelled` ⇒ 200 `already_closed` (không ghi); `expired` (kể cả vừa thu hồi trong cùng tx) ⇒ 410 `booking_expired`; `confirmed` ⇒ 409 `booking_not_cancellable` (chỉ xảy ra từ M2). Hold giữ `consumed`. | Roadmap: `cancelled` / `already_closed` + 410. |
| D7 | B02: body `POST /api/bookings` có bất kỳ khóa nào trong `price_vnd, unit_price_vnd, total_vnd, subtotal_vnd, discount_vnd, seat_ids, quantity, user_id, session_id, status, expires_at` ⇒ 400 `forbidden_field` + `field` (khóa đầu tiên theo đúng thứ tự danh sách này); không chạm DB. | Roadmap: "400 nếu body có price/total/quantity". |
| D8 | Có `GET /api/bookings/current?code=` ngay ở 8.1 (chỉ đọc; `pending_payment` đã quá hạn báo `expired` mà không ghi). `concessions` luôn `[]` cho tới 8.2. | Roadmap M1 HTTP; là seam A04 cho đọc và cho UI 8.3. |
| D9 | Không `Idempotency-Key`, không rate limit riêng cho `/api/bookings` ở 8.1. | Idempotency là phạm vi 8.2; mỗi đơn cần một hold, tạo hold đã rate limit. |
| D10 | Fixture dùng chung `HoldFixtureTrait`: thêm `bookings`, `booking_items` vào baseline và cleanup theo thứ tự `booking_items` → `showtime_seats` → `bookings` → `seat_holds` (r2, theo Sol). | FK `booking_items → showtime_seats` (RESTRICT), `showtime_seats.booking_id → bookings`, `bookings.hold_id → seat_holds`; mọi test Hold phải chạy lại (regression). |

## Review Focus

1. **Đơn quá hạn chưa ai dọn** — người khác giữ đúng ghế đó phải thành công ngay (không 409), đơn cũ `expired`. Test: `testExpiredPendingBookingSeatsCanBeHeldAgain` (Task 2).
2. **Thu hồi lặp sau khi ghế đã sang chủ mới** — chạy lại expiry không được thả ghế của hold mới. Test: `testStaleExpiryDoesNotFreeNewOwnerSeats` (Task 2).
3. **Double click / hai tab "Đặt vé"** — đúng một booking, request sau trả lại chính đơn đó. Test: `testSecondCreateFromSameHoldReturnsSameBooking` (Task 1), `testConcurrentCreateFromSameHoldMakesOneBooking` (Task 5, 2 connection).
4. **Hold hết hạn đúng lúc bấm** — 410, ghế trả, không có booking/items dở dang. Test: `testExpiredHoldCreatesNothing` (Task 1).
5. **Đổi mã đơn sang của người khác** — 404 cho đọc và hủy, không lộ ghế/tiền. Test: `testOtherUsersBookingIsNotFound` (Task 3), `testForeignBookingIsNotFoundOverHttp` (Task 4).

---

## Manifest (C1 = 20 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Models/Booking.php` | A | 1–3 |
| 2 | `app/Models/BookingItem.php` | A | 1 |
| 3 | `app/Services/BookingException.php` | A | 1 |
| 4 | `app/Services/BookingService.php` | A | 1–3 |
| 5 | `app/Services/BookingExpiry.php` | A | 2 |
| 6 | `app/Controllers/BookingController.php` | A | 4 |
| 7 | `bin/expire-bookings.php` | A | 6 |
| 8 | `tests/Integration/Booking/BookingFixtureTrait.php` | A | 1 |
| 9 | `tests/Integration/Booking/BookingModelTest.php` | A | 1 |
| 10 | `tests/Integration/Booking/BookingServiceTest.php` | A | 1–3 |
| 11 | `tests/Integration/Booking/BookingApiTest.php` | A | 4 |
| 12 | `tests/Integration/Booking/BookingRaceTest.php` | A | 5 |
| 13 | `tests/Support/booking_worker.php` | A | 5 |
| 14 | `tests/Integration/Booking/ExpireBookingsCliTest.php` | A | 6 |
| 15 | `app/Models/ShowtimeSeat.php` | M | 1–2 |
| 16 | `app/Services/HoldService.php` | M | 2 |
| 17 | `routes/web.php` | M | 4 |
| 18 | `config/scheduler.php` | M | 6 |
| 19 | `tests/Integration/Hold/HoldFixtureTrait.php` | M | 1 |
| 20 | `tests/Integration/Hold/SchedulerCliTest.php` | M | 6 |
| — | `docs/plans/2026-11-15-m1a-booking-create.md` | A | plan |

Ngoài manifest ⇒ dừng, hỏi Opus. Không sửa migration, `docs/database-design.md`, UI (8.3).

---

### Task 1: Tạo đơn từ hold (service + Model + fixture)

**Files:** Create 1, 2, 3, 4 (phần create), 8, 9, 10 (phần create); Modify 15 (2 method), 19.

**Interfaces (Produces):**
- `BookingException` — khuôn `HoldException` (`of(string $reason, string $message, array $context = [], ?Throwable $previous = null, ?Throwable $graftedFrom = null)`, `reason()`, `context()`, `isClientError()`). Lý do: `HOLD_NOT_FOUND`, `HOLD_EXPIRED`, `HOLD_NOT_ACTIVE`, `SHOWTIME_NOT_ON_SALE`, `LOGIN_REQUIRED`, `BOOKING_NOT_FOUND`, `BOOKING_EXPIRED`, `BOOKING_NOT_CANCELLABLE`, `INCONSISTENT_STATE`, `CALLER_TRANSACTION`, `COMMIT_OUTCOME_UNKNOWN`, `TRANSACTION_CLOSE_FAILED`, `ROLLBACK_FAILED`. `isClientError()` = 8 lý do đầu.
- `BookingService` hằng: `PAYMENT_SECONDS = 600`, `CREATED = 'created'`, `EXISTING = 'existing'`, `CANCELLED = 'cancelled'`, `ALREADY_CLOSED = 'already_closed'`.
- View dùng chung (Task 1–4): `array{code:string, status:string, expiresAt:string, subtotalVnd:int, discountVnd:int, totalVnd:int, items:list<array{seatCode:string, seatType:string, priceVnd:int}>, serverNow:string}` (thời gian dạng DB `Y-m-d H:i:s.u` UTC; items theo `seat_id` ASC).
- `BookingService::createFromHold(int $sessionId, int $userId, string $holdCode): array` = view + `outcome` (`created`|`existing`).
- `Booking` (Model): `insertPending(array{publicCode:string, userId:int, sessionId:int, showtimeId:int, holdId:int, customerName:string, customerEmail:string, customerPhone:?string, subtotalVnd:int, expiresAt:string, now:string}): int` (`discount_vnd = 0`, `total_vnd = subtotal_vnd`, `status = 'pending_payment'`, `created_at = updated_at = now`); `lockByHoldId(int $holdId): ?array`; `findByPublicCode(string $code): ?array`; `lockByPublicCode(string $code): ?array` (`FOR UPDATE`).
- `BookingItem` (Model): `insertMany(int $bookingId, int $showtimeId, list<array{seat_id:int, seat_code:string, seat_type:string, price_vnd:int}> $rows, string $now): int` — MỘT INSERT nhiều VALUES, `unit_price_vnd = final_price_vnd = price_vnd`, `discount_vnd = 0`; `findByBooking(int $bookingId): list<array{seatCode:string, seatType:string, priceVnd:int}>` (`seat_id` ASC).
- `ShowtimeSeat`: `lockHeldDetailsByHold(int $showtimeId, int $holdId): list<array{seat_id:int, seat_code:string, seat_type:string, price_vnd:int}>` (`status='held' AND hold_id=?`, `ORDER BY seat_id`, `FOR UPDATE`; cột snapshot `seat_code_snapshot`, `seat_type_snapshot`); `markPendingPayment(int $showtimeId, list<int> $seatIds, int $holdId, int $bookingId, string $expiresAt, string $now): int` (`held` của đúng hold → `pending_payment`, giữ `hold_id`, set `booking_id`, `expires_at`).

**Thuật toán `createFromHold`** (thứ tự không suy ra được từ chữ ký):
1. `$sessionId`, `$userId` dương (sai ⇒ `InvalidArgumentException`). `$holdCode` khớp `/\A[0-9a-f]{48}\z/D` và hold đọc không khóa có `session_id = $sessionId`, khác ⇒ `HOLD_NOT_FOUND` (lấy `showtime_id`).
2. `User::findById($userId)` (không khóa); null ⇒ `LOGIN_REQUIRED`. Snapshot `full_name`, `email`, `phone`.
3. Transaction READ COMMITTED (khuôn `HoldService::transaction`; trả exception ⇒ commit phần thu hồi rồi ném). Khóa suất; `now` = DB now; điều kiện đang bán **giống** `HoldService::lockOnSaleShowtime` (sai ⇒ `SHOWTIME_NOT_ON_SALE`). `HoldExpiry::expireDue` rồi `BookingExpiry::expireDue` cùng `$now` (Task 2 nối; ở Task 1 chỉ `HoldExpiry`).
4. `SeatHold::lockByPublicCode`; kiểm lại session + suất (⇒ `HOLD_NOT_FOUND`). Theo `status`: `consumed` ⇒ `Booking::lockByHoldId`, có và `session_id`, `user_id` khớp ⇒ trả `existing` (view của đơn đó, không ghi), không có ⇒ `INCONSISTENT_STATE`, có nhưng khác owner ⇒ `HOLD_NOT_FOUND`; `expired` ⇒ trả exception `HOLD_EXPIRED`; `released` ⇒ `HOLD_NOT_ACTIVE`; `active` ⇒ tiếp.
5. `lockHeldDetailsByHold`; rỗng ⇒ `INCONSISTENT_STATE`. `subtotal = Σ price_vnd`; `expiresAt = min(now + 600 s, hold.hard_expires_at, showtime.sales_close_at)` (so chuỗi DATETIME(6)).
6. Ghi: `insertPending` → `insertMany` (= số ghế) → `markPendingPayment` (= số ghế) → `SeatHold::markStatus($holdId, 'active', 'consumed', $now)` (= 1); lệch ⇒ `INCONSISTENT_STATE` (rollback).
7. Commit; lỗi commit sau khi ghi ⇒ `COMMIT_OUTCOME_UNKNOWN`.

**Fixture:** `HoldFixtureTrait` — `BASELINE_TABLES` thêm `'bookings' => 'id'`, `'booking_items' => 'id'`; `deleteOwned()` xóa theo `showtime_id`: `booking_items` **trước** `showtime_seats`, `bookings` **sau** `showtime_seats` và **trước** `seat_holds` (r2). `BookingFixtureTrait` (`use HoldFixtureTrait`): `makeCustomer(): array{userId:int, sessionId:int}` (seed user `holdtest-…@example.com` phone `0900000000`, session có `user_id`, cả hai tracked), `holdFor(int $sessionId, int $showtimeId, list<int> $seatIds): string` (qua `HoldService::create`, trả `publicCode`), `bookingByCode(string $code): array`, `itemsOf(int $bookingId): list<array>`, `forceBookingExpired(string $code): void` (lùi `bookings.expires_at` + `showtime_seats.expires_at` của đơn về DB now − 1 s).

- [ ] **Step 1 (đỏ): `BookingModelTest`** (trong transaction, rollback ở tearDown):
  - `testInsertPendingAndItemsRoundTrip` — `insertPending` + `insertMany` 2 ghế ⇒ `findByBooking` trả đúng `seatCode`/`priceVnd`; dòng `bookings`: `status='pending_payment'`, `discount_vnd=0`, `total_vnd=subtotal_vnd`, `currency='VND'`, `version=1`.
  - `testHoldIdIsUniqueAcrossBookings` — booking thứ hai cùng `hold_id` ⇒ `PDOException` SQLSTATE `23000`, message chứa `uq_bookings_hold_id`.
  - `testTotalMustEqualSubtotalMinusDiscount` — INSERT thô `total_vnd ≠ subtotal_vnd − discount_vnd` ⇒ `PDOException`, message chứa `ck_bookings_total_eq_subtotal_minus_discount`.
  - `testBookingItemFinalPriceCheck` — INSERT thô `final_price_vnd ≠ unit − discount` ⇒ message chứa `ck_booking_items_final_eq_unit_minus_discount`.
- [ ] **Step 2:** chạy (runtime được duyệt) ⇒ đỏ vì class chưa có. **Step 3:** viết Model. **Step 4:** xanh.
- [ ] **Step 5 (đỏ): `BookingServiceTest`** (giá ghế: `seats[0]` 75000, `seats[1]` cập nhật 120000 trong test):
  - `testCreatesPendingBookingFromActiveHold` — hold 2 ghế ⇒ `outcome='created'`, `status='pending_payment'`, `totalVnd=195000`, `items` 2 dòng đúng thứ tự; DB: 1 booking (`user_id`, `session_id`, `hold_id`, `customer_name/email/phone` = user, `subtotal_vnd=195000`), 2 `booking_items`, 2 ghế `pending_payment` cùng `booking_id` và `expires_at` = booking, hold `consumed`; `booking.expires_at` = DB now (đọc trong test trước khi gọi) + 600 s, sai số ≤ 5 s.
  - `testExpiresAtIsCapped` (DataProvider `hard`, `sales_close`) — trước khi tạo, UPDATE `seat_holds.hard_expires_at` (giữ `expires_at <= hard`) hoặc `showtimes.sales_close_at` về DB now + 120 s ⇒ `expires_at` đúng bằng giá trị đó.
  - `testSecondCreateFromSameHoldReturnsSameBooking` — lần 2 ⇒ `existing`, cùng `code`; đúng 1 booking, 2 items.
  - `testExpiredHoldCreatesNothing` — `forceExpired(hold)` ⇒ `BookingException` `HOLD_EXPIRED`; 0 booking; ghế `available`; hold `expired` (đã commit thu hồi).
  - `testReleasedHoldIsNotActive` — `HoldService::release` rồi tạo ⇒ `HOLD_NOT_ACTIVE`; không đổi DB.
  - `testForeignOrMalformedHoldIsNotFound` — hold của session khác, mã `'zz'`, mã 48 hex không tồn tại ⇒ `HOLD_NOT_FOUND`; DB không đổi (so `databaseState()`).
  - `testShowtimeNotOnSaleCreatesNothing` — UPDATE `sales_close_at` về DB now − 1 s sau khi có hold ⇒ `SHOWTIME_NOT_ON_SALE`; không booking.
- [ ] **Step 6:** chạy ⇒ đỏ đúng lý do. **Step 7:** viết `BookingException`, `createFromHold`, 2 method `ShowtimeSeat`, fixture. **Step 8:** xanh + regression `tests/Integration/Hold/` (fixture đã đổi).

### Task 2: Thu hồi đơn quá hạn

**Files:** Create 5; Modify 1 (2 method), 15 (2 method), 16, 4 (nối expiry), 10 (slice).

**Interfaces:**
- `BookingExpiry::__construct(Database $database)`; `expireDue(int $showtimeId, string $now): int` — ngoài transaction ⇒ `LogicException`; mỗi đơn từ `Booking::lockDuePending($showtimeId, $now)` (`status='pending_payment' AND expires_at <= ?`, `ORDER BY id`, `FOR UPDATE`): `ShowtimeSeat::lockByBooking` → `releasePending` (= số ghế) → `Booking::markStatus($id, 'pending_payment', 'expired', $now)` (= 1); lệch ⇒ `BookingException` `INCONSISTENT_STATE`. Trả số đơn đã expire. Hold giữ `consumed`.
- `Booking::lockDuePending(int $showtimeId, string $now): list<array{id:int}>`; `Booking::markStatus(int $id, string $from, string $to, string $now): int` (`version + 1`, `updated_at`).
- `ShowtimeSeat::lockByBooking(int $showtimeId, int $bookingId): list<int>` (`status='pending_payment' AND booking_id=?`, `seat_id` ASC, `FOR UPDATE`); `releasePending(int $showtimeId, list<int> $seatIds, int $bookingId, string $now): int` (→ `available`, `hold_id = booking_id = expires_at = NULL`, `version + 1`, điều kiện `status='pending_payment' AND booking_id=?`).
- `HoldService::expireDue()` (private): `HoldExpiry` rồi `BookingExpiry`, cùng `$now`. `HoldService::expireDueHolds()` (CLI) **không** đổi. `BookingService` bước 3 nối `BookingExpiry`.

- [ ] **Step 1 (đỏ):**
  - `testExpiredPendingBookingSeatsCanBeHeldAgain` — user A tạo đơn 2 ghế, `forceBookingExpired`; session B `HoldService::create` đúng 2 ghế ⇒ `created`; đơn A `expired`, `version=2`; ghế `held` bởi hold B. (Đỏ dự kiến: `SEATS_UNAVAILABLE`.)
  - `testStaleExpiryDoesNotFreeNewOwnerSeats` — tiếp ca trên; gọi lại `HoldService::create` của session C trên ghế khác (kích hoạt expiry lần nữa) ⇒ ghế của B vẫn `held` bởi hold B, đơn A vẫn `expired`, `version=2`.
  - `testCreateFromHoldReclaimsOtherExpiredBookings` — đơn A quá hạn; user B tạo đơn từ hold của mình (ghế khác) ⇒ `created` và đơn A `expired` trong cùng lời gọi.
- [ ] **Step 2:** đỏ đúng lý do. **Step 3:** viết. **Step 4:** xanh + regression `tests/Integration/Hold/`.

### Task 3: Đọc và hủy đơn (service)

**Files:** Modify 4, 10.

**Interfaces:**
- `BookingService::current(int $userId, string $bookingCode): array` = view; không transaction, không khóa, không ghi; `status` hiệu lực: `pending_payment` và `expires_at <= DB now` ⇒ `'expired'`.
- `BookingService::cancelPending(int $userId, string $bookingCode): array{outcome:string, code:string, status:string}`.
- Owner (cả hai): mã khớp `/\A[0-9a-f]{48}\z/D`, đơn tồn tại, `user_id = $userId`; khác ⇒ `BOOKING_NOT_FOUND`.
- Thuật toán hủy: đọc không khóa lấy `showtime_id` → transaction: khóa suất (không đòi đang bán) → `now` → `HoldExpiry` + `BookingExpiry` → `lockByPublicCode` → `cancelled` ⇒ `already_closed` (không ghi); `expired` ⇒ trả exception `BOOKING_EXPIRED` (commit thu hồi); `confirmed` ⇒ `BOOKING_NOT_CANCELLABLE`; `pending_payment` ⇒ `lockByBooking` → `releasePending` → `markStatus(…, 'pending_payment', 'cancelled')` → commit ⇒ `cancelled`.

- [ ] **Step 1 (đỏ):**
  - `testCancelPendingFreesSeats` — ⇒ `cancelled`; ghế `available`; đơn `cancelled`, `version=2`; hold `consumed`; hủy lần 2 ⇒ `already_closed`, `version` vẫn 2.
  - `testCancelExpiredBookingReturnsExpired` — `forceBookingExpired` ⇒ `BOOKING_EXPIRED`; đơn `expired`, ghế `available` (đã commit).
  - `testOtherUsersBookingIsNotFound` — user B `current` và `cancelPending` đơn của A; mã `'zz'`; mã 48 hex không tồn tại ⇒ `BOOKING_NOT_FOUND`; đơn A không đổi.
  - `testCurrentReportsEffectiveExpiryWithoutWriting` — `forceBookingExpired` ⇒ `current().status = 'expired'`; DB vẫn `pending_payment`, `version=1`.
  - `testReplayAfterCancelReturnsExistingCancelled` — hủy rồi `createFromHold` cùng hold ⇒ `existing`, `status='cancelled'`, vẫn 1 booking.
- [ ] **Step 2–4:** đỏ → viết → xanh.

### Task 4: API HTTP

**Files:** Create 6, 11; Modify 17.

**Interfaces:**
- Before-hook nhánh `/api/bookings` (đặt ngay sau nhánh `/api/holds`, khuôn y hệt nhưng **không** rate limit): load + refresh session; GET không tạo session; POST không session ⇒ 401 `no_session`; CSRF sai ⇒ 403 `invalid_csrf`.
- `BookingController::__construct(AppContext $context, BookingService $bookings)`; `create(Request)`, `current(Request)`, `cancel(Request)`, `error(int $status, string $error, array $extra = []): Response`.
- Session không có `user_id` (hoặc không session ở GET) ⇒ 401 `login_required`. `// shortcut: chỉ user đã đăng nhập, cần mở cho guest ở 8.2 (Q4)`.
- Route: `POST /api/bookings` (`hold_code`) ⇒ 201 `created` / 200 `existing`; `GET /api/bookings/current?code=` ⇒ 200; `POST /api/bookings/cancel` (`code`) ⇒ 200.
- JSON: create `{ok:true, outcome, booking, server_now}`; current `{ok:true, booking, server_now}`; cancel `{ok:true, outcome, booking:{code, status}}`. `booking` = `{code, status, expires_at, subtotal_vnd, discount_vnd, total_vnd, items:[{seat_code, seat_type, price_vnd}], concessions:[]}` theo đúng thứ tự khóa này.
- Lỗi: 400 `forbidden_field` (D7, kèm `field`); 422 `invalid_request` (`hold_code`/`code` thiếu hoặc không phải chuỗi); 404 `hold_not_found`/`booking_not_found`; 410 `hold_expired`/`booking_expired`; 409 `hold_not_active`/`showtime_not_on_sale`/`booking_not_cancellable`; 401 `login_required`; 503 `commit_outcome_unknown` (log `[bookings.<op>] commit outcome unknown`) / `service_unavailable`. Kiểm D7 trước 422.

- [ ] **Step 1 (đỏ): `BookingApiTest`** (khuôn `HoldApiTest::dispatch/post/get`; login thật qua `POST /login` rồi lấy CSRF qua `GET /api/holds/current?start=1` bằng cookie user):
  - (r3) "DB không đổi" = `databaseState()` với `user_sessions.expires_at`/`updated_at` của session gửi request được chuẩn hóa (helper private trong file test); route chưa có ⇒ Router trả 404 HTML, `dispatch()` fail `assertInstanceOf(Response)` hoặc status — là đỏ hợp lệ "route chưa có".
  - `testCreateRequiresSessionAndCsrf` — không cookie ⇒ 401 `no_session`; CSRF thiếu/sai ⇒ 403 `invalid_csrf`; không booking.
  - `testGuestSessionIsLoginRequired` — guest có hold ⇒ 401 `login_required` cho cả 3 route; DB không đổi.
  - `testCreateThenReplayOverHttp` — 201 rồi 200; `array_keys` đúng hợp đồng; thời gian khớp RFC3339; `total_vnd=195000`; không khóa `id`/`*_id` nào trong payload.
  - `testRejectsClientPricingFields` (DataProvider mọi khóa D7) ⇒ 400 `forbidden_field`, `field` đúng; DB không đổi.
  - `testMalformedRequestIs422` — thiếu `hold_code`; `hold_code[]` mảng ⇒ 422 `invalid_request`.
  - `testErrorMapping` — `hold_not_found` 404, `hold_expired` 410, `hold_not_active` 409, `showtime_not_on_sale` 409.
  - `testForeignBookingIsNotFoundOverHttp` — user B `current`/`cancel` đơn A ⇒ 404 `booking_not_found`, body không chứa mã ghế/tiền của A.
  - `testCancelOverHttp` — 200 `cancelled`, 200 `already_closed`; đơn khác bị `forceBookingExpired` ⇒ 410 `booking_expired`.
- [ ] **Step 2–4:** đỏ → viết → xanh + regression `HoldApiTest`, `AdminRouteGuardTest`, `StaffRouteGuardTest` (before-hook đổi).

### Task 5: Race trên nhiều connection (B01, B04)

**Files:** Create 12, 13.

**Interfaces:** `tests/Support/booking_worker.php` (khuôn `hold_worker.php`): `php tests/Support/booking_worker.php <dsn> <user> <role> <op:create|cancel|expire> <session_id> <user_id> <showtime_id> <code> <barrier> <ready> <result>`; `create` ⇒ `createFromHold(session, user, code)`, `cancel` ⇒ `cancelPending(user, code)`, `expire` ⇒ `expireDueBookings(showtime)`; ghi JSON `{role, outcome|reason, code?, status?}`. Coordinator khóa `showtimes`, đợi đủ worker chờ đúng record trong `performance_schema` rồi nhả (khuôn `HoldServiceRaceTest::runRace`).

- [ ] **Step 1 (đỏ/xanh):**
  - `testConcurrentCreateFromSameHoldMakesOneBooking` — 2 worker cùng session/user/hold ⇒ đúng 1 `created`, 1 `existing`, cùng `code`; DB 1 booking, 2 items.
  - `testCancelRacingExpiryEndsExpiredOnce` — đơn bị `forceBookingExpired`; worker `cancel` + worker `expire` ⇒ cancel `BOOKING_EXPIRED`; expire trả 1 hoặc 0; đơn `expired`, `version=2`; ghế `available`.
- [ ] **Step 2:** chạy (ghi rõ nếu xanh ngay vì logic Task 1–3 đã đúng — không coi là red giả).

### Task 6: CLI `expire-bookings` + job scheduler

**Files:** Create 7, 14; Modify 1 (1 method), 4 (2 method), 18, 20.

**Interfaces:**
- `Booking::findShowtimesWithDuePending(string $now, int $limit): list<int>` (không khóa, `DISTINCT showtime_id`, `ORDER BY showtime_id`, `LIMIT` bind int).
- `BookingService::expireDueBookings(int $showtimeId): int` (transaction riêng; suất không tồn tại ⇒ 0; chỉ `BookingExpiry`); `BookingService::serverNow(): string`.
- `bin/expire-bookings.php [--limit=N]` — khuôn `bin/expire-holds.php`: N = 1..1000, mặc định 100; mỗi suất một transaction; in `expired_bookings=<n> showtimes=<m>[ failed=<k>]`; exit 0 / 1 lỗi DB / 2 sai tham số; prefix log `[expire-bookings]`; không in thông tin kết nối.
- `config/scheduler.php`: `'expire-bookings' => ['bin/expire-bookings.php']` **sau** `expire-holds`; sửa comment "M1/M2d đăng ký thêm…" cho đúng.

- [ ] **Step 1 (đỏ):**
  - `ExpireBookingsCliTest::testExpiresDueBookingsOnly` — đơn A quá hạn, đơn B còn hạn ⇒ exit 0, stdout `expired_bookings=1 showtimes=1`; A `expired` ghế `available`; B không đổi.
  - `ExpireBookingsCliTest::testRejectsBadArguments` (DataProvider như `ExpireHoldsCliTest`) ⇒ exit 2, stderr chứa `[expire-bookings]`.
  - `SchedulerCliTest::testSchedulerExpiresHoldWithoutRequest` — đổi `assertSame(['expire-holds' => 0], …)` thành `['expire-holds' => 0, 'expire-bookings' => 0]`.
  - `SchedulerCliTest::testSchedulerExpiresBookingWithoutRequest` — đơn quá hạn ⇒ stdout có `[scheduler] job=expire-bookings exit=0` và `expired_bookings=1 showtimes=1`; đơn `expired`.
- [ ] **Step 2–4:** đỏ → viết → xanh + regression `ExpireHoldsCliTest`, `tests/Unit/Bin/SchedulerLoopTest.php`.

---

## Verification (mỗi dòng = một runtime xin duyệt riêng trong lượt)

| # | Việc | Đạt khi |
|---|---|---|
| G1 | Git chỉ đọc + tạo branch `feature/m1a-booking-create` từ `main` = `fd8f93a` (mutation: `git switch -c`) | HEAD = `fd8f93a`, status = 18 dòng A18 |
| V1 | Mỗi Task: `php -l` file đổi + PHPUnit file test của Task (đỏ rồi xanh) trong container `app` của verify stack, env `CINEMA_VERIFY_SERVER_UUID` như F1d | đỏ đúng lý do ghi trong step; xanh `OK`, 0 skipped/warning/risky |
| V2 | Regression sau Task 1, 2, 4: `tests/Integration/Hold/` + guard test | `OK` |
| V3 | Hash host = container cho 20 path | khớp |
| V4 | Full suite mặc định 2 lần (`phpunit.xml`) | cùng số test/assertion, exit 0; số test = 1769 + test mới |
| G2 | Git chỉ đọc: status = A18 + manifest, R1 = blob 20 path + plan | 39 dòng tương đương F1d (18 + 21) |
| G3 | Sau Codex APPROVED + người dùng duyệt: C1 (21 path), C2 (TASKS 8.1 ✅, 8.4 ghi phần Booking/BookingItem, HANDOFF) | blob = R1/R2 |

Không chạy scheduler loop trên verify stack dùng chung (chỉ `--once` qua test). Không lifecycle stack dùng chung/dev. Không `docker compose down -v`.

## Chưa kiểm / rủi ro còn lại

- Guest đặt vé (8.2), combo + liên hệ + idempotency (8.2), UI (8.3), trình duyệt thật.
- Hai job scheduler chạy tuần tự trong cùng tick: tổng thời gian vẫn phải < 30 s (mỗi job timeout 25 s). Đo ở M8.
- Writer khóa `showtime_seats` mà không khóa `showtimes` trước (nếu có ngoài Hold/Booking) có thể đảo thứ tự khóa — rà khi review.

## Self-review

- **Spec coverage:** roadmap M1a = service + API ghế (Task 1, 3, 4) + `BookingExpiry` ba nơi (Task 2, 6) + job `expire-bookings` (Task 6); test bắt buộc M1 thuộc 8.1: B01 (Task 1, 5), B02 (Task 4), B03 (Task 1 hold hết hạn/foreign), B04 (Task 3, 5), A04 (Task 3, 4), H05/H06 mở rộng (Task 2), công thức hạn với `hard_expires_at` và `sales_close_at` (Task 1). 8.4 phần `Booking`/`BookingItem` (Task 1 `BookingModelTest`). Combo/guest/jsdom thuộc 8.2/8.3.
- **Type consistency:** view dùng chung Task 1–4; `expireDue(int, string)` cho cả hai expiry; `lockByBooking`/`releasePending` cùng chữ ký ở Task 2, 3.
- **Proportion:** không có thân hàm ngoài thuật toán create/cancel (thứ tự khóa không suy ra được từ chữ ký).
