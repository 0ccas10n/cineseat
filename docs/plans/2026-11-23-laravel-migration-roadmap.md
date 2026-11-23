# Chuyển cinema_booking sang Laravel — Implementation Plan (roadmap)

> **Cho agent thực thi:** làm theo AGENTS.md mục 6.2 (Claude Code/Sol là writer, Codex review read-only). Mỗi phase là một nhánh `feature/laravel-<phase>`; mọi lệnh Docker/Composer/PHPUnit/Git cần người dùng duyệt **trong lượt đó**. Steps dùng checkbox (`- [ ]`).
> **⚠️ BỊ THAY THẾ (23/11/2026):** người dùng chọn "Laravel thật" + "chuyển ngay". Xem `docs/plans/2026-11-23-laravel-full-migration-roadmap.md`. File này chỉ còn để tham khảo; L1–L8 bên dưới **không** thực thi.
>
> **Trạng thái cũ:** D1–D7 đã được người dùng duyệt theo cột "Đề xuất" (23/11/2026, ghi ở `docs/requirements.md` Q19). L0 ✅ (chỉ docs). L1 bắt đầu sau M9c (TASKS 13.9), trừ khi người dùng đóng băng tính năng sớm hơn (D2).

**Goal:** Chạy ứng dụng trên Laravel mà không đổi hành vi nghiệp vụ, không đổi schema, và không làm đỏ bộ test hiện có.

**Architecture:** Dùng kiểu strangler. Laravel được cài cạnh code cũ, và mọi request mà Laravel chưa có route sẽ rơi vào `Route::fallback`, rồi chạy qua Router cũ (`routes/web.php`). Sau đó chuyển từng nhóm route sang route/middleware Laravel. Controller được đổi sang `Illuminate\Http\Request/Response` theo từng nhóm. `app/Services` và `app/Models` (~14.400 dòng) **giữ nguyên**, vẫn dùng `App\Core\Database` (PDO riêng).

**Tech Stack:** PHP 8.4.13 + Apache mod_php (image hiện tại), MySQL 8.4.11, Laravel bản major mới nhất hỗ trợ PHP 8.4 (L1 xác minh bằng `composer show laravel/framework`), PHPUnit theo yêu cầu của Laravel, jQuery/Bootstrap 5 giữ nguyên.

**Spec:** Không có spec riêng. Kế hoạch dựa trên quyết định của người dùng (phiên 2026-11-23, "lên plan chuyển sang laravel"), cùng `AGENTS.md`, `docs/architecture.md` và hành vi hiện tại do bộ test trong `tests/` khóa lại.

---

## 0. Quyết định cần người dùng duyệt MỘT LẦN (trước L1)

| # | Câu hỏi | Đề xuất | Lý do |
|---|---|---|---|
| D1 | `AGENTS.md` mục 1–2 và `docs/requirements.md` đang chốt "PHP thuần, không framework". Đổi được không (có phải yêu cầu môn học/đề bài không)? | Chỉ làm khi được phép đổi | Nếu là yêu cầu đề bài thì dừng kế hoạch này |
| D2 | Làm lúc nào? | **Sau M9** (hoặc đóng băng tính năng trong lúc chuyển) | Viết tính năng mới song song với việc chuyển dời sẽ tạo xung đột ở controller/routes |
| D3 | Giữ PDO + Model tự viết hay chuyển hết sang Eloquent? | **Giữ PDO** (Eloquent là phase tùy chọn L7) | Services có lock/transaction/idempotency đã test kỹ; viết lại query là rủi ro lớn nhất mà không thêm tính năng |
| D4 | Session/CSRF/auth: giữ `SessionManager` (bảng `user_session`, guest session, 3 trạng thái cookie) hay dùng session/auth của Laravel? | **Giữ hệ cũ**, bọc thành middleware Laravel | Đổi sẽ phá cookie `cinema_session` đang chạy và toàn bộ test session/CSRF/rate-limit |
| D5 | Migration: giữ `database/migrations/*.up/down.sql` + `bin/migrate.php` hay chuyển sang migration Laravel? | **Giữ SQL**, chỉ bọc lệnh artisan `cinema:migrate` | Schema đã chốt và có test up/down |
| D6 | View: giữ PHP view thuần hay chuyển Blade? | **Giữ ở L4**, đổi Blade theo từng trang ở L7 (tùy chọn) | Laravel render được `.php` view; Blade không bắt buộc |
| D7 | Worker/scheduler (`bin/*.php`) | Bọc thành lệnh artisan ở L6; compose service đổi `command` | Giữ logic, chỉ đổi điểm vào |

