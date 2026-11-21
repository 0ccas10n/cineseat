# M5c — Staff check-in API + trang `/staff/checkin` (TASKS 10.3, 10.4 phần `Ticket`) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> Dòng trên là khuôn của skill `writing-plans`, không xác nhận runtime có skill `superpowers:*`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò:** Opus điều phối, soát, chạy G4 và stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Quyền Docker/DB/PHPUnit/Git chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 20/11/2026 — **người dùng đã duyệt plan + manifest + Q-M5c-1…6 (20/11/2026)**; G1 xong: branch `feature/m5c-staff-checkin` @ `24293fc`. Chờ writer.

**Goal:** Nhân viên (role `staff` hoặc `admin`, permission `checkin.perform`) mở `/staff/checkin`, quét QR vé bằng máy quét cầm tay (gõ phím + Enter) hoặc dán chuỗi vào ô nhập; server đổi vé `issued` ⇒ `checked_in` đúng một lần trong cửa sổ giờ chiếu, ghi audit, trả kết quả an toàn để màn hình đọc to (`aria-live`). Quét lặp ⇒ 409, vé không tồn tại ⇒ 404, ngoài giờ ⇒ 422. Xong batch = M5 xong = **mốc demo 2**.

**Architecture:** `TicketCheckinService::checkIn(string $rawToken, int $staffUserId, AuditActor $actor): array` — một transaction ngắn: tra `tickets` theo `TokenVault::hashToken(raw)` **`FOR UPDATE`** (JOIN `bookings`, `showtimes`, `booking_items`, `rooms` lấy dữ liệu hiển thị), kiểm trạng thái + cửa sổ giờ bằng đồng hồ DB, `UPDATE tickets SET state='checked_in', checked_in_at, checked_in_by … WHERE id = ? AND state = 'issued'`, `AuditLogger::record(...)` trong cùng tx, commit. `StaffCheckinController` có `page()` (HTML, CSRF như trang admin) và `checkIn()` (JSON). Guard dùng chuỗi `/staff`, `/api/staff/*` có sẵn của hook + `RoleMiddleware` (401/403/CSRF). Không migration, không dependency.

**Tech Stack:** PHP 8.4.13, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (start kèm `--profile mail`), jsdom trên host, stack dev cho G4.

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục M5 (dòng ~300–316: "Staff: `POST /api/staff/checkins` (`token`) → `checked_in` | 409 `already_checked_in` | 404 `ticket_not_found` | 422 `not_in_window` (cửa sổ mặc định: từ `starts_at − 60 phút` tới `ends_at`); trang `/staff/checkin` (ô nhập, kết quả `aria-live`, lịch sử 10 lần quét gần nhất trong phiên). Audit mỗi check-in.", test E03 (2 connection), E04, jsdom check-in page, Acceptance "quét 2 lần ⇒ 1 `checked_in`"); `docs/requirements.md` Q12 (ô nhập, không camera); `config/permissions.php` (`checkin.perform` đã có cho `staff` + `admin`); `TASKS.md` 10.3, 10.4. Đường dẫn/dòng là snapshot lúc lập plan.

## Snapshot và phạm vi

- Git (đọc-only): branch `feature/auth-nav-logout`, HEAD `24293fc` (C2 batch UX). Working tree: `AGENTS.md`, `docs/ai-tooling.md` (M) + untracked legacy — **bảo toàn**.
- Branch thực thi: `feature/m5c-staff-checkin` tách từ `24293fc` (Opus tạo khi được duyệt).
- Hiện trạng: `config/permissions.php` có permission `checkin.perform` (role `staff`, `admin`) nhưng **chưa** có route production nào dưới `/staff` hay `/api/staff` (chỉ probe trong `StaffRouteGuardTest`). Hook đã có nhánh `/api/staff*` (`RoleMiddleware::handle` ⇒ JSON 401/403/503, CSRF cho method ghi) và `/staff*` (`authorize` ⇒ `guardFailure` HTML; batch UX đã gán menu cả khi 403). `AuditLogger` chưa có consumer production (comment `shortcut:` hẹn M2/M5c thêm allowlist).
- **Ngoài phạm vi:** quét bằng camera (Q12), hoàn tác check-in, vé `void` do hoàn tiền (M7), báo cáo/thống kê check-in, menu staff toàn cục (Q-M5c-5), rate limit check-in.

## Quyết định đã duyệt (20/11/2026)

| # | Đề xuất của Opus | Phương án khác |
|---|---|---|
| Q-M5c-1 | **Vé không dùng được** (ticket `void`, booking khác `confirmed`, hoặc suất `cancelled`/`draft`) ⇒ **409 `ticket_void`** (mã riêng để nhân viên biết "vé đã hủy", khác "đã check-in"). | Gộp vào 404 `ticket_not_found` (nhân viên không phân biệt được) |
| Q-M5c-2 | **Cửa sổ check-in:** `starts_at − 60 phút ≤ now ≤ ends_at`, so bằng `UTC_TIMESTAMP(6)` của DB; 60 phút là hằng số trong service (`shortcut:` đưa vào config khi rạp cần đổi). | Đưa vào `config/app.php` ngay |
| Q-M5c-3 | **Dữ liệu trả về cho màn hình nhân viên:** ghế, tên phim, phòng, giờ chiếu (giờ VN), 8 ký tự đầu mã đơn, giờ check-in. **Không** trả tên/email/SĐT khách, không trả token. 409 `already_checked_in` kèm giờ check-in trước đó. | Thêm tên khách |
| Q-M5c-4 | **Lịch sử 10 lần quét gần nhất:** chỉ trong bộ nhớ JS của trang (mất khi tải lại), mỗi dòng: giờ quét, kết quả, ghế/phim nếu có — **không bao giờ** lưu/hiện token; không `localStorage`/`sessionStorage`. | Lưu `sessionStorage` (giữ qua F5) |
| Q-M5c-5 | **Lối vào trang:** thêm link "Check-in" vào khối menu quản trị (`admin_nav`) cho admin; staff (không phải admin) vào bằng URL `/staff/checkin` (bookmark) — `shortcut:` menu staff toàn cục cần biết role trên mọi trang (thêm query). Trang `/staff/*` đặt cờ `staff_nav` để hiện link "Check-in" trong menu khi đang ở vùng staff. | Query role trên mọi trang để hiện link cho staff ở mọi nơi |
| Q-M5c-6 | **Dữ liệu G4 trên dev** (mỗi bước duyệt riêng): (a) DML gán role `staff` cho tài khoản `khang2` (INSERT `user_roles`); (b) script stdin (không commit) tạo **suất mới bắt đầu ≈ +40 phút** để cửa sổ check-in mở ngay; (c) người dùng đặt 1–2 đơn mới trên suất đó; suất #1 (20/11 12:00 UTC) dùng cho ca ngoài giờ nếu G4 trước 11:00 UTC, hoặc ca "đã quá giờ" nếu sau 14:00 UTC. Không dùng đơn #1 (token vé đã lộ trong chat). | Dùng đơn cũ #2–#4 |

## Global Constraints

- **Không bao giờ** ghi raw ticket token vào DB, log, audit, response, HTML, URL; chỉ dùng `TokenVault::hashToken(raw)` để tra (UQ `qr_token_hash`). Token đi trong **body** POST (`application/x-www-form-urlencoded`, field `token`) — không đọc từ query.
- Định dạng token: `/\A[A-Za-z0-9_-]{43}\z/D` (cùng regex guest view). Sai định dạng ⇒ 404 `ticket_not_found` **trước** truy vấn DB.
- Quyền: `POST /api/staff/checkins` và `GET /staff/checkin` chỉ cho người có `checkin.perform` (staff, admin) qua `RoleMiddleware` có sẵn; customer ⇒ 403; chưa đăng nhập ⇒ 401 (API) / 302 `/login` (trang); CSRF sai ⇒ 403 `invalid_csrf`. Map route trong `config/permissions.php` phải khớp đúng route router đăng ký (`PermissionMatrixTest::testProtectedRoutesMatchPermissionMapExactly`).
- **Một lần duy nhất:** khóa dòng vé `FOR UPDATE` trong tx; UPDATE có điều kiện `state = 'issued'` và kiểm số dòng = 1; hai request đồng thời cùng token ⇒ đúng 1 `checked_in` + 1 `already_checked_in`.
- Thứ tự quyết định (dưới khóa): không có vé ⇒ 404 `ticket_not_found`; vé `void` / booking ≠ `confirmed` / suất `cancelled` hoặc `draft` ⇒ 409 `ticket_void`; vé `checked_in` ⇒ 409 `already_checked_in` (kèm `checkedInAtLocal`); ngoài cửa sổ ⇒ 422 `not_in_window` (kèm `startsAtLocal`, `windowOpensAtLocal`); còn lại ⇒ 200 `checked_in`. Mọi nhánh lỗi: rollback, **không** ghi audit, không đổi DB.
- Audit (`AuditLogger`, trong cùng tx, trước commit): action `ticket.check_in`, entity `ticket`, entity id = ticket id, actor `AuditActor::forRequest($request, $context->requestId(), 'staff', $userId)`, `before_safe {"state":"issued"}`, `after_safe {"state":"checked_in","checked_in_at":"…"}`; allowlist `['ticket' => ['state', 'checked_in_at']]`. Audit lỗi ⇒ rollback cả check-in (fail-closed) ⇒ 503.
- `checked_in_by` = user id nhân viên; `checked_in_at` = `UTC_TIMESTAMP(6)` của DB (cùng giá trị trả về/audit).
- Response JSON: `Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`; lỗi DB/vault ⇒ 503 `service_unavailable` + `error_log('[staff.checkin] unavailable: <Class>')`.
- Trang `/staff/checkin`: HTML, `no-store`, CSRF trong `data-*`; view không có control flow PHP (jsdom đọc bằng regex); JS render bằng `textContent`/`createElement`; không lưu token; xóa ô nhập sau mỗi lần gửi.
- Không sửa `RoleMiddleware`, `AuditLogger`, `AuditActor`, `TokenVault`, `TicketIssuer`, code M2/M5a/M5b. Cần sửa ⇒ dừng, báo Opus.
- PSR-12, LF, comment tiếng Việt, escape view. Không migration.

