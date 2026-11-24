# P1 — Cài Laravel + LegacyBridge — Implementation Plan

> **Cho agent thực thi:** AGENTS.md mục 6.2 (Claude Code/Sol writer, Codex review read-only). Nhánh `feature/laravel-p1-install` tách từ `feature/laravel-p0-docs` (`3d5e667`). Mọi lệnh Docker/Composer/PHPUnit/Git cần người dùng duyệt **trong lượt**. Test chạy trên verify stack (`compose.verify.yaml`, service `app`). Steps dùng checkbox (`- [ ]`).
> **Trạng thái:** r2 (23/11/2026) — Q-P1-1, Q-P1-2 **ĐÃ DUYỆT** theo cột "Đề xuất". Manifest chưa duyệt thực thi; mỗi lệnh Docker/Composer/PHPUnit/Git vẫn duyệt trong lượt. r2 sửa theo review đối chiếu roadmap: status HTML 404/405, `ConfigPathTest` xung đột Task 2, định dạng cookie, `HandleExceptions`, múi giờ, test bắt buộc của roadmap.

**Goal:** Laravel trở thành front controller. Mọi request vẫn được Router cũ (`routes/legacy.php`) xử lý với hành vi y như trước. Toàn bộ suite cũ giữ nguyên kết quả.

**Architecture:** Có 3 task, mỗi task là một commit:
1. Chuyển config miền sang `config/cinema/` và đổi tên route cũ sang `routes/legacy.php` (chỉ đổi đường dẫn, không đổi logic).
2. Cài `laravel/framework`, dựng bootstrap tối thiểu. Gỡ 4 global middleware làm đổi hành vi.
3. `LegacyBridge` nhận mọi request qua `routes/bridge.php` (`Route::any('/')` + `Route::fallback`), dựng `App\Core\Request` y như `Request::capture()` cũ, chạy Router cũ, rồi đổi kết quả sang response Symfony.

**Tech Stack:** PHP 8.4.13 (image hiện tại), `laravel/framework` bản major mới nhất hỗ trợ PHP 8.4 (Task 2 chọn và pin), PHPUnit giữ `^10.5` nếu Composer giải được (nếu không thì nâng lên bản tối thiểu Laravel yêu cầu).

**Spec:** `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` mục P1 + Global Constraints; `docs/requirements.md` Q19 (E1–E10).

## Quyết định (đã duyệt 23/11/2026)

| # | Câu hỏi | Đề xuất | Hệ quả |
|---|---|---|---|
| Q-P1-1 | Bootstrapper `HandleExceptions` của Laravel đặt `error_reporting(-1)` và đổi mọi `E_WARNING`/`E_NOTICE` thành `ErrorException`; nó cũng tự đặt `display_errors` | **Chấp nhận** (đúng "Laravel thật"). Warning từng bị bỏ qua trong code cũ giờ thành 500 + log | Lộ bug cũ thay vì che. Bắt bằng full suite = baseline + smoke + grep `ErrorException` trong Apache log (Task 3 Step 5). Phương án khác: hạ `error_reporting` sau bootstrap — thêm code chỉ để giữ hành vi lỏng, không đề xuất |
| Q-P1-2 | Symfony parse lại mọi `Set-Cookie` (`Cookie::fromString`) nên chuỗi cookie đổi định dạng (`httponly; samesite=lax` viết thường, thêm `expires=…` khi có `Max-Age`, cookie xóa có value `deleted`) | **Chấp nhận** khác biệt định dạng, giữ đúng ngữ nghĩa: tên, value, `Path=/`, HttpOnly, SameSite=Lax, Secure theo env, cookie xóa đã hết hạn | Test HTTP so thuộc tính không phân biệt hoa thường. Test định dạng chuỗi hiện có (`SessionManagerTest`, `SessionManagerIntegrationTest`) gọi thẳng `SessionManager`, không đi qua bridge, nên không đổi |
| Q-P1-3 | `LoadEnvironmentVariables` của Laravel đọc `.env` ở repo root (bind-mount vào cả hai stack, có `CINEMA_APP_KEYS` và secret VNPay) rồi `putenv` các biến chưa có, làm đổi env của process test | **Không nạp `.env`** (duyệt 23/11/2026, bổ sung trong lúc làm Task 2). `bootstrap/app.php` dùng `loadEnvironmentFrom('.laravel-dotenv-disabled')`, một file không tồn tại; Laravel `safeLoad()` nên bỏ qua | Env chỉ đến từ compose (`CINEMA_*`, `APP_KEY`). Test: `BootTest::test_dotenv_file_is_not_loaded` |

