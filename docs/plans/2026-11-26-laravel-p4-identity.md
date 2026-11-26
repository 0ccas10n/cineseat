# P4 — Identity trên Laravel — Implementation Plan

> **Cho agent thực thi:** AGENTS.md mục 6.2 (Claude Code/Sol writer, Codex review read-only). Nhánh `feature/laravel-p4-identity` tách từ `main` = `3e88066`. Mọi lệnh Docker/Composer/PHPUnit/DB/Git cần người dùng duyệt **trong lượt**. Steps dùng checkbox (`- [ ]`).
> **Trạng thái: r1 (26/11/2026), ĐÃ DUYỆT.** Q-P4-1 chốt "chuyển hết ngay"; Q-P4-2…Q-P4-10 duyệt theo đề xuất. Thực thi **subagent-driven**: mỗi task một phiên Codex writer, review bởi phiên Codex khác (read-only); Opus chạy T0, T5 và điều phối. **r2 (26/11, trước T2):** `RateLimitTest` không port ở Task 2 mà xóa ở Task 3 cùng `RateLimitService` (Q-P4-7, Task 2 Files). **r3 (26/11, trong T2 Step 3):** Q-P4-3 chấp nhận `Sec-Fetch-Site: same-origin` của Laravel; một body 503 cho cả app (D1); lỗi storage ghi log đã che (D6); Q-P4-10 mở cho mọi method trên 6 route Identity; ghi chú Q-P4-5 về `BridgeHttpTest`. **r4 (26/11, GREEN T2):** `APP_KEY` riêng theo chuẩn Laravel (Global Constraints, Task 2 Files). **r5 (26/11, sau review T2 vòng 1):** ràng buộc session ↔ visitor (Global Constraints mục r5, R5-1…R5-4).

**Goal:** Toàn app dùng session, CSRF, Auth và RateLimiter của Laravel. Guest được neo vào hàng `user_sessions` ("visitor", E1), nên hold và booking của guest vẫn thuộc về người đó sau khi đăng nhập. Hành vi HTTP đã có test (mã trạng thái, body lỗi, redirect) giữ nguyên. Sau P4, `SessionManager` và `CsrfService` bị xóa.

**Architecture:**
- Session `database` của Laravel (bảng `sessions` có từ P2) giữ `visitor_id`, token CSRF và `auth_started_at`. `user_sessions` chỉ còn là bảng visitor; FK từ `seat_holds`/`bookings` không đổi.
- Route Identity (`/login`, `/register`, `/logout`) chuyển sang controller Laravel, FormRequest và Blade. Mọi route còn lại vẫn chạy Router cũ qua `LegacyBridge`, nhưng bridge chạy trong nhóm middleware `web`. `AppContext` giữ nguyên API public; bên trong đọc visitor, user và token từ Laravel. Controller và hook cũ gần như không phải sửa.
- CSRF của route cũ vẫn kiểm trong hook cũ, nhằm giữ đúng mã lỗi và body, nhưng so với token session Laravel. Route Laravel dùng `PreventRequestForgery`.
- RBAC: Gate đọc `config/cinema/permissions.php`; `RoleMiddleware` hỏi Gate. `can:` sẵn sàng cho P6.
- Test của route cũ (29 file) chuyển sang gửi request qua kernel Laravel bằng một trait dùng chung, **giữ nguyên assertion**.

**Tech Stack:** Laravel 13.43.0 (`PreventRequestForgery`, session `database`, cache `database`, `RateLimiter`, session guard), Eloquent, Blade, MySQL 8.4.11, PHPUnit 10.5, PHP 8.4.13.

