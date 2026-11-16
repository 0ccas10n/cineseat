# M1c — UI `/checkout` (TASK 8.3) Implementation Plan

> **Cho agent thực thi:** vertical slice TDD (skill `tdd`) cho PHP; jsdom harness thật cho JS (skill `run-tests` mục 2). Writer duy nhất là Claude Code (native, không sub-agent) trong phiên hiện tại; review độc lập bằng sub-agent model khác (`repo-code-review` hoặc Agent `model=sonnet`/khác, context mới, chỉ đọc diff + plan) cuối batch trước commit C1 — **chưa qua Codex** (hết quota), ghi rõ trong HANDOFF. Docker/DB/PHPUnit/Git mỗi lần cần duyệt riêng (`AGENTS.md` 6.2); approval trong lượt hiện tại cho phép chạy lặp lại các lệnh đã duyệt trong manifest, không xin lại từng bước.

**Goal:** Trang `GET /checkout?showtime_id=N` cho khách xem lại ghế đang giữ (từ hold có sẵn), chọn combo bắp nước, điền liên hệ, bấm "Đặt vé" (`POST /api/bookings`), sau đó thấy đơn `pending_payment` với đếm ngược theo `server_now` và nút "Hủy đặt vé" (`POST /api/bookings/cancel`). Đóng TASKS 8.3 + 4.4 (tuỳ phần browser checklist — xem Verification G4).

**Architecture:** View là khung tĩnh (không `<?php if ?>`, giống `admin/movies/index.php`) — mọi nội dung động (ghế đang giữ, combo, tóm tắt, đếm ngược) do `public/assets/js/checkout.js` dựng bằng `fetch` + `textContent`/`createElement`, tái dùng 100% API đã có (`/api/holds/current`, `/api/showtime-seats`, `/api/concessions`, `POST /api/bookings`, `GET /api/bookings/current`, `POST /api/bookings/cancel`) — **không thêm API/route mới ngoài trang HTML**. `CheckoutController` (mới) chỉ tra `Showtime::findBookableById` (model đã có từ Task 4.3) để hiển thị tiêu đề suất, không đọc ghế/hold/booking (JS tự lo qua API). Khôi phục sau tải lại trang dùng `sessionStorage` lưu `booking_code` theo `showtime_id` (client-only, không thêm cột/API).

**Tech Stack:** PHP 8.4 MVC thuần (controller/view mới, không Model/Service mới), vanilla JS (không thư viện), PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (DB `cinema_booking_test`), jsdom qua `storage/logs/jsdom/node_modules` trên host (không Docker).

**Spec:** `TASKS.md` 8.3, 4.4; `docs/requirements.md` mục 7.3 (hướng giao diện: tái dùng layout/Bootstrap/quy ước `admin-*.js`, `textContent`, khoá nút khi gửi, `aria-live`). Nền: `ShowtimeController`/`app/Views/showtimes/seats.php`/`public/assets/js/seat-map.js` (Task 4.3, khuôn CSRF/countdown/single-flight-write/lockWrites), `BookingController`/`BookingService` (M1a/M1b, `docs/plans/2026-11-16-m1b-booking-combo-guest.md`), `ConcessionController` (M1b). `tests/JavaScript/AdminMoviesPageTest.mjs` là khuôn cho jsdom test tracked (đọc view thật qua regex thay `<?= $this->escape($x) ?>`, không cần PHP CLI).

**Nền:** HEAD hiện tại = `fc39b65` (M1b đóng, tip `feature/m1b-booking-combo-guest`). Branch mới `feature/m1c-checkout-ui` tách từ HEAD hiện tại. Không migration (không bảng mới).

## Global Constraints

- **View không có `<?php if/foreach ?>` trong phần được JS kiểm thử** — chỉ `<?= $this->escape($var) ?>` cho tiêu đề suất (title, info_line đã gộp sẵn ở Controller); mọi nội dung lặp/điều kiện (ghế, combo, trạng thái) do JS dựng vào container rỗng. Để `tests/JavaScript/CheckoutPageTest.mjs` đọc view thật bằng regex thay thế, không cần PHP CLI/Docker.
- **Không gửi `Idempotency-Key` từ UI** (xem D1) — `writeBusy` khoá nút trong lúc gửi đã chặn double-click; hold bị khoá dưới transaction nên double-submit sau mất mạng không tạo đơn thứ hai (rơi vào `hold_not_active`/`hold_not_found`), chỉ mất trải nghiệm "xem lại đơn cũ" (chấp nhận, ghi ở rủi ro).
- **Không sửa `BookingController`/`BookingService`/API JSON hiện có** — 8.3 chỉ thêm Controller trang + view + JS mới, tái dùng nguyên contract đã có từ M1a/M1b. Sửa gì ngoài file UI mới ⇒ dừng, hỏi người dùng.
- Giá/tổng hiển thị trước khi đặt (ghế + combo tạm tính) **chỉ để xem trước**, không gửi lên server (server tự tính lại dưới khóa, đúng nguyên tắc M1a/M1b).
- `sessionStorage` chỉ lưu `checkout:booking:<showtimeId> = <bookingCode>` (không PII, không giá) — mất khi đổi trình duyệt/thiết bị là giới hạn chấp nhận được (ghi rủi ro), không thêm API "tra cứu theo showtime" để bù.
- Comment tiếng Việt, tên tiếng Anh, PSR-12 (PHP) / quy ước hiện có (JS), không dependency mới, LF.

