# M1 — Đặt vé chờ thanh toán (Task 4.4) Implementation Plan

> **Cho agent thực thi:** làm theo **vertical slice TDD** (skill `tdd`): một test đỏ → code tối thiểu → xanh → slice kế; không viết hàng loạt test trước. Mỗi lần chạy Docker/PHPUnit/DB/Node cần người dùng duyệt đúng lệnh trong lượt (AGENTS.md 6.2); test đỏ không đúng lý do dự kiến ⇒ dừng, không retry/đổi lệnh. PHPUnit chạy trong container `app` của verify stack (`compose.verify.yaml`, project và UUID theo hồ sơ verify gần nhất), mọi `docker compose exec` kèm `</dev/null`; script dài tạo bằng Write tool rồi `bash <file>` (không heredoc lồng). Không stage/commit/merge/push khi chưa được yêu cầu.
>
> **Điều kiện bắt đầu:** Task 5.3 (`807f02f`, `84b3e4c`, `1a0bc51`) đã merge vào `main` và làm M1 trên branch mới `feature/booking-pending` tách từ `main`. **Tại thời điểm viết plan (04/11/2026), `main` local vẫn ở `db01b10`, chưa chứa ba commit đó** ⇒ người dùng xác nhận/merge trước khi tạo branch.

**Goal:** Khách đã đăng nhập đang giữ ghế bấm "Đặt vé" ⇒ hệ thống tạo đơn `pending_payment` từ đúng các ghế đang giữ (giá lấy từ inventory), hiển thị trang xác nhận có đếm ngược, và cho hủy đơn; đơn quá hạn tự trả ghế để người khác giữ được ngay.

**Architecture:** `BookingService` sở hữu transaction theo cùng thứ tự khóa của `HoldService`: `showtimes` (mutex suất) → `seat_holds` / `bookings` → `showtime_seats` (seat_id ASC); mốc thời gian là `UTC_TIMESTAMP(6)` đọc sau khi khóa suất. Hết hạn đơn được thu hồi ngay trong transaction (`BookingExpiry`, gọi cả từ `HoldService` lẫn `BookingService`) nên không phụ thuộc cron. API JSON qua `routes/web.php`; trang `/checkout` render server-side, JS chỉ lo đếm ngược và nút hủy.

**Tech Stack:** PHP 8.4 MVC thuần, PDO MySQL 8.4 InnoDB, PHPUnit 10.5 (verify stack), Bootstrap 5 + vanilla JS, jsdom harness trên host.

**Spec:** `docs/requirements.md` mục 1 (MVP nhỏ), 3, 4.1; `docs/plans/2026-11-04-mvp-completion-roadmap.md` M1 + Global Constraints; `docs/database-design.md` mục 3 (state ghế), 6 (thứ tự khóa), C (tạo booking từ hold), F (hết hạn/hủy pending); `docs/architecture.md` D2; `docs/integration-plan.md` ca B01–B04, A03, A04.

## Global Constraints

- **MVP nhỏ:** không concession, không voucher/discount (`discount_vnd = 0`), không payment/ticket/email/QR, không guest checkout, không `booking_access_tokens`. VIP pricing ngoài MVP: giá chỉ đọc từ `showtime_seats.price_vnd` đã chụp lúc publish.
- D2: thanh toán tối đa **10 phút**; `bookings.expires_at = min(DB now + 600 giây, hold.hard_expires_at, showtimes.sales_close_at)`; không gia hạn qua refresh/retry.
- Thứ tự khóa: `showtimes` FOR UPDATE → `seat_holds` / `bookings` FOR UPDATE → `showtime_seats` FOR UPDATE theo `seat_id` tăng. Không khóa ghế trước suất.
- Owner: hold theo `user_sessions.id` (như Task 4.3); booking theo `users.id` (để xem lại sau khi đăng nhập ở session khác). Không bao giờ đọc owner, giá, tổng hay số ghế từ request (B02).
- Đơn/hold của người khác, mã sai dạng, không tồn tại ⇒ **404** như nhau (A04), không lộ sự tồn tại.
- `public_code` của booking = `bin2hex(random_bytes(24))` (48 hex thường), như hold.
- Không DELETE: trạng thái đổi bằng UPDATE có điều kiện trạng thái cũ (`WHERE status = 'pending_payment' AND booking_id = ?`).
- Commit không xác nhận sau khi ghi ⇒ 503 `commit_outcome_unknown`, không retry (pattern `HoldService`/`AdminRoomService`).
- Mọi POST cần session + CSRF; tạo/hủy đơn cần session đã đăng nhập (`user_id` khác null).
- Comment tiếng Việt, tên tiếng Anh, PSR-12; không thêm dependency.