Mọi task dưới đây giả định D3–D7 theo cột "Đề xuất". Nếu người dùng chọn khác thì phải viết lại phase tương ứng.

## Global Constraints

- Không đổi schema DB, không thêm migration trong L1–L6.
- `app/Services/**`, `app/Models/**`, `app/Contracts/**` không sửa logic. Chỉ được sửa import/namespace nếu bắt buộc.
- Cookie `cinema_session`, field `_csrf_token`, header `X-CSRF-Token`: giữ nguyên tên và ngữ nghĩa (`config/app.php`).
- `ini_set('zend.exception_ignore_args', '1')` vẫn là câu lệnh đầu tiên của `public/index.php` (F1c D8).
- Guard `CINEMA_APP_KEYS` vẫn trả 503 trước khi dựng DB ở production (F1c D4).
- API (`/api/*`) 404/405 vẫn trả JSON + `Cache-Control: no-store` (F6, commit a6a05a8).
- Route fake payment không tồn tại khi `CINEMA_APP_ENV=production`.
- Config cũ ở `config/*.php` và `routes/web.php` **giữ nguyên chỗ** cho tới L6. Laravel dùng `config/laravel/` và `routes/laravel.php`, để 61 file đang `require config/*.php` không phải sửa.
- Không dùng middleware group `web` mặc định của Laravel (EncryptCookies, StartSession, ValidateCsrfToken, TrimStrings, ConvertEmptyStringsToNull). Dùng group `cinema` tự khai báo.
- Lệnh PHP/Composer/test chỉ chạy trong container (`compose.verify.yaml` cho test).

## Review Focus

1. **Cookie bị Laravel mã hóa.** Nếu `EncryptCookies` lọt vào pipeline, cookie `cinema_session` cũ không còn đọc được và mọi người dùng bị đăng xuất. Test `LaravelBridgeTest::test_legacy_session_cookie_is_read_unencrypted` (L3).
2. **Input bị biến đổi.** `TrimStrings` hoặc `ConvertEmptyStringsToNull` sẽ đổi kết quả validation (chuỗi rỗng → null, khoảng trắng bị cắt). Test `test_post_body_reaches_controller_unmodified` (L2).
3. **Trang lỗi Laravel lộ trace hoặc giá trị env** khi `APP_DEBUG` lệch với `CINEMA_APP_ENV`. Test `test_production_exception_renders_generic_503_without_trace` (L2).
4. **IP client sai** sau khi qua `TrustProxies` (rate limit đếm sai người). Test `test_client_ip_matches_remote_addr` (L3).
5. **Hai kết nối DB song song** (PDO cũ và kết nối Laravel) làm transaction không bao trùm nhau. Quy tắc: L1–L6 không dùng `DB::` facade hay Eloquent. Test `test_no_laravel_db_connection_opened_per_request` (L2).

---

## Ước lượng

| Phase | Nội dung | Ngày công |
|---|---|---|
| L0 | Chốt D1–D7, sửa tài liệu | 0,5 |
| L1 | Cài Laravel cạnh code cũ | 2–3 |
| L2 | Bridge fallback → Router cũ | 2 |
| L3 | Session/CSRF/RBAC/rate-limit thành middleware | 2–3 |
| L4 | Chuyển 53 route theo 6 nhóm | 8–10 |
| L5 | Worker/scheduler/migrate thành lệnh artisan | 2 |
| L6 | Gỡ `app/Core` HTTP, dọn config/routes cũ | 2–3 |
| L8 | Nghiệm thu, review toàn nhánh | 2 |
| **Tổng** | | **≈ 21–26 ngày (4,5–6 tuần)** |
| L7 (tùy chọn) | Eloquent / Blade / migration Laravel | +2–4 tuần |

---

## L0 — Chốt quyết định và tài liệu (chỉ docs)

**Files:** Modify `AGENTS.md` (mục 1, 2, 3.2), `docs/requirements.md` (mục 2), `docs/architecture.md`, `TASKS.md`, `HANDOFF.md`.

- [x] Ghi D1–D7 đã chốt vào `docs/requirements.md` (Q19 ở mục 7.1; sửa mục 2, mục 6, mục 7.4).
- [x] Sửa `AGENTS.md` mục 1 (kiến trúc đang chuyển dần) và mục 2 (thư mục Laravel từ L1). Mục 3.2 không cần sửa.
- [x] Thêm ghi chú cập nhật vào `docs/architecture.md`.
- [x] Thêm Giai đoạn 14 (14.0–14.8) vào `TASKS.md`; snapshot Phiên 76 vào `HANDOFF.md`.
- [ ] Commit (chờ người dùng duyệt): `docs: approve laravel migration decisions (Q19, L0)`.

