# M1b — Combo, guest checkout, idempotency (TASKS 8.2 + phần 8.4) Implementation Plan

> **Cho agent thực thi:** vertical slice TDD (skill `tdd`): một test đỏ → code tối thiểu → xanh → slice kế. Writer duy nhất là Claude Code (native, không sub-agent) trong phiên hiện tại; review độc lập bằng sub-agent model khác (`repo-code-review` hoặc Agent `model=sonnet`, context mới, chỉ đọc diff + plan) cuối batch trước commit C1 — **chưa qua Codex** (hết quota), ghi rõ trong HANDOFF. Docker/DB/PHPUnit/Git mỗi lần cần duyệt riêng (`AGENTS.md` 6.2); approval trong lượt hiện tại cho phép chạy lặp lại các lệnh đã duyệt trong manifest, không xin lại từng bước.

**Goal:** `POST /api/bookings` nhận cả khách đã đăng nhập và khách vãng lai (guest), chọn combo bắp nước (server tính tổng), gửi được `Idempotency-Key`; `GET /api/bookings/current` và `POST /api/bookings/cancel` đọc/hủy đúng chủ sở hữu kể cả guest (theo session, không cần đăng nhập).

**Architecture:** Nối tiếp `BookingService::createFromHold` của M1a (transaction khóa showtime → hold → ghế) — thêm bước validate contact + concessions trước khi mở transaction (shape thuần, không chạm DB) và khóa `concessions` bằng `FOR SHARE` cùng khóa ghế bên trong transaction. Ownership tách thành `BookingAccessPolicy` (user khớp `user_id`, hoặc cùng `session_id` khi `user_id` NULL) để `current()`/`cancelPending()` dùng lại cho guest. `POST /api/bookings` nhận `Idempotency-Key` theo đúng khuôn `HoldController` (F1a) đã có.

**Tech Stack:** PHP 8.4 MVC thuần, PDO MySQL 8.4 InnoDB, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (DB `cinema_booking_test`).

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục 6 M1 (Interfaces, Test bắt buộc); `TASKS.md` 8.2, 8.4; `docs/database-design.md` dòng 68–69 (`concessions`, `booking_concessions`); `docs/requirements.md` mục 7 Q4 (guest checkout). Nền: `BookingService`/`BookingController`/`BookingException` của M1a (`docs/plans/2026-11-15-m1a-booking-create.md`), `IdempotencyService`/`HoldController` của F1a.

**Nền:** `main` hiện tại = `fd8f93a` (F1d), **chưa có M1a** (M1a chỉ tồn tại trên `feature/m1a-booking-create`, local, chưa merge). Theo quy ước "branch mới cho mỗi batch từ HEAD hiện tại": branch mới `feature/m1b-booking-combo-guest` tách từ HEAD hiện tại = `5d65b1d` (tip `feature/m1a-booking-create`, đóng Task 8.1). Không migration (schema `concessions`/`booking_concessions` có từ migration 003).

## Global Constraints

- Giá/tổng chỉ tính từ `showtime_seats`/`concessions` đọc dưới khóa trong transaction; không nhận `price_vnd`/`unit_price_vnd`/`total_vnd`/`line_total_vnd` từ client (kế thừa D7 M1a, không đổi `FORBIDDEN_FIELDS`).
- `contact = {name ≤150 ký tự (mb_strlen, sau trim), email ≤254 + `FILTER_VALIDATE_EMAIL`, phone ≤20 nullable}`; validate bằng `BookingException::INVALID_BOOKING` kèm `field`, chạy **trước** khi mở transaction (thuần, không chạm DB — như kiểm `sessionId`/`userId` của M1a).
- `concessions = list<{concession_id:int, quantity:int 1..20}>`, tối đa 10 dòng, không trùng `concession_id`; shape/range/trùng kiểm trước transaction; tồn tại + `is_active` kiểm dưới khóa `FOR SHARE` trong transaction (dữ liệu có thể đổi).
- Không DELETE; không sửa migration/`database-design.md` (schema đã có từ 003).
- Thời gian JSON: `YYYY-MM-DDTHH:MM:SS.uuuuuuZ` (như M1a). Response không chứa id nội bộ.
- Comment tiếng Việt, tên tiếng Anh, PSR-12, không dependency mới, LF.

## Quyết định cần người dùng duyệt