## Quyết định cần người dùng duyệt

| # | Quyết định | Lý do |
|---|---|---|
| D1 | **Không** gửi `Idempotency-Key` từ `checkout.js` cho `POST /api/bookings`. Double-click đã chặn bằng khoá nút (`writeBusy`, khuôn `seat-map.js`); double-submit sau lỗi mạng không tạo đơn trùng (hold đã bị khoá/tiêu thụ dưới transaction) nhưng sẽ báo lỗi "hold không còn hiệu lực" thay vì tự hiển thị lại đơn cũ. | Giảm độ phức tạp UI đáng kể (không cần sinh/lưu/làm mới key qua vòng đời trang); đây là tiện nghi UX chứ không phải yêu cầu đúng đắn — có thể bổ sung batch sau nếu cần. |
| D2 | Khôi phục trạng thái "đã đặt vé" sau khi tải lại trang (hoặc back/forward) dùng `sessionStorage` (client-only). Không có mã lưu/API lỗi ⇒ coi như chưa đặt vé, quay về bước xem hold. | Tránh thêm API/route mới; đủ cho MVP một tab/một trình duyệt — khớp Q "Vé của tôi" (M4/M5) sẽ là nơi tra cứu đầy đủ sau này. |
| D3 | Trang `/checkout` liên kết **một chiều** từ `#hold-panel` của `showtimes/seats.php` (nút "Tiếp tục thanh toán" xuất hiện khi đang giữ ghế, trỏ `/checkout?showtime_id=<id>`) — thêm đúng 1 nút + 1 dòng JS vào `seat-map.js` (`renderHold()`), không đổi hành vi giữ/đổi/bỏ giữ hiện có. | Không có lối vào thì `/checkout` không thể dùng được từ luồng thật; thay đổi tối thiểu, chỉ thêm hiển thị, không đổi logic hold. |
| D4 | Input liên hệ (`name`/`email`/`phone`) **luôn để trống mặc định**, kể cả khi đã đăng nhập — JS không gọi API nào để lấy hồ sơ user điền sẵn. Trống khi gửi ⇒ server tự lấy từ `users` (đã có ở M1b `resolveContact`); JS chỉ bỏ field rỗng khỏi payload (không gửi `contact[name]=''`) để không bị hiểu nhầm là "đổi thành rỗng". | Không có API "hồ sơ user hiện tại" sẵn dùng; thêm API mới cho 3 trường điền sẵn không cân xứng với lợi ích (server đã tự lấy mặc định đúng). |
| D5 | Hết giờ giữ ghế (Phase A) hoặc hết giờ thanh toán (Phase B) ⇒ khoá nút, hiện liên kết quay lại `/showtimes/seats?showtime_id=N`, **không** tự gọi lại API để "hồi sinh" (khác `seat-map.js` vốn có thể giữ lại ở cùng trang). | `/checkout` không tạo hold mới được (không có nút chọn ghế); quay lại trang chọn ghế là lối thoát duy nhất hợp lý khi hết giờ. |

## Review Focus

1. **Giá hiển thị trước khi đặt khác giá server tính** — tổng xem trước (ghế + combo) chỉ là tạm tính từ dữ liệu client đọc qua API công khai; khi submit, JS **không** gửi `unit_price_vnd`/`total_vnd` nào (đã bị `FORBIDDEN_FIELDS` chặn từ M1a/M1b, JS chỉ gửi `concession_id`+`quantity`). Test: `testSubmitDoesNotSendAnyPriceField` (Task 2).
2. **Double-click "Đặt vé" tạo hai request** — nút phải khoá ngay sau click đầu, request thứ hai không được gửi tới khi request đầu chưa xong. Test: `testDoubleClickSubmitSendsOneRequest` (Task 2).
3. **Hết giờ giữ ghế khi đang điền form** — đếm ngược về 0 phải khoá nút Đặt vé và hiện lối quay lại chọn ghế, không cho gửi ngầm request với hold đã chết. Test: `testHoldCountdownEndedLocksSubmit` (Task 2).
4. **Tải lại trang sau khi đã đặt vé** — phải phục hồi đúng đơn qua `sessionStorage` + `GET /api/bookings/current`, không rơi về màn hình "chưa giữ ghế" dù hold gốc đã bị tiêu thụ. Test: `testReloadAfterCreateResumesBookingPhase` (Task 3).
5. **Hủy đơn rồi bấm hủy lần nữa / đơn đã hết hạn** — nút Hủy phải khoá trong lúc gửi; lỗi `booking_not_cancellable`/`booking_expired` phải cập nhật đúng trạng thái hiển thị, không lặp gửi. Test: `testCancelAfterAlreadyCancelledShowsCurrentStatus` (Task 3).