## Bản đồ source đã đọc

| Source | Ý nghĩa cho batch |
|---|---|
| `config/permissions.php` | `checkin.perform` ∈ `staff`, `admin`; `routes` map "METHOD /path" ⇒ permission; path chưa map ⇒ 403. Hiện chưa có route `/staff`/`/api/staff`. |
| `app/Middleware/RoleMiddleware.php` | `handle()` (API: 401/403 `forbidden`/`invalid_csrf`, 503) và `authorize()` (load + refresh, user active, permission, CSRF cho method ghi qua `getPost(fieldName)` hoặc header). |
| `routes/web.php` hook `/api/staff*`, `/staff*` (~dòng 247–256) | Đã có guard; batch UX gán `nav_authenticated` cả khi 403. Trang staff thành công ⇒ controller chạy. |
| `app/Controllers/AdminShowtimePageController.php::csrfData` | Khuôn cấp CSRF cho trang back-office (`getOrCreateToken` session hiện tại + `headerName()`). |
| `app/Services/Audit/AuditLogger.php`, `AuditActor.php` | `record(PDO $tx, AuditActor, action, entityType, entityId, before, after)` — bắt buộc trong tx của caller, allowlist theo entity, redact; `AuditActor::forRequest`. Chưa có consumer production. |
| Migration 004 `tickets` (dòng 230–262), `audit_logs` (dòng 345–364) | `state IN ('issued','checked_in','void')`, `checked_in_at`, `checked_in_by` FK `users` SET NULL, CHECK `checked_in ⇒ checked_in_at NOT NULL`; UQ `qr_token_hash`. |
| Migration 002 `showtimes` | `status IN ('draft','open','closed','cancelled','completed')`, `starts_at`, `ends_at` (UTC). |
| `app/Models/Ticket.php` (M5b1) | `insertMany`, `findIssuedByBooking`, `findForDisplayByBooking`. |
| `app/Services/Ticket/BookingTicketReadService.php` (M5b1) | Khuôn format giờ hiển thị (UTC ⇒ `displayTimezone`, `d/m/Y H:i`). |
| `tests/Integration/Auth/StaffRouteGuardTest.php`, `PermissionMatrixTest.php` | Probe staff test-only + test map route khớp router đúng tuyệt đối. |
| `tests/Integration/Outbox/OutboxFixtureTrait.php` | `confirmedBooking()` (vé thật, raw token trong payload), `secondPdo()` cho test 2 connection. |
| `public/assets/js/booking-view.js`, `tests/JavaScript/BookingViewPageTest.mjs` (M5b2) | Khuôn JS (IIFE, fetch POST form + CSRF header, chặn bấm chồng) và jsdom. |

## Quyết định suy ra (không cần duyệt thêm — phản bác khi review nếu sai)

| # | Quyết định | Lý do |
|---|---|---|
| D1 | `Ticket::lockForCheckinByHash(string $hash): ?array` — `SELECT t.id, t.state, t.checked_in_at, t.booking_id, b.public_code, b.status AS booking_status, s.status AS showtime_status, s.starts_at, s.ends_at, s.movie_title_snapshot, r.code AS room_code, bi.seat_code_snapshot, UTC_TIMESTAMP(6) AS db_now FROM tickets t JOIN bookings b … JOIN showtimes s … JOIN rooms r … JOIN booking_items bi ON bi.id = t.booking_item_id WHERE t.qr_token_hash = ? FOR UPDATE` (hash 32 byte, sai độ dài ⇒ `InvalidArgumentException`). `Ticket::markCheckedIn(int $id, int $userId, string $now): int` — `UPDATE … SET state='checked_in', checked_in_at=?, checked_in_by=?, updated_at=? WHERE id=? AND state='issued'`. | Một câu khóa lấy đủ dữ liệu + giờ DB. |
| D2 | `TicketCheckinService::checkIn(string $rawToken, int $staffUserId, AuditActor $actor): array{outcome:string, ticket?:array}` với `outcome ∈ {checked_in, already_checked_in, ticket_void, not_in_window, ticket_not_found}`; service tự `beginTransaction`/`commit`/`rollBack` (khuôn service M1/M2); ném `PDOException`/`LogicException` cho controller ⇒ 503. Hằng `WINDOW_BEFORE_MINUTES = 60` (`shortcut:` Q-M5c-2). | Q-M5c-1/2. |
| D3 | `StaffCheckinController::__construct(AppContext, View, Closure(): TicketCheckinService, string $displayTimezone)`; `page(Request)`; `checkIn(Request)` map outcome ⇒ status: `checked_in` 200, `already_checked_in`/`ticket_void` 409, `not_in_window` 422, `ticket_not_found` 404; body `{"ok":bool,"result":<outcome>,"ticket":{seatCode,movieTitle,roomCode,startsAtLocal,bookingCodeShort,checkedInAtLocal?,windowOpensAtLocal?}}` (trường theo Q-M5c-3; không có ⇒ bỏ). | — |
| D4 | Routes: `$router->get('/staff/checkin', …page)`, `$router->post('/api/staff/checkins', …checkIn)`; `config/permissions.php` `routes` thêm `'GET /staff/checkin' => 'checkin.perform'`, `'POST /api/staff/checkins' => 'checkin.perform'`. Nhánh hook `/staff*` thành công ⇒ `$view->assign('staff_nav', true)` (Q-M5c-5). | Khuôn admin. |
| D5 | Layout `main.php`: khối `admin_nav` thêm `<a href="/staff/checkin">Check-in</a>`; nếu `!empty($staff_nav)` và không `admin_nav` ⇒ hiện riêng link "Check-in". Giữ menu tài khoản của batch UX. | Q-M5c-5. |
| D6 | View `staff/checkin.php`: `<section id="staff-checkin" data-checkin-api="/api/staff/checkins" data-csrf-token data-csrf-header>`; form `id="checkin-form"` với `<label for="checkin-token">Mã vé</label><input id="checkin-token" autocomplete="off" autofocus>` + nút "Check-in"; vùng kết quả `id="checkin-result" role="status" aria-live="polite"`; danh sách `id="checkin-history"` (tối đa 10, mới nhất trên cùng); không control flow PHP. | Roadmap; jsdom. |
| D7 | `staff-checkin.js`: submit ⇒ trim giá trị; sai regex ⇒ hiện "Mã vé không hợp lệ", không fetch; đúng ⇒ chặn bấm chồng, xóa ô nhập, `fetch POST` (form body `token=…`, header CSRF, `credentials: same-origin`); render kết quả theo `result` (thông điệp tiếng Việt cố định, màu Bootstrap `alert-success/warning/danger`), thêm vào lịch sử (tối đa 10, không có token); 401/403 ⇒ "Phiên làm việc hết hạn hoặc không có quyền. Vui lòng tải lại trang."; lỗi mạng/5xx ⇒ "Không kết nối được máy chủ. Quét lại." (token **không** giữ để retry — nhân viên quét lại); focus trở lại ô nhập sau mỗi lượt. | Q-M5c-4; máy quét gõ phím + Enter. |

## Review Focus

1. **Một lần duy nhất (E03):** hai connection đồng thời cùng token ⇒ đúng 1 `checked_in`, 1 `already_checked_in`, 1 dòng audit. Test: `testConcurrentScansCheckInExactlyOnce` (Task 2).
2. **Quyền + CSRF:** customer 403, chưa đăng nhập 401/302, CSRF sai 403, staff và admin 200; map route khớp router. Test: Task 3 + regression `PermissionMatrixTest`, `StaffRouteGuardTest`.
3. **Nhánh trạng thái + cửa sổ giờ:** 404/409 void/409 đã check-in/422/200 đúng thứ tự, dùng giờ DB; nhánh lỗi không ghi DB/audit. Test: Task 2.
4. **Không rò token:** DB (ngoài hash), audit, log, response, HTML không có raw token. Test: Task 2/3 + `LogLeakTest` (Task 4).
5. **Trang + JS:** `aria-live`, lịch sử ≤ 10 không token, không storage, chặn bấm chồng, render an toàn. Test: jsdom (Task 4).

---

## Manifest (C1 = 12 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Models/Ticket.php` | M | 1 |
| 2 | `app/Services/Ticket/TicketCheckinService.php` | A | 2 |
| 3 | `tests/Integration/Checkin/TicketCheckinServiceTest.php` | A | 1, 2 |
| 4 | `config/permissions.php` | M | 3 |
| 5 | `app/Controllers/StaffCheckinController.php` | A | 3 |
| 6 | `app/Views/staff/checkin.php` | A | 3 |
| 7 | `app/Views/layouts/main.php` | M | 3 |
| 8 | `routes/web.php` | M | 3 |
| 9 | `tests/Integration/Checkin/StaffCheckinRoutesTest.php` | A | 3 |
| 10 | `public/assets/js/staff-checkin.js` | A | 4 |
| 11 | `tests/JavaScript/StaffCheckinPageTest.mjs` | A | 4 |
| 12 | `tests/Integration/Security/LogLeakTest.php` | M | 4 |
| — | `docs/plans/2026-11-20-m5c-staff-checkin.md` | A | plan |

