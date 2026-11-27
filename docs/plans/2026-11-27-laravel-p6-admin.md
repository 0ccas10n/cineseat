# P6 — Admin catalog trên Laravel (phim, phòng/ghế, suất chiếu): Implementation Plan

> **Trạng thái: ĐÃ DUYỆT (27/11/2026)** — người dùng duyệt toàn bộ Q-P6-1…14 theo cột "Đề xuất" và bảng quyền một lần.
> Làm theo AGENTS.md mục 6.2 và HANDOFF "Cách làm từ P5". Steps dùng checkbox.

**Goal:** 22 route quản trị (permission `catalog.manage`) chạy trên Laravel, service viết trên connection Laravel, hành vi giữ như bộ test hiện có.

| Nhóm | Route |
|---|---|
| 5 trang | `GET /admin/{movies,rooms,showtimes,showtimes/detail,showtimes/create}` |
| 5 API phim | `GET, POST /api/admin/movies`; `GET …/detail`; `POST …/update`, `…/archive` |
| 6 API phòng | `GET, POST /api/admin/rooms`; `GET …/detail`, `…/seats`; `POST …/update`, `…/seats/update` |
| 6 API suất | `GET, POST /api/admin/showtimes`; `GET …/detail`; `POST …/publish`, `…/update`, `…/cancel` |

Không thuộc P6: `/staff/*` (P9), hold/booking/pricing (P7), thanh toán (P8), xóa Router cũ (P11).

## Đã xác minh trong source (`SOURCE_INSPECTION`, tại `58e842b`)

