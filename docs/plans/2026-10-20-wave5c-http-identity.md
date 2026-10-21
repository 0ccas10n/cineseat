# HTTP Identity — Implementation Plan (r3)

> **Trạng thái: ĐÃ TRIỂN KHAI. Chưa stage/commit/push.**
> r2 — 21/10/2026. Sửa sau khi người dùng chốt Q1–Q6 và 4 nhóm yêu cầu sửa plan.
> r3 — 21/10/2026. Ghi kết quả thực thi + 3 điều chỉnh so với r2.
>
> Đối chiếu: `docs/plans/2026-10-19-wave5-identity-auth-foundation.md` (Task 5 + Task 4),
> `docs/plans/2026-10-20-wave5b-rate-limit.md` (mục 8), `HANDOFF.md`.
>
> **Ràng buộc tiếp tục từ wave5b:** Task 4.6 chưa hoàn thành. Giữ nguyên 4 file bảo toàn
> (`docs/plans/2026-10-18-wave1-seed.md`, `docs/plans/2026-10-19-wave4-payments-tickets-operations.md`,
> `docs/plans/2026-10-19-wave5-identity-auth-foundation.md`, `scripts/create_phase2.php`).
> Không stage/commit/push. Không tác động DB dev (`cinema_booking`). Không sửa migration đã apply.
> DDL snapshot / `active_session_id` generated+UQ còn hoãn. Không in bí mật.

---

## 0. Quyết định đã chốt trong r2

| # | Quyết định | Ảnh hưởng plan |
|---|---|---|
| D1 | **Không** tạo `AuthMiddleware`/`RoleMiddleware` ở batch này | Mục 1.2 |
| D2 | CSRF → rate limit → AuthService, qua `Router::before`, khớp **method + path** | Mục 3 |
| D3 | **Không** lưu return target; redirect cố định | Mục 6.2 |
| D4 | Session cookie; dùng `SessionManager::buildCookieStringForEnv()` + `isProduction()` sẵn có | Mục 6.1 |
| D5 | Layout **không** tự query user | Mục 7.1 |
| D6 | Giữ nguyên `InvalidCredentialsException` = **422** và toàn bộ `statusCode()` Batch B | Mục 5 |
| D7 | **Không** tạo `ExceptionMapper` — `$e->statusCode()` đã đủ | Mục 5 |

D6/D7 làm plan r1 lỗi thời ở mục 4.2 và 5.1 (r1 đề xuất file `ExceptionMapper.php` và status 401
cho sai credentials). r2 sửa theo code thật.

---

## 1. Phạm vi

### 1.1 Trong phạm vi

1. `AppContext` — dependency dùng chung 1 instance/request, **tách load session khỏi create guest**.
2. Session idle refresh — gọi `SessionManager::refreshActive()` có sẵn (mục 2.2).
3. `Router::before` chain: CSRF → rate limit (method + path).
4. `AuthController` 5 action + 2 view Bootstrap + link logout trong layout.
5. Gắn `Set-Cookie` **một lần** ở entrypoint, có thể chịu clear-cookie của logout.

### 1.2 KHÔNG trong phạm vi

| # | Không làm | Lý do |
|---|---|---|
| 1 | `AuthMiddleware` / `RoleMiddleware` (D1) | Không route nào cần bảo vệ. Tạo sớm = code chết. |
| 2 | Sửa `AuthService` / `CsrfService` / `RateLimitService` / `SessionManager` / `UserSession` | Đã implement + test. Batch này chỉ **gọi**, không sửa. Lỗi phát hiện → task riêng + regression. |
| 3 | `password_reset`, `email_verify`, `forgot_password` | Chưa có schema/service. |
| 4 | Rate limit cho `logout` | Chỉ `login`/`register` đã chốt. |
| 5 | Reset rate limit sau login thành công | wave5b đã quyết **không** reset. |
| 6 | Sửa `config/app.php` (thêm `cookie_secure`) | **Không cần** — `SessionManager::isProduction()` đã lo (r1 sai ở đây). |
| 7 | Session DB access / `Set-Cookie` cho `/` và `/health` | Giữ nguyên hành vi hiện tại (mục 2.4). |
| 8 | API/JSON cho auth | MVP là form HTML. |

---

## 2. Session — load vs create, idle refresh, cookie

### 2.1 `AppContext` — `app/Core/AppContext.php`

Hai hàm **tách bạch**, không gộp thành một `ensureSession` tạo guest vô điều kiện:

| Hàm | Việc | Tác động DB |
|---|---|---|
| `loadSession(Request): ?array` | Đọc cookie → `lookup(sha256(secret))`. `null` = không có / không resolve. Ném `PDOException` ra ngoài. | 1 SELECT (nếu có cookie) |
| `createGuestSession(Request): array` | `createSession(null, $request)` → set cờ phát cookie. | 1 INSERT |

`AppContext` giữ **một** khe chứa cookie duy nhất để gắn header ở mục 6.1.

### 2.2 Idle refresh — dùng API có sẵn, KHÔNG sửa

`refreshActive()` **đã tồn tại và đã test** ở Batch A. Chưa có production caller nào — batch này
chỉ nối dây:

```258:288:app/Core/SessionManager.php
    public function refreshActive(int $sessionId, string $expectedSidHash, bool $isAuth): bool
    {
        $absoluteDeadline = null;
        if ($isAuth) {
            $row = $this->userSessionModel()->findByIdAndSidHash(
                $sessionId,
                $expectedSidHash
            );
            if ($row === null) {
                return false;
            }
            $marker = $this->getAuthStartedAtFromPayload($row['payload']);
            if (!$this->isAbsoluteValid($marker)) {
                return false;
            }
```

Hợp đồng đã chốt, **không sửa**:

| Điều | Cam kết | Bằng chứng trong code |
|---|---|---|
| Idle 24h | `expires_at = now + ttl_auth_idle_seconds`, tính từ **lần refresh gần nhất**, không phải từ lúc login | `UserSession::refreshActive()` dòng 279–282, 285 |
| Absolute 7d | `auth_started_at + 7d`, **refresh KHÔNG gia hạn** | `refreshActive` không ghi `payload`; chỉ `SET expires_at, updated_at` |
| Không hồi sinh session chết | WHERE có `revoked_at IS NULL AND expires_at > now` | `UserSession::refreshActive()` |
| Không bỏ CAS | WHERE có `sid_hash = expectedSidHash`; caller **phải** truyền sid_hash, không chỉ id | `findByIdAndSidHash()` chỉ trả row khi hash khớp |
| Absolute hết → từ chối | Pre-check `isAbsoluteValid()` trước, **và** truyền `$absoluteDeadline` xuống model thêm `AND ? > UTC_TIMESTAMP(6)` đóng race window | hai lớp, không chỉ một lớp |

**Không đổi `ttl_guest_idle_seconds` / `ttl_auth_idle_seconds` / `ttl_auth_absolute_seconds`.**

### 2.3 Lookup / storage lỗi — fail-closed

`lookup()` ném `PDOException` → **503**, tuyệt đối **không** fallback tạo guest. Lỗi DB ≠
"chưa có session"; cấp guest khi DB lỗi sẽ giấu sự cố và sinh rác `user_sessions`.

Đây là chính sách `AuthService` đã dùng (`catch (PDOException) → throw ServiceUnavailableException`).

### 2.4 `/` và `/health` — giữ nguyên, không thêm session

| Route | Hành vi hiện tại | Batch này |
|---|---|---|
| `/` | `HomeController::index()`, **không** đụng DB | Giữ nguyên. Không load session, không `Set-Cookie`. |
| `/health` | `HealthController::check()` → `HealthModel` → `SELECT NOW()` | Giữ nguyên **kèm kiểm tra DB**. |

Hai điều bắt buộc:

- **Không** gọi `loadSession()`/`createGuestSession()` cho hai route này → không thêm 1 SELECT
  `user_sessions` và không thêm `Set-Cookie` vào response của `/health`.
- **Không** suy ra "`/health` bypass session" = "health luôn 200". `HealthController` kiểm tra DB
  và trả 503 khi DB lỗi — đó là hợp đồng sẵn có, giữ nguyên.

### 2.5 Hành vi session theo route

| Route | `loadSession` | `createGuestSession` | Nếu `loadSession` lỗi DB |
|---|---|---|---|
| `GET /login`, `GET /register` | Có (cần session để cấp CSRF token) | **Có** — chỉ khi không có session hợp lệ | 503 |
| `POST /login`, `POST /register`, `POST /logout` | Có | **Không bao giờ** | 503 |
| `GET /`, `GET /health` | Không | Không | — |

**POST không có session hợp lệ → 403, không tạo guest.** Lý do: nếu POST tạo guest rồi cấp
token mới, attacker gửi POST không cookie sẽ **tự tạo session mới mỗi lần** vô hạn; và CSRF
token vừa cấp sẽ thuộc về session mà attacker tự quyết, mất hết ý nghĩa. `CsrfService` cần
`int $sessionId` — không có session thì không thể validate, chỉ còn cách từ chối.

Điều này **khác** hợp đồng `AuthService`: service chấp nhận "không có cookie → tạo auth session"
(kịch bản 4 trong `establishSessionForUser`). Đó là quyết định của service về **session kết quả
đăng nhập**. Còn ở tầng HTTP, điều kiện tiên quyết của form POST là **phải có session + CSRF
token hợp lệ** — hai tầng khác nhau, không mâu thuẫn.

### 2.6 Bảo toàn session khi login

| Tình huống | `id` | `secret` | CSRF token |
|---|---|---|---|
| Login sai trên guest hợp lệ | **giữ nguyên** | **giữ nguyên** | **giữ nguyên** |
| Login thành công (guest hợp lệ) | **giữ nguyên** (`action='rotated'`) | đổi | `rotateSession` giữ csrf từ payload existing |
| Login thành công (không có session hợp lệ) | `action='created'` | mới | mới |

Không có mục nào ở bảng trên do batch này quyết định — đó là output của `AuthService`, chỉ gọi.

---

## 3. Middleware chain — `Router::before`, khớp method + path

Hợp đồng `Router` đã có sẵn: hook trả `Response` → dispatch dừng, trả `Response` đó.

