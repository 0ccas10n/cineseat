# Thiết kế lại giao diện admin — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Đổi giao diện quản trị và staff sang dashboard tối giản nền sáng kiểu Linear/Vercel/Stripe, thêm tổng quan có biểu đồ 7 ngày và lịch suất chiếu theo phòng × giờ. Không đổi logic ghi và API ghi.

**Architecture:** Giữ Blade + Bootstrap 5 + JS thuần như hiện tại (người dùng chốt 03/12/2026: shadcn/ui là React nên không dùng). Token kiểu shadcn viết lại trong `admin.css`. Hành vi dùng chung (menu "…", sắp xếp cột, drawer) nằm trong một file `admin-ui.js` tự gắn vào markup có sẵn, nên các file JS từng trang gần như không đổi. Dữ liệu còn thiếu lấy bằng truy vấn **chỉ đọc** mới (người dùng chốt "Thêm truy vấn đọc").

**Tech Stack:** Laravel 13, PHP 8.4, MySQL 8.4, Blade, Bootstrap 5.3.3 (CDN), Bootstrap Icons 1.11.3, JS thuần. Test: PHPUnit 10.5 trong stack verify, jsdom trên host (`NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/<file>.mjs`).

**Spec:** Yêu cầu người dùng trong chat 03/12/2026 (chép ở mục "Spec" cuối file) và các câu trả lời đã chốt.

## Global Constraints

- Nền trang `#F9FAFB`, bề mặt `#FFFFFF`, chữ `#111827`, viền `#E5E7EB`, chữ phụ `#6B7280` (đạt 4,5:1 trên trắng).
- Màu nhấn `#E50914` **chỉ** cho nút chính (`.btn-primary`); link, focus, tab đang chọn, sidebar đang chọn dùng xám đậm `#111827`.
- Font Be Vietnam Pro (đã nạp ở `layouts/partials/assets.blade.php`), chữ nội dung 14px, bảng dày thông tin.
- Viền 1px thay bóng đổ; bo góc 8px. Không gradient, không emoji, không minh họa trang trí.
- Bố cục chạy tốt ở 1366 px; dưới 992 px sidebar thành offcanvas như hiện tại.
- Không thêm CDN hoặc thư viện (biểu đồ vẽ bằng SVG trong JS), nên CSP ở `SecurityHeaders` không đổi.
- Không đổi API ghi, không đổi hành vi nghiệp vụ. API đọc chỉ được **thêm** trường hoặc tham số tùy chọn; response cũ giữ nguyên.
- Dữ liệu động chỉ ghi DOM bằng `textContent`/`createElement` (quy ước sẵn có của mọi file admin JS).
- Sidebar theo trang đang có, không thêm mục Khách hàng/Khuyến mãi: Tổng quan, Phim, Suất chiếu, Phòng chiếu, Đơn vé, Thanh toán, Giá vé, Bắp nước, Check-in, Mail lỗi, Nhật ký.
- Phần `content` của các view admin không có `@if`/`@foreach`: test jsdom đọc thẳng file view (`tests/JavaScript/Admin*PageTest.mjs`). View mới giữ quy ước này.
- "Xóa" trong admin là thao tác mềm có sẵn (lưu trữ phim, hủy suất nháp, ngừng quy tắc giá, ngừng bán món). Không thêm xóa cứng.

## Review Focus

1. Tổng quan khi chưa có rạp nào (`cinemas` rỗng): 4 thẻ hiện "—", biểu đồ và bảng hiện trạng thái trống, không lỗi JS. Test ở Task 4.
2. Lịch suất chiếu với suất qua nửa đêm giờ rạp (bắt đầu 23:30, kết thúc 01:40): khối vẫn nằm đúng phòng, kéo tới mép phải, không mất khỏi ngày bắt đầu. Test ở Task 6.
3. Sắp xếp cột với số tiền dạng `1.200.000 đ` và ngày `dd/mm/yyyy HH:mm`: phải sắp theo giá trị (`data-sort-value`), không theo chữ. Test ở Task 2.
4. Đóng drawer bằng Escape hoặc nút đóng: focus quay lại nút đã mở nó; Escape khi đang mở hộp xác nhận chỉ đóng hộp xác nhận. Test ở Task 2.
5. Hàng có nhiều thao tác (thanh toán có 5 nút): menu "…" vẫn mở được bằng bàn phím, các nút giữ nguyên listener của trang (di chuyển node, không clone). Test ở Task 2.

