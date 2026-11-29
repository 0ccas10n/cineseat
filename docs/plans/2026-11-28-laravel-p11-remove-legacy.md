# P11 — Gỡ code cũ và nghiệm thu chuyển đổi sang Laravel: Implementation Plan

> **Trạng thái: ĐÃ DUYỆT (28/11/2026)** — người dùng duyệt Q-P11-1…8 theo cột "Đề xuất" và bảng quyền một lần. Soạn tại `main` = `d4e105e`.
> **Cho agent thực thi:** `AGENTS.md` mục 6.2, `HANDOFF.md` "Cách làm từ P5", skill `tdd`, `run-tests`, `verification-before-completion`, `receiving-code-review`. Steps dùng checkbox.

**Goal:** Ứng dụng không còn `App\Core`, `App\Legacy`, bridge, Router cũ và công cụ `bin/*`; hành vi HTTP giữ như `d4e105e`.

**Architecture:** Ghim hành vi URL không khớp bằng test trên code cũ → chuyển test khỏi Router cũ → thay bridge bằng controller fallback Laravel → xóa code cũ (class test còn cần thì chuyển vào `tests/Support`) → xóa công cụ migrate/seed cũ → tài liệu và nghiệm thu.

**Tech Stack:** Laravel 13.43.0, PHPUnit trong stack verify, jsdom trên host. Không thêm dependency, không đổi schema.

**Spec:** roadmap `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` mục "P11" và "Global Constraints"; `TASKS.md` 14.11.

## Đã xác minh trong source (`SOURCE_INSPECTION`, tại `d4e105e`)

| # | Nội dung |
|---|---|
| V1 | `routes/legacy.php` (340 dòng) không còn route nghiệp vụ ngoài `/health`. Việc còn lại của nó: 404/405 (JSON cho API, HTML cho trang, `no-store` cho `/account/*`), chạy guard trước 404/405 ở `/admin`, `/staff`, `/api/holds*`, `/api/bookings*`, `/account/*`, 503 riêng ở đường thanh toán, bảng `$movedRoutes` để dựng `Allow` |
| V2 | `LegacyBridge` còn được gọi bởi `AdminExactPath`, `LegacyHead`, `LegacyTrailingSlash`, `RequireFakeGateway`, `VisitorApiGate` (`HEAD`), `PaymentController::status`, `ValidateVisitorSession` (so class), `bootstrap/app.php`, `public/index.php` (hằng `UNAVAILABLE_HTML`), `routes/bridge.php` |
| V3 | Code sống nằm trong `App\Core`: `ExceptionSummary` (14 file ngoài code cũ), `Permissions` (`AdminGate`, `AuthServiceProvider`). `Database` chỉ còn bridge và một binding ở `AppServiceProvider` |
| V4 | Roadmap không liệt kê nhưng phụ thuộc `App\Core`: `app/Controllers/{HealthController,GuardFailurePage}`, `app/Middleware/RoleMiddleware`, `app/Views/**`, `app/Legacy/LegacyCsrf` và 4 model |
| V5 | `/login`, `/register`, `/logout` không có trong Router cũ: method lạ trả **404**, không phải 405 |
| V6 | Hơn 60 file test dùng `App\Core`/`App\Legacy`; khoảng 40 file dùng trait `LegacyHttpDispatch` (nhận `App\Core\Request`, trả `App\Core\Response`). Khoảng 10 file dựng `Router` cũ hoặc `RoleMiddleware` trực tiếp |
| V7 | `bin/migrate.php`, `bin/seed.php`, `bin/lib` còn được `scripts/verify_run.sh` và test dùng: `Unit/Bin/MigrateGuardTest` (60), `Integration/Seed/*` (5 file), `Destructive/{Baseline,FreshDatabase,Seeder}Test`, `Integration/Database/Wave1Test` (một ca) |
| V8 | `Integration/Database/{Wave3,Wave4}Test` và `Seed/*` nạp `database/seeds/dev/seed_runner.php` |
| V9 | `cinema:baseline-mark` đọc checksum của `database/migrations/*.up.sql` (`LegacyBaseline`); `mysql-schema.sql` chứa sẵn `schema_migrations` và `migrations`. `default-mysql-client` trong image vẫn cần cho `artisan migrate` nạp dump |
| V10 | Script chỉ phục vụ code bị xóa: `scripts/{health_fail_check,serve_health_fail,verify_phase2}.php`. `tests/Support/smoke_b{3,4}_*.sh` còn luồng cũ (follow-up P4) |

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Phương án khác / hệ quả |
|---|---|---|---|
| Q-P11-1 | URL không khớp, sai method, `HEAD`, `/` cuối, path mã hóa | **Giữ y hành vi hiện tại** bằng controller fallback Laravel; test đặc tả viết trước trên code cũ. `Allow` dựng từ bảng khai báo, có test so với route của Laravel | Nhận mặc định Laravel: ít code hơn khoảng 1 ngày công, đổi 404/405/guard, phải sửa nhiều assertion |
| Q-P11-2 | Test đang dùng class cũ | Chuyển `Request`, `Response`, `Database` thành helper test `tests/Support/{TestRequest,TestResponse,TestDatabase}`, trait đổi tên `DispatchesHttp`; thân test và assertion giữ nguyên | Viết lại theo `$this->call()`: khoảng 45 file, thêm 4–6 ngày công, rủi ro mất assertion |
| Q-P11-3 | Công cụ migrate cũ | Xóa `bin/{migrate,seed}.php`, `bin/lib`. **Giữ** file `.up/.down.sql`, bảng `schema_migrations`, `cinema:baseline-mark`, `AppendLegacyMigrationRows` | (a) Xóa cả `.sql` và baseline-mark: DB cũ chưa đánh dấu hết đường nâng cấp. (b) Giữ `bin/`: lệch roadmap |
| Q-P11-4 | Test và fixture của công cụ cũ | Chuyển `seed_runner.php` vào `tests/Support/` (Wave3/4 còn cần). Xóa `MigrateGuardTest`, `Integration/Seed/*`, ca "dump bằng schema legacy", "seed Laravel bằng seed legacy", "up→down→up", "chặn legacy down". Ca baseline-mark dựng DB cũ bằng cách nạp dump rồi bỏ 7 bảng framework. Wave1: ca `up` lặp đổi sang `artisan migrate` không làm gì | Giữ `Wave2SeedTest`, `Wave3SeedTest` (23 ca kiểm fixture chỉ test dùng) |
| Q-P11-5 | File thừa | Xóa 3 script ở V10, `tests/Support/smoke_b{3,4,5}_*.sh` (và `smoke_hash.php` nếu không còn ai gọi). Xóa file rỗng ``fail()`` + backtick ở gốc repo | Giữ lại, ghi follow-up |
| Q-P11-6 | Giới hạn từ P10 (`pcntl`, `config:cache`/`optimize`, `CINEMA_APP_KEYS` cho `scheduler` verify) | **Không làm trong P11**, ghi vào giới hạn. `optimize` trên disposable vẫn ghi cache vào thư mục bind mount dùng chung với dev | Làm thêm: đổi Dockerfile/compose, build lại image, duyệt riêng |
| Q-P11-7 | Kích thước task | **Được vượt 10 file** ở T3, T7 (thay namespace cơ học bằng script một lần trong scratchpad, đối chiếu `git diff`) và T2, T6, T8 (khoảng 11–25 file, phải đổi cùng lúc) | Chia nhỏ hơn: có commit đỏ trung gian hoặc hai đường chạy song song |
| Q-P11-8 | Review và full suite | Một phiên, nhánh `feature/laravel-p11-remove-legacy`. Codex: bất biến đầu phase, **chặn T5, T6, T8**, toàn nhánh. Unit + feature + integration ngay sau T6 (khoảng 70 phút, vì đụng guard dùng chung) và đủ 5 suite cuối phase | Chỉ full suite cuối phase: tiết kiệm khoảng 70 phút, lỗi phát hiện muộn |

