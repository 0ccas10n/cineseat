# Đăng nhập bằng Google — Implementation Plan

> **Cho agent thực thi:** làm từng task theo thứ tự, mỗi task red → green. Bước dùng checkbox (`- [ ]`). Docker exec, migrate, PHPUnit và mọi Git mutation cần duyệt theo `AGENTS.md` mục 6.2. **Người dùng đã duyệt D1–D7 ngày 07/12/2026 (Q21).**

**Goal:** Khách bấm "Đăng nhập với Google" ở `/login` hoặc `/register`, chọn tài khoản Google, quay về site đã đăng nhập với vai trò `customer`; lần đầu thì tự tạo tài khoản.

**Architecture:** OAuth 2.0 Authorization Code + PKCE, tự gọi hai endpoint của Google bằng Laravel HTTP client đã có (`Illuminate\Http\Client\Factory`, như `PayosGateway`), không thêm package. `GoogleOAuthClient` dựng URL ủy quyền và đổi `code` lấy danh tính (endpoint `userinfo`). `AuthService::loginWithGoogle()` tìm hoặc tạo user rồi mở phiên bằng đúng đoạn code mà `login()` đang dùng, sau khi tách đoạn đó ra hàm riêng. Khi chưa cấu hình client ID/secret, nút ẩn và hai route trả 404, nên stack verify hiện tại không đổi.

**Tech Stack:** Laravel 13, MySQL 8.4, Blade, PHPUnit 10.5, Google OAuth 2.0 / OpenID Connect.

**Spec:** trao đổi với người dùng ngày 07/12/2026 ("project này có thể làm tính năng sign in with google…" → "Lập plan Google login"). Thay đổi phạm vi Q1 (OAuth đang ở bước 14 "ngoài phạm vi") — Task 0 ghi quyết định Q21 vào `docs/requirements.md`.

## Quyết định cần người dùng duyệt

| # | Quyết định đề xuất | Phương án khác |
|---|---|---|
| D1 | **Không thêm dependency.** Tự làm luồng code + PKCE bằng Laravel HTTP client (~1 class). Lấy danh tính từ `https://openidconnect.googleapis.com/v1/userinfo` bằng access token vừa nhận qua TLS, nên không phải tự kiểm chữ ký JWT. | `laravel/socialite` (MIT): ít code tự viết hơn, nhưng thêm package, notice và một lớp trừu tượng chỉ dùng cho một provider |
| D2 | **Email đã có tài khoản mật khẩu ⇒ không tự liên kết.** Báo "Email này đã đăng ký bằng mật khẩu. Hãy đăng nhập bằng mật khẩu." Lý do: đăng ký hiện không xác minh email, nên tự liên kết sẽ mở đường chiếm tài khoản trước (kẻ xấu đăng ký trước bằng email của nạn nhân, giữ mật khẩu sau khi nạn nhân dùng Google). | Tự liên kết khi Google báo `email_verified`, đồng thời vô hiệu mật khẩu cũ và thu hồi phiên khác (phức tạp hơn, người dùng thật có thể bất ngờ mất mật khẩu) |
| D3 | Chỉ chấp nhận `email_verified === true` từ Google. Tài khoản tạo mới có `email_verified_at = now`, `password_hash = NULL`, vai trò `customer`. | — |
| D4 | Admin/staff **không** đăng nhập bằng Google: tài khoản tạo qua Google chỉ có vai trò `customer`; tài khoản admin/staff có mật khẩu nên rơi vào D2. | — |
| D5 | Tài khoản Google (`password_hash` NULL) đăng nhập bằng form mật khẩu ⇒ "Email hoặc mật khẩu không đúng." như mọi lần sai, không lộ thông tin tài khoản dùng Google. Chưa làm "đặt mật khẩu" cho tài khoản Google. | Thêm trang đặt mật khẩu trong `/account` (task riêng) |
| D6 | Biến môi trường `CINEMA_GOOGLE_CLIENT_ID`, `CINEMA_GOOGLE_CLIENT_SECRET`; redirect URI dựng từ `CINEMA_APP_URL` + `/auth/google/callback` (dev: `http://localhost:8080/auth/google/callback`). Người dùng tự tạo OAuth client "Web application" trong Google Cloud Console; secret chỉ nằm trong `.env`, không gửi qua chat. | — |
| D7 | Callback dùng bucket giới hạn `login` hiện có (`auth.throttle:login`). | Bucket riêng `google` |

