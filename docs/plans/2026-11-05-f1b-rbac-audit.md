# F1b — RBAC staff + permission + AuditLogger (TASKS 13.2) Implementation Plan — r3

> **Cho agent thực thi:** một batch, 3 slice TDD tuần tự (S1 → S3), rồi S4 đóng batch (docs + verification + bàn giao). Bước dùng checkbox (`- [ ]`). Docker/DB/PHPUnit/Git mutation cần người dùng duyệt **trong lượt** (AGENTS.md 6.2). Lệnh PHP chạy trong container `app` của verify stack, kèm `-e CINEMA_VERIFY_SERVER_UUID=<uuid>` và `MSYS_NO_PATHCONV=1` khi gọi từ Git Bash. Không commit giữa các slice. Hai commit (C1 code, C2 docs đóng task) chỉ thực hiện sau khi Codex APPROVED và người dùng duyệt.

**Goal:**
- Mọi route `/api/admin/*`, `/admin/*`, `/api/staff/*`, `/staff/*` được kiểm **permission theo route**, map trong `config/permissions.php`.
- Path chưa map ⇒ 403. Path đã đăng ký nhưng gọi sai method ⇒ Router trả 405 + `Allow`, như hiện nay.
- Thêm role `staff` vào guard.
- `AuditLogger` ghi `audit_logs` **trong transaction của caller**, kèm actor/request metadata và redaction. Caller rollback ⇒ không còn dòng audit.

**Architecture:**
- `App\Core\Permissions` là bảng tra thuần: role code → permission; `"METHOD /path"` → permission; path → (method → permission). Dựng một lần trong `AppContext` từ `$appConfig['permissions']`.
- `RoleMiddleware::authorize()` giữ nguyên chuỗi session → refresh → user active, rồi thay bước `requireRoleByCode('admin')` bằng: tra path trong map → tra role code (`User::getRoleCodes`) → kiểm permission của đúng method, hoặc của path khi sai method → CSRF cho mutation → trả `null` để Router quyết handler hay 405.
- `AuditLogger::record(PDO $tx, AuditActor $actor, …)` chỉ `INSERT`, không `beginTransaction`/`commit`/`rollBack`.
- `AuditRedactor` (thuần, không DB) lọc dữ liệu trước khi `json_encode`.

**Tech Stack:** PHP 8.4 thuần MVC, PDO MySQL 8.4 InnoDB, PHPUnit 10.5, verify stack `compose.verify.yaml`.

**Spec:**
- `docs/plans/2026-11-04-full-project-completion-roadmap.md`: mục "F1b — RBAC staff + audit", bảng rủi ro R5, R29.
- `docs/database-design.md`: dòng `roles`, `audit_logs`.
- `docs/requirements.md` mục 3 (đoạn RBAC).
- TASKS 13.2.

---

## Delta r3 (phát sinh khi thực thi S2, người dùng duyệt 05/11/2026)