| # | Quyết định | Lý do |
|---|---|---|
| D1 | `createFromHold` thêm tham số theo **hai bước, không đảo thứ tự giữa task**: Task 2 thêm `array $contact = []`, `array $concessions = []` (vị trí 4, 5; `$userId` vẫn `int`, luôn có `$user` nên contact resolve được ngay); Task 3 đổi `$userId` thành `?int` (không thêm/đổi vị trí tham số nào); Task 4 thêm `?IdempotencyClaim $claim = null` (vị trí 6). Lời gọi 3-tham-số của M1a tiếp tục chạy đúng ở mọi task (contact mặc định lấy từ `users`, concessions mặc định `[]`). | Giữ nguyên test M1a không cần sửa; tránh đảo vị trí tham số giữa các task (nguồn lỗi type consistency). |
| D2 | Guest (`$userId === null`): `contact.name` + `contact.email` **bắt buộc** (thiếu ⇒ `INVALID_BOOKING` field tương ứng); user đăng nhập: field thiếu/null lấy mặc định từ `users` (`full_name`/`email`/`phone`), có gửi thì dùng giá trị gửi (ghi đè, không hợp nhất khác). | Roadmap M1: "user đã login: mặc định từ `users`, cho sửa"; bảng `bookings` không cho `customer_name`/`customer_email` NULL. |
| D3 | `BookingAccessPolicy::canAccess(array $booking, ?int $userId, int $sessionId): bool` — MỘT method dùng cho cả đọc và hủy ở M1b (roadmap tách `canRead`/`canMutate` theo view token, nhưng `booking_access_tokens` chưa tồn tại tới M2b/M5b). `// shortcut: chưa có view token, M2b/M5b tách canRead/canMutate khi có token.` | YAGNI — tham số `viewTokenHash` chưa có giá trị thật nào để truyền tới M2b. |
| D4 | `current()`/`cancelPending()` đổi chữ ký thành `(?int $userId, int $sessionId, string $bookingCode)`. `BookingController` lấy cả hai từ `currentSessionRow()`; **không còn** 401 `login_required` khi có session hợp lệ (guest hoặc user) — chỉ không có session (`null`) mới 401, đổi mã thành `no_session` (khớp POST). Xóa `testGuestSessionIsLoginRequired` của M1a (hành vi cũ bị 8.2 thay thế theo đúng ghi chú TASKS 8.1 "guest ở 8.2"). | Roadmap D1 M1a chỉ là shortcut tạm; Q4 yêu cầu guest đọc/hủy được đơn của chính session mình. |
| D5 | `Idempotency-Key` cho `POST /api/bookings` theo đúng khuôn `HoldController` (F1a): header tuỳ chọn, canonical payload = `{hold_code, contact: {name,email,phone} thô từ request (không resolve mặc định user — tránh đọc `users` trước khi claim), concessions: list đã sort theo concession_id}`, route literal `'POST /api/bookings'`, `resourceType = 'booking'`. `BookingService::replay(?int $userId, int $sessionId, int $bookingId, int $httpStatus): array` đọc `Booking::findById` (không khóa) + kiểm `BookingAccessPolicy`. | Tái dùng nguyên khuôn đã duyệt ở F1a, không thiết kế lại. |
| D6 | `GET /api/concessions` công khai (không session/CSRF/rate limit), chỉ trả `is_active = 1`, sắp theo `name ASC`. | Danh mục để dựng UI chọn combo ở 8.3; không phải dữ liệu nhạy cảm. |
| D7 | Validate concessions ném (`throw`, không `return` exception) khi vi phạm — rollback toàn bộ transaction kể cả phần thu hồi hold/booking quá hạn đã làm trong cùng lượt. | Đồng bộ với `INCONSISTENT_STATE` hiện có (M1a): lỗi input không phải lý do giữ lại side-effect thu hồi; request sau sẽ thu hồi lại. |

## Review Focus

1. **Combo giá sai do client gửi `unit_price`/`line_total`** — server phải tự tính từ `concessions.price_vnd` dưới khóa, bỏ hoàn toàn input giá. Test: `testConcessionTotalComputedServerSide` (Task 2).
2. **Item combo ngừng bán giữa lúc khách đặt** — `is_active = 0` phải bị chặn dù id tồn tại. Test: `testInactiveConcessionRejected` (Task 2).
3. **Guest đặt vé xong rồi đăng nhập (cùng session được rotate)** — vẫn phải đọc lại đúng đơn của mình; session khác (dù cùng chưa đăng nhập) không được đọc. Test: `testGuestBookingVisibleAfterLoginSameSession`, `testOtherGuestSessionCannotReadBooking` (Task 3).
4. **Double-submit `POST /api/bookings` có `Idempotency-Key` khi đã có combo** — request thứ hai phải trả lại đúng đơn cũ (kèm combo), không tạo đơn/trừ ghế thứ hai. Test: `testCreateWithIdempotencyKeyReplaysSameBooking` (Task 4).
5. **21 dòng đồ ăn trùng hoặc số lượng vượt 20** — phải 422 trước khi chạm DB combo, không tạo booking dở dang. Test: `testDuplicateConcessionIdRejected`, `testQuantity21Rejected`, `testTooManyConcessionLinesRejected` (Task 2).