---

## Manifest (C1 = 7 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Controllers/CheckoutController.php` | A | 1 |
| 2 | `app/Views/booking/checkout.php` | A | 1 |
| 3 | `routes/web.php` | M | 1 |
| 4 | `tests/Integration/Booking/CheckoutPageTest.php` | A | 1 |
| 5 | `public/assets/js/checkout.js` | A | 2–3 |
| 6 | `tests/JavaScript/CheckoutPageTest.mjs` | A | 2–3 |
| 7 | `public/assets/js/seat-map.js` | M | 3 (D3 — thêm nút liên kết) |
| — | `docs/plans/2026-11-16-m1c-checkout-ui.md` | A | plan |

Ngoài manifest ⇒ dừng, hỏi người dùng. Không sửa `BookingController`/`BookingService`/`ConcessionController`/routes ngoài 1 route GET mới/migration/`docs/database-design.md`.

---

### Task 1: Trang khung + Controller (PHP, TDD)

**Files:** Create 1, 2, 4; Modify 3.

**Interfaces (Produces):**
- `CheckoutController::index(Request $request): Response` — khuôn **chính xác** `ShowtimeController::seatsPage()`: validate `showtime_id` (cùng regex `/^[1-9][0-9]{0,18}$/` + miền int64, cùng hằng `MAX_ID`), `showtime_id` sai/thiếu ⇒ `Response::notFound(...)` (view `errors/404`); `Showtime::findBookableById($id, $asOf)` null ⇒ 404; lỗi DB (`PDOException`/`Throwable`) ⇒ `Response::serviceUnavailable(...)` (view `health/unavailable`), `error_log('[checkout.page] ...')`. **Không** đọc `ShowtimeSeat`/`SeatHold`/`Booking` — trang chỉ cần tiêu đề, phần còn lại do JS tải qua API.
- `prepareShowtime(array $showtime): array{id:int,title:string,info_line:string}` — `title` = `movie_title_snapshot`; `info_line` = ghép `starts_at_display` (dùng lại `displayTime()` của `ShowtimeController` — copy nguyên hàm private vào class mới, **không** tạo trait/helper dùng chung mới vì chỉ 2 chỗ dùng và không có nơi thứ ba trong phạm vi batch này), `cinema_name`, `"Phòng {room_code}"`, `format`, `language`, nối bằng `' · '`, **bỏ phần tử rỗng** (khác `seats.php` vốn dùng `<?php if ?>` trong view — ở đây gộp sẵn thành 1 chuỗi để view không cần điều kiện).
- View `booking/checkout.php` — khung tĩnh (breadcrumb → Trang chủ/Thanh toán, `<h1>Xác nhận đặt vé</h1>`, 2 dòng `<?= $this->escape(...) ?>` cho `title`/`info_line`, `#checkout-message[aria-live=polite]`, `#checkout-panel[data-showtime-id][data-bookings-api=/api/bookings][data-holds-api=/api/holds][data-concessions-api=/api/concessions]` chứa `#checkout-status`, `#checkout-countdown[hidden]`, `#checkout-seats`, `#checkout-concessions`, `#checkout-contact` (3 input tĩnh `contact-name`/`contact-email`/`contact-phone`, label + `maxlength` khớp server: 150/254/20), `#checkout-summary`, nút `#checkout-submit[hidden]` + `#checkout-cancel[hidden]`), nạp `<script src="/assets/js/checkout.js" defer>`. **Không** `<?php if/foreach ?>` nào trong file (Global Constraints).
- Route: `$router->get('/checkout', ...)` đăng ký cạnh `GET /showtimes/seats` — public, KHÔNG rơi vào before-hook `/api/holds`/`/api/bookings` (path không khớp prefix nào).

- [ ] **Step 1 (đỏ): `CheckoutPageTest`** (khuôn `ShowtimeSeatsIntegrationTest` — Router thật, MySQL thật, fixture riêng transaction+ROLLBACK, guard tên DB):
  - `testValidShowtimeRendersCheckoutShell` — suất `open` hợp lệ ⇒ 200, body chứa `data-showtime-id="<id>"`, `data-bookings-api="/api/bookings"`, tiêu đề phim, 3 input liên hệ (`id="contact-name"` …), **không** chứa chuỗi `<?php` (view render sạch).
  - `testMissingShowtimeIdIs404`, `testInvalidShowtimeIdIs404` (`showtime_id=abc`), `testShowtimeNotOnSaleIs404` (status `draft`/sales đóng) — cùng khuôn `ShowtimeSeatsIntegrationTest`.
  - `testPageDoesNotLoadSessionOrSetCookie` — không cookie gửi lên ⇒ response không có `Set-Cookie`, 0 dòng `user_sessions` mới (khuôn test tương tự ở `ShowtimeSeatsIntegrationTest`/`4.3`).