## Global Constraints

- Không sửa logic trong `app/**` ngoài: `app/Http/LegacyBridge.php` (mới), `app/Providers/AppServiceProvider.php` (mới), và chuỗi đường dẫn config/route ở các caller.
- `public/index.php`: `ini_set('zend.exception_ignore_args', '1')` vẫn là câu lệnh đầu; khối guard `TokenVault::checkBoot` (503) giữ nguyên và chạy **trước** khi boot Laravel.
- Không đụng DB qua Laravel: không dùng `DB::`, Eloquent, session hay cache DB. `config/session.php` và `config/cache.php` dùng driver `array`. `shortcut: session/cache array, đổi sang database ở P2/P4`.
- Không bật middleware group `web` cho bridge. Global stack bỏ `TrimStrings`, `ConvertEmptyStringsToNull`, `HandleCors`, `TrustProxies`.
- Không bật route `/up` mặc định của Laravel (đã có `/health`).
- `APP_DEBUG` = (`CINEMA_APP_ENV` !== `production`), giống `config/cinema/app.php`. Log Laravel dùng channel `errorlog`, để log vẫn vào Apache error log (giữ F1c D9).
- `APP_KEY` chỉ ở `.env` của người dùng, không commit; P1 chưa cần (không dùng encrypter).
- **Múi giờ (roadmap Global Constraints):** DB lưu **UTC**. Bằng chứng trong code: `UTC_TIMESTAMP(6)` (`app/Services/ShowtimePublisher.php:432`), `SessionManager::utcNow()`, migrator đặt `time_zone='+00:00'` (`app/Models/UserSession.php:20`). Giữ `config('app.timezone')` = `'Asia/Ho_Chi_Minh'` (múi giờ hiển thị của PHP, như cũ); `database.connections.mysql.timezone` = `'+00:00'`. Task 0 Step 2 xác nhận trên DB thật; lệch thì dừng, báo người dùng.
- Khác biệt chấp nhận được, phải ghi vào HANDOFF:
  - Symfony tự bổ sung `Cache-Control`: `no-store` thành `no-store, private`; response không đặt header thì có `no-cache, private`. Test HTTP kiểm "có `no-store`", không kiểm bằng chuỗi tuyệt đối.
  - Định dạng `Set-Cookie` (Q-P1-2) và warning thành 500 (Q-P1-1).
  - `ValidatePostSize` còn trong global stack: body vượt `post_max_size` trả 413 (trước đây PHP bỏ body, request đi tiếp).
  - Trang lỗi debug của Laravel (chỉ khi `APP_DEBUG` true, tức ngoài production) hiện header/cookie của request.
  - (Bổ sung sau review P1, 24/11/2026) `ValidatePathEncoding` trả 400 cho path giải mã ra UTF-8 lỗi, trong khi trước đây legacy trả 404. Với `artisan down` mặc định, `PreventRequestsDuringMaintenance` chặn mọi request, kể cả `/health`. Chế độ có `--secret` thì cho qua request mang cookie bypass hợp lệ. Method nằm ngoài 8 verb mà `Route::any()` đăng ký (ví dụ `PROPFIND`) nhận 405 từ Laravel thay vì đi tới Router cũ.
- **Cấm `php artisan config:cache`** (và `optimize`) cho tới P10. `bootstrap/cache` nằm trong bind mount dùng chung giữa dev và verify, nên cache sinh ở stack này sẽ ghim `app.debug`/env cho stack kia (review P1 F3).
- Method override bị tắt (`Request::setAllowedHttpMethodOverride([])` trong `bootstrap/app.php`). Nếu P4 dùng `@method` của Blade thì phải mở lại có chọn lọc.