```php
$router->before(static function (Request $r) use ($context): ?Response {
    $isPost = $r->getMethod() === 'POST';

    // ① CSRF — chỉ POST
    if ($isPost) {
        $session = $context->loadSession($r);          // ném PDOException ra ngoài
        if ($session === null) {
            return Response::forbidden(...);           // không có session → không có token
        }
        $token = $r->getInput($context->csrf->fieldName())
            ?? $r->getHeader($context->csrf->headerName());
        if (!$context->csrf->validateToken((int) $session['id'], is_string($token) ? $token : null)) {
            return Response::forbidden(...);
        }
        $context->setCurrentSession($session);
    }

    // ② Rate limit — chỉ đúng method + path
    $action = match (true) {
        $isPost && $r->getPath() === '/login'    => 'login',
        $isPost && $r->getPath() === '/register' => 'register',
        default                                  => null,
    };
    if ($action !== null) {
        return $context->rateLimitMiddleware->handle($r, $action, $context->currentSessionRow());
    }

    return null;
});
```

| Điểm | Quyết định | Lý do |
|---|---|---|
| CSRF trước rate limit | Đã chốt | Rẻ hơn (đọc payload + `hash_equals`) so với đọc/ghi `auth_rate_limits`. Request forged bị chặn trước khi chạm quota. |
| Rate limit trước `AuthService` | Đã chốt | `password_verify` tốn CPU; chặn ở cổng trước khi verify. |
| `sessionRow` lấy 1 lần | Có | `loadSession()` chạy ở ①, lưu vào context; không lookup lần 2. |
| `PDOException` từ `loadSession` | Để nổi lên entrypoint | Entrypoint bắt → 503 (mục 6.3). Không nuốt trong hook. |
| `GET` không cần CSRF | Có | Mục 3 nói `POST/PUT/DELETE`; batch này chỉ có POST. |

**Không** mô tả CSRF là bảo đảm chống mọi hành vi khoá quota — nó chỉ chặn request không mang
token hợp lệ. Attacker đã có session + token hợp lệ vẫn tiêu quota theo IP/email_ip như đã chốt.

---

## 4. Routes

### 4.1 5 route

| # | Method | Path | Handler | Thành công | Lỗi | Session / CSRF |
|---|---|---|---|---|---|---|
| 1 | GET | `/login` | `loginForm` | 200 + form | — | tạo guest nếu thiếu (để cấp CSRF) |
| 2 | POST | `/login` | `loginSubmit` | **302 → `/`** | 422 / 423 / 409 / 429 / 503 | theo mục 2.6 |
| 3 | GET | `/register` | `registerForm` | 200 + form | — | tạo guest nếu thiếu |
| 4 | POST | `/register` | `registerSubmit` | **302 → `/login`** | 422 / 409 / 429 / 503 | không đổi (không auto-login) |
| 5 | POST | `/logout` | `logoutSubmit` | **302 → `/`** | 403 / 503 | revoke + clear cookie |