**Spec:** `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` (mục P4, E1–E5, E10, Review Focus 1/5); `config/cinema/app.php` (`session`, `csrf`, `rate_limit`); `config/cinema/permissions.php`; hành vi hiện có của `app/Controllers/AuthController.php`, `app/Services/AuthService.php`, `app/Core/SessionManager.php`, `app/Middleware/RoleMiddleware.php`, hook trong `routes/legacy.php`; plan P3 mục "Rủi ro đã ghi nhận"; `TASKS.md` 14.4.

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Hệ quả |
|---|---|---|---|
| Q-P4-1 | 29 file test (378 ca) tự dựng `new AppContext(...)` cộng `Router` cũ, gửi cookie `cinema_session` và token `_csrf_token` lấy từ payload `user_sessions` | **Đã chốt 26/11: chuyển hết ngay.** Trait `tests/Support/LegacyHttpDispatch.php` gửi request cũ qua kernel Laravel và trả `App\Core\Response`. Mỗi file chỉ đổi thân helper `dispatch()`, cách tạo session/đăng nhập và cách dọn dữ liệu; assertion giữ nguyên | Production và test cùng một đường session. P4 nặng hơn khoảng 2 ngày |
| Q-P4-2 | Tên cookie session | Cookie session Laravel tên **`cinema_session`** (`session.cookie`). Giá trị là cookie đã mã hóa của Laravel | Ít phải sửa test. Cookie cũ mất hiệu lực khi deploy: người dùng phải đăng nhập lại, hold đang có của guest mất chủ (chấp nhận được, giống E2) |
| Q-P4-3 | CSRF: mã lỗi và tên field/header | Token là `session()->token()`; field form `_token`. `AppContext::csrf->headerName()` vẫn trả `'X-CSRF-Token'`: tên header không phân biệt hoa thường, Laravel đọc được, JS và assertion không đổi. Route cũ: hook cũ tự kiểm như hiện nay (401 `no_session`, 403 `invalid_csrf`, 403 `CSRF token không hợp lệ.`), nhóm `web` của bridge **bỏ** `PreventRequestForgery`. Route Laravel: dùng `PreventRequestForgery`, nhưng `TokenMismatchException` được render thành **403** với body `CSRF token không hợp lệ.` (giữ mã hiện tại, không dùng 419). **r3:** chấp nhận nhánh `Sec-Fetch-Site: same-origin` của `PreventRequestForgery` Laravel 13 (POST cùng origin do trình duyệt gửi qua được dù thiếu token; header do trình duyệt đặt, trang khác origin không giả được). Route cũ vẫn kiểm token chặt. Lỗi storage trên route Laravel (`PDOException`, `ServiceUnavailableException`, kể cả khi `StartSession` đọc `sessions`) ⇒ 503 với đúng body `LegacyBridge::UNAVAILABLE_HTML` như bridge và `public/index.php`; ghi log bằng `ExceptionSummary::of()`, không ghi SQL/giá trị bind | Không đổi hợp đồng lỗi. `public/assets/js/*.js` không phải sửa |
| Q-P4-4 | Thời hạn session | `session.lifetime = 1440` phút (idle 24 giờ cho cả guest và auth, như `ttl_*_idle_seconds`). Tuổi tối đa của phiên auth là 7 ngày: lúc đăng nhập ghi `auth_started_at` (UTC, `Y-m-d H:i:s.u`) vào session; middleware `EnforceAuthAbsoluteLifetime` trong nhóm `web` gọi logout + `invalidate()` khi quá `ttl_auth_absolute_seconds`. `user_sessions.expires_at` của visitor = now + 24 giờ, đặt khi tạo và khi `touch()` | Giữ chính sách TTL cũ. Config `cinema.app.session.ttl_*` vẫn là nguồn số |
| Q-P4-5 | Khi nào ghi DB cho người chưa đăng nhập | Chỉ tạo **visitor** ở đúng những chỗ code cũ tạo guest: `AppContext::createGuestSession()` (form GET cần CSRF, `start=1` của hold…) và lúc đăng nhập. Trang công khai không tạo visitor. Hàng `sessions` của Laravel thì được ghi cho mọi request qua nhóm `web` (đây là cơ chế của `StartSession`), **trừ** `/health` và `POST /api/payments/fake/ipn`: hai route này được khai báo riêng, ngoài nhóm `web`, vẫn trỏ vào `LegacyBridge` | Bảng `sessions` lớn dần theo lượt truy cập; Laravel tự dọn bằng lottery mặc định (2/100). Test P5 `test_public_pages_no_session_write` chỉ cần `/health`. **r3:** POST bị CSRF từ chối trên route `web` vẫn phát cookie và ghi một hàng `sessions`; hợp đồng "không tạo guest" chuyển thành "không tạo visitor" (`BridgeHttpTest::test_post_without_session_403` đổi assertion tương ứng) |
| Q-P4-6 | Rate limit | `RateLimiter` của Laravel, cache store `database` (`cache.default = database`, bảng `cache` từ P2). Ngưỡng và cửa sổ lấy từ `config('cinema.app.rate_limit')` (login 10/50/5, register 5/20/3, hold 20/200, cửa sổ 900 giây). Key: `{action}:session:{visitorId}` (chưa có visitor thì dùng `session()->getId()`), `{action}:ip:{ip}`, `{action}:email_ip:{sha256(lower(trim(email)))}:{ip}`. Bị chặn trả 429 JSON `{"error":"too_many_requests","retry_after":N}` kèm `Retry-After`; lỗi storage trả 503 JSON `{"error":"service_unavailable","message":"Rate limit service unavailable"}` như hiện nay. Chỉ tính lượt sau khi qua CSRF. `auth_rate_limits` để nguyên (E5) | Class mới `App\Services\AttemptLimiter` (Task 2, chỉ route Laravel dùng). Task 3 đổi `RateLimitMiddleware` cũ sang `AttemptLimiter` (giữ chữ ký `handle()`), rồi xóa `RateLimitService` cũ. Tách như vậy vì ở Task 2, test của route cũ vẫn gọi `Router` trực tiếp, không boot Laravel |
| Q-P4-10 | Task 2 xóa route Identity cũ, nhưng route cũ chỉ chạy trên session Laravel ở Task 3 | Commit Task 2 **được phép** có integration đỏ, **chỉ** ở những ca gửi request (r3: mọi method) tới `/login`, `/register`, `/logout` qua Router cũ (danh sách chính xác ghi trong báo cáo Task 2). Unit và feature phải xanh. Task 3 phải làm xanh toàn bộ; review toàn nhánh chỉ chấp nhận khi full suite xanh | Không merge `main` giữa Task 2 và Task 3. Phương án bị bác: gộp Task 2 và Task 3 thành một task, vì diff quá lớn để review một lượt |
| Q-P4-7 | Test kiểm nội bộ của code bị xóa | **Xóa** (không port) cùng commit với code: Task 2 xóa `tests/Unit/Services/AuthServiceTest.php` (25). Task 3 xóa `tests/Unit/Core/SessionManagerTest.php` (36), `tests/Integration/Auth/SessionManagerIntegrationTest.php` (29), `tests/Unit/Services/CsrfServiceTest.php` (10), `tests/Integration/Auth/CsrfServiceIntegrationTest.php` (3), `tests/Unit/Services/RateLimitServiceTest.php` (17), `tests/Integration/Auth/RateLimitTest.php` (23, r2: kiểm nội bộ `RateLimitService`/`auth_rate_limits`; hành vi tương đương nằm ở `tests/Feature/Auth/AuthRateLimitTest.php` của Task 2), `tests/Unit/Models/UserSessionModelTest.php`, `tests/Unit/Middleware/RoleMiddlewareAuthenticateTest.php` (3). Hành vi người dùng thấy được của chúng có test Feature thay thế (bảng ánh xạ ở Task 2/3, writer lập) | Số unit giảm khoảng 130. Baseline mới ghi ở Task 5 |
| Q-P4-8 | Lỗi validate ở form auth | FormRequest; khi fail **render lại form** với mã và thông điệp cũ (422 + thông điệp của `ValidationException` cũ), không redirect back. Các lỗi khác theo `statusCode()` cũ: 422 sai thông tin, 423 khóa, 409 đã đăng nhập hoặc email trùng, 503 storage. `TrimStrings`/`ConvertEmptyStringsToNull` vẫn tắt toàn cục; service tự `trim` email như cũ | Giữ hợp đồng HTTP mà `AuthControllerIntegrationTest` kiểm |
| Q-P4-9 | Test Feature mới có ghi DB | `tests/Feature/Auth/*` và `tests/Feature/Identity/*` kế thừa `ModelTestCase` (transaction có guard, rollback). Session, visitor, user, cache rate limit đều ghi qua connection `mysql` trong transaction đó. Test chuyển đổi của route cũ thì không dùng transaction (kernel mới cho mỗi request); dọn bằng id như hiện nay, cộng thêm hàng `sessions` | Không `RefreshDatabase` (E10) |