## Review Focus

1. **HTML 404/405 thành 200.** Handler HTML trong `routes/legacy.php` và `Router::handleNotFound`/`handleMethodNotAllowed` gọi `http_response_code()`/`header('Allow: …')` rồi trả **string**. Test: `BridgeHttpTest::test_html_unknown_path_keeps_404` và `test_html_wrong_method_keeps_405`; `Allow` của HTML 405 kiểm qua Apache ở Task 3 Step 5.
2. **Warning trong code cũ thành 500** (Q-P1-1). Kiểm: full suite = baseline và Apache log không có `ErrorException` sau smoke (Task 3 Step 4–5).
3. **CORS mở cho `/api/*`.** `HandleCors` mặc định thêm `Access-Control-Allow-Origin: *` khi có header `Origin`. Test: `test_api_response_has_no_cors_headers_with_origin`.
4. **Body JSON lọt vào post params.** Laravel thay `$request->request` bằng JSON bag; `$_POST` cũ rỗng với body JSON. Test: `test_json_body_not_in_post_params_but_raw_body_available`.
5. **Input bị cắt hoặc đổi rỗng thành null.** Test: `test_whitespace_and_empty_post_values_unchanged`.

---

## Task 0: Baseline (không đổi code)

- [ ] **Step 1:** Ghi `git rev-parse HEAD` và `git status --short` vào HANDOFF.
- [ ] **Step 2:** Trên verify DB chạy `SELECT @@global.time_zone, @@session.time_zone, NOW(6), UTC_TIMESTAMP(6)` qua connection PDO hiện có (cần duyệt). Ghi kết quả vào HANDOFF; khớp với mục Múi giờ ở Global Constraints thì đi tiếp.
- [ ] **Step 3:** Trên verify stack, chạy lần lượt:
  - `vendor/bin/phpunit --testsuite unit`
  - `vendor/bin/phpunit --testsuite integration`
  - `vendor/bin/phpunit -c phpunit.destructive.xml` (theo skill `run-tests`)
  - jsdom JS trên host
- [ ] **Step 4:** Ghi số `tests / assertions / skipped / failures` của từng suite vào HANDOFF. Đây là baseline của P1; mọi "= baseline" bên dưới so với con số này.

## Task 1: Chuyển config miền và đổi tên route cũ

**Files:**
- Move (`git mv`): `config/{app,database,mail,payment,permissions,scheduler}.php` → `config/cinema/` (cùng tên); `routes/web.php` → `routes/legacy.php`. `require __DIR__ . '/…'` bên trong `config/app.php` và `config/mail.php` vẫn đúng vì các file đi cùng thư mục.
- Modify: mọi file đang trỏ tới đường dẫn cũ. Danh sách lấy bằng `git grep -lE "config/(app|database|mail|payment|permissions|scheduler)\.php|routes/web\.php" -- app bin public routes tests scripts compose.yaml` (60 file lúc viết plan, gồm `scripts/verify_run.sh:118` và comment `compose.yaml:8`). Các trường hợp gồm `dirname(__DIR__) . '/config/app.php'`, `'../config/database.php'`, `$repoRoot . '/config/scheduler.php'`, và 26 test `require routes/web.php`.
- Test: `tests/Unit/Core/ConfigPathTest.php` (mới).

**Interfaces — Produces:** đường dẫn `config/cinema/<name>.php` và `routes/legacy.php`; nội dung không đổi.

- [ ] **Step 1: Test fail** `ConfigPathTest`:
  - `test_domain_config_lives_under_config_cinema`: với cả 6 tên, `is_file(root.'/config/cinema/'.$n.'.php')` là true. Với `mail`, `payment`, `permissions`, `scheduler`: `is_file(root.'/config/'.$n.'.php')` là false. Không kiểm `config/app.php`, `config/database.php` vì Task 2 tạo hai file đó cho Laravel (P8 thêm `config/mail.php` Laravel thì bỏ `mail` khỏi danh sách này).
  - `test_legacy_routes_file_returns_closure`: `require root.'/routes/legacy.php'` là `Closure`.
  - `test_no_reference_to_old_paths`: quét `app bin public routes tests scripts` bằng regex `#/config/(app|database|mail|payment|permissions|scheduler)\.php#` và `#routes/web\.php#`, trừ chính file test; kết quả là 0 match.