---

### Task 1: Token, khung sidebar và header

**Files:**
- Modify: `resources/views/layouts/admin.blade.php`
- Modify: `public/assets/css/admin.css` (viết lại phần khung và token; giữ khối sơ đồ ghế `#admin-room-seat-grid`, `.cb-seat-edit*`, `#checkin-*` nhưng đổi màu theo token)
- Test: `tests/Feature/Admin/AdminLayoutTest.php` (mới)

**Interfaces:**
- Produces: class khung `.cb-admin`, `.cb-sidebar`, `.cb-admin-header`, `.cb-page-head` (tiêu đề trang + nút chính), `.cb-toolbar` (hàng lọc), `.cb-card` (khối viền 1px), `.cb-badge` + `.cb-badge-{success|warning|danger|neutral|info}`. Các task sau chỉ dùng các class này.
- Header: ô tìm kiếm là `<form action="/admin/bookings" method="get" role="search">` với `<input name="q" type="search" placeholder="Tìm đơn theo mã hoặc email">`; avatar là chữ cái đầu của `full_name` trong nút dropdown (Vé của tôi, Xem trang khách, Đăng xuất). Staff không có quyền admin thì không hiện ô tìm kiếm.

- [ ] **Step 1: Viết test layout** `AdminLayoutTest`: đăng nhập admin, `GET /admin/movies`; assert có đúng 11 link sidebar theo thứ tự ở Global Constraints, link `/admin/movies` có `aria-current="page"`, có `role="search"` với `action="/admin/bookings"`, có chữ cái avatar. Đăng nhập staff, `GET /staff/checkin`: sidebar chỉ có Check-in, không có `role="search"`.
- [ ] **Step 2: Chạy, xác nhận đỏ** — `docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit tests/Feature/Admin/AdminLayoutTest.php` → FAIL (chưa có search/avatar, nhãn sidebar khác).
- [ ] **Step 3: Sửa layout và `admin.css`.** Sidebar nền trắng viền phải `#E5E7EB`, mục đang chọn nền `#F3F4F6` chữ đậm, icon Bootstrap Icons 16px trước nhãn; nhóm "Nội dung"/"Vận hành" giữ. Header cao 56px, viền dưới. `.btn-primary` đỏ chữ trắng; `.btn-outline-*` viền xám. Bảng: header chữ 12px xám, hàng 40px, viền dưới 1px, không sọc.
- [ ] **Step 4: Chạy test** → PASS; chạy thêm `tests/Feature/Admin/AdminGateTest.php`, `tests/Feature/Identity/AuthSessionBehaviourTest.php`, `tests/Feature/Admin/AdminApiRoutingTest.php` → OK.
- [ ] **Step 5: Commit** `feat(admin-ui): light shell with sidebar, search and avatar`.

### Task 2: `admin-ui.js` — menu "…", sắp xếp cột, drawer

**Files:**
- Create: `public/assets/js/admin-ui.js` (nạp trong `layouts/admin.blade.php` trước `@yield('content')` script của trang, `defer`)
- Modify: `public/assets/css/admin.css` (style `.cb-row-menu`, `.cb-drawer`, `th[data-sort]`)
- Test: `tests/JavaScript/AdminUiTest.mjs` (mới)

**Interfaces:**
- Menu: mọi `table.cb-table-actions` — khi `tbody` có hàng mới (MutationObserver), ô cuối của hàng có từ 2 nút trở lên được bọc vào `<details class="cb-row-menu"><summary aria-label="Thao tác cho hàng này">…</summary><div role="group">…các nút cũ…</div></details>`. Di chuyển node, không clone. Bấm một nút trong menu thì đóng `<details>`.
- Sắp xếp: `th[data-sort="text|number|date"]` thành nút; bấm đổi `aria-sort` `ascending`/`descending` trên `th`, sắp các `tr` của `tbody` theo `td[data-sort-value]` nếu có, không thì `textContent`. Chỉ sắp hàng của trang đang xem (API không có tham số sắp xếp); `caption` ghi "Sắp xếp trong trang hiện tại".
- Drawer: phần tử `[data-drawer]` hiện dạng panel phải rộng `min(480px, 100vw)` khi không còn `hidden` (CSS thuần, có lớp nền mờ `rgba(17,24,39,.4)`). `admin-ui.js` chỉ thêm: ghi nhớ phần tử đang focus lúc drawer mở; Escape bấm nút `[data-drawer-close]` trong drawer; khi drawer bị `hidden` lại thì trả focus. Nếu trong drawer có `[role="alertdialog"]:not([hidden])` thì Escape bấm nút "Không" của hộp đó (`[data-confirm-no]`) thay vì đóng drawer.