## Global Constraints

- Không đổi schema, migration hay `database/schema/mysql-schema.sql`. Bảng `sessions`, `cache` đã có từ P2.
- `users` không có `remember_token`: không dùng "remember me". `User` implement `Illuminate\Contracts\Auth\Authenticatable` (trait `Illuminate\Auth\Authenticatable`), `getAuthPasswordName()` = `'password_hash'`. Hash bcrypt hiện có đọc bằng `Hash::check` (E3); đăng ký mới hash bcrypt cost 12 như cũ.
- Mọi model, pivot hay lớp kế thừa Eloquent mới phải qua `App\Models\Model`/`UtcPivot` (trait `UsesUtcDatetimes`). Chỉ đưa `validated()` vào model (`$guarded = []`). Ghi nhiều liên kết pivot dùng `attachOrFail()` hoặc `DB::transaction` (rủi ro P3).
- Đăng ký: tạo user + gắn role `customer` trong **một** `DB::transaction`; thiếu role `customer` ⇒ rollback ⇒ 503 (như cũ). Không tự đăng nhập sau đăng ký; redirect `/login`.
- Đăng nhập: email không tồn tại vẫn chạy `Hash::check` với hash dummy (chống dò email theo thời gian). `status = 'locked'` ⇒ 423. Đã đăng nhập mà POST `/login` hoặc `/register` ⇒ 409. Redirect cố định `/` và `/login` (không có return URL ⇒ không có open redirect).
- Đăng nhập thành công: `session()->regenerate()` (chống fixation), **giữ** `visitor_id`; `user_sessions.user_id` của visitor = user id. Đăng xuất: `Auth::logout()`, đặt `revoked_at` cho visitor, `session()->invalidate()` + `regenerateToken()`.
- Không log password, token, cookie hay secret. `LogLeakTest` phải xanh.
- **r5 — ràng buộc session ↔ visitor** (review T2 vòng 1: STD-01/02, SPEC-01/02/03). Lý do: Laravel dùng lại ID cookie không còn hàng cho phiên guest mới, nên một request cũ lưu sau logout có thể ghi lại payload đăng nhập vào ID cũ; `expires_at` của visitor lại không được gia hạn.
  - **R5-1:** middleware `ValidateVisitorSession` trong nhóm `web`, sau `StartSession`, trước `AuthenticatesRequests` (priority list). Khi session có `visitor_id`: đọc visitor theo id; không tồn tại, `revoked_at` khác null hoặc hết hạn ⇒ `forget('visitor_id')`, nếu đang đăng nhập thì `Auth::logout()` + `invalidate()` + `regenerateToken()`. Đang đăng nhập mà `visitor.user_id !== Auth::id()` hoặc session không có `visitor_id` ⇒ logout + invalidate. Còn lại ⇒ `touch()` nếu lần gia hạn trước đã quá 60 giây (`shortcut:` ghi giới hạn). Chi phí: 1 lần đọc DB mỗi request có visitor (như `refreshSession` cũ).
  - **R5-2:** `attachUser` cập nhật có điều kiện `id = ? AND revoked_at IS NULL AND (user_id IS NULL OR user_id = ?)`; 0 hàng ⇒ đăng nhập thất bại với 409 (`AlreadyAuthenticatedException` hoặc exception tương đương, giữ mã cũ). `revoke()` thu hồi theo id trong session, kể cả visitor vừa hết hạn.
  - **R5-3:** logout thu hồi visitor **trước** `Auth::logout()`; lỗi thu hồi ⇒ 503 và user vẫn đăng nhập. Login: các bước ghi DB có thể lỗi chạy trước khi đổi trạng thái auth trong bộ nhớ; bước sau lỗi thì bù lại. Có test hồi quy cho cả hai đường lỗi.
  - **R5-4:** `Location` giữ dạng tương đối `/` và `/login` như cũ (`redirect()->away()`); test so header trực tiếp.