- [ ] **Step 2:** `vendor/bin/phpunit tests/Unit/Core/ConfigPathTest.php` → FAIL 3/3.
- [ ] **Step 3:** `git mv`, rồi thay chuỗi đường dẫn (chỉ thay literal path, không đổi gì khác). Comment trong `app/Core/Router.php:34` và `app/Middleware/RateLimitMiddleware.php:16` cũng đổi `routes/web.php` thành `routes/legacy.php`.
- [ ] **Step 4:** `ConfigPathTest` PASS; unit + integration + destructive = baseline cộng 3 test mới. Smoke: `curl -s -o /dev/null -w "%{http_code}" http://localhost:<port>/health` trên verify stack trả `200`.
- [ ] **Step 5:** Commit `refactor(config): move domain config to config/cinema and legacy routes file`.

## Task 2: Cài Laravel và bootstrap tối thiểu (web vẫn chạy `public/index.php` cũ)

**Files:**
- Modify: `composer.json` (`laravel/framework` pin theo Step 1; `autoload.psr-4` giữ `App\\` → `app/`; thêm `scripts.post-autoload-dump` = `Illuminate\\Foundation\\ComposerScripts::postAutoloadDump`), `composer.lock`, `phpunit.xml` (thêm testsuite `feature` → `tests/Feature`), `.gitignore` (`/bootstrap/cache/*.php`, `/storage/framework/**` trừ `.gitignore`), `compose.yaml` + `compose.verify.yaml` (env `APP_KEY: ${APP_KEY:-}`).
- Create:
  - `artisan`
  - `bootstrap/app.php`, `bootstrap/providers.php`, `bootstrap/cache/.gitignore`
  - `app/Providers/AppServiceProvider.php` (rỗng)
  - `config/app.php` (Laravel): `name` = `'Cinema Booking'`; `env` = `getenv('CINEMA_APP_ENV') ?: 'development'`; `debug` = env ≠ `production`; `timezone` = `'Asia/Ho_Chi_Minh'`; `url` = `CINEMA_APP_URL`; `key` = `env('APP_KEY')`
  - `config/database.php` (Laravel): connection `mysql` từ `CINEMA_DB_*`, charset `utf8mb4`, collation `utf8mb4_0900_ai_ci`, `timezone` = `'+00:00'`
  - `config/logging.php`: default `errorlog`
  - `config/session.php`, `config/cache.php`: driver `array`
  - `routes/web.php` (Laravel, chưa có route), `routes/console.php`
  - `storage/framework/{cache/data,sessions,views,testing}/.gitignore`
  - `tests/TestCase.php` (`App\Tests\TestCase extends Illuminate\Foundation\Testing\TestCase`; thêm `createApplication()` boot `bootstrap/app.php` nếu bản cài không có sẵn). Repo hiện chưa có `tests/TestCase.php`.
  - `tests/Feature/Laravel/BootTest.php`

**Interfaces — Produces:** `bootstrap/app.php` trả `Application::configure(basePath: dirname(__DIR__))`, với:
- `->withRouting(web: routes/web.php, commands: routes/console.php, then: fn () => Route::middleware([])->group(base_path('routes/bridge.php')))`. File `routes/bridge.php` được tạo ở Task 3; Task 2 chỉ nạp nó nếu file tồn tại.
- `->withMiddleware(fn (Middleware $m) => $m->remove([TrimStrings::class, ConvertEmptyStringsToNull::class, HandleCors::class, TrustProxies::class]))`
- `->withExceptions(...)` mặc định.
- Laravel nạp đệ quy `config/`, nên config miền đọc được qua `config('cinema.app.*')`, `config('cinema.payment.*')`, `config('cinema.permissions')`.

