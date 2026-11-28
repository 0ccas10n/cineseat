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

### - [ ] T0 — Precheck
Tạo nhánh, commit plan. Verify: UUID `ac980b57-…`, D8, 37 bảng, `jobs`/`failed_jobs`/`cache_locks` rỗng. Chép công cụ phiên. Codex liệt kê bất biến và ca còn thiếu cho T1, T5, T6, T8; bổ sung vào mục r2.

### - [ ] T1 — Đặc tả URL không khớp (trên code cũ, xanh ngay)
**Files:** Create `tests/Feature/Http/UnmatchedRequestContractTest.php` (trong thư mục Feature, dùng trait hiện có).
**Produces:** data provider `{method, path, actor: guest|customer|staff|admin, csrf: none|valid}` → status, `Content-Type`, `Cache-Control`, `Allow`, `Location`, `Referrer-Policy`, body (JSON nguyên văn; HTML gộp khoảng trắng, gồm menu), số hàng `user_sessions` thêm.
- [ ] Ma trận: public (`/nope`, `POST /movies`, `OPTIONS /`, `/showtimes/seats/`), `POST|HEAD /health`, `PUT /login` (404), `/api`, `/api/nope`, admin và staff (trang, API; path lạ, sai method, path mã hóa), `/account/*`, `/api/holds*`, `/api/bookings*`, 4 đường thanh toán, route fake khi tắt, các ca `HEAD` ở Review Focus 4.
- [ ] Ca lỗi DB cho từng vùng (PDO tiêm lỗi): 503 đúng dạng.
- [ ] GREEN trên code cũ; chứng minh đỏ được bằng đột biến trên bản sao (bỏ guard admin) → commit `test(http): pin unmatched request behaviour`.

### - [ ] T2 — Test thôi dựng Router cũ (chạy trên code cũ)
**Files:** Modify `tests/Support/LegacyHttpDispatch.php` (thêm tham số `array $config = []` cho `dispatchLegacy`, áp vào app trước kernel), `tests/Feature/{Auth/AuthNavigationTest,Auth/PermissionMatrixTest,Auth/StaffRouteGuardTest,Payment/CsrfCoverageTest,Public/PublicHttpContractTest}.php`, `tests/Integration/{Admin/AdminRouteGuardTest,Admin/AdminShowtimePageTest,Hold/HoldIdempotencyApiTest,Payment/PaymentRoutesTest,Routing/ApiErrorResponseTest}.php`.
- [ ] Thay `new Router()` + `require routes/legacy.php` bằng gửi qua kernel; giữ assertion; ca nào không giữ được thì ghi vào mục lệch.
- [ ] GREEN các file đã đổi → commit `test: dispatch route tests through the kernel`.

### - [ ] T3 — Chuyển hai class còn sống khỏi `App\Core` (cơ học)
**Produces:** `App\Support\ExceptionSummary::of(\Throwable): string`; `App\Services\Auth\Permissions` (chữ ký giữ nguyên).
**Files:** `git mv` hai class và test sang `tests/Unit/{Support/ExceptionSummaryTest,Services/Auth/PermissionsTest}.php`; thay `use`/FQCN ở app, bootstrap, tests, workers.
- [ ] GREEN `tests/Unit`, `tests/Feature/{Auth,Admin}` → commit `refactor: move exception summary and permissions out of App\Core`.

### - [ ] T4 — `/health` trên Laravel
**Files:** Create `app/Http/Controllers/Public/HealthController.php`, `resources/views/health/index.blade.php`, `tests/Feature/Public/HealthTest.php`; Modify `routes/public.php`, `routes/bridge.php`, `routes/legacy.php` (đưa `/health` vào `$movedRoutes`), `tests/Feature/Auth/AuthControllerIntegrationTest.php`. Delete `app/Controllers/HealthController.php`, `app/Legacy/Models/HealthModel.php`, `app/Views/health/index.php`, `tests/Unit/Controllers/HealthControllerTest.php`, `scripts/{health_fail_check,serve_health_fail}.php`.
**Produces:** `GET /health` ngoài nhóm `web`: 200 HTML có giờ từ `SELECT NOW()`; lỗi bất kỳ ⇒ 503 `health.unavailable` + `Cache-Control` như cũ; `HEAD` vẫn 405 (middleware `LegacyHead`).
- [ ] Port 4 ca `HealthControllerTest` và ca health trong `AuthControllerIntegrationTest`; thêm `test_health_creates_no_session_and_no_visitor`.
- [ ] RED → code → GREEN → commit `feat(health): serve health check from laravel`.