---

## Manifest (C1 = 18 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Models/Concession.php` | A | 1 |
| 2 | `app/Models/BookingConcession.php` | A | 1 |
| 3 | `app/Controllers/ConcessionController.php` | A | 1 |
| 4 | `tests/Integration/Booking/ConcessionModelTest.php` | A | 1 |
| 5 | `tests/Integration/Booking/BookingConcessionModelTest.php` | A | 1 |
| 6 | `tests/Integration/Booking/ConcessionApiTest.php` | A | 1 |
| 7 | `app/Services/BookingAccessPolicy.php` | A | 3 |
| 8 | `tests/Unit/Services/BookingAccessPolicyTest.php` | A | 3 |
| 9 | `app/Services/BookingException.php` | M | 2 |
| 10 | `app/Services/BookingService.php` | M | 2–4 |
| 11 | `app/Controllers/BookingController.php` | M | 3–4 |
| 12 | `app/Models/Booking.php` | M | 4 |
| 13 | `routes/web.php` | M | 1, 4 |
| 14 | `tests/Integration/Booking/BookingFixtureTrait.php` | M | 1–3 |
| 15 | `tests/Integration/Hold/HoldFixtureTrait.php` | M | 1 |
| 16 | `tests/Integration/Booking/BookingServiceTest.php` | M | 2–3 |
| 17 | `tests/Integration/Booking/BookingApiTest.php` | M | 3–4 |
| 18 | `tests/Support/booking_worker.php` | M | 3 (chữ ký `cancelPending` đổi) |
| — | `docs/plans/2026-11-16-m1b-booking-combo-guest.md` | A | plan |

Ngoài manifest ⇒ dừng, hỏi người dùng. Không sửa migration, `docs/database-design.md`, UI (8.3), `bin/expire-bookings.php`/`config/scheduler.php` (không đổi ở M1b).

---

### Task 1: Danh mục combo (model + API công khai)

**Files:** Create 1, 2, 3, 4, 5, 6; Modify 13 (thêm route), 15 (BASELINE_TABLES + cleanup).

**Interfaces (Produces):**
- `Concession::findActiveOrdered(): list<array{id:int,sku:string,name:string,priceVnd:int,imagePath:?string}>` — `WHERE is_active = 1 ORDER BY name ASC`, không khóa.
- `Concession::lockByIds(list<int> $ids): list<array{id:int,sku:string,name:string,priceVnd:int,isActive:bool}>` — `WHERE id IN (...) FOR SHARE` (không lọc `is_active`, để Task 2 tự phân biệt thiếu/ngừng bán); `$ids === []` trả `[]` không chạm DB.
- `BookingConcession::insertMany(int $bookingId, list<array{concessionId:int,sku:string,name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}> $rows, string $now): int` — MỘT INSERT nhiều VALUES (khuôn `BookingItem::insertMany`).
- `BookingConcession::findByBooking(int $bookingId): list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>` — `ORDER BY id ASC`.
- `ConcessionController::list(Request $request): Response` → `{ok:true, concessions:[{id,sku,name,price_vnd,image_path}]}`, `Content-Type: application/json; charset=utf-8`. Không session/CSRF.
- Route: `$router->get('/api/concessions', ...)` đăng ký cùng khu vực `GET /api/showtime-seats` (không rơi vào nhánh before-hook `/api/holds`/`/api/bookings`).
- `HoldFixtureTrait::BASELINE_TABLES` thêm `'concessions' => 'id'`, `'booking_concessions' => 'id'`; `deleteOwned()` thêm (ngay trước dòng xóa `bookings`): `DELETE FROM booking_concessions WHERE booking_id IN (SELECT id FROM bookings WHERE showtime_id IN (...))` khi có `showtimeIds`; thêm `'concessions'` vào foreach `deleteWhereIn(..., true)` cuối hàm.
- `BookingFixtureTrait::seedConcession(array $overrides = []): int` — INSERT `concessions` (`sku` ngẫu nhiên, `name` mặc định, `price_vnd` mặc định 20000, `is_active` mặc định 1, override bằng `$overrides`), `track('concessions')`, trả `id`.

