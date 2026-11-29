# Chuyển cinema_booking sang Laravel đầy đủ — Implementation Plan (roadmap)

> **Cho agent thực thi:** làm theo AGENTS.md mục 6.2 (Claude Code/Sol là writer, Codex review read-only). Mỗi phase có **plan batch riêng** (skill `writing-plans`) trước khi code; mỗi batch là một nhánh `feature/laravel-<phase>`. Lệnh Docker/Composer/PHPUnit/DB/Git cần người dùng duyệt **trong lượt đó**. Steps dùng checkbox (`- [ ]`).
> **Trạng thái:** ĐÃ DUYỆT (23/11/2026). Quyết định gốc: **Laravel thật** (Eloquent, Blade, Auth, CSRF, validation, queue, scheduler) và **chuyển ngay** (tạm dừng M3–M9, làm tiếp chúng trên Laravel). Người dùng duyệt **toàn bộ E1–E10** theo cột "Đề xuất" (ghi ở `docs/requirements.md` Q19). P0 ✅. Tiếp theo: plan batch P1. Plan này **thay thế** `docs/plans/2026-11-23-laravel-migration-roadmap.md` (bản "chỉ vỏ HTTP").

**Goal:** Ứng dụng chạy hoàn toàn trên Laravel và dùng tính năng chuẩn của framework, giữ nguyên hành vi nghiệp vụ đã có test (giữ ghế, booking, payment fake, vé/QR/email, check-in, admin). Sau đó làm tiếp M3–M9 trên Laravel.

**Architecture:** Laravel được cài vào đúng repo. Trong lúc chuyển, `Route::fallback` đưa các route chưa chuyển về Router cũ, nên app luôn chạy được. Chuyển theo module dọc: mỗi module viết lại thành Eloquent model + Service (giữ tên service và tên exception hiện có) + FormRequest + controller Laravel + Blade, và port test của module đó trong cùng batch. Schema giữ nguyên và được nạp làm baseline migration của Laravel. Phase cuối gỡ toàn bộ `app/Core`, `bin/`, `routes/web.php` cũ.

**Tech Stack:** PHP 8.4.13 + Apache mod_php (giữ image), MySQL 8.4.11, Laravel bản major mới nhất hỗ trợ PHP 8.4 (pin ở P1), Eloquent, Blade, Laravel Auth (session guard), database session/cache/queue driver, Laravel Mail (Symfony Mailer), Laravel HTTP client, PHPUnit theo yêu cầu Laravel, jQuery + Bootstrap 5.3.3 (giữ).

**Spec:** Quyết định của người dùng trong phiên 2026-11-23 ("dùng laravel, lên plan đi"; chọn "Laravel thật" + "chuyển ngay"). Hành vi phải giữ = bộ test hiện có (`tests/`, khoảng 1.700 test) + `docs/requirements.md` mục 7 + `docs/integration-plan.md` mục 4.

---

## 0. Quyết định cần duyệt (E1–E10)

