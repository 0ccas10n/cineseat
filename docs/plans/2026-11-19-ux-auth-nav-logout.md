# UX — menu theo trạng thái đăng nhập + nút Đăng xuất (nợ HANDOFF Phiên 71 mục 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
>
> Dòng trên là khuôn của skill `writing-plans`, không xác nhận runtime có skill `superpowers:*`; không cài skill, không tạo worktree, không dispatch sub-agent. **Vai trò:** Opus điều phối, soát, chạy G4 và stage/commit khi được duyệt; writer code = một phiên Codex; review = một phiên Codex **khác**, read-only, mỗi vòng một phiên mới. Quyền Docker/DB/PHPUnit/Git chỉ hiệu lực trong lượt được duyệt (`AGENTS.md` 6.2). TDD theo skill `tdd`.
>
> **Trạng thái:** r1 19/11/2026 — người dùng đã chọn hướng **A** và **đã duyệt plan + manifest + Q-UX-1…3 (19/11/2026)**; G1 xong: branch `feature/auth-nav-logout` @ `c1fb6da`. Chờ writer.

**Goal:** Người đã đăng nhập thấy menu "Vé của tôi · Đăng xuất" trên mọi trang HTML và tự đăng xuất được; khách chưa đăng nhập thấy "Đăng nhập · Đăng ký". Trang public vẫn **không tạo session, không ghi DB, không phát cookie**; chỉ thêm tối đa **1 câu SELECT** `user_sessions` khi request có cookie.

**Architecture:** Trong `before` hook của `routes/web.php`, mọi request **GET/HEAD tới trang HTML** (không phải `/api/*`, không phải `/health`) đều gọi `AppContext::loadSession()` (chỉ SELECT, đã cache theo request) — các nhánh có sẵn tự load session thì dùng lại kết quả cache. Một helper gán cờ `nav_authenticated` vào `View` dùng chung từ `currentSessionRow()` (có `user_id`) **ngay trước** khi hook trả `null` cho request HTML. Layout `main.php` rẽ nhánh menu theo cờ. Đăng xuất: link "Đăng xuất" ⇒ `GET /logout` (trang xác nhận, đi qua chuỗi Identity có sẵn — load + refresh + cấp CSRF) ⇒ form `POST /logout` (handler có sẵn `AuthController::logoutSubmit`). Không migration, không dependency, không JS.

**Tech Stack:** PHP 8.4.13, PHPUnit 10.5 trên verify stack `cbcancelapiverify20261030a` (start kèm `--profile mail`), stack dev cho G4.

**Spec:** HANDOFF Phiên 71 "Nợ" mục (2); quyết định người dùng 19/11/2026: hướng **A**. Bối cảnh: plan M5b1 D10 (`shortcut:` link "Vé của tôi" tĩnh); HANDOFF Phiên 22/26/28 (hợp đồng `/`, `/movies` không load session — **được nới có chủ đích** ở batch này). Đường dẫn/dòng là snapshot lúc lập plan.

## Snapshot và phạm vi

- Git (đọc-only): branch `feature/m5b2-guest-booking-view`, HEAD `c1fb6da` (C2 M5b2). Working tree: `AGENTS.md`, `docs/ai-tooling.md` (M) + untracked legacy — **bảo toàn**.
- Branch thực thi: `feature/auth-nav-logout` tách từ `c1fb6da` (Opus tạo khi được duyệt).
- **Ngoài phạm vi:** hiển thị tên người dùng (Q-UX-3), menu staff/check-in (M5c), đổi luồng đăng nhập/đăng ký, đổi `POST /logout`, redirect "quay lại trang trước", nợ P3 `hashchange`/bảng 375px, build lại image dev.

## Quyết định đã duyệt (19/11/2026)

| # | Đề xuất của Opus | Phương án khác |
|---|---|---|
| Q-UX-1 | **Đăng xuất qua trang xác nhận:** link "Đăng xuất" ⇒ `GET /logout` (trang nhỏ "Bạn muốn đăng xuất?" + nút submit, CSRF cấp bởi chuỗi Identity có sẵn) ⇒ `POST /logout`. Layout **không** cần CSRF ⇒ trang public không phải đọc/ghi payload CSRF (giữ "không ghi DB"). Đổi lại: 2 lần bấm. | Form `POST /logout` ngay trong menu: mỗi trang HTML phải có CSRF token ⇒ `getOrCreateToken()` có thể **ghi** payload session trên trang public, hoặc đọc payload từ row đã load rồi dự phòng khi thiếu — phức tạp hơn. |
| Q-UX-2 | **Menu khách:** "Đăng nhập · Đăng ký" (bỏ "Vé của tôi" vì dẫn tới `/login`). **Menu đã đăng nhập:** "Vé của tôi · Đăng xuất". Cờ `admin_nav` hiện có giữ nguyên, hiển thị thêm cho admin. Bỏ comment `shortcut:` D10 của M5b1. | Giữ "Vé của tôi" cho cả khách |
| Q-UX-3 | **Không hiện tên người dùng** — chỉ cần `user_sessions.user_id`, không query bảng `users` trên mọi trang. | "Xin chào <tên>": thêm 1 SELECT `users` mỗi trang khi đã đăng nhập |

## Global Constraints