- **r4 — `APP_KEY`.** Nhóm `web` (`EncryptCookies`, session) cần `app.key`; trước r4 compose truyền `APP_KEY: ${APP_KEY:-}` nhưng `.env` không đặt, nên mọi route `web` ném `MissingAppKeyException`. Quyết định (phương án A): `APP_KEY` riêng theo chuẩn Laravel (`base64:` + 32 byte), không suy ra từ `CINEMA_APP_KEYS`.
  - `.env.example` thêm `APP_KEY=` kèm comment cách tạo; không commit giá trị thật. Người dùng tự đặt giá trị trong `.env`; agent không đọc, không ghi giá trị đó.
  - `public/index.php`: guard `APP_KEY` cạnh guard `CINEMA_APP_KEYS`. Production thiếu hoặc sai định dạng ⇒ 503 với body chuẩn trước khi boot, log chỉ ghi lý do đã che. Môi trường khác: thiếu key ⇒ `error_log` cảnh báo (không lộ giá trị); request `web` vẫn lỗi như Laravel.
  - Test: `phpunit.xml` đặt `APP_KEY` test cố định (giá trị chỉ dùng cho test, được commit). Test chạy front controller con (`runFront`) nhận key qua env của tiến trình con. Test Feature không cần tự đặt `app.key` nữa (giữ nguyên các file đã có là được).
  - Sau khi người dùng đặt `APP_KEY` trong `.env`, container `app` của dev và verify phải tạo lại bằng `up -d --no-deps app` (duyệt riêng) để nhận env mới; T5 smoke qua Apache cần bước này.
- **r6 (26/11, GREEN T3) — khóa của stack verify.** Thay phần r4 nói verify nhận `APP_KEY` từ `.env`: `compose.verify.yaml` đặt cố định khóa test trùng `phpunit.xml` (cả `<env force>` và `<server>`, vì Laravel đọc `$_SERVER` trước). Lý do: khóa thật trong container đè khóa test, cookie không giải mã được, hàng trăm ca đỏ. `.env` chỉ còn dành cho dev/production.
- Cookie: `HttpOnly`, `SameSite=Lax`, `Path=/`, `Secure` chỉ khi `CINEMA_APP_ENV=production`.
- Bridge giữ nguyên các bảo đảm của P1 (body POST không bị sửa, không override method, 503 khi lỗi storage).
- **Cổng D8** trước mọi lượt PHPUnit trên verify dùng chung: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a --profile scheduler ps -a scheduler` ⇒ không `running`/`restarting`.
- Lệnh PHPUnit: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete <đích>`. Baseline trước P4 (tại `3e88066`): unit 625/1549, feature 69/539, integration 1694/33615 (tại `a50ff4b`), destructive 17/2388, jsdom 9/9.
- Mỗi lượt chạy test ghi DB thật: đếm dòng 37 bảng trước và sau. Chênh lệch chỉ được phép ở `sessions` và `cache` khi test chuyển đổi chưa dọn kịp; phải về 0 trước khi đóng task.

## Review Focus

1. **Session fixation.** Cookie có được trước khi đăng nhập không còn xác thực được sau khi đăng nhập; visitor id giữ nguyên. Test: `LoginTest::test_login_regenerates_session_and_keeps_visitor` (Task 2).
2. **Cookie cũ sau khi đăng xuất** (nút Back, tab khác) không còn đăng nhập; visitor cũ có `revoked_at`; lượt tạo guest tiếp theo là visitor mới. Test: `LogoutTest::test_old_cookie_after_logout_is_guest_and_gets_new_visitor` (Task 2).
3. **Tài khoản bị khóa giữa phiên.** Request kế tiếp của phiên đó bị coi là chưa đăng nhập (trang `/account` redirect `/login`, API admin 401), như `RoleMiddleware::authenticate()` cũ. Test: `LegacyAuthBridgeTest::test_locked_after_login_is_unauthenticated_on_next_request` (Task 3).
4. **Quá 7 ngày kể từ lúc đăng nhập** thì phải đăng xuất dù idle còn hạn. Test: `SessionLifetimeTest::test_auth_absolute_lifetime_logs_out` (Task 1), giả lập bằng cách đặt `auth_started_at` lùi 7 ngày + 1 giây.
5. **Cờ cookie và rò rỉ.** `Set-Cookie: cinema_session=…` có `HttpOnly`, `SameSite=Lax`, không có `Secure` ở môi trường test và có `Secure` khi production; log không chứa giá trị cookie/token. Test: `SessionLifetimeTest::test_session_cookie_flags` (Task 1); `LogLeakTest` chạy lại (Task 3).

---

## File Structure