## Quyết định cần người dùng duyệt

1. **Đặt vé bắt buộc đăng nhập** (roadmap quyết định 2). Guest vẫn xem/giữ ghế; bấm "Đặt vé" khi chưa đăng nhập ⇒ API trả 401 `login_required`, JS hiện thông báo kèm link `/login`.
2. **Không thêm `next` vào login.** `AuthController` cố ý redirect cố định (chống open redirect). Sau đăng nhập khách quay lại trang ghế bằng điều hướng thường; hold sống qua login (A01, `user_sessions.id` giữ nguyên) và trang ghế tự nạp hold hiện tại. shortcut: phải tự quay lại trang suất, cần nâng cấp bằng `next` allowlist khi làm UX hoàn thiện (M5).
3. **Thu hồi đơn quá hạn làm ngay trong M1** (roadmap đặt ở M2-b). Lý do kỹ thuật: `HoldService::assertSeatsAvailable()` chỉ nhận `status = 'available'`, trong khi `ShowtimeController` đã hiển thị ghế `pending_payment` quá hạn là trống ⇒ nếu không thu hồi, ghế của đơn bỏ dở kẹt vĩnh viễn và người khác bấm giữ nhận 409. M1 thêm `BookingExpiry` và gọi trong `HoldService::expireDue()`; script cron `bin/expire-bookings.php` vẫn để M2-b.
4. **Hủy đơn:** chỉ đơn `pending_payment` còn hạn của chính user; ghế về `available`; hold giữ `consumed` (không hồi sinh). Hủy lặp ⇒ 200 `already_cancelled`. Đơn đã hết hạn ⇒ thu hồi rồi 410 `booking_expired`.
5. **Tạo đơn lặp từ cùng hold (B01):** cùng session gửi lại `hold_code` đã `consumed` ⇒ trả lại đúng booking đó (200 `existing`), không tạo đơn thứ hai (`uq_bookings_hold_id` là lớp bảo vệ cuối).
6. **Không có `GET /api/bookings/current`** (roadmap có): trang `/checkout` render server-side đủ dữ liệu, JS không cần đọc lại ⇒ YAGNI. Thêm khi M2 cần polling trạng thái thanh toán.
7. **Không rate limit riêng** cho `POST /api/bookings`: mỗi đơn cần một hold, mà tạo hold đã có rate limit `hold`.
8. **Seam test mở rộng:** HTTP API qua `routes/web.php` (PHPUnit) là seam chính; thêm render trang `/checkout` (PHPUnit) và jsdom cho nút "Đặt vé" + trang checkout (`tests/JavaScript/SeatCheckoutTest.mjs`, `tests/JavaScript/CheckoutPageTest.mjs`, file mới, track trong Git). Trang ghế hiện chỉ có harness gitignored `storage/logs/jsdom/seat-hold.harness.mjs`.

## Review Focus

1. **Đơn quá hạn chưa ai dọn** — khách khác bấm giữ đúng ghế đó phải thành công ngay (không 409), đơn cũ thành `expired`. Test: `testExpiredPendingBookingSeatsCanBeHeldAgain` (S9).
2. **Bấm "Đặt vé" hai lần / hai tab** — đúng một booking, lần hai trả lại chính đơn đó. Test: `testSecondCreateFromSameHoldReturnsSameBooking` (S4), `testConcurrentCreateFromSameHoldMakesOneBooking` (S5, 2 connection).
3. **Hold hết hạn đúng lúc bấm "Đặt vé"** — 410, ghế đã trả, không có booking/items dở dang. Test: `testExpiredHoldCreatesNothing` (S6).
4. **Đổi URL sang mã đơn/hold của người khác** — 404, không lộ ghế/tiền. Test: `testOtherUsersBookingIsNotFound` (S12), `testForeignHoldIsNotFound` (S7).
5. **Đếm ngược theo đồng hồ máy khách lệch** — dùng `server_now` của server, không dùng giờ máy; hết giờ chỉ khóa nút, không tự báo hủy. Test jsdom: `S17 countdown uses server_now`.