- **Hợp đồng mới cho trang public** (`/`, `/movies`, `/showtimes/seats`, `/checkout`, trang 404/405 HTML, và mọi GET HTML không có nhánh session riêng): không cookie ⇒ **0** query `user_sessions`; có cookie ⇒ **chỉ SELECT** (tối đa 1 câu, qua `loadSession` cache), **không** UPDATE/INSERT `user_sessions`, **không** gọi `refreshSession`, **không** tạo guest session, **không** `Set-Cookie`, không đổi số dòng `user_sessions`.
- `/health` giữ nguyên: **0** query `user_sessions` kể cả khi có cookie, không `Set-Cookie`.
- Request `/api/*` không đổi hành vi (không thêm load session ở nhánh chung).
- Lỗi storage khi `loadSession` ở nhánh chung ⇒ nổi lên entrypoint như các trang đang load session (503) — **không** nuốt lỗi rồi đánh dấu `sessionResolved` (tránh làm các nhánh sau thấy "không có session" giả).
- Các nhánh hook đã tự load session (admin, staff, holds, payment HTML, `/api/bookings/*`, account, guest view, Identity) giữ **nguyên** thứ tự và mã lỗi hiện có; chỉ thêm lời gọi helper gán cờ menu trước khi trả `null` cho request HTML GET.
- `nav_authenticated = true` **chỉ khi** row session hiện tại (sau load, và sau refresh ở nhánh có refresh) có `user_id !== null`. Session hết hạn/không hợp lệ ⇒ menu khách.
- `GET /logout`: chưa đăng nhập ⇒ `302 /` (khuôn `loginForm`); đã đăng nhập ⇒ 200 trang xác nhận, form `POST /logout` có hidden CSRF đúng `fieldName()`. `POST /logout` giữ nguyên handler.
- Không sửa `AppContext`, `SessionManager`, `CsrfService`, `RoleMiddleware`, controller M2/M5. Cần sửa ⇒ dừng, báo Opus.
- View escape bằng `$this->e()`; PSR-12, LF, comment tiếng Việt.

## Bản đồ source đã đọc

| Source | Ý nghĩa cho batch |
|---|---|
| `routes/web.php` hook `before` (dòng ~205–330) | Thứ tự nhánh: `/api/admin` → `/admin` (gán `admin_nav`) → `/api/staff` → `/staff` → `/api/holds` → payment (`/api/bookings/pay`, `payment-status`, `/payments/return`, `/payments/fake/pay`) → `/api/bookings/*` → account/guest view (M5b) → Identity (`/login`, `/register`, `/logout`: load ⇒ refresh ⇒ GET trả null / POST CSRF + rate limit). Mọi path khác: `return null` ngay (không load). |
| `app/Core/AppContext.php:140–200` | `loadSession` chỉ SELECT, cache bằng `sessionResolved` (gọi lần 2 không query); `refreshSession` UPDATE; `currentSessionRow`. |
| `app/Core/SessionManager.php:69` `lookup` | `findByHash` (SELECT `id, sid_hash, user_id, payload, …`) + kiểm idle/absolute trong PHP ⇒ không ghi. |
| `app/Controllers/AuthController.php` | `loginForm`: `isAuthenticated()` ⇒ `redirect('/')`; `renderForm` cấp CSRF qua `getOrCreateToken`; `logoutSubmit` (dòng 142) revoke + `emitClearedSessionCookie` + `redirect('/')`. Chưa có `GET /logout`. |
| `app/Views/layouts/main.php` | Nav tĩnh; `admin_nav`; link "Vé của tôi" tĩnh có `shortcut:` (M5b1 D10). Đã bỏ Bootstrap JS (M5b2). |
| `tests/Integration/Home/HomeControllerIntegrationTest.php:225–302` | `testGetMovieDetailDoesNotQuerySessionNorEmitCookie`, `testGetHomeDoesNotQuerySessionNorEmitCookie` (gửi cookie, assert **0** query `user_sessions`), `testGetHealthKeepsWorkingWithoutSessionNorCookie`; PDO đếm câu chạm `user_sessions` (dòng ~486). |
| `tests/Integration/Booking/CheckoutPageTest.php:161–174` | Tương tự cho `/checkout` (0 query). |
| `tests/Integration/Account/AccountBookingRoutesTest.php:253` | `testLayoutHasMyTicketsLink` — `GET /` không cookie phải có `href="/account/bookings"` (hợp đồng M5b1 D10, đổi theo Q-UX-2). |
| `tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php`, `GuestView/…`, `Payment/PaymentRoutesTest.php`, `Admin/*`, `Hold/HoldApiTest.php`, `Booking/ConcessionApiTest.php` | Có assert `Set-Cookie`/đếm session — writer rà, chỉ sửa assert **thuộc hợp đồng được nới** (Global Constraints dòng 1). |

## Quyết định suy ra (không cần duyệt thêm — phản bác khi review nếu sai)

| # | Quyết định | Lý do |
|---|---|---|
| D1 | Helper trong closure route: `$assignNav = static function () use ($context, $view): void { $row = $context->currentSessionRow(); $view->assign('nav_authenticated', $row !== null && $row['user_id'] !== null); };`. Gọi trước **mọi** `return null` của hook ứng với request HTML GET/HEAD: nhánh `/admin`, `/staff`, payment HTML (`/payments/return`, `/payments/fake/pay`), account, guest view `GET /bookings/view`, Identity GET, và nhánh chung (D2). | Một chỗ tính cờ. |
| D2 | **Nhánh chung** thay cho `return null` cuối hook với path không thuộc nhánh nào: nếu method ∈ {GET, HEAD}, path không bắt đầu `/api/` và `!== '/health'` ⇒ `$context->loadSession($request)` rồi `$assignNav()`; ngược lại không làm gì. Không refresh. | Hướng A; giữ `/health` và API. |
| D3 | Router 404/405 HTML: request path lạ đi qua nhánh chung (D2) trước khi tới not-found handler ⇒ trang 404 cũng có menu đúng. | Thống nhất. |
| D4 | Layout: khối nav viết lại: `admin_nav` (giữ) + nếu `!empty($nav_authenticated)` ⇒ `Vé của tôi` (`/account/bookings`), `Đăng xuất` (`/logout`); ngược lại `Đăng nhập`, `Đăng ký`. Xóa comment `shortcut:` D10. `$nav_authenticated` vắng mặt (View không gán, vd email/`setLayout('')`) ⇒ coi như khách. | Q-UX-2. |
| D5 | `AuthController::logoutForm(Request): Response` — `!isAuthenticated()` ⇒ `redirect('/')`; ngược lại render `auth/logout` (layout `main`) với `csrf_field`, `csrf_token` (`getOrCreateToken` của session hiện tại — Identity chain đã load + refresh), header `Cache-Control: no-store`. Route `GET /logout` (path đã nằm trong `$identityPaths`). | Q-UX-1; khuôn `loginForm`/`renderForm`. |
| D6 | View `auth/logout.php`: tiêu đề "Đăng xuất", câu "Bạn có chắc muốn đăng xuất khỏi tài khoản?", form `method="post" action="/logout"` có hidden CSRF + nút "Đăng xuất" (`btn btn-danger`) và link "Hủy" về `/`. | — |