| # | Câu hỏi | Đề xuất | Lý do / hệ quả |
|---|---|---|---|
| E1 | Session của guest đang neo vào `user_sessions.id` (FK từ `seat_holds.session_id`, `bookings.session_id`) | Dùng **session `database` driver của Laravel** (bảng `sessions` mới). **Giữ `user_sessions` làm bảng "visitor"**: Laravel session lưu `visitor_id`; middleware `EnsureVisitor` tạo row khi cần (`sid_hash` = 32 byte ngẫu nhiên) | Không phải sửa FK hay schema cũ. Logout thì `invalidate()` session và đặt `revoked_at` cho visitor, giống hành vi hiện tại |
| E2 | CSRF | Dùng **CSRF của Laravel** (`@csrf` → field `_token`, header `X-CSRF-TOKEN`). Sửa 2 file JS/view đang dùng `_csrf_token`/`X-CSRF-Token`. IPN/webhook nằm ngoài CSRF | Đúng chuẩn Laravel. Token cũ mất hiệu lực khi deploy (chấp nhận được ở môi trường đồ án) |
| E3 | Đăng nhập và mật khẩu | **Laravel Auth session guard**, `User::getAuthPasswordName()` = `password_hash`. Hash hiện có là bcrypt từ `password_hash()`, Laravel `Hash::check` đọc được. Giữ logic khóa tài khoản (`users.status`) trong `AuthService` | Không bắt người dùng đặt lại mật khẩu |
| E4 | RBAC | Gate/Policy + middleware `can:`. `config/permissions.php` chuyển thành `config/cinema/permissions.php`, Gate đọc bảng này | Giữ ma trận quyền và test `PermissionMatrixTest` |
| E5 | Rate limit | `RateLimiter` của Laravel, cache store `database` (bảng `cache` mới). Bảng `auth_rate_limits` để nguyên, ngừng dùng (không xóa dữ liệu, AGENTS 3.4) | Thay code tự viết bằng tính năng framework |
| E6 | Migration | Baseline: `php artisan schema:dump` từ DB đã chạy 001–009 → `database/schema/mysql-schema.sql`. Thay đổi schema mới là migration Laravel (PHP). `bin/migrate.php` và file `.up/.down.sql` giữ lại để tra cứu tới P11 | Không viết lại 9 migration. DB đang có dữ liệu chỉ cần đánh dấu baseline, không chạy lại |
| E7 | Outbox email | Thay `outbox_messages` + `bin/worker.php` bằng **queue `database` driver** (bảng `jobs`, `failed_jobs`). Job được dispatch **bên trong** `DB::transaction` trên cùng connection `mysql`, nên commit cùng đơn. M7d "mail chết + resend" dùng `failed_jobs` + `queue:retry` | "Laravel thật". Rủi ro: không được bật `after_commit` theo cách làm mất đảm bảo trên. Có test riêng (Review Focus 3) |
| E8 | HTTP ra ngoài (VNPay/payOS/MoMo/TMDB) | **Laravel HTTP client** (`Http::`, kéo theo Guzzle). Sửa Q8 ("không Guzzle") | `Http::fake()` giúp test cổng thanh toán dễ hơn |
| E9 | Giữ lại không đổi | `TokenVault` (sodium, `CINEMA_APP_KEYS`), `PaymentGateway` contract, `chillerlan/php-qrcode`, quy tắc pricing | Đây là logic miền, không phải phần framework thay thế |
| E10 | Test | Port test theo module, **giữ nguyên assertion**. Không dùng `RefreshDatabase`/`DatabaseTransactions` cho test race; giữ cách fixture + dọn theo id hiện có. Worker process trong `tests/Support/*_worker.php` boot Laravel qua `bootstrap/app.php` | Test race cần nhiều connection thật; bọc transaction sẽ làm test sai |

## Global Constraints

- **Đóng băng tính năng:** không làm M3–M9 cho tới khi P11 xong. Bug fix trên `main` cũ chỉ khi người dùng yêu cầu.
- Không đổi bảng/cột/constraint hiện có. Chỉ **thêm** bảng của framework: `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`.
- Cột thời gian là `DATETIME(6)`: base model `App\Models\Model` đặt `$dateFormat = 'Y-m-d H:i:s.u'`. Tiền là VND số nguyên, cast `integer`, không dùng float.
- Collation khớp schema: `utf8mb4` / `utf8mb4_0900_ai_ci` trong `config/database.php`.
- Múi giờ: giữ quy ước lưu trữ hiện tại. P1 đọc `Database`/`config/app.php`/JS chuyển giờ để xác định DB đang lưu UTC hay giờ VN, rồi mới đặt `config('app.timezone')` và `DB` timezone.
- Mọi truy vấn có `FOR UPDATE`/`FOR SHARE` (57 chỗ trong 23 file) phải chuyển sang `lockForUpdate()`/`sharedLock()` **trong cùng transaction và theo cùng thứ tự khóa**. UPDATE có điều kiện phải giữ kiểm tra số dòng bị ảnh hưởng.
- Hành vi bảo mật cũ giữ nguyên:
  - `zend.exception_ignore_args=1`;
  - guard `CINEMA_APP_KEYS` → 503 ở production;
  - log không ghi query string/Referer (F1c D9);
  - `/api/*` 404/405 trả JSON + `Cache-Control: no-store` (F6);
  - route fake payment không tồn tại khi production.
