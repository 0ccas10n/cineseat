# Rate Limit for Auth — Implementation Plan

> **For agentic workers:** Plan chờ người dùng duyệt (phiên 20/10/2026, bản r3).
> Khi được duyệt, thực thi kiểu "Native" (agent chính làm từng task theo step).
> KHÔNG tuyên bố dùng `superpowers:executing-plans` (skill chưa cài).
> Plan **chưa commit**, chờ duyệt.

---

## 1. Phạm vi — File dự kiến và Phân tách Batch

### Phạm vi đợt này (Batch nền — chưa wire HTTP)

Rate limit hoàn thiện **trước** khi mở Auth routes. Đợt này xây **phần nền**:

- Model `AuthRateLimit`
- Service `RateLimitService`
- Middleware `RateLimitMiddleware` (logic, **chưa wire** vào `routes/web.php`)
- Exception `TooManyRequestsException`
- Migration
- Config
- Unit test + Integration test

### Batch tương lai (HTTP integration)

- Wire `RateLimitMiddleware` vào `routes/web.php`
- Wire `CsrfMiddleware` + `AuthMiddleware` vào routes
- Tạo `AuthController` (login/logout/register)
- Tạo View + Layout
- **Auth routes POST /login và POST /register chỉ mở SAU khi rate limit hoàn thiện**

### File dự kiến (7 file mới + 2 file sửa)

**File mới bắt buộc (7):**
| # | File | Trách nhiệm |
|---|---|---|
| 1 | `app/Models/AuthRateLimit.php` | Model thao tác bảng `auth_rate_limits` |
| 2 | `app/Services/RateLimitService.php` | Logic rate limit: check + cleanup |
| 3 | `app/Middleware/RateLimitMiddleware.php` | Hook vào request, gọi service |
| 4 | `app/Services/Auth/TooManyRequestsException.php` | Exception riêng cho rate limit |
| 5 | `tests/Unit/Services/RateLimitServiceTest.php` | Unit test cho service |
| 6 | `tests/Integration/Auth/RateLimitTest.php` | Integration test đầy đủ |
| 7 | `database/migrations/2026_10_20_005_auth_rate_limits.up.sql` | Migration up |

**File sửa (2):**
| # | File | Thay đổi |
|---|---|---|
| 1 | `config/app.php` | Thêm block `rate_limit` (ngưỡng/window) |
| 2 | `database/migrations/2026_10_20_005_auth_rate_limits.down.sql` | Migration down |

**File sửa có điều kiện (1):**
| # | File | Điều kiện |
|---|---|---|
| 1 | `docs/database-design.md` | Chỉ sửa sau khi migration được apply thật |

**Tổng: 7 file mới + 3 file sửa = 10 file**

### Exception đã có từ Batch B

- `ServiceUnavailableException` — **đã tồn tại** tại `app/Services/Auth/ServiceUnavailableException.php` (Batch B). KHÔNG tạo mới.

### Cách kiểm thử độc lập

**Unit test**: mock `AuthRateLimit` model, test `RateLimitService` trực tiếp.

**Integration test**: gọi middleware trực tiếp không qua router — verify logic middleware + service + model.

---

## 2. Schema — 7 Cột, Kiểu Dữ Liệu, Khóa/Index

### DDL đề xuất (chưa apply)