- [ ] **Step 1: Viết `AdminUiTest.mjs`** (jsdom, theo khuôn `tests/JavaScript/MovieDetailDayFilterTest.mjs`). Các check:
  - `row menu wraps two buttons and keeps listeners`: bảng có 2 nút, gắn listener đếm click trước khi chèn hàng; sau chèn, `td details.cb-row-menu` tồn tại và click nút tăng bộ đếm.
  - `single button is left inline`.
  - `sort number uses data-sort-value`: giá trị `1200000`, `90000`, `350000` hiển thị dạng `1.200.000 đ` → sắp tăng ra `90000, 350000, 1200000`; bấm lần hai đảo chiều, `aria-sort="descending"`.
  - `sort date uses data-sort-value ISO`.
  - `escape closes drawer and restores focus`.
  - `escape inside confirm only closes confirm`.
- [ ] **Step 2: Chạy** `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/AdminUiTest.mjs` → exit 2/1 (chưa có file).
- [ ] **Step 3: Viết `admin-ui.js`** (IIFE, `'use strict'`, không phụ thuộc jQuery).
- [ ] **Step 4: Chạy lại** → mọi check đạt, exit 0.
- [ ] **Step 5: Commit** `feat(admin-ui): row menus, column sort and drawer behaviour`.

### Task 3: API tổng quan — lấp đầy, số suất, 7 ngày

**Files:**
- Modify: `app/Services/Admin/AdminDashboard.php`
- Modify: `app/Http/Controllers/Admin/DashboardController.php`
- Test: `tests/Integration/Admin/AdminDashboardTest.php`

**Interfaces:**
- `AdminDashboard::summary(int $cinemaId, string $date): array` thêm khóa `showtimes_count:int` (suất của rạp bắt đầu trong ngày giờ rạp, trạng thái `open|closed|completed`), `seats_capacity:int` (ghế `showtime_seats` của các suất đó trừ `blocked`), `seats_sold:int` (ghế `sold` của các suất đó). Tỉ lệ lấp đầy do JS tính `seats_sold / seats_capacity`; capacity 0 thì hiện "—".
- Mới `AdminDashboard::trend(int $cinemaId, string $endDate, int $days = 7): list<array{date:string, net_vnd:int, tickets_sold:int}>` — `days` ngày kết thúc ở `$endDate`, tăng dần, ngày không có dữ liệu là 0. Dùng cùng ranh giới ngày giờ rạp như `summary()` (dựng từng mốc đầu ngày riêng).
- Response `GET /api/admin/dashboard` thêm `trend` (null khi không có rạp). Các khóa cũ giữ nguyên.

- [ ] **Step 1: Viết test**: `testSummaryCountsShowtimesAndFillForTheCinemaDay` (2 suất trong ngày + 1 suất ngày kế + 1 suất rạp khác; 10 ghế, 1 `blocked`, 3 `sold` → `showtimes_count=2`, `seats_capacity` và `seats_sold` đúng), `testTrendReturnsSevenDaysOldestFirstWithZeros`, `testTrendUsesCinemaLocalDayBoundary` (thu tiền 23:30 giờ rạp vào ngày đó, không vào ngày kế), `testDashboardApiAddsTrendWithoutChangingOldKeys`.
- [ ] **Step 2: Chạy** `.../phpunit tests/Integration/Admin/AdminDashboardTest.php` → FAIL.
- [ ] **Step 3: Cài đặt** trong `OwnedTransaction::snapshot` như `summary()`.
- [ ] **Step 4: Chạy** → OK; chạy thêm `tests/Feature/Admin/AdminGateTest.php`.
- [ ] **Step 5: Commit** `feat(admin): dashboard fill rate, showtime count and 7-day trend`.