Test có sẵn đỏ vì route/map mới (vd test liệt kê route staff, test menu layout) ⇒ **dừng, báo Opus** danh sách trước khi sửa. Ngoài manifest ⇒ dừng.

**Thứ tự:** Task 1 → 2 → 3 → 4 (writer) → Verification → dừng. G4 do Opus sau review.

---

### Task 1: `Ticket` khóa theo hash + đánh dấu check-in

**Files:** Modify 1; Create 3 (phần model).

- [ ] **Step 1 (đỏ → xanh, integration, fixture `OutboxFixtureTrait`):**
  - `testLockForCheckinByHashReturnsDisplayFields` — `confirmedBooking(guest: true, seatCount: 2)` ⇒ khóa theo `hashToken(<raw ticket token payload>)` trả đúng vé, ghế, phim, phòng, `booking_status='confirmed'`, `db_now` khác null.
  - `testLockForCheckinUnknownHashReturnsNull`, `testLockRejectsWrongHashLength`.
  - `testMarkCheckedInOnlyFromIssued` — lần 1 ⇒ 1 dòng, `checked_in_by`, `checked_in_at` đúng; lần 2 ⇒ 0 dòng; vé `void` ⇒ 0 dòng.

### Task 2: `TicketCheckinService`

**Files:** Create 2; Modify 3.

- [ ] **Step 1 (đỏ → xanh):** (khóa cửa sổ bằng cách UPDATE `showtimes.starts_at/ends_at` của fixture tương đối với `UTC_TIMESTAMP(6)`; fixture tự dọn)
  - `testChecksInWithinWindowAndAudits` — `checked_in`; DB `state='checked_in'`, `checked_in_by` = staff id; đúng 1 `audit_logs` (`ticket.check_in`, `entity_type='ticket'`, `actor_kind='staff'`, `actor_user_id`, `before_safe`/`after_safe` đúng allowlist).
  - `testSecondScanIsAlreadyCheckedIn` — lần 2 ⇒ `already_checked_in` + `checkedInAtLocal`; không thêm audit.
  - `testConcurrentScansCheckInExactlyOnce` (E03) — connection A khóa (`beginTransaction` + gọi tới bước khóa qua service trên PDO A, giữ tx), connection B gọi `checkIn` cùng token (chờ khóa) — writer dựng bằng 2 tiến trình hoặc 2 PDO + `innodb_lock_wait_timeout` ngắn theo khuôn race test có sẵn `tests/Integration/Hold/HoldServiceRaceTest.php` / `IdempotencyRaceTest.php` (và `secondPdo()` của `OutboxFixtureTrait`); kết quả: đúng 1 `checked_in`, 1 `already_checked_in`, 1 dòng audit.
  - `testOutsideWindowIsNotInWindow` — `starts_at` = now + 2 giờ ⇒ `not_in_window` (+ `windowOpensAtLocal`); `ends_at` = now − 1 phút ⇒ `not_in_window`; biên `starts_at − 60 phút` = now − 1 giây ⇒ `checked_in`.
  - `testVoidOrUnconfirmedOrCancelledIsTicketVoid` — vé `void`; booking `cancelled` (UPDATE fixture, bỏ qua ràng buộc nếu CHECK cho phép — nếu CHECK chặn, ghi lý do và chỉ test vé `void` + suất `cancelled`); suất `cancelled` ⇒ `ticket_void`, không đổi DB, không audit.
  - `testUnknownOrMalformedTokenIsNotFound` — token ngẫu nhiên hợp lệ định dạng ⇒ `ticket_not_found`; sai định dạng (42/44 ký tự, `+`, `/`, `=`) ⇒ `ticket_not_found` và **0** truy vấn `tickets` (`FaultInjectingPdo::executeCount`).
  - `testAuditFailureRollsBackCheckIn` — `FaultInjectingPdo` làm INSERT `audit_logs` lỗi ⇒ exception, vé vẫn `issued`.
  - `testRawTokenNeverPersistedOrLogged` — sau check-in: raw token (và base64/urlencode) không có trong `audit_logs` (mọi cột), `tickets` (ngoài hash/ciphertext), `error_log` (chuyển tạm sang file).
- [ ] **Step 2:** đột biến trong bộ nhớ: bỏ `AND state = 'issued'` + bỏ kiểm số dòng ⇒ `testConcurrentScansCheckInExactlyOnce` hoặc `testSecondScanIsAlreadyCheckedIn` **đỏ**; source giữ hash.

### Task 3: Controller + route + permission + view + layout

**Files:** Create 5, 6, 9; Modify 4, 7, 8.

- [ ] **Step 1 (đỏ → xanh, router thật):** `StaffCheckinRoutesTest`
  - `testStaffAndAdminCanOpenPage` — 200, `no-store`, CSRF trong `data-csrf-token` = `getOrCreateToken(session)`, có `aria-live`, có link "Check-in" trong menu.
  - `testCustomerForbiddenAndGuestRedirected` — customer `GET /staff/checkin` ⇒ 403 (menu đã đăng nhập); khách ⇒ 302 `/login`.
  - `testApiRequiresSessionPermissionAndCsrf` — không cookie ⇒ 401; customer ⇒ 403 `forbidden`; staff thiếu/sai CSRF ⇒ 403 `invalid_csrf`; cả ba ⇒ 0 truy vấn `tickets`.
  - `testApiOutcomesAndStatusCodes` — staff: vé hợp lệ ⇒ 200 `checked_in` + trường Q-M5c-3, **không** có tên/email khách; lặp ⇒ 409 `already_checked_in`; token lạ ⇒ 404; ngoài giờ ⇒ 422; vé void ⇒ 409 `ticket_void`; mọi response `no-store`, JSON.
  - `testTokenInQueryIgnored` — POST body rỗng, `?token=<raw>` ⇒ 404, vé vẫn `issued`.
  - `testServiceFailureIs503` — vault/DB lỗi (FaultInjectingPdo) ⇒ 503 `service_unavailable`, log chỉ tên lớp.
- [ ] **Step 2:** Regression: `tests/Integration/Auth/` (đặc biệt `PermissionMatrixTest`, `StaffRouteGuardTest`, `AuthNavigationTest`), `tests/Integration/Admin/`, `tests/Integration/Account/`, `tests/Integration/Home/`.

### Task 4: JS + jsdom + log leak

**Files:** Create 10, 11; Modify 12.

- [ ] **Step 1 (đỏ → xanh):** `StaffCheckinPageTest.mjs` (khuôn `BookingViewPageTest.mjs`, đọc view thật):
  - `submitPostsTokenInBody` — nhập 43 ký tự + submit ⇒ 1 `fetch` POST `/api/staff/checkins`, body `token=…`, header CSRF đúng, URL không chứa token; ô nhập rỗng sau gửi; focus về ô nhập.
  - `invalidTokenNoFetch` — 42 ký tự / ký tự lạ ⇒ 0 fetch, thông báo không hợp lệ.
  - `rendersEachOutcome` — 200/409 đã check-in/409 void/404/422 ⇒ thông điệp đúng trong `#checkin-result` (`aria-live`), lớp alert đúng; dữ liệu server render bằng `textContent` (payload `movieTitle` chứa HTML ⇒ hiện dạng chữ).
  - `historyKeepsTenWithoutToken` — 12 lần quét ⇒ lịch sử 10 dòng, mới nhất trên cùng, không dòng nào chứa token.
  - `noDoubleSubmitAndNoStorage` — bấm 2 lần khi đang chờ ⇒ 1 fetch; `localStorage`/`sessionStorage` rỗng; console không có token.
  - `sessionAndNetworkErrors` — 401/403 ⇒ thông báo tải lại trang; reject/503 ⇒ thông báo quét lại.
- [ ] **Step 2:** đột biến JS (file tạm ngoài repo qua biến môi trường): ghi token vào lịch sử ⇒ `historyKeepsTenWithoutToken` đỏ; file thật giữ hash.
- [ ] **Step 3:** `LogLeakTest` thêm ca sentinel qua Apache verify: `POST /api/staff/checkins` body `token=<sentinel 43 ký tự>` (không cookie ⇒ 401) + `GET /staff/checkin?token=<sentinel>` (⇒ 302) ⇒ sentinel không có trong access/error log; dọn session test tạo ra (khuôn ca guest view M5b2, ghi nhận session **trước** assertion status).

---

## Verification (writer, trước bàn giao)

| Gate | Lệnh / kiểm | Đạt khi |
|---|---|---|
| P1 | Script đọc-only như batch trước (UUID DB, count `bookings`, `tickets`, `outbox_messages`, `booking_access_tokens`, `payment_transactions`, `audit_logs`, `user_sessions`) | đúng UUID; payment/outbox/ticket/token/audit theo baseline (ghi lại); |
| V1 | `php -l` mọi PHP trong manifest | 0 lỗi |
| V2 | Targeted: `tests/Integration/Checkin/`, `LogLeakTest.php`; jsdom `StaffCheckinPageTest.mjs` | `OK` / exit 0 |
| V3 | Regression Task 3 Step 2; jsdom `BookingViewPageTest.mjs`, `CheckoutPageTest.mjs` (layout đổi) | `OK` / exit 0 |
| V4 | Full suite **hai lần liên tiếp**, cờ display như batch trước | hai `OK (...)` cùng số, 0 skip (flake `Killed` / `ShowtimeControllerTest.php:313` ⇒ ghi nguyên văn, chạy thêm 1 lượt) |
| V5 | Lặp P1 | khớp baseline |
| V6 | SHA256 host = container 12 path; `git diff --check`; `git status --short`; `graphify update .` | khớp, exit 0 |