| Phát sinh | Sửa ở đâu |
|---|---|
| Regression S2 Step 7: `AdminShowtimePageTest::testAdminAtUnknownAdminChildPassesGuardThenNotFound` khóa hành vi cũ (admin vào `/admin/unknown` ⇒ 404). D6 đã duyệt đổi thành 403. Plan r2 bỏ sót test này. | **Thêm** `tests/Integration/Admin/AdminShowtimePageTest.php` vào C1 (test sửa 2 → **3**). Chỉ sửa đúng test đó thành `testAdminAtUnknownAdminChildIsForbiddenHtml` (403 HTML, `no-store`, không `Location`, dùng helper `dispatchResponse`/`assertHtml` có sẵn). Số liệu: C1 21 → **22** path (A13/**M9**); PHP 19 → **20** (V3/V4); G2 E 22 → **23** dòng (` M` ×**11**); G2/G3 trước C1 41+q → **42+q**; rollback restore 8 → **9** path; sau C1/C2 giữ 20+q và 18+q. |
| `catch (ForbiddenException)` trong `RoleMiddleware` không còn reachable vì middleware không gọi `requireRoleByCode` nữa | Xoá import + catch trong `RoleMiddleware` (cùng path đã có trong manifest). **Giữ** `AuthService::requireRoleByCode` và unit test của nó (D10). |

## Delta r2 (sửa theo Codex review r1)

| Finding | Sửa ở đâu |
|---|---|
| 1. Seam lỗi role lookup dùng chung | **Thêm file** `tests/Support/RoleGuardFailingPdo.php` (namespace `App\Tests\Support`). Chuyển nguyên class `AdminGuardFailingPdo` đang khai báo cuối `AdminRouteGuardTest.php` (dòng 524, 6 tham chiếu) sang file này, đổi tên thành `RoleGuardFailingPdo`; giữ hằng `LOAD_SESSION`/`REFRESH_SESSION`/`ROLE_LOOKUP`, `triggerCount` và điều kiện khớp SQL. `AdminRouteGuardTest` và `StaffRouteGuardTest` cùng `use` file này (S2 Step 1). Manifest: test mới 6 → 7; C1 20 → **21** path; PHP 18 → **19** (V3 lint, V4 hash); G2 E 21 → **22** dòng, G2/G3 k=1 40+q → **41+q**. |
| 2. Giữ contract HTTP của Router (405 + `Allow`) | `Permissions` thêm `methodsForPath()`. `RoleMiddleware` tách 3 nhánh: path chưa map ⇒ 403; method có trong map ⇒ kiểm permission của method đó; path có trong map nhưng sai method ⇒ kiểm user có permission của **ít nhất một** method trên path ⇒ vẫn chạy CSRF nếu là mutation ⇒ trả `null` để Router trả 405 + `Allow`. Mục "Thứ tự kiểm tra", D1 và D6 viết lại. Coverage test siết thành **tập path và tập method của map phải bằng đúng Router**. Thêm test 405 cho PUT/DELETE/PATCH (kèm CSRF), HEAD, GET sai method, POST sai method trên trang HTML; thêm ca 403 khi không có quyền với path và ca `invalid_csrf` khi mutation sai method thiếu CSRF (giữ `AdminShowtimePageTest::testAdminPageMutationWithoutCsrfGetsForbiddenHtml`). |
| 3. D3 lập luận sai về lịch sử role | D3 và bảng Rủi ro viết lại: `user_roles` **không** lưu lịch sử (PK `(user_id, role_id)`, chỉ `created_at`, xoá là mất). Khi role đổi, **không thể phục dựng** role của actor tại thời điểm hành động từ `audit_logs` + `user_roles`. F1b chấp nhận giới hạn này, ghi `actor_kind='staff'` cho cả admin và staff, **không snapshot role, không migration**. Nếu M7d cần phân biệt thì thiết kế snapshot ở đó (hướng đi ghi trong D3); F1b không thêm. |
| 4. Chốt vị trí test `AuditActor` / `requestId` | Đã kiểm: constructor `Database` chỉ gán thuộc tính, kết nối lười ở `pdo()`; constructor của `SessionManager`, `CsrfService`, `AuthService`, `RateLimitMiddleware`, `RateLimitService`, `Model` không gọi `pdo()`/`query`/`prepare`. **Chốt unit test** trong `tests/Unit/Services/Audit/AuditActorTest.php`: `new AppContext([], new Database())`. `Database` không có config, nên nếu bất kỳ đâu thử kết nối, test sẽ ném `RuntimeException` (tự chứng minh không chạm DB). Bỏ nhánh "nếu SQLite dùng được". |

---

## Hiện trạng đã đọc (snapshot `156588f`, branch `feature/f1b-rbac-audit`)

**`app/Middleware/RoleMiddleware.php`**
- Hiện trạng: `authorize()` chạy load session → refresh → user `active` → `auth->requireRoleByCode($userId, 'admin')` → CSRF cho POST/PUT/PATCH/DELETE (token chỉ từ body/header). Mã lỗi: `unauthenticated` 401, `forbidden`/`invalid_csrf` 403, còn lại 503. `ForbiddenException` → forbidden; `PDOException`/`ServiceUnavailableException` → 503.
- Hệ quả cho F1b: chỉ thay bước role; giữ thứ tự 401 → 403 forbidden → 403 invalid_csrf và cách bắt lỗi.

**`routes/web.php` before-hook + Router**
- Hiện trạng:
  - Prefix `/api/admin` (exact hoặc `/api/admin/…`) → `handle()` JSON. Prefix `/admin` (exact hoặc `/admin/…`) → `authorize()` + `guardFailure()` HTML + `admin_nav`.
  - Hook chạy **trước** khớp route. `Router::dispatch` sau hook: path lạ ⇒ 404; path có nhưng sai method ⇒ `http_response_code(405)` + `header('Allow: …')`, rồi handler `HomeController::methodNotAllowed` trả **chuỗi HTML** có danh sách method cho phép.
  - Không có `/staff`. Có 22 route quản trị (5 trang + 17 API).
- Hệ quả cho F1b: thêm 2 nhánh staff cùng kiểu boundary. Middleware phải trả `null` cho request sai method trên path hợp lệ để Router vẫn trả 405.

**`AdminShowtimePageTest::testAdminPageMutationWithoutCsrfGetsForbiddenHtml`**
- Hiện trạng: admin `POST /admin/showtimes` (route chỉ GET) thiếu CSRF ⇒ 403 HTML; comment trong test: "403 từ guard (CSRF) chứ không phải 405 của Router".
- Hệ quả cho F1b: nhánh sai method **vẫn chạy CSRF cho mutation** để giữ test này. Có CSRF hợp lệ ⇒ 405.

**`AuthService::requireRoleByCode`**
- Hiện trạng: production chỉ `RoleMiddleware` gọi; `AuthServiceTest` (unit) test trực tiếp 8 ca. Role chưa seed ⇒ 503.
- Hệ quả cho F1b: sau F1b không còn caller production (D10).

**`User::getRoles`**
- Hiện trạng: trả `list<int>` role_id.
- Hệ quả cho F1b: thêm `getRoleCodes(): list<string>`.

**Schema `roles`/`user_roles` (migration 001)**
- Hiện trạng: `roles(id, code UQ, name)`, `user_roles(user_id, role_id) PK, created_at`. Không có cột hiệu lực hay lịch sử. Seed `admin`/`staff`/`customer`.
- Hệ quả cho F1b: không cần migration. Không phục dựng được role cũ (D3).

**Schema `audit_logs` (migration 004)**
- Hiện trạng: `actor_user_id` FK users NULL (ON DELETE SET NULL); `actor_kind VARCHAR(16)` CHECK IN (`guest`,`user`,`staff`,`system`); `action VARCHAR(64)`; `entity_type VARCHAR(64)`; **`entity_id BIGINT UNSIGNED NOT NULL`**; `before_safe`/`after_safe` JSON NULL; `request_id VARCHAR(64)` NULL; `ip_truncated VARCHAR(45)` NULL; `created_at DATETIME(6) NOT NULL`.
- Hệ quả cho F1b: roadmap ghi `string $entityId` ⇒ lệch schema (D4). Không có kind `admin` (D3).

**Request id**
- Hiện trạng: chưa có trong codebase.
- Hệ quả cho F1b: `AppContext::requestId()` (D7).

**IP**
- Hiện trạng: `Request::getClientIp()` chỉ đọc `REMOTE_ADDR`. `RateLimitService::canonicalizeIp()` (public static) chuẩn hoá v4/v6/v4-mapped.
- Hệ quả cho F1b: dùng lại để cắt IP (D8).

**`AdminRouteGuardTest`**
- Hiện trạng:
  - Probe chỉ đăng ký trong test, tại `/api/admin/guard-test-probe`, `/api/admin/extra`, `/api/admin`, `/api/administrator`, `/api/admin-other`. PATCH đi qua `before`.
  - Class `AdminGuardFailingPdo` khai báo cuối file; `ROLE_LOOKUP` bắt câu `select … from roles`.
- Hệ quả cho F1b: probe trong vùng admin phải được inject map (S2). Seam chuyển sang `tests/Support/RoleGuardFailingPdo.php` (finding 1). Câu SQL mới vẫn chứa `from roles`.

**Test admin khác (`tests/Integration/Admin/*Test.php`, 21 file)**
- Hiện trạng: dựng `AppContext` từ `config/app.php` thật + `routes/web.php` thật.
- Hệ quả cho F1b: là regression tự nhiên cho map 22 route.

**`tests/Support/FaultInjectingPdo.php`**
- Hiện trạng: `failExecute(regex, times, driverCode)`, `executeCount(regex)`, …
- Hệ quả cho F1b: dùng cho test audit lỗi ⇒ business rollback.

**Constructor dependency trong `AppContext`**
- Hiện trạng: `Database::__construct` chỉ gán; `SessionManager`/`CsrfService`/`AuthService`/`RateLimitMiddleware`/`RateLimitService`/`Model` không truy vấn trong constructor.
- Hệ quả cho F1b: `new AppContext([], new Database())` dùng được trong unit test (finding 4).

---

## Contract RBAC

### Vai trò và permission (`config/permissions.php`)

```php
return [
    // Danh sách permission hợp lệ; role/route tham chiếu permission ngoài danh sách ⇒ lỗi cấu hình.
    'permissions' => [
        'catalog.manage', 'bookings.view', 'payments.review', 'refunds.request',
        'refunds.approve', 'refunds.record', 'audit.view', 'outbox.resend',
        'checkin.perform', 'bookings.view_basic',
    ],
    'roles' => [
        'admin'    => ['catalog.manage', 'bookings.view', 'payments.review', 'refunds.request',
                       'refunds.approve', 'refunds.record', 'audit.view', 'outbox.resend',
                       /* D2 */ 'checkin.perform', 'bookings.view_basic'],
        'staff'    => ['checkin.perform', 'bookings.view_basic'],
        'customer' => [],
    ],
    // Khoá "METHOD /path" khớp chính xác Request::getPath() (không query). Phải trùng đúng tập route Router đăng ký trong 4 vùng bảo vệ.
    'routes' => [ /* 22 route hiện có, bảng dưới */ ],
];
```

- `config/app.php` thêm `'permissions' => require __DIR__ . '/permissions.php'`.
- `AppContext` dựng `public readonly Permissions $permissions = new Permissions($appConfig['permissions'] ?? [])`.
- Thiếu khoá ⇒ cấu hình rỗng ⇒ mọi path trong vùng bảo vệ bị 403 (fail-closed).

Cả 22 route đều map tới `catalog.manage`:

| Nhóm | Route |
|---|---|
| Trang quản trị | `GET /admin/showtimes`, `GET /admin/showtimes/detail`, `GET /admin/showtimes/create`, `GET /admin/movies`, `GET /admin/rooms` |
| API suất chiếu | `GET /api/admin/showtimes`, `POST /api/admin/showtimes`, `GET /api/admin/showtimes/detail`, `POST /api/admin/showtimes/publish`, `POST /api/admin/showtimes/update`, `POST /api/admin/showtimes/cancel` |
| API phim | `GET /api/admin/movies`, `POST /api/admin/movies`, `GET /api/admin/movies/detail`, `POST /api/admin/movies/update`, `POST /api/admin/movies/archive` |
| API phòng | `GET /api/admin/rooms`, `POST /api/admin/rooms`, `GET /api/admin/rooms/detail`, `GET /api/admin/rooms/seats`, `POST /api/admin/rooms/update`, `POST /api/admin/rooms/seats/update` |

Chưa có route `/api/staff/*`, `/staff/*` thật (check-in thuộc M5c). Các permission chưa có consumer vẫn được khai báo theo roadmap.

### `App\Core\Permissions`

```php
final class Permissions
{
    /** @throws InvalidArgumentException cấu hình sai (permission lạ, khoá route sai dạng, role không phải list<string>) */
    public function __construct(array $config);

    /** true nếu ít nhất một role code được cấp $permission. Role code không có trong config ⇒ không cấp gì. */
    public function allows(array $roleCodes, string $permission): bool;

    /** Permission của đúng (method, path), hoặc null. */
    public function permissionForRoute(string $method, string $path): ?string;

    /**
     * Mọi method đã map cho path, dạng method → permission (thứ tự theo config).
     * Mảng rỗng ⇒ path chưa map (Router coi là 404 nếu không có trong vùng bảo vệ).
     *
     * @return array<string,string>
     */
    public function methodsForPath(string $path): array;
}
```

- **Validation ở constructor:**
  - `permissions` là `list<string>` khớp `/\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/`.
  - Mọi permission trong `roles`/`routes` phải thuộc `permissions`.
  - Khoá route khớp `/\A(GET|POST|PUT|PATCH|DELETE) \/\S*\z/`.
  - Vi phạm ⇒ `InvalidArgumentException` khi dựng `AppContext`.
- `allows()` với permission không thuộc `permissions` ⇒ `InvalidArgumentException`.
- Không đọc role/permission từ request (body, query, header, cookie). Không cache qua request.

### Thứ tự kiểm tra trong `RoleMiddleware::authorize(Request)` (r2)

1. Session load + refresh. Thiếu session hoặc `user_id` NULL ⇒ `unauthenticated` (401). *(giữ nguyên)*
2. User tồn tại và `status = 'active'`, không thì `unauthenticated`. *(giữ nguyên)*
3. `$byMethod = $permissions->methodsForPath($path)`. Rỗng ⇒ `forbidden` (**path chưa map trong vùng ⇒ 403**).
4. `$codes = (new User($db))->getRoleCodes($userId)`.
   - **Method có trong `$byMethod`:** `allows($codes, $byMethod[$method])`; sai ⇒ `forbidden`.
   - **Method không có trong `$byMethod` (sai method, kể cả HEAD/OPTIONS):** user phải có ít nhất một permission trong `array_unique(array_values($byMethod))`; không có ⇒ `forbidden`. Như vậy người không có quyền với path không thăm dò được danh sách method.
5. Method thuộc POST/PUT/PATCH/DELETE ⇒ CSRF chỉ từ body/header; sai ⇒ `invalid_csrf`. Áp dụng **cả** nhánh sai method (giữ test `AdminShowtimePageTest` và hành vi hiện tại "guard chạy trước khớp route"). *(giữ nguyên)*
6. Trả `null`. Router tự quyết: method đúng ⇒ handler; sai method ⇒ **405 + `Allow`** (`Router::handleMethodNotAllowed` + `HomeController::methodNotAllowed`, không đổi).
7. `PDOException`/`ServiceUnavailableException` ở bất kỳ bước nào ⇒ `service_unavailable` (503). *(giữ nguyên)*

Bước 3–4 chỉ đúng khi tập path/method của map **trùng đúng** Router. `testProtectedRoutesMatchPermissionMapExactly` (S2) chốt điều này: thêm route mà quên map, hoặc map thừa/thiếu method, đều làm test đỏ.

`User::getRoleCodes` dùng câu `SELECT r.code FROM roles r INNER JOIN user_roles ur ON ur.role_id = r.id WHERE ur.user_id = ? ORDER BY r.code ASC`. Câu này bắt đầu bằng `select` và chứa `from roles`, nên `RoleGuardFailingPdo::ROLE_LOOKUP` vẫn bắt được.

### Wiring `routes/web.php`

- Giữ nhánh `/api/admin` (JSON) và `/admin` (HTML + `admin_nav`).
- Thêm `/api/staff` (exact hoặc `/api/staff/…`) ⇒ `(new RoleMiddleware($context))->handle($request)`.
- Thêm `/staff` (exact hoặc `/staff/…`) ⇒ `authorize()`; lỗi ⇒ `$adminShowtimePageControllerFactory()->guardFailure($code)`. Không gán `admin_nav`.
- `/staffing`, `/api/staff-x`, `/api/staffs` **không** thuộc vùng bảo vệ.

### Thay đổi và giữ nguyên hành vi HTTP (D6, r2)

| Tình huống | Trước F1b | Sau F1b |
|---|---|---|
| Guest, mọi path trong vùng (kể cả sai method/path lạ) | 401 | 401 (không đổi) |
| Admin, path **chưa đăng ký** trong vùng (`GET /api/admin/nope`, `GET /api/admin`, `GET /api/admin/movies/`) | 404 HTML (Router) | **403 JSON `forbidden`** (đổi) |
| Admin, path đã đăng ký, **sai method**, GET/HEAD hoặc mutation có CSRF hợp lệ (`PUT /api/admin/movies`, `HEAD /api/admin/rooms`) | 405 + `Allow` | 405 + `Allow` (không đổi) |
| Admin, path đã đăng ký, sai method, mutation **thiếu CSRF** (`POST /admin/showtimes`) | 403 `invalid_csrf` | 403 `invalid_csrf` (không đổi) |
| Customer/staff, path admin đã đăng ký, sai method | 403 `forbidden` (thiếu role) | 403 `forbidden` (thiếu permission của path; mã không đổi) |
| Staff gọi admin, đúng method | 403 `forbidden` | 403 `forbidden` (không đổi) |
| Role `admin` chưa seed trong DB | 503 | **403** (đổi) |

---

## Contract AuditLogger

### API

```php
namespace App\Services\Audit;