### Task 4: Trang tổng quan

**Files:**
- Modify: `resources/views/admin/dashboard.blade.php`
- Modify: `public/assets/js/admin-dashboard.js`
- Test: `tests/JavaScript/AdminDashboardPageTest.mjs`

**Interfaces:**
- Consumes: response Task 3; `GET /api/admin/bookings?per_page=8` (sẵn có) cho bảng đơn gần đây.
- 4 thẻ theo thứ tự, `data-metric`: `revenue` ("Doanh thu hôm nay" = `net_vnd`, dòng phụ "Thu {gross} · Hoàn {refunded}"), `tickets` (`tickets_sold`), `fill` ("Tỉ lệ lấp đầy", phần trăm 1 chữ số thập phân), `showtimes` (`showtimes_count`). Bộ lọc rạp + ngày giữ id cũ `dashboard-cinema`, `dashboard-date`.
- Biểu đồ: `<svg id="dashboard-trend" role="img">` 7 cột `net_vnd`, cột cuối (ngày đang xem) màu `#111827`, còn lại `#D1D5DB`; nhãn ngày `dd/mm`; `aria-label` liệt kê 7 giá trị; kèm `<table class="visually-hidden">` cùng số liệu.
- Bảng đơn gần đây `#dashboard-recent`: Mã, Khách, Suất, Tổng, Trạng thái (badge), link sang `/admin/bookings`.
- Khối "Đang chờ xử lý" (3 số cũ) giữ, thành hàng thẻ nhỏ.

- [ ] **Step 1: Sửa test**: thay check thẻ cũ bằng 4 thẻ trên; thêm `trend renders 7 bars, last one emphasised`, `no cinema shows dashes and empty states`, `capacity zero shows dash for fill`, `recent bookings show status badge`.
- [ ] **Step 2: Chạy test** → FAIL.
- [ ] **Step 3: Sửa view và JS.**
- [ ] **Step 4: Chạy test** → PASS.
- [ ] **Step 5: Commit** `feat(admin-ui): overview with metrics, 7-day chart and recent bookings`.

### Task 5: Trang danh sách chỉ đọc — Đơn vé, Thanh toán, Nhật ký, Mail lỗi

**Files:**
- Modify: `resources/views/admin/{bookings,payments,audit-logs,failed-mails}/index.blade.php`
- Modify: `public/assets/js/admin-bookings.js`, `admin-payments.js` (chỉ phần dựng ô trạng thái và ô ngày/tiền)
- Test: `tests/JavaScript/AdminBookingsPageTest.mjs`, `AdminPaymentsPageTest.mjs`

**Interfaces:**
- Consumes: `.cb-page-head`, `.cb-toolbar`, `.cb-badge-*` (Task 1), `th[data-sort]`/`td[data-sort-value]` (Task 2).
- Badge trạng thái đơn: `confirmed`→success "Đã thanh toán", `pending_payment`→warning "Chờ thanh toán", `cancelled`→danger "Đã hủy", `expired`→neutral "Hết hạn". Thanh toán: map theo `label('attempt', …)` hiện có; trạng thái thành công→success, đang chờ→warning, lỗi/hủy→danger, còn lại neutral.
- Ô tiền và ô thời gian đặt `data-sort-value` (số nguyên VND, chuỗi ISO UTC).
- `admin-bookings.js`: khi mở trang có `?q=`/`?status=`/`?showtime_id=` thì điền form và tải theo đó (nhận ô tìm kiếm ở header).
- Chi tiết đơn (`#booking-detail`) và chi tiết thanh toán (`#payment-detail`) thành drawer (`data-drawer`, nút đóng `data-drawer-close`).

- [ ] **Step 1: Sửa/ thêm test**: `status cell is a badge with class cb-badge-success for confirmed`, `money cell has data-sort-value`, `query string q prefills and loads` (bookings).
- [ ] **Step 2: Chạy** → FAIL.
- [ ] **Step 3: Sửa view và hai file JS.**
- [ ] **Step 4: Chạy 4 test admin JS liên quan** → PASS.
- [ ] **Step 5: Commit** `feat(admin-ui): read-only lists with badges, sorting and detail drawers`.

### Task 6: Suất chiếu — lịch phòng × giờ