## L1 — Cài Laravel cạnh code cũ (app vẫn chạy 100% bằng code cũ)

**Files:**
- Create: `artisan`, `bootstrap/app.php`, `bootstrap/providers.php`, `bootstrap/cache/.gitignore`, `config/laravel/{app,logging,view,cache}.php`, `routes/laravel.php`, `routes/console.php`, `app/Providers/AppServiceProvider.php`, `storage/framework/{cache,views}/.gitignore`
- Modify: `composer.json` (thêm `laravel/framework`, nâng `phpunit/phpunit` theo yêu cầu Laravel), `composer.lock`, `.gitignore`, `compose.yaml` + `compose.verify.yaml` (env `APP_KEY`, `APP_ENV`, `APP_DEBUG` suy ra từ `CINEMA_APP_ENV`)
- Test: `tests/Unit/Laravel/BootstrapTest.php`

**Interfaces:**
- Produces: `bootstrap/app.php` trả `Illuminate\Foundation\Application` đã gọi `useConfigPath(base_path('config/laravel'))`, `withRouting(web: base_path('routes/laravel.php'))`, và khai báo middleware group `cinema` (rỗng ở L1).

- [ ] **Step 1:** Trong container, tạo skeleton Laravel ở thư mục tạm **ngoài repo** (`/tmp/lv`), chỉ chép các file trong danh sách Create. Không chép đè `app/`, `config/*.php`, `routes/web.php`, `public/`, `tests/`, `phpunit.xml`.
- [ ] **Step 2:** Viết test fail `BootstrapTest::test_laravel_boots_with_custom_config_path` (assert `config('app.timezone') === 'Asia/Ho_Chi_Minh'` và `app()->configPath()` kết thúc bằng `config/laravel`), cùng `test_legacy_config_untouched` (assert `(require base/config/app.php)['session']['cookie_name'] === 'cinema_session'`).
- [ ] **Step 3:** Chạy `docker compose -f compose.verify.yaml exec app vendor/bin/phpunit tests/Unit/Laravel` → FAIL (chưa có `bootstrap/app.php`).
- [ ] **Step 4:** `composer require laravel/framework` trong container; nâng PHPUnit; tạo các file Create. Xác minh `useConfigPath` có trong bản Laravel đã cài (grep `vendor/laravel/framework/src/Illuminate/Foundation/Application.php`). Nếu không có, dừng lại và báo người dùng.
- [ ] **Step 5:** Chạy `php -m` trong container để kiểm extension Laravel cần (mbstring, xml, tokenizer, ctype, openssl, fileinfo). Thiếu extension nào thì thêm vào `docker/php/Dockerfile`.
- [ ] **Step 6:** Chạy `tests/Unit/Laravel` → PASS. Chạy **toàn bộ** suite `unit` + `integration` → số test pass phải bằng baseline đo trước Step 1 (ghi baseline vào HANDOFF). Lần nâng PHPUnit có thể làm lộ deprecation; sửa trong test, không tắt `failOnWarning`.
- [ ] **Step 7:** `public/index.php` **chưa đổi**; web vẫn chạy code cũ. Commit: `build: add laravel framework alongside legacy mvc`.

## L2 — Bridge: Laravel làm front controller, mọi route rơi về Router cũ

**Files:**
- Create: `app/Http/LegacyBridge.php`, `app/Http/Middleware/CinemaBootGuard.php`
- Modify: `public/index.php`, `bootstrap/app.php` (exception rendering), `routes/laravel.php`
- Test: `tests/Integration/Laravel/LaravelBridgeTest.php`

**Interfaces:**
- Produces: `LegacyBridge::handle(Illuminate\Http\Request $request): Symfony\Component\HttpFoundation\Response`. Hàm này dựng `App\Core\Request` từ request Laravel (method, path, query, post, headers, cookies, raw body, `REMOTE_ADDR`), require `routes/web.php` với `Router` + `AppContext` như `public/index.php` cũ, dispatch, rồi chuyển `App\Core\Response` (status, headers, body) và cookie mà AppContext phát ra thành response Laravel.
- `routes/laravel.php`: `Route::fallback([LegacyBridge::class, 'handle'])`, áp cho mọi method (dùng `Route::any('{any}', …)->where('any', '.*')` nếu `fallback` chỉ bắt GET).