## Global Constraints

- Endpoint cố định: ủy quyền `https://accounts.google.com/o/oauth2/v2/auth`, token `https://oauth2.googleapis.com/token`, danh tính `https://openidconnect.googleapis.com/v1/userinfo`. Scope `openid email profile`, `prompt=select_account`, `code_challenge_method=S256`.
- `state` và `code_verifier`: mỗi giá trị 32 byte ngẫu nhiên (`random_bytes`), mã hóa base64url; lưu trong session dưới khóa `google_oauth` và dùng đúng một lần (lấy rồi xóa ngay, kể cả khi lỗi). So `state` bằng `hash_equals`.
- HTTP ra Google: timeout 10 giây, không retry. Lỗi mạng hoặc HTTP khác 2xx ⇒ `GoogleOAuthException`, không ghi token/code vào log.
- Định danh lưu là `sub` của Google (chuỗi ≤ 255), không phải email. Email lưu chữ thường, đã trim, ≤ 254 ký tự; `full_name` = `name` trim, cắt 150 ký tự; trống ⇒ phần trước `@` của email.
- Route mới phải khai trong `App\Http\Routing\AllowedMethods` (`/auth/google` và `/auth/google/callback`: `['GET']`).
- Không sửa file `.up.sql`, không sinh lại `database/schema/mysql-schema.sql`; schema chỉ đổi bằng migration Laravel mới.
- CSP không đổi: khởi động là link `<a>` GET rồi server trả 302 sang Google, nên `form-action 'self'` không chặn.
- Chuỗi giao diện qua `__()`, thêm bản tiếng Anh vào file dịch hiện có.

## Review Focus

1. Người dùng bấm "Hủy" ở màn Google (`?error=access_denied`) ⇒ về `/login` với thông báo "Bạn đã hủy đăng nhập bằng Google.", không 500. Test: Task 4 `test_callback_with_error_returns_to_login_with_message`.
2. Mở lại link callback cũ, hoặc callback không có/sai `state` (CSRF đăng nhập) ⇒ về `/login` với "Phiên đăng nhập Google đã hết hạn, hãy thử lại.", không gọi Google. Test: Task 4 `test_callback_with_missing_or_wrong_state_is_rejected_without_http_call`.
3. Hai tab cùng tạo tài khoản cho một Google `sub` ⇒ một user duy nhất, tab sau đăng nhập vào user đó. Test: Task 3 `test_unique_violation_on_create_falls_back_to_existing_user`.
4. Tài khoản Google bị khóa (`status = locked`) ⇒ "Tài khoản đã bị khoá.", phiên guest giữ nguyên. Test: Task 3 `test_locked_google_user_cannot_sign_in`.
5. Khách đang giữ ghế/đơn guest rồi đăng nhập bằng Google ⇒ đơn vẫn của họ (visitor gắn `user_id` như login thường). Test: Task 3 `test_google_login_attaches_current_visitor`.

---

### Task 0: Ghi quyết định phạm vi

**Files:**
- Modify: `docs/requirements.md` (thêm dòng Q21 sau Q20; sửa câu "Bước 14 (… OAuth …)" của Q1 bằng chú thích "*(Q21: OAuth Google vào phạm vi)*")

- [ ] **Step 1:** Ghi Q21 gồm D1–D7 đã duyệt, phương án bỏ qua, và "Ngoài phạm vi: liên kết tài khoản mật khẩu với Google, đặt mật khẩu cho tài khoản Google, đăng nhập Google cho admin/staff".
- [ ] **Step 2:** Chờ duyệt commit `docs(requirements): bring Google sign-in into scope (Q21)`.

### Task 1: Migration — cột `google_sub`, mật khẩu được trống

**Files:**
- Create: `database/migrations/2026_12_07_000008_add_google_sign_in_to_users.php`
- Modify: `app/Models/User.php` (`google_sub` vào `$fillable` nếu model dùng fillable; vào `$hidden`)
- Test: `tests/Integration/Database/GoogleSignInColumnsTest.php`

**Interfaces:**
- Produces: `users.google_sub VARCHAR(255) NULL` sau `password_hash`, unique key tên `uq_users_google_sub`; `users.password_hash` đổi thành `NULL`-able. `down()` từ chối (ném `RuntimeException`) nếu còn hàng `password_hash IS NULL`, ngược lại xóa cột/key và trả `NOT NULL`.