- [ ] **Step 1 (đỏ): `ConcessionModelTest`** (transaction rollback ở tearDown, khuôn `BookingModelTest`):
  - `testFindActiveOrderedExcludesInactiveAndSortsByName` — 3 dòng (2 active tên B/A, 1 inactive) ⇒ trả đúng 2 dòng, thứ tự A, B.
  - `testLockByIdsReturnsRowsRegardlessOfActiveStatus` — 1 active + 1 inactive + 1 id không tồn tại ⇒ trả đúng 2 dòng (khớp `isActive` tương ứng), không có dòng cho id lạ.
- [ ] **Step 2:** chạy ⇒ đỏ (class/method chưa có). **Step 3:** viết `Concession`. **Step 4:** xanh.
- [ ] **Step 5 (đỏ): `BookingConcessionModelTest`** — cần 1 booking fixture có sẵn (dùng `BookingFixtureTrait`):
  - `testInsertManyAndFindByBookingRoundTrip` — 2 dòng combo khác concession ⇒ `findByBooking` đúng `name/quantity/unitPriceVnd/lineTotalVnd`, thứ tự theo `id`.
  - `testDuplicateConcessionPerBookingRejectedByDb` — insert 2 dòng cùng `concession_id` cho 1 booking ⇒ `PDOException` SQLSTATE `23000`, message chứa `uq_booking_concessions_booking_concession`.
  - `testQuantityOutOfRangeRejectedByDb` — INSERT thô `quantity = 21` ⇒ message chứa `ck_booking_concessions_quantity_range`.
- [ ] **Step 6–8:** đỏ → viết `BookingConcession` + fixture helper → xanh.
- [ ] **Step 9 (đỏ): `ConcessionApiTest`** (khuôn `dispatch()` của `BookingApiTest`, không cần login/CSRF):
  - `testListReturnsOnlyActiveConcessionsSortedByName` — GET `/api/concessions` không cookie ⇒ 200, mảng đúng thứ tự/field, không có dòng inactive, không có `id` nội bộ nào khác ngoài field đã khai (kiểm `array_keys` đúng tập `id,sku,name,price_vnd,image_path`).
  - `testListIsPublicNoSessionRequired` — không cookie, không CSRF ⇒ vẫn 200 (khẳng định route không rơi vào before-hook `/api/bookings`).
- [ ] **Step 10–12:** đỏ (route 404) → viết route + Controller → xanh + regression `tests/Integration/Hold/` (BASELINE_TABLES đổi, toàn bộ test Hold phải chạy lại).

### Task 2: Combo trong `createFromHold` (service, chưa HTTP/guest)

**Files:** Modify 9, 10, 16.

**Interfaces:**
- `BookingException::INVALID_BOOKING` — thêm vào danh sách hằng và vào `isClientError()`.
- `BookingService::createFromHold(int $sessionId, int $userId, string $holdCode, array $contact = [], array $concessions = []): array` — `$userId` vẫn `int` not-null ở Task 2 (guest là Task 3); `$contact` đã nhận resolve đầy đủ ngay từ task này (logic D2 không đổi lại ở Task 3, chỉ Task 3 thêm nhánh `$user === null`): `$name = $contact['name'] ?? $user['full_name']`, `$email = $contact['email'] ?? $user['email']`, `$phone = array_key_exists('phone', $contact) ? $contact['phone'] : $user['phone']`; validate format (`name` 1..150 `mb_strlen` sau trim, `email` ≤254 + `FILTER_VALIDATE_EMAIL`, `phone` null hoặc ≤20 ký tự) trước transaction ⇒ sai ⇒ `INVALID_BOOKING` field tương ứng. Vì `$userId` còn bắt buộc ở task này, `$user` luôn tồn tại (hoặc `LOGIN_REQUIRED` như M1a) nên nhánh thiếu `name`/`email` chỉ xảy ra khi `$contact` ép giá trị rỗng/sai dạng — không cần test riêng ở Task 2 (Task 4 mới có ca guest thiếu contact thật).
- `view()` mở rộng: thêm khoá `concessions: list<array{name:string,quantity:int,unitPriceVnd:int,lineTotalVnd:int}>` (đọc `BookingConcession::findByBooking` mọi lần, cả nhánh `existing`/`current`).
- Thuật toán thêm (chèn giữa bước 5 và 6 của M1a — sau khi tính `subtotal` từ ghế, trước khi ghi):
  1. Validate shape (trước transaction, cùng chỗ validate `sessionId`/`userId`): `count($concessions) > 10` ⇒ `INVALID_BOOKING` field=`concessions`; mỗi dòng phải có `concession_id` (int dương) và `quantity` (int 1..20, sai ⇒ field=`quantity`); trùng `concession_id` ⇒ field=`concession_id`. Trả `list<array{concessionId:int,quantity:int}>` đã chuẩn hoá.
  2. Trong transaction, sau khi có `rows` (ghế) và trước khi ghi: nếu normalized concessions không rỗng, `Concession::lockByIds(ids)`; thiếu id hoặc `isActive=false` ⇒ `throw INVALID_BOOKING` field=`concession_id` (D7: throw, rollback toàn bộ).
  3. `concessionRows = [... ['concessionId','sku','name','quantity','unitPriceVnd'=>priceVnd,'lineTotalVnd'=>qty*priceVnd] ...]`; `concessionSubtotal = Σ lineTotalVnd`; `subtotal = seatSubtotal + concessionSubtotal` (thay chỗ tính `subtotal` cũ).
  4. Sau `insertMany` (booking_items): nếu `concessionRows` không rỗng, `BookingConcession::insertMany($bookingId, $concessionRows, $now)` phải bằng `count($concessionRows)`, lệch ⇒ `INCONSISTENT_STATE`.