- [ ] **Step 2:** chạy ⇒ đỏ (route 404 toàn bộ, class chưa có). **Step 3:** viết Controller + view + route. **Step 4:** xanh + regression `tests/Integration/Showtime/` (route khác không đổi).

### Task 2: `checkout.js` — Phase A (xem hold, chọn combo, đặt vé)

**Files:** Create 5, 6 (file mới, viết dần qua Task 2–3).

**Interfaces:**
- Đọc `#checkout-panel` (`data-showtime-id`, `data-bookings-api`, `data-holds-api`, `data-concessions-api`); không có panel ⇒ `return` sớm (khuôn `seat-map.js`).
- `loadHold()`: `GET {holds-api}/current?showtime_id=<id>` (KHÔNG `start=1` — trang không tự tạo session). Lấy `csrf_token`/`csrf_header`/`hold`/`server_now`.
  - `csrf_token === null` (chưa từng có session) ⇒ phase `no-hold`: `#checkout-status` = "Bạn chưa giữ ghế nào cho suất này.", hiện liên kết `Chọn ghế` trỏ `/showtimes/seats?showtime_id=<id>`, ẩn mọi control khác, dừng (không gọi `showtime-seats`/`concessions`/`bookings/current`).
  - Có session: đọc `sessionStorage.getItem('checkout:booking:' + showtimeId)`; có mã ⇒ gọi `GET {bookings-api}/current?code=<mã>` (Task 3 xử lý nhánh này đầy đủ; Task 2 chỉ cần nhánh KHÔNG có mã lưu, hoặc API trả lỗi thì coi như không có — rơi tiếp xuống nhánh dưới).
  - `hold === null` ⇒ phase `no-hold` (như trên, khác thông điệp: "Lượt giữ ghế đã hết hoặc không có.").
  - `hold !== null` ⇒ phase `review`: lưu `holdCode`/`seatIds`/`expiresMs`/`offsetMs` (parse giống `seat-map.js` `setHold()`), bắt đầu đếm ngược, gọi tiếp `loadSeatDetails()` + `loadConcessions()`.
- `loadSeatDetails()`: `GET /api/showtime-seats?showtime_id=<id>` (hằng, không qua `data-*` — endpoint cố định như `seat-map.js`), lọc `seats` theo `hold.seatIds`, dựng `#checkout-seats` (danh sách `code` + `price_vnd`, `textContent`), tính `seatSubtotal`.
  - Ghế trong hold không còn xuất hiện trong payload (hiếm, dọn dẹp đồng thời) ⇒ hiện cảnh báo nhẹ, dùng `price_vnd = 0`/code `'?'` cho dòng đó — **không chặn submit** (server là nguồn sự thật cuối, client chỉ xem trước).
- `loadConcessions()`: `GET {concessions-api}` → dựng `#checkout-concessions`: mỗi dòng `name` + `price_vnd` + stepper (`button -`, `span` số lượng, `button +`), giới hạn client 0–20/dòng và tối đa 10 dòng có `quantity > 0` (khớp server, chỉ để phản hồi nhanh — server vẫn là nguồn sự thật). Đổi số lượng ⇒ gọi `renderSummary()`.
- `renderSummary()`: `#checkout-summary` = tổng xem trước (`seatSubtotal + Σ qty*price`), kèm chú thích "(giá tạm tính, xác nhận ở bước tiếp theo)".
- `submitBooking()`: khoá nút (`writeBusy`, khuôn `runWrite`/`lockWrites` của `seat-map.js`, **không** `Idempotency-Key` theo D1); `ensureToken()` không cần (đã có token từ `loadHold`, không `start=1`); POST `{bookings-api}` form-urlencoded: `hold_code=<holdCode>`, `contact[name]`/`contact[email]`/`contact[phone]` **chỉ khi input không rỗng sau trim** (D4), `concessions[i][concession_id]`/`concessions[i][quantity]` cho mỗi dòng `quantity > 0`; header CSRF (`csrfHeader`/`csrfToken`), **không** field giá nào (Review Focus 1).
  - 200/201 + `ok:true` ⇒ `onBookingCreated(payload)` (Task 3 hoàn thiện phần hiển thị Phase B; Task 2 chỉ cần: lưu `sessionStorage`, set `phase = 'created'`, dừng đếm ngược hold).
  - Lỗi ⇒ `handleCreateFailure(result)`: `401/403` ⇒ `csrfToken=null` + khoá vĩnh viễn kèm liên kết tải lại; `commit_outcome_unknown` (503) ⇒ khoá vĩnh viễn, thông điệp "chưa rõ đã ghi hay chưa, đừng bấm lại"; `hold_not_found`/`hold_not_active`/`hold_expired` (404/410) ⇒ phase `no-hold` + liên kết `/showtimes/seats?...`; `showtime_not_on_sale` (409) ⇒ khoá vĩnh viễn; `invalid_booking` (422) ⇒ đọc `field`, nếu `name`/`email`/`phone` thì focus input tương ứng + thông điệp theo field, khác thì thông điệp chung "Lựa chọn đồ ăn không hợp lệ"; `429` ⇒ thông điệp "thao tác quá nhiều lần"; mạng lỗi (`fetch` reject) ⇒ khoá vĩnh viễn kèm "đừng bấm lại, tải lại trang"; còn lại ⇒ thông điệp chung, **mở lại nút** (không khoá vĩnh viễn — lỗi tạm thời được phép thử lại, khuôn `handleWriteFailure` nhánh mặc định của `seat-map.js`).