- [ ] **Step 1:** Trong container chạy `composer show -a laravel/framework`. Chọn bản major ổn định mới nhất có `php` constraint chứa 8.4 và tương thích `symfony/mailer ^7.4`, rồi ghi lựa chọn vào HANDOFF. Lấy file skeleton (`artisan`, `bootstrap/*`, `tests/TestCase.php`) từ `composer create-project laravel/laravel /tmp/lv <cùng major>` chạy **ngoài repo** trong container; chỉ chép các file ở danh sách Create.
- [ ] **Step 2: Test fail** `BootTest`:
  - `test_app_boots_and_reads_cinema_env` (`app()->environment()` = `'test'` trên verify stack; `config('app.timezone')` = `'Asia/Ho_Chi_Minh'`; `config('database.connections.mysql.timezone')` = `'+00:00'`)
  - `test_debug_false_when_cinema_env_production` (chạy `php -r` con với `CINEMA_APP_ENV=production`, kiểm `config('app.debug') === false`)
  - `test_debug_off_in_production_no_trace` (roadmap): trong test đăng ký `Route::get('/__p1-boom', fn () => throw new RuntimeException('p1-boom-secret'))`, đặt `config(['app.debug' => false])`, GET → 500, body **không** chứa `p1-boom-secret`, `#0 ` hay `RuntimeException`.
  - `test_global_middleware_excludes_mutating_and_cors` (`app(Kernel::class)->getGlobalMiddleware()` không chứa 4 class trên)
  - `test_session_and_cache_drivers_are_array`
  - `test_domain_config_still_loadable` (`config('cinema.app.session.cookie_name') === 'cinema_session'`)
  - `test_up_route_not_registered`
- [ ] **Step 3:** `vendor/bin/phpunit tests/Feature/Laravel/BootTest.php` → FAIL (class `App\Tests\TestCase` không tồn tại).
- [ ] **Step 4:** `composer require laravel/framework:^<major>.<minor>` trong container; tạo các file Create. Chạy `php -m` và đối chiếu extension Laravel yêu cầu; thiếu thì dừng lại báo người dùng (sửa Dockerfile là batch riêng). Kiểm `www-data` ghi được `storage/framework/*` và `bootstrap/cache` trong container (`su -s /bin/sh www-data -c 'touch <dir>/.w && rm <dir>/.w'`); không ghi được thì dừng, báo người dùng.
- [ ] **Step 5:** `BootTest` PASS; `php artisan --version` in ra phiên bản đã pin. Unit + integration + destructive = baseline (+ test mới). Nếu PHPUnit bị nâng: xử lý deprecation trong test, không tắt `failOnWarning`/`failOnRisky`.
- [ ] **Step 6:** Commit `build(laravel): install framework with minimal bootstrap`.

## Task 3: LegacyBridge và chuyển front controller

**Files:**
- Create: `app/Http/LegacyBridge.php`, `routes/bridge.php`, `tests/Feature/Laravel/BridgeHttpTest.php`.
- Modify: `public/index.php`.

**Interfaces:**
- Consumes: `App\Core\{Request, Response, Router, AppContext, ExceptionSummary}`, `routes/legacy.php` (closure `(Router, AppContext): void`), `config/cinema/app.php`.
- Produces:
  - `final class LegacyBridge { public function handle(\Illuminate\Http\Request $r): \Symfony\Component\HttpFoundation\Response }` (tên `handle` như roadmap).
  - `public static function toLegacyRequest(\Illuminate\Http\Request $r): \App\Core\Request`, với quy tắc:
    - method = `$r->getRealMethod()`;
    - path = phần trước `?` của `$r->server('REQUEST_URI', '/')`;
    - query = `$r->query->all()`;
    - post = `$r->request->all()` **chỉ khi** Content-Type bắt đầu bằng `application/x-www-form-urlencoded` hoặc `multipart/form-data`, ngược lại `[]`;
    - server = `$r->server->all()`;
    - cookies = `$r->cookies->all()`;
    - attribute `__contentType` = `(string) $r->server('CONTENT_TYPE', '')`; `__rawBody` = `$r->getContent()` nếu khác `''`.
  - `public static function toResponse(mixed $result, int $legacyStatus): \Symfony\Component\HttpFoundation\Response`, với `$legacyStatus` = `http_response_code()` đọc ngay sau dispatch (`false` → 200):
    - `App\Core\Response` → status, headers, body của nó (bỏ qua `$legacyStatus`);
    - `string` → `$legacyStatus` với body đó (handler HTML 404/405 đặt status bằng `http_response_code()` rồi trả string);
    - giá trị khác → body rỗng, status `$legacyStatus`.
  - `routes/bridge.php`: `Route::any('/', [LegacyBridge::class, 'handle']); Route::fallback([LegacyBridge::class, 'handle']);`. Nếu test cho thấy `fallback` không bắt POST/PUT/DELETE thì thay bằng `Route::any('{any}', …)->where('any', '.*')`. **Thực thi (24/11/2026):** `Router::fallback()` chỉ nhận GET, còn `Route::any('{any}')` không có cờ fallback nên che mất route đăng ký sau nó (`BootTest` route `/__p1-boom` trả 404). Bản cuối dùng `Route::any('/')->fallback()` + `Route::any('{any}')->where('any', '.*')->fallback()`.