- [ ] **Step 1 (đỏ): mở rộng `BookingServiceTest`** (dùng `seedConcession()` của Task 1):
  - `testConcessionTotalComputedServerSide` — 1 ghế 75000 + 2 dòng combo (giá 20000 qty 2, giá 35000 qty 1) ⇒ `totalVnd = 75000 + 40000 + 35000 = 150000`; DB: 2 `booking_concessions` đúng `line_total_vnd`; `bookings.subtotal_vnd = total_vnd = 150000`.
  - `testInactiveConcessionRejected` — 1 dòng combo `is_active=0` ⇒ `INVALID_BOOKING` field=`concession_id`; 0 booking, 0 booking_items, 0 booking_concessions, ghế vẫn `held`.
  - `testDuplicateConcessionIdRejected` — 2 dòng cùng `concession_id` ⇒ `INVALID_BOOKING` field=`concession_id`; không chạm DB (so `databaseState()`).
  - `testQuantity21Rejected` — `quantity = 21` ⇒ `INVALID_BOOKING` field=`quantity`; không chạm DB.
  - `testTooManyConcessionLinesRejected` — 11 dòng khác id ⇒ `INVALID_BOOKING` field=`concessions`; không chạm DB.
  - `testUnknownConcessionIdRejected` — id không tồn tại trong `concessions` ⇒ `INVALID_BOOKING` field=`concession_id`; 0 booking.
  - `testNoConcessionsStillWorks` — `$concessions = []` ⇒ hành vi M1a giữ nguyên (`concessions` trả `[]`).
- [ ] **Step 2:** chạy ⇒ đỏ đúng lý do (`INVALID_BOOKING` chưa tồn tại / `concessions` luôn `[]`). **Step 3:** viết. **Step 4:** xanh + regression toàn `BookingServiceTest` cũ (M1a, không đổi hành vi khi `$concessions=[]`).

### Task 3: Guest ownership (đọc/hủy không cần đăng nhập)

**Files:** Create 7, 8; Modify 10 (chữ ký + branch guest tối thiểu), 11 (bỏ gate `login_required` cho current/cancel), 16, 17 (phần current/cancel).

