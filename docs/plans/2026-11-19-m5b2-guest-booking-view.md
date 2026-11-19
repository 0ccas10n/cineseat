# M5b2 — Link xem đơn cho khách + G4 trình duyệt (TASKS 10.2 phần 2, đóng 4.5) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> Dòng trên là khuôn của skill `writing-plans`, không xác nhận runtime có skill `superpowers:*`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò (Q-M5b-10):** Opus điều phối, soát, chạy G4 và stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Một writer working tree tại một thời điểm. Quyền Docker/DB/PHPUnit/Git chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 19/11/2026 — **người dùng đã duyệt plan + manifest + Q-M5b2-1…3 (19/11/2026)**; G1 xong: branch `feature/m5b2-guest-booking-view` @ `bb4c915`. Chờ writer.

**Goal:** Khách (đơn `user_id IS NULL`) bấm link `<app_url>/bookings/view#token=<raw>` trong email M5a1, trên **bất kỳ** trình duyệt nào, thấy chi tiết đơn + QR từng vé; token không bao giờ tới server qua URL, bị xóa khỏi thanh địa chỉ trước khi gửi request, chỉ đi trong body POST có CSRF. Sau đó G4 trình duyệt trên stack dev kiểm toàn bộ luồng M5a + M5b (email thật qua Mailpit, link guest, link user, QR quét bằng camera) và đóng TASKS 10.2 + 4.5.

**Architecture:** `GET /bookings/view` là trang HTML tĩnh (không đọc query), tạo guest session nếu chưa có để cấp CSRF, nhúng CSRF vào `data-*`. `public/assets/js/booking-view.js` đọc `location.hash`, gọi `history.replaceState` xóa fragment, rồi `POST /api/bookings/view` (`token` trong body form-urlencoded, header `X-CSRF-Token`) — POST đi qua hook `/api/bookings/*` có sẵn (session 401, CSRF 403). `GuestBookingController::view()` kiểm định dạng token, tra `booking_access_tokens` theo `sha256(raw)` (chưa hết hạn, chưa thu hồi), dựng bản đọc bằng `BookingTicketReadService::forBooking()` (M5b1, không sửa) và trả JSON. Không migration, không dependency mới.

**Tech Stack:** PHP 8.4.13, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (start kèm `--profile mail`), jsdom trên host (`NODE_PATH=storage/logs/jsdom/node_modules`), Mailpit dev (`127.0.0.1:8025`).