Bàn giao vào **cuối plan** mục "Bàn giao M5c — writer Codex": snapshot đầu, RED/GREEN + đột biến (PHP, JS), cách dựng test đồng thời E03, V1–V6, lệch + lý do, phần chưa kiểm. Writer **dừng trước review**.

## Gates của Opus

| Gate | Nội dung | Đạt khi |
|---|---|---|
| G1 | Tạo branch `feature/m5c-staff-checkin` từ `24293fc` (duyệt) | HEAD = `24293fc` trên branch mới |
| G3 | Review độc lập read-only (phiên Codex mới mỗi vòng) | PASS |
| G4 | Stack dev (Q-M5c-6, mỗi bước DML/script duyệt riêng): gán `staff` cho `khang2`; tạo suất bắt đầu ≈ +40 phút; người dùng đặt 1 đơn guest 2 ghế trên suất mới. Checklist: (1) `khang2` mở `/staff/checkin` (bookmark) — menu có "Check-in"; `khang` (customer) mở ⇒ 403; (2) quét/dán token vé 1 (lấy bằng cách quét QR trên trang đơn bằng điện thoại rồi dán, hoặc máy quét) ⇒ "Check-in thành công" + ghế/phim; (3) quét lại vé 1 ⇒ "Vé đã check-in lúc …"; (4) vé 2 ⇒ thành công; trang đơn khách hiện "Đã check-in" cho cả hai vé; (5) token sai ⇒ "Không tìm thấy vé"; (6) vé thuộc suất ngoài giờ (đơn #2–#4 trên suất #1 nếu G4 trước 18:00 giờ VN 20/11, hoặc tạo theo Q-M5c-6) ⇒ "Chưa tới giờ check-in"/"Ngoài giờ"; (7) lịch sử ≤ 10 dòng, không có mã vé; 375px + bàn phím. Opus kiểm: DB `tickets.state/checked_in_by`, đúng N dòng `audit_logs` `ticket.check_in`, log không có token (khuôn S5 M5b2). | người dùng PASS + Opus kiểm |
| G2 | Sau G3 + G4, người dùng duyệt: C1 `feat(checkin): add staff ticket check-in API and page (M5c)` (13 path, stage từng path); C2 TASKS **10.3 ✅, 10.4 ✅** + HANDOFF (**M5 xong — mốc demo 2**) | blob staged = working tree; `git diff --cached --check` sạch |

## Rủi ro và giới hạn đã biết

- **Đồng hồ:** cửa sổ dùng giờ DB; nếu đồng hồ container DB lệch thực tế, nhân viên thấy "ngoài giờ" sai — chấp nhận (DB là nguồn sự thật như các job khác).
- **E03 test đồng thời** có thể chậm/giòn nếu dựng bằng lock wait; writer dùng khuôn race test có sẵn của repo, ghi rõ cách dựng.
- **Lối vào staff** chỉ qua bookmark (Q-M5c-5) — chấp nhận cho MVP.
- Nhân viên dán token thô vào ô nhập: token nằm tạm trong DOM tới khi gửi (xóa ngay sau) — cùng mức rủi ro với việc QR hiển thị token.
- Không hoàn tác check-in nhầm (ngoài phạm vi; cần admin DML hoặc tính năng M7).

## Self-review

- **Spec coverage (roadmap M5c):** `POST /api/staff/checkins` (`token`) ⇒ `checked_in` | 409 `already_checked_in` | 404 `ticket_not_found` | 422 `not_in_window` (Task 2–3); cửa sổ `starts_at − 60′ … ends_at` (Q-M5c-2); trang `/staff/checkin` ô nhập + `aria-live` + lịch sử 10 (Task 3–4, Q-M5c-4); audit mỗi check-in (Global Constraints); E03 hai connection (Task 2); E04 quyền/CSRF (Task 3); jsdom check-in page (Task 4); Acceptance "quét 2 lần ⇒ 1 `checked_in`" (Task 2 + G4); 10.4 `Ticket` check-in model + test (Task 1).
- **Placeholder scan:** cách dựng E03 dựa khuôn có sẵn (writer ghi rõ); booking `cancelled` có nhánh dự phòng nếu CHECK chặn; test cũ đỏ vì route mới ⇒ quy tắc dừng.
- **Type consistency:** `lockForCheckinByHash`/`markCheckedIn` (D1) ⇒ service (D2) ⇒ controller (D3); outcome strings thống nhất giữa service, API, JS.

## Bàn giao M5c — writer Codex

### Snapshot đầu

- Branch `feature/m5c-staff-checkin`, HEAD `24293fc04ea910f3aa86f20bf8407bc7c200d2d3`. SHA256 plan trước khi ghi `39271214c2c073146c01df4588a8a5f33437c8865608c69b4360e5c982621420`.
- `git status --short` khớp handoff. `AGENTS.md`, `docs/ai-tooling.md`, hai thư mục tool untracked, năm plan cũ, plan M5c và ba script legacy đã có từ đầu.
- `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail ps` exit 0. App Up, DB và Mailpit Up (healthy). Docker pipe bị sandbox từ chối ở lần gọi mặc định và lệnh chỉ đọc đã chạy qua auto-review. Graphify query cũng chạy qua `py -3.12 -m graphify query` sau khi launcher Windows trong sandbox báo `Access is denied`.

### RED và GREEN

PHPUnit 10.5.67, PHP 8.4.13, container `app` của project verify `cbcancelapiverify20261030a`, UUID pin `ac980b57-d44b-11f1-bed6-eea7761b6d84`. Các hàm trong cùng một lượt chia sẻ dòng tổng kết của lượt đó.

| Ca test | RED quan sát được | GREEN trên source thật |
|---|---|---|
| `testLockForCheckinByHashReturnsDisplayFields`, `testLockForCheckinUnknownHashReturnsNull` | `Call to undefined method App\Models\Ticket::lockForCheckinByHash()` | Đạt |
| `testLockRejectsWrongHashLength` | `Error` thay vì `InvalidArgumentException` vì thiếu method | Đạt |
| `testMarkCheckedInOnlyFromIssued` | `Call to undefined method App\Models\Ticket::markCheckedIn()` | Đạt |
| `testMarkCheckedInDoesNotOverwriteCheckedInOrVoidTicket` | Đột biến A đổi `checked_in_at` của vé đã dùng | Đạt trong V2 |
| `testChecksInWithinWindowAndAudits`, `testSecondScanIsAlreadyCheckedIn`, `testConcurrentScansCheckInExactlyOnce`, `testOutsideWindowIsNotInWindow` | `Class "App\Services\Ticket\TicketCheckinService" not found` | Đạt |
| `testVoidOrUnconfirmedOrCancelledIsTicketVoid`, `testUnknownOrMalformedTokenIsNotFound`, `testAuditFailureRollsBackCheckIn`, `testRawTokenNeverPersistedOrLogged` | Cùng lỗi class chưa có | Đạt |
| `testStaffAndAdminCanOpenPage` | 403 thay cho 200 | Đạt |
| `testCustomerForbiddenAndGuestRedirected` | Đã đạt nhờ guard hiện có | Đạt |
| `testApiRequiresSessionPermissionAndCsrf` | Thiếu header `no-store` | Đạt |
| `testApiOutcomesAndStatusCodes`, `testTokenInQueryIgnored`, `testServiceFailureIs503` | 403 thay cho 422, 404, 503 | Đạt |
| `testStaffCheckinTokenNotLoggedViaApache` | Thêm sau route, chạy trong V2 | Đạt |
| `StaffCheckinPageTest.mjs` | Exit 1, `0/6 checks passed` trước script | Exit 0, `6/6 checks passed` |

- Task 1 RED exit 1, `Tests: 4, Assertions: 62, Errors: 3, Failures: 1.` GREEN exit 0, `OK (4 tests, 95 assertions)`.
- Task 2 RED exit 1, `Tests: 8, Assertions: 149, Errors: 8.` GREEN model + service exit 0, `OK (12 tests, 334 assertions)`. Ca model bổ sung sau đó nằm trong V2.
- Task 3 RED exit 1, `Tests: 6, Assertions: 106, Failures: 5.` GREEN exit 0, `OK (6 tests, 185 assertions)`.

### E03 và fixture

- Connection A gọi service thật qua `FaultInjectingPdo`. Hook sau SELECT `FOR UPDATE` khởi chạy PHP worker B bằng `proc_open`. Token fixture và actor truyền qua stdin. B so danh tính DB với pin rồi báo connection ID trước khi gọi service.
- Connection observer xác nhận `performance_schema.data_lock_waits` ghi B chờ record lock của A trên `tickets`. A tiếp tục UPDATE, audit và commit. B trả `already_checked_in`. Test kiểm A trả `checked_in`, actor lưu trên vé thuộc A và có đúng một audit. Cleanup nhả khóa A trước khi chờ worker, kiểm B đã rời MySQL và chặn xóa fixture nếu B còn kết nối.
- Booking `cancelled` dựng được khi đặt `confirmed_payment_id = NULL` trong cùng UPDATE theo CHECK. Các ca success dọn audit theo ID vé fixture, action và entity type rồi kiểm count trở về baseline.

### Đột biến

PHP nạp class biến đổi từ chuỗi trong bộ nhớ trước khi vào PHPUnit. Hai phép RBAC biến đổi map role đã nạp trong `Permissions`. JavaScript chạy qua file tạm ngoài repo với `STAFF_CHECKIN_JS` và xóa file tạm sau test.

| Phép | Kết quả thật |
|---|---|
| A, bỏ `AND state = 'issued'` | Exit 1, `Tests: 1, Assertions: 24, Failures: 1.` `testMarkCheckedInDoesNotOverwriteCheckedInOrVoidTicket` thấy `checked_in_at` đổi từ `2026-11-20 04:00:00.123456` sang `2026-11-20 04:01:00.654321`. |
| B, bỏ nhánh `checked_in` dưới khóa | Exit 2, `Tests: 1, Assertions: 20, Errors: 1.` `testSecondScanIsAlreadyCheckedIn` báo `LogicException: Số dòng cập nhật vé không hợp lệ.` |
| B bổ sung, bỏ điều kiện vé `void` | Exit 2, `Tests: 1, Assertions: 20, Errors: 1.` `testVoidOrUnconfirmedOrCancelledIsTicketVoid` báo cùng `LogicException`. |
| Bỏ `checkin.perform` khỏi staff | Exit 1, `Tests: 6, Assertions: 253, Failures: 2.` Dataset `staff` và `staff+customer` báo `GET /staff/checkin` trả `forbidden` thay cho `null`. |
| Cấp `checkin.perform` cho customer | Exit 1, `Tests: 6, Assertions: 256, Failures: 1.` Dataset `customer` báo `GET /staff/checkin` trả `null` thay cho `forbidden`. |
| Ghi token vào lịch sử JS | Exit 1, `FAIL historyKeepsTenWithoutToken Lịch sử chứa token.` và `5/6 checks passed`. |

SHA256 file thật trước = sau cho mọi phép đột biến. Giá trị của các file manifest nằm trong V6. `app/Core/Permissions.php` trước = sau `372b58b6ee621de9c36b539343b5a79a0521408ccbf6ba1dfcedd08d852c640f`.

### Phạm vi và cách triển khai

- Người dùng duyệt thêm đúng `tests/Integration/Auth/PermissionMatrixTest.php`. Manifest thực tế 13 path, C1 gồm 14 path tính cả plan. Ma trận ghim 24 route và dùng danh sách cứng hai route M5c cho staff và staff+customer. Phần sửa trong file giới hạn ở ca ma trận và data provider của ca đó.
- Task 2 Step 2 dùng đột biến riêng cho UPDATE và nhánh trạng thái. Nhánh `checked_in` dưới khóa vốn trả ngay khi quét lặp, nên phép bỏ đồng thời điều kiện UPDATE và kiểm row count không đi tới câu UPDATE. Kiểm row count vẫn còn trong service.
- Service nhận múi giờ từ factory và dùng helper format có sẵn. Constructor controller nhận context, view và factory. Lookup dùng `TokenVault::hashToken()` tĩnh nên không cần dựng vault giải mã cho check-in. Ca 503 tiêm lỗi DB.
- Ô nhập ở chế độ chỉ đọc khi POST đang chờ, tránh lượt quét chồng để lại mã trong ô.

### P1 và V1–V6

Lệnh PHPUnit dùng `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit` cùng cờ display đã duyệt. V4 thêm `--do-not-cache-result`.

| Gate | Evidence |
|---|---|
| P1 | Script PHP chỉ SELECT qua `app php`. Exit 0, `VERIFY_BASELINE_OK`. |
| V1 | `php -l` cho 11 file PHP trong manifest mở rộng. Exit 0, mỗi file báo `No syntax errors detected`. |
| V2 | `tests/Integration/Checkin/` và `tests/Integration/Security/LogLeakTest.php`. Exit 0, `OK (32 tests, 807 assertions)`. `StaffCheckinPageTest.mjs` exit 0, `6/6 checks passed`. |
| V3 | `tests/Integration/Auth/`, `Admin/`, `Account/`, `Home/`. Exit 0, `OK (776 tests, 17337 assertions)`. `BookingViewPageTest.mjs` và `CheckoutPageTest.mjs` exit 0, `23/23 checks passed` và `115/115 checks passed`. |
| V4 lượt 1 | Exit 1, `Time: 09:56.464, Memory: 86.00 MB`. `Tests: 2278, Assertions: 34861, Failures: 1.` Dừng theo điều kiện test ngoài manifest đỏ do route mới. |
| V4 lượt 2 | Chưa chạy vì điều kiện dừng. |
| V5 tại điểm dừng | Lặp script P1 chỉ SELECT sau khi lượt V4 thứ nhất kết thúc. Exit 0, danh tính và toàn bộ count khớp P1. |
| V6 | `sha256sum` trong container và `Get-FileHash` trên host exit 0, `SHA256_MATCH=13/13 LF=13/13`. `git diff --check` exit 0, cảnh báo CRLF tại `AGENTS.md` đã sửa từ trước. Status trên branch/HEAD ban đầu gồm đúng 13 file manifest và baseline đầu. `py -3.12 -m graphify update .` exit 0, 5333 nodes, 17535 edges, 205 communities. Lượt cập nhật cuối sau hai file JS exit 0, `No code-graph topology changes detected; outputs left untouched.` |

P1 và lần đọc baseline cuối cùng có cùng output:

```text
verify=1 env=test host=db db=cinema_booking_test user=cinema_app@% mysql=8.4.11 uuid=ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
audit_logs=0
user_sessions=16
VERIFY_BASELINE_OK
```

#### Blocker V4

`tests/Unit/Core/PermissionsTest.php:50` nằm ngoài manifest. `testRealConfigMapsExactlyTheTwentyTwoAdminRoutesToCatalogManage` so sánh toàn bộ `array_keys($config['routes'])` với hằng `ADMIN_ROUTES` gồm đúng 22 route. Sau khi thêm hai route M5c đã duyệt, PHPUnit báo:

```text
1) App\Tests\Unit\Core\PermissionsTest::testRealConfigMapsExactlyTheTwentyTwoAdminRoutesToCatalogManage
Failed asserting that two arrays are identical.
--- Expected
+++ Actual
@@ @@
     19 => 'GET /api/admin/rooms/seats',
     20 => 'POST /api/admin/rooms/update',
     21 => 'POST /api/admin/rooms/seats/update',
+    22 => 'GET /staff/checkin',
+    23 => 'POST /api/staff/checkins',
 ]

/var/www/html/tests/Unit/Core/PermissionsTest.php:50

FAILURES!
Tests: 2278, Assertions: 34861, Failures: 1.
```

Điểm dừng cần Opus xử lý phạm vi. Test này đã có trước M5c và chưa được duyệt sửa. V4 chưa đạt yêu cầu hai lượt liên tiếp. Lỗi trên khác hai ngoại lệ chạy thêm được ghi trong plan.

#### SHA256 host = container

| File | SHA256 |
|---|---|
| `app/Models/Ticket.php` | `e727a9b82693f2518c5a3687c4df862e3bc16d524b3c422daad4fb664a1e7909` |
| `app/Services/Ticket/TicketCheckinService.php` | `6f4347030abfd58e739726ee18f98e088a689cf2f9282df6993df4b6587db12b` |
| `tests/Integration/Checkin/TicketCheckinServiceTest.php` | `315b6e106e2621df0a6ec2d05488939e376cb85a2ac64abc7cde3c42c811f98a` |
| `config/permissions.php` | `8932ba4fd416261f565d23c2cd414ca9896e4082018024605ca4a53c88a70bac` |
| `app/Controllers/StaffCheckinController.php` | `139361d9ef1ce114f72aa85a118934325a0d75387988da709f1ecfa92326c339` |
| `app/Views/staff/checkin.php` | `981c85383cafb7cf6066992cf0b55bb079c17618e8b048864502ecebe1c88df4` |
| `app/Views/layouts/main.php` | `3532d310b48a09d1cfc057454f32d118a62a86b396ad1738824144dadfa4f6b1` |
| `routes/web.php` | `28950b574b82835a4eb1a0d20bdb522c554d5977cec190e918c32431a2f9e508` |
| `tests/Integration/Checkin/StaffCheckinRoutesTest.php` | `95a86f9511d3c2820a76b56180cf0a3930f8215fa7eb9d24bc86e53491bf7cad` |
| `public/assets/js/staff-checkin.js` | `b2e1c770ca02d1e14ba05865fb25c80dc627bd87a7dd9999793f0b7dabb8cfab` |
| `tests/JavaScript/StaffCheckinPageTest.mjs` | `d5b0cd40097dae17b41b00fa53a3dc6dbc042cb5443c6cf69bab53a3e1e36302` |
| `tests/Integration/Security/LogLeakTest.php` | `98a86cea3ab8808252fc0e0076388f9562736d7b08b7f4e2072fcb679380c765` |
| `tests/Integration/Auth/PermissionMatrixTest.php` | `f7d0db5155b1f6b28dec1db0c9741e90e73d514639bd03bada9799bb0787e5e0` |

### Chưa kiểm

- Nhánh kiểm số dòng khác 1 trên source thật chưa có ca riêng. Đột biến bỏ nhánh trạng thái đã đi tới `LogicException` tại kiểm số dòng.
- V4 còn chờ xử lý blocker và hai lượt xanh. G3 review độc lập và G4 trên trình duyệt/stack dev còn chờ Opus điều phối. Commit và đóng batch còn chờ các gate đó.

#### Bổ sung phạm vi PermissionsTest.php — 20/11/2026

Người dùng duyệt thêm `tests/Unit/Core/PermissionsTest.php` vào manifest 13 path của bàn giao trước. Manifest thực tế **14 path**, C1 **15 path** tính cả plan. Test unit cũ ghim chính xác 22 route admin với quyền `catalog.manage`, nên hai route D4 làm V4 đỏ theo điều kiện dừng của plan. Test mới giữ nguyên `ADMIN_ROUTES`, ghim độc lập hai `STAFF_ROUTES`, đối chiếu đúng thứ tự cả 24 key và kiểm quyền từng route (`catalog.manage` cho admin, `checkin.perform` cho staff).

**Đột biến (exit 1).** Preload bản sao class test trong bộ nhớ PHP, chỉ đổi giá trị map của `POST /api/staff/checkins` từ `checkin.perform` sang `catalog.manage` trong config đã nạp. Harness gọi trực tiếp method và in lỗi assertion PHPUnit.

```text
App\Tests\Unit\Core\PermissionsTest::testRealConfigMapsAdminCatalogAndStaffCheckinRoutes
POST /api/staff/checkins
Failed asserting that two strings are identical.

--- Expected
+++ Actual
@@ @@
-'checkin.perform'
+'catalog.manage'
tests/Unit/Core/PermissionsTest.php before=722480d4e323157df2216acf3dd99a08fe483f2f539845f971bfcda31da5f569 after=722480d4e323157df2216acf3dd99a08fe483f2f539845f971bfcda31da5f569
config/permissions.php before=8932ba4fd416261f565d23c2cd414ca9896e4082018024605ca4a53c88a70bac after=8932ba4fd416261f565d23c2cd414ca9896e4082018024605ca4a53c88a70bac
```

**Xác minh lại trên `cbcancelapiverify20261030a` (`compose.verify.yaml`, profile `mail`).** Nhãn Compose khớp project và đường dẫn repo, app bind mount đúng tại `/var/www/html`; danh tính DB và số dòng P1 khớp snapshot ở trên. Cờ PHPUnit `--display-skipped --display-warnings --display-deprecations --display-incomplete --do-not-cache-result`.

- Targeted `tests/Unit/Core/PermissionsTest.php` exit 0, `OK (20 tests, 120 assertions)`.
- V1 `php -l` exit 0 cho 12/12 file PHP trong manifest.
- V4 hai lượt liên tiếp, không có test skip, warning, deprecation hay incomplete trong tổng kết PHPUnit.
  - Lượt 1 exit 0, `Time: 09:52.713, Memory: 86.00 MB`, `OK (2278 tests, 34885 assertions)`.
  - Lượt 2 exit 0, `Time: 09:59.443, Memory: 86.00 MB`, `OK (2278 tests, 34885 assertions)`.
- V5 chỉ SELECT, exit 0. Danh tính DB và cả bảy count khớp P1 giữa hai lượt và sau lượt cuối (`VERIFY_BASELINE_OK`).
- V6 `SHA256_MATCH=14/14 LF=14/14` trước và sau V4, cùng giá trị ở cả hai lần. 13 giá trị trước giữ nguyên như bảng trên. SHA256 path mới `tests/Unit/Core/PermissionsTest.php` là `722480d4e323157df2216acf3dd99a08fe483f2f539845f971bfcda31da5f569`.
- `git diff --check` exit 0, có cảnh báo CRLF hiện hữu tại `AGENTS.md`. Branch `feature/m5c-staff-checkin`, HEAD `24293fc04ea910f3aa86f20bf8407bc7c200d2d3`, index trống và danh sách path working tree khớp snapshot sau khi mở rộng phạm vi. `py -3.12 -m graphify update .` exit 0, cập nhật AST thành 5333 nodes, 17533 edges, 204 communities.
- SHA256 toàn plan trước lần ghi bổ sung là `fa62b48f7b77d148915629e32036a783b498b48434e2eb13178a403ca6a70288`. SHA256 200 dòng gốc vẫn là `39271214c2c073146c01df4588a8a5f33437c8865608c69b4360e5c982621420`. SHA256 toàn plan sau lần ghi nằm trong báo cáo trả về.

Writer dừng ở đây để Opus điều phối G3 và G4. Commit và đóng batch còn chờ hai gate đó.
## Sửa G3 vòng 1 — writer Codex

Ngày 20/11/2026. Branch `feature/m5c-staff-checkin`, HEAD `24293fc04ea910f3aa86f20bf8407bc7c200d2d3`. P0 khớp SHA-256 plan `5a81bc0f25aa125e00eed5ec0fb10f5dfd380fa34697ff10c9a9a323e10ecdfb`, 14/14 path và index trống. SHA-256 200 dòng plan đã duyệt là `39271214c2c073146c01df4588a8a5f33437c8865608c69b4360e5c982621420`.

| Finding | Sửa | Kiểm chứng |
|---|---|---|
| F1 | E03 chặn teardown trước `proc_open`, thu hồi worker trong `finally` lồng. Chỉ gỡ chặn sau khi A hết transaction và observer xác nhận B rời MySQL. | E03 giữ nguyên kiểm tra B thực sự chờ record lock của A, chỉ một lần check-in và một audit. |
| F2 | Hai `faultPdo()` dùng host, port, database, charset và thông tin kết nối từ cùng cấu hình với fixture. Kiểm database, account MySQL, version và UUID trên chính PDO mới. | Test service và route chạy qua kết nối đã xác minh. |
| F3 | Comment `shortcut:` cạnh `staff_nav` nêu đường vào bằng bookmark và thời điểm cần menu staff toàn cục. | Kiểm tra source và regression route. |
| F4 | Sau khi truy vấn khóa trả về, service lấy `UTC_TIMESTAMP(6)` bằng câu riêng trong cùng transaction. Dùng cùng giá trị cho kiểm cửa sổ, hai cột giờ của vé, audit và giờ hiển thị. | `testWindowUsesDbTimeAfterLock` dừng service sau câu lấy khóa rồi poll đồng hồ DB qua mốc đóng. Kết quả `not_in_window`, vé giữ `issued`, 0 audit. |
| O1 | `FOR UPDATE OF t` giới hạn khóa ghi của SELECT có JOIN trên `tickets`. | `testLockOnlyTicketRow` quan sát `performance_schema.data_locks` trước DML của check-in. Có record X-lock trên vé, 0 record lock trên bốn bảng JOIN. |
| F5 | Test Apache ghi nhận cookie session ngay sau từng response, theo thứ tự POST, ghi nhận, GET, ghi nhận. | `LogLeakTest.php` xanh trong targeted. |

Điều chỉnh D1 đã duyệt. MySQL chốt `UTC_TIMESTAMP(6)` ở thời điểm bắt đầu câu lệnh. Dời lần đọc giờ sang sau câu lấy khóa xử lý tình huống vượt giờ đóng trong khi chờ khóa. Dùng `OF t` để tránh giữ khóa ghi trên dữ liệu JOIN dùng chung giữa các vé. Thứ tự kết quả 404, void, đã dùng và kiểm cửa sổ được giữ. Ca F4 dùng hook sau truy vấn trên kết nối thật, kết hợp E03 kiểm riêng việc một worker thực sự chờ khóa vé. [MySQL 8.4 về thời gian](https://dev.mysql.com/doc/refman/8.4/en/date-and-time-functions.html) · [MySQL 8.4 về locking clause](https://dev.mysql.com/doc/refman/8.4/en/select.html)

### RED, GREEN và đột biến

PHPUnit 10.5.67, PHP 8.4.13. RED F4 và RED O1 exit 1. GREEN F4 exit 0, `OK (1 test, 26 assertions)`. GREEN O1 nằm trong kết quả targeted cùng với F4. Lần chạy thử đầu tiên của O1 báo `UnknownClassOrInterfaceException` do dùng sai assertion PHPUnit. Đã sửa assertion và chạy lại RED trước khi sửa SQL. Hai đột biến dùng preload trong bộ nhớ, mỗi lượt exit 1 tại đúng assertion và SHA-256 hai file production trước/sau trùng nhau.

#### RED F4

```text
There was 1 failure:

1) App\Tests\Integration\Checkin\TicketCheckinServiceTest::testWindowUsesDbTimeAfterLock
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'not_in_window'
+'checked_in'

/var/www/html/tests/Integration/Checkin/TicketCheckinServiceTest.php:329

FAILURES!
Tests: 1, Assertions: 22, Failures: 1.
```

#### RED O1

```text
There was 1 failure:

1) App\Tests\Integration\Checkin\TicketCheckinServiceTest::testLockOnlyTicketRow
Failed asserting that two arrays are identical.
--- Expected
+++ Actual
@@ @@
 Array &0 [
-    0 => 'tickets',
+    0 => 'bookings',
+    1 => 'rooms',
+    2 => 'booking_items',
+    3 => 'tickets',
+    4 => 'showtimes',
 ]

/var/www/html/tests/Integration/Checkin/TicketCheckinServiceTest.php:361

FAILURES!
Tests: 1, Assertions: 22, Failures: 1.
```

#### Đột biến F4

```text
There was 1 failure:

1) App\Tests\Integration\Checkin\TicketCheckinServiceTest::testWindowUsesDbTimeAfterLock
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'not_in_window'
+'checked_in'

/var/www/html/tests/Integration/Checkin/TicketCheckinServiceTest.php:331

FAILURES!
Tests: 1, Assertions: 23, Failures: 1.
app/Models/Ticket.php before=1e210047daec1d5f34046f787652ac9bd19643fd50de760d4e7046094c6797cf after=1e210047daec1d5f34046f787652ac9bd19643fd50de760d4e7046094c6797cf
app/Services/Ticket/TicketCheckinService.php before=c70b2281ed8d3b75b2c8b0a56f0dee077fc5ea33b73d67c040bed4c5290770a4 after=c70b2281ed8d3b75b2c8b0a56f0dee077fc5ea33b73d67c040bed4c5290770a4
MUTANT_EXIT=1
```

#### Đột biến O1

```text
There was 1 failure:

1) App\Tests\Integration\Checkin\TicketCheckinServiceTest::testLockOnlyTicketRow
Failed asserting that two arrays are identical.
--- Expected
+++ Actual
@@ @@
 Array &0 [
-    0 => 'tickets',
+    0 => 'bookings',
+    1 => 'rooms',
+    2 => 'booking_items',
+    3 => 'tickets',
+    4 => 'showtimes',
 ]

/var/www/html/tests/Integration/Checkin/TicketCheckinServiceTest.php:363

FAILURES!
Tests: 1, Assertions: 23, Failures: 1.
app/Models/Ticket.php before=1e210047daec1d5f34046f787652ac9bd19643fd50de760d4e7046094c6797cf after=1e210047daec1d5f34046f787652ac9bd19643fd50de760d4e7046094c6797cf
app/Services/Ticket/TicketCheckinService.php before=c70b2281ed8d3b75b2c8b0a56f0dee077fc5ea33b73d67c040bed4c5290770a4 after=c70b2281ed8d3b75b2c8b0a56f0dee077fc5ea33b73d67c040bed4c5290770a4
MUTANT_EXIT=1
```

### Kiểm chứng trên stack verify

Project `cbcancelapiverify20261030a` dùng `compose.verify.yaml` và app bind mount đúng repo tại `/var/www/html`. Lệnh PHPUnit chạy trong service `app` với `CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84`, `--display-skipped --display-warnings --display-deprecations --display-incomplete --do-not-cache-result`.

**V1** `php -l` sáu file PHP đã sửa, exit 0.

```text
No syntax errors detected in app/Models/Ticket.php
No syntax errors detected in app/Services/Ticket/TicketCheckinService.php
No syntax errors detected in tests/Integration/Checkin/TicketCheckinServiceTest.php
No syntax errors detected in tests/Integration/Checkin/StaffCheckinRoutesTest.php
No syntax errors detected in routes/web.php
No syntax errors detected in tests/Integration/Security/LogLeakTest.php
```

**V2** `tests/Integration/Checkin/` và `tests/Integration/Security/LogLeakTest.php`, exit 0.

```text
...............................                                34 / 34 (100%)

Time: 00:18.725, Memory: 14.00 MB

OK (34 tests, 863 assertions)
```

**E03 và F4** Ba lượt liên tiếp, mỗi lượt `--filter 'testConcurrentScansCheckInExactlyOnce|testWindowUsesDbTimeAfterLock'`, exit 0.

```text
E03_F4_RUN=1
Time: 00:05.118, Memory: 12.00 MB

OK (2 tests, 61 assertions)

E03_F4_RUN=2
Time: 00:05.276, Memory: 12.00 MB

OK (2 tests, 61 assertions)

E03_F4_RUN=3
Time: 00:05.203, Memory: 12.00 MB

OK (2 tests, 61 assertions)
```

**V3** `tests/Integration/Auth/`, `Admin/`, `Account/`, `Home/`, `Hold/`, exit 0.

```text
.                                                   895 / 895 (100%)

Time: 03:52.518, Memory: 54.00 MB

OK (895 tests, 20154 assertions)
```

**jsdom** `StaffCheckinPageTest.mjs`, `BookingViewPageTest.mjs` và `CheckoutPageTest.mjs`, cả ba exit 0.

```text
6/6 checks passed
23/23 checks passed
115/115 checks passed
```

**V4** Full suite hai lượt liên tiếp, cả hai exit 0, cùng số test và assertion. Tổng kết ghi nhận 0 skip, warning, deprecation và incomplete.

Lượt 1

```text
Time: 09:57.217, Memory: 86.00 MB

OK (2280 tests, 34941 assertions)
```

Lượt 2

```text
Time: 09:59.304, Memory: 86.00 MB

OK (2280 tests, 34941 assertions)
```

**V5** Baseline sau V4 khớp P1. Output giống nhau trước lượt 1, giữa hai lượt và sau lượt 2, exit 0.

```text
cinema_booking_test|cinema_app@%|8.4.11|ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
audit_logs=0
user_sessions=16
active_vip=1
VERIFY_BASELINE_OK
```

**V6** SHA-256 trên host và container trùng nhau trước và sau V4, `SHA256_MATCH=14/14 LF=14/14`. `git diff --check` exit 0, có cảnh báo CRLF hiện hữu ở `AGENTS.md`. Branch, HEAD, index trống và danh sách working tree khớp P0. `py -3.12 -m graphify update .` exit 0, cập nhật AST thành 5339 nodes, 17555 edges và 212 communities.

| File | SHA-256 |
|---|---|
| `app/Models/Ticket.php` | `1e210047daec1d5f34046f787652ac9bd19643fd50de760d4e7046094c6797cf` |
| `app/Services/Ticket/TicketCheckinService.php` | `c70b2281ed8d3b75b2c8b0a56f0dee077fc5ea33b73d67c040bed4c5290770a4` |
| `tests/Integration/Checkin/TicketCheckinServiceTest.php` | `cf2979e8431676074c7a81b4d83f9a9647b32598654e28a39d00c56a37273f97` |
| `config/permissions.php` | `8932ba4fd416261f565d23c2cd414ca9896e4082018024605ca4a53c88a70bac` |
| `app/Controllers/StaffCheckinController.php` | `139361d9ef1ce114f72aa85a118934325a0d75387988da709f1ecfa92326c339` |
| `app/Views/staff/checkin.php` | `981c85383cafb7cf6066992cf0b55bb079c17618e8b048864502ecebe1c88df4` |
| `app/Views/layouts/main.php` | `3532d310b48a09d1cfc057454f32d118a62a86b396ad1738824144dadfa4f6b1` |
| `routes/web.php` | `dc7ea23c5aff8e53d986f9a4fde7366a1563edfc6d8583d3550ee388415a0044` |
| `tests/Integration/Checkin/StaffCheckinRoutesTest.php` | `00a1fcaef609419a718d6a49cb41de271e6fdb37e2522df356bd640b6d036553` |
| `public/assets/js/staff-checkin.js` | `b2e1c770ca02d1e14ba05865fb25c80dc627bd87a7dd9999793f0b7dabb8cfab` |
| `tests/JavaScript/StaffCheckinPageTest.mjs` | `d5b0cd40097dae17b41b00fa53a3dc6dbc042cb5443c6cf69bab53a3e1e36302` |
| `tests/Integration/Security/LogLeakTest.php` | `54aa92276ea86896a1ddfa244e0d2d289307e463497333576b3df3667f13d561` |
| `tests/Integration/Auth/PermissionMatrixTest.php` | `f7d0db5155b1f6b28dec1db0c9741e90e73d514639bd03bada9799bb0787e5e0` |
| `tests/Unit/Core/PermissionsTest.php` | `722480d4e323157df2216acf3dd99a08fe483f2f539845f971bfcda31da5f569` |

### Gate còn lại

M5c đã sửa đủ F1–F5 và O1, V1–V6 đạt theo bằng chứng của writer. G3 vòng tiếp theo cần reviewer độc lập, G4 trình duyệt thật còn chờ. Chưa stage, commit hay đóng batch.

## Sửa G3 vòng 2 — writer Codex

- P0 trên `feature/m5c-staff-checkin`, HEAD `24293fc04ea910f3aa86f20bf8407bc7c200d2d3`, index trống, SHA-256 manifest khớp 14/14. SHA-256 plan đầu lượt `c9a876085d0e9201e0dd8467866ec738e590a06be39c4d4a55daaf6c0dfe8e0e`.
- F3 đổi chú thích `shortcut` của bookmark staff thành một câu có dấu phẩy theo mẫu repo.
- F8 chọn phương án (a). Dựng service trước khi đặt giờ đóng, tăng đệm từ 2 lên 5 giây và deadline poll từ 5 lên 10 giây. Khoảng đệm hữu hạn vẫn có thể cạn nếu runner bị treo quá lâu trước khi hook kiểm tra. Ca test tiếp tục yêu cầu cửa sổ còn mở tại hook, kết quả `not_in_window`, vé `issued` với dữ liệu lưu giống ban đầu và 0 audit cho vé.
- F7 Opus bác finding theo quy ước view HTML thuần và yêu cầu D6 cho jsdom. F6 Opus hoãn vào backlog của handler 405 chung.

### Kiểm chứng lượt sửa

- `git diff --check` exit 0, cảnh báo CRLF hiện hữu tại `AGENTS.md`. Host `HOST_LF=14/14 CHANGED=2/14`. HEAD, index trống và danh sách working tree khớp P0.
- `py -3.12 -m graphify update .` exit 0, `Rebuilt: 5339 nodes, 17555 edges, 218 communities`.
- `docker compose --env-file .env -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail ps` exit 1 ở context `desktop-linux`. `docker desktop status` trả `Could not retrieve status. Is Docker Desktop running?`.

```text
failed to connect to the docker API at npipe:////./pipe/dockerDesktopLinuxEngine; check if the path is correct and if the daemon is running: open //./pipe/dockerDesktopLinuxEngine: The system cannot find the file specified.
```

- `NOT_VERIFIED` trong lượt này gồm P1, V1 lint hai file, ba lượt E03/F8, đột biến F4 preload và đối chiếu hash trước/sau phép đột biến, targeted Checkin/LogLeak/Auth, V4 hai lượt full suite, V5 baseline DB, và phần V6 so SHA-256 host/container. Điểm mở lại runtime là Docker Desktop Linux Engine và stack verify chỉ định phải hoạt động, sau đó xác nhận danh tính stack và P1 trước PHPUnit.
- G3 review độc lập, G4 trình duyệt, commit và đóng batch còn chờ.

### SHA-256 manifest trên host

| File | SHA-256 |
|---|---|
| `app/Models/Ticket.php` | `1e210047daec1d5f34046f787652ac9bd19643fd50de760d4e7046094c6797cf` |
| `app/Services/Ticket/TicketCheckinService.php` | `c70b2281ed8d3b75b2c8b0a56f0dee077fc5ea33b73d67c040bed4c5290770a4` |
| `tests/Integration/Checkin/TicketCheckinServiceTest.php` | `07f8ed2cce6e236c2452c0de7cdee38317946a9ac177ee9cf823db1527dd09a5` |
| `config/permissions.php` | `8932ba4fd416261f565d23c2cd414ca9896e4082018024605ca4a53c88a70bac` |
| `app/Controllers/StaffCheckinController.php` | `139361d9ef1ce114f72aa85a118934325a0d75387988da709f1ecfa92326c339` |
| `app/Views/staff/checkin.php` | `981c85383cafb7cf6066992cf0b55bb079c17618e8b048864502ecebe1c88df4` |
| `app/Views/layouts/main.php` | `3532d310b48a09d1cfc057454f32d118a62a86b396ad1738824144dadfa4f6b1` |
| `routes/web.php` | `a42c891a3bc6537697b24dd1eec99ff1431b5cfdfd4f47dcbe827e55bc7afc54` |
| `tests/Integration/Checkin/StaffCheckinRoutesTest.php` | `00a1fcaef609419a718d6a49cb41de271e6fdb37e2522df356bd640b6d036553` |
| `public/assets/js/staff-checkin.js` | `b2e1c770ca02d1e14ba05865fb25c80dc627bd87a7dd9999793f0b7dabb8cfab` |
| `tests/JavaScript/StaffCheckinPageTest.mjs` | `d5b0cd40097dae17b41b00fa53a3dc6dbc042cb5443c6cf69bab53a3e1e36302` |
| `tests/Integration/Security/LogLeakTest.php` | `54aa92276ea86896a1ddfa244e0d2d289307e463497333576b3df3667f13d561` |
| `tests/Integration/Auth/PermissionMatrixTest.php` | `f7d0db5155b1f6b28dec1db0c9741e90e73d514639bd03bada9799bb0787e5e0` |
| `tests/Unit/Core/PermissionsTest.php` | `722480d4e323157df2216acf3dd99a08fe483f2f539845f971bfcda31da5f569` |

## Runtime G3 vòng 2

Stack verify `cbcancelapiverify20261030a` với `compose.verify.yaml` và `.env`. `app` chạy và bind mount đúng repo vào `/var/www/html`. `db` và `mailpit` healthy. Biến nhận diện app `1/test/db/3306/cinema_booking_test`. PHP 8.4.13, PHPUnit 10.5.67. Lệnh PHPUnit dùng `--display-skipped --display-warnings --display-deprecations --display-incomplete --do-not-cache-result` và UUID verify đã ghim.

HEAD `24293fc04ea910f3aa86f20bf8407bc7c200d2d3`, index trống, 14/14 path khớp bảng hash vòng 2. SHA-256 plan trước khi nối mục này là `06bc2d4d7f02124820cf122c505483950bb093b0f536fd5f32f3d55537e05219`.

**P1/V5.** Bốn lần đọc bằng transaction chỉ đọc, gồm trước V1, sau targeted, giữa hai lượt V4 và sau V4, đều exit 0 và cho cùng output. Kiểm residue theo prefix email fixture M5c cùng các bảng trong baseline P1.

```text
cinema_booking_test|cinema_app@%|8.4.11|ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
audit_logs=0
user_sessions=16
active_vip=1
m5c_fixture_users=0
VERIFY_BASELINE_OK
```

**V1.** Hai lượt `php -l` đều exit 0.

```text
No syntax errors detected in routes/web.php
No syntax errors detected in tests/Integration/Checkin/TicketCheckinServiceTest.php
```

**E03/F8.** Ba lượt liên tiếp với `--filter 'testConcurrentScansCheckInExactlyOnce|testWindowUsesDbTimeAfterLock'`, mỗi lượt exit 0.

```text
E03_F8_RUN=1
Time: 00:08.170, Memory: 12.00 MB

OK (2 tests, 61 assertions)

E03_F8_RUN=2
Time: 00:08.028, Memory: 12.00 MB

OK (2 tests, 61 assertions)

E03_F8_RUN=3
Time: 00:08.366, Memory: 12.00 MB

OK (2 tests, 61 assertions)
```

**Đột biến F4.** Nạp hai lớp PHP từ bản sao trong bộ nhớ và lấy giờ từ câu SQL khóa vé. Ca `testWindowUsesDbTimeAfterLock` đỏ đúng assertion outcome, exit 1. SHA-256 của `Ticket.php` và `TicketCheckinService.php` trùng trước và sau.

```text
F4_SHA256_BEFORE=1E210047DAEC1D5F34046F787652AC9BD19643FD50DE760D4E7046094C6797CF,C70B2281ED8D3B75B2C8B0A56F0DEE077FC5EA33B73D67C040BED4C5290770A4
PHPUnit 10.5.67 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.4.13
Configuration: /var/www/html/phpunit.xml

F                                                                   1 / 1 (100%)

Time: 00:07.781, Memory: 12.00 MB

There was 1 failure:

1) App\Tests\Integration\Checkin\TicketCheckinServiceTest::testWindowUsesDbTimeAfterLock
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'not_in_window'
+'checked_in'

/var/www/html/tests/Integration/Checkin/TicketCheckinServiceTest.php:332

FAILURES!
Tests: 1, Assertions: 23, Failures: 1.
F4_SHA256_AFTER=1E210047DAEC1D5F34046F787652AC9BD19643FD50DE760D4E7046094C6797CF,C70B2281ED8D3B75B2C8B0A56F0DEE077FC5EA33B73D67C040BED4C5290770A4
F4_PHPUNIT_EXIT=1
```

**Targeted Checkin, LogLeak và Auth.** Chạy tuần tự từng lớp trong tiến trình PHPUnit riêng, tổng 202 test và 2.550 assertion.

| File | Exit | PHPUnit |
|---|---:|---|
| tests/Integration/Checkin/StaffCheckinRoutesTest.php | 0 | OK (6 tests, 187 assertions) |
| tests/Integration/Checkin/TicketCheckinServiceTest.php | 0 | OK (15 tests, 420 assertions) |
| tests/Integration/Security/LogLeakTest.php | 0 | OK (13 tests, 256 assertions) |
| tests/Integration/Auth/AuthControllerIntegrationTest.php | 0 | OK (35 tests, 131 assertions) |
| tests/Integration/Auth/AuthNavigationTest.php | 0 | OK (22 tests, 338 assertions) |
| tests/Integration/Auth/AuthServiceIntegrationTest.php | 0 | OK (16 tests, 64 assertions) |
| tests/Integration/Auth/CsrfServiceIntegrationTest.php | 0 | OK (3 tests, 11 assertions) |
| tests/Integration/Auth/PermissionMatrixTest.php | 0 | OK (19 tests, 575 assertions) |
| tests/Integration/Auth/RateLimitTest.php | 0 | OK (23 tests, 134 assertions) |
| tests/Integration/Auth/SessionManagerIntegrationTest.php | 0 | OK (29 tests, 104 assertions) |
| tests/Integration/Auth/StaffRouteGuardTest.php | 0 | OK (16 tests, 309 assertions) |
| tests/Integration/Auth/UserModelIntegrationTest.php | 0 | OK (5 tests, 21 assertions) |

**V4.** Hai full suite liên tiếp có cùng tổng kết, 0 skip, warning, deprecation và incomplete. Không dùng lượt chạy thêm.

Lượt 1, exit 0.

```text
Time: 09:36.845, Memory: 86.00 MB

OK (2280 tests, 34941 assertions)
```

Lượt 2, exit 0.

```text
Time: 09:39.162, Memory: 86.00 MB

OK (2280 tests, 34941 assertions)
```

**V6.** SHA-256 cả 14 path trên host và container khớp bảng manifest vòng 2. Cả 14 path dùng LF và kết thúc bằng LF trên hai môi trường. `git diff --check` exit 0 với cảnh báo CRLF hiện hữu tại `AGENTS.md`.

```text
SHA256_MATCH=14/14 LF=14/14
warning: in the working copy of 'AGENTS.md', CRLF will be replaced by LF the next time Git touches it
DIFF_CHECK_EXIT=0
```

Runtime G3 vòng 2 đạt các mục writer được giao. Review G3 độc lập, G4 trình duyệt, commit và đóng batch còn chờ. Lượt này chỉ nối bằng chứng vào plan.
