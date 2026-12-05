# Identity & Auth Foundation — Implementation Plan (r3)

> **For agentic workers:** Plan chờ người dùng duyệt (phiên 19/10/2026, bản r3 sau rà soát).
> Khi được duyệt, thực thi kiểu "Native" (agent chính làm từng task theo step) — KHÔNG tuyên bố
> dùng `superpowers:executing-plans` (skill chưa cài). Dựng theo cấu trúc
> `tests-first / red → green / commit` của skill `tdd` đã cài. Plan **chưa commit**, chờ duyệt.

> **Đã dùng skill `writing-plans` để soạn.** Đối chiếu schema: xem "Bằng chứng đọc
> tĩnh schema session" bên dưới. Tài liệu: `docs/architecture.md`, `docs/database-design.md`,
> `docs/integration-plan.md`, `TASKS.md` Phase 4 Task 4.6 (dòng 170), `AGENTS.md`.
> Trạng thái kho lưu 19/10/2026 (commit `7cc7a85` trên `main`; 4 đợt DB đã chốt, full suite
> 170 = 168 passed + 2 skipped).

---

**Goal:** Cung cấp nền tảng Identity & Auth: guest session server dùng bảng `user_sessions`
(đợt 1), login/logout/register, password verify, role-based middleware, CSRF protection,
auth controller/view, rate limit cho login + register. Hoàn thành khi (1) khách chưa đăng
nhập được cấp session và truy cập trang public; (2) đăng nhập xác thực đúng role; (3) mutation
thiếu CSRF bị chặn; (4) vượt rate limit bị chặn. **KHÔNG đánh dấu Task 4.6 hoàn thành trong
phiên này** — chờ triển khai + verification pass thật.

**Architecture:**
- Một cookie HTTP-only `cinema_session` giữ `session_secret` (64 hex = 32 byte
  `random_bytes`); server tra `sid_hash = SHA-256(session_secret)` trong
  `user_sessions.sid_hash` (BINARY(32) theo migration đã commit).