## Quyền xin duyệt một lần (cả phase P11)

Chỉ hiệu lực cho phiên này.

| Nhóm | Được tự chạy | Vẫn hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p11-remove-legacy main`; `git add <path>`; `git rm`/`git mv` đúng file nêu trong plan; commit plan, mỗi task **trước** review, sửa finding, docs | push, merge, reset/restore/stash/clean/rebase, xóa nhánh |
| File | Sửa, tạo, xóa file trong phạm vi plan; script thay namespace trong scratchpad; chép công cụ `storage/logs/p10-tools` sang `p11-tools`; xóa file rỗng ``fail()`` + backtick (Q-P11-5) và file rỗng mới do lượt Codex của phiên này tạo | File untracked có sẵn khác; `.env`; compose; Dockerfile |
| Docker verify `cbcancelapiverify20261030a` | `ps`; `start`, `--profile mail start`; `exec -T app` cho PHPUnit, `php -l`, `artisan list`/`route:list`, `composer dump-autoload`, `sh scripts/verify_run.sh --filter …` (chạy `artisan migrate` + `db:seed` trên `cinema_booking_test`); thử đột biến trên bản sao trong `/tmp` container rồi xóa | `up`/recreate, `down`, `down -v` |
| Docker disposable `cbp11disposable<ngày>` | Tạo từ `compose.verify.yaml`, migrate/seed, destructive, chạy `verify_run.sh` trên DB mới, `down -v` **chính project đó**; UUID khác `ac980b57-…` | Project/volume khác |
| Docker dev `cinema_booking` | `ps`, `logs`; `exec -T app composer dump-autoload`, `artisan route:list`; `restart worker`; smoke `curl`/trình duyệt `localhost:8080`, Mailpit `8025` | `up`, `down`, `down -v`, `stop db`, migrate có ghi |
| DB | Chỉ đọc trên verify/dev, trừ: verify xóa theo id/key hàng thừa do test của phiên; dev smoke tạo admin, staff, khách thử, 1 phim, 1 phòng, 1 suất publish, hold, đơn, attempt fake, vé, check-in, rồi xóa đúng các id (kèm hàng phụ thuộc, phiên, cache, `audit_logs`, thư Mailpit của smoke); gán role cho user thử; ghi danh sách vào HANDOFF. Giữ suất thử id 5 | Mọi ghi khác |
| Codex | `codex exec -s read-only -c service_tier=default --disable fast_mode --disable ultrafast_mode -C <repo> -o <file> "<prompt>" < /dev/null` (account hai: `CODEX_HOME=$HOME/.codex-acc2`); kiểm `service_tier` trong file phiên; nội dung repo gửi tới OpenAI, prompt cấm đọc `.env`, cấm tạo file | Quyền ghi, `--dangerously-*`, mở file đăng nhập |
| Khác | jsdom trên host; `graphify update .`; ghi plan, `TASKS.md`, `HANDOFF.md`, roadmap, `README.md`, `AGENTS.md` mục 2, `THIRD-PARTY-NOTICES.md` | Dependency, skill, hook, MCP mới |

## Global Constraints

- Hành vi bảo mật giữ nguyên: `zend.exception_ignore_args=1`; guard `CINEMA_APP_KEYS`/`APP_KEY` ⇒ 503 trước khi boot; `/api/*` 404/405 là JSON `{"ok":false,"error":"not_found"|"method_not_allowed"}` + `Cache-Control: no-store`, 405 kèm `Allow` (GET trước POST); route cổng giả không phục vụ khi production hoặc `fake` tắt; log chỉ qua `ExceptionSummary`.
- Thứ tự guard cũ: đăng nhập → quyền → CSRF (admin/staff); phiên → CSRF (holds/bookings, 401 `no_session`, 403 `invalid_csrf`). `GET`/`HEAD` không tạo visitor.
- Không đổi schema, không thêm dependency, không sửa file sản phẩm để thử test đỏ.
- Cổng D8 trước mọi lượt PHPUnit; không chạy hai suite cùng lúc; không sửa file repo khi suite đang chạy; số dòng 37 bảng trước bằng sau.
- Không đụng file untracked có sẵn (trừ file ``fail()`` nếu duyệt Q-P11-5).
- Sửa file bằng Edit/Write hoặc script file, không heredoc phức tạp.

## Review Focus

1. **Lọt guard ở URL không khớp:** `/admin/x`, `/api/staff/x`, sai method: guest/khách không được thấy `Allow` hoặc 405 trước khi qua đăng nhập và quyền (T1, T5, T6).
2. **CSRF mất ở fallback:** `PUT /api/holds`, `DELETE /api/admin/movies` thiếu token vẫn 403, kể cả `Sec-Fetch-Site: same-origin` (T1, T6).
3. **Lỗi DB ở URL không khớp:** mỗi vùng vẫn trả 503 đúng dạng cũ, không 500, không lộ message (T1, T6).
4. **`HEAD`/path biến thể tạo ghi:** `HEAD /bookings/view`, `HEAD /api/holds/current?start=1`, `/api/%62ookings/view` không tạo visitor, không chạy controller (T1, T6).
5. **Verify trỏ nhầm DB:** `verify_run.sh` mới vẫn từ chối trước mọi lệnh ghi khi sai cờ, tên DB, user, version hoặc UUID (T8).

## Tasks

Mỗi task: test (RED nếu có hành vi mới; xanh ngay nếu là đặc tả) → code → GREEN nhóm liên quan → commit → review nếu là task chặn.

### - [x] T0 — Precheck
Tạo nhánh, commit plan. Verify: UUID `ac980b57-…`, D8, 37 bảng, `jobs`/`failed_jobs`/`cache_locks` rỗng. Chép công cụ phiên. Codex liệt kê bất biến và ca còn thiếu cho T1, T5, T6, T8; bổ sung vào mục r2.

### - [x] T1 — Đặc tả URL không khớp (trên code cũ, xanh ngay)
**Files:** Create `tests/Feature/Http/UnmatchedRequestContractTest.php` (trong thư mục Feature, dùng trait hiện có).
**Produces:** data provider `{method, path, actor: guest|customer|staff|admin, csrf: none|valid}` → status, `Content-Type`, `Cache-Control`, `Allow`, `Location`, `Referrer-Policy`, body (JSON nguyên văn; HTML gộp khoảng trắng, gồm menu), số hàng `user_sessions` thêm.
- [x] Ma trận: public (`/nope`, `POST /movies`, `OPTIONS /`, `/showtimes/seats/`), `POST|HEAD /health`, `PUT /login` (404), `/api`, `/api/nope`, admin và staff (trang, API; path lạ, sai method, path mã hóa), `/account/*`, `/api/holds*`, `/api/bookings*`, 4 đường thanh toán, route fake khi tắt, các ca `HEAD` ở Review Focus 4.
- [x] Ca lỗi DB cho từng vùng (PDO tiêm lỗi): 503 đúng dạng.
- [x] GREEN trên code cũ; chứng minh đỏ được bằng đột biến trên bản sao (bỏ guard admin) → commit `test(http): pin unmatched request behaviour`.

### - [x] T2 — Test thôi dựng Router cũ (chạy trên code cũ)
**Files:** Modify `tests/Support/LegacyHttpDispatch.php` (thêm tham số `array $config = []` cho `dispatchLegacy`, áp vào app trước kernel), `tests/Feature/{Auth/AuthNavigationTest,Auth/PermissionMatrixTest,Auth/StaffRouteGuardTest,Payment/CsrfCoverageTest,Public/PublicHttpContractTest}.php`, `tests/Integration/{Admin/AdminRouteGuardTest,Admin/AdminShowtimePageTest,Hold/HoldIdempotencyApiTest,Payment/PaymentRoutesTest,Routing/ApiErrorResponseTest}.php`.
- [x] Thay `new Router()` + `require routes/legacy.php` bằng gửi qua kernel; giữ assertion; ca nào không giữ được thì ghi vào mục lệch.
- [x] GREEN các file đã đổi → commit `test: dispatch route tests through the kernel`.

### - [x] T3 — Chuyển hai class còn sống khỏi `App\Core` (cơ học)
**Produces:** `App\Support\ExceptionSummary::of(\Throwable): string`; `App\Services\Auth\Permissions` (chữ ký giữ nguyên).
**Files:** `git mv` hai class và test sang `tests/Unit/{Support/ExceptionSummaryTest,Services/Auth/PermissionsTest}.php`; thay `use`/FQCN ở app, bootstrap, tests, workers.
- [x] GREEN `tests/Unit`, `tests/Feature/{Auth,Admin}` → commit `refactor: move exception summary and permissions out of App\Core`.

### - [x] T4 — `/health` trên Laravel
**Files:** Create `app/Http/Controllers/Public/HealthController.php`, `resources/views/health/index.blade.php`, `tests/Feature/Public/HealthTest.php`; Modify `routes/public.php`, `routes/bridge.php`, `routes/legacy.php` (đưa `/health` vào `$movedRoutes`), `tests/Feature/Auth/AuthControllerIntegrationTest.php`. Delete `app/Controllers/HealthController.php`, `app/Legacy/Models/HealthModel.php`, `app/Views/health/index.php`, `tests/Unit/Controllers/HealthControllerTest.php`, `scripts/{health_fail_check,serve_health_fail}.php`.
**Produces:** `GET /health` ngoài nhóm `web`: 200 HTML có giờ từ `SELECT NOW()`; lỗi bất kỳ ⇒ 503 `health.unavailable` + `Cache-Control` như cũ; `HEAD` vẫn 405 (middleware `LegacyHead`).
- [x] Port 4 ca `HealthControllerTest` và ca health trong `AuthControllerIntegrationTest`; thêm `test_health_creates_no_session_and_no_visitor`.
- [x] RED → code → GREEN → commit `feat(health): serve health check from laravel`.

### - [x] T5 — Gộp guard vùng quản trị (chặn)
**Files:** Create `app/Services/Auth/AreaAccess.php`; Modify `app/Http/Middleware/AdminGate.php`, `tests/Feature/Auth/{PermissionMatrixTest,StaffRouteGuardTest}.php`.
**Produces:** `AreaAccess::authorize(Illuminate\Http\Request $request): ?string` trả `unauthenticated|forbidden|invalid_csrf|service_unavailable|null`; đúng method ⇒ quyền của method; sai method trên path đã map ⇒ cần ít nhất một quyền của path; path chưa map ⇒ `forbidden`; CSRF cho `POST|PUT|PATCH|DELETE`.
- [x] Ca `RoleMiddleware::authorize()` chuyển sang `AreaAccess`; thêm `test_wrong_method_requires_one_permission_of_path` và `test_account_locked_mid_request_is_unauthenticated`.
- [x] RED → code → GREEN `Feature/{Auth,Admin,Ticket,Http}` → commit → Codex.

### - [x] T6 — Fallback Laravel thay bridge (chặn)
**Files:** Create `app/Http/Controllers/UnmatchedController.php`, `app/Http/Routing/AllowedMethods.php`, `app/Http/Responses/UnavailableResponse.php`, `resources/views/errors/{method-not-allowed,method-not-allowed-page}.blade.php`, `routes/fallback.php`. Modify `bootstrap/app.php`, `public/index.php`, `app/Providers/AppServiceProvider.php`, `PaymentController`, `app/Http/Middleware/*` (đổi tên `LegacyHead`→`RejectHead`, `LegacyTrailingSlash`→`RejectTrailingSlash`, `AdminExactPath`→`ExactPath`), `routes/{web,account,staff,admin,booking,payment,public}.php`. Delete `app/Http/LegacyBridge.php`, `routes/{legacy,bridge}.php`, `app/Middleware/RoleMiddleware.php`, `app/Controllers/*`.
**Produces:**
- `UnmatchedController::__invoke(Request): Response` — middleware cũng gọi để từ chối.
- `AllowedMethods::for(string $rawPath): array` — bảng path → method như `$movedRoutes` + `/health`; không gồm route Identity (V5); route fake chỉ có khi được bật.
- `UnavailableResponse::HTML` (nội dung giữ từng byte).
- [x] `ConfigPathTest` bỏ ca file route cũ.
- [x] Test: T1 không đổi assertion; `test_allowed_methods_match_registered_routes` (so `Route::getRoutes()`); `BridgeHttpTest` → `Feature/Laravel/FrontControllerTest` (giữ ca guard khóa, 503, header; bỏ ca `toLegacyRequest`); `LegacyAuthBridgeTest` → `Identity/AuthSessionBehaviourTest`; `front_controller_runner.php` bỏ danh sách class cũ; trait bỏ nhánh `LEGACY_RESPONSE_ATTRIBUTE`.
- [x] RED (test mới) → code → GREEN `Feature`, `Integration/{Routing,Security,Admin,Booking,Hold,Payment}` → commit `refactor(http): replace legacy bridge with laravel fallback` → Codex.
- [x] Sau `APPROVED`: unit, feature, integration đầy đủ (Q-P11-8).

### - [x] T7 — Xóa `App\Core`, `App\Legacy`, `app/Views` (cơ học)
**Files:** `git mv` thành `tests/Support/{TestRequest,TestResponse,TestDatabase}.php`, trait → `tests/Support/DispatchesHttp.php`; thay tham chiếu trong test, worker. Delete `app/Core`, `app/Legacy`, `app/Views`, `scripts/verify_phase2.php` và `tests/Support/smoke_*` theo Q-P11-5, `tests/Unit/Core/{Database,Model,Request,Response,Router,RouterBeforeHook,View}Test.php`, `FakeModel.php`, `tests/Unit/Models/{User,Role}ModelTest.php`, `Integration/Auth/UserModelIntegrationTest.php`, `Feature/Public/BladeParityTest.php`, 2 ca `AppContext` trong `AuditActorTest`. `ConfigPathTest` → `tests/Unit/Config/`. `BookingServiceTest` đọc user bằng truy vấn.
- [x] Thêm `tests/Unit/NoLegacyReferenceTest.php`: không file nào (trừ chính nó) trong `app tests routes bootstrap config public database` chứa `App\Core`, `App\Legacy`, `LegacyBridge`, `routes/legacy`.
- [x] RED → xóa/sửa → `composer dump-autoload` → GREEN `tests/Unit` + các nhóm đổi → commit `refactor: remove legacy core and views`.

### - [x] T8 — Xóa công cụ migrate/seed cũ (chặn)
**Files:** Delete `bin/`. `git mv database/seeds/dev/seed_runner.php tests/Support/Fixtures/`. Modify `scripts/verify_run.sh` (identity bằng PDO thuần đọc `config/cinema/database.php`; sau identity chạy `php artisan migrate --no-interaction` rồi `db:seed --force`; bỏ `bin/*` và `baseline-mark`), `database/seeders/SeedGuard.php` (thông báo trỏ `artisan migrate`), `Destructive/{Baseline,FreshDatabase,Seeder}Test.php`, `Database/{Wave1,Wave2,Wave3,Wave4}Test.php`, `AuthFixtureTrait.php`, `Unit/Database/SeedGuardTest.php`, `Unit/Config/ConfigPathTest.php` (bỏ thư mục `bin`). Delete test theo Q-P11-4.
- [x] Test mới `Feature/Database/VerifyRunScriptTest.php`: sai `CINEMA_VERIFY_STACK`, tên DB, UUID ⇒ exit 2, không in bước migrate.
- [x] RED → sửa → GREEN `Unit/Database`, `Integration/Database`, `Feature/Database` → disposable mới: `verify_run.sh --filter Pricing` trên DB rỗng chạy hết, destructive xanh → commit `refactor(db): remove legacy migrate and seed tools` → Codex.
- DB cũ chưa đánh dấu: chạy `cinema:baseline-mark` rồi `migrate` (ghi README).

### - [x] T9 — Tài liệu
`README.md` (setup `artisan migrate`, `db:seed`, test, vận hành `worker`), `AGENTS.md` mục 1, 2, 5.2a (cây Laravel, bỏ chú thích "đang chuyển"), `THIRD-PARTY-NOTICES.md` (đối chiếu `composer.lock`: Laravel MIT và dependency mới, mục đường dẫn đã đổi), comment `shortcut: … P11` còn sót, `docs/architecture.md` nếu còn mô tả bridge. Commit `docs: describe laravel layout`.

### - [x] T10 — Đóng phase
- [x] Codex review `main..HEAD` → sửa → re-review tới `APPROVED`.
- [x] Full: unit, feature, integration (verify), destructive (disposable), jsdom; dán output thật, bảng chênh lệch ca so baseline P10; gỡ disposable.
- [x] Dev: `composer dump-autoload`, `restart worker`, `scheduler`/`worker` healthy. Smoke: admin tạo + publish suất; guest giữ ghế → checkout → fake pay → thư Mailpit → vé/QR → staff check-in (quét lại báo đã check-in); `/health`, 404/405 mẫu; console trình duyệt.
- [x] Xóa dữ liệu smoke, đối chiếu khóa chính trước/sau.
- [x] `graphify update .`; "Kết quả thực thi", `HANDOFF.md`, `TASKS.md` (14.11 ✅, mở lại 9.5/M3), roadmap. Commit docs. Merge `main`, push: chỉ khi người dùng duyệt riêng.

## Test theo tầng

| Tầng | Khi nào | Baseline P10 (`a5da5e4`) |
|---|---|---|
| Nhóm liên quan | Sau mỗi task | — |
| unit | Sau T6, cuối phase | 502 / 1129 |
| feature (khoảng 27 phút) | Sau T6, cuối phase | 830 / 12162 |
| integration (khoảng 38 phút) | Sau T6, cuối phase | 1564 / 33031 |
| destructive (khoảng 10 phút) | T8, cuối phase | 17 / 2388 |
| jsdom | Cuối phase | 9/9 |

Số ca unit, integration, destructive **sẽ giảm** vì xóa test của code bị xóa (Q-P11-4, T7). Mỗi ca xóa ghi vào bảng ánh xạ kèm lý do hoặc ca thay thế.

## Rủi ro và lệch dự kiến

- Header của response không khớp có thể khác do không còn đi qua SAPI cũ; T1 ghim ở mức kernel, smoke kiểm thêm trên Apache.
- Code cũ đặt status bằng `http_response_code()`; fallback chỉ dùng response của Laravel.
- Sau khi xóa `bin/migrate.php`, không còn đường `down` cho schema 001–009.
- Môi trường khác phải `composer dump-autoload` (hoặc `composer install`) sau khi lấy code.

## Không làm

`pcntl`, `config:cache`/`optimize`, đổi compose/Dockerfile (comment cũ trong Dockerfile giữ nguyên), xóa bảng `auth_rate_limits`/`outbox_messages`, sửa lỗi đếm giờ `checkout.js`, tính năng M3.

## r2 — Bổ sung sau Codex đầu phase (28/11/2026)

Nguồn: `storage/logs/codex-p11-invariants.md` (gitignore; `service_tier` default, chỉ đọc, 5h 5%, tuần 53%). Mục r2 **thắng** phần trên khi khác nhau. T0: verify UUID `ac980b57-…`, D8, 37 bảng khớp cuối P10, `jobs`/`failed_jobs`/`cache_locks` rỗng; dev `app`, `db`, `scheduler`, `worker`, `mailpit` đang chạy.

**Sửa nội dung plan**
- Review Focus 2: CSRF của vùng giữ ghế/đặt vé chỉ áp dụng cho `POST` (`PUT /api/holds` thiếu token vẫn **405**); CSRF mọi method ghi chỉ áp dụng ở admin/staff, sau đăng nhập và quyền.
- Global Constraints: "`GET`/`HEAD` không tạo visitor" chỉ áp cho request không có controller nhận; `GET /bookings/view` và `GET /api/holds/current?start=1` vẫn tạo visitor.

**T5**
- Route khớp: `HEAD` xét quyền như `GET`. Path không khớp: dùng method thô, method chưa map thì cần một quyền bất kỳ của path. `AreaAccess` nhận method do caller truyền.
- Giữ thứ tự: lỗi storage đã hoãn → đọc lại user và kiểm `active` → quyền → CSRF. Token: body (chỉ `POST` dạng form, kể cả rỗng) thắng header; không đọc query/JSON.

**T4, T6**
- `/health`: biến thể path (`/health/`, `/%68ealth`) và `HEAD` vẫn nằm ngoài phiên, 404/405 menu khách.
- Giữ catch-all theo method (kể cả `/` riêng) để framework không tự trả `OPTIONS 200`; giữ nhóm middleware của từng route (cookie đã ghim ở T1).
- `ValidateVisitorSession` hoãn lỗi storage theo class controller fallback đã **match**, không theo việc request được middleware chuyển sang fallback.
- Trang 403 của method ghi hiện menu khách; trang 404/405 giữ layout theo method.

**T8**
- Probe danh tính dùng kết nối ghi của Laravel (đích thật của `artisan`), sau `LaravelOverrideProbe`; exit 2 khi từ chối, 3 khi lỗi kết nối/truy vấn.
- Test thêm: sai env, user/version, lỗi kết nối, override; chứng minh chưa gọi migrate/seed.
- `verify_run.sh` và destructive chạy trên **hai** disposable (destructive đòi DB rỗng).
- README tách DB rỗng, DB cũ đủ 001–009 (`baseline-mark`), DB thiếu hoặc lệch checksum (dừng, nâng cấp bằng bản trước P11).

## Kết quả thực thi (29/11/2026)

Nhánh `feature/laravel-p11-remove-legacy` từ `main` = `d4e105e`. Code sản phẩm và test đến `f1a3122`; các commit sau chỉ là tài liệu. Nhánh đã fast-forward vào `main` theo yêu cầu người dùng ngày 29/11, chưa push.

### Commit

| Task | Commit |
|---|---|
| T0 | `eccd2ab` |
| T1 | `af93c94`, `de0684c` |
| T2 | `f5a57b9` |
| T3 | `9714f51` |
| T4 | `f82ae37`, `ccf148c` |
| T5 | `be261e3`, `19d8665`, `59b1c35` |
| T6 | `08ed5c4`, `e5f1bf9`, `5cc8cdb` |
| T7 | `62e6265` |
| T8 | `6d54ad2`, `a18b6c0`, `8bdb9bc`, `f1a3122` |
| T9 | `2cf0d54` |
| T10 (sửa review, README) | `086262b`, `2f13aab`, `9259492`, `6ec8414`, rồi commit ghi kết quả |

`git diff --shortstat main..6ec8414`: 219 file, +3363, −10016.

### Review (Codex CLI, chỉ đọc, `service_tier` default)

- T5, T6: `CHANGES_REQUIRED` rồi `APPROVED` sau khi sửa. Finding chặn: guard URL không khớp thiếu bước kiểm lại visitor (T5); method lạ như `PROPFIND` nhận 405 kèm `Allow` của framework trước guard (T6, tái hiện 18/18).
- T8: `APPROVED` ở lượt thứ ba (kiểm đích của `mysql` client, test shim, dọn thư mục shim).
- Toàn nhánh: `APPROVED` ở lượt thứ tư tại `9259492` (ba lượt trước đòi sửa README phần nâng database cũ và test). Hai góp ý mức "nên" sửa ở `6ec8414`; commit này và commit ghi kết quả **không** qua Codex.

### Test (output thật)

| Nhóm | P10 (`a5da5e4`) | P11 | Chạy tại | Chênh ca |
|---|---|---|---|---|
| unit | 502 / 1129 | `OK (380 tests, 835 assertions)` | `9259492` | −122 |
| feature | 830 / 12162 | `OK (998 tests, 15086 assertions)` | `9259492` | +168 |
| integration | 1564 / 33031 | `OK (1516 tests, 31906 assertions)` | `9259492` | −48 |
| destructive (disposable mới) | 17 / 2388 | `OK (17 tests, 1538 assertions)` | `6ec8414` | 0 |
| jsdom | 9/9 | 9/9 (180, 93, 16, 23, 115, 24, 34, 5, 6 kiểm tra) | `6ec8414` | 0 |

- `verify_run.sh --filter Pricing` trên disposable rỗng mới: `OK (39 tests, 735 assertions)` (`6ec8414`).
- Số dòng 37 bảng DB test sau full suite khớp T0. Hai disposable (`cbp11disposable20261129a`, `b`) đã `down -v`.
- `App\Core`, `App\Legacy`, `LegacyBridge`, `routes/legacy` chỉ còn xuất hiện trong `tests/Unit/NoLegacyReferenceTest.php`; không còn `bin/`, `app/Core`, `app/Legacy`, `routes/legacy.php`.

### Ánh xạ test bị bỏ (theo phương thức; số ca còn tính data provider)

| Bỏ | Lý do | Thay thế |
|---|---|---|
| `Unit/Core/{Database,Model,Request,Response,Router,RouterBeforeHook,View}Test` (43 phương thức) | Class đã xóa | Hành vi HTTP: `UnmatchedRequestContractTest`, `AllowedMethodsTest`, `UnknownMethodTest`, `FrontControllerTest`, test hợp đồng của từng route; phần còn lại là của Laravel |
| `Unit/Models/{Role,User}ModelTest`, `Integration/Auth/UserModelIntegrationTest` (21) | Model PDO đã xóa | Đăng nhập, đăng ký, role do `Feature/{Identity,Auth}` và `Integration/Auth` phủ |
| `Unit/Bin/MigrateGuardTest` (60) | `bin/` đã xóa | `Unit/Database/{MigrationGuard,SeedGuard,LegacyBaseline}Test`, `VerifyTargetTest`, `VerifyRunScriptTest` |
| `Unit/Controllers/HealthControllerTest` (4), 1 ca health trong `AuthControllerIntegrationTest` | Controller cũ đã xóa | `Feature/Public/HealthTest` (7) |
| `Integration/Seed/{SeedCliGuard,Wave1Seed,Wave2Seed,Wave3Seed}Test` (43) | `bin/seed` và seed cũ đã xóa | Một phần: `Destructive/SeederTest` thêm 4 ca (từ chối DB cấm, rollback khi lỗi, seed đầu không tạo tài khoản, seed lại giữ trạng thái phim) và `SeedGuardTest`. **Giảm phủ:** không còn kiểm từng giá trị seed như ba class Wave*Seed |
| `Destructive`: `fresh_migrate_equals_legacy_schema`, `legacy_down_refused_after_baseline_mark`, `testMigrateUpDownUpCycleOnFreshDatabase`, `laravel_seed_matches_legacy_seed` | So với công cụ cũ đã xóa; không còn đường `down` cho 001–009 | Không có |
| `Feature/Public/BladeParityTest` (2) | View PHP cũ đã xóa | Test trang hiện có |
| `ConfigPathTest::test_legacy_routes_file_returns_closure`, 2 ca `AppContext` trong `AuditActorTest` | File và class đã xóa | `testForRequestWithoutAddressHasNoIp` |
| `BridgeHttpTest`: 3 ca chuyển request sang code cũ; `test_storage_path_reaches_legacy` | Không còn bridge | `FrontControllerTest` (đổi tên ca storage) |

### Smoke dev `localhost:8080` (đạt)

- `composer dump-autoload`, `restart worker`; `app`, `db`, `mailpit`, `scheduler`, `worker` chạy và healthy; `route:list` 55 route, không còn route bridge. `scheduler` không khởi động lại (`routes/console.php` không đổi).
- Script HTTP: admin đăng ký, tạo phim, phòng 2×3, suất bắt đầu sau khoảng 50 phút, publish (6 ghế `available`).
- Trình duyệt: khách giữ A1, A2 → checkout thêm một combo (195.000 đ) → fake pay thành công → trang trạng thái "Đặt vé thành công" → thư trong Mailpit → mở link trong thư → đơn có hai QR tải được, fragment đã bị xóa khỏi địa chỉ.
- Check-in: khách thường vào `/staff/checkin` 403; staff 200; vé 1 `checked_in`, quét lại `already_checked_in` (409), token sai `ticket_not_found` (404); trang vé hiện "Đã check-in" / "Chưa sử dụng". Token vé lấy bằng cách đọc QR trên host (`storage/logs/p11-tools/qr.py`), không in ra.
- Trang `/admin/{movies,rooms,showtimes,showtimes/create,showtimes/detail}`, `/staff/checkin` (nhập mã sai), đăng xuất: chạy được. Console không có lỗi JavaScript; chỉ có dòng info `autofocus` và lỗi tải của các request 403/404 (một nhập mã sai cố ý, hai lần gõ sai URL trang chi tiết suất).
- `/health` 200, `HEAD /health` 405 `Allow: GET`; 404 HTML và JSON; `PUT /movies`, `PUT /api/holds` 405 đúng `Allow`; `PROPFIND /movies` 405 không `Allow`; `GET /admin/khong-co` (khách) 302.
- `worker` gửi thư xong (`SendBookingConfirmedMail ... DONE`); `jobs`, `failed_jobs` rỗng. Scheduler claim một attempt smoke để đối soát, kết quả query bị bỏ qua vì IPN đã xác nhận trước.

### Dữ liệu dev đã xóa

User 19–21 (7 `user_roles`, `user_sessions` 49–52), phim 9, phòng 7 (ghế 115–120), suất 12 (6 `showtime_seats`), hold 27, đơn 18 (`booking_items` 26–27, `booking_concessions` 4, vé 17–18, access token 6), `payment_transactions` 16, `payment_notifications` 27–28, `idempotency_keys` 41, `audit_logs` 4, 25 `sessions`, 30 key `cache` (rate limit), thư Mailpit của smoke. Đơn đã xác nhận được gỡ liên kết thanh toán (`status`, `confirmed_payment_id`) trước khi xóa, như P8; lần chạy đầu dừng ở khóa ngoại này khi chưa commit. Sau xóa, số dòng mọi bảng và khóa chính (bảng có `id`, key `cache`) khớp trước smoke; suất thử id 5 còn nguyên.

### Lệch so với plan

- Công cụ phiên đặt ở `storage/logs/p11-tools` (gitignore), không ở scratchpad.
- Test: thêm `tests/Support/GuardProbeRoute`; ca probe đổi sang route thật hoặc 404; `CsrfCoverageTest` bỏ danh sách route cũ; `nav_guest` thêm ở T4; ca health chuyển file, log nay ghi class `QueryException`; `AdminGateTest` kiểm theo bảng quyền; assertion nhóm Admin 1794 → 1776; `VisitorApiGateTest` kiểm status thay cho nhãn stack; `AuditActorTest` giữ một ca viết lại.
- Code: `AreaAccess` có nhiều method (`authorizeRoute`, `authorizeUnmatched`, `authenticateUnmatched`); trait destructive nhận `?Closure`; khóa `permissions` trong `config/cinema/app.php` giữ nguyên.
- T4 có commit bổ sung vì commit đầu thiếu ba file.
- Method HTTP lạ nay nhận 405 rỗng không có `Allow`.
- `tests/Support/http_smoke_guard.php` giữ lại (chưa được duyệt xóa).
- Một hàng `user_sessions` khách do `VisitorApiGateTest` để lại trên DB verify đã xóa theo id, test đã thêm dọn.
- `/health` hiện giờ UTC.

### Giới hạn và follow-up

- `scripts/verify_run.sh` chỉ so danh tính phiên `mysql` client ở lần probe, không phải phiên nạp schema (`shortcut:` trong file); mật khẩu nằm trong argv của framework.
- Test helper không nhận ra fallback dạng JSON (có từ trước).
- Cần người dùng duyệt: `AGENTS.md` mục 3 còn ghi PHP 8.2+ và đường dẫn `app/Controllers`; comment cũ trong `scripts/verify_guard_db.sql`, `compose.verify.yaml`, `docker/php/Dockerfile`.
- `.agents/skills/run-tests/SKILL.md` còn tả bước migrate cũ.
- Máy khác sau khi lấy code: `composer dump-autoload` (hoặc `composer install`), `php artisan route:clear` nếu đã cache route, khởi động lại `worker` và `scheduler` (README).
- Chưa thử `config:cache`/`optimize`; image không có `pcntl`.