| # | Nội dung |
|---|---|
| V1 | Guard hiện tại (`routes/legacy.php` before-hook + `RoleMiddleware`): đăng nhập → quyền theo `config/cinema/permissions.php` → CSRF (POST/PUT/PATCH/DELETE; token từ POST body hoặc header, không nhận query). Path `/admin*`, `/api/admin*` chưa map ⇒ 403 cho cả admin. Sai method + có quyền ⇒ 405 kèm `Allow` |
| V2 | `PreventRequestForgery` của Laravel cho qua request có `Sec-Fetch-Site: same-origin` mà không cần token, bỏ qua kiểm CSRF khi chạy unit test, và đứng trước bước đăng nhập. Dùng nó cho admin sẽ đổi hành vi V1 |
| V3 | `ValidateVisitorSession` chỉ hoãn lỗi storage cho route bridge. Route Laravel ném thẳng ⇒ HTML 503, trong khi API admin hiện trả JSON 503 `service_unavailable` |
| V4 | Mã lỗi khác nhau theo route: input sai ở POST suất = 422, ở POST phim/phòng = 400, ở query = 400; trang có tham số sai = 404 fragment. Trường cấm (`PROTECTED_FIELDS`, `UPDATE_IMMUTABLE_FIELDS`) bị kiểm trước khi parse |
| V5 | Controller cũ chỉ đọc body khi method POST **và** content type là form (`LegacyBridge::toLegacyRequest`); body JSON bị bỏ qua. `Request::post()` của Laravel sẽ nhận JSON |
| V6 | Service sở hữu transaction: từ chối transaction của caller, `READ COMMITTED`, `opened=false` trước commit, phân biệt `COMMIT_OUTCOME_UNKNOWN`/`TRANSACTION_CLOSE_FAILED`/`ROLLBACK_FAILED` và ghi "không dùng lại connection" |
| V7 | `Connection::commit()` của Laravel bỏ qua giá trị trả về của `PDO::commit()`; commit ném lỗi thì bộ đếm transaction vẫn là 1. `disconnect()` đặt lại bộ đếm |
| V8 | Service rewrite sẽ dùng **chung connection** với session database (khác hiện tại: service dùng PDO riêng của `App\Core\Database`) |
| V9 | `PriceRuleService` (P7 theo roadmap) chỉ được `ShowtimePublisher` gọi, và phải đọc trên đúng connection của transaction publish |
| V10 | `App\Legacy\Models\{Showtime,ShowtimeSeat}` còn dùng ở hold/booking/payment/vé/email (P7–P9). `Legacy\Models\{Movie,Room,Seat}` chỉ có caller admin và 5 service P6 |
| V11 | `AdminShowtimePageController::guardFailure()` còn phục vụ `/staff` và path admin chưa map trên Router cũ |
| V12 | `Showtime`, `Movie`, `Room`, `Seat` Eloquent có cast; `status` collation `ai_ci` nên giá trị lệch hoa thường qua được CHECK (follow-up P5) |
| V13 | JS admin đọc `data-csrf-token`, `data-csrf-header` (`X-CSRF-Token`; header HTTP không phân biệt hoa thường). Không cần sửa JS |
| V14 | Test: `Integration/Admin` 227 method, `Integration/Showtime` (trừ `ShowtimeSeatsIntegrationTest`) 99 method. Nhiều ca dùng PDO tiêm lỗi; 4 worker dựng service từ PDO; `AdminShowtimePageTest` so SQL chữ thường `from movies` |

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Phương án khác / hệ quả |
|---|---|---|---|
| Q-P6-1 | Phạm vi và nhánh | Một phiên, một nhánh `feature/laravel-p6-admin` từ `main` = `58e842b`; 22 route ở Goal | Cắt đôi (P6a: HTTP; P6b: service) nếu muốn merge sớm |
| Q-P6-2 | Tầng dữ liệu | **Theo roadmap, hai bước:** (1) chuyển HTTP, controller vẫn gọi service cũ; (2) viết lại từng service trên `Illuminate\Database\Connection`, có test HTTP của (1) làm lưới an toàn | Giữ service PDO tới P11, chỉ chuyển HTTP: ít rủi ro, bỏ Task 6–9 (còn khoảng nửa công), nhưng lệch roadmap và dồn việc cho P11 |
| Q-P6-3 | Transaction trên Laravel | `beginTransaction()`/`commit()`/`rollBack()` **thủ công** trên connection (không `DB::transaction`, vì mất phân biệt commit-unknown). Commit hoặc rollback lỗi ⇒ `disconnect()`. Sau begin, kiểm PDO vẫn là PDO đã chạy `SET TRANSACTION` | Lệch chữ AGENTS 3.2 (`DB::transaction`), giữ đúng ý (khóa trong transaction) |
| Q-P6-4 | 3 ca test "commit/rollback trả `false`" (`ShowtimeCancellerTest` 2, `ShowtimeUpdaterTest` 1) | **Xóa**: Laravel ép `ERRMODE_EXCEPTION` và bỏ qua giá trị trả về; ca "ném lỗi sau khi commit thật" vẫn giữ | Override `commit()`/`rollBack()` trong `UtcMySqlConnection` để giữ 3 ca (thêm code lõi chỉ phục vụ test). Đây là chỗ duy nhất đổi assertion |
| Q-P6-5 | Cách truy vấn | Query builder/Eloquent builder + `toBase()`, `select` tường minh, `lockForUpdate()`/`sharedLock()` đúng thứ tự cũ; **ghi bằng builder cơ sở** (Eloquent builder tự thêm `updated_at`, phá token chống ghi đè); giữ kiểm số dòng bị ảnh hưởng; không đọc thuộc tính cast enum | SQL thô qua `$connection->select()` (giữ matcher test, lệch E-roadmap). Matcher PDO tiêm lỗi được sửa theo SQL mới, assertion giữ nguyên |
| Q-P6-6 | Guard admin | Middleware mới `AdminGate` cho route Laravel, làm đúng chuỗi V1 (đăng nhập → Gate theo map route trong config → CSRF token, không dựa `Sec-Fetch-Site`); nhóm route admin bỏ `PreventRequestForgery` | `can:` + CSRF của Laravel: gọn hơn nhưng đổi thứ tự lỗi và nới CSRF (V2) |
| Q-P6-7 | 503 khi lỗi visitor/role | `ValidateVisitorSession` hoãn lỗi cho cả path admin; `AdminGate` trả JSON 503 (API) hoặc `health/unavailable` (trang). Lỗi ở `StartSession` giữ HTML 503 như hiện nay | Để handler chung trả HTML cho API (đổi hợp đồng) |
| Q-P6-8 | Route cũ sau khi chuyển | Giữ before-hook admin trên Router cũ cho path chưa map và sai method (403/405 như cũ); thêm 22 route vào `$movedToLaravel`; gắn `LegacyTrailingSlash` trước `AdminGate`; tách `guardFailure()` ra lớp nhỏ để bỏ phụ thuộc model cũ | Chuyển cả 404/405 admin sang Laravel (thêm việc, P11 làm) |
| Q-P6-9 | Khác biệt do Laravel | Chấp nhận `HEAD` trên route GET admin đi như GET: admin đủ quyền nhận 200 thay vì 405; guest và người thiếu quyền vẫn bị chặn như cũ | Chặn để giữ 405 |
| Q-P6-10 | Validate | FormRequest mỗi nhóm input, chứa **nguyên văn** parser cũ (regex, RFC 3339, token `updated_at`); đọc body theo V5; `failedValidation` trả đúng mã V4. Không dùng rule `integer`/`date` | Parse trong controller (ít file, lệch AGENTS 3.2) |
| Q-P6-11 | `PriceRuleService` | Để P7. Publisher dựng nó trên `new Database(null, $connection->getPdo())` (`shortcut:` tới P7) | Port luôn ở P6: thêm khoảng 5 file và 2 file test pricing |
| Q-P6-12 | Vị trí test | Giữ file ở `tests/Integration/*`, chỉ đổi cách dựng service/PDO; test mới ở `tests/Feature/Admin/`. Chuyển thư mục ở P11 (như Q-P5-8) | Chuyển sang `tests/Feature/` ngay (đổi namespace khoảng 28 file) |
| Q-P6-13 | Review chặn task kế | Task 1 (guard) và Task 8, 9 (khóa phòng/suất/ghế) phải `APPROVED`. Task khác không chặn | |
| Q-P6-14 | Codex | Được gọi `codex exec -s read-only` (cờ tắt fast ở mục Quyền) để liệt kê bất biến đầu phase, review theo commit và toàn nhánh. Nội dung repo gửi tới OpenAI; sandbox vẫn đọc được `.env`, prompt cấm nhưng không chặn được kỹ thuật | Người dùng tự chạy Codex |