`handle` làm lại đúng luồng của `public/index.php` cũ: gọi `http_response_code(200)` trước khi dispatch (xóa status sót từ request trước trong cùng process test), nạp config, `new AppContext($appConfig)`, `new Router()`, `require routes/legacy.php`. Lỗi đăng ký route trả trang 503 tĩnh y hệt, kèm log `[boot] payment configuration invalid: <class>`. Khi dispatch, `PDOException` trả 503, kèm log `[auth] storage failure: …`. Response được qua `attachSessionCookie` rồi mới `toResponse`. Header gửi bằng `header()` trong code cũ (`Allow` của HTML 405) vẫn được PHP gửi dưới Apache vì Symfony chỉ thay các header trùng tên của nó; trong test CLI thì không thấy được, nên `Allow` của HTML 405 chỉ kiểm qua Apache.

`public/index.php` mới gồm, theo thứ tự:
1. `ini_set` (dòng đầu);
2. require autoload;
3. đọc `config/cinema/app.php`, đặt timezone;
4. khối guard `TokenVault::checkBoot` hiện có;
5. khối `display_errors` theo `debug` (giữ cho đoạn trước khi Laravel boot; sau đó `HandleExceptions` của Laravel quản lý — Q-P1-1);
6. `(require bootstrap/app.php)->handleRequest(Illuminate\Http\Request::capture())`.

- [ ] **Step 1: Test fail** `BridgeHttpTest` (Laravel HTTP test trên verify DB):
  - `test_home_via_laravel_equals_legacy_html` (roadmap): GET `/` qua Laravel trả 200; body bằng body của Router cũ dispatch trực tiếp cùng request (`Request::forTest('GET', '/')` + `routes/legacy.php`), sau khi thay giá trị token CSRF bằng placeholder ở cả hai bên (regex trên `_csrf_token` / `csrf-token`).
  - `test_health_returns_200_without_session_cookie`: không có header `Set-Cookie: cinema_session`.
  - `test_api_unknown_path_json_404_no_store`: GET `/api/khong-ton-tai` trả 404, JSON có khóa `error`, `Cache-Control` chứa `no-store`.
  - `test_api_wrong_method_json_405_with_allow`: lấy một path chỉ có POST từ `routes/legacy.php`, gửi GET, trả 405 và có header `Allow`.
  - `test_html_unknown_path_keeps_404`: GET `/khong-co` (Accept `text/html`) trả 404, body là trang 404 HTML có layout.
  - `test_html_wrong_method_keeps_405`: `POST /` trả 405, body HTML.
  - `test_api_response_has_no_cors_headers_with_origin`: header `Origin: https://evil.example` → response không có `Access-Control-Allow-Origin`.
  - `test_root_path_reaches_legacy_home`: GET `/` đi vào handler home của Router cũ (không phải 404 của Laravel).
  - `test_method_override_field_is_ignored`: POST tới route chỉ nhận POST, kèm `_method=DELETE` → Router cũ nhận `POST` (status khác 405).
  - `test_json_body_not_in_post_params_but_raw_body_available`: gọi thẳng `LegacyBridge::toLegacyRequest`; `getPostParams() === []`, `getRawBody()` là chuỗi JSON đã gửi.
  - `test_whitespace_and_empty_post_values_unchanged`: form với `a="  "`, `b=""` → `getPost('a') === '  '`, `getPost('b') === ''`.
  - `test_guest_get_form_sets_cinema_session_cookie_once`: GET trang có form, ví dụ `/login`, trả đúng một cookie tên `cinema_session`; so thuộc tính không phân biệt hoa thường: có `httponly`, `samesite=lax`, `path=/`; không có `secure` khi env khác production (Q-P1-2).
  - `test_post_without_session_403`: POST `/login` không có cookie trả 403 như trước.
  - `test_storage_failure_returns_503`: inject `FaultInjectingPdo` theo cách `SessionManagerTest` đang làm; nếu bridge không inject được PDO thì thay bằng child process đặt `CINEMA_DB_HOST` sai → 503, body là trang 503 tĩnh.
  - `test_fake_payment_routes_absent_in_production`: child process `CINEMA_APP_ENV=production` + key hợp lệ, GET `/payments/fake/pay` trả 404.