## Review Focus

1. **Trang public không ghi/không phát cookie:** có cookie hợp lệ hoặc rác ⇒ chỉ SELECT, 0 UPDATE/INSERT, không `Set-Cookie`, số dòng `user_sessions` không đổi. Test: Task 1 `testPublicPagesOnlySelectSession` (data provider `/`, `/movies?slug=`, `/checkout?showtime_id=`, `/showtimes/seats?…`, path 404).
2. **`/health` và `/api/*` không đổi:** `/health` + cookie ⇒ 0 query; một GET `/api/…` công khai (vd `/api/concessions`) + cookie ⇒ số query `user_sessions` như trước batch.
3. **Menu đúng trạng thái:** khách / cookie rác / session guest ⇒ "Đăng nhập · Đăng ký", không "Đăng xuất"; user đăng nhập ⇒ "Vé của tôi · Đăng xuất", không "Đăng nhập"; session hết hạn ⇒ khách; admin ⇒ thêm menu quản trị.
4. **Các nhánh có sẵn không đổi hành vi:** regression admin/staff/holds/payment/booking/account/guest view xanh; lỗi storage vẫn ra đúng định dạng của từng nhánh (`testPaymentHookSessionStorageFailurePreservesResponseFormat` …).
5. **Đăng xuất:** `GET /logout` chưa đăng nhập ⇒ 302 `/`; đã đăng nhập ⇒ form CSRF; submit ⇒ session bị revoke, cookie bị xóa, `GET /account/bookings` sau đó ⇒ 302 `/login`; `POST /logout` thiếu/sai CSRF ⇒ 403 như cũ.

---

## Manifest (C1 = 8 path + plan; C2 = TASKS + HANDOFF)

| # | Path | Loại | Task |
|---|---|---|---|
| 1 | `routes/web.php` | M | 1, 2 |
| 2 | `app/Views/layouts/main.php` | M | 1 |
| 3 | `app/Controllers/AuthController.php` | M | 2 |
| 4 | `app/Views/auth/logout.php` | A | 2 |
| 5 | `tests/Integration/Auth/AuthNavigationTest.php` | A | 1, 2 |
| 6 | `tests/Integration/Home/HomeControllerIntegrationTest.php` | M | 1 |
| 7 | `tests/Integration/Booking/CheckoutPageTest.php` | M | 1 |
| 8 | `tests/Integration/Account/AccountBookingRoutesTest.php` | M | 1 |
| — | `docs/plans/2026-11-19-ux-auth-nav-logout.md` | A | plan |

Test khác đỏ vì hợp đồng được nới (vd `ShowtimeSeatsIntegrationTest`) ⇒ **dừng, báo Opus** danh sách file + assertion trước khi sửa (mở rộng manifest cần duyệt). Ngoài manifest ⇒ dừng.

**Thứ tự:** Task 1 → 2 (writer) → Verification → dừng. G4 do Opus sau review.

---

### Task 1: Load session chỉ-đọc cho trang HTML + menu theo trạng thái

**Files:** Modify 1, 2, 6, 7, 8; Create 5.

- [ ] **Step 1 (đỏ):** `AuthNavigationTest` (router thật + PDO đếm câu `user_sessions` theo loại SELECT/khác — khuôn PDO đếm ở `HomeControllerIntegrationTest`):
  - `testGuestSeesLoginAndRegister` — `GET /` không cookie ⇒ có `href="/login"`, `href="/register"`, **không** `href="/logout"`, **không** `href="/account/bookings"`; 0 query `user_sessions`.
  - `testLoggedInUserSeesMyTicketsAndLogout` — session user hợp lệ (cookie) ⇒ `GET /` có `href="/account/bookings"`, `href="/logout"`, không `href="/login"`.
  - `testGuestSessionCookieShowsGuestMenu` — cookie session guest (`user_id` NULL) ⇒ menu khách.
  - `testExpiredOrGarbageCookieShowsGuestMenu` — cookie rác / session hết hạn idle ⇒ menu khách, không `Set-Cookie`.
  - `testPublicPagesOnlySelectSession` (data provider: `/`, `/movies?slug=<fixture>`, `/checkout?showtime_id=<fixture>`, `/showtimes/seats?showtime_id=<fixture>`, `/khong-ton-tai`) với cookie user hợp lệ ⇒ query `user_sessions` chỉ SELECT (≥1), 0 câu không phải SELECT, không `Set-Cookie`, `COUNT(*) user_sessions` và `updated_at`/`expires_at` của session không đổi.
  - `testHealthStillDoesNotTouchSession` — `/health` + cookie hợp lệ ⇒ 0 query, không `Set-Cookie`.
  - `testApiRoutesUnchanged` — `GET /api/concessions` + cookie ⇒ 0 query `user_sessions` (đúng hành vi hiện tại; writer xác nhận trên HEAD trước khi viết assertion).
  - `testAdminPageShowsAdminAndLogout` — admin đăng nhập `GET /admin/movies` ⇒ có menu quản trị + `href="/logout"`.
  - `testLoggedInMenuOnAccountAndGuestViewPages` — `GET /account/bookings` (user) ⇒ menu đã đăng nhập; `GET /bookings/view` (không cookie) ⇒ menu khách.