- [ ] **Step 1: Test fail** — `test_users_has_unique_nullable_google_sub_and_nullable_password`: đọc `information_schema.COLUMNS`/`STATISTICS`, assert `google_sub` nullable, dài 255, có index unique `uq_users_google_sub`; `password_hash.IS_NULLABLE = 'YES'`.
- [ ] **Step 2:** Chạy, thấy fail (lệnh targeted trong `.agents/skills/run-tests/SKILL.md`).
- [ ] **Step 3:** Viết migration theo mẫu `2026_12_05_000006_add_english_movie_metadata.php`.
- [ ] **Step 4:** Migrate stack verify, chạy lại → pass. Dev stack chỉ migrate khi người dùng duyệt.
- [ ] **Step 5:** Chờ duyệt commit `feat(auth): add google_sub to users and allow password-less accounts`.

### Task 2: `GoogleOAuthClient` và cấu hình

**Files:**
- Create: `config/cinema/google.php`
- Create: `app/Services/Auth/GoogleOAuthClient.php`, `app/Services/Auth/GoogleIdentity.php`, `app/Services/Auth/GoogleOAuthException.php`
- Modify: `compose.yaml`, `compose.verify.yaml` (truyền hai biến `CINEMA_GOOGLE_*` cho `app` theo mẫu `CINEMA_TMDB_READ_TOKEN: ${…:-}`), `.env.example` (hai dòng trống + comment)
- Create: `tests/Support/GoogleOAuthFake.php` (theo mẫu `tests/Support/TmdbFake.php`: `$http->fake(...)` trả token/userinfo cấu hình được, đếm request, `failStatus`)
- Test: `tests/Unit/Auth/GoogleOAuthClientTest.php`

**Interfaces:**
- Produces:
  - `config('cinema.google')` = `['client_id' => string, 'client_secret' => string, 'redirect_uri' => string]`; `redirect_uri` = `rtrim(CINEMA_APP_URL, '/') . '/auth/google/callback'`.
  - `final readonly class GoogleIdentity { public function __construct(public string $sub, public string $email, public bool $emailVerified, public string $name) }`
  - `GoogleOAuthClient::__construct(Factory $http, array $config)`; `isConfigured(): bool` (id và secret khác rỗng); `authorizationUrl(string $state, string $codeVerifier): string`; `fetchIdentity(string $code, string $codeVerifier): GoogleIdentity`, ném `GoogleOAuthException`.
  - `GoogleOAuthException extends \RuntimeException` (không phải `AuthException`; controller tự xử lý).
  - Đăng ký singleton trong `AppServiceProvider` cạnh chỗ đang nối `HttpFactory`.

- [ ] **Step 1: Test fail**
  - `test_authorization_url_has_pkce_state_and_scope`: parse query, assert `response_type=code`, `scope=openid email profile`, `state` đúng, `code_challenge = base64url(sha256(verifier))` không padding, `code_challenge_method=S256`, `prompt=select_account`, `redirect_uri` đúng config.
  - `test_fetch_identity_exchanges_code_then_reads_userinfo`: fake token `{"access_token":"at"}` và userinfo `{"sub":"123","email":"A@Gmail.com","email_verified":true,"name":"An"}` → `GoogleIdentity('123','a@gmail.com',true,'An')`; request token là form POST có `code`, `code_verifier`, `client_secret`, `grant_type=authorization_code`; request userinfo có header `Authorization: Bearer at`.
  - `test_fetch_identity_throws_on_http_error_or_missing_fields`: data provider — token 400; token thiếu `access_token`; userinfo 500; userinfo thiếu `sub` hoặc `email` → `GoogleOAuthException`.
  - `test_email_verified_only_when_boolean_true`: `email_verified` là `"true"`, `1`, thiếu → `emailVerified = false` (không ném).
  - `test_is_configured_false_when_secret_blank`.
- [ ] **Step 2:** Chạy, thấy fail.
- [ ] **Step 3:** Viết code; timeout 10 s; thông điệp exception không chứa code/token.
- [ ] **Step 4:** Chạy → pass.
- [ ] **Step 5:** Chờ duyệt commit `feat(auth): add Google OAuth client with PKCE`.

### Task 3: `AuthService::loginWithGoogle()` và chặn mật khẩu NULL