- [ ] **Step 2:** `vendor/bin/phpunit tests/Feature/Laravel/BridgeHttpTest.php` → FAIL.
- [ ] **Step 3:** Viết `LegacyBridge`, `routes/bridge.php`, `public/index.php` theo Interfaces.
- [ ] **Step 4:** Chạy `BridgeHttpTest` → PASS. Chạy `tests/Integration/Security/FrontControllerBootTest.php` (gồm `testProductionMissingKeyReturns503BeforeAppBoot`, `testProductionInvalidKeyReturns503WithoutLeakingKey` — phủ yêu cầu `test_missing_app_keys_production_503` của roadmap) và `LogLeakTest.php` (đi qua `public/index.php` thật bằng `front_controller_runner.php`) → PASS mà không sửa assertion. Nếu runner cần sửa cách boot thì chỉ sửa runner và ghi lý do. Chạy unit + integration + destructive + jsdom = baseline cộng test mới.
- [ ] **Step 5:** Smoke qua Apache thật trên verify stack:
  - `tests/Support/smoke_b3_login.sh`, `smoke_b4_ratelimit.sh`, `smoke_b5_health.sh` đều đạt;
  - `curl -si http://localhost:<port>/` trả 200;
  - `curl -si -X POST http://localhost:<port>/` trả 405 HTML **có** header `Allow`;
  - `curl -si http://localhost:<port>/khong-co` trả 404 HTML;
  - `curl -si -X POST http://localhost:<port>/api/holds` không cookie trả **401 `no_session`**; có session (cookie từ `GET /login`) nhưng không gửi CSRF trả **403 `invalid_csrf`**. Bản r2 ghi "403" là sai; sửa khi thực thi, theo `routes/legacy.php` guard `/api/holds` và `HoldApiTest`;
  - Apache error log: không có query string (F1c D9), không có `ErrorException` (Q-P1-1).
- [ ] **Step 6:** `graphify update .` (AGENTS 8.2). Cập nhật `TASKS.md` 14.1 và `HANDOFF.md`: baseline, kết quả múi giờ, phiên bản Laravel đã pin, các khác biệt chấp nhận được (Global Constraints), các phần chưa kiểm.
- [ ] **Step 7:** Commit `feat(laravel): route all requests through legacy bridge`.

## Chưa làm trong P1 (đã có phase sau)

- Session/cache/queue database, `APP_KEY` bắt buộc → P2/P4.
- `dateFormat` Eloquent và áp `database.connections.mysql.timezone` vào truy vấn thật → P2/P3.
- `bin/*.php` chưa boot Laravel → P10.
- Roadmap P1 liệt kê nhưng P1 chưa cần, bỏ theo AGENTS 6.1.3 (chưa có code dùng): `config/{auth,mail,queue,view}.php` (Laravel) → P4/P8/P10; `resources/views/` → P4 (layout Blade đầu tiên); env `APP_ENV`/`APP_DEBUG` trong compose → không thêm, vì `config/app.php` suy ra từ `CINEMA_APP_ENV` (một nguồn).