### - [ ] T5 — Gộp guard vùng quản trị (chặn)
**Files:** Create `app/Services/Auth/AreaAccess.php`; Modify `app/Http/Middleware/AdminGate.php`, `tests/Feature/Auth/{PermissionMatrixTest,StaffRouteGuardTest}.php`.
**Produces:** `AreaAccess::authorize(Illuminate\Http\Request $request): ?string` trả `unauthenticated|forbidden|invalid_csrf|service_unavailable|null`; đúng method ⇒ quyền của method; sai method trên path đã map ⇒ cần ít nhất một quyền của path; path chưa map ⇒ `forbidden`; CSRF cho `POST|PUT|PATCH|DELETE`.
- [ ] Ca `RoleMiddleware::authorize()` chuyển sang `AreaAccess`; thêm `test_wrong_method_requires_one_permission_of_path` và `test_account_locked_mid_request_is_unauthenticated`.
- [ ] RED → code → GREEN `Feature/{Auth,Admin,Ticket,Http}` → commit → Codex.

### - [ ] T6 — Fallback Laravel thay bridge (chặn)
**Files:** Create `app/Http/Controllers/UnmatchedController.php`, `app/Http/Routing/AllowedMethods.php`, `app/Http/Responses/UnavailableResponse.php`, `resources/views/errors/{method-not-allowed,method-not-allowed-page}.blade.php`, `routes/fallback.php`. Modify `bootstrap/app.php`, `public/index.php`, `app/Providers/AppServiceProvider.php`, `PaymentController`, `app/Http/Middleware/*` (đổi tên `LegacyHead`→`RejectHead`, `LegacyTrailingSlash`→`RejectTrailingSlash`, `AdminExactPath`→`ExactPath`), `routes/{web,account,staff,admin,booking,payment,public}.php`. Delete `app/Http/LegacyBridge.php`, `routes/{legacy,bridge}.php`, `app/Middleware/RoleMiddleware.php`, `app/Controllers/*`.
**Produces:**
- `UnmatchedController::__invoke(Request): Response` — middleware cũng gọi để từ chối.
- `AllowedMethods::for(string $rawPath): array` — bảng path → method như `$movedRoutes` + `/health`; không gồm route Identity (V5); route fake chỉ có khi được bật.
- `UnavailableResponse::HTML` (nội dung giữ từng byte).
- [ ] `ConfigPathTest` bỏ ca file route cũ.
- [ ] Test: T1 không đổi assertion; `test_allowed_methods_match_registered_routes` (so `Route::getRoutes()`); `BridgeHttpTest` → `Feature/Laravel/FrontControllerTest` (giữ ca guard khóa, 503, header; bỏ ca `toLegacyRequest`); `LegacyAuthBridgeTest` → `Identity/AuthSessionBehaviourTest`; `front_controller_runner.php` bỏ danh sách class cũ; trait bỏ nhánh `LEGACY_RESPONSE_ATTRIBUTE`.
- [ ] RED (test mới) → code → GREEN `Feature`, `Integration/{Routing,Security,Admin,Booking,Hold,Payment}` → commit `refactor(http): replace legacy bridge with laravel fallback` → Codex.
- [ ] Sau `APPROVED`: unit, feature, integration đầy đủ (Q-P11-8).