final class AuditActor
{
    public const KINDS = ['guest', 'user', 'staff', 'system'];

    /** @throws InvalidArgumentException kind lạ; user/staff thiếu userId hoặc userId <= 0; guest/system có userId; requestId sai dạng */
    public function __construct(
        public readonly string $kind,
        public readonly ?int $userId,
        public readonly ?string $requestId,   // /\A[A-Za-z0-9_-]{1,64}\z/
        public readonly ?string $ipTruncated, // đã cắt, ≤ 45 ký tự
    );

    /** Dựng từ request HTTP: requestId lấy từ AppContext::requestId(), IP cắt theo D8. */
    public static function forRequest(Request $request, string $requestId, string $kind, ?int $userId): self;

    /** IPv4 → /24 (a.b.c.0), IPv6 → /48, v4-mapped → như IPv4, không hợp lệ/null → null. */
    public static function truncateIp(?string $rawIp): ?string;
}

final class AuditRedactor
{
    /** @param list<string> $allowedFields */
    public function redact(?array $data, array $allowedFields): ?array;
}

final class AuditLogger
{
    /** @param array<string, list<string>> $fieldAllowlist entity_type → field top-level được ghi */
    public function __construct(array $fieldAllowlist, AuditRedactor $redactor = new AuditRedactor());