- Đếm ngược hold (Phase A): tái dùng đúng thuật toán `parseTime`/`startCountdown`/`tick` của `seat-map.js` (copy, không import chung — hai file độc lập, không tạo module/bundle mới). Về 0 ⇒ `stopCountdown()`, phase `no-hold`, thông điệp "Hết giờ giữ ghế." + liên kết quay lại (D5 — **không** tự gọi lại API như `seat-map.js`).

- [ ] **Step 1 (đỏ): `tests/JavaScript/CheckoutPageTest.mjs`** (khuôn `AdminMoviesPageTest.mjs` — đọc `app/Views/booking/checkout.php` thật qua regex thay `<?= $this->escape($x) ?>`, KHÔNG cần PHP CLI; `fetch` giả theo route, `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/CheckoutPageTest.mjs`):
  - `testNoHoldShowsLinkBackToSeatPage` — `csrf_token:null,hold:null` ⇒ `#checkout-status` báo chưa giữ ghế, có link `/showtimes/seats?showtime_id=<id>`, không gọi `showtime-seats`/`concessions`.
  - `testReviewPhaseRendersSeatsAndCombos` — hold 2 ghế + concessions 2 món ⇒ `#checkout-seats`/`#checkout-concessions` đúng nội dung (`textContent`, không `innerHTML` từ dữ liệu), nút Đặt vé hiện.
  - `testComboStepperUpdatesSummary` — bấm `+` 2 lần trên 1 món ⇒ `#checkout-summary` cộng đúng giá, bấm `-` về 0 ⇒ dòng đó không tính vào payload submit.
  - `testSubmitDoesNotSendAnyPriceField` (Review Focus 1) — submit có combo ⇒ body POST **không** chứa khoá `price_vnd`/`unit_price_vnd`/`total_vnd`/`seat_ids`/`quantity` trần (chỉ `concessions[i][quantity]` lồng, đúng tên khoá), có `hold_code`, **không** header `Idempotency-Key` (D1).
  - `testDoubleClickSubmitSendsOneRequest` (Review Focus 2) — bấm 2 lần liên tiếp trước khi response đầu về ⇒ đúng 1 `POST {bookings-api}`, nút bị `disabled` trong lúc gửi.
  - `testGuestNameOmittedWhenBlank` (D4) — để trống `contact-name` ⇒ body POST không có `contact[name]`; điền `"Khách"` ⇒ có `contact[name]=Khách`.
  - `testHoldCountdownEndedLocksSubmit` (Review Focus 3) — hold `expires_at` rất gần, chờ qua mốc (giả lập như `seat-hold.harness.mjs` mục 11, không cần fake timer thật) ⇒ nút Đặt vé bị ẩn/disabled, thông điệp "Hết giờ giữ ghế", link quay lại hiện.
  - `testInvalidBookingFieldFocusesInput` — submit nhận lỗi 422 `invalid_booking` field=`email` ⇒ `document.activeElement` là `#contact-email`, thông điệp nhắc đúng trường.
  - `testHoldNotActiveOnSubmitReturnsToNoHold` — submit nhận 410 `hold_expired` ⇒ chuyển phase `no-hold`, hiện link quay lại.
  - `testNetworkErrorLocksSubmitPermanently` — `fetch` reject ⇒ nút bị khoá vĩnh viễn, thông điệp "đừng bấm lại".
- [ ] **Step 2:** chạy ⇒ đỏ (file JS chưa tồn tại/`require` lỗi, exit 2 → sửa test đọc đúng path rồi chạy lại ra đỏ đúng lý do thiếu hành vi). **Step 3:** viết `checkout.js` (chỉ Phase A — `no-hold`/`review`, chưa `created`). **Step 4:** xanh.

### Task 3: `checkout.js` — Phase B (đơn pending_payment, đếm ngược, hủy, phục hồi)