## Quyền xin duyệt một lần (cả phase P6)

Chỉ hiệu lực cho phiên thực thi P6; phiên khác phải xin lại.

| Nhóm | Được tự chạy | Vẫn hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p6-admin main`; `git add <path>`; commit plan, commit mỗi task **trước** review, commit sửa finding, commit docs | push, merge, reset/restore/stash/clean/rebase, xóa nhánh |
| Docker verify `cbcancelapiverify20261030a` | `exec -T app` cho PHPUnit, `php -l`, `artisan route:list`; `docker compose ... start`/`--profile mail start` nếu đang dừng; `--profile scheduler ps -a` (Cổng D8) | `up`/recreate, `down`, `down -v`, đổi compose |
| Docker disposable `cbp6disposable<ngày>` | Tạo từ `compose.verify.yaml` (`db app`), chạy destructive, `down -v` **chính project đó**; kiểm UUID khác `ac980b57-…` | Project/volume khác |
| Docker dev `cinema_booking` | `start` nếu đang dừng; `exec app php artisan route:list`; smoke `curl`/trình duyệt trên `localhost:8080` | `down -v`, migrate có ghi, `.env` |
| DB | Chỉ đọc trên verify/dev (precheck `BINARY`, đếm 37 bảng). Verify: `DELETE` theo id hàng thừa do test P6. Dev (smoke): tạo 1 user admin thử + role, 1 phim, 1 phòng, 2 suất (hủy 1 nháp, publish 1), rồi **xóa đúng các id đó** và phiên của smoke; ghi danh sách vào HANDOFF | Mọi ghi khác |
| Codex | `codex exec -s read-only --ephemeral -c service_tier=default --disable fast_mode --disable ultrafast_mode -C <repo> -o <file> "<prompt>" < /dev/null`; không `resume` phiên fast; kiểm `service_tier` trong `~/.codex/sessions/` | Quyền ghi, `--dangerously-*` |
| Khác | `graphify update .`; ghi plan, `TASKS.md`, `HANDOFF.md`, roadmap | Dependency, skill, hook, MCP mới |

## Global Constraints

- Không đổi schema. Không ghi pivot.
- Giữ tên class service, method public, reason code, exception, thông điệp tiếng Việt, tiền tố `error_log` (qua `ExceptionSummary::of()`).
- JSON controller: `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`; JSON của guard: chỉ `JSON_THROW_ON_ERROR`; `Content-Type: application/json; charset=utf-8`; không `response()->json()`.
- Trang admin: `Cache-Control: no-store`; token = `session()->token()`; giữ markup, id, `data-*`, `aria-*`; Blade chỉ `{{ }}`.
- Thứ tự khóa giữ nguyên: publish = phòng → suất → rạp → phim; create = phòng → phim `FOR SHARE`; cancel = phòng → suất; sửa ghế = phòng → loại ghế `FOR SHARE` → ghế (id tăng); updater/phim/phòng theo đúng source. Giá và guard "starts in past" giữ nguồn thời gian cũ.
- Cột thời gian giữ micro giây; so token `updated_at` theo chuỗi `Y-m-d H:i:s.u`.
- Trạng thái đọc dạng chuỗi thô; không để giá trị lệch hoa thường thành 500.
- Mỗi task dưới khoảng 10 file; vượt thì tách commit.
- Cổng D8 trước mọi lượt PHPUnit trên verify; không chạy hai suite đè nhau, không sửa file khi suite đang chạy; 37 bảng trước bằng sau (`sessions`, `cache` về 0).

### Bẫy đã gặp, áp dụng cho P6

1. Route `any()` cùng URI ghi đè route Laravel (P5 V15): ca `test_admin_routes_served_by_laravel_not_bridge` duyệt đủ 22 route.
2. Test client của Laravel cắt `/` cuối URL: ca trailing slash đi qua `HttpRequest::create` + kernel (`LegacyHttpDispatch`), không dùng `$this->get()`.
3. DB verify có sẵn seed: ca danh sách assert theo id fixture, không giả định bảng rỗng hay tổng số.
4. Quên một path trong `$movedToLaravel` làm 405 thành 404: ma trận 405 phủ mọi path.
5. Ca `runner timeout 15s` chập chờn: chạy riêng class và báo cả hai kết quả.

## Ca test bắt buộc

| Ca (`tests/Feature/Admin/` nếu mới) | Task |
|---|---|
| `AdminGateTest::test_admin_routes_require_admin_gate` (roadmap): duyệt `Route::getRoutes()`, mọi URI `admin*`/`api/admin*` có `AdminGate`, tập route trùng map `catalog.manage`; mỗi route × guest/customer/staff/admin bị khóa/admin: 302 hoặc 401 / 403 / 403 / 302 hoặc 401 / qua guard, không ghi DB nghiệp vụ khi bị chặn | 1, mở rộng 2–5 |
| `test_guest_gets_401_json_or_login_redirect_no_store`, `test_locked_admin_mid_session_is_logged_out` (follow-up P4) | 1 |
| `test_misconfigured_permission_never_allows`: route thiếu trong map ⇒ 403; role lạ ⇒ 403; permission không khai báo ⇒ ném lỗi khi boot, handler không chạy (follow-up P4) | 1 |
| `test_csrf_not_bypassed_by_same_origin_header`, `test_csrf_token_in_query_rejected`, `test_forbidden_checked_before_csrf` | 1, 2 |
| `test_storage_failure_returns_json_503_for_api_and_html_503_for_page` | 1 |
| `test_admin_routes_served_by_laravel_not_bridge`; 405 + `Allow`; trailing slash giữ 403 | 1–5 |
| `test_json_body_is_ignored_like_legacy` | 2, 3, 5 |
| `test_status_with_other_case_is_not_500` (list, detail, publish, cancel, update, archive) | 4, 5, 8, 9 |
| `test_failed_commit_disconnects_before_session_save`, `test_transaction_runs_read_committed`, `test_lock_statements_keep_order` (log SQL), `test_write_keeps_updated_at_token_semantics` | 6–9 |
| Giữ nguyên: race cancel–publish, race archive–create/publish, publish đồng thời, ma trận quyền | 6–9 |

## Test theo tầng

| Tầng | Khi nào | Phạm vi |
|---|---|---|
| T-nhóm | Mỗi RED/GREEN | Test mới của task + file `Integration/Admin`, `Integration/Showtime` đúng module; jsdom `Admin*.mjs` khi đổi view |
| T-chung | Task 1 và task chạm `routes/*`, `bootstrap/app.php`, `ValidateVisitorSession` | T-nhóm + unit, feature đầy đủ + `Integration/{Admin,Security,Routing,Auth}` |
| T-đủ | Một lần sau Task 1 (đụng session/config dùng chung) | unit, feature, integration đầy đủ (~25 phút) |
| T-cuối | Một lần, sau review toàn nhánh và sửa xong | unit, feature, integration, destructive (disposable), jsdom |

Baseline (tại `55fe2ff`, không chạy lại đầu phase): unit 495/1204, feature 432/5515, integration 1500/31944, destructive 17/2388, jsdom 9/9; 37 bảng sạch. Cuối phase báo chênh lệch kèm ánh xạ ca thêm/xóa.

## Tasks

Mỗi task: RED → code → GREEN theo tầng → commit → review (Codex gối đầu).

- [x] **T0 — Precheck.** `git status` sạch ngoài untracked đã biết; tạo nhánh; commit `docs: plan P6 admin`. Stack verify, UUID, D8. Query chỉ đọc đếm `status` lệch hoa thường ở `movies`, `showtimes`. Codex liệt kê bất biến và ca thiếu; bổ sung plan (r2).
- [x] **T1 — Guard + trang phim (chặn).** `05ba9cc`, `4732919`, `3bc5fe6`; Codex APPROVED (7 finding đã đóng). `app/Http/Middleware/AdminGate.php`, `routes/admin.php` (nhóm `web` trừ `PreventRequestForgery`, `LegacyTrailingSlash`, `AdminGate`), `bootstrap/app.php`, `ValidateVisitorSession`, `Admin/MoviePageController`, Blade `admin/movies/index` + `errors/403`, `routes/legacy.php`, `AdminGateTest`. Sau đó T-đủ. Commit `feat(admin): laravel admin gate and movie page`.
- [x] **T2 — API phim (HTTP).** `Admin/MovieController`, `Http/Requests/Admin/Movie*`, response JSON chung, bỏ `AdminMovie{,Page}Controller` cũ và view cũ. `d9157c5` + commit sửa test; T-chung xanh (unit 495, feature 471, Admin 561, Security 23, Routing 7, Auth 5).
  - Khác biệt chấp nhận (Codex F1): khi **chỉ** kết nối `App\Core\Database` lỗi, input sai nay trả 400 trước khi service mở kết nối (cũ: 503 ở guard). Hết sau Task 6–9 khi còn một kết nối.
- [x] **T3 — Phòng (HTTP).** `Admin/RoomController` (+ trang), `Http/Requests/Admin/Room*`, Blade `admin/rooms/index`, xóa code cũ.
  - Lệch tầng test (writer quyết theo quyền "tự quyết trong phiên"): T3–T5 chỉ đổi route admin giống T2, nên mỗi task chạy nhóm liên quan + ma trận quyền; **một** lượt T-chung gộp sau T5 thay cho ba lượt.
- [x] **T4 — Suất: 3 trang + list/detail API.** `Admin/ShowtimePageController`, `ShowtimeController` (đọc), 3 Blade; tách `guardFailure()` thành `App\Controllers\GuardFailurePage`.
- [x] **T5 — Suất: create/publish/update/cancel API.** Hoàn tất controller, requests; xóa `AdminShowtimeController` cũ. Hết bước (1) của Q-P6-2: 22 route admin chạy trên Laravel, service cũ giữ nguyên.
- [x] **T6 — `AdminMovieService` trên Laravel** (gồm truy vấn đọc admin của phim), sửa fixture/worker. `8a9f496`, `a563062`.
- [x] **T7 — `AdminRoomService` trên Laravel** (gồm đọc phòng, ghế). `15ab7ca`, `37ae4fd`.
- [x] **T8 — `ShowtimeCreator`, `ShowtimeUpdater` (chặn).** Worker `showtime_create_worker`. `0b856f2`…`7a1ebf7`; Codex APPROVED.
- [x] **T9 — `ShowtimePublisher`, `ShowtimeCanceller` (chặn).** Worker publish, cancel–publish; đọc admin của suất; xóa `Legacy\Models\{Movie,Room,Seat}` và method hết caller của `Legacy\Models\Showtime`. `dfe1c5f`…`2f4c8a3`; Codex APPROVED.
- [x] **T10 — Đóng phase.** Codex review toàn nhánh `main..HEAD` → sửa (skill `receiving-code-review`) → T-cuối → smoke dev (admin: tạo phim, tạo phòng, tạo/sửa/publish/hủy suất, 3 trang không lỗi console) → dọn dữ liệu thử → `HANDOFF.md`, `TASKS.md` (14.6), roadmap → `graphify update .` → commit docs. Merge `main` chỉ khi người dùng duyệt. Xong 27/11, xem "Kết quả thực thi".

## File Structure

| File | Trách nhiệm |
|---|---|
| `app/Http/Middleware/AdminGate.php` | Chuỗi đăng nhập → quyền → CSRF, phản hồi JSON/HTML |
| `routes/admin.php`, `bootstrap/app.php` | 22 route, nạp trong `then:` trước bridge |
| `app/Http/Controllers/Admin/*` | Điều phối, map reason → mã HTTP |
| `app/Http/Requests/Admin/*` | Parser input cũ |
| `app/Services/{AdminMovieService,AdminRoomService,Showtime*}.php` | Viết lại tại chỗ trên `Connection` |
| `resources/views/{admin/**,errors/403}.blade.php` | Markup chép từ view cũ |
| `tests/Feature/Admin/*` | Ca mới |

## r2 — Bổ sung sau Codex đầu phase (27/11/2026)

Nguồn: `storage/logs/codex-p6-invariants.md` (gitignore; `codex-cli 0.172.0`, `service_tier` default, chỉ đọc, tại `e97dbc5`). Writer đã kiểm trong source: A2, A4–A8, C2, C4–C8 đúng; A1 đúng phần path, phần method override **không xảy ra** vì `bootstrap/app.php` đã `setAllowedHttpMethodOverride([])` (vẫn ghim bằng test). Mục r2 **thắng** phần trên khi khác nhau.

| Mã | Task | Xử lý |
|---|---|---|
| A1 | 1–5 | Thay `LegacyTrailingSlash` (Q-P6-8) bằng middleware chỉ cho route Laravel xử lý khi path thô trong `REQUEST_URI` đúng bằng `/` + URI của route; mọi dạng khác (`/` cuối, percent-encoded) giao bridge. `AdminGate` tra quyền theo path thô đó |
| A2 | 1 | Token: `_token` của body form nếu **có** (kể cả rỗng hoặc mảng ⇒ 403), chỉ khi vắng mới lấy header |
| A8, A9 | 1, 3, 4 | Guest ở trang: 302 `Location: /login` tương đối, body rỗng, `no-store`; `admin_nav` chỉ bật sau khi qua guard; 403 giữ menu người đăng nhập |
| C2 | 1–5 | `$movedToLaravel` đổi thành cặp method–path, đăng ký GET trước POST ở URI chung để `Allow` đúng thứ tự |
| C3 | 1 | `AdminGate` đọc marker lỗi visitor **trước** khi cho qua. Lỗi tải user trong `Auth::check()` và lỗi `StartSession` giữ HTML 503 chung (hành vi hiện nay) |
| C8 | 2, 3, 5 | Lỗi parse ⇒ `400 invalid_request` (suất POST: 422); lỗi nghiệp vụ `INVALID_INPUT` ⇒ 422 `invalid_movie`/`invalid_room` kèm `field`. `failedValidation` chỉ lo lỗi parse |
| A3, C1 | 6–9 | Đầu vào: từ chối khi `transactionLevel() > 0` **hoặc** `PDO::inTransaction()`. Mọi đường lỗi kết thúc với level 0: rollback được thì rollback, DB đã tự rollback hoặc PDO lệch sau BEGIN thì `disconnect()` trước DML và trước khi session lưu. Truy vấn trong service chỉ đi qua connection được tiêm (`$connection->table()`), **không** dùng `Model::query()` (thu hẹp Q-P6-5). Mẫu tham khảo: `tests/Support/GuardedTransaction.php` |
| A4 | 8, 9 | Đọc `room_id` trước transaction → khóa phòng → khóa suất → kiểm lại `room_id`, lệch ⇒ `room_changed` trước DML (publish, update, cancel) |
| A5 | 7 | Tạo phòng: khóa chia sẻ rạp active rồi loại ghế mặc định active trước khi ghi. Sửa ghế: từ chối id trùng trước khi lấy connection, chỉ khóa loại ghế khi `set_type`, chỉ ghi ghế thực sự đổi, no-op không đổi token |
| A6 | 6–8 | Token mới tăng ít nhất 1 µs (`GREATEST/COALESCE` như cũ), đọc lại trong transaction; phim/phòng so `updated_at <=> ?` và nhận token `NULL` |
| A7 | 9 | Publish: `open` + có inventory ⇒ `already_open` trước mọi kiểm lịch/nguồn/giá; hai trạng thái lệch inventory bị từ chối; giá đọc theo lô, snapshot và đổi trạng thái cùng transaction |
| C4 | 6–9 | Mã lỗi khi commit/rollback hỏng khác nhau theo service: Creator, Publisher: cả commit và rollback ⇒ `COMMIT_OUTCOME_UNKNOWN`; Movie, Room, Updater, Canceller: commit có ghi ⇒ `COMMIT_OUTCOME_UNKNOWN`, không ghi ⇒ `TRANSACTION_CLOSE_FAILED`, rollback ⇒ `ROLLBACK_FAILED`. Không gộp mapping |
| C5 | 7 | Chèn lưới ghế dùng `affectingStatement()` (builder `insert()` chỉ trả bool); giữ cả kiểm số chèn và đếm lại |
| C6 | 6, 8, 9 | `movie_archive_worker` đổi từng constructor theo đúng task của service đó |
| C7 | 9 | Dựng `PriceRuleService` mặc định theo từng lần publish, trên PDO đã xác nhận sau BEGIN; giữ điểm tiêm `?PriceRuleService` |

Ca test thêm:

| Ca | Task | Nguồn |
|---|---|---|
| Qua kernel: URI chuẩn, percent-encoded, `/` cuối, POST kèm `_method` và `X-HTTP-Method-Override`; `Allow` so với danh sách verb cố định | 1–5 | B2 |
| Qua kernel: tiêm lỗi riêng đọc/gia hạn visitor, tra role, đọc/lưu `sessions`; kiểm JSON hoặc HTML, handler chưa chạy, không lộ dấu lỗi ở body và log | 1 | B3 |
| Body `_token` sai/rỗng/mảng + header đúng ⇒ 403; body JSON chứa `_token` bị bỏ qua | 1 | B5 |
| `Location`, `Cache-Control`, `Allow`, cookie assert trên response gốc của kernel (không qua helper đã lọc header) | 1 | B6 |
| BEGIN nối sang PDO khác; DML lỗi khiến DB tự rollback ⇒ không DML sau đó, `transactionLevel() === 0`, session vẫn lưu | 6–9 | B1 |
| Đổi `room_id` giữa pre-read và khóa ⇒ `room_changed`, lịch và inventory nguyên | 8, 9 | B4 |

## Rủi ro

- **Transaction trên connection chung (V7, V8):** lỗi commit không `disconnect()` sẽ làm session ghi trong transaction treo. Laravel có thể tự nối lại khi mất kết nối ngoài transaction (kể cả lúc begin) ⇒ mất `READ COMMITTED`; Q-P6-3 kiểm PDO sau begin.
- **SQL khác chuỗi** làm matcher tiêm lỗi không khớp: ca có thể xanh giả. Mỗi ca lỗi phải assert lỗi đã thật sự được tiêm.
- **`sharedLock()`** sinh `lock in share mode`; trên MySQL 8.4 tương đương `FOR SHARE`, ca khóa phải kiểm bằng chạy thật.
- **Hai đường guard** (`AdminGate` và `RoleMiddleware`) cùng tồn tại tới P11: ma trận quyền chạy cả hai.
- **Thời lượng:** ước 6 ngày công; nếu một phiên không đủ, dừng sau T5 (app chạy được, service cũ) và mở phiên mới cho T6–T10 với quyền xin lại.

## Kết quả thực thi (27/11/2026)

| Hạng mục | Kết quả |
|---|---|
| Commit | T0–T5 xem mục Tasks; T6 `8a9f496`, `a563062`; T7 `15ab7ca`, `37ae4fd`; T8 `0b856f2`, `a79ed45`, `8f983c3`, `7a1ebf7`; T9 `dfe1c5f`, `c3b687a`, `2f4c8a3`; T10 `b20898a`, `918f772`, rồi commit docs |
| Review Codex | T1, T8, T9 (chặn) APPROVED; T2–T7 finding đã xử lý; toàn nhánh P6-01…05, P6-02 APPROVED sau `918f772` |
| unit | `OK (495, 1204)` (tại `b20898a`) |
| feature | `OK (543, 7353)` (tại `b20898a`) |
| integration | tại `b20898a`: 1497 ca, 31886 assertion, **1 ca đỏ** `LogLeakTest` data set `pay` (curl timeout 10s ở request Apache đầu ca); chạy lại cả class tại `918f772`: `OK (13, 450)`. `AdminMovieCreateTest` đổi ở `918f772`, chạy lại class: `OK (99, 2006)`. Full integration không chạy lại sau `918f772` (chỉ đổi test) |
| destructive | `OK (17, 2388)` trên `cbp6disposable20261127` (UUID `c271f361-…`), đã `down -v` riêng project đó |
| jsdom | 9/9 file |
| Dữ liệu DB test | 37 bảng trước bằng sau; lượt full suite thừa 1 hàng `sessions` khách, đã xóa theo id |
| Smoke dev | Đạt, xem HANDOFF |

Chênh lệch so baseline (`55fe2ff`): unit không đổi; feature 432 → 543 (ca mới ở `tests/Feature/Admin`); integration 1500 → 1497 do xóa đúng 3 ca "commit/rollback trả `false`" (Q-P6-4): `ShowtimeUpdaterTest::testCommitReturningFalseIsNotTreatedAsAcknowledged`, `ShowtimeCancellerTest::testCommitReturningFalseIsNotTreatedAsAcknowledged`, data set `returns false` của `ShowtimeCancellerTest::testRollbackFailureIsDistinctAndKeepsBothErrors`.

Lệch đã ghi: không kiểm `PDO::commit()/rollBack()` trả `false` (Q-P6-4); callback `afterRollBack` ném lỗi để lại bản ghi trong transaction manager (`shortcut:` trong `OwnedTransaction`); commit T9 23 file không tách; HTML 405 trang admin còn do Router cũ gửi (P11); `PriceRuleService` còn trên `Database` bọc PDO transaction (P7).