---

## File Structure

**Batch 1-a (service + API, không UI):**
- Create `app/Models/Booking.php` — đọc/ghi `bookings` (insert pending, khóa theo mã, khóa đơn quá hạn, đổi trạng thái có điều kiện, đọc dữ liệu trang checkout).
- Create `app/Models/BookingItem.php` — chèn nhiều dòng `booking_items`, đọc theo booking.
- Create `app/Services/BookingService.php` — `createFromHold()`, `cancel()`; sở hữu transaction.
- Create `app/Services/BookingException.php` — lý do nghiệp vụ/transaction.
- Create `app/Services/BookingExpiry.php` — thu hồi đơn `pending_payment` quá hạn của MỘT suất (chạy trong transaction đã khóa suất).
- Create `app/Controllers/BookingController.php` — `POST /api/bookings`, `POST /api/bookings/cancel`.
- Modify `app/Models/ShowtimeSeat.php` — thêm 4 method khóa/chuyển trạng thái theo hold/booking.
- Modify `app/Services/HoldService.php` — `expireDue()` gọi thêm `BookingExpiry`.
- Modify `routes/web.php` — factory + 2 route + nhánh before-hook `/api/bookings`.
- Create `tests/Integration/Booking/BookingFixtureTrait.php`, `tests/Integration/Booking/BookingApiTest.php`, `tests/Integration/Booking/BookingRaceTest.php`.
- Modify `docs/requirements.md` — mục mới "4.5. Đặt vé chờ thanh toán (Task 4.4)" ghi 8 quyết định.

**Batch 1-b (UI):**
- Create `app/Controllers/CheckoutPageController.php`, `app/Views/bookings/checkout.php`, `public/assets/js/checkout.js`.
- Modify `app/Views/showtimes/seats.php` (nút `#hold-checkout`), `public/assets/js/seat-map.js` (gọi API, điều hướng), `routes/web.php` (route `GET /checkout`, nhánh before-hook `/checkout`).
- Create `tests/Integration/Booking/CheckoutPageTest.php`, `tests/JavaScript/SeatCheckoutTest.mjs`, `tests/JavaScript/CheckoutPageTest.mjs`.
- Modify `TASKS.md` (4.4), `HANDOFF.md` — chỉ khi người dùng cho phép.

---

### Task 1 (batch 1-a): Tạo đơn từ hold