- [ ] **Step 2 (xanh):** D1–D4.
- [ ] **Step 3:** Cập nhật test hợp đồng cũ theo Global Constraints dòng 1 (không nới hơn): `HomeControllerIntegrationTest` (2 ca `/`, `/movies`: thay "0 query" bằng "0 câu không phải SELECT + không Set-Cookie + số dòng không đổi"; **thêm** cookie vào ca `/health` và giữ 0 query); `CheckoutPageTest` (ca `/checkout` tương tự); `AccountBookingRoutesTest::testLayoutHasMyTicketsLink` đổi thành: không cookie ⇒ **không** có `href="/account/bookings"`, user đăng nhập ⇒ có. Ghi lý do đổi trong comment test (một dòng, tiếng Việt).
- [ ] **Step 4:** Regression: `tests/Integration/Admin/`, `tests/Integration/Auth/`, `tests/Integration/Hold/`, `tests/Integration/Booking/`, `tests/Integration/Payment/PaymentRoutesTest.php`, `tests/Integration/Account/`, `tests/Integration/GuestView/`, `tests/Integration/Showtime/`, `tests/Integration/Home/`, `tests/Unit/Controllers/`.

### Task 2: `GET /logout` + trang xác nhận

**Files:** Modify 1, 3, 5; Create 4.

- [ ] **Step 1 (đỏ → xanh):** thêm vào `AuthNavigationTest`:
  - `testLogoutPageRedirectsGuestHome` — không cookie / session guest ⇒ `GET /logout` 302 `Location: /`.
  - `testLogoutPageShowsCsrfForm` — user ⇒ 200, `no-store`, form `action="/logout"` `method="post"`, hidden `name="<fieldName>"` có giá trị = `csrf->getOrCreateToken(<session id>)`.
  - `testLogoutFlowRevokesSessionAndClearsCookie` — GET `/logout` lấy CSRF ⇒ `POST /logout` với CSRF ⇒ 302 `/`, `Set-Cookie` xóa cookie, `user_sessions.revoked_at` khác NULL; sau đó `GET /account/bookings` với cookie cũ ⇒ 302 `/login`; `GET /` với cookie cũ ⇒ menu khách.
  - `testLogoutPostWithoutCsrfStillForbidden` — POST thiếu/sai CSRF ⇒ 403 (hành vi cũ), session không bị revoke.
- [ ] **Step 2:** Regression `tests/Integration/Auth/` (đặc biệt `AuthControllerIntegrationTest`, `CsrfServiceIntegrationTest`).

---

## Verification (writer, trước bàn giao)

| Gate | Lệnh / kiểm | Đạt khi |
|---|---|---|
| P1 | Script đọc-only như M5b2 P1 (UUID DB, count `bookings`, `tickets`, `outbox_messages`, `booking_access_tokens`, `payment_transactions`, `user_sessions`) | đúng UUID; 4 bảng payment/outbox/ticket/token 0 dòng; ghi baseline |
| V1 | `php -l` mọi PHP trong manifest | 0 lỗi |
| V2 | Targeted: `tests/Integration/Auth/AuthNavigationTest.php` + 3 file test sửa | `OK` |
| V3 | Regression Task 1 Step 4 + Task 2 Step 2; jsdom `CheckoutPageTest.mjs`, `BookingViewPageTest.mjs` (layout đổi) | `OK` / exit 0 |
| V4 | Full suite **hai lần liên tiếp**, tuần tự, cờ display như M5b2 | hai `OK (...)` cùng số, 0 skip (flake `Killed` / `ShowtimeControllerTest.php:313` ⇒ ghi nguyên văn, chạy thêm 1 lượt) |
| V5 | Lặp P1 | khớp (`user_sessions` chỉ ghi, không phải tiêu chí) |
| V6 | SHA256 host = container 8 path; `git diff --check`; `git status --short`; `graphify update .` | khớp, exit 0 |

Bàn giao vào **cuối plan** mục "Bàn giao UX nav/logout — writer Codex": snapshot đầu, RED/GREEN, danh sách assertion cũ đã đổi + lý do, V1–V6, phần chưa kiểm. Writer **dừng trước review**.

## Gates của Opus

| Gate | Nội dung | Đạt khi |
|---|---|---|
| G1 | Tạo branch `feature/auth-nav-logout` từ `c1fb6da` (duyệt) | HEAD = `c1fb6da` trên branch mới |
| G3 | Review độc lập read-only (phiên Codex mới mỗi vòng) | PASS |
| G4 | Stack dev (đang chạy; nếu dừng ⇒ `docker compose --profile dev start`, duyệt riêng). Người dùng: (1) cửa sổ ẩn danh ⇒ menu "Đăng nhập · Đăng ký"; (2) đăng nhập tài khoản 1 ⇒ trang chủ, phim, checkout, "Vé của tôi", 404 đều hiện "Vé của tôi · Đăng xuất"; (3) bấm "Đăng xuất" ⇒ trang xác nhận ⇒ bấm nút ⇒ về trang chủ, menu khách; mở `/account/bookings` ⇒ `/login`; (4) đăng nhập lại được; `/register` khi chưa đăng nhập mở được; (5) 375px: menu không tràn. Opus kiểm: access log không có `Set-Cookie` mới trên trang public (curl có cookie), `user_sessions.revoked_at` của phiên vừa đăng xuất khác NULL. | người dùng PASS + Opus kiểm |
| G2 | Sau G3 + G4, người dùng duyệt: C1 `feat(auth): show login-aware navigation and logout confirmation` (9 path, stage từng path); C2 HANDOFF (đóng nợ mục 2, ghi hợp đồng mới) + TASKS (ghi chú, không tạo task mới trừ khi người dùng yêu cầu) | blob staged = working tree; `git diff --cached --check` sạch |