**Files:** Modify 5, 6; Modify 7 (D3 — nút liên kết ở `seats.php`'s hold panel qua `seat-map.js`).

**Interfaces:**
- `onBookingCreated(payload)` hoàn thiện: `sessionStorage.setItem('checkout:booking:' + showtimeId, payload.booking.code)`; dừng đếm ngược hold; ẩn `#checkout-concessions` (phần sửa) + input liên hệ (đổi placeholder sang readonly tóm tắt — dùng `disabled` trên 3 input, **không xoá** để giữ giá trị đã nhập hiển thị lại nếu cần); dựng lại `#checkout-seats`/`#checkout-summary` từ `payload.booking.items`/`concessions`/`total_vnd` (nguồn server, không còn dùng số xem trước); hiện mã đơn (`#checkout-status` = "Đơn {code} — chờ thanh toán."); bắt đầu đếm ngược theo `payload.booking.expires_at`/`payload.server_now` (cùng thuật toán, `remainingMs()` dùng mốc mới); hiện `#checkout-cancel`, ẩn `#checkout-submit`.
- `loadHold()` mở rộng nhánh "có mã lưu": `GET {bookings-api}/current?code=<mã>` — 200 `ok:true` ⇒ gọi thẳng `renderCreatedPhase(payload)` (tách từ `onBookingCreated`, dùng chung), **bỏ qua** việc gọi `holds/current`/`showtime-seats`/`concessions` (đơn đã có đủ dữ liệu từ `booking.items`/`concessions`); lỗi bất kỳ (404/410/401 đều coi là "không phục hồi được") ⇒ `sessionStorage.removeItem(...)`, tiếp tục luồng `loadHold()` bình thường (gọi `holds/current` không `start`) để vào Phase A/`no-hold`.
- `cancelBooking()`: khoá nút (`writeBusy`); POST `{bookings-api}/cancel` (`code=<bookingCode>`, header CSRF — token lấy từ `loadHold()`/`bookings/current` không có `csrf_token`, nên nếu vào thẳng Phase B qua phục hồi, phải gọi `GET {holds-api}/current?showtime_id=<id>` (không `start`) MỘT LẦN để lấy `csrf_token` trước khi cho phép hủy — vì chỉ hold endpoint trả token; lưu lại, không gọi lặp lại mỗi lần hủy).
  - 200 `ok:true` ⇒ `sessionStorage.removeItem(...)`, dừng đếm ngược, `#checkout-status` = "Đã hủy đặt vé.", ẩn nút Hủy, hiện link `/showtimes/seats?showtime_id=<id>`.
  - Lỗi ⇒ `handleCancelFailure`: `booking_not_found` (404) ⇒ coi như đã mất hiệu lực, xoá storage, thông điệp "Đơn không còn tồn tại."; `booking_not_cancellable`/`booking_expired` (409/410) ⇒ gọi lại `GET {bookings-api}/current?code=...` để hiện ĐÚNG trạng thái hiện tại (Review Focus 5 — không tự suy đoán), cập nhật UI theo `status` thật; `401/403`/`commit_outcome_unknown`/mạng lỗi ⇒ khoá vĩnh viễn (khuôn như `submitBooking`).
- Đếm ngược Phase B về 0 ⇒ `stopCountdown()`, gọi lại `GET {bookings-api}/current?code=...` một lần để lấy trạng thái hiệu lực thật (khuôn `view()`/`replay()` phía server đã tự hạ `pending_payment` quá hạn thành `expired` khi trả JSON — **không** tự gán `expired` ở client), cập nhật hiển thị theo `status` trả về, ẩn nút Hủy nếu không còn `pending_payment`.
- `seat-map.js` (D3): `renderHold()` thêm — khi `hold !== null`, hiện (bỏ `hidden`) một liên kết `<a>` (dựng một lần bằng `document.createElement`, chèn cạnh `#hold-submit`/`#hold-release` trong `#hold-panel`, KHÔNG sửa view `seats.php`) trỏ `/checkout?showtime_id=<showtimeId>`, text "Tiếp tục thanh toán"; `hold === null` ⇒ ẩn liên kết. Không đổi hành vi giữ/đổi/bỏ giữ nào khác.

- [ ] **Step 1 (đỏ): mở rộng `CheckoutPageTest.mjs`**:
  - `testReloadAfterCreateResumesBookingPhase` (Review Focus 4) — set `sessionStorage` sẵn 1 mã, boot lại trang (route `bookings/current` trả đơn `pending_payment` thật) ⇒ vào thẳng Phase B, hiện đúng `total_vnd`/items/concessions từ payload, **không** gọi `holds/current?showtime_id=...&start` hay `showtime-seats`/`concessions` nào.
  - `testReloadWithStaleStoredCodeFallsBackToHoldPhase` — `bookings/current` trả 404 `booking_not_found` ⇒ `sessionStorage` bị xoá, rơi về gọi `holds/current` bình thường (Phase A/`no-hold` tuỳ fixture).
  - `testCancelSucceedsAndClearsState` — Phase B, bấm Hủy ⇒ đúng 1 POST `/cancel`, sau đó `sessionStorage` không còn mã, UI hiện "Đã hủy".
  - `testCancelAfterAlreadyCancelledShowsCurrentStatus` (Review Focus 5) — POST `/cancel` trả 409 `booking_not_cancellable` ⇒ gọi lại `GET current`, UI hiện đúng `status` trả về (vd `cancelled`), không lặp gửi `/cancel` lần hai tự động.
  - `testBookingCountdownEndedRefetchesStatus` — đếm ngược Phase B về 0 ⇒ gọi `GET current` đúng 1 lần, cập nhật UI theo `status` trả về (`expired`).
  - `testDoubleClickCancelSendsOneRequest` — khuôn test 2 của submit, áp cho nút Hủy.
  - `testSeatMapShowsContinueLinkWhenHolding` (D3, chạy trong cùng file hoặc file riêng `tests/JavaScript/SeatMapCheckoutLinkTest.mjs` nếu tách gọn hơn — quyết định lúc viết, không đổi scope) — `seat-map.js` thật trong jsdom, hold active ⇒ link "Tiếp tục thanh toán" hiện đúng `href`; `hold === null` ⇒ ẩn.
- [ ] **Step 2:** chạy ⇒ đỏ. **Step 3:** viết phần còn lại `checkout.js` + đoạn thêm vào `seat-map.js`. **Step 4:** xanh + regression toàn bộ jsdom cũ (`seat-map.js` đổi ⇒ chạy lại `storage/logs/jsdom/harness.mjs` + `seat-hold.harness.mjs` thủ công, dù không tracked, để không vỡ hành vi hold hiện có).

---

## Verification (mỗi dòng = một runtime xin duyệt riêng trong lượt)

| # | Việc | Đạt khi |
|---|---|---|
| G1 | Git chỉ đọc + tạo branch `feature/m1c-checkout-ui` từ HEAD hiện tại = `fc39b65` (mutation: `git switch -c`) | HEAD = `fc39b65`, status = baseline hiện có (không đổi) |
| V1 | Task 1: `php -l` 2 file PHP mới + PHPUnit `CheckoutPageTest` (đỏ rồi xanh) trong container `app` verify stack, env `CINEMA_VERIFY_SERVER_UUID` như M1b | đỏ đúng lý do; xanh `OK`, 0 skipped/warning/risky |
| V2 | Task 2–3: `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/CheckoutPageTest.mjs` (+ file tách D3 nếu có) trên host, không Docker | đỏ đúng lý do từng step; xanh exit 0, in đủ `N/N checks` |
| V3 | Regression sau Task 3: `tests/Integration/Showtime/`, `tests/Integration/Booking/`, `tests/Integration/Hold/`; jsdom thủ công `storage/logs/jsdom/harness.mjs` + `seat-hold.harness.mjs` (chạy lại thủ công, không tracked, chỉ để không vỡ hành vi — cần `render-seat-view.php` tạo lại `out/seats.html` nếu đã mất) | đều `OK`/exit 0 |
| V4 | Hash host = container cho 2 file PHP mới + file PHP sửa (route) | khớp |
| V5 | Full suite PHPUnit mặc định 2 lần (`phpunit.xml`) | cùng số test/assertion, exit 0; số test ≥ mốc M1b + test mới |
| G2 | Git chỉ đọc: status = baseline + manifest, R1 = blob 7 path + plan | đúng |
| G3 | Sau sub-agent review PASS (không HIGH/MEDIUM mở) + người dùng duyệt: C1 (7 path), C2 (TASKS 8.3, HANDOFF) | blob = R1/R2 |
| G4 | **Browser checklist thật** (ngoài phạm vi agent tự làm — cần container tạm expose cổng + người dùng xem, khuôn các lần trước ở `cb-browsercheck-*`) — giữ ghế → `/checkout` → điền liên hệ → chọn combo → đặt vé → thấy đếm ngược → hủy; màn hình 375px; bàn phím | Người dùng xác nhận đạt. **8.3/4.4 chỉ đóng hẳn sau bước này** — nếu không chạy trong lượt này, TASKS ghi 🟡 kèm lý do, không ghi ✅. |

Không migration/seed trên DB dev. Không lifecycle stack dùng chung/dev. Không `docker compose down -v`.

## Chưa kiểm / rủi ro còn lại

- **D1 (không Idempotency-Key) — SỬA sau review độc lập (HIGH H1 + MEDIUM M1):** mô tả gốc ("sessionStorage đã có nếu request đầu thật sự thành công") SAI — `setItem` chỉ chạy khi có response, nên lỗi mạng/`commit_outcome_unknown` làm mất hẳn khả năng thấy lại đơn (hold đã bị `consumed`, giữ ghế tới 600s mà không ai thấy). Đã thêm `checkout:pending-hold:<showtimeId>` lưu `hold_code` NGAY TRƯỚC khi POST; tải lại trang khi hold không còn active sẽ tự gửi lại ĐÚNG `hold_code` đó — server coi hold `consumed` là an toàn, trả lại đúng đơn đã tạo (`BookingService::createFromHold` dòng ~127-136), không tạo đơn/trừ ghế lần hai. Đồng thời sửa H1: đọc lại đơn (dù qua `sessionStorage` hay qua phục hồi) không còn mặc định "chờ thanh toán" — `applyBookingStatus()` luôn hiện đúng trạng thái THẬT từ server (kể cả đã hủy/hết hạn), nên không còn kẹt ở trạng thái sai. Test: `CheckoutPageTest.mjs` #17 (H1), #18 (M1).
- **D2 (sessionStorage) — SỬA một phần sau review (MEDIUM M2):** lỗi tạm thời (503/mạng) khi đọc lại đơn đã lưu KHÔNG còn tự xoá `sessionStorage` (chỉ xoá khi server xác nhận 404 `booking_not_found`) — tránh mất khả năng phục hồi vì một lần lỗi thoáng qua. Giới hạn gốc (mất khi đổi trình duyệt/thiết bị/xoá dữ liệu site; không có "Vé của tôi") vẫn còn, chấp nhận cho milestone này. Test: `CheckoutPageTest.mjs` #19 (M2).
- Review độc lập (Opus, static, không chạy runtime) còn 4 LOW đã sửa trong cùng batch: `fetchBookingCurrent` thiếu `.catch` (L1, gộp vào sửa M2); lỗi mạng/503 trên `holds/current` báo nhầm "chưa giữ ghế nào" thay vì "chưa tải được" (L3, test #20); đếm ngược hold không bị dừng khi khoá vĩnh viễn nên tự đè thông báo khoá bằng "Hết giờ giữ ghế" (L5, test #21); `refreshBookingStatus` không làm mới mốc hết hạn khi đơn vẫn `pending_payment` sau khi hỏi lại (L2, gộp vào sửa H1/`applyBookingStatus`). 2 LOW còn lại chỉ là lưu ý (không sửa, theo đúng khuyến nghị reviewer — "harmless"): L4 (nhánh 429 hiện chưa thể chạm tới vì `/api/bookings` chưa có rate limit theo route; giới hạn 10 dòng combo phía client theo Task 2 của plan gốc không được cài vì server đã chặn, client chỉ cắt 0-20/dòng).
- Chưa kiểm tra trình duyệt thật (G4) trong lượt này nếu không được duyệt mở container tạm.
- `seat-hold.harness.mjs`/`storage/logs/jsdom/harness.mjs`/`render-seat-view.php` không tracked (gitignore) — nếu đã bị dọn giữa các phiên, Task 3 Step 4 cần dựng lại trước khi chạy hồi quy JS thủ công; không chặn commit nếu không dựng lại được (chỉ ghi rõ "chưa chạy hồi quy JS thủ công" thay vì bịa kết quả).
- Email khách trùng tài khoản đã đăng ký: không tự gắn đơn guest vào user (giữ nguyên rủi ro đã ghi từ M1a/M1b).
- Combo đổi giá/ngừng bán giữa lúc khách đang ở `/checkout` xem trước: client không tự làm mới danh sách combo định kỳ; submit vẫn đúng (server tự khoá/tính lại), chỉ có thể lệch phần "xem trước" tới khi submit.

## Self-review

- **Spec coverage:** TASKS 8.3 yêu cầu "form liên hệ, chọn combo, đếm ngược theo `server_now`, hủy" — Task 1 (khung trang), Task 2 (form liên hệ + combo + đặt vé + đếm ngược hold), Task 3 (đếm ngược booking + hủy + phục hồi) phủ đủ cả bốn. 4.4 ("Xác nhận đặt vé, lưu DB") đã thực hiện ở M1a/M1b (service/API); 8.3 chỉ còn phần UI — đóng 4.4 cùng lúc với 8.3 (G4).
- **Không trùng lặp API:** không thêm route/Model/Service nào — toàn bộ dữ liệu động đọc qua 5 API đã có từ M1a/M1b/F1a/Task 4.3; chỉ 1 route HTML mới (`GET /checkout`) + 1 Controller mỏng tái dùng `Showtime::findBookableById` sẵn có.
- **Proportion:** không viết lại thuật toán đếm ngược/khoá-ghi-đơn-luồng — copy nguyên khuôn đã kiểm chứng ở `seat-map.js` (Task 4.3) thay vì tạo trừu tượng dùng chung mới (2 file độc lập là chấp nhận được ở quy mô này, tránh module/bundler mới ngoài quy ước dự án).
- **Test tracked vs scratch:** khác `seat-hold.harness.mjs` (chưa từng được promote lên `tests/JavaScript/`), batch này viết `CheckoutPageTest.mjs` **tracked ngay từ đầu** theo đúng khuôn `AdminMoviesPageTest.mjs` — tránh lặp lại khoảng trống "có bằng chứng N/N nhưng không có file test nào trong git" đã thấy ở lịch sử Task 4.3.