- `APP_DEBUG` suy ra từ `CINEMA_APP_ENV` (production ⇒ false). `APP_KEY` chỉ có trong env/`.env`, không commit.
- Bootstrap 5 + jQuery + CSS/JS hiện có giữ nguyên. View chuyển sang Blade nhưng giữ markup, class và `aria-*`.
- Lệnh PHP/Composer/test chạy trong container. Test chạy trên verify stack (`compose.verify.yaml`).

## Review Focus

1. **Khóa ghế khi giữ chỗ đồng thời.** Hai request giữ cùng ghế thì đúng một request thắng; không được có hai `seat_holds` active cho một `showtime_seat`. Port nguyên các test race của Hold/Booking (process thật) trong P7. Test: `HoldRaceTest::test_two_processes_same_seat_exactly_one_wins`.
2. **Mất microsecond `DATETIME(6)`** khi Eloquent ghi và đọc (lỗi đã gặp ở Phiên 47). Test: `ModelDatetimeTest::test_datetime6_round_trip_keeps_microseconds` (P3).
3. **Email gửi cho đơn đã rollback, hoặc mất email cho đơn đã commit.** Test trong P8: `PaymentConfirmQueueTest::test_job_absent_when_confirm_transaction_rolls_back` và `test_job_present_after_commit`.
4. **Guest mất quyền với đơn sau khi đăng nhập** (session regenerate làm rơi `visitor_id`). Test trong P4: `VisitorSessionTest::test_login_keeps_guest_holds_and_bookings`.
5. **IPN/webhook bị chặn bởi CSRF hoặc session middleware**, hoặc ngược lại API nội bộ bị bỏ CSRF. Test trong P8: `PaymentRoutesTest::test_ipn_accepts_without_csrf_and_without_session_cookie` và `CsrfCoverageTest::test_every_post_route_except_ipn_requires_csrf` (duyệt `Route::getRoutes()`).

---

## Phase và ước lượng

| Phase | Nội dung | Ngày công |
|---|---|---|
| P0 | Chốt E1–E10, sửa docs, đóng băng tính năng | 0,5 |
| P1 | Cài Laravel, bridge fallback về Router cũ, cấu hình nền | 3 |
| P2 | Baseline schema, bảng framework, seeder Laravel | 2 |
| P3 | 29 Eloquent model + quan hệ + cast + model test | 4 |
| P4 | Identity: Auth, visitor session, CSRF, RBAC, rate limit, layout Blade | 6 |
| P5 | Public: home, phim, suất chiếu, sơ đồ ghế, concession | 3 |
| P6 | Admin catalog: phim, phòng/ghế, suất chiếu (tạo/sửa/publish/hủy) | 6 |
| P7 | Hold, idempotency, booking, checkout, pricing | 7 |
| P8 | Payment core + fake gateway, vé, access token, queue email + Mailable | 7 |
| P9 | Vé của tôi, guest link, staff check-in | 3 |
| P10 | Scheduler + command (expire holds/bookings, reconcile), compose | 2 |
| P11 | Gỡ code cũ, full suite, Codex review toàn nhánh, cập nhật docs | 3 |
| **Tổng** | | **≈ 46 ngày công (8–10 tuần)** |

Sau P11, làm tiếp M3 → M4 → M6 → M7 → M8 → M9 trên Laravel theo roadmap cũ, với interface Laravel (P0 cập nhật roadmap cho khớp).

---

## P0 — Quyết định và tài liệu (chỉ docs)

**Files:** `docs/requirements.md` (sửa Q19: D2 = chuyển ngay; D3–D7 thay bằng E1–E10; sửa Q8 theo E8), `AGENTS.md` (mục 1–3: Laravel; mục 3.2 MVC theo Laravel; mục 5 thêm lệnh `php artisan`), `docs/architecture.md`, `TASKS.md` (viết lại Giai đoạn 14 thành P0–P11; đánh dấu 9.5–13.9 là "chờ Giai đoạn 14"), `HANDOFF.md`, `docs/plans/2026-11-23-laravel-migration-roadmap.md` (ghi "bị thay thế").