**Interfaces (Produces):**
- `BookingService::PAYMENT_SECONDS = 600`; `CREATED = 'created'`, `EXISTING = 'existing'`, `CANCELLED = 'cancelled'`, `ALREADY_CANCELLED = 'already_cancelled'`.
- `BookingService::createFromHold(int $sessionId, int $userId, string $holdCode): array{outcome:string, bookingCode:string, status:string, expiresAt:string, totalVnd:int, serverNow:string}`.
- `BookingException::of(string $reason, string $message, array $context = [], ?Throwable $previous = null)`, `reason()`, `context()` (khuôn `RoomException`). Lý do: `HOLD_NOT_FOUND`, `HOLD_EXPIRED`, `HOLD_NOT_ACTIVE`, `SHOWTIME_NOT_ON_SALE`, `BOOKING_NOT_FOUND`, `BOOKING_EXPIRED`, `BOOKING_NOT_CANCELLABLE`, `INCONSISTENT_STATE`, `CALLER_TRANSACTION`, `TRANSACTION_BEGIN_FAILED`, `COMMIT_OUTCOME_UNKNOWN`, `TRANSACTION_CLOSE_FAILED`, `ROLLBACK_FAILED`.
- `Booking::insertPending(array{publicCode:string,userId:int,sessionId:int,showtimeId:int,holdId:int,customerName:string,customerEmail:string,customerPhone:?string,totalVnd:int,expiresAt:string,now:string}): int` — `subtotal_vnd = total_vnd`, `discount_vnd = 0`, `status = 'pending_payment'`.
- `Booking::lockByHoldId(int $holdId): ?array` (`FOR UPDATE`).
- `BookingItem::insertMany(int $bookingId, int $showtimeId, list<array{seat_id:int,seat_code:string,seat_type:string,price_vnd:int}> $rows, string $now): int` — MỘT INSERT nhiều VALUES; `unit_price_vnd = final_price_vnd = price_vnd`, `discount_vnd = 0`, `ticket_type_snapshot` mặc định.
- `ShowtimeSeat::lockHeldForBooking(int $showtimeId, int $holdId): list<array{seat_id:int,seat_code:string,seat_type:string,price_vnd:int}>` — `status = 'held' AND hold_id = ?`, `ORDER BY seat_id`, `FOR UPDATE`.
- `ShowtimeSeat::markPendingPayment(int $showtimeId, list<int> $seatIds, int $holdId, int $bookingId, string $expiresAt, string $now): int` — `held` của đúng hold → `pending_payment` (giữ `hold_id`, set `booking_id`, `expires_at`, `version + 1`).
- `BookingController::create(Request): Response`; route `POST /api/bookings` body `hold_code` ⇒ 201 (`created`) / 200 (`existing`) `{ok:true, outcome, booking:{code, status, expires_at, total_vnd}, checkout_url:"/checkout?code=<code>", server_now}`; thời gian dạng `YYYY-MM-DDTHH:MM:SS.uuuuuuZ`.
- Before-hook `/api/bookings` (khuôn nhánh `/api/holds`): load + refresh session; POST không session ⇒ 401 `no_session`; CSRF sai ⇒ 403 `invalid_csrf`. Controller: session không có `user_id` ⇒ 401 `login_required`.
- Mã lỗi: 400 `invalid_request` (thiếu/không phải chuỗi `hold_code`, gửi kèm `total_vnd`/`price_vnd`/`seat_ids`/`user_id`/`session_id`/`status`), 404 `hold_not_found`, 410 `hold_expired`, 409 `hold_not_active` / `showtime_not_on_sale`, 503 `commit_outcome_unknown` / `service_unavailable`.

**Thuật toán `createFromHold` (thứ tự không suy ra được từ chữ ký):**
1. Trước SQL: `$holdCode` khớp `/\A[0-9a-f]{48}\z/` (sai ⇒ HOLD_NOT_FOUND), id dương.
2. Đọc không khóa hold theo mã; không có hoặc `session_id ≠ $sessionId` ⇒ HOLD_NOT_FOUND (lấy `showtime_id`).
3. Đọc user theo `$userId` (không khóa) lấy `full_name`, `email`, `phone`.
4. Transaction READ COMMITTED: khóa suất; `now` = DB now sau khóa; suất phải `status = 'open'` và `now < sales_close_at` (sai ⇒ SHOWTIME_NOT_ON_SALE); `HoldExpiry::expireDue` cho suất (Task 2 thêm `BookingExpiry::expireDue` ngay sau, cùng `$now`).
5. Khóa hold theo mã; kiểm lại chủ/suất (⇒ HOLD_NOT_FOUND). Theo `status`:
   - `consumed` ⇒ `Booking::lockByHoldId`; có và `session_id = $sessionId` ⇒ trả `existing` với dữ liệu đơn đó (không ghi); không có ⇒ INCONSISTENT_STATE.
   - `expired` ⇒ commit phần thu hồi rồi ném HOLD_EXPIRED (cơ chế "trả exception" như `HoldService::transaction`).
   - `released` ⇒ HOLD_NOT_ACTIVE.
   - `active` ⇒ tiếp.