## Rủi ro và giới hạn đã biết

- **Nới hợp đồng Phiên 22/28 có chủ đích:** trang public có cookie thêm 1 SELECT `user_sessions` mỗi request; không ghi, không cookie. Hợp đồng mới ghi trong test + HANDOFF.
- Trang public giờ phụ thuộc bảng `user_sessions` khi có cookie: lỗi storage ⇒ 503 (giống trang có session). Không cookie ⇒ không phụ thuộc.
- Menu dựa trên `lookup` (idle/absolute kiểm trong PHP) nhưng trang public không refresh ⇒ phiên sắp hết hạn idle vẫn hiện "đã đăng nhập" cho tới khi hết hẳn; trang cần quyền vẫn tự refresh/kiểm như cũ.
- Đăng xuất 2 lần bấm (Q-UX-1).
- `HEAD` request: hook xử lý như GET (D2); router có thể không đăng ký HEAD — writer chỉ test GET, ghi "HEAD chưa kiểm" nếu router không hỗ trợ.

## Self-review

- **Coverage:** nợ (2) HANDOFF Phiên 71 — menu biết trạng thái (Task 1) + nút Đăng xuất (Task 2); hướng A (Global Constraints 1–2); không phá hợp đồng `/health`/API (Review Focus 2); bỏ `shortcut:` D10 M5b1 (D4).
- **Placeholder scan:** test bị ảnh hưởng ngoài 3 file đã biết ⇒ quy tắc dừng; `HEAD` có ghi chú.
- **Type consistency:** cờ `nav_authenticated` (D1) dùng ở D4 và Task 1; `logoutForm` (D5) khớp route + Task 2.

### Bổ sung manifest (người dùng duyệt 19/11/2026)

Writer dừng trước khi sửa (đúng quy tắc dừng): `tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php::testGetSeatsPageDoesNotQuerySessionNorEmitCookie` (dòng ~422–447) gửi cookie tới `GET /showtimes/seats` và yêu cầu **0** query `user_sessions` — mâu thuẫn D2. Opus xác nhận trên source.

- **Manifest #9 (M):** `tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php` ⇒ C1 = 9 path + plan = 10.
- Phạm vi sửa: **chỉ** ca trang HTML `/showtimes/seats` — đổi thành "chỉ SELECT `user_sessions`, 0 câu không phải SELECT, không `Set-Cookie`, số dòng không đổi" (đổi tên ca cho khớp nghĩa + 1 dòng comment lý do). `testGetSeatsApiDoesNotQuerySessionNorEmitCookie` (`/api/showtime-seats`) **giữ nguyên 0 query**. Không sửa ca khác.

## Bàn giao UX nav/logout — writer Codex

### Snapshot và phạm vi

- Branch `feature/auth-nav-logout`, HEAD `c1fb6da51c8a77ab724f8a145bc4bcd16253a8e7`.
- SHA256 plan từ handoff ban đầu là `eec8e0e3ed2afc973d995218b2b7ca5c0ff9e6d661a64d1fb804e45ff5ac5e94`. Opus bổ sung Manifest #9, tạo hash đầu lượt thực thi `ded936965f995039170d349b779524a93c768f8e150359768a433387c71952c6`. Hash đổi tiếp do mục bàn giao này được ghi ở EOF.
- Snapshot Git khớp khi bắt đầu. Hai file có sửa từ trước là `AGENTS.md` và `docs/ai-tooling.md`. Các mục untracked có sẵn gồm `.agents/skills/run-tests/`, `.claude/`, năm plan cũ, plan UX và ba script legacy. Stack verify có đủ `app`, `db`, `mailpit` ở trạng thái Up.
- D3 dùng các template lỗi sẵn có với layout chính trong fallback HTML GET/HEAD của router. Các handler của controller và nhánh lỗi API/account giữ luồng có sẵn.
- Baseline trên HEAD, trước khi viết test. `GET /api/concessions` có cookie trả status 200, 0 câu `user_sessions`. Probe chỉ đọc với PDO đếm câu thực thi, exit 0.

### RED và GREEN

| Ca | RED trước production | GREEN cuối |
|---|---|---|
| `testGuestSeesLoginAndRegister` | Có link Vé của tôi | PASS |
| `testLoggedInUserSeesMyTicketsAndLogout` | Thiếu link Đăng xuất | PASS |
| `testGuestSessionCookieShowsGuestMenu` | Có link Vé của tôi | PASS |
| `testExpiredOrGarbageCookieShowsGuestMenu` (2) | Có link Vé của tôi ở cả hai bộ dữ liệu | PASS cả hai |
| `testPublicPagesOnlySelectSession` (5) | Thiếu lookup ở trang chủ, chi tiết phim và 404. Fixture checkout và sơ đồ ghế truyền số nguyên cho query string, trả 404 | PASS cả năm sau khi fixture truyền chuỗi |
| `testHealthStillDoesNotTouchSession` | PASS baseline | PASS |
| `testApiRoutesUnchanged` | PASS baseline | PASS |
| `testAdminPageShowsAdminAndLogout` | Thiếu link Đăng xuất | PASS |
| `testLoggedInMenuOnAccountAndGuestViewPages` | Account thiếu link Đăng xuất | PASS |
| `testLogoutPageRedirectsGuestHome` (2) | `405 is identical to 302` thất bại | PASS cả hai |
| `testLogoutPageShowsCsrfForm` | `405 is identical to 200` thất bại | PASS |
| `testLogoutFlowRevokesSessionAndClearsCookie` | `405 is identical to 200` thất bại ở GET | PASS |
| `testLogoutPostWithoutCsrfStillForbidden` (2) | PASS baseline với token thiếu và sai | PASS cả hai |