    /**
     * Ghi một dòng audit trong transaction ĐANG MỞ của caller. Không commit/rollback.
     *
     * @throws \LogicException            $tx không trong transaction (không chạy SQL)
     * @throws \InvalidArgumentException  action/entityType sai dạng, entityType không có allowlist, entityId <= 0,
     *                                    dữ liệu không mã hoá JSON được (không chạy SQL)
     * @throws \PDOException              INSERT lỗi, nổi nguyên lên để caller rollback toàn bộ
     */
    public function record(
        PDO $tx,
        AuditActor $actor,
        string $action,       // /\A[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*\z/, ≤ 64
        string $entityType,   // /\A[a-z][a-z0-9_]{0,63}\z/
        int $entityId,        // > 0, khớp BIGINT UNSIGNED
        ?array $beforeSafe,
        ?array $afterSafe,
    ): void;
}
```

### Transaction boundary

- **Caller sở hữu transaction.** `record()` kiểm `$tx->inTransaction()`; false ⇒ `LogicException` trước mọi SQL.
- `record()` chỉ chạy một `INSERT INTO audit_logs (…) VALUES (…, UTC_TIMESTAMP(6))` qua prepared statement. Không `beginTransaction`/`commit`/`rollBack`, không savepoint, không try/catch nuốt lỗi.
- **Fail-closed:** INSERT lỗi ⇒ `PDOException` nổi lên ⇒ caller rollback ⇒ business change mất theo. Không có thay đổi nghiệp vụ nào được commit mà thiếu audit.
- Validation (actor, action, entity, allowlist, JSON) chạy **trước** INSERT. Lỗi ⇒ exception, không có SQL nào chạy (test bằng `executeCount`).
- **Khoá:** INSERT lấy insert-intention lock trên `audit_logs`, cộng shared lock trên dòng `users` của `actor_user_id` (kiểm FK). Consumer gọi `record()` sau các câu khoá nghiệp vụ và **trước** `IdempotencyService::complete()` (theo F1a, `complete` là câu ghi cuối). Ghi chú này đưa vào docblock.
- Thời gian lấy từ DB (`UTC_TIMESTAMP(6)`), cùng quy ước F1a.

### Actor và request metadata

- `actor_user_id` = `AuditActor::$userId`; `actor_kind` = `$kind`. Bất biến: `user`/`staff` ⇒ có userId; `guest`/`system` ⇒ userId NULL.
- Admin và staff thao tác back-office ⇒ `kind = 'staff'` (D3). Khách đã đăng nhập ⇒ `user`; khách vãng lai ⇒ `guest`; CLI/scheduler ⇒ `system`.
- **Không snapshot role** tại thời điểm hành động (D3).
- `request_id` = `AppContext::requestId()`: 16 byte ngẫu nhiên → 32 hex, sinh lười một lần mỗi instance. Không lấy từ header client, không trả ra response (D7). CLI truyền `null`.
- `ip_truncated` = `AuditActor::truncateIp($request->getClientIp())`, qua `RateLimitService::canonicalizeIp()`; không tin `X-Forwarded-For`.

### Redaction (`AuditRedactor::redact`)

Áp cho `before_safe` và `after_safe` theo thứ tự:

1. `null` ⇒ `null`.
2. **Allowlist top-level:** chỉ giữ khoá có trong `$fieldAllowlist[$entityType]`; khoá khác bị bỏ (không ghi tên, không ghi giá trị).
3. **Denylist thắng allowlist, ở mọi cấp lồng nhau:**
   - Khoá được chuẩn hoá (lowercase, bỏ `_`/`-`).
   - Nếu khoá chứa một trong `password`, `passwd`, `secret`, `token`, `signature`, `securehash`, `hash`, `ciphertext`, `apikey`, `authorization`, `cookie`, `csrf`, `otp` ⇒ giá trị thay bằng `"[REDACTED]"`, khoá vẫn giữ.
4. **Email:**
   - Khoá chứa `email`, giá trị là chuỗi ⇒ `k***@example.com`.
   - Mọi chuỗi khác chứa mẫu `/[^\s@]+@[^\s@]+\.[^\s@]+/` được che theo cùng cách.
5. **Điện thoại:** khoá chứa `phone` ⇒ `***` + 3 chữ số cuối.
6. **Độ dài:** chuỗi dài hơn 500 ký tự (mb) bị cắt còn 500 + `…`.
7. **Kiểu dữ liệu:**
   - Chỉ nhận scalar, `null` hoặc array lồng nhau, tối đa sâu 4.
   - Object, resource, float không hữu hạn, hoặc sâu hơn 4 ⇒ `InvalidArgumentException`.
   - `json_encode` dùng `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE`; lỗi đổi thành `InvalidArgumentException`.

F1b không có consumer production (D5): consumer M2+ tự truyền allowlist khi dựng `AuditLogger`.

### Append-only

`AuditLogger` chỉ có `record()`. Không thêm Model `AuditLog` (đọc thuộc M7d), không có method update/delete. Chặn ở tầng DB nằm ngoài phạm vi.

---

## Quyết định cần duyệt (đã rà lại ở r2)

| # | Câu hỏi | Đề xuất | Lý do / phương án khác |
|---|---|---|---|
| D1 | Map route → permission đặt ở đâu? | **Map `"METHOD /path"` trong `config/permissions.php`, kiểm ở `RoleMiddleware` (before-hook).** Path chưa map ⇒ 403. Path có map nhưng sai method ⇒ kiểm quyền theo path, CSRF nếu là mutation, rồi để Router trả 405 + `Allow`. Coverage test chốt tập path và tập method của map **bằng đúng** Router trong 4 vùng. | Một chỗ duy nhất, inject được qua `$appConfig` trong test. Phương án khác: bọc handler trong `web.php` tự giữ 405, nhưng phân tán và không có coverage test tự nhiên. |
| D2 | Admin có permission của staff? | **Có**: `admin` liệt kê thêm `checkin.perform`, `bookings.view_basic`. | Roadmap ghi admin ⊇. Danh sách tường minh, không kế thừa role. |
| D3 (r2) | `actor_kind` của admin, và có phân biệt role tại thời điểm hành động không? | **`actor_kind='staff'` là nhóm back-office cho cả admin và staff. Không snapshot role, không migration ở F1b.** Ghi rõ trong `database-design.md`. | **Giới hạn:** `user_roles` không lưu lịch sử. Khi role của user đổi (thêm/xoá admin), role tại thời điểm hành động **không phục dựng được**; `actor_user_id` chỉ cho biết ai, không cho biết với vai trò nào. F1b chưa có consumer nên chưa cần. **Nếu M7d cần**, có hai hướng phải thiết kế và duyệt lúc đó: (a) migration thêm cột `actor_role_codes JSON NULL`, logger nhận danh sách role từ cùng lần tra `getRoleCodes` mà middleware dùng; (b) migration mở rộng CHECK `actor_kind` thêm `admin` (chỉ phân biệt admin/staff, không đủ cho đa role). Không nhét snapshot vào `before_safe`/`after_safe` vì hai cột đó là dữ liệu entity đã redaction. |
| D4 | Lệch signature roadmap | **`int $entityId`** (schema `BIGINT UNSIGNED`) và **`AuditActor`** thay cho cặp `?int $actorUserId, string $actorKind`; `request_id`/`ip_truncated` đi qua actor. **Không sửa roadmap**, ghi lệch trong HANDOFF. | `string` bị MySQL ép kiểu ngầm. Value object giữ bất biến kind↔userId ở một chỗ. |
| D5 | Gắn audit vào thao tác admin catalog hiện có? | **Không.** Consumer đầu tiên: M2/M5c; M7 audit refund. | Phải truyền actor qua 6 service, thêm hơn 12 path. Rủi ro: logger chưa có caller production tới M2 (`shortcut:` trong docblock). |
| D6 (r2) | Chấp nhận bảng "Thay đổi và giữ nguyên hành vi HTTP"? | **Chấp nhận.** Chỉ 2 thay đổi: path chưa đăng ký trong vùng ⇒ 403 thay vì 404 (với user đã đăng nhập); role `admin` chưa seed ⇒ 403 thay vì 503. 405 + `Allow` và `invalid_csrf` giữ nguyên. | 403 cho path lạ không lộ cấu trúc route. `Permissions` tự validate cấu hình khi boot, bù cho việc mất 503 khi role chưa seed. |
| D7 | Request id | **Sinh trong `AppContext::requestId()`, không nhận từ header, không trả header.** | Tránh client tiêm giá trị vào audit. `X-Request-Id` để M8. |
| D8 | Cắt IP | **IPv4 /24, IPv6 /48**, chuẩn hoá qua `RateLimitService::canonicalizeIp()`. | Mức phổ biến cho ẩn danh một phần; vừa cột 45 ký tự. |
| D9 | Quy tắc redaction | Như mục "Redaction". | Đáp ứng test roadmap (che `password`, `token`, chữ ký, email một phần). Denylist thắng allowlist để chặn lộ secret khi cấu hình sai. |
| D10 | `AuthService::requireRoleByCode` hết caller production | **Giữ nguyên** cùng 8 unit test, ghi `shortcut:` trong HANDOFF. | Xoá thì chạm 2 path ngoài phạm vi; dọn ở M8. |
| D11 | Đóng TASKS 7.2 (CSRF) trong F1b? | **Không**; rà khi đóng F1 (F1d). | F1b không đổi logic CSRF. |

---

## Review Focus

| # | Rủi ro cần soi | Test chốt |
|---|---|---|
| 1 | Route quên map, hoặc map lệch method so với Router | `testProtectedRoutesMatchPermissionMapExactly`, `testUnregisteredAdminPathIsForbiddenForAdmin` (S2) |
| 2 | Sai method trên route hợp lệ phải ra 405 + `Allow`, không thành 403, nhưng người không có quyền với path không thăm dò được | `testRegisteredPathWrongMethodIs405ForAuthorizedUser`, `testWrongMethodWithoutPathPermissionIsForbidden`, `testWrongMethodMutationWithoutCsrfIsInvalidCsrf` (S2) |
| 3 | Leo quyền qua input client; thu hồi role giữa phiên | `testClientSuppliedRoleOrPermissionIsIgnored`, `testRoleRevokedMidSessionIsForbiddenOnNextRequest` (S2) |
| 4 | Audit khi caller rollback hoặc INSERT audit lỗi ⇒ không có dòng audit, không có business row | `testCallerRollbackLeavesNoAuditRow`, `testAuditInsertFailureRollsBackBusinessWrite` (S3) |
| 5 | Secret lọt vào JSON audit | `testSentinelSecretsNeverStoredRaw` (S3) + unit redactor |

---

### S1: `Permissions` + `config/permissions.php` + `User::getRoleCodes`

**Files:**
- Create: `config/permissions.php`, `app/Core/Permissions.php`, `tests/Unit/Core/PermissionsTest.php`
- Modify: `config/app.php`, `app/Models/User.php`, `tests/Integration/Auth/UserModelIntegrationTest.php`

- [ ] **Step 1 (red):** viết `PermissionsTest`:
  - **Config thật:**
    - 22 route ⇒ `catalog.manage`.
    - `permissionForRoute('GET', '/api/admin/nope') === null`; method sai (`POST /api/admin/rooms/detail`) ⇒ null; path có `/` cuối ⇒ null.
    - `methodsForPath('/api/admin/movies') === ['GET' => 'catalog.manage', 'POST' => 'catalog.manage']`; `methodsForPath('/api/admin/movies/detail') === ['GET' => 'catalog.manage']`; `methodsForPath('/api/admin/nope') === []`.
  - **`allows`:**
    - admin ⇒ 10/10 permission; staff ⇒ chỉ 2 permission staff; customer ⇒ 0.
    - `[]` ⇒ false; role code lạ ⇒ false; `Admin` (sai hoa thường) ⇒ false.
    - `['staff','customer']` ⇒ đúng tập staff.
  - **Validation (data provider):** permission lạ trong role; permission lạ trong route; khoá route sai dạng (`'get /x'`, `'GET x'`, `'OPTIONS /x'`, `'HEAD /x'`); role không phải list; `allows([...], 'unknown.perm')` ⇒ `InvalidArgumentException`.
  - **Rỗng:** `new Permissions([])` ⇒ mọi tra cứu trả null/`[]`/false.

  Thêm vào `UserModelIntegrationTest`: `testGetRoleCodesReturnsSortedCodes` (staff + admin ⇒ `['admin','staff']`) và `testGetRoleCodesEmptyForUserWithoutRoles`.
- [ ] **Step 2:** chạy, xác nhận đỏ đúng lý do (class/method chưa có, không phải SETUP_FAILURE).
- [ ] **Step 3 (green):** viết `Permissions`, `config/permissions.php`; sửa `config/app.php`; thêm `User::getRoleCodes`.
- [ ] **Step 4:** chạy `PermissionsTest`, `UserModelIntegrationTest`, `UserModelTest` ⇒ xanh.

### S2: Guard theo permission + vùng staff (A02) + giữ 405

**Files:**
- Create: `tests/Support/RoleGuardFailingPdo.php`, `tests/Integration/Auth/PermissionMatrixTest.php`, `tests/Integration/Auth/StaffRouteGuardTest.php`
- Modify: `app/Core/AppContext.php` (thuộc tính `permissions`), `app/Middleware/RoleMiddleware.php`, `routes/web.php`, `tests/Integration/Admin/AdminRouteGuardTest.php`, `tests/Integration/Admin/AdminShowtimePageTest.php` (r3: chỉ đổi test path admin lạ 404 → 403 HTML)

- [ ] **Step 1 — tách seam (refactor test, chưa đổi production):**
  - Tạo `tests/Support/RoleGuardFailingPdo.php`: `namespace App\Tests\Support; final class RoleGuardFailingPdo extends PDO`. Nội dung chuyển nguyên từ `AdminGuardFailingPdo`; `MESSAGE_MARKER` đổi thành `'role-guard simulated storage fault'`.
  - Trong `AdminRouteGuardTest`: xoá class cuối file, thêm `use App\Tests\Support\RoleGuardFailingPdo;`, thay 6 tham chiếu.
  - Chạy `AdminRouteGuardTest` (code production chưa đổi) ⇒ phải **xanh nguyên số test**. Đây là bằng chứng refactor không đổi hành vi.
- [ ] **Step 2 (red) — `PermissionMatrixTest`:** fixture + cleanup qua `AuthFixtureTrait`, cùng env assertion và baseline row-count như `AdminRouteGuardTest`. Mỗi test 405 gọi `http_response_code(200)` trước khi dispatch để không dính mã của test trước.
  - `testPermissionMatrix`
    - Data provider: 22 route của config thật × persona {guest, customer, staff, admin, staff+customer, admin+staff}.
    - Gọi thẳng `RoleMiddleware::authorize()`; không chạy handler.
    - Kỳ vọng: guest ⇒ `unauthenticated`. customer, staff, staff+customer ⇒ `forbidden`. admin, admin+staff ⇒ GET `null`; POST thiếu CSRF ⇒ `invalid_csrf`; POST có CSRF ⇒ `null`.
  - `testProtectedRoutesMatchPermissionMapExactly`
    - Dựng Router từ `routes/web.php` thật, lấy `getRoutes()`, lọc path thuộc 4 vùng bảo vệ (cùng quy tắc boundary với web.php).
    - Với mọi path: lấy `$mapped = array_keys(methodsForPath($path))` và `$registered = array_keys($routes[$path])`, `sort()` từng mảng (sắp xếp tại chỗ), rồi `assertSame($registered, $mapped, $path)`. Không so sánh giá trị trả về của `sort()`, vì hàm đó luôn trả `true`.
    - Mọi path trong `routes` của config phải có trong Router.
  - `testUnregisteredAdminPathIsForbiddenForAdmin` — admin `GET /api/admin/nope`, `GET /api/admin`, `GET /api/admin/movies/` qua `dispatch` ⇒ 403 JSON `forbidden`.
  - `testRegisteredPathWrongMethodIs405ForAuthorizedUser`
    - Data provider, admin, CSRF hợp lệ cho mutation:
      - `PUT /api/admin/movies`
      - `DELETE /api/admin/movies/detail`
      - `PATCH /api/admin/showtimes/publish`
      - `HEAD /api/admin/rooms`
      - `GET /api/admin/movies/update`
      - `POST /admin/movies` (trang HTML)
    - Kỳ vọng:
      - `dispatch()` trả **chuỗi** (không phải `Response` của guard);
      - `http_response_code() === 405`;
      - body chứa `implode(', ', array_keys($router->getRoutes()[$path]))`, tức đúng danh sách mà Router đưa vào `Allow`;
      - số dòng `movies`/`rooms`/`showtimes` không đổi.
  - `testWrongMethodMutationWithoutCsrfIsInvalidCsrf` — admin `PUT /api/admin/movies` thiếu CSRF ⇒ 403 JSON `invalid_csrf` (cùng nguyên tắc với `AdminShowtimePageTest`).
  - `testWrongMethodWithoutPathPermissionIsForbidden` — staff `PUT /api/admin/movies` có CSRF ⇒ 403 `forbidden`; customer `HEAD /api/admin/rooms` ⇒ 403 `forbidden`; guest `DELETE /api/admin/movies` ⇒ 401.
  - `testRoleRevokedMidSessionIsForbiddenOnNextRequest` — admin qua guard; xoá dòng `user_roles` admin của fixture; cùng cookie, `AppContext` mới ⇒ `forbidden`.
  - `testUnknownDbRoleGrantsNothing` — chèn role `f1b_superuser_<rand>` (track id, xoá ở tearDown), gán cho user ⇒ mọi route `forbidden`.
  - `testClientSuppliedRoleOrPermissionIsIgnored` — customer `POST /api/admin/movies` có CSRF, body `role=admin&permission=catalog.manage`, header `X-Role: admin`, query `?role=admin` ⇒ `forbidden`.
- [ ] **Step 3 (red) — `StaffRouteGuardTest`:**
  - **Setup:**
    - Helper `dispatchWithProbe(Request $request, list<string> $probeMethods)`: đăng ký probe cho đúng các method được truyền, không phụ thuộc method của request.
    - Inject vào `$appConfig['permissions']['routes']`: `GET /api/staff/guard-test-probe` và `POST /api/staff/guard-test-probe` ⇒ `checkin.perform`; `GET /staff/guard-test-probe` ⇒ `checkin.perform`.
    - Lỗi storage dùng `RoleGuardFailingPdo`.
  - **Truy cập API staff:**
    - `testGuestCallingStaffApiIsUnauthenticated` ⇒ 401.
    - `testCustomerCannotCallStaffApi` *(roadmap)* ⇒ 403 `forbidden`.
    - `testStaffReachesStaffApiProbe` (GET); `testStaffPostWithoutCsrfIsInvalidCsrf`; `testStaffPostWithCsrfReachesProbe`.
    - `testAdminReachesStaffApiProbe` (D2).
    - `testStaffUnmappedPathIsForbidden` — `GET /api/staff/nope` ⇒ 403.
  - **Ca roadmap trên vùng admin:**
    - `testStaffCannotCallAdminApi` *(roadmap)* — route thật `POST /api/admin/movies`, staff có CSRF ⇒ 403 `forbidden`; số dòng `movies` không đổi.
    - `testAdminRouteWithoutPermissionIs403` *(roadmap)* — inject bỏ `catalog.manage` khỏi `admin`; admin `GET /api/admin/movies` ⇒ 403 `forbidden`.
  - **Sai method trên API staff:**
    - `testStaffWrongMethodOnStaffProbeIs405` — probe đăng ký GET + POST; staff `DELETE` có CSRF ⇒ 405, body chứa `GET, POST`.
    - `testCustomerWrongMethodOnStaffProbeIsForbidden` — cùng request với customer ⇒ 403 `forbidden`.
  - **Boundary:** `testStaffPrefixBoundary` — `/staffing`, `/api/staff-x`, `/api/staffs` không bị guard; `/api/staff` exact bị guard (guest ⇒ 401).
  - **Trang staff:** `testStaffPageGuestRedirectsToLogin` (302 `/login`, `Cache-Control: no-store`); `testCustomerOnStaffPageGets403Html` (HTML, không có `admin_nav`).
  - **Lỗi storage:** `testStaffAreaStorageFailureIs503` — `RoleGuardFailingPdo::ROLE_LOOKUP` ⇒ 503 `service_unavailable`.
- [ ] **Step 4 — map probe trong `AdminRouteGuardTest`:** `setUp()` thêm vào `$this->appConfig['permissions']['routes']`: `GET`/`POST`/`PUT`/`DELETE`/`PATCH` × `/api/admin/guard-test-probe`, và `GET /api/admin/extra` ⇒ `catalog.manage`. Không đổi kỳ vọng nào. PATCH đi qua `before`, nên middleware vẫn tra `PATCH /api/admin/guard-test-probe`.
- [ ] **Step 5:** chạy, xác nhận đỏ đúng lý do.
- [ ] **Step 6 (green):** `AppContext` thêm `public readonly Permissions $permissions`; `RoleMiddleware` theo "Thứ tự kiểm tra (r2)", docblock ghi "khu quản trị và staff"; `web.php` thêm 2 nhánh staff.
- [ ] **Step 7:** chạy 2 test mới + `AdminRouteGuardTest` + 20 file còn lại trong `tests/Integration/Admin/` (gồm `AdminShowtimePageTest`), mỗi file một process + `RouterBeforeHookTest` + `RouterTest` ⇒ xanh.

### S3: `AuditActor` + `AuditRedactor` + `AuditLogger` + `AppContext::requestId()`

**Files:**
- Create: `app/Services/Audit/AuditActor.php`, `app/Services/Audit/AuditRedactor.php`, `app/Services/Audit/AuditLogger.php`, `tests/Unit/Services/Audit/AuditActorTest.php`, `tests/Unit/Services/Audit/AuditRedactorTest.php`, `tests/Integration/Audit/AuditLoggerTest.php`
- Modify: `app/Core/AppContext.php` (`requestId()`)

- [ ] **Step 1 (red) — unit `AuditActorTest`** (vị trí đã chốt; không DB):
  - **Kind:** 4 kind hợp lệ; kind lạ (`admin`, `''`) ⇒ exception.
  - **Bất biến kind↔userId:** `user`/`staff` thiếu userId hoặc userId ≤ 0 ⇒ exception; `guest`/`system` có userId ⇒ exception.
  - **requestId:** 65 ký tự hoặc có khoảng trắng ⇒ exception.
  - **`truncateIp`:**
    - `203.0.113.77` ⇒ `203.0.113.0`
    - `2001:db8:abcd:12::1` ⇒ `2001:db8:abcd::`
    - `::ffff:198.51.100.9` ⇒ `198.51.100.0`
    - `not-an-ip` / `''` / `null` ⇒ null
  - **`forRequest`:** đọc `REMOTE_ADDR`, bỏ qua `HTTP_X_FORWARDED_FOR`.
  - **`testAppContextRequestIdIsStablePerInstanceAndUniqueAcrossInstances`:** `new AppContext([], new Database())` (không config). Giá trị khớp `/\A[0-9a-f]{32}\z/`; gọi 2 lần cùng giá trị; 2 instance khác giá trị. Nếu có chỗ nào kết nối DB, `Database` không config sẽ ném `RuntimeException` và test fail (tự chứng minh không chạm DB).
  - **`testForRequestUsesAppContextRequestId`:** `AuditActor::forRequest($request, $context->requestId(), 'staff', 7)` ⇒ `requestId` khớp.
- [ ] **Step 2 (red) — unit `AuditRedactorTest`:**
  - Khoá ngoài allowlist bị bỏ.
  - Denylist thắng allowlist, ở cả cấp lồng nhau (data provider): `password`, `Password`, `new_password`, `token`, `csrf_token`, `vnp_SecureHash`, `signature`, `qr_token_hash`, `payment_url_ciphertext`, `Authorization`, `api-key` ⇒ `"[REDACTED]"`.
  - `email` ⇒ `k***@example.com`; email trong `notes` bị che; `phone` ⇒ `***789`.
  - Chuỗi 600 ký tự ⇒ 500 + `…`.
  - `null` ⇒ `null`.
  - Object / `INF` / sâu 5 cấp ⇒ `InvalidArgumentException`.
  - Mảng đầu vào không bị đổi.
- [ ] **Step 3 (red) — integration `AuditLoggerTest`:**
  - **Setup:** cùng env/identity assertion. Mỗi dòng `audit_logs` đã commit được track id và xoá ở tearDown; baseline row-count so trước/sau. Allowlist test: `['f1b_test_entity' => ['title','email','password','meta']]`.
  - **Commit/rollback:**
    - `testRecordInsideCommittedTxPersistsRedactedRow` — đúng 1 dòng: `actor_user_id`, `actor_kind='staff'`, `action`, `entity_type`, `entity_id`, `request_id`, `ip_truncated`, JSON đã redaction; `created_at` nằm giữa hai lần đọc `UTC_TIMESTAMP(6)`.
    - `testCallerRollbackLeavesNoAuditRow` *(roadmap)*.
  - **Không chạy SQL khi đầu vào sai:**
    - `testRecordWithoutTransactionThrowsAndWritesNothing` — `LogicException`; `FaultInjectingPdo::executeCount('/INSERT INTO audit_logs/i') === 0`.
    - `testValidationFailureRunsNoSql` — entity không có allowlist / `entityId = 0` / action sai dạng ⇒ exception; `executeCount = 0`; tx vẫn mở.
  - **Lỗi INSERT kéo theo rollback nghiệp vụ:** `testAuditInsertFailureRollsBackBusinessWrite` — `failExecute('/INSERT INTO audit_logs/i', 1, 1205)`; trong tx chèn `roles(code='f1b_audit_<rand>')` → record ném `PDOException` → caller rollback ⇒ không có role đó, không có audit. tearDown xoá role theo code để phòng trường hợp lỡ commit.
  - **Cô lập giữa connection:** `testUncommittedAuditIsInvisibleToOtherConnection` — B (READ COMMITTED) thấy 0 trước khi A commit, thấy 1 sau khi A commit.
  - **Không lưu secret thô:** `testSentinelSecretsNeverStoredRaw` — sentinel ở `password`, `meta.token`, `meta.signature`; nối mọi cột của dòng ⇒ không chứa sentinel.
  - **Guest:** `testGuestActorStoresNullUserId`.
- [ ] **Step 4:** chạy, xác nhận đỏ đúng lý do.
- [ ] **Step 5 (green):** viết 3 class Audit + `AppContext::requestId()`. Docblock `AuditLogger` có dòng `shortcut: chưa có consumer production và allowlist do caller truyền, consumer đầu tiên (M2/M5c) thêm allowlist của mình`.
- [ ] **Step 6:** chạy 3 test S3 + `Wave4Test` ⇒ xanh.

### S4: Đóng batch — docs + verification + bàn giao

**Files:**
- Modify:
  - `docs/database-design.md`, dòng `audit_logs`: `actor_kind staff` = back-office gồm admin/staff, không phục dựng được role tại thời điểm hành động; `request_id` sinh phía server; IP cắt /24 và /48; redaction allowlist + denylist.
  - `TASKS.md`: 13.2 ⬜ → 🟡.
  - `HANDOFF.md`: snapshot + bằng chứng + lệch roadmap D4 + `shortcut:` D5/D10.
- Không sửa: roadmap, `docs/requirements.md`, `docs/integration-plan.md`, JS/CSS, path ngoài manifest.

- [ ] **Step 1:** chạy V1–V7 (cần duyệt), dán output thật vào HANDOFF.
- [ ] **Step 2:** cập nhật `docs/database-design.md`, TASKS, HANDOFF.
- [ ] **Step 3:** G2 đạt rồi mới bàn giao Codex review read-only, kèm: danh sách path, output G1/G2, lệnh + exit code, phần chưa kiểm, R1.

---

## Migration

**Không có migration.** Schema `roles`, `user_roles`, `audit_logs` đủ cho F1b với D3 (r2). Mọi phương án phân biệt role tại thời điểm hành động (D3 a/b) cần migration riêng, được thiết kế và duyệt ở batch có nhu cầu (M7d), không làm trong F1b.

---

## Manifest path (r2)

| Loại | Path | C1 | C2 |
|---|---|---|---|
| Production (mới, 5) | `config/permissions.php`, `app/Core/Permissions.php`, `app/Services/Audit/AuditActor.php`, `app/Services/Audit/AuditRedactor.php`, `app/Services/Audit/AuditLogger.php` | ✓ | |
| Production (sửa, 5) | `config/app.php`, `app/Core/AppContext.php`, `app/Middleware/RoleMiddleware.php`, `app/Models/User.php`, `routes/web.php` | ✓ | |
| Test (mới, 7) | `tests/Support/RoleGuardFailingPdo.php`, `tests/Unit/Core/PermissionsTest.php`, `tests/Integration/Auth/PermissionMatrixTest.php`, `tests/Integration/Auth/StaffRouteGuardTest.php`, `tests/Unit/Services/Audit/AuditActorTest.php`, `tests/Unit/Services/Audit/AuditRedactorTest.php`, `tests/Integration/Audit/AuditLoggerTest.php` | ✓ | |
| Test (sửa, 3) | `tests/Integration/Admin/AdminRouteGuardTest.php`, `tests/Integration/Auth/UserModelIntegrationTest.php`, `tests/Integration/Admin/AdminShowtimePageTest.php` (r3) | ✓ | |
| Docs schema (sửa, 1) | `docs/database-design.md` | ✓ | |
| Plan (mới, 1) | `docs/plans/2026-11-05-f1b-rbac-audit.md` | ✓ | |
| Docs đóng task (sửa, 2) | `TASKS.md`, `HANDOFF.md` | | ✓ |

**Tổng:**
- 20 path code/test, đều là PHP.
- C1 = **22** path: A ×13 (5 production mới + 7 test mới + plan), M ×9 (5 production sửa + 3 test sửa + `database-design.md`).
- C2 = 2 path.
- A18 và `.claude/settings.local.json` **không chạm, không stage**.

Phát sinh path ngoài manifest (ví dụ phải sửa `AuthFixtureTrait`, `UserModelTest`) ⇒ dừng, báo, xin cập nhật manifest trước khi sửa.

---

## Git preflight / postflight / commit gate (r2)

Cùng cơ chế F1a r3:
- G1, G2 và phần kiểm của G3 chỉ dùng lệnh Git **chỉ đọc**. Mutation duy nhất là `git add` + `git commit` trong G3, chỉ chạy khi người dùng duyệt trong lượt đó.
- Output lưu ở scratchpad phiên: `f1b-g1-status.txt`, `f1b-g1-a18.sha`, `f1b-g2-status.txt`, `f1b-g2-a18.sha`, `f1b-R1.txt`, `f1b-R2.txt`.
- So sánh bằng `sort` + `diff` (exit 0 = khớp).
- **Fail-closed:** lệch ⇒ dừng, không `reset`/`restore`/unstage/xoá, báo kèm output.

**A18:** đúng 18 path (2 ` M` + 16 `??`), danh sách y hệt plan F1a mục "A18". Chỉ những path này được `git hash-object`, gọi theo danh sách, không glob.

**SL — `.claude/settings.local.json`** (không đọc, không hash, không mở):
- `git status --porcelain=v1 --ignored -- .claude/settings.local.json` ⇒ đúng một dòng `!! .claude/settings.local.json` (đo lúc tạo branch 05/11/2026). `SL_CODE` ghi ở G1 và phải giữ nguyên ở mọi lần kiểm sau.
- `git ls-files -- .claude/settings.local.json` ⇒ rỗng.
- `q = 1` nếu `SL_CODE = ??`, `q = 0` nếu `!!`. Với `q = 1`, mọi tập status kỳ vọng thêm dòng `?? .claude/settings.local.json`.

**G1 — preflight (trước S1 Step 1):**
1. `git symbolic-ref --short HEAD` = `feature/f1b-rbac-audit`.
2. `git rev-parse HEAD` = `156588f8da88f20ab4978254e72e6fdee76f8079` (`H0`); `git rev-parse main` = `H0`.
3. `git diff --cached --quiet` exit 0.
4. SL đạt ⇒ ghi `SL_CODE`, tính `q`.
5. `git status --porcelain=v1 -uall` = S0 = A18 + `?? docs/plans/2026-11-05-f1b-rbac-audit.md` (+ `SLLINE` nếu `q = 1`), đúng **19+q** dòng.
6. `git hash-object -- <A18>` ⇒ `f1b-g1-a18.sha`.

**G2 — postflight (S4 Step 3):**
1. Branch = `feature/f1b-rbac-audit`; `HEAD` = `H0`; `git diff --cached --quiet` exit 0.
2. `git status --porcelain=v1 -uall` = S0 ∪ E, đúng **42+q** dòng. E gồm **23** dòng:
   - ` M` ×11: `config/app.php`, `app/Core/AppContext.php`, `app/Middleware/RoleMiddleware.php`, `app/Models/User.php`, `routes/web.php`, `tests/Integration/Admin/AdminRouteGuardTest.php`, `tests/Integration/Admin/AdminShowtimePageTest.php`, `tests/Integration/Auth/UserModelIntegrationTest.php`, `docs/database-design.md`, `TASKS.md`, `HANDOFF.md`.
   - `??` ×12: 5 production mới + 7 test mới (đúng path bảng manifest, gồm `tests/Support/RoleGuardFailingPdo.php`).
3. `git hash-object -- <A18>` = `f1b-g1-a18.sha`.
4. SL đạt, `SL_CODE` = G1.
5. `git diff --check` exit 0; `git hash-object -- <22 path C1>` ⇒ **R1** (snapshot Codex review).

**G3 — commit gate (sau Codex APPROVED + người dùng duyệt; C1 rồi C2):**
- `M1` = 22 path (A ×13, M ×9), `R1` từ G2.5.
- `M2` = `TASKS.md`, `HANDOFF.md` (M ×2). `R2` = hash sau khi ghi 13.2 ✅ + hash C1, đã được duyệt.

Với mỗi `k`:
1. **Ghim:**
   - Branch đúng; `HEAD` = `P_k` (`P_1 = H0`, `P_2 = C1`); index rỗng.
   - `git hash-object -- <Mk>` = `Rk`; SL đạt.
   - Status `-uall`: k=1 ⇒ đúng tập G2.2 (**42+q**); k=2 ⇒ A18 + ` M TASKS.md` + ` M HANDOFF.md` (**20+q**).
2. **Stage đúng path:** `git add -- <Mk>` (liệt kê từng path; không `-A`, `.`, glob).
3. **Kiểm staged:**
   - `git diff --cached --name-status | sort` = `Mk`.
   - `git ls-files -s -- <Mk>`: mode `100644`, blob = `Rk`.
   - `git diff --cached --check` exit 0.
   - Lệch ⇒ dừng, không tự unstage.
4. **Commit:** `git commit -F <message file trong scratchpad>` (không `-a`/`--amend`/`--no-verify`).
5. **Hậu kiểm:**
   - Một parent = `P_k`.
   - `git diff-tree --no-commit-id --name-status -r HEAD | sort` = `Mk`.
   - `git ls-tree HEAD -- <Mk>`: blob = `Rk`.
   - Index rỗng.
   - Status sau C1 = **20+q** dòng, sau C2 = **18+q** dòng.
   - Hash A18 = G1; SL đạt.
   - Ghi `C1`/`C2`.

---

## Verification manifest (r2; mỗi mục cần duyệt trong lượt chạy)

- Project verify: `cbcancelapiverify20261030a` (theo HANDOFF).
- UUID kỳ vọng: `ac980b57-d44b-11f1-bed6-eea7761b6d84`, lấy từ hồ sơ HANDOFF.
- Prefix: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app`.
- Script verify: `f1b-verify.sh` trong scratchpad, in `VERIFY PASS/FAIL`; SHA-256 của script ghi vào HANDOFF.