| File | Trách nhiệm |
|---|---|
| `config/session.php`, `config/cache.php`, `config/auth.php` (mới) | Session `database`, cookie `cinema_session`, lifetime 1440; cache mặc định `database`; guard `web` + provider Eloquent `App\Models\User` |
| `app/Models/User.php` | Thêm `Authenticatable`, `getAuthPasswordName()` |
| `app/Services/VisitorService.php` | Đọc, tạo, chạm, thu hồi visitor; gắn user |
| `app/Http/Middleware/EnsureVisitor.php` | Alias `visitor`: bảo đảm request có visitor |
| `app/Http/Middleware/EnforceAuthAbsoluteLifetime.php` | Trong nhóm `web`: đăng xuất phiên auth quá 7 ngày |
| `app/Services/AuthService.php` | Viết lại trên Eloquent + `Auth` + `VisitorService`; giữ tên class và các exception `App\Services\Auth\*` |
| `app/Services/AttemptLimiter.php` | Rate limit trên `RateLimiter` (Q-P4-6). Task 2 tạo, Task 3 cho `RateLimitMiddleware` cũ dùng; `RateLimitService` cũ bị xóa ở Task 3 |
| `app/Http/Middleware/AuthRateLimit.php` | Alias `auth.throttle:{login\|register}` cho route Laravel |
| `app/Http/Controllers/Auth/{Login,Register,Logout}Controller.php` | Form và submit |
| `app/Http/Requests/Auth/{Login,Register}Request.php` | Validate, render lại form khi fail (Q-P4-8) |
| `resources/views/layouts/main.blade.php`, `resources/views/auth/{login,register,logout}.blade.php` | Chép markup từ `app/Views/layouts/main.php` và `app/Views/auth/*.php` |
| `routes/web.php` | 6 route Identity, nhóm `web` |
| `routes/bridge.php`, `bootstrap/app.php` | Bridge trong nhóm `web` trừ `PreventRequestForgery`; `/health` và fake IPN ngoài session; render `TokenMismatchException` thành 403 |
| `app/Core/AppContext.php` | Giữ API public, bên trong đọc Laravel (`LegacyContextAdapter` của roadmap được hiện thực ngay ở đây) |
| `app/Legacy/LegacyCsrf.php` | Thay `CsrfService` cho code cũ: `fieldName()`, `headerName()`, `validateToken()`, `getOrCreateToken()` |
| `app/Middleware/RoleMiddleware.php` | `authenticate()` qua `Auth`; quyền qua Gate |
| `app/Providers/AuthServiceProvider.php` | Gate từ `config/cinema/permissions.php` |
| `app/Http/LegacyBridge.php` | Lấy `App\Core\Database` từ container (cho test gắn PDO giả) |
| `tests/Support/LegacyHttpDispatch.php` | Trait gửi request cũ qua kernel Laravel |
| Xóa: `app/Core/SessionManager.php`, `app/Services/CsrfService.php`, `app/Services/RateLimitService.php`, `app/Controllers/AuthController.php`, `app/Views/auth/*.php`, `app/Legacy/Models/UserSession.php` (nếu không còn caller), test theo Q-P4-7 | |

---

### Task 0: Precheck và nhánh

**Files:** không đổi file.

- [x] **Step 1:** `git status --short` chỉ có 9 file legacy untracked, cộng `.claude/settings.local.json` nếu global ignore không đọc được; index rỗng; `git rev-parse main` = `3e88066…`.
- [x] **Step 2 (duyệt Git):** `git switch -c feature/laravel-p4-identity main`.
- [x] **Step 3 (duyệt Docker):** verify `cbcancelapiverify20261030a`: `printenv` ra `1/test/cinema_booking_test`; `@@server_uuid` = `ac980b57-…`; Cổng D8 đạt; 37 bảng. Ghi vào HANDOFF.

### Task 1: Nền session, visitor, cookie, tuổi phiên

**Files:**
- Create: `config/auth.php`, `app/Services/VisitorService.php`, `app/Http/Middleware/EnsureVisitor.php`, `app/Http/Middleware/EnforceAuthAbsoluteLifetime.php`, `tests/Feature/Identity/VisitorServiceTest.php`, `tests/Feature/Identity/SessionLifetimeTest.php`
- Modify: `config/session.php` (`secure` bật khi `CINEMA_APP_ENV=production`), `config/cache.php`, `app/Models/User.php`, `bootstrap/app.php` (alias `visitor`, append `EnforceAuthAbsoluteLifetime` vào `web`), `routes/bridge.php` (`/health` và fake IPN khai báo riêng trước fallback, ngoài nhóm `web`)

**Interfaces — Produces:**
- `final class App\Services\VisitorService`:
  - `current(): ?App\Models\UserSession`: lấy `visitor_id` trong session; trả null nếu không có, hàng không tồn tại, `revoked_at` khác null, hoặc `expires_at <= now`.
  - `ensure(): UserSession`: trả `current()`, hoặc tạo hàng mới (`sid_hash = random_bytes(32)`, `user_id = Auth::id()`, `expires_at = now + ttl`) rồi `session()->put('visitor_id', id)`.
  - `touch(UserSession $visitor): void`: kéo `expires_at` = now + ttl (ttl theo `cinema.app.session.ttl_guest_idle_seconds`/`ttl_auth_idle_seconds`).
  - `attachUser(UserSession $visitor, int $userId): void`.
  - `revoke(): void`: đặt `revoked_at = now` cho visitor hiện tại (nếu có), `session()->forget('visitor_id')`.
- Hằng session key: `VisitorService::SESSION_KEY = 'visitor_id'`, `VisitorService::AUTH_STARTED_AT = 'auth_started_at'`.
- Middleware alias `visitor` ⇒ `EnsureVisitor` (gọi `ensure()`).