**Files:**
- Create: `app/Http/Requests/Admin/ShowtimeDayRequest.php`
- Modify: `app/Services/ShowtimeQueries.php`, `app/Http/Controllers/Admin/ShowtimeController.php`, `app/Http/Routing/AllowedMethods.php` (nếu route mới), `routes/admin.php`
- Modify: `resources/views/admin/showtimes/index.blade.php`, `public/assets/js/admin-showtimes.js`
- Test: `tests/Integration/Admin/AdminShowtimeDayTest.php` (mới), `tests/JavaScript/AdminShowtimeCalendarTest.mjs` (mới)

**Interfaces:**
- Route mới `GET /api/admin/showtimes/day?cinema_id=&date=YYYY-MM-DD` (quyền như `GET /api/admin/showtimes`). `cinema_id` thiếu → rạp đầu tiên; `date` thiếu → hôm nay giờ rạp. Response `{ok, cinemas:[{id,name,timezone}], cinema_id, date, rooms:[{id,code,name}], items:[listItem]}` — `items` là suất mọi trạng thái (trừ không) có `starts_at` trong ngày giờ rạp hoặc `occupied_until` lấn vào ngày đó, sắp `room_id, starts_at`. 404 `cinema_not_found`, 400 `invalid_request` cho ngày sai.
- `ShowtimeQueries::adminDay(int $cinemaId, string $fromUtc, string $toUtc): list<array>` dùng `adminRows()`.
- UI: trên `/admin/showtimes` thêm nút chuyển "Lịch | Danh sách" (mặc định Lịch); danh sách cũ giữ nguyên id. Lưới: hàng là phòng, cột là giờ 08:00–26:00 (02:00 hôm sau), mỗi suất là khối từ `starts_at` tới `occupied_until`, chữ: giờ, tên phim, badge trạng thái; bấm mở `/admin/showtimes/detail?showtime_id=`. Hai khối cùng phòng giao nhau → cả hai có class `is-overlap`, viền cam `#D97706` và chữ "Trùng" (không dùng đỏ). Nút "Tạo suất" (đỏ, nút chính) dẫn `/admin/showtimes/create`.

- [ ] **Step 1: Viết test PHP**: `testDayReturnsRoomsAndShowtimesOfCinemaDay`, `testDayIncludesShowtimeSpillingFromPreviousDay`, `testDayRejectsBadDate`, `testDayUnknownCinemaIs404`, `testDayRequiresAdmin`.
- [ ] **Step 2: Viết test JS**: `blocks sit in their room row`, `overlap marks both blocks`, `after-midnight showtime clipped at grid end`, `empty day shows empty state`.
- [ ] **Step 3: Chạy cả hai** → FAIL.
- [ ] **Step 4: Cài đặt** request, query, controller, route, view, JS.
- [ ] **Step 5: Chạy** hai test mới, `AdminShowtime*Test.php`, `AdminShowtimeDatetimeRoundTripTest.mjs`, `AdminApiRoutingTest.php` → OK.
- [ ] **Step 6: Commit** `feat(admin): showtime calendar by room and hour`.

### Task 7: Trang CRUD — Phim, Phòng, Bắp nước, Giá vé, chi tiết suất

**Files:**
- Modify: `resources/views/admin/{movies,rooms,concessions,price-rules}/index.blade.php`, `resources/views/admin/showtimes/{detail,create}.blade.php`, `resources/views/admin/movies/import.blade.php`
- Test: `tests/JavaScript/AdminMoviesPageTest.mjs`, `AdminRoomsPageTest.mjs`, `AdminConcessionsPageTest.mjs`, `AdminPriceRulesPageTest.mjs` (chạy lại, chỉ sửa nếu test ghim markup bị đổi)

**Interfaces:**
- Form thêm/sửa (`#admin-movie-form`, `#admin-room-form`, `#concession-form`, `#price-form`, `#admin-showtime-form` ở trang chi tiết) bọc trong `[data-drawer]`, nút đóng có `data-drawer-close`. Trường nhóm theo `<fieldset class="cb-field-group"><legend>…</legend>`: Phim = Thông tin chung / Thời lượng & phát hành / Hình ảnh & mô tả; Phòng = Định danh / Sơ đồ; Giá vé = Áp dụng cho / Giá & ưu tiên / Thời gian hiệu lực.
- Hộp xác nhận sẵn có (`#admin-movie-archive-confirm`, `#price-confirm`) thêm `role="alertdialog"` (nếu chưa có) và `data-confirm-no` cho nút "Không".
- Giữ nguyên mọi id và `name` mà JS và test đang dùng; không đổi validate (validate do JS và FormRequest hiện có làm).
- Nút "Thêm …" lên `.cb-page-head` dạng `.btn-primary`.