6. `lockHeldForBooking`; rỗng ⇒ INCONSISTENT_STATE. `total = Σ price_vnd`. `expiresAt = min(now + 600s, hold.hard_expires_at, sales_close_at)`.
7. Ghi: `insertPending` → `BookingItem::insertMany` (số dòng = số ghế) → `markPendingPayment` (số dòng = số ghế) → `SeatHold::markStatus(holdId, 'active', 'consumed', now)` = 1; lệch ⇒ INCONSISTENT_STATE + rollback.
8. Commit (lỗi sau ghi ⇒ COMMIT_OUTCOME_UNKNOWN).

**Slices (`BookingApiTest`, helper fixture: suất `open` có 4 ghế giá 75000/75000/120000/75000; user customer đăng nhập có session + CSRF; hold active qua `POST /api/holds`):**
- **S1** `testCreatesPendingBookingFromActiveHold` — giữ 2 ghế (75000 + 120000) rồi `POST /api/bookings` ⇒ 201; `array_keys` đúng hợp đồng; `outcome='created'`, `booking.status='pending_payment'`, `total_vnd=195000`; DB: 1 `bookings` (`user_id`, `session_id`, `hold_id` đúng; `subtotal_vnd=195000`, `discount_vnd=0`; `customer_name/email/phone` = user), 2 `booking_items` (mã ghế, giá đúng), 2 ghế `pending_payment` cùng `booking_id`, `expires_at` = booking; hold `consumed`; `booking.expires_at` = min(DB now + 600s, hard, sales_close) (so với `hold.hard_expires_at` thật, sai số theo mốc DB đọc trong test). Đỏ dự kiến: route chưa có.
- **S2** `testGuestSessionIsLoginRequired` — guest session có hold ⇒ 401 `login_required`; không bảng nào đổi.
- **S3** `testRejectsClientPricingAndMalformedRequests` (DataProvider) ⇒ 400 `invalid_request`: thiếu `hold_code`; `hold_code` là mảng; kèm `total_vnd`; kèm `price_vnd`; kèm `seat_ids[]`; kèm `user_id`. Không bảng nào đổi.
- **S4** `testSecondCreateFromSameHoldReturnsSameBooking` — gọi 2 lần ⇒ 201 rồi 200 `existing`, cùng `booking.code`; đúng 1 `bookings`, 2 `booking_items`.
- **S6** `testExpiredHoldCreatesNothing` — `forceExpired(hold)` ⇒ 410 `hold_expired`; 0 `bookings`; ghế `available`; hold `expired`.
- **S7** `testForeignHoldIsNotFound` — hold của session khác và mã sai dạng ⇒ 404 `hold_not_found`; không bảng nào đổi.
- **S8** `testReleasedHoldIsNotActive` — hold đã `release` ⇒ 409 `hold_not_active`.
- **S10** `testUnauthenticatedAndBadCsrfAreRejected` — không cookie ⇒ 401 `no_session`; CSRF thiếu/sai ⇒ 403 `invalid_csrf` (xanh ngay nếu guard viết đúng ở S1 — ghi rõ).

**Slice race (`BookingRaceTest`, 2 PDO connection, khuôn `HoldServiceRaceTest`):**
- **S5** `testConcurrentCreateFromSameHoldMakesOneBooking` — hai connection cùng `createFromHold` một hold ⇒ một `created`, một `existing` (hoặc đợi khóa rồi `existing`), cùng mã đơn; DB đúng 1 booking.

### Task 2 (batch 1-a): Thu hồi đơn quá hạn

**Interfaces:**
- `BookingExpiry::expireDue(int $showtimeId, string $now): int` — yêu cầu đang trong transaction (không ⇒ `LogicException`, như `HoldExpiry`); với mỗi đơn từ `Booking::lockDuePending($showtimeId, $now)` (`status='pending_payment' AND expires_at <= now`, `ORDER BY id`, `FOR UPDATE`): `ShowtimeSeat::lockByBooking` → `releasePending` (số dòng phải khớp) → `Booking::markStatus($id, 'pending_payment', 'expired', $now)` = 1; lệch ⇒ `HoldException::INCONSISTENT_STATE` (cùng họ lỗi thu hồi). Trả số đơn đã expire. Hold giữ `consumed`.
- `Booking::lockDuePending(int $showtimeId, string $now): list<array{id:int}>`; `Booking::markStatus(int $id, string $from, string $to, string $now): int` (`version + 1`, `updated_at = now`).
- `ShowtimeSeat::lockByBooking(int $showtimeId, int $bookingId): list<int>` (`status='pending_payment' AND booking_id=?`, `FOR UPDATE`, seat_id ASC); `ShowtimeSeat::releasePending(int $showtimeId, list<int> $seatIds, int $bookingId, string $now): int` (→ `available`, `hold_id/booking_id/expires_at = NULL`, `version + 1`).
- `HoldService::expireDue()` (private) và bước 4 của `BookingService::createFromHold()` gọi `HoldExpiry::expireDue` rồi `BookingExpiry::expireDue` cùng `$now`. Toàn bộ writer của các dòng này đều khóa `showtimes` trước, nên thứ tự hold → seats → booking → seats bên trong mutex suất không tạo vòng chờ.

