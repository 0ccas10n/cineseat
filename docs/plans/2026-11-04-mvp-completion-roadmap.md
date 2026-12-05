# Hoàn thành MVP cinema_booking — Roadmap Implementation Plan

> **Cho agent thực thi:** đây là plan cấp dự án. Mỗi milestone (M0–M5) được tách thành batch; **trước khi code một batch**, viết plan chi tiết riêng bằng skill `writing-plans` (khuôn `docs/plans/2026-11-04-room-seat-map.md`) dựa trên phần tương ứng ở đây. Docker/PHPUnit/DB/Git cần người dùng duyệt trong lượt (AGENTS.md 6.2). Mỗi batch: Claude Code viết → Codex review → người dùng commit → batch sau.

**Goal:** Chạy được trọn luồng MVP của `docs/requirements.md` mục 1: khách xem phim/lịch → đăng nhập → chọn ghế → xác nhận đặt vé → thanh toán mock → xem "Vé của tôi"; admin quản lý phim/phòng/suất và xem đặt vé.

**Architecture:** Giữ nguyên MVC PHP thuần, service sở hữu transaction, API JSON qua `routes/web.php`, thứ tự khóa đã chốt trong `docs/database-design.md` mục 6. Booking tạo từ hold (`seat_holds` → `bookings` + `booking_items`, ghế `held` → `pending_payment`); thanh toán mock ghi một `payment_transactions` `succeeded` rồi chuyển booking `confirmed`, ghế `sold` trong cùng transaction. Không dựng gateway, outbox, email, QR.

**Tech Stack:** PHP 8.4, MySQL 8.4 InnoDB, PHPUnit 10.5 (verify stack), Bootstrap 5 + vanilla JS/jQuery.

**Spec:** `docs/requirements.md` mục 1, 3, 4.1 (MVP); `docs/database-design.md` mục 3, 6, B–F (state ghế/booking/payment, công thức hạn); `docs/architecture.md` D2; `docs/integration-plan.md` mục 4 (ca B01–B04, A04, P07, P10, P13, P16, P17 áp cho mock).

## Global Constraints

- **Định nghĩa "xong MVP" = `docs/requirements.md` mục 1**, không phải toàn bộ 14 bước `integration-plan.md`. Các bước 9–12 và phần r2 vượt MVP (VNPay, MoMo, TMDB importer, email/outbox, QR/check-in, refund ledger/UI, combo bắp nước) chuyển sang "sau MVP" — **cần người dùng duyệt (quyết định 1)**.
- D2 (chốt 03/11/2026): hold 5 phút, thanh toán tối đa 10 phút, trần 15 phút, tối đa 8 ghế, đổi tập không gia hạn.
- `bookings.expires_at = min(DB now + 10 phút, hold.hard_expires_at, sales_close_at)`; thời điểm quyết định = `UTC_TIMESTAMP(6)` đọc sau khi khóa.
- Thứ tự khóa: showtime → seat_holds / bookings → showtime_seats (seat_id ASC). Không khóa ghế trước showtime.
- Giá, tổng tiền, số ghế chỉ lấy từ `showtime_seats` dưới khóa; không đọc giá/tổng từ request (B02).
- Booking/ghế không bao giờ DELETE; chuyển trạng thái bằng UPDATE có điều kiện.
- Đơn của người khác ⇒ 404 như không tồn tại (A04).
- Commit không xác nhận ⇒ 503 `commit_outcome_unknown`, không retry (pattern sẵn có).
- Thanh toán mock **chỉ bật khi `CINEMA_APP_ENV` ≠ `production`**; production không có route mock (P09).
- Comment tiếng Việt, tên tiếng Anh, PSR-12; không thêm dependency.

## Quyết định cần người dùng duyệt