- [x] **Step 1: Viết test fail.** Hai class kế thừa `ModelTestCase`, khai báo route thử trong `setUp()` qua `Route::middleware(['web'])`:
  - `VisitorServiceTest`: `test_ensure_creates_visitor_once_per_session` (2 request cùng cookie ⇒ cùng id, `sid_hash` dài 32 byte); `test_current_is_null_when_revoked_or_expired` (2 ca); `test_revoke_sets_revoked_at_and_forgets_key`; `test_public_route_without_visitor_middleware_creates_no_visitor` (đếm `user_sessions` trước = sau).
  - `SessionLifetimeTest`: `test_session_cookie_flags` (Review Focus 5; production thì dùng `config(['session.secure' => true])` theo cách `config/session.php` đọc env); `test_auth_absolute_lifetime_logs_out` (Review Focus 4); `test_auth_within_absolute_lifetime_stays_logged_in`; `test_health_route_writes_no_session_row` (đếm `sessions`).
- [x] **Step 2 (duyệt PHPUnit): RED** sau Cổng D8. Dán output.
- [x] **Step 3:** Làm theo Interfaces và Q-P4-2/Q-P4-4/Q-P4-5. Route `/health` và `POST /api/payments/fake/ipn` khai báo trong `routes/bridge.php` **trước** fallback, không qua nhóm `web`.
- [x] **Step 4 (duyệt PHPUnit): GREEN.** `tests/Feature/Identity` xanh; unit, feature và `tests/Integration/Security` không đổi so với baseline (bridge chưa vào `web` ở task này).
- [x] **Step 5 (duyệt Git):** commit `feat(identity): laravel database session, visitor service and lifetime`.

### Task 2: Đăng nhập, đăng ký, đăng xuất trên Laravel

**Files:**
- Create: `app/Http/Controllers/Auth/{LoginController,RegisterController,LogoutController}.php`, `app/Http/Requests/Auth/{LoginRequest,RegisterRequest}.php`, `app/Services/AttemptLimiter.php`, `app/Http/Middleware/AuthRateLimit.php`, `resources/views/layouts/main.blade.php`, `resources/views/auth/{login,register,logout}.blade.php`, `tests/Feature/Auth/{LoginTest,RegisterTest,LogoutTest,AuthRateLimitTest}.php`
- Modify: `app/Services/AuthService.php` (viết lại), `app/Core/AppContext.php` (chỉ bỏ property `auth` và dòng dựng `AuthService`; `AuthController` là caller duy nhất), `routes/web.php`, `routes/legacy.php` (xóa 6 route Identity và `$identityPaths` khỏi hook), `bootstrap/app.php` (render `TokenMismatchException` ⇒ 403); r4: `.env.example`, `public/index.php` (guard `APP_KEY`), `phpunit.xml` (`APP_KEY` test), test guard `APP_KEY` (RED trước)
- Delete: `app/Controllers/AuthController.php`, `app/Views/auth/*.php`, `tests/Unit/Services/AuthServiceTest.php`; chuyển `tests/Integration/Auth/{AuthControllerIntegrationTest,AuthServiceIntegrationTest}.php` sang `tests/Feature/Auth/` (giữ assertion, đổi cách gửi request sang `$this->get/post` của Laravel). **r2:** `tests/Integration/Auth/RateLimitTest.php` giữ nguyên ở Task 2 (vẫn kiểm `RateLimitService` mà route hold còn dùng); `AuthRateLimitTest` viết ca hành vi tương đương cho `AttemptLimiter` kèm bảng ánh xạ; Task 3 xóa `RateLimitTest` cùng `RateLimitService` (Q-P4-7)

**Interfaces:**
- Consumes: `VisitorService` (Task 1).
- Produces:
  - `AuthService::login(string $email, string $password): App\Models\User`. Ném `ValidationException`, `InvalidCredentialsException`, `AccountLockedException`, `AlreadyAuthenticatedException`, `ServiceUnavailableException` (`QueryException` ⇒ 503). Bên trong: kiểm thông tin; `ensure()` visitor; `attachUser`; `Auth::login($user)`; `session()->regenerate()`; `put(AUTH_STARTED_AT, now UTC)`.
  - `AuthService::register(string $email, string $password, string $fullName, ?string $phone): App\Models\User`, quy tắc validate cũ (email hợp lệ, password ≥ 8, full_name 1–150, phone ≤ 20, email lower+trim).
  - `AuthService::logout(): void` theo Global Constraints.
  - `AttemptLimiter::hit(string $action, string $ip, ?int $visitorId, ?string $email): void` (`$action` ∈ `login|register|hold`; visitor null thì key session dùng `session()->getId()`), ném `TooManyRequestsException` (có `retryAfter`) hoặc `ServiceUnavailableException`.
  - Route: `GET|POST /login`, `GET|POST /register`, `GET|POST /logout`. POST `/login` và `/register` qua `auth.throttle:login|register` **sau** CSRF; GET form không cần visitor.

- [x] **Step 1: Viết test fail.**
  - Ca bắt buộc của roadmap: `LoginTest::test_login_keeps_guest_holds_and_bookings` (fixture `seat_holds`/`bookings` có `session_id` = visitor id trước khi đăng nhập ⇒ sau khi đăng nhập visitor id trong session không đổi, `user_sessions.user_id` = user); `LogoutTest::test_logout_revokes_visitor_and_invalidates_session`; `LoginTest::test_post_without_csrf_is_403` (body `CSRF token không hợp lệ.`, Q-P4-3); `LoginTest::test_locked_account_cannot_login` (423); `AuthRateLimitTest::test_login_throttle_by_email_and_ip` (lượt thứ 6 cùng email+IP trong 900 giây ⇒ 429, body và `Retry-After` theo Q-P4-6).
  - Review Focus 1, 2: `LoginTest::test_login_regenerates_session_and_keeps_visitor`, `LogoutTest::test_old_cookie_after_logout_is_guest_and_gets_new_visitor`.
  - Ca port: toàn bộ ca của 2 file được chuyển (`AuthControllerIntegrationTest`, `AuthServiceIntegrationTest`), cùng tên, cùng assertion về mã trạng thái, body và redirect. Ca nào kiểm nội bộ `user_sessions.payload`/`sid_hash` thì thay bằng assertion tương đương trên session Laravel và visitor. Ghi bảng ánh xạ ca cũ → ca mới vào báo cáo.