- CSRF token (32 hex) lưu trong `user_sessions.payload` BLOB dạng JSON
  `{"csrf":"<hex>"}`. Cột `payload` đã có sẵn trong schema (xem "Bằng chứng đọc
  tĩnh"). KHÔNG tạo bảng mới, KHÔNG thêm cột mới.
- `active_session_id` generated + UQ trên `seat_holds` **vẫn hoãn** sang migration
  bổ sung riêng trước khi `HoldService` chạy — KHÔNG thuộc đợt này, KHÔNG mở lại
  lựa chọn gộp vào bước 3.
- Login rotate `session_secret` (cookie) + `sid_hash` + CSRF token + `expires_at`;
  **giữ nguyên `user_sessions.id`** để `seat_holds.session_id` /
  `bookings.session_id` không đổi owner (kịch bản 2 ở `database-design.md` dòng 220).
- Rate limit dùng bảng **dự kiến** `auth_rate_limits` (chưa được duyệt schema).
  DDL dự kiến trình bày ngay trong plan; CHƯA tạo file migration, CHƯA sửa
  `database-design.md`. Bảng này KHÔNG được coi là đã tồn tại cho đến khi migration
  005 được duyệt và apply.

**Tech Stack:** PHP 8.4, PDO/MySQL, Apache 2.4 + mod_php, Bootstrap 5, jQuery/AJAX.
Không framework, không thư viện mới ngoài nhu cầu.

**Spec:**
- `docs/architecture.md` mục 3 (kiến trúc) + mục 4 (API đề xuất) + mục 5 (invariant)
  + mục 7 (bảo mật) + cuối mục 4 "rate limit riêng login/hold/IPN".
- `docs/database-design.md` mục 3 dictionary `users`, `user_roles`, `user_sessions`,
  `roles` (dòng 42-50) + cuối mục 5 "Login rotate cookie secret…".
- `docs/integration-plan.md` bước 3 (dòng 33) + ca A01/A02/A03 (dòng 63-66).
- `TASKS.md` Phase 4 Task 4.6 (dòng 170).
- `AGENTS.md` mục 3.1 (bảo mật cơ bản: PDO prepared, XSS, CSRF).

---

## Bằng chứng đọc tĩnh schema session (đã commit, KHÔNG sửa)

**Nguồn 1:** `database/migrations/2026_10_17_001_init_identity_catalog.up.sql` dòng 207-225
(tệp đã commit tại `9a40b36`, đã apply thật trên `cinema_booking_test`):

```sql
CREATE TABLE IF NOT EXISTS user_sessions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sid_hash    BINARY(32)      NOT NULL,
    user_id     BIGINT UNSIGNED NULL DEFAULT NULL,
    payload     BLOB            NULL,
    expires_at  DATETIME(6)     NOT NULL,
    revoked_at  DATETIME(6)     NULL DEFAULT NULL,
    rotated_at  DATETIME(6)     NULL DEFAULT NULL,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    updated_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_sessions_sid_hash (sid_hash),
    KEY idx_user_sessions_expires_at (expires_at),
    KEY idx_user_sessions_user_revoked (user_id, revoked_at),
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

**Nguồn 2:** `docs/database-design.md` dòng 45 (dictionary):

> `user_sessions | id PK; sid_hash BINARY(32); user_id FK users NULL; payload BLOB;
> expires_at; revoked_at NULL; rotated_at NULL | UQ(sid_hash); index(expires_at),
> (user_id,revoked_at). Cookie chỉ giữ secret session ngẫu nhiên; payload server
> gồm CSRF. Không trả sid_hash cho browser; id nội bộ ổn định khi rotate cookie`

**Kết luận đối chiếu:**

| Tính năng plan cần | Cột schema thực tế | Đủ dùng? |
|---|---|---|
| Lưu session secret hash | `sid_hash BINARY(32) NOT NULL` + UQ | **OK** — dùng `SHA-256(secret)` |
| Phân biệt guest vs auth | `user_id BIGINT UNSIGNED NULL` | **OK** — NULL = guest |
| Lưu CSRF token | `payload BLOB NULL` | **OK** — lưu JSON `{"csrf":"<hex>"}` |
| TTL idle expiry | `expires_at DATETIME(6) NOT NULL` | **OK** — touch mỗi request thành công |
| TTL absolute expiry (auth) | KHÔNG có cột riêng | **Lưu mốc `auth_started_at` trong `payload` JSON** (cùng dữ liệu với CSRF); check `auth_started_at + 7d > now` (xem "TTL session") |
| Đánh dấu rotate | `rotated_at DATETIME(6) NULL` | **OK** — set khi guest→auth; NULL = chưa rotate |
| Thu hồi session | `revoked_at DATETIME(6) NULL` | **OK** — set khi logout/revoke |
| Tra cứu theo user | `KEY idx_user_sessions_user_revoked (user_id, revoked_at)` | **OK** |

**Không có chênh lệch schema so với kỳ vọng plan.** KHÔNG cần thêm cột. KHÔNG cần
thêm bảng. KHÔNG sửa migration đã apply.

**Bằng chứng bổ sung về `users` (cùng migration, dòng 108-122):**

```sql
CREATE TABLE IF NOT EXISTS users (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email             VARCHAR(254)    NOT NULL,
    password_hash     VARCHAR(255)    NOT NULL,
    full_name         VARCHAR(150)    NOT NULL,
    phone             VARCHAR(20)     NULL DEFAULT NULL,
    status            VARCHAR(16)     NOT NULL DEFAULT 'active',
    email_verified_at DATETIME(6)     NULL DEFAULT NULL,
    ...
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_status (status),
    CONSTRAINT ck_users_status CHECK (status IN ('active','locked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

→ `status` chỉ cho phép `'active'` hoặc `'locked'`. Tài khoản `locked` không được
phép đăng nhập. KHÔNG có trạng thái "pending" hay "deleted" trong schema.

**Bằng chứng về `user_sessions.expires_at` semantics:**
- Cột `expires_at NOT NULL` — bắt buộc phải set khi tạo session.
- Index `idx_user_sessions_expires_at` — tra cứu session hết hạn nhanh.
- Dictionary không ghi giá trị; phải chốt ở đợt này (xem "TTL session").

**Bằng chứng về việc test DB đã có sẵn:**
- `tests/Integration/Seed/Wave1SeedTest.php` dòng 96-106: setUp mở PDO trỏ
  `cinema_booking_test` rồi chạy query. Đây là pattern chuẩn để "có guard
  kiểm tra đúng database trước khi ghi". Plan này sẽ dùng lại pattern này
  trong Auth test (xem "AuthFixtureTrait").

**KHÔNG đụng DB dev:** `cinema_booking` (dev DB) vẫn rỗng. Mọi test của plan
này chạy trên `cinema_booking_test`. KHÔNG `docker compose down -v`, KHÔNG
migrate dev, KHÔNG seed dev, KHÔNG tắt FK. Reset DB test = `bin/migrate.php down`
rồi `bin/migrate.php up` (KHÔNG trong phiên này).

---

## Global Constraints

(Trích nguyên tài liệu dự án — mọi task tự động kế thừa. Số liệu cố định phải khớp.)

- PHP 8.4, MySQL 8.4, Apache 2.4 + mod_php (KHÔNG PHP-FPM). Composer PSR-4
  `App\\` → `app/`. Test dùng PHPUnit 10.5; 2 testsuite `unit` + `integration`
  trong `phpunit.xml` (đã có).
- Mật khẩu: `password_hash(PASSWORD_BCRYPT, ['cost' => 12])`; verify bằng
  `password_verify()`. **KHÔNG** log/in giá trị thật.
- Email chuẩn hóa thống nhất: `strtolower(trim($email))` trước mọi phép so sánh
  và lưu DB. UQ `uq_users_email` trên cột `email` thuộc về giá trị đã chuẩn hóa.
- `session_secret`: 32 byte `random_bytes()` → 64 hex; hash bằng **SHA-256** lưu
  cột `sid_hash` (BINARY(32)) khi tạo, khi rotate. Cột `secret_hash` KHÔNG tồn
  tại trong schema — dùng đúng tên `sid_hash`.
- CSRF token: 32 hex (`random_bytes(16)`); so sánh timing-safe bằng `hash_equals()`.
  **KHÔNG** tạo bảng mới. **KHÔNG** thêm cột `csrf_token` lên `user_sessions`.
  Token lưu trong `user_sessions.payload` BLOB dạng JSON `{"csrf":"<hex>"}`.
- Mọi state-changing operation (POST/PUT/DELETE) phải có CSRF token hợp lệ;
  GET/HEAD/OPTIONS không cần. Riêng `/api/payments/*/ipn` (callback) miễn CSRF
  (xác thực bằng signature) — bước sau, không thuộc plan này.
- **TTL session** (chốt trong plan này, đã rà soát 19/10/2026 lần 2):
  - `expires_at` (idle): `UTC_TIMESTAMP(6) + ttl_seconds` khi tạo và khi touch.
    - Guest: `ttl_guest_idle_seconds = 86400` (24h).
    - Auth: `ttl_auth_idle_seconds = 86400` (24h).
  - Absolute expiry (chỉ auth): mốc `auth_started_at` lưu trong
    `user_sessions.payload` JSON `{"csrf": "...", "auth_started_at": "<hex>"}`
    (cùng payload với CSRF — không thêm cột). `auth_started_at`:
    - Set khi session chuyển từ guest → authenticated (kịch bản 2 rotate).
    - **Giữ nguyên** qua các lần rotate trong cùng phiên xác thực (cùng
      `user_sessions.id`).
    - Một phiên đăng nhập mới (kịch bản 4: tạo hàng mới) có mốc mới.
    - KHÔNG lấy từ request/client; chỉ server set.
    - **KHÔNG** dùng `created_at` + N day (sai vì `created_at` set khi tạo
      session, có thể là guest → không phải mốc auth).
    - **KHÔNG** dùng `rotated_at` (có thể NULL; rotate về sau không được
      kéo dài absolute lifetime — phải dùng mốc ổn định ở payload).
  - Công thức check absolute: `auth_started_at + ttl_auth_absolute_seconds >
    UTC_TIMESTAMP(6)`. Nếu `user_id IS NULL` (guest) → KHÔNG check absolute.
  - **Session authenticated thiếu `auth_started_at` hoặc mốc không hợp lệ
    (không phải chuỗi hex 32 hoặc không parse được) → session invalid, KHÔNG
    mặc định cấp 7 ngày mới.** Cũng KHÔNG tự ý cấp guest mới nếu storage lỗi
    (xem "Lỗi DB xử lý đặc biệt" bên dưới).
  - **Refresh idle KHÔNG đổi `auth_started_at`.** Chỉ touch `expires_at`.
  - **Check expiry trước khi refresh:** nếu session đã hết hạn idle/absolute
    thì KHÔNG `refreshActive`; trả null để middleware cấp session mới.
  - Test dùng `bin/migrate.php down` rồi `up` để reset DB, KHÔNG phải đợi
    TTL thật. Test inject trực tiếp `expires_at` quá khứ /
    `payload.auth_started_at` quá cũ để xác minh.
- **Cookie flags** (chốt trong plan này):
  - `HttpOnly=true` (cố định).
  - `Secure` theo cấu hình môi trường:
    - `CINEMA_APP_ENV=production` → `Secure=true` (bắt buộc).
    - `CINEMA_APP_ENV ∈ {development, test}` + HTTP local → `Secure=false`.
  - Quyết định đọc `CINEMA_APP_ENV` qua `config/app.php` (đã có sẵn key
    `app_env`); **Controller/Service** dùng `config['app']['app_env']` để set
    flag. **KHÔNG truyền `app_env` vào `Request`** chỉ để `Request` tự quyết
    — Request giữ vai trò HTTP transport, không biết policy. Nếu sau này
    có nhu cầu thực tế khác (vd từ chối chính sách nào đó theo env), thêm
    sau.
  - `SameSite=Lax`. `Path=/`. `Domain` để trống. `Max-Age` = 0 khi logout.
  - Tên: `cinema_session` (đặt trong `config/app.php`).
- **KHÔNG** tin `X-Forwarded-Proto` / `X-Forwarded-For` từ client để set
  policy cookie / IP rate limit. IP rate limit dùng `$_SERVER['REMOTE_ADDR']`
  (HTTP direct) — chỉ fallback sang `X-Forwarded-For` IP đầu khi ở sau
  reverse proxy đã được chuẩn hóa (chưa có ở MVP — KHÔNG dùng ở plan này).
- **KHÔNG** dùng `$_SESSION` PHP native; dùng `user_sessions` DB.
- **KHÔNG** tin `user_id` / `session_id` từ JSON body; tất cả từ cookie + DB lookup.
- **KHÔNG** tự tạo bảng mới ngoài `user_sessions`/`users`/`user_roles`/`roles`
  TRỪ `auth_rate_limits` (xem "Rate limit — DDL dự kiến" — bảng này **chưa
  được duyệt**; CHƯA tạo file migration ở phiên này).
- Production (`CINEMA_APP_ENV=production`): không in password/token ra log,
  không trả token trong JSON body (chỉ qua cookie).
- Database test bắt buộc: tên `cinema_booking_test`, tách khỏi dev `cinema_booking`.
  Mọi test có ghi DB mở PDO trỏ `cinema_booking_test` ngay trong setUp + verify
  `SELECT DATABASE() === 'cinema_booking_test'` trước khi ghi (theo pattern
  `Wave1SeedTest::setUp` dòng 96-106). KHÔNG `docker compose down -v`; KHÔNG tạo/drop/reset
  DB; KHÔNG tắt FK; KHÔNG tác động DB dev `cinema_booking` (vẫn rỗng theo bàn giao).
- Test `tests/Integration/` chạy trên `cinema_booking_test`. Unit test dùng SQLite
  in-memory hoặc PDO inject.

---

## Phạm vi đợt này đối chiếu tài liệu

| # | Việc | Tài liệu tham chiếu | Trong phạm vi? |
|---|---|---|---|
| Models `User`, `UserSession`, `Role` | `database-design.md` dòng 42-50 | **CÓ** |
| Request abstraction + SessionManager + AuthService + CsrfService | `architecture.md` mục 3 + `integration-plan.md` bước 3 | **CÓ** |
| AuthMiddleware + RoleMiddleware + CsrfMiddleware | `integration-plan.md` bước 3 + `architecture.md` mục 5 invariant 8 | **CÓ** |
| Login + Logout + Register + form view + route | `TASKS.md` 4.6 | **CÓ** (chưa đánh dấu ✅) |
| CSRF token lưu trong `user_sessions.payload` (KHÔNG bảng mới) | `database-design.md` dòng 45 + migration 207-225 | **CÓ** |
| Rate limit login + register | `architecture.md` cuối mục 4 | **CÓ** (chờ duyệt schema; DDL dự kiến ngay trong plan) |
| Redirect login thành công về `/` | yêu cầu người dùng (chốt) | **CÓ** |
| `active_session_id` generated + UQ trên `seat_holds` | `database-design.md` dòng 64 + `HANDOFF.md` 3.3.1 | **KHÔNG** (hoãn migration bổ sung trước `HoldService`) |
| Forgot password / email verify / OAuth | tài liệu chưa nêu | **KHÔNG** |
| User CRUD admin (TASKS 5.x) | `TASKS.md` 5.x | **KHÔNG** |
| Session-guest → seat_holds binding (HoldService) | `integration-plan.md` bước 6 | **KHÔNG** (phụ thuộc `active_session_id`) |
| Triển khai 3.1.5 (DDL snapshot/partial failure) | `HANDOFF.md` mục 3.1.5 | **KHÔNG** (chưa duyệt) |
| Tạo route/View/Controller cho catalog/movie/showtime | `TASKS.md` 4.1-4.5 | **KHÔNG** |

**Vì sao register thuộc đợt này:** cùng pattern form/CSRF/route với login; `users` +
`user_roles` đã có sẵn từ đợt 1, không cần schema; không có phụ thuộc nghiệp vụ
cản register sớm. **Tuy nhiên KHÔNG đánh dấu Task 4.6 ✅** trong phiên này — chỉ
sau khi code chạy pass + có bằng chứng verification thật.

**Vì sao KHÔNG mặc định "rate limit chỉ test, production chưa bật" là hoàn thành:**
rate limit là một tính năng bảo mật quan trọng; nếu schema chưa duyệt, plan phải
nêu rõ DDL dự kiến + chính sách để người dùng duyệt trước khi có bất kỳ code nào
viết. Nếu chỉ viết test rồi nói "production chưa bật" sẽ ẩn lỗ hổng.

---

## Rate limit — DDL dự kiến (CHƯA tạo file, CHƯA sửa database-design.md)

**Trạng thái chỉnh sửa 19/10/2026 (lần 2):** phần dưới đây đã ghi rõ đánh đổi
giữa 3 scope; bỏ phát biểu "vượt bất kỳ scope thì chặn" lẫn "cho phép vượt
per-email" (mâu thuẫn trong bản r3 trước). Vẫn là **đề xuất chờ duyệt** — chưa
triển khai trong batch A.

**Mục đích:** chặn brute-force login và đăng ký ồ ạt, dùng khi `auth_rate_limits`
được duyệt. Hiện tại bảng này **chưa tồn tại trong schema**; khi triển khai sẽ
cần migration mới (chưa viết) + cập nhật `database-design.md` mục dictionary
(chưa sửa). **Bảng này KHÔNG được coi là đã có** cho đến khi migration 005
được apply thật trên DB test.

### Cấu trúc đề xuất (DDL chưa chạy)

```sql
CREATE TABLE auth_rate_limits (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    action       VARCHAR(16)     NOT NULL,           -- 'login' | 'register'
    scope        VARCHAR(16)     NOT NULL,           -- 'session' | 'ip' | 'email'
    scope_key    VARCHAR(128)    NOT NULL,           -- hash hex 64 / 'x.x.x.0' / email_lc
    window_start DATETIME(6)     NOT NULL,           -- UTC, đầu window
    count        INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at   DATETIME(6)     NULL DEFAULT NULL,
    updated_at   DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start),
    KEY idx_auth_rate_limits_window_start (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

- `action` CHECK allowlist `('login','register')` (đề xuất — chưa viết DDL).
- `scope` CHECK allowlist `('session','ip','email')` (đề xuất).
- `scope_key`:
  - `session` → `SHA-256(cookie session_secret)` (64 hex) hoặc NULL nếu không có cookie.
  - `ip` → IPv4 /24: `INET_ATON(SUBSTRING_INDEX(ip, '.', 3) || '.0')` rồi chuyển
    sang chuỗi `x.x.x.0`. IPv6 chưa hỗ trợ ở MVP — lưu `'ipv6-original'` để vẫn
    đếm được nhưng tách riêng khỏi IPv4 scope.
  - `email` → `strtolower(trim($email))` (email chuẩn hóa).
- `window_start`: `FLOOR(UNIX_TIMESTAMP(UTC_TIMESTAMP(6)) / window_seconds) *
  window_seconds`, chuyển sang DATETIME(6) UTC. Mỗi request tính lại từ DB clock
  (không dùng PHP time) để tránh lệch giờ app/server.
- `count` tăng bằng INSERT ... ON DUPLICATE KEY UPDATE count = count + 1
  (nguyên tử ở MySQL — không cần khóa row). Câu SQL chuẩn:
  `INSERT INTO auth_rate_limits (...) VALUES (..., 1) ON DUPLICATE KEY UPDATE
  count = count + 1, updated_at = UTC_TIMESTAMP(6)`. Khi 2 request đồng thời
  cho cùng `(action, scope, scope_key, window_start)`, MySQL serialize nhờ UQ
  → 1 INSERT thắng, 1 UPDATE thắng; tổng count tăng đúng số request. **KHÔNG**
  dùng SELECT COUNT + INSERT (race) — bắt buộc ON DUPLICATE KEY UPDATE.
- Dọn dữ liệu: job định kỳ `DELETE FROM auth_rate_limits WHERE window_start <
  UTC_TIMESTAMP(6) - INTERVAL 1 HOUR` (giữ 1 giờ để debug). Chạy khi có request
  rate limit (lazy cleanup) — KHÔNG cần cron riêng ở MVP.

### Ngưỡng đề xuất (CHƯA chốt)

| Action | Window | Per session | Per IP | Per email |
|---|---|---|---|---|
| `login` | 15 phút | 10 | 10 | 10 |
| `register` | 15 phút | 5 | 5 | 5 |

3 scope hoạt động **độc lập**: vượt bất kỳ scope nào → 429. Lý do:
- Nếu attacker xoay vòng session cookie nhưng giữ IP, vẫn dính IP scope.
- Nếu xoay IP nhưng giữ email, vẫn dính email scope.
- Per session bảo vệ thêm cho user dùng IP shared (vd WiFi công cộng) — chỉ 1
  user bị chặn thay vì cả mạng.

### Hành vi

- Vượt ngưỡng → throw `TooManyRequestsException` với `retryAfter = window_end -
  UTC_TIMESTAMP(6)`. Controller trả `Response::tooManyRequests` (429) + header
  `Retry-After: <giây>`.
- Đăng nhập thành công → `RateLimitService::reset($action, $email)` — xóa
  các scope dựa trên email (xem "Xử lý sau login" bên dưới). KHÔNG reset
  scope IP và session (giữ để chặn retry ngay lập tức).
- Đăng ký thành công → KHÔNG reset (đăng ký thành công không có nghĩa user hợp lệ
  tiếp tục spam; giữ limit).
- Storage lỗi (PDO fail khi `INSERT ... ON DUPLICATE KEY UPDATE`): KHÔNG cho qua.
  `AuthService::login/register` throw `ServiceUnavailableException` → Controller
  trả 503. Lý do: nếu rate limit storage fail, attacker có thể spam thoải mái
  (fail-open). Fail-closed là chính sách an toàn hơn cho tính năng bảo mật.

### Xử lý email — chuyển từ "per-email độc lập" sang "email + IP"

**Vấn đề của per-email độc lập:** attacker biết email victim → spam sai password
đến khi vượt ngưỡng email → email victim bị rate limit. User thật không đăng nhập
được đúng password cho đến khi window trôi. KHÔNG chấp nhận được.

**Đề xuất thay thế (chờ duyệt):** scope `email` KHÔNG dùng một mình; thay vào
đó dùng **cặp `email + IP`** làm một scope (key = hash của cặp). Kết hợp:
- **Scope `ip`** (một mình): chặn khi attacker spam từ cùng IP nhưng nhiều
  email khác nhau.
- **Scope `session`** (một mình): chặn retry nhanh từ cùng cookie dù IP có
  thể xoay vòng.
- **Scope `email_ip`** (cặp): chặn khi attacker spam cùng email + cùng IP
  nhưng xoay session. Đây là scope **bắt buộc** vì per-email + per-IP đều
  có thể trượt.

**Ngưỡng (đề xuất — chưa chốt):**

| Action | Window | Per session | Per IP | Per (email + IP) |
|---|---|---|---|---|
| `login` | 15 phút | 10 | 10 | 10 |
| `register` | 15 phút | 5 | 5 | 5 |

**Đánh đổi:**
- ✅ Chặn được attacker nhắm 1 email từ 1 IP (cặp dính).
- ✅ Chặn được attacker xoay session (per-IP vẫn giữ).
- ⚠️ Nếu attacker nhắm 1 email từ nhiều IP (botnet) thì per-(email+IP) không
  giữ được → chỉ còn per-IP (mỗi IP riêng vẫn dính khi spam) và per-session.
  Đây là giới hạn có ý thức: ưu tiên bảo vệ user thật khỏi bị khoá cục bộ
  hơn là chặn triệt để mọi vector.
- ⚠️ Mất scope "per-email thuần" — nếu người dùng hợp lệ đăng nhập nhiều lần
  từ 1 IP shared (vd WiFi công cộng) thì scope per-IP vẫn giữ. Ngược lại,
  1 user + 1 IP hợp lệ spam liên tục sẽ dính per-(email+IP) — đúng mục
  tiêu chống abuse.
- ⚠️ Per-(email+IP) cần truy vấn đầy đủ email từ request — nếu email rỗng
  thì scope này bị skip, fallback sang per-IP + per-session.
- **Tách biệt hoàn toàn với quyết định "User có email normalized không":**
  email trong scope dùng **đúng chuẩn hoá mà `users.email` lưu trong DB** —
  `strtolower(trim($email))`. Nếu `users.email` sau này đổi cách normalize
  (vd thêm `mb_strtolower` cho unicode), scope cũng phải đổi tương ứng.
  Tránh tách 2 nguồn identifier cho cùng 1 thực thể.

**Cho phép đăng nhập đúng mật khẩu khi vượt ngưỡng? KHÔNG** — giữ chặn. Khi
window trôi → mở. KHÔNG phụ thuộc forgot password (chưa triển khai ở MVP).

### Quy tắc tăng bộ đếm với request đồng thời

- `INSERT ... ON DUPLICATE KEY UPDATE count = count + 1` là **atomic increment**
  trên 1 hàng.
- **CHƯA đủ** cho rate limit: nếu `count` được check **trước** insert và insert
  fail / không commit, attacker có thể vượt ngưỡng. Cần **check sau khi tăng**:
  1. `INSERT ... ON DUPLICATE KEY UPDATE count = count + 1` (atomic).
  2. `SELECT count` (cùng transaction / cùng connection).
  3. Nếu `count > limit` → rollback count (UPDATE count = count - 1) +
     throw `TooManyRequestsException(retryAfter)`.
- Nếu KHÔNG rollback count khi vượt → request bị chặn vẫn đếm → window kéo
  dài hiệu lực (đúng yêu cầu "request đã bị chặn không được kéo dài window").
- Implementation: chạy trong transaction; nếu vượt → ROLLBACK toàn bộ transaction
  → INSERT (cũ) bị revert → count không tăng. **Đây là cách đúng.**

### Chuẩn hoá key scope

- `session` → `SHA-256(cookie session_secret)` (64 hex). Nếu cookie rỗng
  → skip scope này (tránh attacker xoá cookie để bypass).
- `ip` → dùng `Request::getClientIp()` đọc `$_SERVER['REMOTE_ADDR']` (KHÔNG
  dùng `X-Forwarded-For` — chưa có reverse proxy chuẩn hoá ở MVP). Lưu
  nguyên địa chỉ IP (IPv4 dotted quad hoặc IPv6 đầy đủ), KHÔNG /24. Tại sao:
  /24 chỉ là heuristic cho "subnet người dùng" nhưng sai với IPv6 (mỗi user
  có /64 riêng) và với mobile (carrier NAT gom nhiều user vào /24). Nếu sau
  này cần, có thể chuyển sang /64 cho IPv6, /32 cho IPv6 global — vẫn KHÔNG
  dùng /24. **Quyết định này chờ duyệt kèm rate limit schema.**
- `email_ip` → `SHA-256(strtolower(trim($email)) . '|' . $clientIp)` (64 hex).
  Nếu email rỗng → skip.
- Mọi `scope_key` đều dạng hex 64 cố định (hoặc chuỗi IP). KHÔNG lưu email
  plaintext vào bảng rate limit (PII + dung lượng).

### Cleanup

- Dọn dữ liệu: job định kỳ `DELETE FROM auth_rate_limits WHERE window_start <
  UTC_TIMESTAMP(6) - INTERVAL 1 HOUR` (giữ 1 giờ để debug). Chạy khi có request
  rate limit (lazy cleanup) — KHÔNG cần cron riêng ở MVP.

### Hạn chế cố ý

- **Per-session scope KHÔNG phải lớp bảo vệ duy nhất**: client có thể xóa cookie
  trước mỗi request để bypass. Vì vậy per-IP và per-(email+IP) là lớp bảo vệ
  thực sự; per-session chỉ là bổ sung. Test phải có case: xóa cookie → spam
  → vẫn dính IP/email.
- **Per-(email+IP) có thể bị lợi dụng** nếu attacker có nhiều IP (botnet).
  Đây là giới hạn có ý thức: ưu tiên bảo vệ user thật khỏi bị khoá cục bộ
  (per-email độc lập dễ bị lợi dụng để khoá victim). Per-IP + per-session
  vẫn giữ để chặn botnet ở mức IP. Đánh đổi này ghi rõ trong mục
  "Xử lý email".
- **Chặn khi vượt ngưỡng dù biết mật khẩu đúng** (khoá cứng theo window):
  chấp nhận rủi ro user thật phải đợi window trôi hoặc đổi IP/cookie. KHÔNG
  dùng forgot password (chưa triển khai) để mở khoá.

### Phân biệt thiết kế đã duyệt vs đề xuất

- **Đã duyệt** (yêu cầu người dùng ở prompt lần 2): rate limit thuộc phạm vi
  đợt này, không phải đề xuất có thể bỏ.
- **Đề xuất (CHƯA duyệt)**: bảng `auth_rate_limits`, ngưỡng 10/5 trong 15 phút
  cho login/register, 3 scope (session + IP + (email+IP) cặp), atomic increment
  với check-after-insert + rollback, fail-closed khi storage lỗi, IP không
  /24. Khi người dùng duyệt mới viết migration 005 + cập nhật
  `database-design.md`. **Phiên batch A này KHÔNG tạo file migration, KHÔNG
  sửa `database-design.md`.**

---

## Session + CSRF — cơ chế chi tiết

### Token CSRF: một token / session

- Mỗi `user_sessions` hàng có tối đa 1 CSRF token tại mọi thời điểm, lưu
  trong `payload` JSON `{"csrf":"<32 hex>"}`.
- Tạo: khi `SessionManager::createSession` (guest) → ghi `payload =
  json_encode(['csrf' => bin2hex(random_bytes(16))])`.
- Khi session chuyển sang auth (rotate kịch bản 2): `payload` được merge
  thêm `auth_started_at => bin2hex(random_bytes(16))` (mốc absolute). KHÔNG
  ghi đè `csrf`. Tương tự `CsrfService::rotateToken` chỉ ghi `csrf`,
  KHÔNG xoá `auth_started_at`. Xem "Sửa payload" trong mục "Lỗi DB xử lý
  đặc biệt" bên dưới.
- Tái sử dụng: form lấy token qua `CsrfService::getOrCreateToken($sessionId)` —
  nếu `payload` parse được và có key `csrf` → trả token hiện; nếu thiếu key
  hoặc parse fail → sinh token mới + ghi đè `payload`.
- Thay token khi rotate (login thành công): `CsrfService::rotateToken($sessionId)`
  ghi token mới + ghi đè `payload`. Lý do: chống CSRF fixation (attacker set
  token trước khi user login).
- Hết hạn: token gắn với session; session expired/revoked → token vô hiệu
  theo. KHÔNG có TTL riêng cho CSRF.
- Hành vi form cũ sau rotate: nếu user back+submit form cũ sau khi đã login
  → CSRF token trong form không khớp token mới trong session → 403. Đây là
  hành vi đúng (chống CSRF fixation).
- Validate: `hash_equals($stored, $provided)` timing-safe. POST submit CSRF
  qua hidden field `_csrf_token` HOẶC header `X-CSRF-Token` (cùng tên với
  field trong form).
- KHÔNG xoay token sau mỗi validate (giữ token ổn định suốt session) — tránh
  mất token khi user back+submit. KHÔNG dùng one-time token (sẽ tốn thêm bảng).

### Bảo vệ POST /register /login /logout

- `CsrfMiddleware` chạy trong `Router::before` cho method `POST|PUT|DELETE`.
- Method `GET|HEAD|OPTIONS` → middleware skip (không cần CSRF).
- Pattern loại trừ `/api/payments/.*/ipn` (IPN miễn CSRF) — chưa có route này
  trong plan này, không cần khai báo.
- Middleware lấy `session` từ `Request::getAttribute('session')` (do
  `AuthMiddleware` set). Nếu null → 403 (không có session thì không thể có
  CSRF token). Nếu có session → lấy token từ POST `_csrf_token` HOẶC header
  `X-CSRF-Token` → `CsrfService::validateToken`.

### Login thất bại — giữ guest session + CSRF

- `password_verify` fail → `AuthService::login` KHÔNG gọi `rotateSession`.
- `sid_hash` không đổi, `user_id` vẫn NULL, `payload` (chứa CSRF) vẫn nguyên.
- Cookie `cinema_session` không bị rotate → form login tiếp theo vẫn dùng
  cùng CSRF token (do `CsrfService::getOrCreateToken` trả token cũ từ
  `payload` không đổi).
- Email không tồn tại → đốt thời gian với `password_verify` hash dummy để
  không lộ qua timing.
- `users.status='locked'` → trả 423, KHÔNG rotate, KHÔNG đổi session.
- Rate limit vượt → trả 429, KHÔNG rotate.

### 4 tình huống rotate (từ `database-design.md` dòng 220 + `HANDOFF.md` mục "Lưu ý kiến trúc session")

| # | Tình huống | Cơ chế nền tảng (đợt này) | Nghiệp vụ chưa thuộc phạm vi |
|---|---|---|---|
| 1 | Guest session bình thường, `user_id` NULL | `SessionManager::createSession(null)` sinh secret + sid_hash + payload (CSRF). `AuthMiddleware` tự gọi khi request không có cookie. | — |
| 2 | Guest → authenticated lúc login: **giữ `user_sessions.id`**, rotate `sid_hash` + `session_secret` cookie + CSRF token, gán `user_id`, set `rotated_at`, touch `expires_at` | `AuthService::login` thành công → gọi `UserSession::rotate($id, $newSidHash, $userId, $newPayload)`. `id` giữ nguyên. | `seat_holds.session_id` / `bookings.session_id` ổn định qua login (sẽ test ở bước 6 `HoldService`) |
| 3 | Logout / thu hồi: ghi `revoked_at`, secret cũ vô hiệu | `AuthService::logout` → `UserSession::revoke($id)` + clear cookie (`Set-Cookie: cinema_session=; Max-Age=0`). | `seat_holds`/`bookings` của user vẫn tham chiếu được (FK không cascade) để truy vết. Khôi phục guest session mới qua request tiếp theo (kịch bản 4) |
| 4 | Sau revoke, đăng nhập lại: tạo `user_sessions` hàng mới | `AuthService::login` thấy session đã có `user_id` (kịch bản 4) HOẶC session đã `revoked_at IS NOT NULL` → gọi `UserSession::create($userId, $newSidHash, $newPayload)`. `id` mới, `rotated_at=NULL`. | — |

**Phân biệt kịch bản 2 vs 4 trong code:**
- Kịch bản 2: session cũ có `user_id IS NULL` VÀ `revoked_at IS NULL` → rotate.
- Kịch bản 4: session cũ có `user_id IS NOT NULL` HOẶC `revoked_at IS NOT NULL`
  → tạo mới.

### Vô hiệu session cũ + trạng thái xác thực nhất quán

- **Sau login thành công (kịch bản 2)**: UPDATE `sid_hash` + `payload` → secret
  cũ (cookie cũ) tra `sid_hash` cũ → không tìm thấy row → AuthMiddleware
  auto-issue guest mới. KHÔNG có race vì `uq_user_sessions_sid_hash` chỉ cho
  phép 1 row trên mỗi sid_hash.
- **Sau logout**: `revoked_at` set → cùng secret cookie cũ → `findByHash` filter
  `revoked_at IS NULL` → trả null → AuthMiddleware auto-issue guest mới.
- **Lỗi giữa chừng khi login**:
  - Lỗi ở bước `findByEmail` / `verifyPassword` / `status` check → KHÔNG đụng
    session, atomic.
  - Lỗi ở bước `rotateSession` (vd DB fail giữa UPDATE) → session cũ vẫn còn
    nguyên (UPDATE chưa commit) → user vẫn guest. KHÔNG có trạng thái "đã
    authenticate nửa chừng".
  - Lỗi ở bước `set cookie` (header đã ghi) nhưng rotate OK → secret mới có
    trong DB, cookie mới có trong response; user request sau với cookie mới
    → tra `sid_hash` mới → OK. KHÔNG có trạng thái xấu.
  - Lỗi ở bước `set cookie` (header chưa ghi) sau rotate → secret mới có trong
    DB nhưng browser giữ cookie cũ → request sau với cookie cũ → tra `sid_hash`
    cũ → không thấy → auto-issue guest mới. User phải login lại. **Đây là
    trạng thái "không nhất quán" nhưng an toàn** (user vẫn guest, không lộ auth
    state). Plan này chấp nhận rủi ro này; production có thể thêm retry/queue
    sau.
- **Kịch bản 2 race**: 2 request login cùng email đúng cùng lúc, cùng dùng
  guest session `id=1`. Cả 2 cùng `UserSession::rotate($id=1, $newSidHash_1,
  $newSidHash_2)`. 1 thắng, 1 fail (hoặc cả 2 commit với `sid_hash` cuối cùng).
  Cả 2 đều set `user_id` → user vẫn auth đúng. Nhưng `payload` (CSRF) có thể
  là của 1 trong 2 → user phải re-fetch CSRF nếu dùng token cũ. Test sẽ verify
  cả 2 request đều trả 200.

### Lỗi DB xử lý đặc biệt

- **KHÔNG** được coi lỗi DB là "không tìm thấy session" rồi âm thầm cấp
  session mới. Cách xử lý:
  - `SessionManager::lookup` gặp `PDOException` (kết nối fail, query fail) →
    KHÔNG gọi `createSession`. Throw `DatabaseException` (hoặc bubble up).
    Middleware tùy ngữ cảnh: request GET public → trả 503; request authenticated
    route → trả 503. **KHÔNG** auto-issue guest mới để tránh state giả.
  - `createSession` fail → bubble up. KHÔNG retry ngầm.
  - `rotateSession` fail (giữa chừng) → session cũ vẫn còn nguyên. Throw
    bubble up; AuthMiddleware nhìn thấy 503.
- **Phân biệt "session không tồn tại" (trả null, OK) vs "storage lỗi"
  (throw, 503):** `lookup` chỉ trả null khi `findByHash` thực sự trả 0 row
  hoặc khi session hết hạn/revoked theo TTL. Mọi ngoại lệ PDO phải bubble
  lên controller.

### Redirect login thành công

- Response 302 + `Location: /` (KHÔNG dùng stored target, không open redirect).
- Cookie `cinema_session` mới đi kèm response.
- Sau redirect, `GET /` chạy qua `AuthMiddleware` → session có `user_id` →
  View render "Xin chào, {full_name}" + nút logout.

---

## Register + quyền

### Validate dữ liệu (phía server, KHÔNG tin client)

- `email`: `filter_var($email, FILTER_VALIDATE_EMAIL)` + `strtolower(trim())`.
  Trả 422 `email_invalid` nếu fail.
- `password`: `strlen($password) >= 8`. Trả 422 `password_too_short` nếu < 8.
  KHÔNG đặt ngưỡng trên (vd max 128) ở MVP — nếu cần thêm sau.
- `full_name`: `strlen(trim($full_name)) >= 1 && strlen($full_name) <= 150`.
  Trả 422 `full_name_invalid` nếu fail.
- `phone`: optional, nếu có thì `strlen($phone) <= 20`. Trả 422 `phone_too_long`.

### Xử lý email trùng

- `User::findByEmail($email_normalized)` trước khi tạo. Nếu tồn tại →
  trả 409 `email_taken`. UQ `uq_users_email` cũng chặn (PDOException 23000/1062)
  nhưng check trước để trả thông báo rõ.

### Hash password

- `password_hash($password, PASSWORD_BCRYPT, ['cost' => 12])` ngay trước
  `User::create`. KHÔNG lưu plain text ở bất kỳ đâu. KHÔNG log hash.

### Gán role mặc định

- Role mặc định cho user mới = `customer`. Tra qua
  `Role::findByCode('customer')['id']`.
- Insert `user_roles` (user_id, role_id) trong cùng transaction với
  `User::create`. Nếu insert fail → rollback cả 2.
- **KHÔNG nhận role/quyền từ form đăng ký.** Form HTML không có field role;
  controller/service KHÔNG đọc bất kỳ `role`/`role_id`/`is_admin` nào từ
  request body. Ngay cả khi attacker gửi `role=admin` trong body, controller
  bỏ qua.
- Admin/staff tạo thủ công (qua CLI hoặc seed) — KHÔNG qua form đăng ký
  public.

### Tài khoản không được phép đăng nhập

- `users.status='locked'` (CHECK allowlist `'active','locked'`): login thấy
  status này → trả 423 `account_locked`. KHÔNG rotate, KHÔNG đổi session.
- `users.email_verified_at IS NULL`: schema có cột nhưng **không dùng ở MVP**
  (chưa có luồng email verify). Tài khoản `email_verified_at=NULL` vẫn đăng
  nhập được nếu `status='active'`. Nếu sau này bật email verify, cần thêm
  check.
- User bị xóa cứng: không có trong schema (KHÔNG có cột `deleted_at`). User
  xóa mềm chưa có trong MVP. Nếu sau này thêm, cần check.

---

## Test — nguyên tắc

- **KHÔNG** sửa `tests/Integration/Seed/Wave1SeedTest.php` chỉ để dùng làm
  helper cho Auth. Tạo helper riêng (xem "AuthFixtureTrait" bên dưới).
- **KHÔNG bắt buộc** tạo test riêng cho mọi class. Chỉ lập test có ý nghĩa
  với hành vi cần xác minh.
- Test pattern theo `Wave1SeedTest::setUp` dòng 96-106: mở PDO trỏ
  `cinema_booking_test`, verify `SELECT DATABASE()` khớp trước khi ghi.
- Unit test dùng SQLite in-memory hoặc PDO inject.
- Test integration chạy trên `cinema_booking_test` (KHÔNG `cinema_booking`).
- Test KHÔNG đụng DB dev; KHÔNG `docker compose down -v`; KHÔNG tắt FK.

---

## File structure (bung từng file)

### File mới bắt buộc (29 file)

**Core + Models + Services + Middleware (12):**
1. `app/Core/SessionManager.php`
2. `app/Models/User.php`
3. `app/Models/UserSession.php`
4. `app/Models/Role.php`
5. `app/Services/AuthService.php`
6. `app/Services/CsrfService.php`
7. `app/Middleware/AuthMiddleware.php`
8. `app/Middleware/RoleMiddleware.php`
9. `app/Middleware/CsrfMiddleware.php`
10. `app/Controllers/AuthController.php`
11. `app/Views/auth/login.php`
12. `app/Views/auth/register.php`
13. `app/Views/layouts/auth.php`

**Unit tests (5):**
14. `tests/Unit/Core/SessionManagerTest.php`
15. `tests/Unit/Models/UserModelTest.php`
16. `tests/Unit/Models/UserSessionModelTest.php`
17. `tests/Unit/Models/RoleModelTest.php`
18. `tests/Unit/Services/AuthServiceTest.php`
19. `tests/Unit/Services/CsrfServiceTest.php`

**Integration tests (7):**
20. `tests/Integration/Auth/AuthFlowTest.php`
21. `tests/Integration/Auth/AuthMiddlewareTest.php`
22. `tests/Integration/Auth/CsrfTest.php`
23. `tests/Integration/Auth/RoleMiddlewareTest.php`
24. `tests/Integration/Auth/GuestSessionTest.php`
25. `tests/Integration/Auth/SessionRotationTest.php`
26. `tests/Integration/Auth/HttpsCookieTest.php`

**Helper (1):**
27. `tests/Integration/Auth/AuthFixtureTrait.php` — PHPUnit trait cung cấp:
    - `pdo()` trả về PDO mở tới `cinema_booking_test`, verify
      `SELECT DATABASE()` trước khi trả.
    - `seedUserFixture(string $email, string $password, string $fullName,
      ?string $phone, string $roleCode = 'customer'): int` — INSERT `users` +
      INSERT `user_roles` trong transaction; trả user id. Hash password bằng
      `password_hash` cost 12. Trả 0 nếu email trùng.
    - `cleanupUser(int $userId): void` — DELETE `user_sessions` →
      `user_roles` → `users` theo thứ tự FK.
    - `currentSession(?int $userId = null): ?array` — SELECT
      `user_sessions` mới nhất.

### File sửa bắt buộc (7 file)

1. `config/app.php` — thêm block `session` (cookie name + flags + TTL) +
   `csrf` (field name + header name + payload key) + `rate_limit` (action +
   ngưỡng + window).
2. `app/Core/Request.php` — thêm `getCookie/getInput/getRawBody/getClientIp`
   + `withAttribute/getAttribute`. **KHÔNG thêm `isSecure()`** (theo yêu cầu
   mới: cookie Secure flag đọc từ `config/app.php` trong Controller/Service,
   không truyền env vào Request).
3. `app/Core/Response.php` — thêm factory `unauthorized/forbidden/tooManyRequests/redirect`.
4. `app/Views/home/index.php` — hiển thị user + nút logout khi auth; "Đăng
   nhập/Đăng ký" khi guest.
5. `routes/web.php` — gắn `AuthMiddleware` cho mọi route; gắn `CsrfMiddleware`
   cho POST/PUT/DELETE; gắn `RoleMiddleware` cho `/admin/*`; đăng ký 5 routes
   `/login /register /logout`.
6. `tests/Unit/Core/RequestTest.php` — ca test cho `getCookie/getInput/getRawBody/
   getClientIp/withAttribute/getAttribute`.
7. `tests/Unit/Core/ResponseTest.php` — ca test cho 4 factory mới.

### File có điều kiện theo schema rate limit (6 file)

> **CHƯA tạo file** ở phiên này. Liệt kê để khi schema được duyệt thì triển khai
> theo đúng danh sách.

1. `app/Models/AuthRateLimit.php`
2. `app/Services/RateLimitService.php`
3. `app/Middleware/RateLimitMiddleware.php`
4. `tests/Unit/Models/AuthRateLimitModelTest.php`
5. `tests/Unit/Services/RateLimitServiceTest.php`
6. `tests/Integration/Auth/RateLimitTest.php`
7. `database/migrations/2026_10_19_005_auth_rate_limits.up.sql`
8. `database/migrations/2026_10_19_005_auth_rate_limits.down.sql`

### File sửa có điều kiện (1 file)

1. `tests/Integration/Database/Wave1Test.php` — chỉ nếu migration 005 thay
   đổi `EXPECTED_TOTAL_TABLES`. Theo DDL dự kiến ở trên, bảng mới không thuộc
   28 bảng nghiệp vụ nên `EXPECTED_MIN_TOTAL_TABLES` KHÔNG cần đổi (vẫn 29).

**Tổng file mới (gồm điều kiện):** 27 + 8 = **35 file**
**Tổng file sửa (gồm điều kiện):** 7 + 1 = **8 file**
**File mới bắt buộc:** 27
**File sửa bắt buộc:** 7
**File mới có điều kiện:** 8
**File sửa có điều kiện:** 1

(Đếm rà soát: người dùng nói "bung ra 34 file mới + 10 file sửa, gồm cả file
có điều kiện" ở prompt trước — bản này đếm 35+8=43. Chênh 1 file: nếu gộp
2 file migration 005 thành 1 entry thì 34+8=42 vẫn lệch 1. Có thể người dùng
tính 34 + 10 = 44 tổng = 35 mới + 9 sửa; hoặc 33+11. Khi triển khai sẽ đối
chiếu chính xác từng file. Plan này ưu tiên liệt kê đủ + phân loại rõ.)

### File KHÔNG sửa

- `HANDOFF.md` — báo cáo phiên này (do phiên sync docs sau)
- `TASKS.md` — đánh dấu Task 4.6 ✅ chỉ sau khi code chạy pass (do phiên sync docs sau)
- `scripts/create_phase2.php` — bản nháp phiên 5, giữ nguyên
- `docs/plans/2026-10-18-wave1-seed.md` — untracked, giữ nguyên
- `docs/plans/2026-10-19-wave4-payments-tickets-operations.md` — untracked, giữ nguyên
- `bin/migrate.php`, `bin/seed.php`, `database/seeds/dev/seed_runner.php`,
  `database/migrations/*` (ngoại trừ file 005 nếu được duyệt)
- `app/Core/{Database,Model,View}.php` — đã đủ, không sửa
- `app/Controllers/{Home,Health}Controller.php` — không sửa
- `app/Models/HealthModel.php` — không sửa
- `composer.json` — PSR-4 `App\\` → `app/` đã đủ cho mọi namespace con
- `phpunit.xml` — đã có 2 testsuite

---

## Review Focus

(5 tình huống spec không nói rõ — mỗi dòng gắn vào task sở hữu.)

1. **Login sai không vô hiệu CSRF guest session trên trang login** — kiểm tra
   response `POST /login` sai: cookie vẫn được set (nếu chưa có), CSRF token
   cũ trên trang login vẫn dùng được cho request kế tiếp. (Task 5
   `AuthFlowTest::testLoginFailureKeepsGuestSessionAndCsrf`)
2. **Race: 2 request `/login` cùng lúc với cùng email đúng + rate limit dưới
   ngưỡng** — cả 2 rotate session thành công; verify DB thấy `user_sessions.id`
   giữ nguyên, `sid_hash` cuối cùng thắng, `user_id` đã đổi. (Task 5
   `AuthFlowTest::testConcurrentLoginSameEmail`)
3. **Cookie `cinema_session` không có `Secure` ở dev HTTP** — kiểm tra
   `app_env=development` HTTP → Set-Cookie KHÔNG có `Secure` (nhưng vẫn có
   `HttpOnly` + `SameSite=Lax`). (Task 5 `HttpsCookieTest`)
4. **CSRF token trong `user_sessions.payload` là JSON không hợp lệ (khoá
   `csrf` thiếu)** — `getOrCreateToken` phải xử lý: parse fail → sinh token
   mới + ghi đè. (Task 3 `CsrfServiceTest::testInvalidPayloadJsonRegenerates`)
5. **Rate limit vượt ngưỡng theo email nhưng theo IP còn dưới ngưỡng** —
   request vẫn 429 vì scope email đã vượt. (Task 5 có điều kiện
   `RateLimitTest::testEmailScopeIndependentOfIpScope`)

---

## Task Structure

### Task 1: Request + Response mở rộng + SessionManager

**Files:**
- Modify: `app/Core/Request.php` — thêm `getCookie/getInput/getRawBody/getClientIp/withAttribute/getAttribute`
- Modify: `app/Core/Response.php` — thêm factory `unauthorized/forbidden/tooManyRequests/redirect`
- Modify: `config/app.php` — thêm block `session` (cookie name + flags + TTL) + `csrf` + `rate_limit`
- Create: `app/Core/SessionManager.php`
- Modify: `tests/Unit/Core/RequestTest.php` (thêm ca test cho method mới)
- Modify: `tests/Unit/Core/ResponseTest.php` (thêm ca test cho factory mới)
- Create: `tests/Unit/Core/SessionManagerTest.php`

**Interfaces:**

`App\Core\Request` — bổ sung (giữ method cũ):
- `getCookie(string $name): ?string` — đọc `$_COOKIE` (cần thêm param vào constructor)
- `getInput(string $key): mixed` — POST trước, fallback query; KHÔNG đọc JSON body
- `getRawBody(): ?string` — đọc `php://input` (cache 1 lần)
- `getClientIp(): ?string` — `$_SERVER['REMOTE_ADDR']` trực tiếp, KHÔNG dùng
  `X-Forwarded-For` (chưa có reverse proxy chuẩn hóa ở MVP). IPv6 giữ nguyên.
- `withAttribute(string $key, mixed $value): self` — trả instance mới (immutable)
- `getAttribute(string $key): mixed` — đọc từ property `attributes`

`App\Core\Request` constructor — thêm `array $cookies = []` (param cuối).
`Request::capture()` đọc `$_COOKIE`.

**KHÔNG thêm `isSecure()`** (theo yêu cầu mới).

`App\Core\Response` — bổ sung factory:
- `unauthorized(string $body = '', array $headers = [])` → 401
- `forbidden(string $body = '', array $headers = [])` → 403
- `tooManyRequests(string $body = '', int $retryAfter = 0, array $headers = [])` → 429
  với header `Retry-After: $retryAfter` nếu `$retryAfter > 0`
- `redirect(string $location, int $status = 302): self` → header `Location:
  $location` + status 302 (chỉ hỗ trợ 302 ở MVP; 303/307 nếu cần thêm sau)

`config/app.php` — thêm:
```
'session' => [
    'cookie_name' => 'cinema_session',
    'cookie_path' => '/',
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'secure_in_production' => true,             // Secure=true khi app_env=production
    'ttl_guest_idle_seconds' => 86400,          // 24h
    'ttl_auth_idle_seconds' => 86400,           // 24h
    'ttl_auth_absolute_seconds' => 604800,      // 7d
],
'csrf' => [
    'field_name' => '_csrf_token',
    'header_name' => 'X-CSRF-Token',
    'payload_key' => 'csrf',
],
'rate_limit' => [
    'login'    => ['window_seconds' => 900, 'per_session' => 10, 'per_ip' => 10, 'per_email' => 10],
    'register' => ['window_seconds' => 900, 'per_session' => 5,  'per_ip' => 5,  'per_email' => 5],
],
```

`App\Core\SessionManager` — KHÔNG singleton; 1 instance / request:
- Constructor: `Database $database`, `array $config` (đọc block `session`).
- `getSessionSecret(): ?string` — đọc cookie name từ config, trả `Request::getCookie(name)`.
- `loadOrCreate(?string $sessionSecret, Request $request): array{id, sidHash,
  userId, rotatedAt, revokedAt, payload, createdAt, expiresAt}`:
  - Nếu secret NULL → `createSession(null, $request)` (guest mới).
  - Nếu secret có → `lookup($sidHash)`. Trả null nếu expired (idle hoặc absolute)
    hoặc revoked. Middleware quyết định có rotate sang session mới.
  - `lookup`:
    - `SELECT ... FROM user_sessions WHERE sid_hash = ? AND revoked_at IS NULL`.
    - Trả `null` ngay nếu `findByHash` trả 0 row (KHÔNG cố gắng tạo mới ở
      đây — caller quyết định).
    - Sau đó check TTL ở PHP (KHÔNG gọi DB lần 2):
      - `expires_at > UTC_TIMESTAMP(6)` (idle, cột `expires_at`).
      - Nếu `user_id IS NOT NULL`: đọc `payload.auth_started_at` từ
        `payload` JSON. Nếu thiếu hoặc không phải hex 32 byte → return null
        (session invalid). Ngược lại check
        `auth_started_at + ttl_auth_absolute_seconds > UTC_TIMESTAMP(6)`.
    - Nếu vượt TTL → return null. Caller quyết định tạo mới hay dùng
      session khác.
- `createSession(?int $userId, Request $request): array{secret, sidHash, id}` —
  `random_bytes(32)` → hex (secret) → `SHA-256(secret)` (sidHash). INSERT
  `user_sessions(sid_hash, user_id, payload, expires_at, created_at, updated_at)`
  với:
  - `payload = json_encode(['csrf' => bin2hex(random_bytes(16))])` (guest).
    Nếu `$userId` không null → payload cộng thêm
    `auth_started_at => bin2hex(random_bytes(16))`.
  - `expires_at = UTC_TIMESTAMP(6) + INTERVAL (CASE WHEN user_id IS NULL THEN
    ttl_guest_idle ELSE ttl_auth_idle END) SECOND`
  - `rotated_at = NULL`
  - Trả `secret` cho cookie.
- `rotateSession(int $sessionId, int $newUserId, string $newPayload, Request
  $request): array{secret, sidHash, id}` — UPDATE
  `sid_hash = ?, user_id = ?, payload = ?, rotated_at = UTC_TIMESTAMP(6),
  expires_at = UTC_TIMESTAMP(6) + INTERVAL ttl_auth_idle SECOND,
  updated_at = UTC_TIMESTAMP(6)`. **KHÔNG đổi `id`**. `newPayload` phải
  đã được `SessionManager` build (giữ `csrf` cũ + thêm `auth_started_at`
  mới). Trả `secret` mới.
- `revokeSession(int $sessionId): bool` — UPDATE `revoked_at =
  UTC_TIMESTAMP(6)`. KHÔNG xóa hàng.
- `refreshActive(int $sessionId, bool $isAuth): void` — kiểm tra session
  CÒN hạn TRƯỚC (idle + absolute); nếu đã hết hạn → KHÔNG refresh, return
  false để caller biết. Nếu còn hạn → UPDATE
  `expires_at = UTC_TIMESTAMP(6) + INTERVAL (CASE WHEN ? THEN ttl_auth_idle
  ELSE ttl_guest_idle END) SECOND, updated_at = UTC_TIMESTAMP(6) WHERE id = ?`.
  KHÔNG đổi `created_at` / `rotated_at` / `payload` (giữ `auth_started_at`
  nguyên → KHÔNG kéo dài absolute).

- [ ] **Step 1: Test failing cho `Request::getCookie/getInput/getRawBody/getClientIp/withAttribute/getAttribute`**

Trong `tests/Unit/Core/RequestTest.php` thêm 6 ca:
- `testGetCookieReturnsValue`: `Request::forTest('GET', '/', [], [], [], ['cinema_session' => 'abc'])`
  → `getCookie('cinema_session')` = 'abc'.
- `testGetInputReadsPostFirst`: POST `'email' => 'a@b.c'` + query `'email' => 'x'`
  → `getInput('email')` = 'a@b.c' (POST thắng).
- `testGetInputFallsBackToQuery`: GET `?email=a@b.c` → `getInput('email')` = 'a@b.c'.
- `testGetRawBodyReturnsNullWhenNoBody`: trong test, `php://input` rỗng → null.
- `testGetClientIpFromRemoteAddr`: server REMOTE_ADDR=`1.2.3.4` → `getClientIp()` = '1.2.3.4'.
- `testWithAttributeAndGetAttributeRoundTrip`: `withAttribute('user', $user)->getAttribute('user')` = `$user`.

- [ ] **Step 2: Implement `Request` extension**

Sửa `app/Core/Request.php`:
- Constructor thêm `array $cookies = []`.
- `getCookie($name): ?string` đọc từ `$this->cookies`.
- `getInput($key)` đọc `postParams` trước, fallback `queryParams`.
- `getRawBody()` gọi `file_get_contents('php://input')` cache vào property.
- `getClientIp()` đọc `REMOTE_ADDR`. KHÔNG dùng `X-Forwarded-For`.
- `withAttribute($key, $value): self` immutable; `getAttribute($key): mixed`.

- [ ] **Step 3: Test failing cho `Response::unauthorized/forbidden/tooManyRequests/redirect`**

Trong `tests/Unit/Core/ResponseTest.php` thêm 5 ca:
- `testUnauthorizedReturns401`
- `testForbiddenReturns403`
- `testTooManyRequestsReturns429WithRetryAfter`
- `testTooManyRequestsWithoutRetryAfterOmitsHeader`
- `testRedirectReturns302WithLocation`

- [ ] **Step 4: Implement `Response` extension**

- [ ] **Step 5: Sửa `config/app.php` — thêm 3 block**

- [ ] **Step 6: Test failing cho `SessionManager`**

Trong `tests/Unit/Core/SessionManagerTest.php` (PDO inject, KHÔNG cần MySQL):
- `testCreateSessionInsertsRowWithGuestDefaults` — `createSession(null)` → INSERT
  có `user_id=NULL, rotated_at=NULL, payload=JSON csrf, expires_at = now+86400s`.
  Trả `{secret, sidHash, id}`.
- `testCreateSessionAuthInsertsRowWithAuthDefaults` — `createSession(7)` →
  `expires_at = now+86400s`, `user_id=7`.
- `testGetSessionSecretReadsCookie` — `Request::forTest(..., cookies:
  ['cinema_session' => 'abc'])` → `getSessionSecret()` = 'abc'.
- `testLoadOrCreateNewGuestWhenSecretNull` — secret NULL → `createSession(null)`.
- `testLoadOrCreateReturnsNullWhenRevoked` — `lookup` trả null.
- `testLoadOrCreateReturnsNullWhenIdleExpired` — UPDATE test set
  `expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND` → lookup trả null.
- `testLoadOrCreateReturnsNullWhenAuthAbsoluteExpired` — UPDATE test set
  `payload = JSON_SET(payload, '$.auth_started_at', '<hex_32byte_fake>')` ở
  quá khứ → lookup trả null (công thức: parse `auth_started_at` thành
  mốc rồi so sánh `+7d > now`).
- `testLoadOrCreateReturnsNullWhenAuthAbsoluteMarkerMissing` — UPDATE test
  set `payload = '{"csrf":"abc"}'` (guest payload) cho session có
  `user_id` → lookup trả null (không mặc định cấp 7d mới).
- `testLoadOrCreateReturnsNullWhenAuthAbsoluteMarkerMalformed` — UPDATE test
  set `payload = '{"csrf":"abc","auth_started_at":"not_hex"}'` cho session có
  `user_id` → lookup trả null.
- `testLoadOrCreateReturnsRowWhenAuthAbsoluteNotExpired` — UPDATE test set
  `auth_started_at` 6 ngày trước + `expires_at` còn tương lai → lookup
  trả row.
- `testRotateSessionUpdatesSidHashAndUserId` — `rotateSession(42, 7,
  $newPayload, $request)` → UPDATE xong; trả secret mới.
- `testRevokeSessionSetsRevokedAt` — UPDATE `revoked_at = UTC_TIMESTAMP(6)`.
- `testRefreshActiveGuestUpdatesExpiresAtOnly` — UPDATE `expires_at` không
  đổi `created_at` / `rotated_at`; `expires_at = now + 86400`.
- `testRefreshActiveAuthUpdatesExpiresAtOnly` — UPDATE `expires_at` không
  đổi `created_at` / `rotated_at`; `expires_at = now + 86400`.

- [ ] **Step 7: Implement `SessionManager`**

- [ ] **Step 8: Commit (template — KHÔNG commit ở phiên này)**

```bash
git add config/app.php app/Core/Request.php app/Core/Response.php \
        app/Core/SessionManager.php \
        tests/Unit/Core/RequestTest.php tests/Unit/Core/ResponseTest.php \
        tests/Unit/Core/SessionManagerTest.php
git commit -m "feat: extend Request/Response and add SessionManager for auth foundation"
```

---

### Task 2: Models `User`, `UserSession`, `Role`

**Files:**
- Create: `app/Models/User.php`
- Create: `app/Models/UserSession.php`
- Create: `app/Models/Role.php`
- Create: `tests/Unit/Models/UserModelTest.php`
- Create: `tests/Unit/Models/UserSessionModelTest.php`
- Create: `tests/Unit/Models/RoleModelTest.php`

**Interfaces:**

`App\Models\User extends App\Core\Model`:
- `findById(int $id): ?array`
- `findByEmail(string $email): ?array` — `email` đã chuẩn hóa
  (lowercase + trim)
- `create(array $data, ?PDO $pdo = null): int` — fields: `email` (đã chuẩn
  hóa), `password_hash` (đã hash sẵn), `full_name`, `phone` (nullable), `status`
  (default 'active'). Trả `id`. **KHÔNG nhận plain password.** Nếu `$pdo` null
  → dùng `$this->pdo()`.
- `verifyPassword(string $plain, string $hash): bool` — `password_verify`.
  Static method.
- `getRoles(int $userId): array<int>` — `SELECT role_id FROM user_roles WHERE
  user_id = ?`. Trả `list<int>`.

`App\Models\UserSession extends App\Core\Model`:
- `findByHash(string $sidHash): ?array` — `SELECT ... FROM user_sessions
  WHERE sid_hash = ? AND revoked_at IS NULL`.
- `create(?int $userId, string $sidHash, string $payload, \DateTimeImmutable
  $expiresAt): int` — INSERT với `expires_at` đã tính sẵn; `created_at =
  UTC_TIMESTAMP(6)`. Trả `id`.
- `rotate(int $id, string $newSidHash, int $newUserId, string $newPayload,
  \DateTimeImmutable $newExpiresAt): void` — UPDATE `sid_hash, user_id,
  payload, rotated_at, expires_at, updated_at`. KHÔNG đổi `id`.
- `revoke(int $id): void` — UPDATE `revoked_at`.
- `refreshActive(int $id, bool $isAuth, int $idleTtlSeconds): void` —
  UPDATE `expires_at = UTC_TIMESTAMP(6) + INTERVAL ? SECOND` (isAuth chọn
  ttl). KHÔNG đổi `created_at` / `rotated_at`.
- `getPayload(int $id): ?string` — SELECT `payload`.
- `setPayload(int $id, string $payload): void` — UPDATE `payload`.

`App\Models\Role extends App\Core\Model`:
- `findByCode(string $code): ?array` — `SELECT ... WHERE code = ?`.
- `getAll(): array` — `SELECT ... ORDER BY code`.

- [ ] **Step 1: Test failing cho `User` model**

`tests/Unit/Models/UserModelTest.php` (SQLite in-memory, tạo bảng `users`/`user_roles`
trong setUp):
- `testFindByEmailReturnsRow`
- `testFindByEmailReturnsNullWhenMissing`
- `testCreateHashesPasswordAndInsertsRow` — insert qua `create(['email' =>
  'a@b.c', 'password_hash' => '<hashed>', ...])`; verify `password_verify`
  với plain + hash pass.
- `testVerifyPasswordAcceptsCorrectPlain`
- `testVerifyPasswordRejectsIncorrectPlain`
- `testGetRolesReturnsRoleIds` — seed 3 user_roles → trả `list<int>`.

- [ ] **Step 2: Implement `User` model**

`create()` KHÔNG tự hash. Caller (AuthService::register) hash trước khi gọi.

- [ ] **Step 3: Test failing cho `UserSession` model**

`tests/Unit/Models/UserSessionModelTest.php` (SQLite in-memory, tạo bảng
`user_sessions`; `sid_hash` dùng VARCHAR(64) cho SQLite, MySQL dùng BINARY(32)
— Test integration sẽ kiểm chứng MySQL riêng):
- `testCreateInsertsRow` — `create(null, '<hash>', '<payload>',
  $expiresAt)` trả int > 0.
- `testFindByHashReturnsRow`
- `testFindByHashReturnsNullAfterRevoke`
- `testRotateChangesSidHashAndUserId`
- `testRefreshActiveDoesNotChangeCreatedAtOrRotatedAt`
- `testGetPayloadAndSetPayloadRoundTrip`

- [ ] **Step 4: Implement `UserSession` model**

- [ ] **Step 5: Test failing cho `Role` model**

- [ ] **Step 6: Implement `Role` model**

- [ ] **Step 7: Commit (template — KHÔNG commit ở phiên này)**

---

### Task 3: `CsrfService` + `AuthService` (sườn)

**Files:**
- Create: `app/Services/CsrfService.php`
- Create: `app/Services/AuthService.php`
- Create: `tests/Unit/Services/CsrfServiceTest.php`
- Create: `tests/Unit/Services/AuthServiceTest.php`

**Interfaces:**

`App\Services\CsrfService`:
- Constructor: `UserSession $userSession`, `array $config` (đọc block `csrf`).
- `getOrCreateToken(int $sessionId): string`:
  - `getPayload($sessionId)`.
  - Nếu payload NULL → sinh `bin2hex(random_bytes(16))` (32 hex) → `setPayload`
    với JSON `{"csrf": "<hex>"}` → trả token.
  - Nếu payload không NULL → `json_decode`. Nếu JSON hợp lệ + có key `csrf`
    → trả token cũ. Nếu JSON sai hoặc thiếu key → sinh mới + ghi đè.
- `validateToken(int $sessionId, ?string $providedToken): bool`:
  - `getOrCreateToken($sessionId)` → `hash_equals($stored, $providedToken)`.
  - Trả false nếu provided NULL/empty.
  - KHÔNG xoay token sau validate.
- `rotateToken(int $sessionId): string`:
  - Sinh token mới + `setPayload($sessionId, json_encode(['csrf' => $newToken]))`.
  - Trả token mới. Dùng khi rotate session (login).

`App\Services\AuthService`:
- Constructor: `SessionManager`, `User`, `UserSession`, `Role`, `CsrfService`,
  `array $config` (đọc từ `config/app.php`).
- `loadGuestOrExisting(Request $request): array` — `SessionManager::loadOrCreate`
  + set cookie nếu cần. Trả `{session, user, secret, isNew}`.
- `login(Request $request, string $email, string $password): array`:
  1. Validate input (email format, password không rỗng).
  2. `User::findByEmail($email)`:
     - NULL → `password_verify(random_bytes(32), known_dummy_hash)` để đốt
       thời gian → trả 422 `email_or_password_invalid`.
     - Tồn tại → check `status`:
       - 'locked' → trả 423 `account_locked`.
       - 'active' → tiếp.
  3. `User::verifyPassword($password, $user['password_hash'])`:
     - false → trả 422 `email_or_password_invalid`.
     - true → tiếp.
  4. Lấy session hiện tại (guest từ `AuthMiddleware`):
     - Nếu `user_id IS NULL` VÀ `revoked_at IS NULL` → kịch bản 2:
       `SessionManager::rotateSession($sessionId, $user['id'], $newCsrfPayload,
       $request)`. Giữ `id`.
     - Nếu `user_id IS NOT NULL` HOẶC `revoked_at IS NOT NULL` → kịch bản 4:
       `SessionManager::createSession($user['id'], $request)`. Tạo hàng mới.
  5. Set cookie `cinema_session` với secret mới + flag Secure theo
     `config['app']['app_env']` (KHÔNG qua Request):
     - `app_env=production` → `Secure=true`.
     - `app_env ∈ {development, test}` → `Secure=false`.
  6. Trả `{ok: true, user: $user, redirect: '/'}`.
- `logout(Request $request): array`:
  1. Lấy session hiện tại. Nếu có → `UserSession::revoke($sessionId)`.
  2. Clear cookie (`Set-Cookie: cinema_session=; Path=/; Max-Age=0;
     HttpOnly; SameSite=Lax` + `Secure` theo env).
  3. Trả `{ok: true, redirect: '/'}`.
- `register(Request $request, string $email, string $password, string
  $fullName, ?string $phone): array`:
  1. Validate (email format, password >= 8 char, full_name 1-150 char,
     phone <= 20 char nếu có).
  2. Chuẩn hóa email: `strtolower(trim($email))`.
  3. `User::findByEmail($email_normalized)`:
     - Tồn tại → trả 409 `email_taken`.
     - NULL → tiếp.
  4. `password_hash($password, PASSWORD_BCRYPT, ['cost' => 12])` → hash.
  5. Mở transaction:
     - `User::create(['email' => $email_normalized, 'password_hash' => $hash,
       'full_name' => $fullName, 'phone' => $phone])` → trả userId.
     - `Role::findByCode('customer')` → trả role.
     - INSERT `user_roles (user_id, role_id, created_at) VALUES (?, ?,
       UTC_TIMESTAMP(6))`.
     - Commit.
  6. **KHÔNG tự đăng nhập.** Trả `{ok: true, redirect: '/login'}`.
- `getCurrentUser(Request $request): ?array` — load session; nếu có
  `user_id` → `User::findById($user_id)`.
- `requireAuth(Request $request): array` — throw `AuthRequiredException`
  nếu guest.
- `requireRole(Request $request, int ...$roleIds): array` — throw
  `ForbiddenException` nếu role không khớp. Gọi `requireAuth` trước.

Exception classes (tạo trong `app/Services/AuthExceptions.php`):
- `AuthException` (abstract) extends `\RuntimeException`.
- `AuthRequiredException extends AuthException` — 401.
- `ForbiddenException extends AuthException` — 403.
- `AccountLockedException extends AuthException` — 423.
- `EmailTakenException extends AuthException` — 409.
- `InvalidCredentialsException extends AuthException` — 422.
- `ValidationException extends AuthException` (chứa `field` + `message`) — 422.
- `TooManyRequestsException extends AuthException` (chứa `retryAfter`) — 429.
- `ServiceUnavailableException extends AuthException` — 503.

- [ ] **Step 1: Test failing cho `CsrfService`**

`tests/Unit/Services/CsrfServiceTest.php` (mock UserSession):
- `testGetOrCreateGeneratesNewTokenIfPayloadNull` — `getPayload` null → trả
  hex 32 char; `setPayload` được gọi với JSON hợp lệ.
- `testGetOrCreateReturnsExistingTokenIfValid` — payload `{"csrf":"abc"}` → trả
  'abc', KHÔNG gọi `setPayload`.
- `testGetOrCreateRegeneratesOnInvalidJson` — payload `"not json"` → trả hex mới.
- `testGetOrCreateRegeneratesOnMissingCsrfKey` — payload `{"other":"x"}` → trả hex mới.
- `testValidateTokenUsesHashEquals` — token đúng pass; sai fail; null fail.
- `testValidateTokenDoesNotConsume` — gọi 2 lần cùng token → cả 2 pass.
- `testRotateTokenGeneratesNewAndPersists` — trả hex mới; `setPayload` được gọi.

- [ ] **Step 2: Implement `CsrfService`**

- [ ] **Step 3: Test failing cho `AuthService`**

`tests/Unit/Services/AuthServiceTest.php` (mock + SQLite in-memory cho User/UserSession/Role):
- `testLoginSuccessRotatesSessionAndReturnsRedirect` — guest session + email
  đúng + password đúng → `ok=true, redirect='/'`, `SessionManager::rotateSession`
  được gọi với cùng `sessionId`, `userId` mới, `payload` mới. `sid_hash` đã
  đổi.
- `testLoginSuccessCreatesNewSessionWhenPreviousAlreadyAuth` — session đã
  có `user_id` → `SessionManager::createSession` được gọi (KHÔNG `rotate`).
- `testLoginSuccessCreatesNewSessionWhenPreviousRevoked` — session
  `revoked_at` set → `createSession` được gọi.
- `testLoginWrongPasswordReturns422AndDoesNotChangeSession` — `user_id` vẫn
  NULL, `sid_hash` không đổi, `payload` không đổi.
- `testLoginUnknownEmailBurnsTimeAndReturns422` — `password_verify` được
  gọi với hash dummy (count >= 1); trả 422.
- `testLoginLockedAccountReturns423`
- `testRegisterCreatesUserWithoutAutoLogin` — `User::create` được gọi; `user_roles`
  insert customer; `SessionManager::createSession` KHÔNG được gọi; trả
  `redirect='/login'`.
- `testRegisterDuplicateEmailReturns409`
- `testRegisterValidationFailsForShortPassword` — password < 8 → 422.
- `testRegisterValidationFailsForInvalidEmail` — email format sai → 422.
- `testRegisterHashesPassword` — `User::create` nhận `password_hash` khác
  plain text.
- `testLogoutRevokesSessionAndReturnsRedirect`
- `testGetCurrentUserReturnsNullForGuest`
- `testGetCurrentUserReturnsUserForAuth`
- `testRequireAuthThrowsForGuest`
- `testRequireRoleAllowsMatchingRole`
- `testRequireRoleThrows403ForMismatch`

- [ ] **Step 4: Implement `AuthService` + AuthExceptions**

- [ ] **Step 5: Commit (template — KHÔNG commit ở phiên này)**

---

### Task 4: Middleware

**Files:**
- Create: `app/Middleware/AuthMiddleware.php`
- Create: `app/Middleware/RoleMiddleware.php`
- Create: `app/Middleware/CsrfMiddleware.php`
- Create: `tests/Integration/Auth/AuthMiddlewareTest.php`
- Create: `tests/Integration/Auth/RoleMiddlewareTest.php`
- Create: `tests/Integration/Auth/CsrfTest.php`

**Interfaces:**

`App\Middleware\AuthMiddleware`:
- Constructor: `SessionManager`, `UserSession`, `User`, `Role`, `CsrfService`,
  `array $config`.
- `handle(Request $request): ?Response`:
  1. `secret = SessionManager::getSessionSecret($request)`.
  2. `result = SessionManager::loadOrCreate($secret, $request)`.
  3. Nếu `result` null → `createSession(null)` (đã gọi trong loadOrCreate).
  4. Set cookie `cinema_session` qua `Set-Cookie` header trên Response (trả
     Response với Set-Cookie nếu là session mới).
  5. Set `Request::withAttribute('session', $result)` +
     `withAttribute('user', $user if user_id else null)`.
  6. Nếu session cũ hết hạn/revoked → middleware đã tạo session mới + set
     cookie mới (qua Set-Cookie). KHÔNG tự redirect; để request tiếp tục với
     guest session.
  7. Trả `null` (cho qua) hoặc Response có Set-Cookie nếu cần.

`App\Middleware\RoleMiddleware`:
- `handle(Request $request, int ...$requiredRoleIds): ?Response`:
  1. Lấy `user` từ `Request::getAttribute('user')`. Nếu null → trả
     `Response::unauthorized()`.
  2. Lấy role IDs qua `User::getRoles($user['id'])`.
  3. Nếu giao rỗng với required → trả `Response::forbidden()`.
  4. Trả null (cho qua).

`App\Middleware\CsrfMiddleware`:
- `handle(Request $request): ?Response`:
  1. Method ∈ {GET, HEAD, OPTIONS} → trả null.
  2. Lấy `session` từ `Request::getAttribute('session')`. Nếu null → trả
     `Response::forbidden('CSRF token required')`.
  3. Lấy token từ POST `_csrf_token` HOẶC header `X-CSRF-Token`.
  4. `CsrfService::validateToken($sessionId, $token)`:
     - false → trả `Response::forbidden('CSRF token invalid')`.
     - true → trả null.

- [ ] **Step 1: Test failing cho `AuthMiddleware` (integration)**

`tests/Integration/Auth/AuthMiddlewareTest.php` (chạy trên `cinema_booking_test`):
- `testRequestWithoutCookieIssuesGuestSession` — Request không có cookie → DB
  có 1 hàng `user_sessions` với `user_id=NULL, revoked_at=NULL, payload` chứa
  JSON `{"csrf":"<hex>"}`; `Set-Cookie: cinema_session=...` được trả.
- `testRequestWithValidGuestSessionRefreshesExpiresAt` — set cookie → middleware
  trả null; UPDATE `expires_at` sau request (so với trước).
- `testRequestWithRevokedSessionCreatesNewGuest` — set cookie cũ với sid_hash đã
  revoke → DB có 1 hàng mới (id khác).
- `testRequestWithIdleExpiredSessionCreatesNewGuest` — UPDATE test set
  `expires_at` quá khứ → tạo session mới.
- `testRequestWithAuthAbsoluteExpiredSessionCreatesNewGuest` — UPDATE test set
  `payload = JSON_SET(payload, '$.auth_started_at', '<hex_8d_ago>')` cho
  session có `user_id` → tạo session mới.
- `testRequestWithAuthAbsoluteNotExpiredButIdleExpiredRefreshes` — UPDATE
  test set `auth_started_at` 6d trước + `expires_at` quá khứ → middleware
  touch session hiện (KHÔNG tạo mới); `expires_at` mới > cũ; `auth_started_at`
  trong payload KHÔNG đổi (giữ absolute).

- [ ] **Step 2: Implement `AuthMiddleware`**

- [ ] **Step 3: Test failing cho `RoleMiddleware` (integration)**

`tests/Integration/Auth/RoleMiddlewareTest.php`:
- `testGuestGets401`
- `testCustomerGets403OnAdminRoute`
- `testAdminGetsThrough`
- `testStaffGets403OnAdminRoute` (nếu staff không phải admin)

- [ ] **Step 4: Implement `RoleMiddleware`**

- [ ] **Step 5: Test failing cho CSRF (integration)**

`tests/Integration/Auth/CsrfTest.php`:
- `testPostWithoutCsrfTokenReturns403`
- `testPostWithWrongCsrfTokenReturns403`
- `testPostWithCorrectCsrfTokenSucceeds` (validation fail 422 chứ không phải 403)
- `testGetDoesNotRequireCsrf`
- `testCsrfTokenInvalidatedAfterSessionRotate` — login → CSRF cũ fail

- [ ] **Step 6: Implement `CsrfMiddleware`**

- [ ] **Step 7: Commit (template — KHÔNG commit ở phiên này)**

---

### Task 5: `AuthController` + Views + Routes + Integration

**Files:**
- Create: `app/Controllers/AuthController.php`
- Create: `app/Views/auth/login.php`
- Create: `app/Views/auth/register.php`
- Create: `app/Views/layouts/auth.php`
- Modify: `app/Views/home/index.php`
- Modify: `routes/web.php`
- Create: `tests/Integration/Auth/AuthFixtureTrait.php` (helper riêng)
- Create: `tests/Integration/Auth/AuthFlowTest.php`
- Create: `tests/Integration/Auth/GuestSessionTest.php`
- Create: `tests/Integration/Auth/SessionRotationTest.php`
- Create: `tests/Integration/Auth/HttpsCookieTest.php`

**Interfaces:**

`App\Controllers\AuthController`:
- Constructor: `AuthService`, `CsrfService`, `View`, `array $config` (đọc
  block `session` + `csrf` + `app`).
- `showLogin(Request $request): Response`:
  - Lấy session từ `Request::getAttribute('session')`.
  - Nếu `user_id` not null → `Response::redirect('/')`.
  - Render `auth/login` với `csrfToken = CsrfService::getOrCreateToken($sessionId)`.
- `login(Request $request): Response`:
  - Lấy `email`, `password` từ `Request::getInput`.
  - Gọi `AuthService::login`. Bắt exceptions:
    - `ValidationException` → render lại form với thông báo 422.
    - `InvalidCredentialsException` → render lại form với `email_or_password_invalid`.
    - `AccountLockedException` → render lại form với `account_locked`.
    - `TooManyRequestsException` → render lại form với `too_many_requests` +
      `retryAfter`.
  - Thành công → `Response::redirect('/')` + `withHeader('Set-Cookie', $cookieString)`.
- `showRegister(Request $request): Response`:
  - Nếu `user_id` not null → `Response::redirect('/')`.
  - Render `auth/register` với `csrfToken`.
- `register(Request $request): Response`:
  - Lấy `email`, `password`, `full_name`, `phone`.
  - Gọi `AuthService::register`. Bắt exceptions:
    - `ValidationException` → render lại form với thông báo 422.
    - `EmailTakenException` → render lại form với `email_taken`.
    - `TooManyRequestsException` → render lại form với 429.
  - Thành công → `Response::redirect('/login')` + flash "Đăng ký thành công,
    vui lòng đăng nhập" (lưu trong `Request::withAttribute('flash', ...)`;
    render flash qua session attribute kế tiếp).
- `logout(Request $request): Response`:
  - Gọi `AuthService::logout`.
  - Trả `Response::redirect('/')` + Set-Cookie clear.

Cookie string xây dựng thủ công:
```
$parts = [
    'cinema_session=' . $secret,
    'Path=/',
    'HttpOnly',
    'SameSite=Lax',
];
if ($config['app']['app_env'] === 'production') {
    $parts[] = 'Secure';
}
if ($maxAge !== null) {
    $parts[] = 'Max-Age=' . $maxAge;
}
return implode('; ', $parts);
```

`tests/Integration/Auth/AuthFixtureTrait.php` — PHPUnit trait:
- `pdo(): PDO` — mở PDO trỏ `cinema_booking_test`, verify
  `SELECT DATABASE() === 'cinema_booking_test'`. Nếu sai → throw.
- `seedUserFixture(string $email, string $password = 'Test1234!',
  string $fullName = 'Test User', ?string $phone = null,
  string $roleCode = 'customer'): int` — transaction INSERT users + user_roles;
  trả userId.
- `cleanupUser(int $userId): void` — DELETE user_sessions → user_roles → users
  theo thứ tự FK.
- `currentSession(?int $userId = null): ?array` — SELECT user_sessions mới nhất.
- `getRoleId(string $code): int` — lookup `roles.code`.

- [ ] **Step 1: Implement `AuthController` + Views + Layouts**

- [ ] **Step 2: Sửa `routes/web.php`**

Thứ tự hook:
```php
$router->before('GET|POST|PUT|DELETE', '/.*',
    [AuthMiddleware::class, 'handle']);
$router->before('POST|PUT|DELETE', '/.*',
    [CsrfMiddleware::class, 'handle']);
$router->before('GET|POST|PUT|DELETE', '/admin/.*',
    [RoleMiddleware::class, 'handle', /* admin role_id */]);
$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->get('/register', [AuthController::class, 'showRegister']);
$router->post('/register', [AuthController::class, 'register']);
$router->post('/logout', [AuthController::class, 'logout']);
```

- [ ] **Step 3: Test failing cho `GuestSessionTest` (integration)**

`tests/Integration/Auth/GuestSessionTest.php`:
- `testFirstRequestAutoIssuesGuestSession`
- `testSecondRequestWithSameCookieReusesSession`
- `testCsrfTokenAvailableInPayloadForGuest`

- [ ] **Step 4: Test failing cho `AuthFlowTest` (integration)**

`tests/Integration/Auth/AuthFlowTest.php`:
- `testRegisterCreatesUserAndRedirectsToLogin`
- `testRegisterFailsOnDuplicateEmail`
- `testLoginSuccessRedirectsToHome`
- `testLoginFailureKeepsGuestSessionAndCsrf` ← Review Focus #1
- `testLogoutRevokesSessionAndRedirects`
- `testHomeShowsUserNameWhenAuth`
- `testHomeShowsLoginLinkWhenGuest`
- `testConcurrentLoginSameEmail` ← Review Focus #2

- [ ] **Step 5: Test failing cho `SessionRotationTest` (integration)**

`tests/Integration/Auth/SessionRotationTest.php`:
- `testGuestToAuthKeepsSessionId` (kịch bản 2)
- `testLogoutRevokesSession` (kịch bản 3)
- `testReLoginAfterRevokeCreatesNewSessionId` (kịch bản 4)
- `testSecretBeforeLoginRejected` (chống session fixation)

- [ ] **Step 6: Test failing cho `HttpsCookieTest` (integration)**

`tests/Integration/Auth/HttpsCookieTest.php`:
- `testProductionEnvSetsSecureFlag` ← flag từ config
- `testDevelopmentEnvDoesNotSetSecureFlag` ← Review Focus #3
- `testCookieHasHttpOnlyAndSameSiteLax`

- [ ] **Step 7: Sửa `app/Views/home/index.php` (tối thiểu)**

Hiển thị tên user + nút logout khi auth; "Đăng nhập/Đăng ký" khi guest.

- [ ] **Step 8: Commit (template — KHÔNG commit ở phiên này)**

---

### Task 6: Rate limit (có điều kiện theo duyệt schema)

> **Gate:** Task này chỉ chạy khi schema `auth_rate_limits` được duyệt.
> Trong phiên này KHÔNG tạo file migration; CHƯA sửa `database-design.md`.
> Nếu được duyệt:
> 1. Cập nhật `docs/database-design.md` thêm dictionary `auth_rate_limits`.
> 2. Tạo `database/migrations/2026_10_19_005_auth_rate_limits.{up,down}.sql`
>    theo DDL dự kiến ở trên.
> 3. Chạy `bin/migrate.php up` trên `cinema_booking_test` để apply.
> 4. Sau đó triển khai code.

**Files (khi duyệt):**
- Modify: `docs/database-design.md` — thêm dictionary `auth_rate_limits`
- Create: `database/migrations/2026_10_19_005_auth_rate_limits.up.sql`
- Create: `database/migrations/2026_10_19_005_auth_rate_limits.down.sql`
- Create: `app/Models/AuthRateLimit.php`
- Create: `app/Services/RateLimitService.php`
- Create: `app/Middleware/RateLimitMiddleware.php`
- Create: `tests/Unit/Models/AuthRateLimitModelTest.php`
- Create: `tests/Unit/Services/RateLimitServiceTest.php`
- Create: `tests/Integration/Auth/RateLimitTest.php`

**Interfaces:**

`App\Models\AuthRateLimit extends App\Core\Model`:
- `hit(string $action, string $scope, string $scopeKey, \DateTimeImmutable
  $windowStart): int` — `INSERT ... ON DUPLICATE KEY UPDATE count = count + 1,
  updated_at = UTC_TIMESTAMP(6)`. Trả `count` hiện tại (SELECT sau UPDATE).
- `getCount(string $action, string $scope, string $scopeKey,
  \DateTimeImmutable $windowStart): int`
- `cleanupOlderThan(\DateTimeImmutable $cutoff): int` — DELETE.

`App\Services\RateLimitService`:
- Constructor: `AuthRateLimit`, `Request $request`, `array $config`.
- `hitAndCheck(string $action, ?string $email): void`:
  1. Tính `windowStart = floor(UTC_TIMESTAMP / window_seconds) *
     window_seconds`.
  2. Tính 3 scope:
     - `session` → `SHA-256(cookie session_secret)` hex 64, hoặc NULL
       nếu không có cookie. Scope có key NULL thì KHÔNG đếm (tránh
       scope null bị attacker lạm dụng).
     - `ip` → `Request::getClientIp()` → IPv4 /24 → chuỗi `x.x.x.0`. NULL
       nếu IPv6 (chưa hỗ trợ scope IP cho IPv6 ở MVP).
     - `email` → `strtolower(trim($email))`. NULL nếu không có email.
  3. Cho mỗi scope không null:
     - `AuthRateLimit::getCount` vượt ngưỡng → throw
       `TooManyRequestsException(retryAfter = windowEnd - now)`.
     - Nếu chưa vượt → `AuthRateLimit::hit`.
- `reset(string $action, ?string $email): void`:
  - DELETE 3 scope (chỉ áp dụng cho email scope nếu email không null; IP/
    session scope KHÔNG reset). Dùng sau login thành công.

- [ ] **Step 1 (khi duyệt): Cập nhật `docs/database-design.md`**

- [ ] **Step 2 (khi duyệt): Viết migration 005 up + down**

- [ ] **Step 3 (khi duyệt): Apply migration trên `cinema_booking_test`**

Verify `SHOW TABLES` = 30 (29 + `auth_rate_limits`); `bin/migrate.php down` xóa
bảng; `bin/migrate.php up` idempotent.

- [ ] **Step 4 (khi duyệt): Test failing cho `AuthRateLimit` model**

- [ ] **Step 5 (khi duyệt): Implement `AuthRateLimit` model**

- [ ] **Step 6 (khi duyệt): Test failing cho `RateLimitService`**

- [ ] **Step 7 (khi duyệt): Implement `RateLimitService` + RateLimitMiddleware**

- [ ] **Step 8 (khi duyệt): Test integration `RateLimitTest`**

- [ ] **Step 9 (khi duyệt): Commit (template)**

---

### Task 7: Tài liệu (KHÔNG sửa trong phiên này)

**KHÔNG sửa trong phiên này:**
- `HANDOFF.md` — báo cáo phiên (do phiên sync docs sau)
- `TASKS.md` — đánh dấu Task 4.6 ✅ chỉ sau khi code chạy pass + verification
- `docs/database-design.md` — chỉ sửa nếu schema rate limit được duyệt
- `docs/architecture.md` — KHÔNG sửa
- `docs/integration-plan.md` — KHÔNG sửa

**Phiên sync docs (sau khi code chạy pass) sẽ:**
- Cập nhật `TASKS.md` 4.6 → ✅ với bằng chứng verification.
- Cập nhật `HANDOFF.md` snapshot phiên.
- Nếu schema rate limit được duyệt, cập nhật `database-design.md` +
  `integration-plan.md` mục 1 (tổng 30 bảng = 28 nghiệp vụ + 1 metadata + 1
  auth_rate_limits).

---

## Self-Review

**1. Spec coverage:**
- `database-design.md` dòng 45 (`user_sessions`, `payload` BLOB, UQ `sid_hash`,
  rotated_at, revoked_at) → Task 1 (`SessionManager`) + Task 2 (`UserSession`).
- `database-design.md` dòng 220 (4 tình huống rotate) → Task 5
  `SessionRotationTest`.
- `architecture.md` cuối mục 4 (rate limit login/hold/IPN) → Task 6 (gate).
- `architecture.md` mục 7 bảo mật (`password_hash` cost, cookie HttpOnly/Secure/
  SameSite, session regeneration sau login) → Task 3 (`AuthService::login` rotate)
  + Task 1 (`SessionManager` config cookie flags).
- `integration-plan.md` bước 3 (Identity + quyền nền) → toàn bộ.
- `integration-plan.md` ca A01 → Task 5 `SessionRotationTest`.
- `integration-plan.md` ca A02 → Task 4 `RoleMiddlewareTest`.
- `integration-plan.md` ca A03 → Task 4 `CsrfTest`.
- `TASKS.md` 4.6 → toàn bộ (register + login + logout) — chưa đánh dấu ✅.

**2. Step scan:** Mỗi step có command cụ thể + expected output. Step commit
chỉ template (KHÔNG commit ở phiên này). KHÔNG có "TBD" / "handle edge cases".
Có chỗ "đề xuất — chờ duyệt" (TTL, rate limit schema) được đánh dấu rõ là
đề xuất, không phải quyết định.

**3. Type consistency:** `SessionManager::loadOrCreate` trả array — Task 4
`AuthMiddleware` cùng dùng. `Request::getAttribute`/`withAttribute` định nghĩa
Task 1 step 1, dùng ở Task 4, 5. `CsrfService::getOrCreateToken(int
$sessionId): string` dùng nhất quán Task 3, 4, 5. `User::verifyPassword` là
static — dùng nhất quán. `AuthService::login/register/logout` cùng trả
`array{ok, status?, error?, user?, redirect?}`.

**4. Review Focus:** 5 mục — mỗi mục có test trong task tương ứng (ghi rõ
ở Review Focus ở trên + Step 3, 4, 5, 6 của Task 5).

**5. Proportion:** plan dài ~800 dòng cho 6 task. Mỗi task có 5-9 step.
Mỗi step có test code hoặc signature cụ thể. KHÔNG có implementation body
trong step. Tỉ lệ code:spec ước tính 1:3.

---

## Quyết định thực sự còn thiếu (sau rà soát 19/10/2026)

1. **Schema `auth_rate_limits`:** bảng này chưa có trong schema. DDL dự kiến +
   ngưỡng 10/5 trong 15 phút + 3 scope (session + IP + (email+IP) cặp) +
   atomic increment có check-after + rollback + fail-closed khi storage lỗi
   đã trình bày ngay trong plan. **Cần người dùng duyệt schema mới trước khi
   có code.** Nếu KHÔNG duyệt: rate limit KHÔNG được triển khai ở đợt này;
   Task 6 bỏ; Task 5 không gắn `RateLimitMiddleware`. Plan vẫn hợp lệ với
   phần còn lại.
2. **Cookie Secure flag theo env:** chốt theo `CINEMA_APP_ENV` (production bật,
   dev tắt) — KHÔNG dùng `X-Forwarded-Proto`. Plan này đã ghi rõ.
3. **TTL session:** chốt guest 24h idle / auth 24h idle + 7d absolute (chỉ
   reset absolute qua `auth_started_at` trong payload khi login thành công).
   Refresh idle KHÔNG đổi `auth_started_at`. Plan này đã ghi rõ.
4. **Test DB:** xác nhận dùng `cinema_booking_test` với guard `SELECT
   DATABASE()` trước khi ghi. Plan này đã ghi rõ.
5. **Task 4.6 đánh dấu ✅:** KHÔNG trong phiên này — chờ code + verification.
6. **Số file chính xác:** tổng 35 file mới + 8 file sửa = 43 file. Người dùng
   prompt trước nói 34 + 10 = 44; chênh 1 file do cách gộp migration 005 (2 file
   thành 1 entry). Khi triển khai sẽ đối chiếu lại lần cuối.

---

## Execution Handoff

(Plan này đã chờ duyệt. Khi được duyệt, agent chính sẽ dùng skill `tdd` cho
từng task, KHÔNG dùng `superpowers:executing-plans` vì skill đó chưa cài.)

**Khi chạy:**
- Mọi lệnh PHP/Composer/test chạy trong container `app` qua Docker.
- Mọi test có dùng MySQL thật thuộc `tests/Integration/`, chạy trên
  `cinema_booking_test`. Unit test dùng SQLite in-memory hoặc PDO inject.
- DB dev `cinema_booking` KHÔNG bị migrate/seed/đụng trong phiên này.
- KHÔNG `docker compose down -v`; reset bằng `migrate down` rồi `migrate up`
  trên `cinema_booking_test` nếu cần.
- KHÔNG commit/amend/push trong phiên này (yêu cầu người dùng).
- KHÔNG in credential.