1. **Phạm vi hoàn thành = requirements.md MVP** (như Global Constraints). Ghi vào `docs/requirements.md` mục mới "7. Ranh giới hoàn thành MVP" và đánh dấu bước 9–12 `integration-plan.md` là sau MVP.
2. **Đặt vé bắt buộc đăng nhập.** Guest vẫn xem và giữ ghế được; bấm "Xác nhận" khi chưa đăng nhập ⇒ chuyển `/login?next=…`, hold sống qua login (A01 đã test). Guest checkout + `booking_access_tokens` để sau MVP.
3. **Mock payment cần migration `2026_11_xx_008_payment_provider_mock`**: mở CHECK `ck_payment_transactions_provider` thành `('momo','vnpay','mock')` (down: trả lại 2 giá trị, từ chối nếu còn dòng `mock`). Lý do: `bookings` `confirmed` bắt buộc `confirmed_payment_id` (CHECK), không thể confirm mà không có dòng payment, và không được giả danh `vnpay`.
4. **Chưa ghi bảng `tickets`.** `tickets` cần `qr_token_hash`/`qr_token_ciphertext`/`qr_key_id` (hạ tầng QR ngoài MVP). "Vé" của MVP = booking `confirmed` + `booking_items` + ghế `sold`. shortcut: chưa có QR/check-in, cần nâng cấp khi làm staff check-in.
5. **Task 5.3 batch 2 giữ nguyên** (khóa/mở ghế cần cho "sơ đồ ghế"). Lưu ý: requirements mục 1 ghi "Ghế VIP / giá theo loại ghế" là ngoài MVP; đổi loại VIP vẫn làm vì người dùng đã chốt, nhưng demo MVP không cần quy tắc giá VIP.
6. **Dọn task tồn đọng** (M5): 2.2 ❌ (base Controller không cần — các controller dùng helper riêng), 3.4.2 ❌ (không seed payment), 3.1.5 và 3.4.5 → "sau MVP" kèm rủi ro; 7.2 CSRF và 7.4 phân trang đánh ✅ **chỉ sau khi** kiểm lại bằng chứng (guard `/api/admin/`, POST user, list admin).

## Review Focus

1. **Booking pending hết hạn mà chưa ai dọn** — ghế `pending_payment` của đơn quá hạn phải chọn lại được ngay; người khác giữ được mà không chờ cron. Test: `testExpiredPendingBookingSeatsCanBeHeldAgain` (M2-b).
2. **Bấm "Thanh toán" hai lần / hai tab** — một payment `succeeded`, booking `confirmed` một lần, lần hai trả `already_confirmed` (P07). Test: `testConfirmTwiceIsIdempotent` (M2-a).
3. **Thanh toán sát hạn** — request đến trước hạn nhưng lấy được khóa sau hạn ⇒ không confirm, đơn `expired`, ghế trả về (P10/P17). Test: `testConfirmAfterExpiryExpiresBookingAndFreesSeats` (M2-a).
4. **Đổi URL sang mã đơn của người khác** ⇒ 404, không lộ ghế/tiền (A04). Test: `testOtherUsersBookingIsNotFound` (M1, M3).
5. **Hai POST đặt vé từ cùng hold** (double click) ⇒ đúng một booking, request sau trả lại chính booking đó (B01). Test: `testSecondCreateFromSameHoldReturnsSameBooking` (M1).

---

## Thứ tự milestone

```
M0 Đóng Task 5.3 ──┐
M1 Booking (4.4) ──┴─> M2 Thanh toán mock (6.x) ─> M3 Vé của tôi (4.5) ─> M4 Admin đặt vé + dashboard (5.5, 5.1) ─> M5 Hoàn thiện (7.x)
```

M0 và M1 độc lập về code nhưng **làm tuần tự** (một writer, không trộn diff). M4 chỉ đọc dữ liệu của M1–M2.

### M0: Đóng Task 5.3 (phòng + sơ đồ ghế)

- **Batch 0-a:** Codex review batch 1 (working tree hiện tại) → sửa finding → người dùng commit.
- **Batch 0-b:** thực thi `docs/plans/2026-11-04-room-seat-map.md` (4 task, đã có plan chi tiết).
- **Xong khi:** `tests/Integration/Admin/` pass trên verify stack; kiểm trình duyệt `/admin/rooms` đạt; TASKS 5.3 ✅ sau khi người dùng nghiệm thu.

### M1: Xác nhận đặt vé (Task 4.4)

**Files dự kiến:** Create `app/Services/BookingService.php`, `app/Services/BookingException.php`, `app/Models/Booking.php`, `app/Models/BookingItem.php` (chưa có trong `app/Models/` tại 04/11/2026), `app/Controllers/BookingController.php`, `app/Views/bookings/checkout.php`, `public/assets/js/checkout.js`; Modify `routes/web.php`, `app/Views/…` trang chọn ghế (nút "Xác nhận"), `public/assets/js/` của trang ghế; Test `tests/Integration/Booking/*`.