### - [ ] T7 — Xóa `App\Core`, `App\Legacy`, `app/Views` (cơ học)
**Files:** `git mv` thành `tests/Support/{TestRequest,TestResponse,TestDatabase}.php`, trait → `tests/Support/DispatchesHttp.php`; thay tham chiếu trong test, worker. Delete `app/Core`, `app/Legacy`, `app/Views`, `scripts/verify_phase2.php` và `tests/Support/smoke_*` theo Q-P11-5, `tests/Unit/Core/{Database,Model,Request,Response,Router,RouterBeforeHook,View}Test.php`, `FakeModel.php`, `tests/Unit/Models/{User,Role}ModelTest.php`, `Integration/Auth/UserModelIntegrationTest.php`, `Feature/Public/BladeParityTest.php`, 2 ca `AppContext` trong `AuditActorTest`. `ConfigPathTest` → `tests/Unit/Config/`. `BookingServiceTest` đọc user bằng truy vấn.
- [ ] Thêm `tests/Unit/NoLegacyReferenceTest.php`: không file nào (trừ chính nó) trong `app tests routes bootstrap config public database` chứa `App\Core`, `App\Legacy`, `LegacyBridge`, `routes/legacy`.
- [ ] RED → xóa/sửa → `composer dump-autoload` → GREEN `tests/Unit` + các nhóm đổi → commit `refactor: remove legacy core and views`.

### - [ ] T8 — Xóa công cụ migrate/seed cũ (chặn)
**Files:** Delete `bin/`. `git mv database/seeds/dev/seed_runner.php tests/Support/Fixtures/`. Modify `scripts/verify_run.sh` (identity bằng PDO thuần đọc `config/cinema/database.php`; sau identity chạy `php artisan migrate --no-interaction` rồi `db:seed --force`; bỏ `bin/*` và `baseline-mark`), `database/seeders/SeedGuard.php` (thông báo trỏ `artisan migrate`), `Destructive/{Baseline,FreshDatabase,Seeder}Test.php`, `Database/{Wave1,Wave2,Wave3,Wave4}Test.php`, `AuthFixtureTrait.php`, `Unit/Database/SeedGuardTest.php`, `Unit/Config/ConfigPathTest.php` (bỏ thư mục `bin`). Delete test theo Q-P11-4.
- [ ] Test mới `Feature/Database/VerifyRunScriptTest.php`: sai `CINEMA_VERIFY_STACK`, tên DB, UUID ⇒ exit 2, không in bước migrate.
- [ ] RED → sửa → GREEN `Unit/Database`, `Integration/Database`, `Feature/Database` → disposable mới: `verify_run.sh --filter Pricing` trên DB rỗng chạy hết, destructive xanh → commit `refactor(db): remove legacy migrate and seed tools` → Codex.
- DB cũ chưa đánh dấu: chạy `cinema:baseline-mark` rồi `migrate` (ghi README).

### - [ ] T9 — Tài liệu
`README.md` (setup `artisan migrate`, `db:seed`, test, vận hành `worker`), `AGENTS.md` mục 1, 2, 5.2a (cây Laravel, bỏ chú thích "đang chuyển"), `THIRD-PARTY-NOTICES.md` (đối chiếu `composer.lock`: Laravel MIT và dependency mới, mục đường dẫn đã đổi), comment `shortcut: … P11` còn sót, `docs/architecture.md` nếu còn mô tả bridge. Commit `docs: describe laravel layout`.

### - [ ] T10 — Đóng phase
- [ ] Codex review `main..HEAD` → sửa → re-review tới `APPROVED`.
- [ ] Full: unit, feature, integration (verify), destructive (disposable), jsdom; dán output thật, bảng chênh lệch ca so baseline P10; gỡ disposable.
- [ ] Dev: `composer dump-autoload`, `restart worker`, `scheduler`/`worker` healthy. Smoke: admin tạo + publish suất; guest giữ ghế → checkout → fake pay → thư Mailpit → vé/QR → staff check-in (quét lại báo đã check-in); `/health`, 404/405 mẫu; console trình duyệt.
- [ ] Xóa dữ liệu smoke, đối chiếu khóa chính trước/sau.
- [ ] `graphify update .`; "Kết quả thực thi", `HANDOFF.md`, `TASKS.md` (14.11 ✅, mở lại 9.5/M3), roadmap. Commit docs. Merge `main`, push: chỉ khi người dùng duyệt riêng.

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