- [x] Ghi E1–E10 đã duyệt. **Done khi:** `grep -n "Q19" docs/requirements.md` thấy dòng mới có E1–E10.
- [x] Sửa `requirements.md` (mục 2, 6, Q8, Q10, Q19, 7.4, critical path), `AGENTS.md` (mục 1, 2, 3.2, thêm 5.2a), `architecture.md`, `TASKS.md` (Giai đoạn 14 = 14.0–14.11, đóng băng M3–M9), `HANDOFF.md`.
- [x] Plan strangler được ghi là bị thay thế.
- [ ] Commit (người dùng duyệt): `docs: switch to full laravel migration plan`.

## P1 — Cài Laravel và bridge

**Files:** Create `artisan`, `bootstrap/{app,providers}.php`, `app/Providers/AppServiceProvider.php`, `app/Http/LegacyBridge.php`, `config/{app,auth,cache,database,logging,mail,queue,session,view}.php` (Laravel), `config/cinema/*.php` (chuyển từ `config/{app,payment,permissions,scheduler,mail}.php` cũ), `routes/web.php` (Laravel), `routes/legacy.php` (đổi tên từ `routes/web.php` cũ), `resources/views/`, `storage/framework/*`. Modify `composer.json`, `public/index.php`, `phpunit.xml`, `compose*.yaml` (env `APP_KEY`, `APP_ENV`, `APP_DEBUG`), `.gitignore`, khoảng 61 file đang `require config/*.php` (đổi sang `config/cinema/*.php`) và khoảng 26 test đang `require routes/web.php` (đổi sang `routes/legacy.php`). Test: `tests/Feature/Laravel/BootTest.php`.

**Interfaces — Produces:**
- `LegacyBridge::handle(Illuminate\Http\Request): Symfony\Component\HttpFoundation\Response`, gắn qua `Route::fallback` với mọi method.
- `config('cinema.app.*')`, `config('cinema.payment.*')`, `config('cinema.permissions')`.

- [ ] Đo baseline full suite (unit + integration + destructive + jsdom) **trước khi đổi**; ghi con số vào HANDOFF.
- [ ] Test fail:
  - `BootTest::test_home_via_laravel_equals_legacy_html`
  - `test_api_404_json_no_store`
  - `test_api_405_json_with_allow`
  - `test_missing_app_keys_production_503`
  - `test_debug_off_in_production_no_trace`
  - `test_post_body_unmodified_through_bridge` (`"  "` và `""` giữ nguyên trong bridge; TrimStrings chỉ áp cho route Laravel)
- [ ] Cài, chuyển config, đổi tên route cũ, viết bridge. Xác minh extension (`php -m`) và múi giờ (Global Constraints).
- [ ] Test PASS; full suite = baseline. Commit `build(laravel): install framework with legacy fallback bridge`.

## P2 — Schema baseline và bảng framework

**Files:** Create `database/schema/mysql-schema.sql` (từ `schema:dump`), migration Laravel cho `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`; `database/seeders/{DatabaseSeeder,RoleSeeder,DevCatalogSeeder}.php` (thay `database/seeds/dev` + `bin/seed.php`). Test: `tests/Feature/Database/BaselineTest.php`.

- [ ] Test fail:
  - `test_fresh_migrate_equals_legacy_schema`: so `SHOW CREATE TABLE` của 29 bảng giữa DB tạo bằng `migrate:fresh` và DB tạo bằng `bin/migrate.php`;
  - `test_existing_db_marks_baseline_without_rerun`;
  - `test_seeders_idempotent_twice`.
- [ ] Làm, test PASS. Đánh dấu baseline trên DB dev/verify **cần người dùng duyệt** (ghi DB). Commit `feat(db): laravel schema baseline and framework tables`.

## P3 — Eloquent models

**Files:**
- Create `app/Models/Model.php` (base: `$dateFormat`, `$guarded = []` chỉ dùng nội bộ) và **25 model** Eloquent, cùng `app/Models/UtcPivot.php` và trait `app/Models/Concerns/UsesUtcDatetimes.php`. Plan P3 Q-P3-1: 2 pivot đi qua `UtcPivot`; `auth_rate_limits`/`outbox_messages` không có model. Model mới **thay** model PDO cùng tên; model PDO cũ chuyển sang `app/Legacy/Models/` cho tới khi module của nó được port.
- Modify `app/Legacy/**` (namespace `App\Legacy\…`) và caller của chúng.
- Test: `tests/Feature/Models/*`.