**Files:**
- Modify: `app/Services/AuthService.php`
- Create: `app/Services/Auth/GoogleEmailTakenException.php` (`extends AuthException`, `statusCode() = 409`)
- Test: `tests/Feature/Auth/GoogleLoginServiceTest.php` (kế thừa `AuthTestCase`), thêm 1 ca vào `tests/Feature/Auth/LoginTest.php`

**Interfaces:**
- Consumes: `GoogleIdentity` (Task 2).
- Produces: `AuthService::loginWithGoogle(GoogleIdentity $identity): User`. Ném `AlreadyAuthenticatedException`, `ValidationException('email', …)` khi `!emailVerified`, `GoogleEmailTakenException`, `AccountLockedException`, `ServiceUnavailableException`.
- Tách khối "attachUser → Auth::login → regenerate → AUTH_STARTED_AT, bù trừ khi PDOException" trong `login()` thành `private function startSession(User $user): void`; `login()` gọi lại hàm này, hành vi không đổi.

Thứ tự: tìm theo `google_sub` → không có thì kiểm email đã tồn tại ⇒ `GoogleEmailTakenException` → không có thì tạo user + gắn role `customer` trong `DB::transaction` (như `register()`); `UniqueConstraintViolationException` trên `uq_users_google_sub` ⇒ đọc lại theo `google_sub`, trên `uq_users_email` ⇒ `GoogleEmailTakenException` → kiểm `status` → `startSession()`.

- [ ] **Step 1: Test fail**
  - `test_first_google_login_creates_verified_customer_without_password`: assert user mới có `google_sub='g-1'`, `password_hash` NULL, `email_verified_at` khác NULL, đúng một role `customer`, `Auth::id()` là user đó.
  - `test_second_google_login_reuses_user_even_if_google_email_changed`: user có `google_sub='g-1'`, email cũ; identity cùng `sub`, email khác → cùng `id`, không tạo user mới, email trong DB không đổi.
  - `test_google_login_with_email_of_password_account_is_refused`: → `GoogleEmailTakenException`, user cũ không có `google_sub`, `Auth::check()` false.
  - `test_unverified_google_email_is_refused` → `ValidationException`, không tạo user.
  - `test_locked_google_user_cannot_sign_in` → `AccountLockedException`, visitor không gắn `user_id`.
  - `test_unique_violation_on_create_falls_back_to_existing_user`: chèn sẵn user `google_sub='g-1'` sau bước tìm (giả lập bằng listener `creating` của model) → trả user đã có, tổng số user = 1.
  - `test_google_login_attaches_current_visitor`: tạo visitor guest trước → sau login `user_sessions.user_id` = user mới.
  - `LoginTest::test_password_login_to_google_only_account_is_invalid_credentials`: user `password_hash` NULL → `InvalidCredentialsException`, không lỗi PHP.
- [ ] **Step 2:** Chạy, thấy fail.
- [ ] **Step 3:** Viết code. Trong `login()`, `password_hash === null` thì chạy `Hash::check` với `DUMMY_PASSWORD_HASH` rồi ném `InvalidCredentialsException` (giữ thời gian phản hồi như email lạ).
- [ ] **Step 4:** Chạy file mới + `tests/Feature/Auth` → pass (bảo đảm refactor `startSession()` không đổi hành vi login).
- [ ] **Step 5:** Chờ duyệt commit `feat(auth): sign in or create customer from a Google identity`.

### Task 4: Route, controller, nút giao diện

**Files:**
- Create: `app/Http/Controllers/Auth/GoogleLoginController.php`
- Modify: `routes/web.php`, `app/Http/Routing/AllowedMethods.php`, `resources/views/auth/login.blade.php`, `resources/views/auth/register.blade.php`, file dịch tiếng Anh hiện có
- Test: `tests/Feature/Auth/GoogleLoginControllerTest.php`

**Interfaces:**
- Consumes: `GoogleOAuthClient` (Task 2), `AuthService::loginWithGoogle()` (Task 3), `LoginController::safeReturnPath()` và `homeFor()` (đổi `homeFor` sang `public static`).
- Produces: `GET /auth/google` → `redirect()` (tên route `identity.google.redirect`); `GET /auth/google/callback` → `callback()` (tên `identity.google.callback`, middleware `auth.throttle:login`).