`/logout` là **POST** — GET có thể bị kích hoạt bằng `<img src="/logout">`, cần CSRF token.
`/logout` không có rate limit (mục 1.2 #4).

### 4.2 GET/POST `/register` khi đã authenticated

`AuthService::register()` **không** kiểm tra session hiện tại — nó chỉ validate + INSERT. Nên
hành vi phải do controller quyết định. Đề xuất (mục 12 — **cần duyệt**):

| Route | Đã đăng nhập | Lý do |
|---|---|---|
| `GET /register` | 302 → `/` | Giống `GET /login`, tránh form vô dụng. |
| `POST /register` | 409 `AlreadyAuthenticatedException` | Cùng ngữ nghĩa `POST /login`. Dùng exception đã có, không tạo mới. |

Cần một lookup session ở controller (`loadSession` → `$row['user_id'] !== null`). Chi phí: 1
SELECT đã có sẵn từ bước CSRF ở hook, không phát sinh query mới.

### 4.3 File mới (5)

| # | File | Trách nhiệm |
|---|---|---|
| 1 | `app/Core/AppContext.php` | Dependency + `loadSession` / `createGuestSession` / `refreshSession` + khe cookie |
| 2 | `app/Controllers/AuthController.php` | 5 action |
| 3 | `app/Views/auth/login.php` | Form login |
| 4 | `app/Views/auth/register.php` | Form register |
| 5 | `tests/Integration/Auth/AuthControllerIntegrationTest.php` | 5 action qua `Router::dispatch` |

**Bỏ so với r1:** `app/Services/Auth/ExceptionMapper.php` (D7),
`tests/Unit/Core/AppContextTest.php` (gộp vào #5),
`tests/Unit/Services/Auth/ExceptionMapperTest.php` (D7).

### 4.4 File sửa (3 + 1 phụ thuộc quyết định)

| # | File | Thay đổi |
|---|---|---|
| 1 | `public/index.php` | Tạo `AppContext`, truyền vào `routes/web.php`, bắt `PDOException` → 503, gắn `Set-Cookie` |
| 2 | `routes/web.php` | Nhận `AppContext`, đăng ký `before` hook + 5 route |
| 3 | `app/Views/layouts/main.php` | Link Đăng nhập / Đăng ký / form POST Đăng xuất kèm CSRF |

**Bỏ so với r1:** `config/app.php` (không thêm `cookie_secure` — D4).

### 4.5 File test phải sửa (1, phụ thuộc quyết định mục 12)

`FailingPdo` hiện nằm **cuối** `tests/Integration/Auth/RateLimitTest.php`, chuyên biệt cho
`auth_rate_limits`:

```1004:1010:tests/Integration/Auth/RateLimitTest.php
    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (str_contains($query, 'INSERT INTO auth_rate_limits')) {
            $this->insertCount++;
```

Nó **không** dùng lại được cho lỗi `SELECT user_sessions` mà ca 503 cần. Ba lựa chọn ở mục 12.

---

## 5. Exception → HTTP — dùng `statusCode()` sẵn có

Không tạo bảng mapping mới. `AuthException::statusCode()` đã được chốt và test Batch B; controller
đọc thẳng `$e->statusCode()`:

```php
} catch (AuthException $e) {
    return Response::...(..., $e->statusCode());   // tuỳ loại, xem bảng
}
```

| Exception | `statusCode()` | Nguồn |
|---|---|---|
| `ValidationException` | 422 (có `getField()`) | Batch B |
| `InvalidCredentialsException` | **422** | Batch B — **giữ nguyên theo D6** |
| `AccountLockedException` | 423 | Batch B |
| `EmailTakenException` | 409 | Batch B |
| `AlreadyAuthenticatedException` | 409 | Batch B |
| `TooManyRequestsException` | 429 + `retryAfterHeaders()` | Batch B |
| `AuthRequiredException` | 401 | Batch B |
| `ForbiddenException` | 403 | Batch B |
| `ServiceUnavailableException` | 503 | Batch B |
| `AuthException` (base) | 500 fallback | — |

### 5.1 429 và 503 — đã có sẵn, không viết lại

`RateLimitMiddleware` đã map cả hai. Không cần code mới:

```36:53:app/Middleware/RateLimitMiddleware.php
        } catch (TooManyRequestsException $e) {
            return Response::tooManyRequests(
                json_encode([
                    'error' => 'too_many_requests',
                    'retry_after' => $e->retryAfter,
                ]),
                $e->retryAfter
            );
        } catch (ServiceUnavailableException $e) {
            return Response::serviceUnavailable(
                json_encode([
                    'error' => 'service_unavailable',
                    'message' => 'Rate limit service unavailable',
                ])
            );
        }
```

Ghi chú: `RateLimitMiddleware` hiện trả **JSON**, còn 5 route này là form HTML. Batch này giữ
nguyên JSON cho 429/503 (không sửa file đã test); form chỉ render lại ở 422/409/423. Nếu muốn
HTML thì là task riêng.

### 5.2 Luật bất di bất dịch

1. Không lộ chi tiết lỗi nội bộ. `ServiceUnavailableException` → message cố định.
2. Không phân biệt "email không tồn tại" vs "sai password" — cùng status, cùng message
   (`AuthService` đã đốt thời gian chống timing leak).
3. `ValidationException` là ngoại lệ duy nhất được trả chi tiết field.
4. Mọi giá trị render lại đi qua escape của `View`.

---

## 6. Cookie, redirect, entrypoint

### 6.1 Cookie — một khe, một lần gắn

Dùng API có sẵn, không tự dựng chuỗi:

```297:300:app/Core/SessionManager.php
    public function buildCookieStringForEnv(?string $secret, ?int $maxAge = null): string
    {
        return $this->buildCookieString($secret, $maxAge, $this->isProduction());
    }
```

| Thuộc tính | Giá trị | Nguồn |
|---|---|---|
| Name | `cinema_session` | `config['session']['cookie_name']` |
| Value | `secret` 64 hex từ `AuthService::login()['secret']` | — |
| Path / HttpOnly / SameSite | `/` / `true` / `Lax` | `buildCookieString()` |
| Secure | `app_env === 'production'` | `buildCookieStringForEnv()` — tự lo, caller không cần nhớ |
| `Max-Age` | **không set** (D4 — session cookie) | `$maxAge = null` |
| Clear (logout) | `secret = null` + `Max-Age=0` | `buildCookieString(null, 0)` |

**Gắn ở `public/index.php`, sau `dispatch()`, đúng một chỗ.** Chạy kể cả khi `Response` đến từ
`before` hook (403/429) — nếu không, guest vừa tạo ở GET sẽ mất cookie.

**Thứ tự ưu tiên cookie (bắt buộc):** `AppContext` giữ **một** khe `$cookieSecretToEmit`.
- Login thành công / tạo guest → ghi secret vào khe.
- **Logout ghi `null` (clear) vào khe, ghi đè mọi secret đã cache** — khe là một biến đơn,
  ghi sau là thắng. Không có danh sách nối nhiều header.
- Sau `dispatch()`: khe rỗng → không gắn header.

Nếu khe là danh sách, một response có thể mang cả secret cũ lẫn clear → browser nhận 2
`Set-Cookie` cùng tên, kết quả phụ thuộc thứ tự. Khe đơn loại bỏ hẳn lớp lỗi đó.

### 6.2 Redirect — cố định (D3)

| Tình huống | Status | Location |
|---|---|---|
| Login thành công | 302 | `/` |
| Register thành công | 302 | `/login` |
| Logout xong | 302 | `/` |
| GET `/login` khi đã auth | 302 | `/` |
| GET `/register` khi đã auth | 302 | `/` (mục 4.2 — cần duyệt) |
| Mọi lỗi | — | **không redirect**, trả status trực tiếp |

Không có query `?redirect=`, không có session field lưu target → không có cơ chế open redirect.

### 6.3 Entry point

```
Request::capture()
  ↓
$context = new AppContext($appConfig)
  ↓
$router->before(chain)          ③ CSRF → rate limit (mục 3)
  ↓
$router->dispatch($request)     ④ handler → AuthController
  ↓
catch \PDOException → 503       ⑤ lookup/storage lỗi (mục 2.3)
  ↓
$response = $context->attachCookie($response)   ⑥ đúng 1 lần (mục 6.1)
```

---

## 7. UI tối thiểu

### 7.1 Layout (`layouts/main.php` — sửa)

Navbar: brand + bên phải link "Đăng nhập" / "Đăng ký". Nút "Đăng xuất" là
`<form method="post" action="/logout">` kèm hidden `_csrf_token`.

Theo D5: layout **không** query current user → không hiện tên/avatar. Hệ quả: layout không
phân biệt guest/auth bằng dữ liệu, và **navbar không có CSRF token sẵn** → nút Đăng xuất không
dựng được ở layout. Xử lý: mỗi view auth tự truyền token của mình vào include navbar, hoặc
đặt form logout trong view auth, không đặt ở layout. **Chốt khi code view.**

### 7.2 Form login

Bootstrap 5 `card` + `form`. Field: `email`, `password`, `_csrf_token` (hidden). Giữ lại
`email` sau lỗi (đã escape), **không** giữ `password`.

### 7.3 Form register

Field: `full_name`, `email`, `password`, `phone` (optional), `_csrf_token`.

### 7.4 Không có

JavaScript, AJAX, CSS tuỳ chỉnh, trang quên mật khẩu, profile / đổi mật khẩu, validate
lại ở controller (service đã validate).

---

## 8. Kiểm chứng — hai tầng tách biệt

### 8.1 Tầng A — `Router::dispatch` (PHPUnit, DB test)

`Request::forTest()` + `Router` thật + `AppContext` thật + `cinema_booking_test`.
Bao phủ: logic controller, status, `statusCode()` mapping, session lifecycle, idle refresh,
cookie precedence, XSS escape, CSRF flow, 429/503 qua middleware.

**Không** chứng minh được: header SAPI thật, `Set-Cookie` thực sự gửi qua web server.

### 8.2 Tầng B — HTTP thật, process riêng

**Không** mặc định `localhost:8080` trỏ DB test — port đó là app đang chạy với `.env` chung,
có thể trỏ `cinema_booking` (DB dev).

| Bước | Cách làm |
|---|---|
| 1 | Dựng process PHP riêng: `php -S 127.0.0.1:<port riêng> -t public public/index.php`, port riêng (ví dụ 8099), **chạy nền**. |
| 2 | Đặt `CINEMA_DB_NAME=cinema_booking_test` **chỉ cho process đó** (env của lệnh khởi chạy, không sửa `.env`). |
| 3 | Kiểm tra trước khi ghi bất cứ thứ gì: `SELECT DATABASE()` phải trả `cinema_booking_test`. Lệnh sai env → abort, không chạy test. |
| 4 | Fixture: dùng `AuthFixtureTrait` có guard sẵn; cleanup đúng fixture đã tạo. Không `DROP`/`TRUNCATE` bảng khác. |
| 5 | Dừng process sau khi xong. **Không** dừng MySQL, **không** đụng container dùng chung. |

Không thêm framework test HTTP mới chỉ để smoke test — `curl` là đủ.

| # | Kiểm tra | Cách | Vì sao `Router::dispatch` không đủ |
|---|---|---|---|
| B1 | `Set-Cookie` thật xuất hiện | `curl -i` GET `/login` | `Response` là object, `header()` chỉ chạy trong SAPI |
| B2 | Cookie sống qua 302 | `curl -c jar -b jar` hoặc browser-use | Chứng minh rotate cookie thật |
| B3 | Login thật | **GET `/login` lấy cookie + `_csrf_token`**, rồi POST lại kèm jar | POST trống không chứng minh login thành công |
| B4 | 429 | POST lặp với **CSRF hợp lệ** lấy từ B3 | Không có token → 403, không phải 429. Nhầm 2 cái này là test sai |
| B5 | `/health` giữ nguyên | `curl -i /health` + đếm `user_sessions` trước/sau | Chứng minh bypass thật, không chỉ qua unit |
| B6 | Layout + form render | `curl` + grep `_csrf_token` | Xác nhận view nối được |

**Không** làm B-item nào sau:

- **503 trong tầng B.** Cần `lookup()` ném lỗi — chỉ làm được bằng fault injection ở tầng A.
  Dừng MySQL sẽ ảnh hưởng container dùng chung và không cô lập được.
- **DDL** bất kỳ trong test nào (đã loại ở wave5b, không quay lại).

**Phân biệt bằng chứng:** tầng B dùng PHP built-in server. Khi báo cáo phải ghi rõ **đã kiểm
chứng qua PHP built-in server**, không nói "đã kiểm chứng Apache" nếu chưa chạy qua Apache.
`.htaccess` rewrite của Apache là đường khác, cần test riêng nếu sau này muốn tuyên bố.

### 8.3 Ca test tầng A

| # | Nhóm | Ca |
|---|---|---|
| 1 | Session | Cookie hợp lệ → dùng row, **không** `Set-Cookie` |
| 2 | | Cookie không resolve → **không** tạo guest; POST → 403 |
| 3 | | Không cookie + GET form → tạo guest + `Set-Cookie` |
| 4 | | **`lookup()` ném lỗi → 503**, không tạo guest (fault injection) |
| 5 | | `/` và `/health` → không SELECT `user_sessions`, không `Set-Cookie` |
| 6 | | `/health` DB lỗi → 503 (giữ hợp đồng `HealthController`) |
| 7 | Idle refresh | Refresh guest → `expires_at` = now + 24h, `id`/`sid_hash`/payload đổi |
| 8 | | Refresh → `expires_at` trượt theo **lần refresh**, không neo về lúc login |
| 9 | | **Absolute**: refresh auth khi `auth_started_at + 7d` đã qua → từ chối, `expires_at` **không** đổi |
| 10 | | Refresh auth còn hạn → `auth_started_at` **không** đổi (absolute không bị gia hạn) |
| 11 | | Refresh session đã revoke / hết idle → từ chối, không hồi sinh |
| 12 | | Refresh với `sid_hash` sai → từ chối (CAS giữ nguyên) |
| 13 | CSRF | POST không token → 403, counter rate limit **không** đổi |
| 14 | | POST token sai → 403 |
| 15 | | POST token đúng → qua; token qua header `X-CSRF-Token` cũng được |
| 16 | | GET không cần token |
| 17 | | **POST thiếu session hợp lệ → 403, không tạo guest** |
| 18 | Rate limit | Vượt `email_ip` → 429 + `Retry-After` khớp `retryAfter` |
| 19 | | CSRF sai **và** vượt quota → 403, counter không đổi (CSRF thắng) |
| 20 | | Rate limit chạy **trước** verify password |
| 21 | Controller | GET `/login` → form có `_csrf_token` |
| 22 | | Login sai → 422 + form lại + `id`/`secret`/CSRF **không đổi** |
| 23 | | Login đúng → 302 `/` + `Set-Cookie` + `id` giữ nguyên (`rotated`) |
| 24 | | Đã đăng nhập → POST `/login` 409; GET `/login` 302 `/` |
| 25 | | `status='locked'` → 423 |
| 26 | | Register email trùng → 409 |
| 27 | | Register thành công → 302 `/login`, **không** tạo auth session |
| 28 | | Logout → 302 `/`, session revoked, cookie clear |
| 29 | | Logout không cookie → 302 `/` (idempotent) |
| 30 | | **Cookie precedence**: secret đã ghi trong request rồi logout ghi clear → header là clear, không phải secret |
| 31 | | Register khi đã auth → 409 / GET → 302 (nếu mục 4.2 được duyệt) |
| 32 | | Lỗi storage ở mỗi bước → 503, body không lộ chi tiết |
| 33 | | Email `<script>` → escape, không có raw `<script>` |

**Đủ bằng chứng khi:** 33 ca xanh; tầng B (B1–B6) chạy xong với `SELECT DATABASE()` xác nhận
`cinema_booking_test`; full suite xanh, không giảm số test; `git diff --check` sạch; audit schema
`auth_rate_limits` 0 diff; grep `CREATE TABLE|ALTER TABLE|DROP TABLE` trong `tests/` chỉ ra
script audit/repair.

### 8.4 Không test

HTML đẹp, Bootstrap CDN, JavaScript, responsive, load test.

---

## 9. Tiêu chí hoàn thành

| # | Tiêu chí | Bằng chứng |
|---|---|---|
| 1 | 33 ca tầng A xanh | output PHPUnit dán vào `HANDOFF.md` |
| 2 | Tầng B1–B6 xanh, có log `SELECT DATABASE()` | output curl |
| 3 | Full suite xanh, không giảm số test | `Tests: N, Failures: 0, Errors: 0` |
| 4 | Schema không đổi | audit 0 diff + `git diff database/` rỗng |
| 5 | Không DDL trong test | grep trong `tests/` |
| 6 | Không sửa service đã test | `git diff app/Services/ app/Core/SessionManager.php app/Models/` rỗng |
| 7 | Cookie `Secure` ở production | đã có test Batch A (`buildCookieStringForEnv`) — không cần viết lại |
| 8 | Không lộ lỗi nội bộ | ca 32 |
| 9 | XSS escape | ca 33 |
| 10 | Tài liệu cập nhật | plan này + `HANDOFF.md` |
| 11 | Task 4.6 | **chưa** đánh dấu ở batch này |

---

## 10. Thứ tự thực thi (khi được duyệt)

1. **Task A** — `AppContext` + `loadSession`/`createGuestSession` + test lifecycle (ca 1–6).
2. **Task B** — Test idle refresh (ca 7–12). Chỉ nối API có sẵn, không sửa `SessionManager`.
3. **Task C** — `before` hook (ca 13–20). Không mở route; gọi hook trực tiếp trong test.
4. **Task D** — `public/index.php` + `routes/web.php`.
5. **Task E** — `AuthController` + 2 view + 5 route (ca 21–33).
6. **Task F** — Tầng B smoke (B1–B6).
7. **Task G** — Full suite + audit + tài liệu.

Mỗi task: test trước (skill `tdd`), targeted run, cuối batch mới chạy full suite **một lần**.

---

## 11. Câu hỏi đã chốt

| # | Câu hỏi | Chốt |
|---|---|---|
| Q1 | Tạo `AuthMiddleware`/`RoleMiddleware`? | **Không** |
| Q2 | Rate limit ở `before` hay controller? | **`before`**, khớp method + path |
| Q3 | Lưu target sau login? | **Không** |
| Q4 | 422/423/409? | **Giữ `statusCode()` Batch B** |
| Q5 | Session cookie hay persistent? | **Session cookie** |
| Q6 | Layout có query current user? | **Không** |

---

## 12. Còn thiếu quyết định — đã chốt

| # | Câu hỏi | Đã chốt |
|---|---|---|
| **A1** | GET/POST `/register` khi đã authenticated? | **(a)** — GET 302 `/`; POST 409 `AlreadyAuthenticatedException`, không tạo user, không đổi phiên. Chặn ở controller vì `AuthService::register()` không tự kiểm tra session. |
| **A2** | `FailingPdo` dùng lại thế nào? | **(c)** — `SessionFailingPdo` riêng trong file test HTTP, KHÔNG đụng `FailingPdo`/`RateLimitTest` wave5b. Lý do: class cũ gắn cứng `auth_rate_limits`. |
| **A3** | Idle refresh gọi ở đâu? | **(a)** — trong `before` hook của `routes/web.php`, chỉ route Identity. `/` và `/health` không tham gia. |

---

## 13. Kết quả thực thi (r3)

### 13.1 File thực tế (khác r2)

| Loại | File |
|---|---|
| Mới (7) | `app/Core/AppContext.php`, `app/Controllers/AuthController.php`, `app/Views/auth/{login,register}.php`, `tests/Integration/Auth/AuthControllerIntegrationTest.php`, `tests/Support/{http_smoke_guard.php,smoke_b3_login.sh,smoke_b4_ratelimit.sh,smoke_b5_health.sh}` |
| Sửa (3) | `public/index.php`, `routes/web.php`, `app/Views/layouts/main.php` |

r2 dự đoán "file mới 5" — thực tế **7 file runtime/test** (thêm 4 file smoke helper) và
**3 file sửa** đúng như r2. `config/app.php` **không** sửa (đúng như D4).

### 13.2 Ba điều chỉnh so với r2

1. **`AppContext` cần `database()`**: `routes/web.php` dùng chung connection với `HealthModel`.
   R2 không nói tới; nếu tạo `new Database()` riêng sẽ mở 2 PDO cho `/health`.
2. **`Request::getHeader()` cần prefix `HTTP_`**: `X-CSRF-Token` → server key `HTTP_X_CSRF_TOKEN`.
   Test phải truyền đúng key, giống SAPI thật.
3. **Ba trạng thái cookie là enum tường minh** (`COOKIE_NONE` / `COOKIE_SET` / `COOKIE_CLEAR`)
   chứ không dùng `null` kép — đúng yêu cầu "không dùng null mang hai nghĩa".

### 13.3 Ca test — 34 thay vì 33

Bổ sung `testLogoutWithoutCookieIsIdempotent` viết lại đúng thực tế: ở tầng HTTP, POST
`/logout` không cookie trả **403** (hook CSRF chặn trước), không phải 302. Idempotent ở
service (`AuthService::logout()` trả success) nhưng tầng HTTP chặn trước — hai tầng khác nhau.

### 13.4 Bằng chứng (đã chạy, không phải dự kiến)

| Hạng mục | Lệnh | Kết quả |
|---|---|---|
| Targeted | `vendor/bin/phpunit tests/Integration/Auth/AuthControllerIntegrationTest.php` | `OK (34 tests, 127 assertions)` |
| Cả 2 file auth | `vendor/bin/phpunit .../AuthControllerIntegrationTest.php .../RateLimitTest.php` | `OK (57 tests, 310 assertions)` |
| Full suite | `vendor/bin/phpunit` | `OK — Tests: 406, Assertions: 2381, Skipped: 2` |
| Schema audit | `information_schema.statistics` | `primary=1, uq_auth_rate_limits_window=4, idx_auth_rate_limits_window_start=1` |
| DDL trong test | grep `CREATE TABLE\|ALTER TABLE\|DROP TABLE` | Chỉ unit test SQLite in-memory (có sẵn Batch A/B); file mới **không** có DDL |
| `git diff --check` | — | exit 0, sạch |
| `git diff --cached` | — | rỗng, không có gì staged |

Baseline 371 test → **406** (+35). Assertions 2174 → **2381**.

### 13.4c Cập nhật phiên 20 (kiểm kê manifest + index, chưa commit)

- Full suite chạy lại trong container: `Tests: 407, Assertions: 2364, Skipped: 2` (= 405 passed + 2 skipped,
  0 failure/error), exit 0. Cùng 407 test so với 2366 ở mục 13.4b; assertions lệch **−2**.
  **Nguyên nhân chưa xác định** — không gọi là flaky, không sửa test để ép khớp. Số mới nhất là
  `2364`; `2366` giữ là kết quả lịch sử phiên 19.
- Task 4.6 đã đóng; 5 route Identity đã wire trong `routes/web.php` (không đổi ở phiên 20).
- HTTP smoke vẫn là kiểm chứng qua **PHP built-in server**, KHÔNG phải Apache; `.htaccess` rewrite
  chưa kiểm chứng. Điều này **không** có nghĩa HTTP chưa wire.

### 13.4b Cập nhật sau phiên 18 (guard HTTP) + đối chiếu phiên 19

- Sau khi `loginSubmit` thêm guard `isAuthenticated()` → `AlreadyAuthenticatedException`
  (409) trước credentials, full suite cuối phiên 18 được báo cáo là **407/2392/2 skipped**.
  Báo cáo đó **chưa có output `vendor/bin/phpunit` dán kèm**; số `2392` KHÔNG được coi là kết quả đã xác minh.
- Đối chiếu phiên 19 (read-only, không chạy lại): số verification thực do người dùng cung cấp
  là **`Tests: 407, Assertions: 2366, Skipped: 2`** = 405 passed + 2 skipped, 0 failure/error,
  exit 0. Targeted: `OK (2 tests, 7 assertions)` exit 0. Baseline dùng để chốt Task 4.6 là **2366**.
- Middleware vật lý: kiểm chứng bằng `Glob app/Middleware/*.php` cho thấy chỉ có **1 file**
  — `RateLimitMiddleware.php`. `AuthMiddleware.php`, `CsrfMiddleware.php`, `RoleMiddleware.php`
  **không tồn tại** trong repo. Chức năng CSRF + session guard + rate-limit hiện do:
  - `AppContext` (lookup + refresh session + 3 trạng thái cookie)
  - `Router::before` (chạy CSRF + rate limit theo method+path trên 3 route Identity)
  - `AuthController` (guard HTTP `isAuthenticated()` trước service)
  - `RateLimitMiddleware` (gọi từ hook)
- Routes đã wire: `GET /`, `GET /health`, `GET/POST /login`, `GET/POST /register`,
  `POST /logout` (5 + 2 cũ). Rate limit scope `session` dùng `user_sessions.id` (đã duyệt wave5b).
- HTTP smoke là kiểm chứng qua PHP built-in server; Apache `.htaccess` rewrite là đường khác,
  chưa kiểm chứng — KHÔNG được suy ra "chưa wire routes" từ giới hạn này.

### 13.5 HTTP smoke — giới hạn đã rõ

Process riêng: `php -S 127.0.0.1:8099 -t public public/index.php` với
`CINEMA_DB_NAME=cinema_booking_test` **chỉ cho process đó** (env inline của lệnh khởi chạy,
không sửa `.env` dùng chung). Guard `tests/Support/http_smoke_guard.php` in
`OK: process này trỏ cinema_booking_test` trước khi ghi bất cứ thứ gì.

| Bước | Kết quả thực tế |
|---|---|
| B1 | `Set-Cookie: cinema_session=6b598d…; Path=/; HttpOnly; SameSite=Lax` — không `Secure` (dev), không `Domain`, không `Max-Age` (session cookie) |
| B2 | Cookie jar giữ secret sau 302 |
| B3 | `csrf_token=e50df75d…` → `HTTP/1.1 302 Found`, `Location: /`, `Set-Cookie` **mới** `c8d63481…` ≠ `6b598d…` → rotate giữ `id` chạy qua HTTP thật |
| B4 | 5 lần `422` (sai credentials, CSRF hợp lệ) → lần 6 `429` + `Retry-After: 13`. Khớp ngưỡng `per_email_ip = 5` |
| B5 | `/` và `/health` đều 200, **không** `Set-Cookie`; `user_sessions` 30 → 30 |
| B6 | Form có `_csrf_token` |
| 403 | POST token sai → `403 Forbidden` (không nhầm 429) |

**Giới hạn:** đây là kiểm chứng qua **PHP built-in server**, KHÔNG phải Apache. `.htaccess`
rewrite của Apache là đường khác, chưa kiểm chứng. Không suy ra được: `mod_headers`, hành vi
`Header` directive, PHP-as-module vs CGI.

### 13.6 Cleanup

- Server đã `pkill`, xác nhận `CONNECTION_REFUSED` trên port 8099.
- Fixture smoke: user `smoke@w5c.test` đã xoá (0 rows còn).
- Rate residue: 7 row `login/session` do **smoke `curl`** tạo (session id 1259–1265, `REMOTE_ADDR=127.0.0.1`) đã xoá theo đúng id. `auth_rate_limits` về **0**.
- Bài học: PHPUnit `tearDown` track theo key nên không thấy row sinh từ `curl` ngoài PHPUnit. Đã xác minh lại bằng `SELECT COUNT(*)` sau khi dọn.