**Interfaces:**
- `BookingService::createFromHold(int $sessionId, int $userId, string $holdCode): array{outcome:'created'|'existing', bookingCode:string, expiresAt:string, totalVnd:int}`
  - Một transaction: khóa showtime → hold (`FOR UPDATE`, đúng session, `active`, `expires_at > now`) → ghế của hold (seat_id ASC, đều `held` bởi hold này) → INSERT `bookings` (`pending_payment`, `user_id`, `session_id`, `hold_id`, snapshot tên/email khách từ `users`, subtotal = tổng `price_vnd`, discount 0) → INSERT `booking_items` mỗi ghế (snapshot mã ghế, giá) → UPDATE ghế `held` → `pending_payment` (`booking_id`, `expires_at` = hạn booking) → hold `consumed`.
  - Hold đã `consumed` và có booking của cùng session ⇒ `existing` (B01 replay, dựa `uq_bookings_hold_id`).
- `BookingService::cancelPending(int $userId, string $bookingCode): array{outcome:'cancelled'|'already_closed'}` — booking `cancelled`, ghế `pending_payment` của đúng đơn → `available`.
- HTTP: `POST /api/bookings` (`hold_code`) → 201 `{ok, outcome, booking_code, expires_at, total_vnd, server_now}`; `GET /checkout?code=…` (trang, login bắt buộc); `GET /api/bookings/current?code=…` → `{ok, booking:{code,status,expires_at,total_vnd,showtime,items:[{seat_code,price_vnd}]}, server_now}`; `POST /api/bookings/cancel` (`code`).
- Lỗi: 401 chưa đăng nhập; 404 `booking_not_found` / `hold_not_found` (kể cả của người khác); 410 `hold_expired`; 409 `hold_not_active`; 422 `invalid_request`.

**Test chính (integration, nhiều connection khi cần):** `testCreatesPendingBookingFromActiveHold` (đúng tổng, số item = số ghế, ghế `pending_payment`, hold `consumed`, `expires_at` theo công thức); `testSecondCreateFromSameHoldReturnsSameBooking` (B01, 2 connection); `testIgnoresClientPriceAndTotal` (B02, gửi kèm `total_vnd` ⇒ 400); `testExpiredOrForeignHoldCreatesNothing` (B03); `testOtherUsersBookingIsNotFound` (A04); `testCancelPendingFreesSeats`; `testGuestIsRedirectedToLogin` (trang) / 401 (API).

**Batch:** 1-a service + API (không UI); 1-b trang checkout + nút trên trang ghế + kiểm trình duyệt.

### M2: Thanh toán mock (Task 6.1–6.3)

**Files dự kiến:** Create `database/migrations/2026_11_xx_008_payment_provider_mock.{up,down}.sql`, `app/Services/MockPaymentService.php`, `app/Models/PaymentTransaction.php` (chưa có), `bin/expire-bookings.php`, `app/Views/bookings/success.php`; Modify `config/app.php` (`payment.mock_enabled`), `routes/web.php`, `app/Services/HoldService.php` (thu hồi ghế `pending_payment` hết hạn), checkout view/JS; Test `tests/Integration/Payment/*`, `tests/Integration/Migration/*`.

**Interfaces:**
- `MockPaymentService::confirm(int $userId, string $bookingCode): array{outcome:'confirmed'|'already_confirmed', bookingCode:string}`
  - Một transaction: khóa showtime → booking (`FOR UPDATE`) → ghế của đơn. Đọc `now` sau khóa. `pending_payment` và `now < expires_at` và `now < sales_close_at` và mọi ghế vẫn `pending_payment` của đơn ⇒ INSERT `payment_transactions` (`provider='mock'`, `merchant_account_code='mock-local'`, `amount_vnd = captured_amount_vnd = total_vnd`, `status='succeeded'`, mã ref ngẫu nhiên) → booking `confirmed`, `confirmed_at`, `confirmed_payment_id` → ghế `sold` (`expires_at` NULL). Đã `confirmed` ⇒ `already_confirmed`, không thêm payment (P07). Quá hạn ⇒ expire đơn + trả ghế trong cùng commit rồi báo 410 `booking_expired` (P10/P17).
- `MockPaymentService::fail(int $userId, string $bookingCode)` — nút "Giả lập thất bại": giống `cancelPending` (M1), ghi `payment_transactions` `failed`.
- `BookingService::expireDue(int $showtimeId): int` + `bin/expire-bookings.php` (chạy lại an toàn; chưa gắn scheduler — shortcut như `bin/expire-holds.php`).
- `HoldService::create/replace`: ghế `pending_payment` có `expires_at <= now` coi như trống — expire booking đó dưới khóa trước khi giữ (cùng cơ chế thu hồi hold hết hạn).
- HTTP: `POST /api/payments/mock/confirm` (`booking_code`), `POST /api/payments/mock/fail`; `GET /bookings/success?code=…`. Hai route mock **không đăng ký** khi `payment.mock_enabled = false`.