- Task 1 RED, exit 1. `Tests: 14, Assertions: 160, Failures: 12.`
- Regression sau D1–D4, exit 1. `Tests: 1319, Assertions: 25883, Failures: 2.` Hai ca checkout và sơ đồ ghế vẫn trả 404 do fixture truyền số nguyên. Chỉ sửa fixture trong `AuthNavigationTest.php`, đưa giá trị query về kiểu chuỗi như HTTP. Hai ca này chưa được chạy RED lại trên production cũ với fixture đã sửa.
- Task 1 GREEN, exit 0. `OK (14 tests, 222 assertions)`.
- Task 2 RED với `--filter testLogout`, exit 1. `Tests: 6, Assertions: 62, Failures: 4.` Task 2 GREEN gồm trong V2 `AuthNavigationTest`.
- Hai lệnh PHP đầu dùng cờ cache kết quả mặc định của PHPUnit. Các lượt xác nhận sau sửa fixture, Task 2 và V2–V4 dùng `--do-not-cache-result`.

### Assertion cũ đã đổi

| File và dòng | Trước → sau | Lý do |
|---|---|---|
| `tests/Integration/Home/HomeControllerIntegrationTest.php:225` | `/movies` có cookie, 0 câu → 1 SELECT, 0 câu khác, giữ kiểm cookie và số dòng | Menu trang chi tiết phim đọc trạng thái phiên |
| `tests/Integration/Home/HomeControllerIntegrationTest.php:259` | `/` có cookie, 0 câu → 1 SELECT, 0 câu khác, giữ kiểm cookie và số dòng | Menu trang chủ đọc trạng thái phiên |
| `tests/Integration/Home/HomeControllerIntegrationTest.php:288` | `/health` không cookie → có cookie và xác nhận rõ 0 câu session | Bảo vệ ngoại lệ /health |
| `tests/Integration/Booking/CheckoutPageTest.php:157` | 0 câu → 1 SELECT, 0 câu khác, giữ kiểm cookie và số dòng | Menu checkout đọc trạng thái phiên |
| `tests/Integration/Account/AccountBookingRoutesTest.php:253` | Khách thấy link Vé của tôi → khách không thấy, người đăng nhập thấy | Q-UX-2 |
| `tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php:422` | 0 câu → 1 SELECT, 0 câu khác, giữ kiểm cookie và số dòng | D2 và phê duyệt Manifest #9 |

PDO đếm câu lệnh trong các file Home, Checkout, Showtime có thêm bộ đếm non-SELECT phục vụ assertion mới. Ca API sơ đồ ghế tại dòng 445 vẫn yêu cầu 0 câu.

### Kiểm chứng trên stack verify

Lệnh PHP chạy trong `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T ... app`, với `CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84`. PHPUnit 10.5.67 trên PHP 8.4.13. V2–V4 dùng `vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete`. V3 chọn namespace/file đúng các nhóm trong plan bằng `--filter`. V4 không filter và chạy hai lượt tuần tự.

| Gate | Kết quả |
|---|---|
| P1 | Exit 0. `stack=1 env=test db=cinema_booking_test uuid=ac980b57-d44b-11f1-bed6-eea7761b6d84`. `bookings=2`, `tickets=0`, `outbox_messages=0`, `booking_access_tokens=0`, `payment_transactions=0`, `user_sessions=16`. |
| V1 | `php -l`, exit 0 cho cả 9 file. Mỗi file báo `No syntax errors detected`. |
| V2 | Exit 0 từng file. `AuthNavigationTest` → `OK (20 tests, 308 assertions)`. `HomeControllerIntegrationTest` → `OK (14 tests, 66 assertions)`. `CheckoutPageTest` → `OK (11 tests, 46 assertions)`. `AccountBookingRoutesTest` → `OK (24 tests, 626 assertions)`. `ShowtimeSeatsIntegrationTest` → `OK (32 tests, 134 assertions)`. |
| V3 | Regression PHP exit 0, `OK (1325 tests, 25987 assertions)`. Gồm Admin, Auth, Hold, Booking, PaymentRoutesTest, Account, GuestView, Showtime, Home và Unit Controllers. Host jsdom exit 0 từng lệnh. `CheckoutPageTest.mjs` → `115/115 checks passed`. `BookingViewPageTest.mjs` → `23/23 checks passed`. |
| V4 lượt 1 | Exit 0, `OK (2256 tests, 34231 assertions)`, `Time: 09:32.002`, 0 skipped. |
| V4 lượt 2 | Exit 0, `OK (2256 tests, 34231 assertions)`, `Time: 09:37.049`, 0 skipped. |
| V5 | Exit 0. UUID và cả sáu số đếm khớp P1, gồm `user_sessions=16`. |
| V6 | SHA256 host và container khớp cả 9 path. `git diff --check` exit 0. `git status --short` khớp snapshot cộng đúng 9 path trong Manifest. `graphify update .` exit 0, `[graphify watch] Rebuilt: 5252 nodes, 17262 edges, 194 communities`. |

```text
c1b46946279e388687fefccdb43845409a0949f0ce0e76919696aa1c124186b3  routes/web.php
066ed23fa88ee8ec4158eee78afd831a828db946b5e3f415559eb3b623b2dfa1  app/Views/layouts/main.php
2001dd4861d37324718ea33e7e178577cee0fa2072ed43818377f1e78ac31eda  app/Controllers/AuthController.php
5e4ef17d1b40dc9440c68a921773f776f2a588ea6da529d84302bebccc354e2d  app/Views/auth/logout.php
6a7b788adcd19c5a7df2481587138de83bfe1759c0547b07e324238a0597dc6c  tests/Integration/Auth/AuthNavigationTest.php
abf3f3858f826b8f880cd97d3fed3d4407a87b72840924ab62a5a2cf2192c5d0  tests/Integration/Home/HomeControllerIntegrationTest.php
171d94f2dcde3a398bac5c315755997f66ccce351a8ebdaa31008aafadeaedcf  tests/Integration/Booking/CheckoutPageTest.php
32893d740fc6a79dc09ebad7cdf02a732b3c21647570498693fde457a3350e12  tests/Integration/Account/AccountBookingRoutesTest.php
2229fa040ad4ca424033fe5e0346efd43b960694cb226c1ad5e58b4f63454b63  tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php
```