**Slices:**
- **S9** `testExpiredPendingBookingSeatsCanBeHeldAgain` — user A tạo đơn, ép `bookings.expires_at` + ghế về quá khứ (helper `forceBookingExpired(code)`), user B `POST /api/holds` đúng ghế ⇒ 201; đơn A `expired`, 2 ghế `held` bởi hold B. Đỏ dự kiến: 409 `seats_unavailable`.
- **S9b** `testExpiredBookingSeatsAreReclaimedOnNextBookingCall` — user B đã giữ ghế khác trên cùng suất; ép đơn A hết hạn; B `POST /api/bookings` ⇒ 201 và đơn A thành `expired` trong cùng request (thu hồi từ `BookingService`). Đỏ dự kiến: đơn A vẫn `pending_payment`.
- Regression Task 2: `tests/Integration/Hold/HoldServiceTest.php`, `HoldApiTest.php`, `HoldServiceRaceTest.php`, `ExpireHoldsCliTest.php`.

### Task 3 (batch 1-a): Hủy đơn

**Interfaces:**
- `BookingService::cancel(int $userId, string $bookingCode): array{outcome:string, bookingCode:string, status:string}`.
- `Booking::findByPublicCode(string $code): ?array` (không khóa); `Booking::lockByPublicCode(string $code): ?array` (`FOR UPDATE`).
- Route `POST /api/bookings/cancel` body `code` ⇒ 200 `{ok:true, outcome:'cancelled'|'already_cancelled', booking:{code, status}}`; 404 `booking_not_found`; 410 `booking_expired`; 409 `booking_not_cancellable` (đã `confirmed` — chỉ xảy ra từ M2).

**Thuật toán:** mã sai dạng / không có / `user_id ≠ $userId` ⇒ BOOKING_NOT_FOUND (đọc không khóa, lấy `showtime_id`) → transaction: khóa suất (không đòi đang bán), `now`, `HoldExpiry` + `BookingExpiry` → khóa đơn → `cancelled` ⇒ `already_cancelled` (không ghi); `expired` ⇒ commit rồi BOOKING_EXPIRED; `confirmed` ⇒ BOOKING_NOT_CANCELLABLE; `pending_payment` ⇒ `lockByBooking` → `releasePending` → `markStatus(…, 'pending_payment', 'cancelled')` → commit.

**Slices:**
- **S11** `testCancelPendingFreesSeats` — ⇒ 200 `cancelled`; ghế `available`; đơn `cancelled`; hold vẫn `consumed`; hủy lần hai ⇒ 200 `already_cancelled`, không ghi thêm.
- **S12** `testOtherUsersBookingIsNotFound` — user B hủy đơn của A, mã sai dạng, mã không tồn tại ⇒ 404 `booking_not_found`; đơn A không đổi.
- **S13** `testCancelExpiredBookingReturnsExpired` — ép hết hạn ⇒ 410 `booking_expired`; đơn `expired`, ghế `available`.
- **S14** `testGuestCannotCancel` — session guest ⇒ 401 `login_required`.
- Regression batch 1-a: toàn `tests/Integration/Booking/` + 4 file Hold + `tests/Integration/Showtime/ShowtimeSeatsApiTest.php` (nếu có; xác định tên file khi bắt đầu). Docs: `docs/requirements.md` mục 4.5.