| # | Lệnh | Đạt khi |
|---|---|---|
| G1 | Git preflight (host, chỉ đọc) | đủ 6 điều kiện G1 |
| V1 | `docker compose ls`; `… ps`; `printenv CINEMA_VERIFY_STACK CINEMA_APP_ENV CINEMA_DB_NAME` | `1` / `test` / `cinema_booking_test`; stack `running`. Nếu `Exited` ⇒ hỏi trước khi `start`, không recreate. |
| V2 | `php bin/migrate.php status` | 8 applied, cuối `2026_11_04_008_idempotency_lease_token`. F1b không chạy `up`/`down`. |
| V3 | `php -l` **20** file PHP trong manifest | `No syntax errors detected` × 20 |
| V4 | SHA-256 host = container cho **20** path PHP | khớp 20/20 |
| V5 | `vendor/bin/phpunit --display-skipped --display-warnings --display-deprecations --display-incomplete <file>`, **mỗi file một process** (danh sách file ngay dưới bảng) | mỗi file `OK (N tests, M assertions)`, exit 0, 0 skipped/warning/risky/deprecation |
| V6 | `vendor/bin/phpunit --testsuite unit` | `OK`, exit 0 |
| V7 | `PermissionMatrixTest` + `StaffRouteGuardTest` lặp 2 lần | 2/2 `OK`, cùng số test/assertion |
| G2 | Git postflight (host, chỉ đọc) | đủ 5 điều kiện G2 |