```sql
CREATE TABLE auth_rate_limits (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    action       VARCHAR(16)     NOT NULL COMMENT "'login'|'register'",
    scope        VARCHAR(16)     NOT NULL COMMENT "'session'|'ip'|'email_ip'",
    scope_key    VARCHAR(128)    NOT NULL COMMENT "string ID / raw IP / hex 64",
    window_start DATETIME(6)     NOT NULL COMMENT "UTC, đầu window",
    count        INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at   DATETIME(6)     NULL DEFAULT NULL,
    updated_at   DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start),
    KEY idx_auth_rate_limits_window_start (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

### Chi tiết 7 cột

| # | Cột | Kiểu | Lý do |
|---|---|---|---|
| 1 | `id` | BIGINT UNSIGNED AUTO_INCREMENT | PK |
| 2 | `action` | VARCHAR(16) | `'login'`, `'register'` |
| 3 | `scope` | VARCHAR(16) | `'session'`, `'ip'`, `'email_ip'` |
| 4 | `scope_key` | VARCHAR(128) | String (decimal) cho session ID; raw IP cho IP; hex 64 cho email_ip |
| 5 | `window_start` | DATETIME(6) | UTC, microsecond precision |
| 6 | `count` | INT UNSIGNED | Số request trong window |
| 7 | `created_at` | DATETIME(6) | UTC, debug |
| 8 | `updated_at` | DATETIME(6) | UTC, debug |

### Khóa và Index

| Khóa | Cột | Mục đích |
|---|---|---|
| PRIMARY | `id` | PK |
| UNIQUE | `(action, scope, scope_key, window_start)` | 1 row / action / scope / window. Phục vụ INSERT...ON DUPLICATE KEY UPDATE |
| KEY | `window_start` | Cleanup query `DELETE WHERE window_start < cutoff` |

### Migration down

```sql
DROP TABLE IF EXISTS auth_rate_limits;
```

---

## 3. Key — Session / IP / Email+IP, Canonical hóa

### Session: Dùng `user_sessions.id` (đề xuất — chưa duyệt)

**Thay vì `SHA-256(cookie_secret)`**, dùng **session ID từ row đã được AuthMiddleware xác nhận hợp lệ**.

**Cách lấy ID qua API hiện có:**
- `SessionManager::lookup($sidHash)` trả về row có `id` — không cần sửa SessionManager.
- RateLimitService nhận session row (đã được caller xác nhận hợp lệ), trích `id` làm key.

**Lợi ích khi rotate:**
- Login thành công → `user_sessions.id` giữ nguyên → **bucket giữ nguyên**.
- Không reset quota khi user đăng nhập thành công.
- Attacker không được lợi từ việc đoán/bypass session secret.

**Chính sách session scope:**

| Tình huống | Session scope | Lý do |
|---|---|---|
| Có session row hợp lệ (AuthMiddleware đã verify) | Dùng `id` (string) | ID ổn định qua rotate |
| Cookie giả/lookup null | **Skip** | Không tạo session giả trong rate limiter |
| Không có cookie | **Skip** | Không có row để lấy ID |

**So sánh hai phương án:**

| Phương án | Session key | Rotate ảnh hưởng |
|---|---|---|
| A: SHA-256(secret) | Hash 64 char | Secret đổi → hash mới → bucket mới → quota reset |
| **B: user_sessions.id** | String ID | ID giữ nguyên → bucket giữ nguyên → quota không reset |

**Đề xuất: Phương án B**

- Quota đếm theo phiên trình duyệt, không reset khi login.
- Attacker không bypass được bằng cách login/logout liên tục.
- Không cần thêm API — dùng row đã có từ AuthMiddleware.

### IP: Đầy đủ + Canonical hóa (đề xuất — chưa duyệt)

**Nguồn:** `$_SERVER['REMOTE_ADDR']` — không dùng forwarded headers.

**Canonical hóa trước khi tạo key:**

```php
private function canonicalizeIp(?string $ip): ?string
{
    if ($ip === null || $ip === '') {
        return null;
    }

    // IPv4: giữ nguyên
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $ip;  // '192.168.1.100'
    }

    // IPv4-mapped IPv6: ::ffff:192.168.1.100 → 192.168.1.100
    if (str_starts_with($ip, '::ffff:')) {
        $mapped = substr($ip, 7);  // bỏ '::ffff:'
        if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $mapped;  // '192.168.1.100'
        }
    }

    // IPv6: giữ nguyên (đầy đủ, không rút gọn)
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        // Chuẩn hóa: viết thường, không có leading zero
        return strtolower($ip);
    }

    // Không parse được: log + skip
    return null;
}
```

**Kết quả canonical hóa:**

| Input | Output |
|---|---|
| `'192.168.1.100'` | `'192.168.1.100'` (IPv4) |
| `'::ffff:192.168.1.100'` | `'192.168.1.100'` (IPv4-mapped IPv6 → IPv4) |
| `'2001:0db8:85a3:0000:0000:8a2e:0370:7334'` | `'2001:db8:85a3::8a2e:370:7334'` (IPv6 chuẩn hóa) |
| `'INVALID'` | `null` (skip IP scope) |

**Không dùng hai biểu diễn khác nhau cho cùng IP:** IPv4-mapped IPv6 luôn convert về IPv4 → cùng bucket.

### email_ip: Dùng IP đã canonical hóa (đề xuất — chưa duyệt)

```php
$canonicalIp = $this->canonicalizeIp($clientIp);
$emailNormalized = strtolower(trim($email));
$emailIpKey = hash('sha256', $emailNormalized . '|' . $canonicalIp);
```

- Dùng IP đã canonical hóa → đảm bảo cùng IP từ nhiều biểu diễn → cùng bucket.
- Separator `'|'` không có trong email thông thường → không ambiguity.

### Email rỗng/không hợp lệ

| Trường hợp | email_ip scope | Các scope còn lại |
|---|---|---|
| Email rỗng (`''`) | **Skip** | IP + session vẫn áp dụng |
| Email null (không có key) | **Skip** | IP + session vẫn áp dụng |
| Email không hợp lệ (`'not-an-email'`) | Vẫn hash + áp dụng | IP + session vẫn áp dụng |

### Bảng quyết định key

| Quyết định | Trạng thái | Ghi chú |
|---|---|---|
| Session key = `user_sessions.id` | ❌ Đề xuất mới | Cần duyệt |
| Session key chỉ khi lookup hợp lệ | ❌ Đề xuất | Không tạo session giả |
| IP đầy đủ + canonical hóa | ❌ Đề xuất | Cần duyệt |
| IPv4-mapped IPv6 → IPv4 | ❌ Đề xuất | Tránh hai bucket cho cùng IP |
| email_ip dùng IP đã canonical hóa | ❌ Đề xuất | Cần duyệt |
| email_ip skip khi email rỗng | ❌ Đề xuất | Cần duyệt |
| `$_SERVER['REMOTE_ADDR']` | ✅ Đã duyệt (plan r3) | Không X-Forwarded-For |

---

## 4. Ngưỡng — Bảng và Tác dụng Riêng

### Bảng ngưỡng (đề xuất — chưa duyệt)

| Action | Window | Per session | Per IP | Per (email + IP) |
|---|---|---|---|---|
| `login` | 900s (15 phút) | **10** | **50** | **5** |
| `register` | 900s (15 phút) | **5** | **20** | **3** |

### Tác dụng riêng của từng scope

| Scope | Login | Register | Tác dụng |
|---|---|---|---|
| **session** | 10 | 5 | Chặn brute-force từ cùng trình duyệt. Giới hạn thấp vì session bền (24h). |
| **ip** | 50 | 20 | Chặn tấn công từ cùng mạng/IP. Giới hạn cao vì nhiều user có thể share IP (NAT). |
| **email_ip** | 5 | 3 | Chặn nhắm vào 1 victim cụ thể (cùng email + IP). Giới hạn thấp vì đây là vector nguy hiểm nhất. |

### IP và email_ip khác ngưỡng — tác dụng riêng

| Attacker | IP scope (50) | email_ip scope (5) |
|---|---|---|
| Spam 1 email từ 1 IP | ✅ (giới hạn cao: 50) | ✅ (giới hạn thấp: 5) |
| Spam 1 email từ nhiều IP | ✅ (mỗi IP riêng, vẫn chặn nếu đủ request) | ❌ (mỗi IP khác hash) |
| Spam nhiều email từ 1 IP | ✅ (IP giới hạn 50) | ❌ (mỗi email khác hash) |
| Nhắm victim cụ thể | ⚠️ (cần 50 request) | ✅ (chỉ cần 5 request) |

**Lý do tách ngưỡng:**
- `email_ip` thấp (3-5) vì đây là vector tấn công nguy hiểm nhất — attacker nhắm vào victim cụ thể.
- `ip` cao (20-50) vì người dùng hợp lệ từ cùng mạng NAT (công ty, trường học) không bị ảnh hưởng bởi 1 user spam.

### Ảnh hưởng với người dùng chung IP

**Kịch bản:** 10 user từ cùng IP công ty (NAT), mỗi user thử 10 lần đăng nhập sai.

| Nếu IP limit = 10 | Nếu IP limit = 50 |
|---|---|
| User thứ 6 sai lần thứ 6 → bị chặn. 4 user sau không đăng nhập được. | Tất cả 10 user đều đăng nhập được (50 > 10 × 5). User thứ 11 sai lần 11 → bị chặn. |

**Đề xuất IP limit cao (20-50)** để giảm false positive cho người dùng hợp lệ từ shared IP.

### Không reset bucket khi login thành công (batch này)

**Quyết định:** Không reset bucket trong batch này.

**Lý do:**
- Quota đếm request được **admission** (request nhận được, qua middleware), không phải credential failure.
- Bucket tự hết hạn theo window (900s).
- Attacker không được lợi từ việc login thành công (vì quota không reset → không tăng quota cho lần attack tiếp).

**Nếu vẫn muốn reset sau này:**
- Phải nêu lợi ích cụ thể (vd: "reset khi user đổi mật khẩu thành công").
- Cần file tích hợp: `AuthController` gọi `RateLimitService::resetEmailIpScope($email)` sau login thành công.
- Concurrency: nếu request A login thành công + reset, request B cùng email cùng lúc → B vẫn bị chặn bởi bucket cũ → OK.

**Nơi thực thi reset** (batch HTTP tương lai, **chưa trong plan này**):
```php
// AuthController::login() — batch HTTP tương lai
public function login(Request $request): Response
{
    $result = $this->authService->login($request, $email, $password);
    // RateLimitService::resetEmailIpScope() sẽ được gọi ở đây
    // (batch này chưa wire → KHÔNG thực thi reset)
    return Response::redirect('/');
}
```

### Config trong `config/app.php`

```php
'rate_limit' => [
    'login' => [
        'window_seconds' => 900,       // 15 phút
        'per_session' => 10,
        'per_ip' => 50,
        'per_email_ip' => 5,
    ],
    'register' => [
        'window_seconds' => 900,       // 15 phút
        'per_session' => 5,
        'per_ip' => 20,
        'per_email_ip' => 3,
    ],
],
```

---

## 5. Atomic — Transaction cho Tất cả Scope

### Mốc thời gian dùng chung

```php
private function computeWindowStart(int $windowSeconds): \DateTimeImmutable
{
    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $unix = (int) $now->format('U');
    $windowFloor = (int) floor($unix / $windowSeconds) * $windowSeconds;
    return (new \DateTimeImmutable("@{$windowFloor}"))
        ->setTimezone(new \DateTimeZone('UTC'));
}
```

- **1 mốc thời gian cho tất cả scope** của cùng request.
- Dùng PHP time (không MySQL time) — cùng request dùng cùng timestamp.

### Upsert và đọc count

```sql
INSERT INTO auth_rate_limits
    (action, scope, scope_key, window_start, count, created_at, updated_at)
VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
ON DUPLICATE KEY UPDATE
    count = count + 1,
    updated_at = UTC_TIMESTAMP(6);

SELECT count FROM auth_rate_limits
WHERE action = ? AND scope = ? AND scope_key = ? AND window_start = ?;
```

- Upsert dùng **đầy đủ unique key**: `(action, scope, scope_key, window_start)`.
- Đọc count sau upsert, cùng connection — giá trị đã commit.

### Thứ tự scope cố định

Thứ tự: `session` → `ip` → `email_ip` (theo config order).
- Thứ tự cố định → không deadlock.
- Rollback toàn bộ khi bất kỳ scope nào vượt ngưỡng.

### Pseudocode: `check(Request, action)`

```php
public function check(Request $request, string $action, ?array $sessionRow): void
{
    // sessionRow: row đã được AuthMiddleware verify, hoặc null
    $config = $this->config[$action];
    $windowSeconds = $config['window_seconds'];
    $windowStart = $this->computeWindowStart($windowSeconds);

    // === Build keys ===
    $sessionKey = null;
    if ($sessionRow !== null) {
        $sessionKey = (string) $sessionRow['id'];  // user_sessions.id
    }

    $rawIp = $request->getClientIp();
    $canonicalIp = $this->canonicalizeIp($rawIp);

    $ipKey = $canonicalIp;  // null nếu không parse được

    $emailIpKey = null;
    $email = $request->getInput('email');
    if ($email !== null && $email !== '' && $canonicalIp !== null) {
        $emailNormalized = strtolower(trim($email));
        $emailIpKey = hash('sha256', $emailNormalized . '|' . $canonicalIp);
    }

    // === Tất cả scope trong 1 transaction ===
    $pdo = $this->database->pdo();
    $pdo->beginTransaction();

    try {
        if ($sessionKey !== null) {
            $this->atomicIncrementAndCheck(
                $pdo, $action, 'session', $sessionKey,
                $windowStart, $windowSeconds, $config['per_session']
            );
        }

        if ($ipKey !== null) {
            $this->atomicIncrementAndCheck(
                $pdo, $action, 'ip', $ipKey,
                $windowStart, $windowSeconds, $config['per_ip']
            );
        }

        if ($emailIpKey !== null) {
            $this->atomicIncrementAndCheck(
                $pdo, $action, 'email_ip', $emailIpKey,
                $windowStart, $windowSeconds, $config['per_email_ip']
            );
        }

        $pdo->commit();

        // Lazy cleanup (deterministic: mỗi 100 request)
        if ((int) (time() / 10) % 10 === 0) {
            $this->cleanup();
        }

    } catch (TooManyRequestsException $e) {
        $pdo->rollBack();
        throw $e;

    } catch (PDOException $e) {
        $pdo->rollBack();
        throw new ServiceUnavailableException('Rate limit storage error');
    }
}