### Task 4 (batch 1-b): Trang xác nhận `/checkout`

**Interfaces:**
- `Booking::findCheckoutForUser(int $userId, string $code): ?array` — đơn + `showtimes.movie_title_snapshot`, `starts_at`, `rooms.name` + items (`seat_code_snapshot`, `final_price_vnd`) theo `seat_code` tự nhiên; null nếu không thuộc user.
- `CheckoutPageController::show(Request): Response` — `GET /checkout?code=…`; chưa đăng nhập ⇒ 302 `/login`; không thuộc user / không tồn tại / sai dạng ⇒ 404 trang HTML; `Cache-Control: no-store`. Trạng thái hiển thị theo hiệu lực: `pending_payment` mà `expires_at <= now` hiện "Đã hết hạn" (chỉ đọc, không ghi).
- View `bookings/checkout.php`: phim, giờ chiếu (giờ `Asia/Ho_Chi_Minh`), phòng, bảng ghế + giá, tổng, trạng thái; `#checkout` mang `data-code`, `data-expires-at`, `data-server-now`, `data-cancel-api="/api/bookings/cancel"`, `data-csrf-token`, `data-csrf-header`; nút `#checkout-cancel` "Hủy đơn"; dòng "Thanh toán sẽ có ở bước tiếp theo" (M2 thay bằng nút thanh toán). Mọi dữ liệu `escape()`.
- `public/assets/js/checkout.js`: đếm ngược theo `server_now` (offset so với `Date.now()`), hết giờ ⇒ khóa nút + "Đơn đã hết hạn"; hủy qua POST, `cancelled`/`already_cancelled` ⇒ "Đã hủy đơn" + khóa nút; 410 ⇒ "Đơn đã hết hạn"; 401/403/503/mạng ⇒ thông báo lỗi, không báo hủy giả.

**Slices:**
- **S15** (`CheckoutPageTest.php`) `testOwnerSeesPendingBookingSummary` — tên phim, ghế, tổng `195.000`, data attributes; nội dung có `<script>` trong tên phim hiển thị dạng chữ.
- **S16** (`CheckoutPageTest.php`) `testGuestRedirectedAndForeignBookingIs404` — guest ⇒ 302 `/login`; user khác / mã sai ⇒ 404; không ghi DB.
- **S17** (`CheckoutPageTest.mjs`) `countdown uses server_now` — `data-server-now` lệch giờ máy 1 giờ vẫn hiện đúng phút còn lại; hết giờ khóa nút.
- **S18** (`CheckoutPageTest.mjs`) `cancel outcomes` — `cancelled`, `already_cancelled`, 410, 503 `commit_outcome_unknown`, mạng lỗi: không có chữ "Đã hủy" khi không phải 200; body có `code` + CSRF header.

### Task 5 (batch 1-b): Nút "Đặt vé" trên trang ghế

**Interfaces:**
- `seats.php`: trong `#hold-panel` thêm `<button id="hold-checkout" hidden>Đặt vé</button>` và `data-booking-api="/api/bookings"`.
- `seat-map.js`: `#hold-checkout` hiện khi `hold !== null` và lựa chọn khớp hold; bấm ⇒ POST `hold_code`; 201/200 ⇒ `window.location.assign(checkout_url)` (chỉ nhận đường dẫn bắt đầu `/checkout?code=`); 401 `login_required` ⇒ thông báo + link `/login`; 410 ⇒ "Hết thời gian giữ ghế"; lỗi khác ⇒ thông báo, không điều hướng.

**Slices (`SeatCheckoutTest.mjs`, nạp view thật + `seat-map.js` production):**
- **S19** `checkout hidden without hold, shown with hold`.
- **S20** `posts hold_code and navigates only to /checkout` — URL ngoài `/checkout?code=` trong phản hồi bị bỏ qua.
- **S21** `login_required shows login link, no navigation`; `hold_expired` / `service_unavailable` không điều hướng.
- Regression batch 1-b: toàn `tests/Integration/Booking/`, `AdminRouteGuardTest`, test trang ghế PHPUnit hiện có, 3 file jsdom; kiểm trình duyệt (bước riêng, xin phép).
