# P9 — Vé của tôi, link xem đơn của khách, staff check-in trên Laravel: Implementation Plan

> **Trạng thái: ĐÃ DUYỆT (28/11/2026)** — người dùng duyệt toàn bộ Q-P9-1…10 theo cột "Đề xuất" và bảng quyền một lần. Soạn tại `606b096`.
> **Cho agent thực thi:** `AGENTS.md` mục 6.2, `HANDOFF.md` "Cách làm từ P5", skill `tdd`, `run-tests`, `verification-before-completion`. Steps dùng checkbox.

**Goal:** 6 route chạy trên Laravel, đọc vé và check-in chạy trên connection Laravel, hành vi giữ như bộ test hiện có (trừ Q-P9-3, Q-P9-6), check-in đúng một lần khi đồng thời.

| Nhóm | Route | Guard mới |
|---|---|---|
| Tài khoản | `GET /account/bookings`, `GET /account/bookings/show` | `AccountGate` |
| Khách | `GET /bookings/view` · `POST /api/bookings/view` | nhóm `web` · `VisitorApiGate` |
| Staff | `GET /staff/checkin`, `POST /api/staff/checkins` | `AdminGate` (`checkin.perform`) |

Không thuộc P9: lệnh `artisan` cho expiry/reconcile và `scheduler` (P10); xóa Router cũ, `RoleMiddleware`, `AppContext`, `LegacyCsrf`, `app/Views`, model `Legacy\{User,Role,AuthRateLimit,HealthModel}` (P11).

**Architecture:** Như P6–P8: ghim hành vi trên code cũ → chuyển service sang `Connection` (controller cũ vẫn gọi) → chuyển HTTP từng nhóm → xóa model legacy.

**Spec:** roadmap `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` (P5–P9, `test_checkin_exactly_once_concurrent`); `TASKS.md` 14.9.

## Đã xác minh trong source (`SOURCE_INSPECTION`, tại `606b096`)