### Trạng thái bàn giao

- Writer hoàn tất Task 1–2 và P1/V1–V6. Skill thực sự dùng gồm `tdd`, `run-tests`, `verification-before-completion` và Graphify query/update. Harness thực thi là PHPUnit trong verify và jsdom trên host.
- Chưa kiểm HTTP HEAD và G4 trên trình duyệt thật. Review độc lập G3, G4 và commit G2 đang chờ các lượt đã quy định trong plan.

### Quyết định vòng sửa 1 (người dùng duyệt 19/11/2026)

Review v1 `CHANGES_REQUESTED` (phiên Codex mới, read-only): Spec 1 P2, Standards 2 P3. Opus kiểm chứng trên source.

- **F1 P2 — sửa:** nhánh `/admin` và `/staff` trong hook chỉ gọi `$assignNav()` khi `authorize()` trả `null`; khi `FORBIDDEN`, `guardFailure()` render 403 bằng layout `main` không có cờ ⇒ customer đã đăng nhập thấy menu khách. Sửa: `FORBIDDEN` + GET/HEAD ⇒ `$assignNav()` trước `guardFailure()` (session đã load + refresh trong `authorize()`); giữ 403, header, **không** `admin_nav`; mã khác giữ nguyên. Test mới trong `AuthNavigationTest.php`; đột biến bỏ lời gọi ⇒ RED.
- **P3 Router lặp render 404/405 của `HomeController` — chấp nhận, ghi nợ:** cùng template + escape + status + `Allow`, hai method cũ không có logic cache/log/HEAD riêng ⇒ không mất hành vi; gom lại cần sửa `HomeController` (ngoài manifest).
- **P3 ba PDO test double lặp bộ đếm non-SELECT — chấp nhận, không sửa.**
- Manifest không đổi (9 path + plan).

## Sửa review UX — vòng 1

### Snapshot và phạm vi

- Branch `feature/auth-nav-logout`, HEAD `c1fb6da51c8a77ab724f8a145bc4bcd16253a8e7`, index rỗng. SHA256 plan đầu lượt `633f933edb7ce35466af2251dd207dbcd2f48f99bdd4aaaa5cffd4c3f61433be`. Cả 9 path khớp manifest writer. Hai hash đầu lượt của file được sửa là `c1b46946279e388687fefccdb43845409a0949f0ce0e76919696aa1c124186b3` (`routes/web.php`) và `6a7b788adcd19c5a7df2481587138de83bfe1759c0547b07e324238a0597dc6c` (`AuthNavigationTest.php`).
- Stack verify `cbcancelapiverify20261030a` từ `compose.verify.yaml` có `app`, `db` và `mailpit` đang chạy. App bind mount đúng workspace. Lệnh exec dùng project directory của workspace, `.env` và UUID pin `ac980b57-d44b-11f1-bed6-eea7761b6d84`.
- F1 P2. Khi `authorize()` trả `FORBIDDEN` cho HTML GET/HEAD ở `/admin` hoặc `/staff`, hook gán menu theo session hiện tại trước khi gọi `guardFailure()`. Controller vẫn tạo phản hồi 403 với cùng header và nội dung lỗi. Cờ `admin_nav` chỉ bật khi guard admin cho qua.
- Hai ca mới dùng fixture phiên customer. Ca staff dùng `/staff/guard-test-probe` ánh xạ GET tới `checkin.perform` trong cấu hình test, theo `StaffRouteGuardTest`. Permission map production hiện chưa có route HTML staff. Cả hai ca kiểm 403, link vé và đăng xuất, cùng sự vắng mặt của menu khách và link quản trị.

### Kết quả kiểm chứng

PHPUnit 10.5.67 trên PHP 8.4.13. Các lệnh PHPUnit dùng `vendor/bin/phpunit --do-not-cache-result --display-skipped --display-warnings --display-deprecations --display-incomplete`. Các lượt PHP chạy tuần tự trên DB verify.