File chạy ở V5:
- **Mới/sửa:** `PermissionsTest`, `PermissionMatrixTest`, `StaffRouteGuardTest`, `AuditActorTest`, `AuditRedactorTest`, `AuditLoggerTest`, `AdminRouteGuardTest`, `AdminShowtimePageTest` (r3), `UserModelIntegrationTest`.
- **Regression:**
  - 19 file `*Test.php` còn lại trong `tests/Integration/Admin/` (thư mục có 21 file, trừ `AdminRouteGuardTest` và `AdminShowtimePageTest`);
  - `Wave4Test`, `HoldApiTest`, `HoldIdempotencyApiTest`, `AuthControllerIntegrationTest`, `HomeControllerIntegrationTest`, `ShowtimeSeatsIntegrationTest`, `SessionManagerIntegrationTest`, `CsrfServiceIntegrationTest`, `RouterBeforeHookTest`, `RouterTest`.

`tests/Support/RoleGuardFailingPdo.php` không có test riêng. Nó được kiểm gián tiếp qua V3/V4 và các ca 503 của `AdminRouteGuardTest`/`StaffRouteGuardTest`, mỗi ca assert `triggerCount ≥ 1`.

**Chưa kiểm sau batch (ghi vào bàn giao):**
- Header `Allow` ở tầng HTTP thật: trong PHPUnit CLI, `header()` không ghi được. Test chỉ chứng minh `http_response_code() === 405` và đúng danh sách method của Router; header thật do code Router hiện có ghi, không đổi.
- Full suite integration toàn repo (F1d).
- Trình duyệt thật.
- `AuditLogger` dưới consumer thật (M2+).
- DB-level append-only.
- Log hygiene `error_log` (F1c).