- [x] **Step 2 (duyệt PHPUnit): RED.**
- [x] **Step 3:** Làm theo Interfaces, Q-P4-3/Q-P4-6/Q-P4-8. Blade chép đúng markup của view cũ; in dữ liệu bằng `{{ }}`.
- [x] **Step 4 (duyệt PHPUnit): GREEN.** `tests/Feature/Auth` + `tests/Feature/Identity` xanh; unit và feature xanh. Integration: chạy cả suite, ghi số. Ca đỏ chỉ được là những ca thuộc Q-P4-10; ghi danh sách chính xác (file::ca), Task 3 xử lý.
- [x] **Step 5 (duyệt Git):** commit `feat(auth): laravel login register logout with visitor session`.

### Task 3: Route cũ chạy trên session Laravel

**Files:**
- Create: `app/Legacy/LegacyCsrf.php`, `tests/Support/LegacyHttpDispatch.php`, `tests/Feature/Identity/LegacyAuthBridgeTest.php`
- Modify: `app/Core/AppContext.php`, `app/Middleware/RoleMiddleware.php` (`authenticate()`), `app/Middleware/RateLimitMiddleware.php` (gọi `AttemptLimiter`, giữ chữ ký `handle()`), `app/Http/LegacyBridge.php`, `routes/bridge.php`, `bootstrap/app.php`; 29 file test của Q-P4-1 (trừ các file đã chuyển ở Task 2); `tests/Support/front_controller_runner.php` nếu cần
- Move: `tests/Integration/Auth/{AuthNavigationTest,StaffRouteGuardTest}.php` → `tests/Feature/Auth/`
- Delete: `app/Core/SessionManager.php`, `app/Services/CsrfService.php`, `app/Services/RateLimitService.php`, `app/Legacy/Models/UserSession.php` (nếu hết caller), test theo Q-P4-7

**Interfaces:**
- `AppContext` giữ chữ ký public hiện có. Ngữ nghĩa mới:
  - `loadSession(Request)`: `array{id:int, user_id:?int}|null` từ `VisitorService::current()` + `Auth::id()`. `refreshSession()`: `VisitorService::touch()`, trả false nếu visitor không còn hợp lệ. `currentSessionRow()`: như `loadSession`. `createGuestSession(Request)`: `VisitorService::ensure()`, trả `['id' => …]`.
  - `emitSessionCookie()`, `emitClearedSessionCookie()`, `attachSessionCookie()`: không còn tác dụng (Laravel tự phát cookie); giữ để controller cũ không phải sửa. `csrf`: `LegacyCsrf`. `rateLimit`: `RateLimitMiddleware` bọc `RateLimitService` mới.
  - `LegacyCsrf`: `fieldName() = '_token'`, `headerName() = 'X-CSRF-Token'`, `validateToken(int $visitorId, ?string $token): bool` (`hash_equals(session()->token(), $token)`), `getOrCreateToken(int $visitorId): string` (`session()->token()`).
- `LegacyBridge::handle()` lấy `App\Core\Database` qua `app(App\Core\Database::class)`; mặc định bind `new Database()`.
- Trait `LegacyHttpDispatch`:
  - `dispatchLegacy(App\Core\Request $request, ?PDO $pdo = null): App\Core\Response`. Mỗi lần gọi dựng app mới từ `bootstrap/app.php`. Nếu có `$pdo` thì bind `Database(null, $pdo)` **và** `DB::connection('mysql')->setPdo($pdo)`. Chuyển request cũ (method, path, query, post, server, cookie, raw body) sang `Illuminate\Http\Request`; đổi response về `App\Core\Response`, giữ header `Set-Cookie` có `cinema_session=…`.
  - `visitorIdFromCookie(string $cookie): ?int` và `forgetSessionCookie(string $cookie): void` (xóa hàng `sessions` tương ứng), dùng cho dọn dữ liệu thay `trackSessionBySecret()`.
  - `loginCookie(int $userId): array{cookie:string, token:string, visitorId:int}` thay cho fixture tạo phiên auth bằng `SessionManager`.