| Gate | Bằng chứng |
|---|---|
| P1 | Exit 0, `VERIFY_BASELINE_OK`. `stack=1 env=test host=db port=3306 db=cinema_booking_test uuid=ac980b57-d44b-11f1-bed6-eea7761b6d84`. `bookings=2`, `tickets=0`, `outbox_messages=0`, `booking_access_tokens=0`, `payment_transactions=0`, `user_sessions=16`. |
| RED | Trước khi sửa route, `AuthNavigationTest.php --filter 'testForbidden(Admin\|Staff)PageShowsLoggedInMenu'` exit 1. Cả hai ca nhận 403, sau đó thất bại vì thiếu link `/account/bookings`. `Tests: 2, Assertions: 22, Failures: 2.` |
| GREEN | Cùng filter exit 0, `OK (2 tests, 30 assertions)`. |
| Mutation F1 | Bỏ gán menu trong nhánh 403 admin trên bản nạp trong bộ nhớ. Chạy cùng ca PHPUnit qua `TestCase::runBare()`. Probe exit 1 với marker `MUTATION_RED` sau khi bắt đúng assertion thiếu `href="/account/bookings"`. SHA256 route trên đĩa trước và sau đều là `1917556bcab20239ecc2d45c17b247c6011ab0206be0a180b21029ef0d753e09`. |
| Lint | `php -l` exit 0 cho cả 9 file PHP của manifest. |
| Targeted | `AuthNavigationTest.php` exit 0, `OK (22 tests, 338 assertions)`. |
| Regression | Filter namespace `Integration\\(Admin\|Auth\|Home\|Account)\\`, gồm `StaffRouteGuardTest` và `PermissionMatrixTest`. Exit 0, `OK (776 tests, 17301 assertions)`, `Time: 02:42.998`. |
| V4 lượt 1 | Exit 0, `OK (2258 tests, 34261 assertions)`, `Time: 09:20.846`. |
| V4 lượt 2 | Exit 1, `Tests: 2258, Assertions: 34256, Failures: 1.`, `Time: 09:16.394`. `AdminMovieCreateTest::testBusinessValidationReturns422WithField` với data set `date below mysql range` bị fixture chặn vì process list có kết nối `COMMAND=Killed` (`AdminMovieFixtureTrait.php:534`). |
| V4 lượt 3 | Retry được phép cho `Killed`. Exit 0, `OK (2258 tests, 34261 assertions)`, `Time: 09:20.775`. **V4 chưa đạt hai lượt PASS liên tiếp**. Chuỗi kết quả là PASS → FAIL → PASS. |
| jsdom host | `CheckoutPageTest.mjs` exit 0, `115/115 checks passed`. `BookingViewPageTest.mjs` exit 0, `23/23 checks passed`. |
| V5 | Exit 0, `VERIFY_BASELINE_OK`. UUID và cả sáu số đếm khớp P1, gồm `user_sessions=16`. |
| Postflight | SHA256 host và container khớp cả 9 path. Bảy path ngoài hai file sửa giữ SHA256 từ snapshot. `git diff --check` exit 0. Branch, HEAD, index và danh sách path dirty/untracked khớp lúc bắt đầu. |

SHA256 9 path đo trên host và container:

```text
1917556bcab20239ecc2d45c17b247c6011ab0206be0a180b21029ef0d753e09  routes/web.php
066ed23fa88ee8ec4158eee78afd831a828db946b5e3f415559eb3b623b2dfa1  app/Views/layouts/main.php
2001dd4861d37324718ea33e7e178577cee0fa2072ed43818377f1e78ac31eda  app/Controllers/AuthController.php
5e4ef17d1b40dc9440c68a921773f776f2a588ea6da529d84302bebccc354e2d  app/Views/auth/logout.php
2abdee79c256a9834bf86e963dd7a012fe0b3df816659577c1cd5cf15377a185  tests/Integration/Auth/AuthNavigationTest.php
abf3f3858f826b8f880cd97d3fed3d4407a87b72840924ab62a5a2cf2192c5d0  tests/Integration/Home/HomeControllerIntegrationTest.php
171d94f2dcde3a398bac5c315755997f66ccce351a8ebdaa31008aafadeaedcf  tests/Integration/Booking/CheckoutPageTest.php
32893d740fc6a79dc09ebad7cdf02a732b3c21647570498693fde457a3350e12  tests/Integration/Account/AccountBookingRoutesTest.php
2229fa040ad4ca424033fe5e0346efd43b960694cb226c1ad5e58b4f63454b63  tests/Integration/Showtime/ShowtimeSeatsIntegrationTest.php
```

Skill áp dụng gồm `tdd`, `run-tests`, `verification-before-completion` và `graphify`. `graphify update .` exit 0, `[graphify watch] Rebuilt: 5254 nodes, 17277 edges, 196 communities`.

Hai P3 giữ trạng thái chấp nhận theo quyết định vòng 1. Review độc lập, G4 trên trình duyệt thật, HTTP HEAD qua entrypoint và commit đang chờ.

### V4 lượt 4 và V5 (Opus, 19/11/2026, người dùng duyệt phương án A)

- Cùng tiền tố PHPUnit của writer, không đối số path: exit 0, `OK (2258 tests, 34261 assertions)`, `Time: 09:25.734`. Lượt 3 (writer) + lượt 4 (Opus) liên tiếp xanh cùng số ⇒ **V4 đạt**. Lượt 2 đỏ do guard `setUp` gặp connection `Killed` (flake có sẵn, đã gặp ở M2c, M5b1).
- V5 lặp (script đọc-only qua stdin): `cinema_booking_test / cinema_app@% / 8.4.11 / ac980b57-d44b-11f1-bed6-eea7761b6d84`, `bookings=2`, `tickets=0`, `outbox_messages=0`, `booking_access_tokens=0`, `payment_transactions=0`, `user_sessions=16` — khớp P1.

### Review vòng 2 và G4 (19–20/11/2026)

- **Review v2** (phiên Codex mới): **PASS**, F1 CLOSED, Standards 0 + Spec 0 finding mới; snapshot 9 path + plan `c459ab70…` khớp đầu/cuối.
- **G4 trên stack dev (code mount trực tiếp working tree):** smoke `curl` không cookie — `/` 200 menu khách, không `Set-Cookie`; `GET /logout` 302 `/`; `/account/bookings` 302 `/login`. Người dùng báo **7/7 PASS** (menu khách; menu đã đăng nhập trên trang chủ/chi tiết phim/chọn ghế/checkout/Vé của tôi/404; trang 403 `/admin/movies` giữ menu đã đăng nhập, không menu quản trị; đăng xuất qua trang xác nhận ⇒ menu khách, `/account/bookings` ⇒ `/login`; đăng nhập lại + mở `/register` khi chưa đăng nhập; nút "Hủy" giữ phiên; 375px). Opus kiểm: access log có 2 cặp `GET /logout` 200 ⇒ `POST /logout` 302 (01:22, 01:24 UTC) và 2 `GET /logout` không POST theo sau (bước "Hủy"); DB: đúng 2 phiên user `revoked_at` = thời điểm POST (id 11, 12); `curl` kèm cookie rác tới `/`, `/movies?slug=…`, `/abc` (404), `/health` ⇒ không `Set-Cookie`, menu khách.
- HTTP `HEAD` vẫn chưa kiểm (ghi nợ nhỏ).