---

## Ngoài phạm vi

- Route/trang staff thật (`POST /api/staff/checkins`, `/staff/checkin`) — M5c.
- Gắn audit vào thao tác admin catalog hiện có (D5). Audit viewer + Model `AuditLog` — M7d.
- Snapshot role tại thời điểm hành động; mọi migration liên quan `audit_logs` (D3).
- UI/API quản lý role; lịch sử `user_roles`.
- Trigger/REVOKE chặn UPDATE/DELETE `audit_logs`; retention audit.
- Header `X-Request-Id`; correlation id cho log ứng dụng.
- Xoá `AuthService::requireRoleByCode` (D10); đóng TASKS 7.2 (D11); sửa roadmap theo D4.

## Rủi ro

| Rủi ro | Giảm thiểu |
|---|---|
| Route mới ở M2–M7 quên map ⇒ 403 cho cả admin | Fail-closed, không lộ. `testProtectedRoutesMatchPermissionMapExactly` đỏ ngay. |
| Map lệch method so với Router ⇒ sai method ra 403 thay vì 405, hoặc method mới bị chặn | Cùng test trên so tập method từng path với Router. |
| Map nhầm permission (route refund map `bookings.view`) | Coverage test chỉ bắt thiếu/lệch, không bắt nhầm. Mỗi batch consumer phải có test permission cho route của mình (ghi vào HANDOFF làm quy ước). |
| User có quyền với một method thấy danh sách method của path (405 + `Allow`) | Chấp nhận: chỉ người có ít nhất một permission trên path mới thấy. Người khác nhận 403. |
| **Không phục dựng được role của actor tại thời điểm hành động** khi role đổi sau đó (`user_roles` không lưu lịch sử; `actor_kind='staff'` gộp admin/staff) | Chấp nhận ở F1b (chưa có consumer). Ghi vào `database-design.md`. M7d quyết định snapshot (D3 a/b) trước khi làm viewer. |
| Lỗi audit làm hỏng thao tác nghiệp vụ (fail-closed) | Chủ đích. Validation trước SQL; INSERT đơn giản; FK `SET NULL`. |
| Shared lock FK trên `users` khi INSERT audit có thể góp phần deadlock nếu cùng tx cập nhật dòng user đó | Docblock hướng dẫn thứ tự gọi; batch có tx đụng `users` xem lại. |
| Denylist theo chuỗi con có thể che nhầm trường vô hại | Che nhầm an toàn hơn lộ; tập denylist liệt kê trong test. |
| `config/permissions.php` sai ⇒ `AppContext` ném khi boot ⇒ 500 toàn site | `PermissionsTest` dùng chính config thật; V5/V6 chạy trước commit. |
| Stack verify không còn chạy | V1 kiểm; `Exited` ⇒ hỏi trước khi `start`. |