**Test chính:** migration up/down trên `cinema_booking_test` (down từ chối khi còn dòng `mock`); `testConfirmMarksBookingConfirmedAndSeatsSold`; `testConfirmTwiceIsIdempotent` (P07, 2 connection đồng thời); `testConfirmAfterExpiryExpiresBookingAndFreesSeats` (P10/P17); `testConfirmedBookingNeverDowngraded` (fail/cancel sau confirm ⇒ `already_closed`, P13); `testExpiredPendingBookingSeatsCanBeHeldAgain`; `testMockRoutesAbsentInProduction` (dựng router với env production ⇒ 404); `testCancelRacingConfirmEndsInOneValidState` (B04).

**Batch:** 2-a migration + confirm/fail service + API; 2-b expire/thu hồi trong HoldService + `bin/expire-bookings.php`; 2-c UI checkout (đếm ngược theo `server_now`, nút thanh toán/thất bại) + trang success + kiểm trình duyệt. **Mốc demo:** luồng khách end-to-end chạy được.

### M3: Vé của tôi (Task 4.5)

**Files dự kiến:** Create `app/Controllers/AccountBookingController.php`, `app/Views/account/bookings/index.php`, `…/show.php`; Modify `app/Models/Booking.php` (đọc theo user), `routes/web.php`, layout (link "Vé của tôi" khi đăng nhập).

**Interfaces:** `Booking::findPageByUser(int $userId, int $limit, int $offset): list<array>` (mới nhất trước, mọi trạng thái); `Booking::findDetailForUser(int $userId, string $code): ?array` (kèm phim, suất, phòng, ghế, tổng). Trang render server-side (không cần AJAX): `GET /account/bookings?page=N`, `GET /account/bookings/show?code=…`. Đơn `pending_payment` còn hạn có nút "Tiếp tục thanh toán" → `/checkout`.

**Test chính:** `testListsOnlyOwnBookingsNewestFirst`; `testOtherUsersBookingIsNotFound` (404); `testGuestRedirectedToLogin`; `testShowsSeatsAndTotalFromSnapshots` (đổi tên phim sau khi đặt vẫn hiện snapshot); output escape (`<script>` trong tên phim hiện dạng chữ).

**Batch:** một batch.

### M4: Admin xem đặt vé + dashboard (Task 5.5, 5.1)

**Interfaces:**
- `GET /api/admin/bookings?page&per_page&status&showtime_id` → `{ok, items:[{code,status,customer_name,customer_email,movie_title,starts_at,seat_codes,total_vnd,created_at}], pagination}` — chỉ đọc, cùng hợp đồng phân trang `AdminMovieController`/`AdminRoomController`; `GET /api/admin/bookings/detail?code=…`.
- `GET /api/admin/dashboard` → `{ok, today:{bookings_confirmed, revenue_vnd, seats_sold}, showtimes_open, movies_published}` — doanh thu = tổng `total_vnd` booking `confirmed` có `confirmed_at` trong ngày theo giờ rạp `Asia/Ho_Chi_Minh` (refund ngoài MVP nên không trừ).
- Trang `/admin/bookings`, `/admin` (dashboard), theo khuôn `/admin/rooms`.

**Test chính:** guard (guest 401, customer 403); lọc `status` sai ⇒ 400; dashboard đếm đúng trên fixture có booking confirmed/pending/expired và ranh giới nửa đêm giờ VN.

**Batch:** 4-a danh sách + chi tiết đặt vé; 4-b dashboard.

### M5: Hoàn thiện và nghiệm thu (Task 7.x)

1. Kiểm bằng chứng và cập nhật trạng thái 7.1–7.4, các task tồn đọng (quyết định 6).
2. **Checklist E2E thủ công** `docs/acceptance-mvp.md`: 12 bước từ trang chủ tới "Vé của tôi" + 6 bước admin, mỗi bước có kết quả mong đợi; chạy trên `http://localhost:8080` với dữ liệu seed, ghi kết quả thật (Task 7.5).
3. `README.md`: yêu cầu (Docker Desktop), `docker compose up -d --build`, migrate + seed, tài khoản demo (đọc từ env, không ghi mật khẩu), chạy test (trỏ `.agents/skills/run-tests/SKILL.md`), giới hạn MVP (Task 7.6).
4. Đồng bộ `docs/requirements.md`, `TASKS.md`, `HANDOFF.md`; regression toàn bộ PHPUnit + jsdom.

**Xong MVP khi:** mọi task giai đoạn 4–7 trong phạm vi là ✅ hoặc ❌ có lý do; full suite pass trên verify stack (output thật trong HANDOFF); checklist E2E đạt; người dùng nghiệm thu.