**Interfaces — Produces:** quan hệ theo FK của schema, ví dụ `Showtime::seats(): HasMany<ShowtimeSeat>`, `Booking::items()`, `Booking::tickets()`, `SeatHold::showtimeSeats()` (số nhiều, vì một hold giữ nhiều ghế), `User::roles(): BelongsToMany<Role>` (pivot `user_roles`). Enum trạng thái là PHP backed enum trong `app/Enums/`, **6 enum** (BookingStatus, HoldStatus, PaymentStatus, ShowtimeStatus, TicketStatus, cộng ShowtimeSeatStatus theo Q-P3-2), lấy giá trị từ các `CHECK` trong schema. Danh sách quan hệ đầy đủ ở plan P3 Task 3.

- [x] Test fail:
  - `ModelDatetimeTest::test_datetime6_round_trip_keeps_microseconds`
  - `EnumCheckConstraintTest::test_enum_cases_equal_check_constraint_values` (đọc `information_schema.CHECK_CONSTRAINTS`)
  - Thay cho "mỗi model có `test_relations_resolve`" (Q-P3-7): `SchemaCoverageTest` kiểm **ánh xạ** cho cả 25 model (bảng, FK↔`BelongsTo`, cast, hidden, guarded, timestamps). `RelationDataTest` chạy **truy vấn thật** trên một chuỗi fixture, phủ các quan hệ mà chuỗi đó chạm tới. Các quan hệ còn lại chỉ kiểm ánh xạ; module P4–P9 sẽ có test truy vấn riêng.
- [x] Làm, test PASS. Commit theo task: `04d1931`, `d4f8b51`, `a50ff4b`, docs `ad1bc03`. **Full suite tại `a50ff4b`:** unit 625/1549, feature 69/535, integration 1694/33615, destructive 17/2388 (disposable), jsdom 9/9. **Bản sửa sau review toàn nhánh (`UtcPivot`)** chỉ chạy Models 33/419, feature 69/539, unit 625/1549; không chạy lại integration và destructive. Chi tiết ở plan `docs/plans/2026-11-25-laravel-p3-eloquent-models.md`.

## P4 — Identity

**Files:**
- Create:
  - `app/Http/Middleware/EnsureVisitor.php`
  - `app/Services/VisitorService.php` (`current(): ?UserSession`, `ensure(): UserSession`, `revoke(): void`)
  - `app/Http/Controllers/Auth/{Login,Register,Logout}Controller.php`
  - `app/Http/Requests/Auth/*`
  - `app/Providers/AuthServiceProvider.php` (Gate từ `config/cinema/permissions.php`)
  - `resources/views/layouts/main.blade.php`, `resources/views/auth/*.blade.php`
  - `app/Legacy/LegacyContextAdapter.php`: route cũ đọc user và visitor từ Laravel session.
- Modify: `public/assets/js/*` (CSRF header), `AuthService` (rewrite trên Eloquent, giữ exception).
- Test: port `tests/Integration/Auth/*`, `Security/*`, `PermissionMatrixTest`.

- [x] Test fail (thêm vào bộ port):
  - `VisitorSessionTest::test_login_keeps_guest_holds_and_bookings`
  - `test_logout_revokes_visitor_and_invalidates_session`
  - `test_post_without_csrf_419_or_403` (giữ mã lỗi hiện tại; nếu khác thì ghi quyết định)
  - `test_locked_account_cannot_login`
  - `test_login_throttle_by_email_and_ip`
  - `test_legacy_routes_see_laravel_auth_user`
- [x] Làm. Từ đây toàn app dùng Laravel session; `SessionManager`/`CsrfService` cũ không còn được gọi. Test PASS. Commit `feat(auth): laravel auth visitor session csrf rbac`.
  - **Đóng 26/11/2026** (`89f5337`, `35b1f6e`, `e3af03d`, `3f34d92`, `fd9a8d6`). Khác danh sách ban đầu: commit tách theo task; tên ca test và adapter theo plan chi tiết `2026-11-26-laravel-p4-identity.md`.

## P5–P9 — Port module dọc

Mỗi batch làm theo cùng một mẫu:

1. Viết lại Service trên Eloquent. Giữ tên class, method public và exception để test service port được nhanh.
2. FormRequest thay validation trong controller. Thông điệp lỗi và cấu trúc JSON lỗi giữ nguyên.
3. Controller Laravel, route trong `routes/web.php` (Laravel). Xóa route khỏi `routes/legacy.php` trong cùng commit.
4. View chuyển sang Blade (giữ markup).
5. Port test của module sang `tests/Feature/<Module>`, giữ assertion. Test race giữ process worker.
6. Xóa class cũ trong `app/Legacy/` của module. Full suite = baseline ± số test đã port (ghi rõ).

| Batch | Module | Service/route chính | Test cần port (gốc) | Test bắt buộc thêm |
|---|---|---|---|---|
| P5 | Public catalog | HomeController, Showtime seat map, Concession list | `Home/*`, `Unit/Controllers/*` | `test_public_pages_no_session_write` (`/health` không tạo session/visitor) |
| P6 | Admin catalog | AdminMovieService, AdminRoomService, ShowtimeCreator/Publisher/Updater/Canceller | `Admin/*`, `Showtime/*` (gồm race cancel–publish) | `test_admin_routes_require_admin_gate` |
| P7 | Hold/booking | HoldService, IdempotencyService (middleware `idempotent`), BookingService, PriceRuleService, HoldExpiry/BookingExpiry | `Hold/*`, `Booking/*`, `Pricing/*` | `HoldRaceTest::test_two_processes_same_seat_exactly_one_wins`, `test_idempotent_replay_same_snapshot` |
| P8 | Payment + fulfillment | PaymentService, Registry, FakeGateway, TicketIssuer, BookingAccessTokenIssuer, `SendBookingConfirmedMail` job + `BookingConfirmed` Mailable (Blade html/text) | `Payment/*`, `Outbox/*`, `Mail/*` | Review Focus 3 và 5; `test_fake_routes_absent_in_production` |
| P9 | Account/guest/check-in | BookingTicketReadService, TicketCheckinService, TicketQrRenderer | `Account/*`, `GuestView/*`, `Checkin/*` | `test_checkin_exactly_once_concurrent` |

**P5 đóng 27/11/2026** trên nhánh `feature/laravel-p5-public` (đến `55fe2ff` + docs), đã fast-forward vào `main`. unit 495, feature 432, integration 1500 (2 ca quá 15s, chạy riêng đạt), destructive 17/2388, jsdom 9/9. So baseline P4: unit −39, feature +182, integration −31. Chi tiết và ánh xạ test: `docs/plans/2026-11-26-laravel-p5-public.md`.

**P6 đóng 27/11/2026** trên nhánh `feature/laravel-p6-admin` (code đến `918f772` + docs), đã fast-forward vào `main`. 22 route admin và 6 service ghi trên connection Laravel; xóa `Legacy\Models\{Movie,Room,Seat}`. unit 495, feature 543, integration 1497 (1500 − 3 ca bỏ theo Q-P6-4; 1 ca curl timeout, chạy lại class đạt), destructive 17/2388, jsdom 9/9. Chuyển sang P7: `PriceRuleService` còn nhận `Database`; `Legacy\Models\Showtime` còn `findAdminById`, `findBookableById`, `lockById`.

**P7 đóng 27/11/2026** trên nhánh `feature/laravel-p7-booking` (code đến `4d91650` + docs), đã fast-forward vào `main` theo yêu cầu người dùng ngày 27/11, chưa push. 8 route hold/booking/checkout và service hold, idempotency, booking, expiry, pricing chạy trên connection Laravel; idempotency giữ ở controller + service, không làm middleware `idempotent` (Q-P7-6). unit 495, feature 629, integration 1541, destructive 17/2388, jsdom 9/9, smoke dev đạt. Chuyển sang P8: `PaymentService` còn PDO cũ và mượn connection qua `PdoConnection::borrow()`; `bin/expire-*` dùng `PdoConnection::reconnecting()` tới P10.