**Interfaces:**
- `BookingAccessPolicy::canAccess(array $booking, ?int $userId, int $sessionId): bool` (static) — `$booking['user_id'] !== null` ⇒ so `(int) $booking['user_id'] === $userId` (userId null ⇒ false); ngược lại so `(int) $booking['session_id'] === $sessionId`.
- `BookingService::current(?int $userId, int $sessionId, string $bookingCode): array`; `BookingService::cancelPending(?int $userId, int $sessionId, string $bookingCode): array{outcome:string,code:string,status:string}`. `ownedBooking()` nội bộ đổi theo, dùng `BookingAccessPolicy::canAccess` thay so sánh `user_id` trực tiếp. `cancelPending` cũng truyền cả hai vào `transaction()` context và vào điều kiện sở hữu trước khi khóa (giữ đúng thứ tự khóa hiện có).
- `createFromHold`: `$userId` đổi `?int` (vị trí tham số không đổi, xem D1). Nhánh resolve contact (đã viết ở Task 2) thêm rẽ nhánh: `$userId === null` ⇒ `$user = null`, không fallback — `$contact['name']`/`$contact['email']` thiếu hoặc rỗng ⇒ `INVALID_BOOKING` field tương ứng ngay (không còn nguồn mặc định); `$userId !== null` giữ nguyên hành vi Task 2 (`LOGIN_REQUIRED` nếu `Users::findById` null). Owner của booking mới ghi `user_id = $userId` (cột đã nullable từ migration 003, không đổi Model).

  _Test HTTP cho guest create thật (gửi `contact` qua form) là việc của Task 4 — Task 3 chỉ cần gọi `BookingService` trực tiếp trong `BookingServiceTest` với `$contact` đủ `name`/`email` để qua được bước resolve, trọng tâm là Review Focus 3 (ownership `current`/`cancelPending`), không phải validate contact._

- [ ] **Step 1 (đỏ): `BookingAccessPolicyTest`** (unit, không DB):
  - `testOwnerMatchesWhenUserIdEqual`, `testOwnerDoesNotMatchDifferentUserId`, `testGuestBookingMatchesSameSessionRegardlessOfCurrentUserId` (booking `user_id=NULL`, `session_id=5`; `canAccess(booking, userId: 9, sessionId: 5)` ⇒ `true` — mô phỏng session đã login sau khi tạo đơn guest), `testGuestBookingDoesNotMatchDifferentSession`, `testUserOwnedBookingNeverMatchesByGuestSession` (booking có `user_id`, gọi với `userId=null, sessionId=booking.session_id` ⇒ `false`).
- [ ] **Step 2–4:** đỏ (class chưa có) → viết `BookingAccessPolicy` → xanh.
- [ ] **Step 5 (đỏ): mở rộng `BookingServiceTest`** (dùng `makeSession()` có sẵn của `HoldFixtureTrait` cho guest, `makeCustomer()` cho user):
  - `testGuestCanReadAndCancelOwnBooking` — guest tạo đơn (qua `createFromHold($guestSessionId, null, $holdCode, contact tối thiểu)`) ⇒ `current(null, $guestSessionId, $code)` đọc được; `cancelPending(null, $guestSessionId, $code)` ⇒ `cancelled`.
  - `testGuestBookingVisibleAfterLoginSameSession` — tạo đơn guest trên session S; `UPDATE user_sessions SET user_id = ? WHERE id = S` (mô phỏng rotate khi login, không gọi `AuthService` thật); `current($newUserId, $S, $code)` vẫn đọc được đúng đơn.
  - `testOtherGuestSessionCannotReadBooking` — session khác (guest hoặc user) gọi `current`/`cancelPending` đơn của session gốc ⇒ `BOOKING_NOT_FOUND`.
  - `testLoggedInUserStillOwnsBySessionIndependentId` (regression M1a) — `current($userId, $anySessionId, $code)` của chính user vẫn đọc được dù `$sessionId` truyền vào khác session tạo đơn (vì `user_id` khớp là đủ) — xác nhận nhánh user không bị thắt theo session.
- [ ] **Step 6–8:** đỏ → viết (đổi chữ ký + `ownedBooking`) → xanh + regression toàn `BookingServiceTest`/`BookingApiTest` (chữ ký đổi, mọi call site current/cancelPending phải sửa theo — cả trong test cũ của M1a).

### Task 4: HTTP guest + combo + idempotency

**Files:** Modify 10 (nối `$contact`/`$claim` thật vào `createFromHold`, `replay()`), 11 (parse `contact`/`concessions`/header, bỏ gate login cho create), 12 (`findById`), 17.