## Rollback

- **Chưa commit:** người dùng tự quyết `git restore -- <9 path M của C1>` và xoá 13 file mới (agent không tự chạy Git mutation). A18 và settings.local không bị ảnh hưởng. Không có migration.
- **G3 dừng giữa chừng:** agent không tự unstage. Người dùng quyết `git restore --staged -- <Mk>`, rồi chạy lại G3 từ bước 1.
- **Sau C1/C2:** `git revert` (C2 trước C1), cần duyệt.
- **Dữ liệu test:**
  - user/session/user_roles dọn qua `AuthFixtureTrait` theo id;
  - role `f1b_*` và dòng `audit_logs` được track id, xoá ở tearDown;
  - baseline row-count so trước/sau.

## Commit (sau Codex APPROVED + người dùng duyệt)

- **C1 — code** (22 path):
  ```
  feat(rbac): route permissions for admin/staff areas and transactional AuditLogger

  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  ```
- **C2 — docs đóng task:** `TASKS.md` (13.2 ✅ + hash C1), `HANDOFF.md`. Message `docs: close Task 13.2 RBAC staff + audit (F1b)` + dòng Co-Authored-By.
- Không push. Không merge vào `main` trong batch này.

## Self-review (r2)

- **Spec coverage:**
  - Permissions + config 8 + 2 permission (S1).
  - Guard `/api/staff/*`, `/staff/*` + permission theo route (S2).
  - `AuditLogger` trong tx caller + redaction allowlist (S3).
  - Test roadmap: `testCustomerCannotCallStaffApi`, `testStaffCannotCallAdminApi`, `testAdminRouteWithoutPermissionIs403` (S2); `AuditLoggerTest` redact + rollback (S3).
- **Finding r1 → r2:**
  - 1 → `RoleGuardFailingPdo` (S2 Step 1, manifest, V3/V4, G2/G3).
  - 2 → `methodsForPath`, "Thứ tự kiểm tra (r2)", D1/D6, coverage test so method, 5 test 405/403/csrf (S2).
  - 3 → D3, bảng Rủi ro, mục Migration, S4 docs.
  - 4 → S3 Step 1 chốt unit `AuditActorTest`.
- **Rà số liệu:**

  | Hạng mục | Con số |
  |---|---|
  | Production | 5 mới + 5 sửa = 10 |
  | Test | 7 mới + 3 sửa = 10 (r3) |
  | PHP | 20 (V3, V4) |
  | C1 | 20 + `database-design.md` + plan = 22 (A13/M9) |
  | C2 | 2 |
  | G2 E | ` M` 11 (5 prod + 3 test + db-design + TASKS + HANDOFF) + `??` 12 = 23 |
  | G2 tổng | 19 + 23 = 42+q |
  | Sau C1 | A18 + TASKS + HANDOFF = 20+q |
  | Sau C2 | 18+q |
  | Rollback | xoá 13 file mới = 5 prod + 7 test + plan; restore 9 M |

- **D1–D11:** D1, D3, D6 viết lại ở r2. D2, D4, D5, D7–D11 giữ nguyên, đã đối chiếu không mâu thuẫn với nhánh 405 và seam mới.
- **Điểm còn mở:** D1–D11 chờ duyệt.