- [ ] **Step 1: Chạy 4 test JS trước khi sửa** để có mốc (đạt).
- [ ] **Step 2: Sửa từng view**; sau mỗi view chạy test JS của trang đó → đạt.
- [ ] **Step 3: Chạy** `AdminTmdbImportPageTest.mjs`, `AdminShowtimeDatetimeRoundTripTest.mjs`, `tests/Integration/Admin/AdminMoviePageTest.php` và các `Admin*PageTest.php` khác nếu có → OK.
- [ ] **Step 4: Commit** `feat(admin-ui): drawers and grouped fields on CRUD pages`.

### Task 8: Kiểm tra cuối phase

- [ ] **Step 1:** jsdom toàn bộ `tests/JavaScript/*.mjs` → 22 file exit 0.
- [ ] **Step 2:** PHPUnit `tests/Feature/Admin`, `tests/Integration/Admin`, `tests/Integration/Checkin`, `tests/Unit/Security` — chạy từng lớp, chờ container hết tiến trình PHPUnit trước lớp sau (bài học 03/12: `docker exec` trả về sớm để lại PHPUnit mồ côi, tranh advisory lock).
- [ ] **Step 3:** Trình duyệt dev ở 1366×768 và 1280×800: sidebar, header, tổng quan, đơn vé (menu "…", sắp xếp), phim (drawer, xác nhận lưu trữ, Escape), lịch suất chiếu (trùng giờ). Ghi kết quả thật.
- [ ] **Step 4:** Codex review toàn nhánh (read-only), sửa finding, rồi full suite một lần.
- [ ] **Step 5:** Cập nhật `TASKS.md` (15.2) và `HANDOFF.md`.

## Quyền xin duyệt một lần cho phase (theo cách làm từ P5)

- Chạy PHPUnit và `docker compose exec` trên stack verify `cbcancelapiverify20261030a`; jsdom trên host.
- Commit trên nhánh `feature/admin-redesign` (tách từ `feature/guest-redesign`) sau mỗi task.
- Smoke trên dev bằng trình duyệt (chỉ đọc; không tạo/sửa dữ liệu dev trừ khi hỏi riêng).
- Không push, không merge `main`, không `down -v`, không đổi `.env` — hỏi riêng.

## Spec (yêu cầu người dùng, 03/12/2026)

Dashboard tối giản kiểu Linear/Vercel/Stripe; nền trắng và `#F9FAFB`, chữ `#111827`, đỏ `#E50914` chỉ cho nút chính; Be Vietnam Pro 14px; viền mỏng thay bóng đổ, bo 8px; không gradient/emoji/minh họa. Sidebar trái cố định, header có tìm kiếm và avatar. Tổng quan: 4 thẻ (doanh thu hôm nay, vé đã bán, tỉ lệ lấp đầy, suất chiếu hôm nay), biểu đồ doanh thu 7 ngày, bảng đơn gần đây. Danh sách: tìm kiếm, bộ lọc, phân trang, sắp xếp cột, badge trạng thái (Đã thanh toán/Chờ/Đã hủy), sửa/xóa trong menu "…". Form thêm/sửa dạng drawer phải, nhóm trường, validate, xác nhận khi xóa. Suất chiếu dạng lịch phòng × khung giờ để thấy trùng. Tốt ở 1366px. Giữ logic và API, chỉ sửa giao diện. Đã chốt: giữ Bootstrap; sidebar theo trang có sẵn; thêm truy vấn đọc cho tổng quan và lịch suất.

**Giới hạn đã biết (ghi để người dùng biết):** sắp xếp cột chỉ trong trang đang xem vì API danh sách chưa có tham số sắp xếp; ô tìm kiếm header tìm đơn vé theo mã/email (API đơn chỉ khớp chuỗi đầy đủ).