| # | Nội dung |
|---|---|
| V1 | 3 controller cũ + `routes/legacy.php` phục vụ đúng 6 route trên; `BookingTicketReadService`, `TicketCheckinService` dùng `App\Core\Database` |
| V2 | Check-in: transaction PDO (isolation mặc định) → `SELECT … FOR UPDATE OF t` → `UTC_TIMESTAMP(6)` → `UPDATE … AND state='issued'` → audit → commit; mọi outcome khác rollback |
| V3 | 6 model `Legacy\Models\{Booking,BookingItem,BookingConcession,Showtime,Ticket,BookingAccessToken}` chỉ còn caller ở P9 và test; sau P9 xóa được |
| V4 | Đã có sẵn cùng cột/thứ tự: `BookingQueries::{find,findByCode,itemsOf,concessionsOf}`, `ShowtimeQueries::adminDetail`, `PaymentRecordQueries::{bookingItemSeats,insertAccessToken}` |
| V5 | Guard staff cũ: đăng nhập → quyền → CSRF (`RoleMiddleware`), trùng thứ tự `AdminGate`; riêng `/api/staff/checkins` thêm `Cache-Control: no-store` khi bị chặn |
| V6 | `POST /api/bookings/view` đi qua hook `/api/bookings/*` cũ (401 `no_session` → 403 `invalid_csrf`), trùng `VisitorApiGate` |
| V7 | Router cũ trả 405 cho `HEAD`; Laravel khớp `HEAD` vào route `GET`; `GET /bookings/view` tạo visitor |
| V8 | `ValidateVisitorSession` chỉ hoãn lỗi lưu trữ cho bridge và `admin/*`; route Laravel khác ra trang 503 chung |
| V9 | `AuditActor::forRequest` nhận `App\Core\Request`; caller: controller staff, `AuditActorTest` |
| V10 | `BookingViewPageTest.mjs`, `StaffCheckinPageTest.mjs` đọc thẳng `app/Views/*.php`; JS không cần đổi |
| V11 | Matcher tiêm lỗi `/FROM bookings/` trong test Account/GuestView không khớp SQL của query builder (``from `bookings` ``): để nguyên sẽ xanh giả |
| V12 | `BookingModelTest`, `BookingConcessionModelTest`, `TicketCheckinServiceTest`, `BookingTicketReadServiceTest`, hai test GuestView còn dùng model legacy |

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Phương án khác / hệ quả |
|---|---|---|---|
| Q-P9-1 | Phạm vi, nhánh | Một phiên, `feature/laravel-p9-tickets-checkin` từ `main` = `606b096`; đúng 6 route | — |
| Q-P9-2 | Thứ tự | Test đặc tả → service → HTTP (staff, tài khoản, khách) → dọn model | HTTP trước service: controller Laravel phải mượn `App\Core\Database` tạm |
| Q-P9-3 | Transaction check-in | `OwnedTransaction` (**READ COMMITTED**, đổi từ REPEATABLE READ), giữ `FOR UPDATE OF t` + `UPDATE` có điều kiện; không retry; 1205/1213/lỗi commit ⇒ 503, quét lại (nếu đã commit thì báo `already_checked_in`) | Giữ REPEATABLE READ bằng transaction viết tay (lệch P6–P8) |
| Q-P9-4 | Truy vấn | Lớp `TicketQueries` (SQL thô cho câu khóa và token) + dùng lại V4; không viết Eloquent (như P7–P8) | Eloquent cho đường đọc: phải viết lại cast/chuỗi thời gian |
| Q-P9-5 | Guard, CSRF | Staff dùng lại `AdminGate`; tài khoản dùng middleware nhỏ `AccountGate` (302 `/login` + `no-store`); khách dùng `VisitorApiGate`; CSRF kiểm như cũ | `auth` + `can:` + CSRF framework: đổi mã lỗi, mất `no-store`, cho qua request `same-origin` không token |
| Q-P9-6 | `HEAD` | Hai trang tài khoản và `/staff/checkin`: `HEAD` như `GET` (đổi từ 405, như P6/P8). `/bookings/view`: giữ 405 vì `GET` tạo visitor | Giữ 405 cho cả bốn trang (thêm nhánh trả về bridge) |
| Q-P9-7 | Lỗi đọc phiên | Giữ 503 riêng như cũ (thêm `staff/*`, `api/staff/*`, `account/*`, `bookings/view` vào danh sách hoãn) | Trang 503 chung: bớt sửa middleware dùng chung nhưng API staff đổi từ JSON sang HTML |
| Q-P9-8 | Không làm | Rate limit `/api/bookings/view`, cấu hình cửa sổ 60 phút, menu staff toàn cục, quét camera, lỗi đếm giờ `checkout.js` | Chọn thêm thì tách task riêng |
| Q-P9-9 | Test | Giữ test ở `tests/Integration/{Account,GuestView,Checkin}` (vẫn dùng `LegacyHttpDispatch`); ca mới ở `tests/Feature/Ticket/`; race 8 process, worker không boot Laravel | Chuyển thư mục |
| Q-P9-10 | Review, full suite | Codex chặn T2–T6; T-chung sau T4, T5; **T-đủ một lần sau T6** (thay vì ngay sau T4 theo quy tắc 4) và T-cuối | T-đủ thêm sau T4 (+ khoảng 40 phút) |

## Quyền xin duyệt một lần (cả phase P9)

Chỉ hiệu lực cho phiên này.