**Interfaces:**
- `BookingService::createFromHold(int $sessionId, ?int $userId, string $holdCode, array $contact = [], array $concessions = [], ?IdempotencyClaim $claim = null): array` — thêm đúng một tham số cuối `$claim` vào chữ ký đã có từ Task 2/3 (resolve/validate contact không đổi lại ở task này). Đây là chữ ký cuối cùng của M1, khớp roadmap.
- `completeClaim(?IdempotencyClaim $claim, int $bookingId, string $outcome): void` (private, khuôn `HoldService::completeClaim`) — gọi ở nhánh `existing` (hold `consumed`) và nhánh `created`, `resourceType = 'booking'`, `outcome === CREATED ? 201 : 200`.
- `BookingService::replay(?int $userId, int $sessionId, int $bookingId, int $httpStatus): array` — `httpStatus` 201→`CREATED`, 200→`EXISTING`, khác ⇒ `LogicException`; `Booking::findById($bookingId)`; null hoặc `!BookingAccessPolicy::canAccess(...)` ⇒ `BookingException::INCONSISTENT_STATE` ("Key idempotency trỏ tới booking không thuộc session."); trả `view()` (không khóa, không transaction).
- `Booking::findById(int $id): ?array` (không khóa, dùng `self::COLUMNS`).
- `BookingController`: thêm `IdempotencyService $idempotency` vào constructor (khuôn `HoldController`); hằng `IDEMPOTENCY_ROUTE = 'POST /api/bookings'`. `create()`: bỏ gate `$session['user_id'] === null ⇒ login_required`, chỉ giữ `$session === null ⇒ 401 no_session`; parse `contact` (`$request->getPost('contact')`, phải là `array` nếu có mặt, else `[]`) và `concessions` (`$request->getPost('concessions')`, phải `array` list, mỗi phần tử `array` có `concession_id`/`quantity` — sai dạng ⇒ 422 `invalid_request`, **không** suy luận field cụ thể ở tầng này, để service trả `invalid_booking`); đọc header `Idempotency-Key` (khuôn `HoldController::create`, cùng `KEY_PATTERN`, sai dạng ⇒ 422 `invalid_idempotency_key`); không có key ⇒ gọi `createFromHold` trực tiếp; có key ⇒ `createIdempotent()` (khuôn `HoldController::createIdempotent`/`createClaimed`/`releaseKey`/`replayed`, canonical hash = `['hold_code'=>…, 'contact'=>['name'=>…,'email'=>…,'phone'=>…], 'concessions'=>$sorted]` với `$sorted` = concessions sort theo `concession_id`).
- `bookingJson()`: thay `'concessions' => []` cứng bằng `array_map` từ `$view['concessions']` → `{name, quantity, unit_price_vnd, line_total_vnd}`.
- `current()`/`cancel()` trong Controller: bỏ gate `login_required`, chỉ cần `$session !== null` (401 `no_session` nếu không), lấy `$userId = $session['user_id'] !== null ? (int) $session['user_id'] : null` và `$sessionId = (int) $session['id']` truyền vào `current()`/`cancelPending()`.

- [ ] **Step 1 (đỏ): mở rộng `BookingApiTest`** (dùng `startGuest()` sẵn có cho guest, `loginCustomer()` sẵn có cho user):
  - Xóa `testGuestSessionIsLoginRequired` (D4 — hành vi cũ bị thay).
  - `testGuestCreateWithContactSucceeds` — guest `POST /api/bookings` với `contact[name]`, `contact[email]` hợp lệ, không combo ⇒ 201; `GET /api/bookings/current` cùng cookie guest đọc lại đúng; đơn khác session guest khác ⇒ 404 `booking_not_found`.
  - `testGuestCreateWithoutContactIs422` — guest không gửi `contact` (hoặc thiếu `email`) ⇒ 422 `invalid_booking`, `field=email` (hoặc `name`); không booking.
  - `testCreateWithComboOverHttp` — user đăng nhập, `concessions[0][concession_id]`, `[0][quantity]` hợp lệ ⇒ 201, `booking.concessions` đúng 1 dòng, `total_vnd` cộng đúng.
  - `testCreateRejectsInactiveComboOverHttp` — combo inactive ⇒ 422 `invalid_booking` field=`concession_id`; không booking.
  - `testCreateWithIdempotencyKeyReplaysSameBooking` — gửi `Idempotency-Key` 2 lần cùng payload (cùng `hold_code`+`contact`+`concessions`) ⇒ lần 1 201, lần 2 200 kèm header `Idempotent-Replayed: true`, cùng `code`; đổi payload cùng key ⇒ 409 `idempotency_key_reused`.
  - `testInvalidIdempotencyKeyFormatIs422` — header sai dạng (ký tự ngoài `[A-Za-z0-9_-]` hoặc <8/>128 ký tự) ⇒ 422 `invalid_idempotency_key`.
  - `testCancelAndCurrentAllowGuestWithoutLogin` (thay `testGuestSessionIsLoginRequired`) — guest tạo đơn rồi `GET current` + `POST cancel` bằng chính cookie đó ⇒ 200 cả hai, không 401.
  - `testNoSessionAtAllIs401` — không cookie nào ⇒ `GET /api/bookings/current` 401 `no_session` (không phải `login_required`).