- [ ] **Step 1: Test fail.** Các test trong `LaravelBridgeTest` gửi request qua kernel Laravel (`$app->handleRequest`) và so với kết quả của `public/index.php` cũ trên cùng request:
  - `test_home_renders_same_html_as_legacy`
  - `test_api_unknown_path_returns_json_404_no_store` (body `{"error":...}`, header `Cache-Control: no-store`)
  - `test_api_wrong_method_returns_json_405_with_allow`
  - `test_post_body_reaches_controller_unmodified` (gửi `name="  "` và `note=""`; controller nhận đúng `"  "` và `""`)
  - `test_production_exception_renders_generic_503_without_trace`
  - `test_missing_app_keys_in_production_returns_503_before_db` (dùng `tests/Support/front_controller_runner.php`)
  - `test_no_laravel_db_connection_opened_per_request` (`DB::getConnections() === []` sau request)
- [ ] **Step 2:** Chạy test → FAIL.
- [ ] **Step 3:** Viết `LegacyBridge`. `public/index.php` mới: dòng đầu là `ini_set('zend.exception_ignore_args','1')`, rồi tới guard `TokenVault::checkBoot` (giữ nguyên khối hiện tại), rồi `require bootstrap/app.php` → `handleRequest(Request::capture())`. Cấu hình exception Laravel: production render trang 503 tĩnh hiện có, không gọi trang debug.
- [ ] **Step 4:** Chạy `LaravelBridgeTest` → PASS. Chạy toàn suite → bằng baseline. Chạy các smoke `tests/Support/smoke_b*.sh` trên verify stack.
- [ ] **Step 5:** Commit: `feat(laravel): route all requests through legacy router via fallback bridge`.

## L3 — Session, CSRF, RBAC, rate limit thành middleware Laravel

**Files:**
- Create: `app/Http/Middleware/{LoadCinemaSession,VerifyCinemaCsrf,EnforceRole,CinemaRateLimit}.php`, `app/Providers/CinemaServiceProvider.php` (bind `Database` và `AppContext` theo phạm vi request với `scoped()`)
- Modify: `bootstrap/app.php` (group `cinema` = LoadCinemaSession → VerifyCinemaCsrf → CinemaRateLimit, cùng thứ tự với hook `before` ở `routes/web.php:226`), `bootstrap/providers.php`
- Test: `tests/Integration/Laravel/CinemaMiddlewareTest.php`

**Interfaces:**
- Consumes: `AppContext` (`sessionManager`, `csrf`, `auth`, `rateLimit`, `permissions`), `RoleMiddleware` cũ.
- Produces: middleware alias `cinema.session`, `cinema.csrf`, `cinema.role:<permission>`, `cinema.throttle:<bucket>`. Mỗi middleware chỉ gọi lại logic hiện có trong AppContext và Services, không chép lại logic. Cookie phát ra đúng một lần ở cuối pipeline (3 trạng thái `COOKIE_NONE/SET/CLEAR`).

- [ ] **Step 1: Test fail** (route thử khai báo trong test, gắn group `cinema`):
  - `test_legacy_session_cookie_is_read_unencrypted`
  - `test_get_form_without_cookie_issues_guest_session`
  - `test_post_without_session_returns_403_and_no_guest_created`
  - `test_post_with_wrong_csrf_returns_403_before_rate_limit_counts`
  - `test_logout_cookie_clear_wins_over_set`
  - `test_session_storage_error_returns_503_not_new_guest` (inject `FaultInjectingPdo`)
  - `test_client_ip_matches_remote_addr`
  - `test_health_route_does_not_load_session`
- [ ] **Step 2:** Chạy → FAIL. **Step 3:** Viết các middleware. **Step 4:** Chạy → PASS, toàn suite bằng baseline.
- [ ] **Step 5:** Commit: `feat(laravel): wrap session csrf rbac rate-limit as middleware`.

## L4 — Chuyển route theo nhóm (6 batch, mỗi batch một commit)

Mỗi batch làm theo cùng một mẫu:

1. Khai báo route trong `routes/laravel.php` với middleware như route cũ. **Xóa** route tương ứng khỏi `routes/web.php` trong cùng commit để không có hai đường cho một path.
2. Đổi controller của nhóm sang `__invoke`/method nhận `Illuminate\Http\Request` và trả `Illuminate\Http\Response|JsonResponse|RedirectResponse`. Constructor nhận dependency qua container (`CinemaServiceProvider` bind các Service bằng `Database` scoped).
3. Đổi test route của nhóm (đang dùng `Request::forTest` hoặc `require routes/web.php`) sang HTTP test của Laravel (`$this->get/post/postJson`), **giữ nguyên assertion** về status, JSON và header. Test service/model chỉ dùng DB (~61 file) không đổi.
4. Chạy test của nhóm, rồi toàn suite, rồi smoke tay trên `http://localhost:8080`.

