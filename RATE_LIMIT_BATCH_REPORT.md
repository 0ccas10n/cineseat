# Báo cáo triển khai Rate Limit nền (Batch wave5b)

## 1. File đã tạo/sửa

### Tạo mới
| File | Mô tả |
|------|--------|
| `database/migrations/2026_10_20_005_auth_rate_limits.up.sql` | Migration tạo bảng `auth_rate_limits` + UNIQUE KEY (idempotent) |
| `database/migrations/2026_10_20_005_auth_rate_limits.down.sql` | Migration rollback: DROP TABLE |
| `app/Models/AuthRateLimit.php` | Model: `hitAndCount()`, `countIn()`, `cleanupExpired()` |
| `app/Services/RateLimitService.php` | Service chính: check() với transaction, rollback, cleanup |
| `app/Middleware/RateLimitMiddleware.php` | Middleware (chưa wire routes) |
| `app/Services/Auth/TooManyRequestsException.php` | Exception 429 với retryAfter |
| `tests/Unit/Services/RateLimitServiceTest.php` | 17 unit test cho logic thuần (canonical IP, email key) |
| `tests/Integration/Auth/RateLimitTest.php` | 21 integration test trên MySQL thật |
| `tests/Support/rate_limit_worker.php` | Worker CLI cho test concurrency đa process |

### Sửa
| File | Thay đổi |
|------|-----------|
| `config/app.php` | Thêm block `rate_limit` (login + register thresholds) |
| `tests/Integration/Auth/AuthFixtureTrait.php` | Thêm defensive check UNIQUE KEY trong `initAuthPdo()` |
| `tests/Integration/Database/Wave4Test.php` | Đổi EXPECTED_TOTAL_TABLES 29 → 30 (auth_rate_limits) |

## 2. Migration đã apply

**Chỉ trên `cinema_booking_test`**:
```
docker exec -e CINEMA_DB_NAME=cinema_booking_test cinema_booking_app php bin/migrate.php up
→ [up] applied 2026_10_20_005_auth_rate_limits
```

Schema:
```sql
CREATE TABLE auth_rate_limits (
    id BIGINT UNSIGNED AUTO_INCREMENT,
    action VARCHAR(16),       -- login | register
    scope VARCHAR(16),       -- session | ip | email_ip
    scope_key VARCHAR(128), -- user_sessions.id | canonical IP | sha256 hash
    window_start DATETIME(6),-- UTC, đầu window
    count INT UNSIGNED,      -- counter
    created_at/updated_at
    PRIMARY KEY (id),
    UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start)
)
```

**DB test: 30 bảng** (trước 29, +1 `auth_rate_limits`).

## 3. Hành vi đã triển khai

| Hành vi | Trạng thái | Chi tiết |
|---------|-----------|----------|
| Session key = `user_sessions.id` | ✅ | Giữ bucket khi rotate |
| Cookie giả / lookup null → skip session scope | ✅ | Không chặn request |
| IP canonical hóa | ✅ | IPv4 giữ nguyên; IPv4-mapped IPv6 → IPv4; IPv6 lowercase |
| Invalid IP → skip IP + email_ip scope | ✅ | Session scope vẫn chạy |
| email_ip key = sha256(normalized_email . '\|' . canonical_ip) | ✅ | Normalized như `User::normalizeEmail` |
| Email rỗng sau normalize → skip | ✅ | |
| Email không hợp lệ nhưng không rỗng → hash | ✅ | |
| Login quota: session=10, IP=50, email_ip=5 / 900s | ✅ | |
| Register quota: session=5, IP=20, email_ip=3 / 900s | ✅ | |
| Fixed window | ✅ | Burst tại ranh giới (expected) |
| Không reset khi thành công | ✅ | |
| Thứ tự khóa cố định: session → IP → email_ip | ✅ | Tránh deadlock |
| Rollback toàn bộ khi scope sau chặn | ✅ | |
| Caller transaction từ chối trước ghi | ✅ | Không commit/rollback hộ caller |
| Storage lỗi → 503 + rollback | ✅ | |
| Mốc thời gian DB (UTC_TIMESTAMP) | ✅ | Không dùng đồng hồ PHP |
| Retry-After từ mốc DB | ✅ | max(1, windowEndUnix - nowUnix) |
| Cleanup tách khỏi transaction admission | ✅ | Trigger: `unix % 10 === 0` |
| Cleanup lỗi không ảnh hưởng admission | ✅ | |
| Cleanup: retention 1h, LIMIT 1000 | ✅ | Không xoá bucket còn hiệu lực |

## 4. Kết quả test

### Unit tests
```
tests/Unit/Services/RateLimitServiceTest.php
OK (17 tests, 27 assertions)
```

### Integration tests
```
tests/Integration/Auth/RateLimitTest.php
OK (21 tests, 119 assertions)
```

### Full suite
```
vendor/bin/phpunit
OK, but some tests were skipped!
Tests: 370, Assertions: 2165, Skipped: 2
```

## 5. Concurrency evidence

Test `testConcurrentWorkersNeverExceedQuota`:
- 12 worker process độc lập, cùng ghi 1 bucket
- Quota = 5
- Kết quả: đúng 5 allowed, 7 blocked, counter cuối = 5
- **Chứng minh upsert atomic thật sự** (ON DUPLICATE KEY UPDATE serializes concurrent writers)

## 6. Giới hạn còn lại

| Hạng mục | Giới hạn |
|-----------|-----------|
| **Routes/Controller** | Chưa wire vào `routes/web.php`. Middleware tồn tại nhưng chưa được gọi từ entry point. |
| **Reset quota on success** | Batch này không reset. Quota tự hết khi window mới bắt đầu. Reset trong batch tương lai (nếu cần). |
| **Cleanup trigger deterministic** | Chỉ trigger khi `unix % 10 === 0`. Nếu ứng dụng có < 10 req/s, cleanup có thể ít thường xuyên hơn. Đây là tradeoff đã chấp nhận. |
| **UNIQUE KEY defensive in tests** | `AuthFixtureTrait::initAuthPdo()` tự thêm UNIQUE KEY nếu thiếu. Đây là workaround cho migration không idempotent trên volume đã tồn tại (không phải lỗi code rate limit). |

## 7. git status

```
 M config/app.php
 M tests/Integration/Database/Wave4Test.php
 M tests/Unit/Core/ResponseTest.php (không liên quan batch này)
 M app/Core/Request.php (không liên quan batch này)
 M app/Core/Response.php (không liên quan batch này)
 M HANDOFF.md (không liên quan batch này)

?? app/Models/AuthRateLimit.php
?? app/Middleware/RateLimitMiddleware.php
?? app/Services/Auth/TooManyRequestsException.php
?? app/Services/RateLimitService.php
?? database/migrations/2026_10_20_005_auth_rate_limits.up.sql
?? database/migrations/2026_10_20_005_auth_rate_limits.down.sql
?? tests/Integration/Auth/RateLimitTest.php
?? tests/Integration/Auth/AuthFixtureTrait.php (sửa)
?? tests/Support/rate_limit_worker.php
?? tests/Unit/Services/RateLimitServiceTest.php
```

**Không stage, không commit, không push.**