- [ ] **Step 2:** chạy ⇒ đỏ đúng lý do (gate cũ/route chưa nhận field mới). **Step 3:** viết toàn bộ Interfaces trên. **Step 4:** xanh + regression `BookingApiTest` cũ (M1a, trừ test đã xóa ở D4), `BookingServiceTest`, `HoldApiTest`, `AdminRouteGuardTest`, `StaffRouteGuardTest` (before-hook `/api/bookings` không đổi nhưng Controller constructor đổi).

---

## Verification (mỗi dòng = một runtime xin duyệt riêng trong lượt)

| # | Việc | Đạt khi |
|---|---|---|
| G1 | Git chỉ đọc + tạo branch `feature/m1b-booking-combo-guest` từ HEAD hiện tại = `5d65b1d` (mutation: `git switch -c`) | HEAD = `5d65b1d`, status = baseline A18 (bộ untracked legacy hiện có, không đổi) |
| V1 | Mỗi Task: `php -l` file đổi + PHPUnit file test của Task (đỏ rồi xanh) trong container `app` của verify stack, env `CINEMA_VERIFY_SERVER_UUID` như M1a | đỏ đúng lý do ghi trong step; xanh `OK`, 0 skipped/warning/risky |
| V2 | Regression sau mỗi Task: `tests/Integration/Hold/`, `tests/Integration/Booking/`, `AdminRouteGuardTest`, `StaffRouteGuardTest` | `OK` |
| V3 | Hash host = container cho 18 path | khớp |
| V4 | Full suite mặc định 2 lần (`phpunit.xml`) | cùng số test/assertion, exit 0; số test ≥ 1816 (M1a) + test mới |
| G2 | Git chỉ đọc: status = A18 (+ chênh M1a nếu có) + manifest, R1 = blob 18 path + plan | đúng số dòng tương đương M1a |
| G3 | Sau sub-agent review PASS (không HIGH/MEDIUM mở) + người dùng duyệt: C1 (18 path), C2 (TASKS 8.2 ✅, 8.4 phần `Concession`/`BookingConcession`, HANDOFF) | blob = R1/R2 |

Không migration/seed trên DB dev. Không lifecycle stack dùng chung/dev. Không `docker compose down -v`.

## Chưa kiểm / rủi ro còn lại

- UI `/checkout` (8.3), jsdom, trình duyệt thật.
- `testGuestBookingVisibleAfterLoginSameSession` mô phỏng rotate bằng `UPDATE` trực tiếp, chưa chạy qua `AuthService::login` thật (tích hợp đầy đủ là việc của 8.3/UI khi có form đăng nhập giữa luồng checkout).
- Hai phiên guest đặt cùng lúc trên hai tab khác session không thuộc phạm vi race mới (đã có race B01/B04 ở M1a; M1b không thêm race test riêng cho combo — rủi ro thấp vì combo không tranh chấp tài nguyên giới hạn như ghế).
- Email guest trùng email của user đã đăng ký: không tự gắn đơn guest vào user (đúng theo rủi ro đã ghi ở M1a/roadmap) — chưa có test riêng, giữ nguyên ghi chú rủi ro cũ.

## Self-review

- **Spec coverage:** roadmap M1 phần 8.2 = combo (Task 1, 2), guest owner (Task 3), contact + idempotency (Task 4). Test bắt buộc liên quan 8.2: `testConcessionTotalComputedServerSide`, `testInactiveConcessionRejected`, `testDuplicateConcessionIdRejected`, `testQuantity21Rejected` (Task 2, đúng tên roadmap); `testGuestBookingVisibleAfterLoginSameSession`, `testOtherGuestSessionCannotReadBooking` (Task 3, đúng tên roadmap). `GET /api/concessions` (Task 1) thuộc HTTP interfaces M1. 8.4 phần `Concession`/`BookingConcession` đóng ở Task 1 (model + integration test ràng buộc UQ/CHECK).
- **Type consistency:** `view()` trả `concessions` từ Task 2 trở đi, dùng xuyên Task 3/4; chữ ký `current`/`cancelPending` đổi đúng một lần ở Task 3, Task 4 không đổi lại; `createFromHold` đạt chữ ký cuối cùng ở Task 4, Task 2/3 là bước trung gian có ghi rõ trong Interfaces từng task.
- **Proportion:** không có thân hàm cho thuật toán đã có khuôn ở `HoldController`/`HoldService` (idempotency, replay) — chỉ ghi phần khác biệt (resource type, canonical payload, field validate contact).