| Batch | Nhóm | Controller | Test route cần đổi (ví dụ) |
|---|---|---|---|
| L4a | Public: health, home, showtimes, concession | Health, Home, Showtime, Concession | `tests/Unit/Controllers/*`, `Integration/Home` |
| L4b | Auth: register/login/logout | Auth | `Integration/Auth/*` |
| L4c | Hold, booking, checkout | Hold, Booking, Checkout | `Integration/Hold/HoldApiTest.php`, `HoldIdempotencyApiTest.php`, `Integration/Booking/*` |
| L4d | Payment (pay, status, return, fake, VNPay nếu đã có) | Payment | `Integration/Payment/PaymentRoutesTest.php` |
| L4e | Account, guest view, vé, staff check-in | AccountBooking, GuestBooking, StaffCheckin | `AccountBookingRoutesTest`, `GuestBookingViewRoutesTest`, `StaffCheckinRoutesTest` |
| L4f | Admin movie, room, showtime (API + page) | 6 Admin*Controller | `Integration/Admin/*` (gồm `AdminRouteGuardTest`) |

Test bắt buộc thêm ở batch nào cũng có: `test_<group>_routes_absent_from_legacy_router` (assert `Router::getRoutes()` của `routes/web.php` không còn path của nhóm).
Riêng L4d có thêm: `test_fake_payment_routes_absent_in_production`.

View: controller gọi `App\Core\View` cũ để render `app/Views/*.php`, rồi bọc kết quả trong `response($html)`. Đổi Blade thuộc L7.

## L5 — Worker, scheduler, migrate, seed thành lệnh artisan

**Files:** Create `app/Console/Commands/{CinemaMigrate,CinemaSeed,CinemaWorker,CinemaScheduler,ExpireHolds,ExpireBookings,ReconcilePayments}.php`. Modify `compose.yaml`, `compose.verify.yaml` (`command: ["php","artisan","cinema:worker","outbox"]`, …). Giữ `bin/*.php` làm wrapper gọi `artisan` cho tới L6.

- [ ] Test fail: `tests/Integration/Hold/SchedulerCliTest.php` và `OutboxWorkerTest.php` chạy qua `php artisan …` cho exit code và output bằng bản `bin/` cũ.
- [ ] Mỗi command chỉ gọi lại hàm trong `bin/lib` hoặc Services; không chép logic. Cờ an toàn của `migrate_safety.php` giữ nguyên.
- [ ] Đổi `command` trong compose: cần người dùng duyệt và **không** `down -v`. Áp dụng bằng `up -d --no-deps <svc>` (theo memory về compose recreate).
- [ ] Commit: `feat(laravel): expose workers and scheduler as artisan commands`.

## L6 — Gỡ code nền cũ

**Files:** Delete `app/Core/{Router,Request,Response}.php`, `app/Http/LegacyBridge.php`, `routes/web.php` (đã rỗng sau L4), `tests/Unit/Core/{RouterTest,RouterBeforeHookTest,RequestTest,ResponseTest}.php`. Chuyển `config/*.php` cũ vào `config/laravel/cinema/*.php` và sửa 61 caller sang `config('cinema.app.…')`, hoặc giữ nguyên chỗ nếu người dùng muốn ít churn. Giữ `Database`, `Model`, `SessionManager`, `Permissions`, `View`, `ExceptionSummary`, `AppContext` vì Services và middleware còn dùng.

- [ ] Grep xác nhận không còn tham chiếu `App\Core\Router|Request|Response` ngoài file bị xóa.
- [ ] Toàn suite pass (baseline trừ đi số test của file đã xóa, ghi rõ con số).
- [ ] Commit: `refactor(laravel): remove legacy router request response`.

## L7 — Tùy chọn, mỗi mục cần duyệt riêng

- Blade cho từng trang (`app/Views/*.php` → `resources/views/*.blade.php`).
- Eloquent cho model chỉ đọc (Movie, Room, Seat) trước; **không** đổi model có lock (SeatHold, ShowtimeSeat, IdempotencyKey, PaymentTransaction) khi chưa có plan riêng.
- Migration Laravel bọc file SQL.

## L8 — Nghiệm thu

- [ ] Toàn suite `unit` + `integration` + `phpunit.destructive.xml` + jsdom JS trên verify stack, dán output thật.
- [ ] Smoke tay: đặt vé guest → giữ ghế → checkout → fake pay → vé/QR → check-in; admin tạo suất chiếu.
- [ ] Codex review toàn nhánh (read-only), xử lý finding qua skill `receiving-code-review`.
- [ ] Cập nhật `HANDOFF.md`, `TASKS.md`, `docs/architecture.md`.