**Spec:** `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục M5 (dòng 300–316: "Trang guest", `testGetBookingsViewWithQueryTokenDoesNotAuthorize`, `testPostViewRequiresCsrfAndBodyToken`, `testViewResponseHeadersNoStoreNoReferrer`, harness log leak guest token, jsdom guest view, Acceptance "link guest mở được đơn đúng quyền và URL không còn token"); `docs/requirements.md` mục 7 Q4; plan M5a2 G4 (gộp vào đây theo HANDOFF Phiên 69 (e)); plan M5b1 Q-M5b-1…10; `TASKS.md` 4.5, 10.2. Đường dẫn/dòng là snapshot lúc lập plan — đọc lại khi thực thi.

## Snapshot và phạm vi

- Git (đọc-only): branch `feature/m5b1-tickets-owner-view`, HEAD `bb4c915` (C2 M5b1); C1 M5b1 `65488b2`. Working tree có `AGENTS.md`, `docs/ai-tooling.md` (M) và untracked legacy (`.agents/skills/run-tests/`, `.claude/`, 5 plan cũ, 3 `scripts/*`) — **bảo toàn**.
- Branch thực thi: `feature/m5b2-guest-booking-view` tách từ `bb4c915` (Opus tạo khi được duyệt).
- Stack dev (HANDOFF Phiên 69): `db`/`app`/`scheduler` chạy; `.env` có `CINEMA_APP_KEYS`; **không** có `CINEMA_APP_URL`, `CINEMA_MAIL_DSN`, `CINEMA_MAIL_FROM` ⇒ dùng mặc định (`config/app.php`: `app_url = http://localhost:8080`; `config/mail.php`: dev thiếu DSN ⇒ `smtp://mailpit:1025`). DB dev `cinema_booking` thiếu migration 007–009 và rỗng dữ liệu. `mailpit`/`worker` (profile `dev`) chưa bật.
- **Ngoài phạm vi:** QR trong email (Q-M5b-5), rate limit view (Q-M5b-8, chỉ ghi `shortcut:`), check-in (M5c), sửa `ShowtimeControllerTest.php:313`, `bin/demo-scenarios.php` (M9a), merge `main`.

## Quyết định đã duyệt trước (M5b1, áp dụng ở đây)

Q-M5b-3 (token guest là đường đọc riêng, không qua `BookingAccessPolicy`), Q-M5b-4 (QR data URI, không route ảnh), Q-M5b-5 (email không QR), Q-M5b-8 (không rate limit `POST /api/bookings/view` — ghi `shortcut:`), Q-M5b-9 (G4 trên stack dev: migrate 007–009 `--allow-dev-db`, script demo qua stdin không commit, bật `worker` + `mailpit` profile `dev`, mỗi bước duyệt riêng), Q-M5b-10 (vai trò).

## Quyết định đã duyệt (mới, M5b2 — 19/11/2026)

| # | Đề xuất của Opus | Phương án khác |
|---|---|---|
| Q-M5b2-1 | **Dữ liệu catalog demo tái dùng các hàm seed có sẵn** trong `database/seeds/dev/seed_runner.php` (`seedRoles`, `seedCinema`, `seedSeatTypes`, `seedRoom` + `seedSeatsR1`, `seedMoviesAndGenres`, `seedPriceRules`, `seedConcessions`) — idempotent `INSERT … WHERE NOT EXISTS`. Script stdin `require` file runner nhưng **không** gọi `run()`/`runWave2()`/`runWave3()` (wave 3 tạo booking giả). Đây là **cố ý đi vòng guard** "cấm DB dev" của runner, chỉ cho G4, có guard riêng trong script (`DATABASE() = 'cinema_booking'`, `CINEMA_APP_ENV = development`). Suất chiếu tạo qua `ShowtimeCreator::createDraft` + `ShowtimePublisher::publish` (đúng luồng admin). | Tự viết SQL catalog trong script (dài hơn, dễ lệch schema); hoặc thêm cờ `--allow-dev-db` vào `bin/seed.php` (đổi code guard — ngoài phạm vi) |
| Q-M5b2-2 | **Không sửa `.env`**: mặc định `app_url`/mail DSN của dev đã đúng (thay bước `.env` trong Q-M5b-9). Opus xác nhận bằng script in **chỉ** host:port của DSN và `app_url` trong container `app`/`worker` dev. | Ghi tường minh `CINEMA_APP_URL`, `CINEMA_MAIL_DSN` vào `.env` |
| Q-M5b2-3 | **Kiểm QR quét bằng camera:** người dùng quét QR vé bằng điện thoại, báo **8 ký tự đầu** chuỗi đọc được; Opus chạy script đọc-only trong `app` dev giải mã `qr_token_ciphertext` của vé đó và in **đúng 8 ký tự đầu** để so. Token dev, không in đủ chuỗi. | Chỉ xác nhận "điện thoại đọc được chuỗi 43 ký tự" (không chứng minh đúng token) |

## Global Constraints

- **Server không bao giờ đọc token từ URL:** `GET /bookings/view` không đọc `$request->getQuery(...)`; không có route nào nhận `?token=`. `GET /bookings/view?token=<raw hợp lệ>` trả cùng trang tĩnh, không dữ liệu đơn.
- **Token chỉ trong body POST:** `POST /api/bookings/view` đọc `token` bằng `$request->getPost('token')` (form-urlencoded, khuôn `checkout.js:134`). Query `token` bị bỏ qua.
- Định dạng token hợp lệ: chuỗi `/\A[A-Za-z0-9_-]{43}\z/D` (base64url 32 byte, `TokenVault::newToken`). Sai/thiếu/mảng ⇒ 404 `booking_not_found` **trước** mọi truy vấn DB.
- Token sai, hết hạn (`expires_at <= now`), thu hồi (`revoked_at IS NOT NULL`), không tồn tại, hoặc booking không còn ⇒ **cùng** response 404 `{"ok":false,"error":"booking_not_found"}` (status + header + body giống hệt).
- `now` lấy từ DB (`UTC_TIMESTAMP(6)` trong câu SQL), không từ đồng hồ PHP.
- Response của controller (`GET /bookings/view` mọi status, `POST /api/bookings/view` 200/404/503): `Cache-Control: no-store` **và** `Referrer-Policy: no-referrer`. Lỗi 401/403 của hook `/api/bookings/*` giữ nguyên (không chứa dữ liệu đơn).
- Token guest chỉ cấp quyền **đọc**; không route mutate nào nhận token. `BookingAccessPolicy` không đổi.
- Raw guest token và raw ticket token không có trong: HTML trả về, response JSON (ngoài QR SVG đã mã hóa), header, `error_log`, access log, exception message. Log lỗi chỉ ghi tên lớp exception.
- `POST /api/bookings/view` là đọc: **0 ghi DB** ngoài `refreshSession()` của hook. `GET /bookings/view` chỉ được ghi khi tạo guest session (khuôn `AuthController::renderForm`).
- View `booking/view.php` **không có** cấu trúc điều kiện/lặp PHP (jsdom đọc view bằng regex — khuôn M2d3 M3-B); chỉ `<?= $this->e(...) ?>`.
- JS: render bằng `textContent`/`createElement`, **không** `innerHTML` với dữ liệu server; `img.src` chỉ nhận chuỗi bắt đầu `data:image/svg+xml;base64,`. Không `localStorage`/`sessionStorage` cho token; token chỉ trong biến bộ nhớ.
- Không sửa file M5b1 (`BookingTicketReadService`, `TicketQrRenderer`, `AccountBookingController`, view account) hay M2/M5a. Cần sửa ⇒ dừng, báo Opus.
- PSR-12, LF, comment tiếng Việt, không `?>` ở file thuần PHP. Không migration, không dependency.

## Bản đồ source đã đọc

| Source | Ý nghĩa cho batch |
|---|---|
| `routes/web.php:263` (hook `/api/bookings/*`) | POST: load + refresh session, thiếu ⇒ `BookingController::error(401,'no_session')`, CSRF từ `getPost(fieldName)` hoặc header `X-CSRF-Token` ⇒ 403 `invalid_csrf`. `POST /api/bookings/view` dùng lại nguyên vẹn. |
| `routes/web.php` (khối `/api/bookings/pay` … dòng 244) | Khuôn bắt `PDOException` khi load session cho trang HTML ⇒ 503 `health/unavailable` + `no-store`. Dùng cho `GET /bookings/view`. |
| `app/Controllers/AuthController.php:175–200` | Khuôn trang GET cấp CSRF: `currentSessionRow() ?? createGuestSession($request)`, `csrf->getOrCreateToken($id)`. |
| `app/Core/AppContext.php:140–240` | `loadSession` (chỉ SELECT), `refreshSession`, `createGuestSession` (+ phát cookie), `attachSessionCookie` ở entrypoint. |
| `app/Services/Ticket/BookingTicketReadService.php` (M5b1) | `forBooking(array $booking): array` — nhận row **đã kiểm quyền**; vault `null` + confirmed có vé ⇒ `TokenVaultException`; vé lệch ghế ⇒ `UnexpectedValueException`. Trả `code, status, statusLabel, createdAtLocal, customerName, movieTitle, cinemaName, roomCode, startsAtLocal, seats[], concessions[], totalText, tickets[{seatCode,state,stateLabel,qrDataUri}]`. |
| `app/Models/BookingAccessToken.php` | Chỉ có `insert`. Bảng: `token_hash BINARY(32)` UQ, `purpose='view_booking'`, `expires_at`, `revoked_at`; FK CASCADE tới `bookings`. |
| `app/Services/Outbox/BookingConfirmedEmail.php` | Link guest `<app_url>/bookings/view#token=` + `rawurlencode(raw)` (base64url không đổi khi encode). |
| `public/assets/js/payment-status.js`, `app/Views/payment/return.php` | Khuôn JS IIFE `'use strict'`, `fetch` + `credentials: 'same-origin'`, lỗi mạng ⇒ `role="alert"` + nút "Thử lại", 401 ⇒ thông báo hết phiên. |
| `tests/JavaScript/PaymentStatusPageTest.mjs` | Khuôn jsdom: đọc view thật, thay `<?= $this->e(...) ?>` bằng giá trị, cấm `<?` còn lại, `runScripts:'outside-only'`, `fetch` giả kiểm soát được. |
| `tests/Integration/Security/LogLeakTest.php` | Gửi request thật qua Apache verify, `assertSentinelAbsentFromLogs()`; ca JSON body 4xx (dòng 120). |
| `tests/Integration/Outbox/OutboxFixtureTrait.php` | `confirmedBooking(guest: true)` ⇒ payload có `accessToken` raw + ticket raw tokens; vault khóa ngẫu nhiên `tokenKeySpec`. |
| `tests/Integration/Account/AccountBookingRoutesTest.php` (M5b1) | Khuôn dispatch router thật + cookie, `FaultInjectingPdo::executeCount`, `assertSameNotFound`, snapshot bảng không ghi. |
| `database/seeds/dev/seed_runner.php` | Hàm seed catalog idempotent trong namespace `CinemaBooking\Seed`; guard ở `run()`/`assertSeedEnv` cấm `cinema_booking` (Q-M5b2-1). |
| `config/app.php`, `config/mail.php`, `compose.yaml` (`app`, `worker`, `mailpit`) | Mặc định dev đủ cho G4 (Q-M5b2-2); `worker` truyền `CINEMA_APP_URL`/`CINEMA_MAIL_*` rỗng ⇒ mặc định. |

## Quyết định suy ra (không cần duyệt thêm — phản bác khi review nếu sai)

| # | Quyết định | Lý do |
|---|---|---|
| D1 | `BookingAccessToken::findActiveBookingIdByHash(string $tokenHash): ?int` — `SELECT booking_id … WHERE token_hash = ? AND purpose = 'view_booking' AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6) LIMIT 1`. Hash 32 byte binary (`TokenVault::hashToken`); độ dài khác ⇒ `InvalidArgumentException`. | `now` từ DB; dùng UQ `token_hash`. |
| D2 | `GuestBookingController::__construct(AppContext, View, Booking, BookingAccessToken, Closure(): BookingTicketReadService)` (service dựng lười — trang GET không cần vault). Hai method: `page(Request): Response`, `view(Request): Response`. | Khuôn `AccountBookingController` (D8 M5b1). |
| D3 | `page()`: `currentSessionRow() ?? createGuestSession($request)`; render `booking/view` (layout `main`) với `csrf_token`, `csrf_header` (`csrf->headerName()`), `view_api = '/api/bookings/view'`; 200 + `no-store` + `no-referrer`. Không đọc query. | Khuôn `AuthController::renderForm`. |
| D4 | Hook: `GET /bookings/view` ⇒ `loadSession` + `refreshSession` (refresh false ⇒ coi như không session ⇒ controller tạo guest mới); `PDOException` ⇒ 503 HTML `health/unavailable` + `no-store` + `no-referrer`. Đặt cạnh khối payment HTML, **trước** nhánh Identity. `/bookings/views`, `/bookings/view/x` không khớp (so sánh `===`). | Khuôn hook payment. |
| D5 | `view()`: (1) `token = getPost('token')`, không phải chuỗi đúng regex ⇒ 404; (2) `findActiveBookingIdByHash(TokenVault::hashToken(token))` null ⇒ 404; (3) `Booking::findById` null ⇒ 404; (4) `forBooking($booking)` ⇒ 200 `{"ok":true,"booking":{…}}` (`JSON_UNESCAPED_UNICODE`); `TokenVaultException`/`UnexpectedValueException`/`PDOException` ⇒ 503 `{"ok":false,"error":"service_unavailable"}` + `error_log('[bookings.view] unavailable: <Class>')`. Mọi response có `Content-Type: application/json; charset=utf-8`, `no-store`, `no-referrer`. | Global Constraints. |
| D6 | View `booking/view.php`: `<section id="guest-booking" data-view-api data-csrf-token data-csrf-header>`; vùng trạng thái `id="guest-booking-state" role="status" aria-live="polite"` (mặc định "Đang tải đơn đặt vé…"); `id="guest-booking-error" role="alert"`; nút `id="guest-booking-retry" hidden` "Thử lại"; vùng chi tiết `id="guest-booking-detail" hidden` có các phần tử đích (mã đơn, trạng thái, phim, rạp/phòng, giờ chiếu, danh sách ghế, combo, tổng, danh sách vé); dòng nhắc "Không chia sẻ mã QR"; `<script src="/assets/js/booking-view.js" defer>`. | Khuôn `payment/return.php`; jsdom đọc được. |
| D7 | `booking-view.js`: (1) đọc `location.hash`; lấy `token` bằng `URLSearchParams(hash.slice(1)).get('token')`; (2) **luôn** gọi `history.replaceState(null, '', '/bookings/view')` nếu `location.hash !== ''`, **trước** mọi `fetch`; (3) không token hoặc sai regex ⇒ không gọi `fetch`, hiện "Liên kết không hợp lệ hoặc đã hết hạn."; (4) `fetch(viewApi, {method:'POST', credentials:'same-origin', headers:{Accept, 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', [csrfHeader]: csrfToken}, body: 'token=' + encodeURIComponent(token)})`; (5) 200 ⇒ render bằng DOM API, ẩn trạng thái tải; 404 ⇒ "Liên kết không hợp lệ hoặc đã hết hạn."; 401/403 ⇒ "Phiên làm việc đã hết. Vui lòng mở lại liên kết trong email." (không retry); lỗi mạng/5xx/JSON sai ⇒ thông báo lỗi + hiện "Thử lại" (retry dùng token trong bộ nhớ, chặn bấm chồng); (6) không lưu token vào storage, không log ra console. | Roadmap jsdom; token chỉ trong bộ nhớ. |
| D8 | `routes/web.php`: factory `$guestBookingControllerFactory` (cùng `$displayTimezone`, `TokenVault::fromKeySpec($context->appKeys())` trong closure lười); `$router->get('/bookings/view', …page)`, `$router->post('/api/bookings/view', …view)`. | Khuôn factory account. |
| D9 | `shortcut:` cho Q-M5b-8 ở `view()`: `// shortcut: chưa rate limit POST /api/bookings/view (token 256 bit + CSRF), thêm khi có dấu hiệu dò token.` | Q-M5b-8. |
| D10 | Log leak (F1c harness): thêm vào `LogLeakTest` ca `testGuestViewTokenNotLoggedViaApache` — qua Apache verify: `GET /bookings/view?token=<sentinel>` (lấy cookie + CSRF từ HTML), rồi `POST /api/bookings/view` body `token=<sentinel 43 ký tự hợp lệ định dạng>` + header CSRF + cookie ⇒ 404; `Referer: …/bookings/view#token=<sentinel>`; assert sentinel không có trong access/error log. **Thêm** ca luồng thật chỉ khi fixture commit được dữ liệu mà tiến trình Apache đọc được với cùng `CINEMA_APP_KEYS` của container verify: tạo đơn guest confirmed bằng vault từ env, POST token thật ⇒ 200, assert raw guest token + raw ticket token không có trong log; dọn dữ liệu sau test. Nếu fixture hiện có không làm được an toàn (transaction không commit / khóa khác env) ⇒ **không** tự dựng cơ chế mới, ghi lý do, giữ ca sentinel + ca in-process (Task 2 `testViewLogsNoTokens`). | Roadmap R42; tránh dựng fixture mới rủi ro. |

## Review Focus

1. **Token qua URL không cấp quyền:** `GET /bookings/view?token=<hợp lệ>` không chứa dữ liệu đơn; `POST` với token ở query (body rỗng) ⇒ 404. Test: `testGetBookingsViewWithQueryTokenDoesNotAuthorize`, `testPostTokenInQueryIsIgnored` (Task 2).
2. **CSRF + session bắt buộc:** POST không cookie ⇒ 401; sai/thiếu CSRF ⇒ 403; cả hai không truy vấn `booking_access_tokens`. Test: `testPostViewRequiresCsrfAndBodyToken` (Task 2).
3. **404 đồng nhất:** sai định dạng / không tồn tại / hết hạn / thu hồi / booking bị xóa ⇒ cùng status + header + body; sai định dạng ⇒ 0 truy vấn. Test: `testInvalidTokensShareOneNotFound` (Task 2).
4. **Fragment bị xóa trước request + token chỉ trong body:** jsdom kiểm thứ tự `replaceState` trước `fetch`, `location.hash === ''`, URL fetch không chứa token, body chứa. Test: `BookingViewPageTest.mjs` (Task 3).
5. **Không rò token:** response/header/log không chứa raw guest token, raw ticket token. Test: `testViewLogsNoTokens` (Task 2), `LogLeakTest` (Task 4).
6. **Trang mở trên trình duyệt mới:** không cookie ⇒ `GET /bookings/view` tạo guest session + CSRF hợp lệ cho POST ngay sau đó ⇒ 200. Test: `testFreshBrowserFlowWorks` (Task 2).

---

## Manifest (C1 = 9 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `app/Models/BookingAccessToken.php` | M | 1 |
| 2 | `tests/Integration/GuestView/BookingAccessTokenLookupTest.php` | A | 1 |
| 3 | `app/Controllers/GuestBookingController.php` | A | 2 |
| 4 | `app/Views/booking/view.php` | A | 2 |
| 5 | `routes/web.php` | M | 2 |
| 6 | `tests/Integration/GuestView/GuestBookingViewRoutesTest.php` | A | 2 |
| 7 | `public/assets/js/booking-view.js` | A | 3 |
| 8 | `tests/JavaScript/BookingViewPageTest.mjs` | A | 3 |
| 9 | `tests/Integration/Security/LogLeakTest.php` | M | 4 |
| — | `docs/plans/2026-11-19-m5b2-guest-booking-view.md` | A | plan |

C1 = 9 path + plan = **10 path**. Ngoài manifest ⇒ dừng, báo Opus.

**Thứ tự:** Task 1 → 2 → 3 → 4 (writer) → Verification → dừng. Task 5 (G4) do Opus làm sau review G3. Writer **không** cần lệnh runtime đặc biệt ngoài exec PHPUnit/lint/script đọc-only trên verify, jsdom trên host, `graphify update .`.

---

### Task 1: `BookingAccessToken::findActiveBookingIdByHash`

**Files:** Modify 1; Create 2.

- [ ] **Step 1 (đỏ → xanh, integration, fixture `OutboxFixtureTrait`):** `BookingAccessTokenLookupTest`
  - `testFindsActiveTokenOfConfirmedGuestBooking` — `confirmedBooking(guest: true)` ⇒ `findActiveBookingIdByHash(TokenVault::hashToken($payload['accessToken']))` = booking id.
  - `testExpiredRevokedAndUnknownReturnNull` — UPDATE trong fixture: `expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND` ⇒ null; khôi phục, `revoked_at = UTC_TIMESTAMP(6)` ⇒ null; hash ngẫu nhiên ⇒ null.
  - `testBoundaryUsesDatabaseClock` — `expires_at = UTC_TIMESTAMP(6) + INTERVAL 5 SECOND` ⇒ tìm thấy (chứng minh so với DB, không lệch múi giờ PHP).
  - `testRejectsWrongHashLength` — 31/33 byte, chuỗi hex 64 ký tự ⇒ `InvalidArgumentException`.
- [ ] **Step 2:** đột biến (trong bộ nhớ, khuôn M5b1 Task 3 Step 2): bỏ `revoked_at IS NULL` ⇒ ca revoked đỏ; source giữ hash.

### Task 2: Controller + view + route

**Files:** Create 3, 4, 6; Modify 5.

**Interfaces — Produces:** `GET /bookings/view`, `POST /api/bookings/view` theo D2–D5, D8, D9 và Global Constraints. **Consumes:** Task 1, `BookingTicketReadService::forBooking`, hook `/api/bookings/*`.

- [ ] **Step 1 (đỏ → xanh, integration qua router thật, khuôn `AccountBookingRoutesTest`):** `GuestBookingViewRoutesTest`
  - `testPageCreatesGuestSessionAndEmbedsCsrf` — không cookie ⇒ 200, có `Set-Cookie` session (qua `attachSessionCookie` hoặc kiểm `user_sessions` +1), HTML chứa `data-csrf-token` khớp `csrf->getOrCreateToken(<session mới>)`, `data-view-api="/api/bookings/view"`; header `no-store` + `no-referrer`.
  - `testPageReusesExistingSession` — có cookie hợp lệ ⇒ không tạo session mới (`user_sessions` không đổi).
  - `testGetBookingsViewWithQueryTokenDoesNotAuthorize` — đơn guest confirmed; `GET /bookings/view?token=<raw hợp lệ>` ⇒ status + body **giống hệt** `GET /bookings/view` không query cùng session, không chứa mã đơn, tên phim, `data:image/svg+xml`.
  - `testPostViewRequiresCsrfAndBodyToken` — không cookie ⇒ 401 `no_session`; cookie + CSRF sai/thiếu ⇒ 403 `invalid_csrf`; cả ba ⇒ 0 truy vấn `booking_access_tokens` (`FaultInjectingPdo::executeCount`).
  - `testPostTokenInQueryIsIgnored` — POST CSRF đúng, body rỗng, query `token=<raw hợp lệ>` ⇒ 404 giống response chuẩn.
  - `testValidTokenReturnsBookingWithQr` — đơn guest confirmed 2 ghế + combo ⇒ 200, JSON `booking.code` = public code, 2 vé có `qrDataUri` = `TicketQrRenderer::dataUri(<raw ticket token từ payload>)`, combo/tổng đúng; header `no-store` + `no-referrer` + JSON content type.
  - `testInvalidTokensShareOneNotFound` — chuẩn = token đúng định dạng ngẫu nhiên; so status + headers + body (`assertSame`) với: thiếu `token`, `token[]`, 42/44 ký tự, ký tự `+`/`/`/`=`, token hết hạn, thu hồi, token của booking đã bị xóa (DELETE booking test → CASCADE token; nếu FK khác từ chối, dùng token còn nhưng `Booking::findById` null bằng `FaultInjectingPdo` — writer chọn, ghi bàn giao); sai định dạng ⇒ 0 truy vấn `booking_access_tokens`.
  - `testTokenFromOtherBookingTypeNotAccepted` — raw **ticket** token (từ payload) gửi làm view token ⇒ 404 chuẩn.
  - `testFreshBrowserFlowWorks` — không cookie: GET page ⇒ lấy secret session (cookie) + CSRF từ HTML ⇒ POST token thật ⇒ 200.
  - `testViewLogsNoTokens` — `error_log` chuyển tạm sang file trong thư mục tạm (khôi phục ở `finally`), chạy: POST hợp lệ, POST 404, POST với vault hỏng (context `appKeys` khóa khác cùng kid ⇒ QR ẩn) và vault rỗng (⇒ 503) ⇒ file log + mọi response body/header không chứa raw guest token, `base64_encode`/`rawurlencode` của nó, raw ticket token; 503 có dòng `[bookings.view] unavailable: App\Services\Crypto\TokenVaultException`.
  - `testViewPerformsNoWritesBesidesSessionRefresh` — snapshot count + `MAX(created_at)` của `bookings`, `tickets`, `booking_access_tokens`, `outbox_messages`, `audit_logs` trước/sau POST 200 và 404 ⇒ không đổi.
  - `testPageSessionStorageFailureIs503Html` — `FaultInjectingPdo` ném ở lookup session ⇒ 503 HTML, `no-store`, `no-referrer`.
  - `testViewIsReadOnlyCapability` — token guest hợp lệ + CSRF đúng gửi tới `POST /api/bookings/cancel` (body `token`, không `booking_code` của session) ⇒ không hủy được đơn (booking vẫn `confirmed`); chứng minh token không mở quyền mutate.
  - `testPathsDoNotMatchNeighbours` — `/bookings/views`, `/bookings/view/x`, `/api/bookings/views` ⇒ 404 router.
- [ ] **Step 2:** Regression: `tests/Integration/Account/`, `tests/Integration/Payment/PaymentRoutesTest.php`, `tests/Integration/Booking/` (hook `/api/bookings/*` dùng chung), `tests/Integration/Security/FrontControllerBootTest.php`.

### Task 3: JS trang guest + jsdom

**Files:** Create 7, 8.

- [ ] **Step 1 (đỏ → xanh):** `tests/JavaScript/BookingViewPageTest.mjs` (khuôn `PaymentStatusPageTest.mjs`: đọc `app/Views/booking/view.php` thật, thay `<?= $this->e(...) ?>`, cấm `<?` còn lại; `history.replaceState` và `fetch` được bọc để ghi **thứ tự** gọi):
  - `replaceStateBeforeFetch` — URL `http://localhost/bookings/view#token=<43 ký tự>` ⇒ log thứ tự `['replaceState', 'fetch']`; sau đó `location.hash === ''`, `location.pathname === '/bookings/view'`.
  - `tokenOnlyInPostBody` — `fetch` URL đúng `/api/bookings/view` (không `?`), method POST, header CSRF đúng tên/giá trị từ `data-*`, body `token=<token>`; `credentials: 'same-origin'`.
  - `missingOrMalformedTokenNoFetch` — hash rỗng, `#token=`, `#token=abc`, `#foo=bar` ⇒ 0 `fetch`, thông báo "Liên kết không hợp lệ hoặc đã hết hạn."; hash khác rỗng vẫn bị `replaceState` xóa.
  - `rendersBookingSafely` — 200 với `movieTitle = '<img src=x onerror=alert(1)>'` ⇒ hiện dạng chữ, không có phần tử `img` ngoài QR; 2 vé ⇒ 2 `img` QR với `src` data URI và `alt` có mã ghế; `qrDataUri = 'javascript:alert(1)'` hoặc `'https://x/q.svg'` ⇒ không gán `src` (hiện "Mã QR tạm thời không hiển thị được"); `qrDataUri = null` ⇒ cùng thông báo.
  - `notFoundMessage` — 404 ⇒ thông báo không hợp lệ/hết hạn, không nút "Thử lại".
  - `sessionErrorNoRetry` — 401 và 403 ⇒ thông báo mở lại link trong email, không "Thử lại", không `fetch` thêm.
  - `networkErrorRetryUsesMemoryToken` — `fetch` reject ⇒ `role="alert"` có lỗi + "Thử lại" hiện; bấm 2 lần nhanh ⇒ chỉ 1 `fetch` mới, body vẫn chứa token (hash đã rỗng); 503 ⇒ như lỗi mạng.
  - `noTokenPersistence` — sau toàn luồng: `localStorage`/`sessionStorage` rỗng, không `console.log`/`console.error` chứa token (bọc console).
- [ ] **Step 2 (đột biến JS, khuôn M2d3):** biến thể `fetch` trước `replaceState` ⇒ `replaceStateBeforeFetch` đỏ; biến thể dùng `innerHTML` cho tên phim ⇒ `rendersBookingSafely` đỏ. Chạy bằng biến môi trường trỏ file JS tạm ngoài repo (khuôn `PAYMENT_STATUS_JS`), file thật giữ hash.

### Task 4: Log leak qua Apache

**Files:** Modify 9.

- [ ] **Step 1:** Ca sentinel theo D10 (luôn làm). Ca luồng thật theo điều kiện D10 — writer đọc `OutboxFixtureTrait`/`HoldFixtureTrait` để xác định dữ liệu có được commit và thấy được từ connection của Apache không, và khóa `CINEMA_APP_KEYS` của container; ghi quyết định + lý do vào bàn giao.
- [ ] **Step 2:** `tests/Integration/Security/` chạy xanh.

---

## Verification (writer, trước bàn giao)

| Gate | Lệnh / kiểm | Đạt khi |
|---|---|---|
| P1 | Script đọc-only như M5b1 P1 (env verify, UUID DB, count `bookings`, `tickets`, `outbox_messages`, `booking_access_tokens`, `payment_transactions`, `user_sessions`) | đúng UUID; bốn bảng payment/outbox/ticket/token 0 dòng; ghi baseline `bookings`, `user_sessions` |
| V1 | `php -l` mọi PHP trong manifest | 0 lỗi |
| V2 | Targeted: `tests/Integration/GuestView/`, `tests/Integration/Security/LogLeakTest.php`; jsdom `BookingViewPageTest.mjs` | `OK` / exit 0 |
| V3 | Regression: Task 2 Step 2; jsdom `CheckoutPageTest.mjs`, `PaymentStatusPageTest.mjs`, `FakePaymentPageTest.mjs` | `OK` / exit 0 |
| V4 | Full suite **hai lần liên tiếp**, tuần tự, `--do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete` | hai `OK (...)` cùng số, 0 skip. Đỏ do guard `Killed` (flake có sẵn) hoặc `ShowtimeControllerTest.php:313` ⇒ ghi nguyên văn, chạy thêm một lượt, không sửa test đó |
| V5 | Lặp P1 sau V4 | như P1 (`user_sessions` có thể đổi do test — chỉ ghi, không phải tiêu chí) |
| V6 | SHA256 host = container cho 9 path; `git diff --check`; `git status --short`; `graphify update .` | khớp, exit 0 |

Bàn giao thêm vào **cuối plan này** mục "Bàn giao M5b2 — writer Codex": snapshot đầu, bảng RED/GREEN + đột biến (PHP và JS), quyết định D10 (ca luồng thật làm hay không, lý do), V1–V6, phần chưa kiểm. Writer **dừng trước review**.

---

### Task 5: G4 trình duyệt trên stack dev (Opus, sau G3 PASS; gộp G4 M5a2)

Mỗi bước S có lệnh runtime cần **duyệt riêng**; Opus in ra trước khi chạy. Không `docker compose down`, không đụng stack verify, không commit trong bước này.

| # | Việc | Lệnh / chi tiết |
|---|---|---|
| S0 | Preflight đọc-only | `docker compose ps -a` (dev); `bin/migrate.php status --allow-dev-db` trong `app` dev (kỳ vọng thiếu 007–009); count các bảng catalog/booking trên `cinema_booking` (kỳ vọng 0); script in host:port DSN mail + `app_url` trong `app` (Q-M5b2-2). |
| S1 | Migrate dev | `docker compose exec -T app php bin/migrate.php up --allow-dev-db` ⇒ applied 007, 008, 009; `status` ⇒ 9 applied. |
| S2 | Dữ liệu demo | Script PHP qua stdin (file ở scratchpad, không commit) theo Q-M5b2-1: guard `DATABASE()='cinema_booking'` + `CINEMA_APP_ENV=development`; seed catalog (roles, rạp `FIXTURE-CINEMA`, seat types, phòng R1 80 ghế, phim fixture, price rules, concessions); 1 suất qua `ShowtimeCreator::createDraft` + `ShowtimePublisher::publish` (bắt đầu +2 ngày, mở bán ngay, đóng bán trước giờ chiếu). Idempotent: chạy lại ⇒ in `exists`, không tạo thêm. In id suất + số ghế. |
| S3 | Bật mail | `docker compose --profile dev up -d mailpit worker`; `docker compose ps` ⇒ `worker` healthy, `mailpit` Up; `docker compose logs --tail=20 worker` không lỗi cấu hình. |
| S4 | Smoke | `curl` `http://localhost:8080/`, `/bookings/view`, `/account/bookings` (302), `http://127.0.0.1:8025` ⇒ đúng status. |

**Checklist người dùng (mở `http://localhost:8080`, Mailpit `http://127.0.0.1:8025`):**

- **G4-1 Guest + email (gộp M5a2):** tab ẩn danh, đặt 2 ghế + 1 combo, liên hệ bằng email tùy ý ⇒ fake "Trả thành công" ⇒ "Đặt vé thành công". Trong ≤ 1 phút Mailpit có **đúng 1** thư tới email đó, tiêu đề "Xác nhận đặt vé - Cinema Booking", đúng mã đơn/phim/ghế/combo/tổng, link dạng `/bookings/view#token=…` (không `?token=`). (Opus kiểm: outbox `sent`, `docker compose logs worker` chỉ có dòng `[worker] claimed=… sent=…`.)
- **G4-2 Mở link guest trên trình duyệt khác** (hoặc cửa sổ ẩn danh mới, không cookie): trang hiện chi tiết đơn + 2 QR; thanh địa chỉ chỉ còn `/bookings/view` (không `#token`); DevTools Network: `POST /api/bookings/view` có token trong **Payload**, URL không có token; response header `Cache-Control: no-store`, `Referrer-Policy: no-referrer`.
- **G4-3 Quét QR (Q-M5b2-3):** quét 1 QR bằng camera điện thoại ⇒ báo Opus 8 ký tự đầu; Opus so với vé tương ứng.
- **G4-4 Link hỏng:** tải lại trang (fragment đã mất) ⇒ "Liên kết không hợp lệ hoặc đã hết hạn."; sửa tay link thành `?token=<giá trị>` ⇒ không hiện đơn. Opus đặt `revoked_at` cho token đó (DML dev, duyệt riêng) ⇒ mở lại link gốc từ Mailpit ⇒ thông báo không hợp lệ.
- **G4-5 User đăng nhập:** đăng ký tài khoản, đăng nhập, đặt + trả 1 đơn ⇒ Mailpit có đúng 1 thư, link `/account/bookings/show?code=…`; mở link (đã đăng nhập) ⇒ chi tiết + QR; "Vé của tôi" liệt kê đơn; đăng xuất rồi mở lại link ⇒ chuyển `/login`. Người dùng khác (tài khoản thứ hai) mở link đó ⇒ 404.
- **G4-6 Giao diện:** DevTools 375px: `/bookings/view`, `/account/bookings`, `/account/bookings/show` không tràn ngang, QR không vỡ; chỉ bàn phím (Tab/Enter) tới được link/nút, focus nhìn thấy được; DevTools Offline rồi mở link guest ⇒ báo lỗi + "Thử lại", bật mạng bấm "Thử lại" ⇒ hiện đơn.

**Sau G4:** dữ liệu dev **giữ lại** (Q-M5b-9; dùng tiếp cho M5c). `worker`/`mailpit` để chạy hoặc `docker compose --profile dev stop worker mailpit` theo lựa chọn người dùng. Token đã thu hồi ở G4-4 giữ nguyên.

## Gates của Opus

| Gate | Nội dung | Đạt khi |
|---|---|---|
| G1 | Tạo branch `feature/m5b2-guest-booking-view` từ `bb4c915` (duyệt) | `git rev-parse HEAD` = `bb4c915` trên branch mới |
| G3 | Review độc lập read-only (phiên Codex mới mỗi vòng) | PASS |
| G4 | Task 5 | người dùng báo PASS từng dòng G4-1…6 + Opus kiểm DB/log |
| G2 | Sau G3 + G4, người dùng duyệt: C1 `feat(bookings): add guest booking view via fragment token link (M5b2)` (10 path, stage từng path); C2 TASKS **10.2 ✅ + 4.5 ✅** + HANDOFF (kết quả G4, lệch Q-M5b2-1/2) | blob staged = working tree; `git diff --cached --check` sạch |

## Rủi ro và giới hạn đã biết

- **401/403 sau khi fragment đã bị xóa:** token chỉ còn trong bộ nhớ trang; tải lại trang mất token ⇒ người dùng phải mở lại link trong email (chủ ý: không lưu token vào storage).
- Mỗi lần mở trang trên trình duyệt chưa có cookie tạo một guest session (giống trang đăng nhập); không rate limit (Q-M5b-8).
- Ca log leak luồng thật qua Apache phụ thuộc fixture commit được dữ liệu (D10); nếu không, bằng chứng log cho token thật là in-process + G4 thủ công.
- Q-M5b2-1 đi vòng guard seed runner trên DB dev — chỉ trong script không commit, có guard riêng; dữ liệu dev không tái lập từ repo cho tới M9a.
- G4 dùng email tùy ý: Mailpit bắt mọi thư, không gửi ra ngoài (SMTP `mailpit:1025`); kiểm ở S0.
- Flake guard `Killed` và test giòn `ShowtimeControllerTest.php:313` có thể làm đỏ một lượt full suite.

## Self-review

- **Spec coverage (phần M5b2 của roadmap M5):** `GET /bookings/view` tĩnh + CSRF + `no-store`/`no-referrer` + không đọc token từ URL (Task 2); JS `replaceState` trước POST, token trong body (Task 3); token sai/hết hạn/revoked ⇒ 404 `booking_not_found` (Task 1–2); không route `GET ?token=` (Task 2 `testGetBookingsViewWithQueryTokenDoesNotAuthorize`); `testPostViewRequiresCsrfAndBodyToken`, `testViewResponseHeadersNoStoreNoReferrer` (gộp trong các ca 200/404 + page); log leak guest + ticket token (Task 2 in-process, Task 4 Apache); jsdom guest view (Task 3); Acceptance "Mailpit đúng 1 email/đơn" + "link guest mở đúng quyền, URL không còn token" (G4-1, G4-2); browser checklist M5b (G4). Đóng 4.5 + 10.2 sau G2.
- **Placeholder scan:** điểm phụ thuộc fixture (D10 ca luồng thật, booking bị xóa ở `testInvalidTokensShareOneNotFound`) có quy tắc chọn + ghi bàn giao; G4 S-bước có lệnh cụ thể.
- **Type consistency:** `findActiveBookingIdByHash(string): ?int` (D1) dùng ở D5; `forBooking(array): array` (M5b1) không đổi; tên `data-*`/id phần tử ở D6 khớp D7 và jsdom Task 3.

## Bàn giao M5b2 — writer Codex

### Snapshot đầu

- Branch `feature/m5b2-guest-booking-view`, HEAD `bb4c9151fdf6203d8d1fbc36c4f7aed022eb87ac`. SHA256 plan đầu `290b129c51b84119b06dbdb9237ec2ab4d97038dbcd1df692c511e3a06e5d2ee`. SHA256 cuối được báo sau khi append.
- `git --no-optional-locks status --short` khớp snapshot bàn giao. Hai file sửa từ trước là `AGENTS.md` và `docs/ai-tooling.md`. Untracked có `.agents/skills/run-tests/`, `.claude/`, năm plan cũ, plan M5b2 và ba script legacy.
- `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail ps` exit 0. App Up, DB Up (healthy), Mailpit Up (healthy). P1 đọc-only qua `app php` với UUID pin từ HANDOFF. P1 exit 0:

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_NAME=cinema_booking_test
cinema_booking_test | cinema_app@% | 8.4.11 | ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
user_sessions=16
VERIFY_BASELINE_OK
```

### RED, GREEN và đột biến

Lệnh PHP dùng `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete <target>`. JS dùng `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/BookingViewPageTest.mjs`.

| Target | RED | GREEN |
|---|---|---|
| `tests/Integration/GuestView/BookingAccessTokenLookupTest.php` | Exit 1, `Tests: 6, Assertions: 90, Errors: 3, Failures: 3.` Method lookup chưa có. | Exit 0, `OK (6 tests, 95 assertions)` |
| `tests/Integration/GuestView/GuestBookingViewRoutesTest.php` | Exit 1, `Tests: 14, Assertions: 239, Errors: 12.` Hai ca dùng hook hiện có qua. Router trả HTML dạng chuỗi cho route chưa đăng ký. Harness sau đó chuẩn hóa cùng status trước khi gắn cookie. Lượt đầu có code exit 1, `Tests: 14, Assertions: 368, Errors: 1, Warnings: 1.` Test lấy nhầm snapshot tên phim từ payload outbox, đã đổi sang hàng showtime fixture. | Exit 0, `OK (14 tests, 371 assertions)` |
| `BookingViewPageTest.mjs` | Exit 1, `1/22 checks passed` khi JS chưa có. | Exit 0, `22/22 checks passed` |

- PHP mutation qua stdin của `app php -- --do-not-cache-result --filter testExpiredRevokedAndUnknownReturnNull tests/Integration/GuestView/BookingAccessTokenLookupTest.php`. Preload model trong bộ nhớ, bỏ đúng điều kiện `revoked_at IS NULL`. Lần chuẩn bị dùng `eval` giữ thẻ PHP gây lỗi `strict_types declaration must be the very first statement` (exit 255). Lần bỏ thẻ mở, giữ nguyên khai báo PHP, chạy đến assertion thu hồi và exit 1, `Tests: 1, Assertions: 20, Failures: 1.` SHA256 model trên host trước và sau đều `5ec27a5d88d8c2805c2deb6abadeaf179a243a0aa6b032ac0ea97938079559c9`.
- JS mutation dùng `BOOKING_VIEW_JS` trỏ từng file tạm ngoài repo, cùng lệnh jsdom. Di chuyển xóa fragment sau `load()` ⇒ exit 1, `FAIL replaceStateBeforeFetch`, bốn ca fragment lỗi cũng đỏ, `17/22 checks passed`. Dùng `innerHTML` cho tiêu đề phim ⇒ exit 1, `FAIL rendersBookingSafely`, `21/22 checks passed`. SHA256 JS thật trước và sau đều `2502d902d9f263e03df7857b5bc111be0255f51337b8609882fc7e327d7d0fc3`.

### Quyết định triển khai

- Ca booking bị xóa dùng một booking do test sở hữu, không có vé/giao dịch ràng buộc FK RESTRICT. `FaultInjectingPdo::afterExecute` xóa đúng id trên connection fixture sau SELECT token, trước SELECT booking. FK cascade dọn token. Ca xác nhận SELECT booking đã chạy rồi so 404 toàn bộ với token không tồn tại. Teardown hiện có kiểm baseline.
- D10 sentinel dùng Apache thật với GET query, cookie + CSRF từ HTML, POST form và Referer mô phỏng. Hai marker tách cửa sổ log có đúng một GET 200 và một POST 404. Harness barrier chạy trước khi so sentinel với log. Session được ghi nhận bằng cookie do chính request tạo và teardown dọn theo id.
- D10 fixture hiện tại commit dữ liệu nên Apache có thể đọc hàng. Fixture cấp khóa ngẫu nhiên riêng và V5 ghi `VERIFY_APP_KEYS_MISSING` ở stack verify, nên ca này cần thay cấu hình khóa Apache ngoài phạm vi writer. Kết quả token thật và QR thật nằm ở integration in-process, gồm nhánh khóa sai và thiếu khóa. Ca 200 với token thật qua Apache để G4 kiểm.
- GET session hợp lệ refresh theo D4. D4 yêu cầu refresh session đã có, nên GET có thể UPDATE `user_sessions` dù câu Global Constraints chỉ nêu ghi khi tạo session. POST refresh qua hook. Lỗi tạo/đọc session của trang trả cùng 503 HTML riêng tư.
- JS giữ token trong bộ nhớ trong lúc chờ và để retry, xóa tham chiếu sau 200/404/401/403. Nếu `replaceState` thất bại thì dừng trước POST. Kiểm định dạng kết hợp độ dài 43 và alphabet để từ chối cả newline sau token.

### Verification

| Gate | Lệnh hoặc target | Kết quả |
|---|---|---|
| V1 | `app php -l <path>` cho 7 PHP trong manifest | 7/7 exit 0, `No syntax errors detected` |
| V2 | `tests/Integration/GuestView/` | Exit 0, `OK (20 tests, 466 assertions)` |
| V2 / Task 4 | `tests/Integration/Security/LogLeakTest.php` | Exit 0, `OK (12 tests, 221 assertions)` |
| V2 | `BookingViewPageTest.mjs` | Exit 0, `22/22 checks passed` |
| V3 | `tests/Integration/Account/` | Exit 0, `OK (33 tests, 789 assertions)` |
| V3 | `tests/Integration/Payment/PaymentRoutesTest.php` | Exit 0, `OK (43 tests, 826 assertions)` |
| V3 | `tests/Integration/Booking/` | Exit 0, `OK (88 tests, 2568 assertions)` |
| V3 | `tests/Integration/Security/FrontControllerBootTest.php` | Exit 0, `OK (10 tests, 83 assertions)` |
| Task 4 | `tests/Integration/Security/` | Exit 0, `OK (22 tests, 304 assertions)` |
| V3 | jsdom `CheckoutPageTest.mjs`, `PaymentStatusPageTest.mjs`, `FakePaymentPageTest.mjs` | Exit 0 từng lệnh. `115/115 checks passed`, `34/34 checks passed`, `24/24 checks passed` |
| V4 lượt 1 | Full suite, không đối số target | Exit 0, `OK (2234 tests, 33858 assertions)`, `Time: 09:32.364`, 0 skipped |
| V4 lượt 2 | Cùng lệnh, chạy sau khi lượt 1 kết thúc | Exit 0, `OK (2234 tests, 33858 assertions)`, `Time: 09:28.124`, 0 skipped |

V5 đọc lại qua chính P1, kèm kiểm có/thiếu `CINEMA_APP_KEYS` qua config mà không in khóa. Exit 0. Danh tính MySQL và các count khớp P1.

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_NAME=cinema_booking_test
cinema_booking_test | cinema_app@% | 8.4.11 | ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
user_sessions=16
VERIFY_APP_KEYS_MISSING
VERIFY_BASELINE_OK
```

V6 so `Get-FileHash -Algorithm SHA256` và `app sha256sum` cho 9 path. Các file manifest đều dùng LF và có newline cuối. `git diff --check` exit 0, có cảnh báo CRLF ở `AGENTS.md` đã sửa từ trước. Status cuối giữ branch/HEAD, gồm ba file tracked M và sáu file mới thuộc manifest cùng baseline đầu. `py -3.12 -m graphify update .` exit 0, incremental 9 file, 5212 node, 17086 edge. Extractor không tạo symbol cho view HTML có biểu thức escape PHP.

| Path | SHA256 host = container |
|---|---|
| `app/Models/BookingAccessToken.php` | `5ec27a5d88d8c2805c2deb6abadeaf179a243a0aa6b032ac0ea97938079559c9` |
| `tests/Integration/GuestView/BookingAccessTokenLookupTest.php` | `973581bbcf9209707fe7f5a4e611f1a0014e17b44d86b8c5862410426894b2d6` |
| `app/Controllers/GuestBookingController.php` | `b9c63f0e3ebee79d8047c360d96899b0d2f6065006586bd3a3596a77bab75bd1` |
| `app/Views/booking/view.php` | `9fc306322420e314ea4baab0a748b039e4cc823aa8373dc6bfe733f98317a356` |
| `routes/web.php` | `33b154a56991f0d4b175f164f91fc10af47ebc26a0a05bc7c4fce69f9715b02f` |
| `tests/Integration/GuestView/GuestBookingViewRoutesTest.php` | `0576083a33e751e77df3fae380f763df6017934b9144c36fdc0850f64dd6c93a` |
| `public/assets/js/booking-view.js` | `2502d902d9f263e03df7857b5bc111be0255f51337b8609882fc7e327d7d0fc3` |
| `tests/JavaScript/BookingViewPageTest.mjs` | `b700bd5a37adad33f61054dd28a7b36cf73db83d2916d8ca67134015421bccc0` |
| `tests/Integration/Security/LogLeakTest.php` | `0a0ff6e70ba3747e68c09127879fa96b70aec1e0802f4dee3359630de4cbb6b8` |

G3 review độc lập và Task 5 / G4 trình duyệt, Mailpit dev, quét QR camera còn chờ. C1/C2 và đóng TASKS vẫn chờ các gate của Opus. Phạm vi writer gồm 9 path ở trên và mục bàn giao này.

### Quyết định Opus sau bàn giao writer (19/11/2026)

- **GET refresh session:** chấp nhận. D4 yêu cầu `loadSession` + `refreshSession` cho `GET /bookings/view`; câu Global Constraints "chỉ được ghi khi tạo guest session" hiểu là ngoài cập nhật hạn session có sẵn (cùng nghĩa với ngoại lệ `refreshSession()` của POST). Không đổi code.
- **D10 ca luồng thật qua Apache:** chấp nhận nhánh dự phòng. Stack verify không có `CINEMA_APP_KEYS` (V5 `VERIFY_APP_KEYS_MISSING`), tạo khóa cho Apache verify là đổi cấu hình ngoài phạm vi. Bằng chứng hiện có: ca sentinel qua Apache + `testViewLogsNoTokens` in-process với token/QR thật. **Bổ sung G4 bước S5** (dưới) để kiểm log Apache dev với token thật.
- **G4 S5 (thêm, sau G4-2):** script đọc-only trong `app` dev giải mã payload outbox của đơn G4-1 để lấy raw guest token + raw ticket token **trong bộ nhớ**, rồi tìm các chuỗi đó (cùng `base64_encode`, `rawurlencode`) trong `/var/log/apache2/access.log`, `error.log` và log ứng dụng của container `app` dev; chỉ in `found=0|N` cho từng loại, không in token. Đạt khi mọi giá trị `found=0`.

### Quyết định vòng sửa 1 (người dùng duyệt 19/11/2026)

Review v1 `CHANGES_REQUESTED`: F1 P3 (`LogLeakTest` đăng ký session sau assertion status), F2 P2 (Bootstrap JS từ CDN chạy đồng bộ, không `integrity`, trước khi `booking-view.js` xóa fragment), F3 P2 (`testViewIsReadOnlyCapability` dừng ở 422 validation), F4 P3 (jsdom thiếu nhánh `replaceState` ném). Opus kiểm chứng cả 4 trên source.

- **F2 — phương án A:** bỏ thẻ `bootstrap.bundle.min.js` khỏi `app/Views/layouts/main.php` (repo không dùng Bootstrap JS: 0 `data-bs-`/API JS trong `app/Views`, `public/assets/js`); thêm `integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"` cho thẻ CSS `bootstrap@5.3.3/dist/css/bootstrap.min.css` (giữ `crossorigin="anonymous"`). Hash do Opus tính từ file jsDelivr (`openssl dgst -sha384`), khớp giá trị Bootstrap 5.3.3 công bố. **Manifest +1:** `app/Views/layouts/main.php` (#10) ⇒ C1 = 10 path + plan = 11.

## Sửa review M5b2 — vòng 1

### Snapshot đầu

- Branch `feature/m5b2-guest-booking-view`, HEAD `bb4c9151fdf6203d8d1fbc36c4f7aed022eb87ac`. Plan đầu `a16c9500891e4d3d7e9911cf72a4ed78057bdf78d62be1b0ae3fa2775b9b0dcb`; layout đầu `59d238b3d76872b846a4258cee1c634de8dc2293b57549ce69c85f03b0228244`. Chín đường dẫn cũ khớp bảng V6 của writer trước.
- `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail ps` exit 0. App Up, DB và Mailpit healthy. P1 đạt marker `VERIFY_BASELINE_OK` trước lần chạy PHPUnit đầu tiên. Stack dùng MySQL 8.4.11, UUID `ac980b57-d44b-11f1-bed6-eea7761b6d84`, cờ verify `1`, môi trường `test`, host `db`, DB `cinema_booking_test`.

### Thay đổi F1–F4

- F1. Ca Apache ghi nhận ID session theo cookie từ GET trước khi assert status. `finally` tiếp tục dọn đúng fixture do test sở hữu.
- F2. Tìm `data-bs-` và API `bootstrap.*` trong `app/Views` và `public/assets/js` trước khi sửa, có 0 chỗ sử dụng JS. Bỏ Bootstrap JS khỏi layout và thêm SRI vào Bootstrap CSS 5.3.3, giữ `crossorigin="anonymous"`. Hai ca dispatch router kiểm tài nguyên của HTML đầy đủ. Ca guest còn kiểm chỉ có `/assets/js/booking-view.js` với `defer`. Ca account dùng booking confirmed và kiểm có QR.
- F3. Giữ ca chỉ gửi token trả 422. Thêm booking `pending_payment` từ hold của session A và token đọc do fixture cấp. Session B dùng token qua POST view nhận 200 và đúng mã đơn. POST cancel của B với code, token và CSRF hợp lệ nhận 404 `{"ok":false,"error":"booking_not_found"}`. Booking vẫn `pending_payment`. A gửi code hủy nhận 200 và DB ghi `cancelled`.
- F4. jsdom giả lập `history.replaceState` ném `SecurityError` với fragment hợp lệ. Test kiểm 0 fetch, nút retry ẩn và thông báo mở lại email hiển thị.

### RED, GREEN và đột biến

PHPUnit chạy bằng `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile mail exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete <target>`. JS chạy `node tests/JavaScript/<test>.mjs` với `NODE_PATH=storage/logs/jsdom/node_modules`.

| Finding | RED | GREEN |
|---|---|---|
| F1 | Source cũ assert 200 trước khi lưu quyền sở hữu session. Chưa giả lập Apache trả status lỗi sau khi phát cookie. | Security exit 0, `OK (22 tests, 304 assertions)`. |
| F2 | Filter hai ca layout trên `main.php` cũ, exit 1, `Tests: 2, Assertions: 36, Failures: 2.` Cả hai phát hiện `bootstrap.bundle.min.js` từ CDN. | Cùng filter, exit 0, `OK (2 tests, 44 assertions)`. |
| F3 | Nạp biến thể `BookingAccessPolicy` qua stdin trong tiến trình PHP chạy riêng ca `testViewIsReadOnlyCapability`. Cho nhánh guest trả `true` để thử độ nhạy của ca. Exit 1, `Failed asserting that 200 is identical to 404.`, `Tests: 1, Assertions: 26, Failures: 1.` | Cùng ca với source thật, exit 0, `OK (1 test, 33 assertions)`. |
| F4 | Dùng `BOOKING_VIEW_JS` với bản sao tạm ngoài repo, bỏ `return` trong `catch` của `replaceState`. Exit 1, `FAIL replaceStateFailureStopsRequest`, `22/23 checks passed`. | File thật exit 0, `23/23 checks passed`. |

- SHA256 nguồn F3 trước và sau đều `517f58f1a5737155a50e2aab14a70df9663538eab9a54a24076b9ad2b132b47b`.
- SHA256 nguồn F4 trước và sau đều `2502d902d9f263e03df7857b5bc111be0255f51337b8609882fc7e327d7d0fc3`.

### Verification

| Gate | Target | Kết quả |
|---|---|---|
| V1 | `php -l` trên 8 file PHP trong manifest | 8/8 exit 0, `No syntax errors detected`. |
| V2 | `tests/Integration/GuestView/` | Exit 0, `OK (22 tests, 522 assertions)`. |
| V2 | `tests/Integration/Security/` | Exit 0, `OK (22 tests, 304 assertions)`. |
| V2 | `BookingViewPageTest.mjs` | Exit 0, `23/23 checks passed`. |
| V3 | `tests/Integration/Account/` | Exit 0, `OK (33 tests, 789 assertions)`. |
| V3 | `tests/Integration/Home/` | Exit 0, `OK (14 tests, 63 assertions)`. |
| V3 | `tests/Unit/Controllers/HomeControllerTest.php` | Exit 0, `OK (35 tests, 103 assertions)`. |
| V3 | `CheckoutPageTest.mjs`, `PaymentStatusPageTest.mjs`, `FakePaymentPageTest.mjs` | Lần lượt exit 0, `115/115 checks passed`, `34/34 checks passed`, `24/24 checks passed`. |
| V4 lượt 1 | Full suite | Exit 0, `OK (2236 tests, 33914 assertions)`, `Time: 09:12.330`, 0 skipped. |
| V4 lượt 2 | Full suite, bắt đầu sau lượt 1 | Exit 0, `OK (2236 tests, 33914 assertions)`, `Time: 09:17.747`, 0 skipped. |
| V5 | Lặp script P1 sau hai lượt V4 | Exit 0, UUID và cả sáu số dòng khớp P1. |
| V6 | SHA256 host/container và `git diff --check` | Exit 0, khớp 10/10, sáu file ngoài bản sửa giữ hash V6 cũ. Cả 10 file có LF và newline cuối. Git cảnh báo CRLF ở `AGENTS.md` đã có thay đổi từ trước. |

P1 và V5 cùng trả:

```text
CINEMA_VERIFY_STACK=1
CINEMA_APP_ENV=test
CINEMA_DB_HOST=db
CINEMA_DB_NAME=cinema_booking_test
cinema_booking_test | cinema_app@% | 8.4.11 | ac980b57-d44b-11f1-bed6-eea7761b6d84
bookings=2
tickets=0
outbox_messages=0
booking_access_tokens=0
payment_transactions=0
user_sessions=16
VERIFY_APP_KEYS_MISSING
VERIFY_BASELINE_OK
```

| Path | SHA256 host = container |
|---|---|
| `app/Controllers/GuestBookingController.php` | `b9c63f0e3ebee79d8047c360d96899b0d2f6065006586bd3a3596a77bab75bd1` |
| `app/Models/BookingAccessToken.php` | `5ec27a5d88d8c2805c2deb6abadeaf179a243a0aa6b032ac0ea97938079559c9` |
| `app/Views/booking/view.php` | `9fc306322420e314ea4baab0a748b039e4cc823aa8373dc6bfe733f98317a356` |
| `public/assets/js/booking-view.js` | `2502d902d9f263e03df7857b5bc111be0255f51337b8609882fc7e327d7d0fc3` |
| `routes/web.php` | `33b154a56991f0d4b175f164f91fc10af47ebc26a0a05bc7c4fce69f9715b02f` |
| `tests/Integration/GuestView/BookingAccessTokenLookupTest.php` | `973581bbcf9209707fe7f5a4e611f1a0014e17b44d86b8c5862410426894b2d6` |
| `tests/Integration/GuestView/GuestBookingViewRoutesTest.php` | `bc05c53649848664ce312df9b8e93b0ba77a17aaae1d2481d093b9b26796e46c` |
| `tests/Integration/Security/LogLeakTest.php` | `a428bcd14e486b2d34ffbbb8ca61497a0b9aa3a9fafb1b2ff6e8658299e5b3eb` |
| `tests/JavaScript/BookingViewPageTest.mjs` | `c8b442b5a935250cde6d2a4ccc9eadb9a1014140f217378a4685ed3ba1441727` |
| `app/Views/layouts/main.php` | `efe682c8c1837b31fb844636f32520012a25441970a3f61b58923223ea585bc5` |

`py -3.12 -m graphify update .` exit 0. AST quét lại 4 file, graph có 5215 node và 17111 edge. Extractor không sinh symbol cho template layout. Dùng các skill `receiving-code-review`, `tdd`, `run-tests`, `verification-before-completion` và `graphify`. Áp dụng nguyên tắc thay đổi tối thiểu trong `AGENTS.md`.

### Trạng thái bàn giao

- Branch và HEAD giữ nguyên, index rỗng. Bốn file source/test và phần cuối trong plan là phạm vi sửa của writer vòng này.
- G3 review độc lập, Task 5/G4 trên trình duyệt, luồng Apache dev với token thật và commit còn chờ. Writer dừng ở bàn giao.

### Review vòng 2 và sửa P3 của Opus (19/11/2026)

- Review v2 (phiên Codex mới): **PASS**, F1–F4 CLOSED, Spec 0 finding mới; Standards 1 P3: PHPDoc `sendRequest()` thiếu khóa `body`.
- Người dùng duyệt Opus sửa P3 (khuôn M5a2): `tests/Integration/Security/LogLeakTest.php` dòng `@return array{status: int, headers: string}` ⇒ `@return array{status: int, headers: string, body: string}`. Bằng chứng chỉ đổi đúng dòng đó: đảo dòng trong bộ nhớ (`sed`) cho SHA256 `a428bcd14e486b2d34ffbbb8ca61497a0b9aa3a9fafb1b2ff6e8658299e5b3eb` = bản đã review v2. SHA256 mới `d1f05843273a6dd48ca6d251d5f45e9cadb584df00dd02a811daa800893ad796`. Không mở review v3; không chạy lại test (chỉ comment).
- **Điều chỉnh G4 S5:** image `php:apache` đẩy access/error log ra stdout/stderr container (không có file log ở dev) ⇒ S5 pipe `docker compose logs app worker` vào script PHP chạy trong `app` dev; script giải mã payload outbox của đơn G4-1 trong bộ nhớ, dò raw guest token / ticket token (cùng `base64_encode`, `rawurlencode`) trong luồng log, chỉ in `found=N`.
- **G4 S0 (đọc-only, đã chạy):** dev `db`/`app`/`scheduler` Up (`worker`, `mailpit` chưa tạo); `migrate status --allow-dev-db` ⇒ 001–006 applied, 007–009 pending; `cinema_booking` 0 dòng ở `cinemas`, `rooms`, `seats`, `movies`, `showtimes`, `concessions`, `price_rules`, `bookings`, `users`, `booking_access_tokens`, `outbox_messages`; `app_env=development`, `app_url=http://localhost:8080`, `app_keys` có, mail DSN env unset ⇒ mặc định dev `smtp://mailpit:1025` (Q-M5b2-2 đạt), `from_email=no-reply@example.com`.
- **G4 S1 (duyệt, đã chạy):** `migrate up --allow-dev-db` ⇒ applied 007, 008, 009, exit 0; `status` ⇒ 9/9 applied.
- **G4 S2 (duyệt, đã chạy):** script stdin (scratchpad, không commit) `php -l` sạch; lần 1 exit 0: catalog `cinema=1 room=1 movie=1`, suất `id=1` (`starts_at` 2026-11-20 12:00 UTC = 19:00 giờ VN, `language='G4-DEMO'`), `seats=80`, `movies=3`, `price_rules=2`, `concessions=2`, `showtime_seats[available]=80`, `bookings=0`. Lần 2 (kiểm idempotent) ⇒ `showtime exists id=1`, mọi count không đổi.
- **G4 S3 (duyệt, đã chạy):** `docker compose --profile dev up -d mailpit worker` exit 0 ⇒ `mailpit` Up (healthy), `worker` Up (healthy), log worker rỗng (đúng D7 M5a2: chỉ in khi `claimed > 0`). **Sự cố:** lệnh cũng **tạo lại container `db` dev** (`Created 2026-11-18T20:57:32Z`) vì `worker` `depends_on: db` và `compose.yaml` đổi ở `3a1ed64` sau khi `db` được tạo (suy luận — hash cũ mất cùng container cũ; hash hiện tại khớp `docker compose config --hash db`). Dữ liệu giữ nguyên nhờ volume `cinema_booking_mysql_data`: migrate 9/9, `showtimes=1`, `seats=80`, `concessions=2`. `app` không bị tạo lại; `scheduler` vẫn healthy, job exit 0 sau sự cố. Bài học (memory): bật service mới trên stack đang chạy dùng `--no-deps` hoặc so config-hash trước.
- **G4 S4 (duyệt, đã chạy, `curl` từ host):** `/` 200 (có "Lốc Phương 2026"); `/bookings/view` 200, `Cache-Control: no-store, no-cache, must-revalidate`, `Referrer-Policy: no-referrer`, `Set-Cookie` session guest, script duy nhất `<script src="/assets/js/booking-view.js" defer>`, CSS có `integrity` SRI; `/account/bookings` 302 ⇒ `/login`; Mailpit `127.0.0.1:8025` 200. Smoke tạo 1–2 guest session trên dev (giữ lại).
- **G4 lần 1 không hợp lệ:** người dùng báo G4-1/G4-2 PASS nhưng dev có 0 `bookings`, 0 outbox, Mailpit 0 thư, access log `app` chỉ có 2 request `curl` smoke ⇒ không tính; người dùng làm lại trên `http://localhost:8080`.
- **Phát hiện môi trường:** image `cinema_booking_app:dev` build 2026-10-21 (trước F1c) ⇒ `000-default.conf` trong container dev là `CustomLog … combined` (ghi query, Referer, User-Agent), khác repo (`cinema_noquery`). **Quyết định A (người dùng duyệt):** bỏ bước G4-4.2 (`?token=` thủ công) trên dev; S5 chỉ đánh giá luồng fragment + POST. **Nợ:** build lại image dev (và rà cách verify nạp conf) trong batch riêng.
- **G4-1 (làm lại, PASS):** người dùng gửi ảnh Mailpit — 1 thư "Xác nhận đặt vé - Cinema Booking" tới email khách, đúng phim/rạp/phòng/giờ (20/11/2026 19:00)/2 ghế/1 combo/tổng 195.000 đ, link "Xem đơn đặt vé". Opus kiểm dev: booking #1 `confirmed`, guest, `total_vnd=195000`, 2 items = 2 tickets, 1 access token, 1 combo, 1 attempt; outbox #1 `booking_confirmed` `sent`, `attempts=1`, `last_error=NULL`; 2 ghế `sold`; Mailpit `total=1`; log worker đúng một dòng `[worker] claimed=1 sent=1 retried=0 dead=0 lost=0` (log rỗng trước đó là do chưa có thư).
- **G4-2 (PASS):** ảnh người dùng — trình duyệt khác, thanh địa chỉ `localhost:8080/bookings/view` (không fragment), chi tiết đơn + 2 QR, Console không lỗi, Network 1 fetch `view` 200 82,2 kB (initiator `booking-view.js:118`). Access log dev (`combined`, có ghi query nếu có): `GET /bookings/view` + `POST /api/bookings/view` 200, không query ⇒ token đi trong body. Header POST `no-store`/`no-referrer`: phủ bằng test tự động (không chụp tab Headers).
- **G4 S5 (PASS):** script đọc-only chép tạm vào `/tmp` của `app` dev (đã xóa), giải mã payload outbox #1 trong bộ nhớ, dò trong `docker compose logs app worker scheduler` (334 230 byte, 5 193 dòng): raw guest token, 2 raw ticket token, mỗi cái ở 4 dạng (raw, base64, rawurlencode, 16 ký tự đầu) ⇒ **mọi `found=0`**.
- **Gián đoạn môi trường:** khoảng 3 giờ sau S4, stack dev dừng (máy/Docker khởi động lại; `app`/`db`/`scheduler` không có restart policy, `worker` `unless-stopped` restart 12 lần do `db` tắt). Người dùng duyệt + chạy `docker compose --profile dev start` (không `up`) ⇒ cả 5 service Up/healthy, container `db` giữ nguyên (`Created 2026-11-18T20:57:32Z`), dữ liệu G4 còn (đơn #1 `confirmed`, 2 vé, outbox `sent`, 2 ghế `sold`).
- **G4-3 (PASS):** người dùng quét cả 2 QR bằng điện thoại, gửi đủ 2 chuỗi 43 ký tự (lệch Q-M5b2-3: gửi cả chuỗi thay vì 8 ký tự — token dev). Script đọc-only (chuỗi truyền qua env, không in token): R1-1-1 và R1-1-2 đều `match_decrypted=yes` (so với `TokenVault::decrypt(qr_token_ciphertext)`) và `match_db_hash=yes` (so `sha256` với `qr_token_hash`) ⇒ QR SVG mã hóa đúng ticket token từng ghế.
- **G4-4 (PASS):** (1) F5 trên trang đơn ⇒ "Liên kết không hợp lệ hoặc đã hết hạn." (fragment đã xóa, token không lưu); (2) bước `?token=` bỏ trên dev (quyết định A); (3) người dùng duyệt DML dev: `UPDATE booking_access_tokens SET revoked_at = UTC_TIMESTAMP(6) … WHERE booking_id = 1 AND revoked_at IS NULL` ⇒ `affected=1`, `revoked_at 2026-11-19 09:06:01`, `expires_at 2026-11-21 14:00` (còn hạn); (4) Mailpit dev mất thư khi container `mailpit` dừng/khởi động lại (lưu trong bộ nhớ) ⇒ phương án A: Opus dựng lại link gốc từ payload outbox #1 vào file scratchpad (không in token), người dùng mở trong cửa sổ ẩn danh mới ⇒ thanh địa chỉ `/bookings/view`, thông báo "Liên kết không hợp lệ hoặc đã hết hạn.".
- **G4-5 (PASS):** tài khoản 1 đăng ký + đặt 2 ghế ⇒ đơn #2 `confirmed`, có `user_id`, 2 items = 2 tickets, **0** `booking_access_tokens`, outbox `sent`, Mailpit thêm đúng 1 thư (link `/account/bookings/show?code=`), worker `claimed=1 sent=1`; mở link khi đăng nhập ⇒ chi tiết + 2 QR, "Vé của tôi" liệt kê đơn; cửa sổ chưa có session mở link ⇒ log `GET /account/bookings/show` **302** ⇒ `/login` (09:19:41 UTC); tài khoản 2 (`users=2`, đơn #2 thuộc user đầu tiên) mở link ⇒ log **404** (09:23:28 UTC), trang "Không tìm thấy trang".
- **Nợ UX phát hiện ở G4-5 (ngoài phạm vi M5b2):** (a) menu layout tĩnh luôn hiện "Đăng nhập/Đăng ký" kể cả khi đã đăng nhập (shortcut D10 M5b1, `/` không load session); (b) **không có nút Đăng xuất** trên UI (chỉ route `POST /logout`) ⇒ `/login`, `/register` chuyển hướng về `/` khi đang đăng nhập, người dùng không tự thoát được. Đề xuất batch UX nhỏ hoặc gộp M7.
- **G4-6 (PASS, người dùng báo + bằng chứng):** đơn guest #4 (`confirmed`, guest, 75.000 đ, 1 item = 1 ticket, 1 token còn hiệu lực, outbox `sent`; Mailpit tổng 3 thư, 0 outbox chưa gửi). (1) 375px: `/account/bookings` — bảng cuộn trong khung `table-responsive`, trang không tràn ngang (cột "Tổng cộng" phải cuộn bảng mới thấy — nợ UX P3: đổi sang thẻ trên màn nhỏ); `/account/bookings/show` và link guest #4 gọn, QR không vỡ (ảnh). (2) bàn phím và (4) các trang khác sau khi bỏ Bootstrap JS: người dùng báo PASS. (3) chặn request + "Thử lại": **không chạy được thủ công** — Request conditions bản DevTools mới (Edge) dùng cú pháp mẫu khác (`*api/bookings/view*` ⇒ 0 affected; `*://*` chặn cả CSS), log xác nhận POST lúc F5 tới server 200 (không bị chặn). **Quyết định A (người dùng duyệt):** chấp nhận bao phủ bằng jsdom `networkErrorRetryUsesMemoryToken` (+ đột biến), không chạy thủ công.
- **Nợ P3 phát hiện ở G4-6:** đang ở `/bookings/view` mà dán link `#token=` mới **trong cùng tab** ⇒ điều hướng cùng tài liệu, `booking-view.js` không chạy lại (chưa nghe `hashchange`) ⇒ token ở lại thanh địa chỉ/lịch sử (không gửi lên server). Sửa: xử lý `hashchange` như lần tải đầu.
- **Kết luận G4:** G4-1…G4-6 + S5 PASS (G4-4.2 bỏ theo quyết định A; G4-6.3 bao phủ bằng jsdom theo quyết định A). Dữ liệu dev giữ lại cho M5c (đơn #1 guest token đã thu hồi, #2 khang, #3 khang2, #4 guest còn token).