**P8 đóng 28/11/2026** trên nhánh `feature/laravel-p8-payment` (code đến `ae44c17` + docs), đã fast-forward vào `main` theo yêu cầu người dùng ngày 28/11, chưa push. 5 route thanh toán, payment core, reconciler và email (job `queue:work database` trong transaction confirm, Mailable) chạy trên Laravel; service `worker` trong compose đã đổi sớm (Q-P8-9). unit 495, feature 702, integration 1539, destructive 17/2388, jsdom 9/9, smoke dev đạt. Chuyển sang P10: phần `worker` đã xong, còn `scheduler`; `bin/expire-*` và `bin/reconcile-payments.php` dùng `PdoConnection::reconnecting()`; nếu bật `config:cache`/`optimize` phải tách cache theo service (`worker` có env mail riêng).

**P9 xong 28/11/2026** trên nhánh `feature/laravel-p9-tickets-checkin` (code đến `162707f` + docs), đã fast-forward vào `main` theo yêu cầu người dùng ngày 28/11, chưa push. "Vé của tôi", trang xem đơn bằng link của khách và staff check-in chạy trên Laravel; sáu model legacy đã xóa. Kết quả: mục "Kết quả thực thi" của plan `docs/plans/2026-11-28-laravel-p9-tickets-checkin.md`.

## P10 — Scheduler và command

**Files:**
- Create `app/Console/Commands/{ExpireHolds,ExpireBookings,ReconcilePayments}.php`.
- Modify `routes/console.php` (`Schedule::command(...)->everyThirtySeconds()->withoutOverlapping()`), `compose.yaml`, `compose.verify.yaml`:
  - `scheduler` chạy `php artisan schedule:work`;
  - `worker` chạy `php artisan queue:work --tries=… --backoff=…`, giữ số lần thử và backoff của outbox cũ.
- Test: port `Hold/SchedulerCliTest`, `test_scheduler_no_overlap_two_instances`.
- [x] Đổi compose cần duyệt; áp bằng `up -d --no-deps <svc>`, **không** `down -v`.

**P10 xong 28/11/2026** trên nhánh `feature/laravel-p10-scheduler` (code đến `a5da5e4` + docs), đã fast-forward vào `main` theo yêu cầu người dùng ngày 28/11, chưa push. `scheduler` chạy `schedule:work`; job đăng ký bằng `Schedule::exec` kèm `timeout` thay cho `Schedule::command` (image không có `pcntl`); `worker` đã đổi ở P8. Đã làm trước một phần việc P11: xóa 4 script scheduler/expire/reconcile trong `bin/` và `PdoConnection`. Kết quả và giới hạn: mục "Kết quả thực thi" của plan `docs/plans/2026-11-28-laravel-p10-scheduler-commands.md`.

## P11 — Gỡ code cũ và nghiệm thu chuyển đổi

- [x] Xóa:
  - `app/Core/*`, `app/Legacy/*`, `app/Http/LegacyBridge.php`, `routes/legacy.php`;
  - `bin/*.php` (giữ `bin/lib` nếu còn dùng; nếu không thì xóa);
  - `tests/Unit/Core/*`, `tests/Support/front_controller_runner.php` (nếu còn thì thay bằng bản Laravel).
- [x] `grep -rn "App\\\\Core\\|App\\\\Legacy" app tests routes` không còn kết quả.
- [x] Full suite + destructive + jsdom trên verify stack, **dán output thật**; smoke tay: guest đặt vé → giữ ghế → checkout → fake pay → email (Mailpit) → vé/QR → staff check-in; admin tạo và publish suất chiếu.
- [x] Codex review toàn nhánh (read-only); xử lý finding qua skill `receiving-code-review`.
- [x] Cập nhật `THIRD-PARTY-NOTICES.md` (Laravel MIT + dependency mới), README (setup bằng `artisan`), `AGENTS.md` mục 2 (cây thư mục Laravel), `HANDOFF.md`, `TASKS.md`. Mở lại M3.

**P11 xong 29/11/2026** trên nhánh `feature/laravel-p11-remove-legacy` (code đến `f1a3122` + docs), đã fast-forward vào `main` theo yêu cầu người dùng ngày 29/11, chưa push. M3 trở đi hết đóng băng. Kết quả và giới hạn: mục "Kết quả thực thi" của plan `docs/plans/2026-11-28-laravel-p11-remove-legacy.md`.