Hành vi:
- Chưa cấu hình (`!isConfigured()`) ⇒ cả hai trả `abort(404)`; view chỉ hiện nút khi đã cấu hình.
- `redirect`: đã đăng nhập ⇒ về `/`. Ngược lại sinh `state`, `code_verifier`, lưu session `google_oauth = [state, verifier, return_to]` (`return_to` qua `safeReturnPath($request->query('return_to'))`), trả 302 tới `authorizationUrl()`.
- `callback`: `session()->pull('google_oauth')`; có `error` ⇒ về `/login` kèm flash `google_error`; thiếu/sai `state` hoặc thiếu `code` ⇒ về `/login` kèm thông báo hết hạn; `GoogleOAuthException` ⇒ `report()` rồi về `/login` "Không kết nối được Google, hãy thử lại."; `GoogleEmailTakenException` / `AccountLockedException` / `ValidationException` ⇒ về `/login` với thông báo tương ứng (giữ `old('email')` = email Google ở trường hợp email đã có tài khoản). Thành công ⇒ `return_to` hoặc `homeFor($user)`.
- Nút: link `<a class="btn btn-outline-light w-100" href="/auth/google?return_to=…">` có biểu tượng `bi-google`, chữ `{{ __('Đăng nhập với Google') }}`, đặt dưới form, ngăn cách bằng dòng "hoặc". Login và register dùng chung một partial `resources/views/auth/_google-button.blade.php`. View `auth.login` hiện flash `google_error` trong khối lỗi đang có.

- [ ] **Step 1: Test fail** (dùng `GoogleOAuthFake`, config có id/secret)
  - `test_redirect_stores_state_and_sends_user_to_google`: 302, `Location` bắt đầu bằng endpoint ủy quyền, `state` trong URL bằng session.
  - `test_routes_are_404_and_button_hidden_when_not_configured`.
  - `test_callback_success_logs_in_and_returns_to_safe_path`: `return_to=/movies?id=3` → 302 về `/movies?id=3`, `Auth::check()`; `return_to=//evil.com` → về `/`.
  - `test_callback_with_error_returns_to_login_with_message` (Review Focus 1).
  - `test_callback_with_missing_or_wrong_state_is_rejected_without_http_call` (Review Focus 2): fake đếm 0 request; gọi callback lần hai với cùng `state` cũng bị từ chối.
  - `test_callback_when_google_fails_shows_retry_message`: `failStatus = 500`.
  - `test_callback_email_taken_shows_password_hint`.
  - `test_allowed_methods_lists_google_routes`: test so bảng `AllowedMethods` với router hiện có vẫn xanh; `POST /auth/google` → 405 có `Allow: GET`.
- [ ] **Step 2:** Chạy, thấy fail.
- [ ] **Step 3:** Viết code.
- [ ] **Step 4:** Chạy file mới + `tests/Feature/Auth` + test routing của `AllowedMethods` → pass.
- [ ] **Step 5:** Chờ duyệt commit `feat(auth): add Sign in with Google button and callback`.

### Task 5: Hướng dẫn cấu hình, smoke thật, bàn giao

**Files:**
- Modify: `README.md` (mục cấu hình: tạo OAuth client "Web application", Authorized redirect URI `http://localhost:8080/auth/google/callback`, điền hai biến `.env`, `compose up` lại service `app` theo `--no-deps`), `TASKS.md`, `HANDOFF.md`

- [ ] **Step 1:** Viết README.
- [ ] **Step 2:** Chạy toàn bộ suite PHPUnit trên stack verify; dán số test/assertion thật.
- [ ] **Step 3:** Smoke dev **chỉ khi người dùng đã điền credential**: mở `/login` → bấm nút → chọn tài khoản Google → về trang chủ đã đăng nhập; đăng xuất → đăng nhập lần hai không tạo user mới; bấm "Hủy" ở Google → thấy thông báo. Thiếu credential ⇒ ghi rõ "chưa RUN Google thật".
- [ ] **Step 4:** Cập nhật `TASKS.md`, `HANDOFF.md`; chờ duyệt commit `docs: document Google sign-in setup`.

## Ngoài phạm vi (nêu tên, không làm)

Liên kết/huỷ liên kết Google trong trang tài khoản; đặt mật khẩu cho tài khoản Google; đăng nhập Google cho admin/staff; One Tap / nút GIS JavaScript; provider khác (Facebook, Apple).