| Nhóm | Được tự chạy | Vẫn hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p9-tickets-checkin main`; `git add <path>`; commit plan, mỗi task **trước** review, sửa finding, docs | push, merge, reset/restore/stash/clean/rebase, xóa nhánh |
| Docker verify `cbcancelapiverify20261030a` | `compose ls`, `ps`; `exec -T app` cho PHPUnit, `php -l`, `artisan route:list`; chép mã vào `/tmp` trong container để thử đột biến và xóa bản chép; `start` / `--profile mail start` | `up`/recreate, `down`, `down -v`, đổi compose |
| Docker disposable `cbp9disposable<ngày>` | Tạo từ `compose.verify.yaml` (`db app`), chạy destructive, `down -v` **chính project đó**; kiểm UUID khác `ac980b57-…` | Project/volume khác |
| Docker dev `cinema_booking` | `ps`; `stop`/`start` `scheduler`, `worker`; `exec app php artisan route:list`; smoke `curl`/trình duyệt `localhost:8080`, Mailpit `8025`; giải mã token của **đúng vé smoke** bằng script trong container, chuyển thẳng vào request check-in, không in ra | `up`, `down`, `down -v`, migrate có ghi, `.env` |
| DB | Chỉ đọc trên verify/dev. Verify: `DELETE` theo id hàng thừa do test P9. Dev: smoke tạo admin thử, staff thử (gán `user_roles`), khách, 1 phim, 1 phòng, 1 suất publish bắt đầu sau ~45 phút, đơn/attempt fake, check-in; rồi **xóa đúng các id đó** (kể cả ticket, access token, notification, job, `showtime_seats`, `idempotency_keys`, phiên, cache, thư Mailpit, **hàng `audit_logs` do chính smoke tạo** vì FK tới user thử), ghi danh sách vào HANDOFF. Không đụng suất thử id 5 | Mọi ghi khác |
| Codex | `codex exec -s read-only -c service_tier=default --disable fast_mode --disable ultrafast_mode -C <repo> -o <file> "<prompt>" < /dev/null` (account hai: `CODEX_HOME=$HOME/.codex-acc2`, so quota trước, nhúng diff); kiểm `service_tier` và quota trong file phiên mới nhất; nội dung repo gửi tới OpenAI, prompt cấm đọc `.env` | Quyền ghi, `--dangerously-*`, mở file đăng nhập |
| Khác | jsdom trên host; `graphify update .`; ghi plan, `TASKS.md`, `HANDOFF.md`, roadmap | Dependency, skill, hook, MCP mới |

## Global Constraints

- Không đổi schema, không thêm dependency. Không đụng file untracked có sẵn (kể cả file `fail()` ở gốc repo).
- Giữ tên service, method public, thông điệp tiếng Việt, tiền tố log `[bookings.view]`, `[account.bookings]`, `[staff.checkin]` kèm tên class lỗi (lỗi DB ghi `PDOException`).
- Lỗi truy vấn ra khỏi service là lỗi driver (`OwnedTransaction::read`/`driverError`), không mang binding.
- JSON `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE`; `/bookings/view` và API của nó giữ `no-store` + `Referrer-Policy: no-referrer`; trang tài khoản 200 giữ hai header đó.
- Token chỉ nhận từ body form; không log, không đưa vào view.
- Blade giữ markup, id, `data-*`, `aria-*`; `data-csrf-header="X-CSRF-Token"`; `booking-view.js`, `staff-checkin.js` không đổi.
- Cửa sổ check-in: `starts_at − 60 phút` tới `ends_at`, "bây giờ" là `UTC_TIMESTAMP(6)` đọc sau khi khóa vé.
- Task dưới khoảng 10 file, vượt thì tách commit. Cổng D8 trước mọi lượt PHPUnit; không chạy hai suite đè nhau; không sửa file khi suite đang chạy; 37 bảng trước bằng sau.
- Không sửa file sản phẩm để thử test đỏ: chạy trên code cũ hoặc đột biến trên bản sao.
- Dev: `scheduler`, `worker` dừng trong lúc sửa code, bật lại sau khi xong (worker dài hạn).
- Bẫy đã gặp: route `any()` ghi đè route Laravel; quên `$movedRoutes` làm 405 thành 404; test client cắt `/` cuối; matcher tiêm lỗi không khớp SQL mới ⇒ xanh giả; query builder trả kiểu qua driver.

## Review Focus

1. **Check-in đúng một lần:** nhiều process cùng quét ⇒ một `checked_in`, một hàng audit, `checked_in_by` đúng người thắng; lỗi audit/commit không để vé đổi trạng thái nửa vời (T2).
2. **Quyền sở hữu đơn:** đơn người khác, đơn khách (kể cả cùng visitor), mã không tồn tại cho cùng một phản hồi 404 (T5).
3. **Token xem đơn:** hết hạn/thu hồi/token vé đều 404 giống nhau; token ở query bị bỏ qua; không có trong log, view, access log (T3, T6).
4. **Guard staff:** đăng nhập → quyền → CSRF, thu hồi role có hiệu lực ở request kế; path thô lệch vẫn về Router cũ (T4).
5. **Xanh giả:** mỗi ca "không truy vấn" có đối chứng dương cho matcher mới (T3, T5, T6).

## Tasks

Mỗi task: RED → code → GREEN theo tầng → commit → Codex review (task chặn phải `APPROVED` mới đi tiếp).

### - [x] T0 — Precheck

Tạo nhánh, commit plan. Verify: UUID `ac980b57-…`, D8, 37 bảng, `jobs`/`failed_jobs` rỗng. Dev: `ps`, dừng `scheduler`, `worker`. Codex song song liệt kê bất biến và ca thiếu ⇒ mục r2 của plan.

### - [x] T1 — Test đặc tả trên code cũ (xanh ngay)

**Files:** Create `tests/Feature/Ticket/{TicketHttpContractTest,CheckinRaceTest}.php`, `tests/Support/checkin_worker.php`.

- `test_ticket_route_matrix`: 6 route × vai (không phiên, khách, customer, staff) × đúng method, `HEAD`, sai method + `Allow`, `/` cuối, percent-encoded, path con, `/account`; assert status, header, body.
- `test_head_guest_page_creates_no_visitor`.
- `test_staff_guard_failures_headers` (302 `/login`; 403 trang có menu; JSON 401/403/503, `no-store` ở API check-in).
- `test_checkin_exactly_once_concurrent`: 8 process, rào bằng advisory lock, cùng một vé ⇒ 1 `checked_in`, 7 `already_checked_in`, 1 audit, `checked_in_by` = người thắng.
- Chứng minh race đỏ được: trên bản sao trong `/tmp` của container bỏ `FOR UPDATE OF t` và điều kiện `state = 'issued'`.

Commit `test(ticket): pin ticket http contract and check-in race`.

### - [x] T2 — Check-in service trên connection Laravel (chặn)

**Files:** Create `app/Services/Ticket/TicketQueries.php`; Modify `TicketCheckinService.php`, `routes/legacy.php`, `TicketCheckinServiceTest.php`, `StaffCheckinRoutesTest.php`, `checkin_worker.php`.

**Interfaces:** `TicketQueries::__construct(Illuminate\Database\Connection)`; `lockForCheckinByHash(string $hash): ?array` (SQL cũ nguyên văn, vẫn ném `InvalidArgumentException` khi hash ≠ 32 byte); `markCheckedIn(int $id, int $userId, string $now): int`. `TicketCheckinService::__construct(Connection $connection, string $displayTimezone)`; `checkIn()` giữ chữ ký; `AuditLogger` nhận PDO do `OwnedTransaction::begin` trả.

Ca mới: `test_caller_transaction_rejected`; `test_commit_failure_leaves_ticket_issued_and_drops_connection`; `test_commit_ack_lost_then_rescan_is_already_checked_in`; log SQL đúng `SET TRANSACTION … READ COMMITTED` → `BEGIN` → khóa → giờ DB → update → audit.

Commit `refactor(ticket): check-in on the laravel connection`.

### - [x] T3 — Đường đọc vé trên connection Laravel (chặn)

**Files:** Modify `TicketQueries.php`, `BookingTicketReadService.php`, `AccountBookingController.php`, `GuestBookingController.php`, `routes/legacy.php`, `BookingTicketReadServiceTest.php`, `BookingAccessTokenLookupTest.php`; sửa matcher ở hai test route (V11).

**Interfaces:** thêm `pageByUser(int $userId, int $limit, int $offset): array` (ném `InvalidArgumentException` như cũ), `ticketsForDisplay(int $bookingId): array` (khóa `publicCode, seatId, state, checkedInAt, ciphertext, keyId`), `activeBookingIdByTokenHash(string $hash): ?int` (giờ DB). `BookingTicketReadService::__construct(Connection, ?TokenVault, TicketQrRenderer, string)`; `formatLocalTime`, `formatVnd`, `BOOKING_STATUS_LABELS` giữ nguyên.

Ca mới: lỗi truy vấn ra khỏi service không mang binding; đọc không ghi.

Commit `refactor(ticket): read side on the laravel connection`.

### - [x] T4 — Staff check-in trên Laravel (chặn)

**Files (2 commit):** Create `app/Http/Controllers/Staff/CheckinController.php`, `routes/staff.php`, `resources/views/staff/checkin.blade.php`; Modify `bootstrap/app.php` (cùng nhóm guard với `routes/admin.php`), `AdminGate.php` (`no-store` cho API check-in), `ValidateVisitorSession.php` (hoãn lỗi cho staff), `routes/legacy.php` (`$movedRoutes`, bỏ factory), `AuditActor.php`; Delete `app/Controllers/StaffCheckinController.php`, `app/Views/staff/checkin.php`; Test `AuditActorTest.php`, `StaffCheckinPageTest.mjs`, ca ma trận đổi theo Q-P9-6.

**Interfaces:** `CheckinController::{page,checkIn}(Illuminate\Http\Request): Response`; `AuditActor::forRequest(Illuminate\Http\Request, string $requestId, string $kind, ?int $userId)`; request id = `bin2hex(random_bytes(16))`; IP từ `REMOTE_ADDR`, không tin forwarded header.

Ca: route không qua bridge; `_method` không đổi handler; token ở query ⇒ 404 `ticket_not_found`, vé không đổi; lỗi phiên ⇒ JSON/HTML 503 như cũ. Sau đó **T-chung**. Commit `feat(ticket): serve staff check-in from laravel`.

### - [x] T5 — Vé của tôi trên Laravel (chặn)

**Files (2 commit):** Create `app/Http/Controllers/Account/BookingController.php`, `app/Http/Middleware/AccountGate.php`, `routes/account.php`, `resources/views/account/bookings/{index,show}.blade.php`, `resources/views/errors/not-found-page.blade.php`; Modify `bootstrap/app.php`, `ValidateVisitorSession.php`, `routes/legacy.php` (404/405/hook của `/account/*` còn lại render trực tiếp view cũ); Delete `AccountBookingController.php`, `app/Views/account/`; Test `AccountBookingRoutesTest.php`.

**Interfaces:** `BookingController::{index,show}(Request): Response`; `AccountGate::handle`: lỗi phiên đã hoãn ⇒ 503 trang riêng; không user hoặc không `active` ⇒ 302 `/login` + `no-store`. `TokenVault` dựng trong `try` của `show` (khóa sai: `show` 503, danh sách vẫn 200). `page` chỉ nhận `[1-9][0-9]{0,3}`.

Ca: escape tên phim/khách/combo; nút phân trang ở trang 9999. Sau đó **T-chung**. Commit `feat(ticket): serve my bookings from laravel`.

### - [x] T6 — Link xem đơn của khách trên Laravel (chặn)

**Files (2 commit):** Create `app/Http/Controllers/Booking/GuestBookingController.php`, `resources/views/booking/view.blade.php`; Modify `routes/booking.php` (POST), `routes/web.php` (GET, `AdminExactPath`, `HEAD` về bridge theo Q-P9-6), `ValidateVisitorSession.php`, `routes/legacy.php`; Delete `app/Controllers/GuestBookingController.php`, `app/Views/booking/view.php`; Test `GuestBookingViewRoutesTest.php`, `BookingViewPageTest.mjs`.

**Interfaces:** `page(Request, VisitorService): Response` (`ensure()` visitor, lỗi lưu trữ ⇒ 503 private); `view(Request): Response` (token `[A-Za-z0-9_-]{43}` từ `FormBody`).

Ca: thứ tự 401 → 403 → 404; quyền token chỉ đọc (giữ `testViewIsReadOnlyCapability`); `LogLeakTest` guest và staff. Sau đó **T-đủ**. Commit `feat(ticket): serve guest booking view from laravel`.

### - [x] T7 — Dọn dẹp (không chặn)

**Files (2 commit):** Delete 6 model legacy ở V3 (grep trước); Modify `BookingModelTest.php`, `BookingConcessionModelTest.php` (sang `BookingQueries`), ca còn dùng model cũ, comment "Model PDO tương ứng" trong `app/Models/*`, comment `shortcut:` nhắc P9. Commit `refactor(ticket): remove legacy booking models`.

### - [x] T8 — Đóng phase

Codex review `main..HEAD` → sửa (skill `receiving-code-review`) → T-cuối → smoke dev → xóa dữ liệu thử → `start scheduler worker` → mục "Kết quả thực thi" ở cuối plan, `HANDOFF.md`, `TASKS.md` (14.9), roadmap → `graphify update .` → commit docs. Merge `main`, push: chỉ khi người dùng duyệt.

Smoke dev: khách đặt vé, trả fake → link trong thư mở đơn có QR; khách đăng nhập đặt vé → "Vé của tôi" và chi tiết; user khác nhận 404; staff quét vé → thành công, quét lại → đã check-in, token sai → không tìm thấy; customer vào `/staff/checkin` → 403; console trình duyệt không lỗi.

## Test theo tầng

| Tầng | Khi nào | Phạm vi |
|---|---|---|
| T-nhóm | Mỗi RED/GREEN | Test mới + `Integration/{Account,GuestView,Checkin}`, `Feature/Ticket`; jsdom trang đổi view |
| T-chung | Sau T4, T5 | T-nhóm + unit, feature, `Integration/{Security,Routing,Auth,Booking,Payment,Outbox}` |
| T-đủ | Sau T6 | unit, feature, integration đầy đủ |
| T-cuối | Một lần, sau review toàn nhánh và sửa xong | unit, feature, integration, destructive (disposable), jsdom |

Baseline (cuối P8, không chạy lại đầu phase): unit 495/1203, feature 702/10006, integration 1539/32424, destructive 17/2388, jsdom 9/9, 37 bảng sạch. Cuối phase báo chênh lệch kèm ánh xạ ca thêm/đổi; không dự kiến xóa ca nào.

## Rủi ro

- **READ COMMITTED** (Q-P9-3): chốt bằng test khóa hiện có, race 8 process, log SQL.
- **`ValidateVisitorSession`** dùng chung mọi route: chỉ thêm path vào danh sách hoãn; T-đủ sau T6.
- **Ma trận path lệch** giữa Laravel và Router cũ: T1 ghim trước khi chuyển.
- **Thời lượng:** roadmap ước 3 ngày công; full suite khoảng 40 phút, chạy hai lần. Điểm dừng an toàn: sau T3 hoặc sau bất kỳ task HTTP nào đã `APPROVED`; dừng thì ghi HANDOFF, phiên mới xin lại quyền.

## r2 — Bổ sung sau Codex đầu phase (28/11/2026)

Nguồn: `storage/logs/codex-p9-invariants.md` (gitignore; account một, `service_tier` default, chỉ đọc, 5h 4%, tuần 21%). Mục r2 **thắng** phần trên khi khác nhau. T0: verify UUID `ac980b57-…`, D8, 37 bảng, `jobs`/`failed_jobs` rỗng; dev đã dừng `scheduler`, `worker`.

| Mã (mục báo cáo) | Task | Xử lý |
|---|---|---|
| 1.1 | T4–T6 | Guard chạy trước 404/405 như cũ; T1 đã ghim trong ma trận |
| 1.2, 2.5 | T1, T4, T6 | CSRF, token vé và token đơn chỉ đọc từ body form (`FormBody`); ca `test_api_reads_token_and_csrf_from_form_body_only` ở T1 |
| 1.3, 2.2, 3.3 | T3, T5, T6 | Tra đơn và kiểm quyền (chủ đơn hoặc hash token) **rồi mới** dựng `TokenVault`; vault lỗi: đơn người khác và token sai vẫn 404, đơn được phép đọc mới 503 |
| 1.4, 2.1 | T3 | Lệch số vé hoặc lệch `seat_id` ⇒ 503, không trả QR; thêm ca |
| 1.5, 2.3 | T2 | Giữ thứ tự quyết định (`ticket_void` → `already_checked_in` → cửa sổ); ghim hai mốc biên chính xác và lệch 1 µs bằng `SET timestamp` trên PDO của service, quét lại sau giờ đóng, vé đã quét mà suất bị hủy |
| 1.6 | T4 | Audit actor `staff` cho cả admin; IP `/24`, `/48`, không hợp lệ ⇒ `null` |
| 2.4 | T2 | Lỗi `1213` ở câu khóa: một lần thử, không đổi vé/audit, lượt quét sau chạy được trên cùng service |
| 2.6 | T8 | `Allow` của 405 HTML đặt qua SAPI nên CLI không thấy: kiểm bằng `curl -I` trên dev |
| 3.1 | T6 | `/api/bookings/view` **không** vào danh sách hoãn: lỗi đọc phiên giữ 503 HTML chung như cũ; JSON 503 private chỉ cho lỗi trong controller |
| 3.2 | T6 | 401/403 của guard API khách không có `no-store`/`Referrer-Policy` ở tầng ứng dụng, giữ như cũ (T1 ghim) |
| 3.4 | T5 | Handler 405 cũ đã render trực tiếp; chỉ hook 503 và handler 404 cần bỏ controller |

## Kết quả thực thi (28/11/2026)

Nhánh `feature/laravel-p9-tickets-checkin` từ `main` = `606b096`, code đến `162707f`; đã fast-forward vào `main` theo yêu cầu người dùng ngày 28/11, chưa push.

### Commit

| Task | Commit |
|---|---|
| Plan | `1c686c5` |
| T1 test khóa hành vi | `7088915` |
| T2 service check-in | `cfc8e25`, sửa `0574b4b` |
| T3 phía đọc vé | `87fae2d`, sửa `1203370` |
| T4 staff check-in HTTP | `b16432a`, sửa `2e453ed` |
| T5 Vé của tôi HTTP | `ee6a7d0`, sửa `2ae1b9b` |
| T6 link xem đơn của khách | `a2066c9`, `218f9ec`, sửa `c5db889` |
| T7 dọn model legacy | `f62e466`, `0227ad5` |
| Sửa theo review toàn nhánh | `162707f` |

### Review (Codex chỉ đọc, `service_tier` default)

T2–T6: lượt đầu mỗi task `CHANGES_REQUESTED`, lượt hai `APPROVED`. Toàn nhánh: lượt đầu (`0227ad5`) `CHANGES_REQUESTED` 1 P2 + 2 P3, `APPROVED` tại `162707f`. Một lần gửi lại bị chặn vì hết quota (hai account cùng mốc reset), gửi lại sau đó thì chạy.

Lỗi đáng chú ý do review tìm ra: lỗi rollback bị bọc làm mất lỗi driver (T2); guard tài khoản dùng trạng thái đã cache nên tài khoản bị khóa giữa request vẫn xem được vé, hoặc check-in được (T5, hai ca đỏ trước khi sửa); test race có thể mở dọn fixture khi chưa biết đủ connection của worker (toàn nhánh).

### Test cuối phase (tại `162707f`, stack verify, số dòng 37 bảng trước = sau)

| Suite | Kết quả | Baseline P9 |
|---|---|---|
| unit | 495 / 1203 | 495 / 1203 |
| feature | 807 / 11668 | 702 / 10006 |
| integration | 1563 / 32947 | 1539 / 32424 |
| destructive (disposable `cbp9disposable20261128`, đã `down -v`) | 17 / 2388 | 17 / 2388 |
| jsdom | 9/9 file | 9/9 |

Không ca đỏ, không skipped. T-đủ sau T6 (`218f9ec`): unit 495/1203, feature 805/11635, integration 1563/32951. Integration cùng 1563 ca nhưng lệch 4 assertion so với T-cuối, chưa truy nguyên nhân.

Ánh xạ ca: không xóa ca nào (`testAuditFailureRollsBackCheckIn` đổi sang data provider). Feature thêm `Feature/Ticket/{TicketHttpContractTest,CheckinRaceTest}`; integration thêm ca ở `Account/*`, `Checkin/*`, `GuestView/*`. Race 8 process đã chứng minh đỏ được trên bản sao bỏ `FOR UPDATE` và điều kiện `state` (8 lần `checked_in`).

### Lệch và giới hạn đã ghi

1. Trước khi plan được duyệt đã chạy `docker compose ls` (chỉ đọc).
2. T4 và T5 mỗi task một commit thay vì hai.
3. `AccountGate` và `AdminGate` đọc lại tài khoản sau bước gia hạn visitor, nên route admin cũng đổi theo.
4. Ngoài danh sách file của plan: `LegacyHead`, `TicketQueries::dbNow`, `errors/not-found-page.blade.php`; xóa `AppContext::{appKeys,createGuestSession}` và `LegacyCsrf::getOrCreateToken` vì hết caller. `AppContext::requestId()` chỉ còn unit test dùng, xóa cùng `app/Legacy` ở P11.
5. `POST /api/%62ookings/view` (URL mã hóa) khi đọc visitor lỗi trả 503 HTML thay vì 404 JSON; giống các API đặt vé đã chuyển, Codex chấp nhận.
6. T-cuối bắt đầu trước khi có `APPROVED` toàn nhánh (đang chờ quota); review đạt sau đó và code không đổi.
7. Chưa làm theo Q-P9-8: rate limit `/api/bookings/view`, cấu hình cửa sổ check-in, menu staff toàn cục, quét camera, lỗi đếm giờ `checkout.js`.

### Smoke dev `localhost:8080`

Đạt:
- Admin tạm tạo phim, phòng 2×3, suất bắt đầu sau 45 phút và publish.
- Khách (trình duyệt) giữ ghế, thêm combo, đặt, trả giả lập thành công; link trong thư mở đơn có một QR, fragment token được xóa khỏi URL, console không lỗi.
- Khách đăng nhập: "Vé của tôi" và chi tiết có QR; user khác nhận 404 và không thấy đơn trong danh sách; chưa đăng nhập bị chuyển `/login`; `/staff/checkin` trả 403.
- Staff: quét vé `checked_in`, quét lại `already_checked_in`, mã sai "Không tìm thấy vé" (trình duyệt và API); thiếu CSRF 403, customer 403; DB đúng một audit. Quét thành công và quét lại chỉ làm qua API vì token không được in ra.
- `curl -I /bookings/view`: 405, `Allow: GET`; `HEAD` không tạo visitor; `POST` hai trang và `PUT` API staff trả 405 đúng `Allow`.
- `jobs`, `failed_jobs` rỗng; `worker` và `scheduler` healthy sau khi bật lại. Không đọc log container (ngoài bảng quyền).

Ghi nhận: trên Apache, `public/.htaccess` (có từ trước P9) ghi đè mọi response thành `Cache-Control: no-store, no-cache, must-revalidate`; hai kiểm tra của script smoke đỏ vì đòi đúng `no-store`. Console trang check-in chỉ có lỗi tải của chính request 403/404 cố ý và một dòng info `autofocus`.

Đã xóa đúng dữ liệu thử: user 14–17 (6 `user_roles`), phim 7, phòng 5 (ghế 103–108), suất 10 (6 `showtime_seats`), hold 22–24, đơn 15–16 (2 `booking_items`, 1 `booking_concessions`, 2 `tickets`, 1 `booking_access_tokens`), `payment_transactions` 13–14 (2 `payment_notifications`), `idempotency_keys` 35–38, `audit_logs` 3, `user_sessions` 37–45, 31 `sessions`, 48 key `cache`, 2 thư Mailpit. Trước khi xóa attempt, hai đơn smoke được đổi sang `cancelled` để gỡ khóa ngoại vòng. Khóa chính mọi bảng sau khi xóa khớp đúng trước smoke; suất thử id 5 còn nguyên.