- [x] **Step 1: Viết test fail.** `LegacyAuthBridgeTest` (kế thừa Laravel `TestCase`, không transaction, dọn theo id): `test_legacy_routes_see_laravel_auth_user` (đăng nhập qua `POST /login` Laravel ⇒ `GET /account/bookings` 200 và nav hiện "đăng xuất"); `test_hold_created_as_guest_belongs_to_user_after_login`; `test_legacy_post_without_token_is_403_invalid_csrf`; `test_locked_after_login_is_unauthenticated_on_next_request` (Review Focus 3).
- [x] **Step 2 (duyệt PHPUnit): RED.**
- [x] **Step 3:** Làm adapter, bridge trong `web` (bỏ `PreventRequestForgery`), trait. Đổi 29 file: chỉ đổi thân `dispatch()`, các helper tạo phiên/đăng nhập, khóa field `_csrf_token` → `_token` trong input, và cách dọn dữ liệu. Ca dùng PDO giả: được đổi **mẫu SQL kích hoạt lỗi** cho khớp SQL của Eloquent, không đổi assertion. Ca nào không thể giữ assertion thì dừng, báo người dùng kèm lý do.
- [x] **Step 4 (duyệt PHPUnit): GREEN.** Unit, feature, integration đầy đủ; jsdom 9/9. Ghi số mới: baseline cũ trừ số ca bị xóa theo Q-P4-7, cộng ca mới. Đối chiếu từng file trong 29 file: số ca trước = sau. Số dòng 37 bảng trước = sau.
- [x] **Step 5:** `grep -rn "SessionManager\|CsrfService\|cinema_session'\s*=>\s*\$secret" app routes tests` không còn tham chiếu code đã xóa.
- [x] **Step 6 (duyệt Git):** commit `feat(identity): legacy routes on laravel session and csrf`.

### Task 4: RBAC qua Gate

**Files:**
- Create: `app/Providers/AuthServiceProvider.php` (đăng ký trong `bootstrap/providers.php`)
- Modify: `app/Middleware/RoleMiddleware.php` (`hasRoutePermission()`)
- Move: `tests/Integration/Auth/PermissionMatrixTest.php` → `tests/Feature/Auth/`

**Interfaces:**
- Mỗi permission trong `config('cinema.permissions.permissions')` là một Gate cùng tên (`catalog.manage`, …). Gate trả true khi một role code của user (`$user->roles()->pluck('code')`, không cache) có permission đó. Config sai ⇒ `App\Core\Permissions` ném lỗi khi boot, như cũ.
- `RoleMiddleware` dùng `Gate::forUser($user)->allows($permission)`; logic path/method (405 + `Allow` cho người có quyền với path) giữ nguyên. Middleware `can:catalog.manage` dùng được cho route Laravel ở P6.

- [x] **Step 1: Viết test fail:** `PermissionMatrixTest` giữ 9 ca; thêm `test_gate_denies_unknown_role_and_revoked_role_next_request`.
- [x] **Step 2 (duyệt PHPUnit): RED.**
- [x] **Step 3:** Làm theo Interfaces.
- [x] **Step 4 (duyệt PHPUnit): GREEN.** `tests/Feature/Auth`, `tests/Integration/Admin`, `tests/Integration/Checkin` xanh; `tests/Unit/Core/PermissionsTest.php` không đổi.
- [x] **Step 5 (duyệt Git):** commit `feat(auth): gate based rbac from permission matrix`.

### Task 5: Regression, smoke, docs, review

- [x] **Step 1 (duyệt PHPUnit):** trên verify dùng chung, sau Cổng D8: unit, feature, integration, jsdom. Ghi số; số dòng 37 bảng trước = sau.
- [x] **Step 1b (duyệt Docker + PHPUnit):** destructive trên disposable mới, quy trình như P3 Task 4 Step 1b (project `cbp4disposable<ngày>`). Kỳ vọng `OK (17 tests, 2388 assertions)`.
- [x] **Step 2 (duyệt Docker):** smoke qua Apache trên stack dev (`localhost:8080`): guest giữ ghế → đăng ký → đăng nhập ⇒ hold vẫn còn; `/account/bookings` 200; đăng xuất ⇒ `/account/bookings` redirect `/login`; admin vào `/admin/showtimes`. Ghi kết quả từng bước.
- [x] **Step 3:** `graphify update .`; cập nhật plan (tick), roadmap P4, TASKS 14.4, HANDOFF (baseline mới cho P5).
- [x] **Step 4 (duyệt Git):** commit `docs: record P4 identity`.
- [x] **Step 5:** Codex review toàn nhánh `3e88066..HEAD` (read-only, phiên không phải writer).

**Kết quả T5 (26/11):** baseline ở HANDOFF. Step 5 do hai phiên Claude (account 2) review thay Codex theo thiết lập của ngày; finding A-01…A-04, B-02…B-06 sửa ở `fd9a8d6`. Smoke cần thêm một suất chiếu thử (người dùng duyệt), đã xóa sau smoke.

## Rủi ro đã ghi nhận

- Deploy P4 làm mất hiệu lực mọi cookie `cinema_session` cũ (khác định dạng): mọi người phải đăng nhập lại; hold đang mở của guest không còn ai giữ cho tới khi hết hạn.
- Bảng `sessions` có thêm một hàng cho mỗi trình duyệt chưa có cookie truy cập qua nhóm `web` (Q-P4-5). Lottery mặc định dọn hàng hết hạn.
- Trait `LegacyHttpDispatch` dựng app mới cho mỗi request: test integration chậm hơn. Nếu chậm quá 30%, ghi số và cân nhắc dùng lại app trong một test (cần duyệt riêng).
- Ca dùng PDO giả phải đổi mẫu SQL kích hoạt lỗi. Reviewer cần kiểm mẫu mới vẫn chặn đúng câu SQL mà ca cũ nhắm tới.
- `EnforceAuthAbsoluteLifetime` dựa vào `auth_started_at` trong session. Phiên đăng nhập không có key này (không thể có sau P4) bị coi là quá hạn ⇒ đăng xuất (fail-closed như `SessionManager` cũ).