/**
 * @throws TooManyRequestsException
 */
private function atomicIncrementAndCheck(
    PDO $pdo,
    string $action,
    string $scope,
    string $scopeKey,
    \DateTimeImmutable $windowStart,
    int $windowSeconds,
    int $limit
): void {
    $windowStr = $windowStart->format('Y-m-d H:i:s.u');

    // === 1. Atomic upsert ===
    $pdo->prepare(
        "INSERT INTO auth_rate_limits
         (action, scope, scope_key, window_start, count, created_at, updated_at)
         VALUES (?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
         ON DUPLICATE KEY UPDATE
            count = count + 1,
            updated_at = UTC_TIMESTAMP(6)"
    )->execute([$action, $scope, $scopeKey, $windowStr]);

    // === 2. Đọc count hiện tại (cùng connection) ===
    $stmt = $pdo->prepare(
        "SELECT count FROM auth_rate_limits
         WHERE action = ? AND scope = ? AND scope_key = ? AND window_start = ?"
    );
    $stmt->execute([$action, $scope, $scopeKey, $windowStr]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $count = (int) ($row['count'] ?? 0);

    // === 3. Check ngưỡng ===
    if ($count > $limit) {
        // Vượt → throw (ROLLBACK sẽ revert upsert)
        $retryAfter = $windowSeconds - ((int) (time() % $windowSeconds));
        throw new TooManyRequestsException(max(1, $retryAfter));
    }
}
```

### Chính sách khi caller đã có transaction

**RateLimitService KHÔNG tự tạo transaction nếu đã có:**
```php
if ($pdo->inTransaction()) {
    // Caller đã có transaction — dùng chung
    // KHÔNG begin/commit/rollback
    $sharedTransaction = true;
} else {
    $pdo->beginTransaction();
    $sharedTransaction = false;
}

try {
    // ... atomic operations ...
    if (!$sharedTransaction) {
        $pdo->commit();
    }
} catch (TooManyRequestsException $e) {
    if (!$sharedTransaction) {
        $pdo->rollBack();
    }
    throw $e;
}
```

**Lưu ý:** Trong batch này, `RateLimitMiddleware` gọi `check()` mà không có transaction ngoài → service tự quản lý. Khi wire vào router, middleware có thể nằm trong transaction của caller → service phải xử lý đúng.

### Retry-After

```php
$retryAfter = $windowStart + $windowSeconds - time();
```

- **Tại ranh giới window**: nếu request vượt ngưỡng ở giây cuối (899s), `retryAfter = 900 - 899 = 1` giây.
- **Nhiều scope chặn**: dùng `retryAfter` của scope vượt đầu tiên (theo thứ tự session → ip → email_ip).

### Storage lỗi

| Scenario | Behavior |
|---|---|
| PDOException ở upsert | Rollback → throw `ServiceUnavailableException` → 503 |
| PDOException ở SELECT | Rollback → throw `ServiceUnavailableException` → 503 |
| PDOException ở commit | Rollback → throw `ServiceUnavailableException` → 503 |

---

## 6. Window, Retry-After, Cleanup

### Thuật toán window

**Fixed window**: `floor(unix / windowSeconds) * windowSeconds`

### Cleanup

```php
public function cleanup(): void
{
    $cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $cutoff = $cutoff->modify('-1 hour');
    $cutoffStr = $cutoff->format('Y-m-d H:i:s.u');

    $this->pdo()->exec(
        "DELETE FROM auth_rate_limits
         WHERE window_start < '$cutoffStr'
         LIMIT 1000"
    );
}
```

| Tham số | Giá trị | Lý do |
|---|---|---|
| Retention | 1 giờ | Đủ debug |
| Trigger | `time() % 100 === floor(time() / 10) % 10` | Deterministic, mỗi ~10 giây có 1 request trigger cleanup |
| LIMIT | 1000 | Tránh lock table quá lâu |
| Index | `idx_window_start` | Dùng index, không scan toàn bảng |
| Lỗi | **Bỏ qua** | Không throw, không ảnh hưởng admission |

---

## 7. Test — Concurrency, Nhiều Scope, Rollback

### Unit tests (dự kiến)

| # | Test case | Mục tiêu |
|---|---|---|
| 1 | `testAllScopesIncrementedInOneTransaction` | 3 scope cùng increment |
| 2 | `testFirstScopeOverLimitThrowsWithoutOthersCommitting` | Scope 1 vượt → rollback |
| 3 | `testSecondScopeOverLimitThrowsAndRollsBackFirst` | Scope 2 vượt → rollback session |
| 4 | `testSessionScopeSkippedWhenNoSessionRow` | Session row null → skip |
| 5 | `testSessionScopeUsesIdFromRow` | Session key = row['id'] |
| 6 | `testIpScopeSkippedWhenIpInvalid` | IP không parse → skip |
| 7 | `testIpScopeCanonicalizesIpv4Mapped` | `::ffff:192.168.1.100` → `192.168.1.100` |
| 8 | `testIpScopeCanonicalizesIpv6` | IPv6 lowercase |
| 9 | `testEmailIpScopeSkippedWhenEmailEmpty` | Email rỗng → skip |
| 10 | `testEmailIpScopeUsesCanonicalIp` | Hash chứa IP đã canonical |
| 11 | `testConcurrentRequestsRaceCondition` | 2 request cùng timing |
| 12 | `testStorageFailureOnInsertThrowsServiceUnavailable` | PDOException |
| 13 | `testStorageFailureOnSelectThrowsServiceUnavailable` | PDOException |
| 14 | `testCleanupDeletesOldWindows` | Xoá đúng cutoff |
| 15 | `testCleanupLimitedTo1000Rows` | LIMIT hoạt động |

### Integration tests (dự kiến)

| # | Test case | Mục tiêu |
|---|---|---|
| 1 | `testLoginRateLimitPerSession` | 11 request → 429 |
| 2 | `testLoginRateLimitPerIp` | 51 request same IP → 429 |
| 3 | `testLoginRateLimitPerEmailIp` | 6 request same email+IP → 429 |
| 4 | `testRegisterRateLimitPerSession` | 6 request → 429 |
| 5 | `testRegisterRateLimitPerIp` | 21 request same IP → 429 |
| 6 | `testRegisterRateLimitPerEmailIp` | 4 request same email+IP → 429 |
| 7 | `testAnyScopeExceededBlocksRequest` | IP ok + email_ip fail → 429 |
| 8 | `testRateLimitStorageFailureReturns503` | PDO error → 503 |
| 9 | `testRetryAfterCalculatesCorrectWindowEnd` | Header Retry-After |
| 10 | `testWindowBoundaryResetsCount` | Window mới → count reset |
| 11 | `testCookieDeletedDoesNotBypassIpScope` | Không cookie → vẫn dính IP |
| 12 | `testSessionRotatePreservesBucket` | Login → session ID giữ nguyên → bucket không reset |
| 13 | `testIpv4MappedConvertedToIpv4` | `::ffff:` prefix → bucket cùng IPv4 |
| 14 | `testMultipleWindowsOverlap` | 3 window rows tồn tại |

**Tổng: 29 test cases** (số lượng là dự kiến, không phải tiêu chí hoàn thành)

---

## Bảng quyết định cuối cùng (cần duyệt)

| Mã | Quyết định | Đề xuất |
|---|---|---|
| RL-1 | Session key | `user_sessions.id` (string) từ row đã verify |
| RL-2 | Session skip | Cookie giả/lookup null → skip |
| RL-3 | IP canonical hóa | IPv4 giữ nguyên; IPv4-mapped → IPv4; IPv6 chuẩn hóa |
| RL-4 | email_ip key | `SHA-256(strtolower(trim($email)) . '\|' . $canonicalIp)` |
| RL-5 | email_ip skip | Email rỗng → skip; email không hợp lệ → vẫn hash |
| RL-6 | Ngưỡng login | session=10, ip=50, email_ip=5, window=900s |
| RL-7 | Ngưỡng register | session=5, ip=20, email_ip=3, window=900s |
| RL-8 | Reset | **Không reset** trong batch này; quota tự hết hạn |
| RL-9 | Cleanup | Deterministic, 1 giờ retention, LIMIT 1000 |

---

## File chính xác

**Mới (7):**
1. `app/Models/AuthRateLimit.php`
2. `app/Services/RateLimitService.php`
3. `app/Middleware/RateLimitMiddleware.php`
4. `app/Services/Auth/TooManyRequestsException.php`
5. `tests/Unit/Services/RateLimitServiceTest.php`
6. `tests/Integration/Auth/RateLimitTest.php`
7. `database/migrations/2026_10_20_005_auth_rate_limits.up.sql`

**Sửa (2):**
1. `config/app.php`
2. `database/migrations/2026_10_20_005_auth_rate_limits.down.sql`

**Điều kiện (1):**
1. `docs/database-design.md`

**Tổng: 7 + 3 = 10 file**

---

## 8. Trạng thái thực thi + Phát hiện phiên 16 (20/10/2026)

### 8.1. Đã triển khai (foundation, KHÔNG wire HTTP)

| File | Trạng thái |
|---|---|
| `app/Models/AuthRateLimit.php` | ✅ Tạo mới |
| `app/Services/RateLimitService.php` | ✅ Tạo mới |
| `app/Middleware/RateLimitMiddleware.php` | ✅ Tạo mới |
| `app/Services/Auth/TooManyRequestsException.php` | ✅ Tạo mới |
| `tests/Unit/Services/RateLimitServiceTest.php` | ✅ Tạo mới — 17 test |
| `tests/Integration/Auth/RateLimitTest.php` | ✅ Tạo mới — 21 test |
| `database/migrations/2026_10_20_005_auth_rate_limits.{up,down}.sql` | ✅ Tạo mới |
| `config/app.php` | ✅ Sửa — block `rate_limit` |
| `tests/Integration/Database/Wave4Test.php` | ✅ Sửa — `EXPECTED_TOTAL_TABLES` 29 → 30 |

### 8.2. Helper test dùng chung — đã tách DDL

`tests/Integration/Auth/AuthFixtureTrait.php` (đúng tên này, KHÔNG phải `AuthFixtureTraits`).

- **Gốc (đã bị loại):** `initAuthPdo()` chứa block "Defensive" query `information_schema.statistics` rồi nếu key < 4 cột thì `ALTER TABLE auth_rate_limits ADD UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start)` (bọc try/catch bỏ qua `Duplicate key name`).
- **Sau khi sửa:** `initAuthPdo()` gọi `$this->assertAuthRateLimitSchemaReady()`.
- `assertAuthRateLimitSchemaReady()` chỉ query `information_schema.tables` + `information_schema.statistics`, throw `\RuntimeException` với hướng dẫn lệnh apply khi bảng hoặc key 4-cột thiếu. **Không DDL, không DROP, không try/catch 1061.**
- Lý do: test helper không được tự vá schema. Schema state là trách nhiệm migrator, không phải test.

### 8.3. Schema thực tế — bảng mất toàn bộ index (đã phục hồi cuối phiên 16)

Phát hiện cuối qua `scripts/audit_auth_rate_limits_schema.php`: không chỉ thiếu UNIQUE KEY mà cả cấu trúc bảng hỏng.

| Cấu trúc | Migration 005 (chuẩn) | Thực tế DB test (trước phục hồi) |
|---|---|---|
| `id AUTO_INCREMENT` | có | không (`DEFAULT '0'`) |
| `PRIMARY KEY (id)` | có | thiếu |
| `idx_auth_rate_limits_window_start` | có | thiếu |
| `uq_auth_rate_limits_window` | có | thiếu |
| 8 cột (trừ `id.extra`) | có | có |

Quan trọng: migration 005 ĐÚNG. Thiếu schema là do test cũ, không phải do migration.

- Dấu hiệu nhận dạng `id DEFAULT '0'`: test cũ `testStorageFailureReturnsServiceUnavailableAndRollsBack` dùng `CREATE TABLE ... AS SELECT ... WHERE 1=0` (không copy PK/AUTO_INCREMENT/index) để backup, rồi `DROP TABLE`, rồi restore vào bảng trống. Khi restore xong bảng mất toàn bộ constraint, nên `ON DUPLICATE KEY UPDATE` thành no-op → rate limit biến thành pass-through (lỗi bảo mật).
- Bảng trống (0 rows) trước phục hồi → an toàn về dữ liệu khi ADD constraint.
- `schema_migrations` không thay đổi — migration 005 vẫn `applied` checksum `d80b2b81...`. Không xác định chính xác thời điểm test cũ chạy và hỏng bảng (lần `applied_at` ghi `2026-10-20 10:56:20`; các phiên trước không verify schema).

### 8.4. Phục hồi tối thiểu — đã thực hiện (`scripts/repair_auth_rate_limits_schema.php`)

- Hard guard `SELECT DATABASE() = cinema_booking_test`.
- Backup `SHOW CREATE TABLE` ra `storage/backup/auth_rate_limits_structure_<timestamp>.txt`.
- Kiểm tra NULL/duplicate trước khi ADD constraint (bảng trống nên không có rào cản).
- 4 lệnh theo thứ tự bắt buộc của MySQL (PRIMARY trước AUTO_INCREMENT để tránh lỗi 1075):
  1. `ALTER TABLE ... ADD PRIMARY KEY (id)`
  2. `ALTER TABLE ... MODIFY COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT`
  3. `ALTER TABLE ... ADD UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start)`
  4. `ALTER TABLE ... ADD KEY idx_auth_rate_limits_window_start (window_start)`
- Migration 005 KHÔNG bị sửa — `schema_migrations` vẫn `applied` checksum `d80b2b81...`.
- KHÔNG DROP/RENAME/recreate bảng. KHÔNG tạo migration 006 nghiệp vụ chỉ để tái tạo schema vốn đã đúng.

### 8.5. Test cũ `testStorageFailureReturnsServiceUnavailableAndRollsBack` — đã sửa tối thiểu

Nguyên nhân gốc: fault injection bằng `CREATE/RENAME/DROP/ALTER` bảng thật. Sửa:

- Bỏ mọi `CREATE/RENAME/DROP/ALTER` bảng thật khỏi test.
- Dùng `FailingPdo extends PDO` (PDO không `final`), inject qua `Database`. `failOnNthInsert = 2` ném `PDOException` đúng scope `ip` (sau khi scope `session` đã increment thật vì `LOCK_ORDER = [session, ip, email_ip]`).
- Thêm `testSuiteDoesNotAlterAuthRateLimitsSchema` — regression bắt ngay nếu ai đó lại dùng `CREATE TABLE ... AS SELECT`.

### 8.6. Schema sau phục hồi — khớp migration 005

Audit re-run: 0 diff (8 cột + PRIMARY + `uq_auth_rate_limits_window` + `idx_auth_rate_limits_window_start`).

Giới hạn bằng chứng: audit chỉ chứng minh **cấu trúc hiện tại**. Không chứng minh lịch sử dữ liệu nguyên vẹn — không có log DDL, không có `schema_migration_ddl_log`. Kết luận "test cũ là nguyên nhân" là suy luận từ dấu hiệu `id DEFAULT '0'` không `AUTO_INCREMENT` (đặc trưng của `CREATE TABLE ... AS SELECT`), không phải log chứng minh trực tiếp.

### 8.7. Test cuối + verification

**Baseline (đã chạy, giữ nguyên):**

| Lệnh | Kết quả |
|---|---|
| `phpunit` (full) | OK 371 tests, 2174 assertions, skipped 2, 13.07s |
| `phpunit tests/Unit/Services/RateLimitServiceTest.php` | OK 17/17, 27 assertions |
| `phpunit tests/Integration/Auth/RateLimitTest.php` | OK 22/22, 128 assertions |
| `phpunit --filter "Concurrent\|RateLimit"` | OK 39/39 (gồm 2 concurrency tests) |
| `audit_auth_rate_limits_schema.php` (re-run) | 0 diff |

**Sau khi thêm test mới (targeted, KHÔNG chạy lại full suite):**

| Lệnh | Kết quả |
|---|---|
| `phpunit --filter "Cleanup" tests/Integration/Auth/RateLimitTest.php` | OK 2 tests, 11 assertions |
| `phpunit tests/Integration/Auth/RateLimitTest.php` | OK 23/23, 170 assertions |
| `phpunit tests/Integration/Auth/RateLimitTest.php tests/Unit/Services/RateLimitServiceTest.php` | OK 40/40, 194 assertions |

Con số 371 là baseline **chưa** bao gồm `testCleanupFailureAfterCommitDoesNotBecome503`. Không chạy lại full suite vì chỉ thêm test, production code không đổi.

### 8.7b. Test cleanup failure — bổ sung mới

- `testCleanupDoesNotDeleteActiveBuckets` là test **retention** (bucket còn hiệu lực không bị xoá), **KHÔNG** phải test cleanup failure. Bản plan trước đã dùng nhầm tên này cho mục "cleanup lỗi".
- Trước phiên 16 **không có** test nào gây lỗi cleanup sau commit.
- Đã thêm `testCleanupFailureAfterCommitDoesNotBecome503`:
  - `FailingPdo` với `failOnDelete = true` → ném `PDOException` khi gặp `DELETE FROM auth_rate_limits`. Không DDL.
  - `awaitCleanupTrigger()` poll tới giây DB có `unix % 10 === 0` (điều kiện của `maybeCleanup()`), tối đa 12s.
  - Assert: admission không ném exception; `didFail` thực sự kích hoạt; quota đã commit (đọc lại qua connection chính = 1); transaction đã kết thúc trước khi cleanup chạy.

### 8.8. Phần còn chưa chốt

- `active_session_id` (generated + UQ): vẫn hoãn (xem phiên 13, 14, 15). KHÔNG dụng schema này.
- DDL atomicity: MySQL không có transaction rollback cho DDL — script kiểm tra điều kiện trước từng bước. Nếu giữa chừng lỗi mạng/timeout, chạy lại an toàn (idempotent cho PRIMARY/UQ/index đã có).
- DB dev (`cinema_booking`): chưa audit — script giả định schema đúng vì chưa ai chạy test ở DB này; không xác minh bằng số liệu (đúng giới hạn "không tác động DB dev").
- Task 4.6: vẫn chưa hoàn thành. Không mở Auth routes, không wire middleware trong batch này.

---

**Chờ duyệt trước khi triển khai.** Không viết code, không tạo/apply migration, không thay đổi schema hiện tại.
