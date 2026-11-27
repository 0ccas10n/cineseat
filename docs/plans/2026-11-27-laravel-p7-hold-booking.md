# P7 — Hold, idempotency, booking, checkout, pricing trên Laravel: Implementation Plan

> **Trạng thái: ĐÃ ĐÓNG (27/11/2026), đã fast-forward vào `main`, chưa push.** Đã duyệt (27/11/2026) — người dùng duyệt toàn bộ Q-P7-1…13 theo cột "Đề xuất" và bảng quyền một lần.
> Làm theo AGENTS.md mục 6.2 và HANDOFF "Cách làm từ P5". Steps dùng checkbox.

**Goal:** 8 route giữ ghế, đặt vé và checkout chạy trên Laravel; service hold, idempotency, booking, expiry, pricing viết trên connection Laravel; hành vi giữ như bộ test hiện có.

| Nhóm | Route |
|---|---|
| Hold (4) | `GET /api/holds/current`; `POST /api/holds`, `/api/holds/replace`, `/api/holds/release` |
| Booking (3) | `GET /api/bookings/current`; `POST /api/bookings`, `/api/bookings/cancel` |
| Trang (1) | `GET /checkout` |

Không thuộc P7: `/api/bookings/pay`, `/api/bookings/payment-status`, `/payments/*` (P8); account, guest, staff (P9); lệnh `artisan` cho expiry (P10); xóa Router cũ (P11).

## Đã xác minh trong source (`SOURCE_INSPECTION`, tại `fa68c32`)

| # | Nội dung |
|---|---|
| V1 | Mỗi thao tác hold/booking: khóa `showtimes` → đọc `UTC_TIMESTAMP(6)` → thu hồi hold rồi đơn tới hạn → khóa hold/đơn → ghế theo `seat_id` tăng; hoàn tất idempotency là câu ghi cuối. "Trả exception" thì commit phần thu hồi, "ném" thì rollback |
| V2 | Before-hook `/api/holds*`, `/api/bookings*`: đọc visitor → gia hạn → không phải POST thì qua → 401 `no_session` → CSRF (`_token` trong body nếu có, không thì header) 403 `invalid_csrf` → rate limit chỉ ở `POST /api/holds`. Hook chạy cả với path chưa khai báo (POST không phiên ⇒ 401 trước 404) |
| V3 | `PaymentService::createAttempt` (P8, PDO cũ) gọi `IdempotencyService::complete()` trong transaction của nó; `PaymentController` gọi `claim()`/`fail()` |
| V4 | `HoldExpiry`, `BookingExpiry` chỉ có `HoldService`, `BookingService` gọi. `BookingExpiry` khóa và đóng `payment_transactions` trong cùng transaction |
| V5 | Sau P7 các model cũ còn caller ở P8/P9: `Booking`, `BookingItem`, `BookingConcession`, `Showtime`, `ShowtimeSeat`, `PaymentTransaction`, `User`. Chỉ thuộc P7: `SeatHold`, `Concession`, `PriceRule`, `IdempotencyKey` |
| V6 | `bin/expire-{holds,bookings}.php` dựng service từ `App\Core\Database`, không boot Laravel. Scheduler cho mỗi job 25 s; boot Laravel trên máy này khoảng 10 s. Service `scheduler` trong `compose.yaml` không có profile và chạy code trong working tree |
| V7 | `App\Database\OwnedTransaction` (P6) dùng được cho transaction của service; Laravel bỏ qua giá trị trả về của `commit()` |
| V8 | `IdempotencyServiceTest` có 2 chỗ dựa vào `commit()`/`rollBack()` trả `false`. `HoldIdempotencyServiceTest` khớp SQL `/FROM\s+seat_holds/` (phân biệt hoa thường). Khoảng 25 file test/worker dựng service từ `new Database(null, $pdo)` |
| V9 | `ShowtimeIdRequest` (P5) cùng regex, giới hạn int64 và fragment 404 như `CheckoutController`; `PublicCatalogService::bookableShowtime` cùng điều kiện với `findBookableById` |
| V10 | `PriceRuleServiceTest` unit chạy trên SQLite in-memory qua PDO đếm query |
| V11 | Model P3 cast `status` thành enum, thời gian thành Carbon; `app.timezone` là giờ VN. Service so chuỗi `Y-m-d H:i:s.u` UTC |

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Phương án khác / hệ quả |
|---|---|---|---|
| Q-P7-1 | Phạm vi, nhánh | Một phiên, nhánh `feature/laravel-p7-booking` từ `main` = `fa68c32`; 8 route ở Goal | Cắt đôi (P7a: HTTP, P7b: service) |
| Q-P7-2 | Thứ tự | Như P6: (1) test đặc tả trên code cũ, (2) chuyển HTTP, controller gọi service cũ, (3) viết lại service, lấy test HTTP làm lưới an toàn | Viết lại service trước: ít commit hơn, mất lưới an toàn |
| Q-P7-3 | Transaction | `OwnedTransaction` cho từng transaction (`SET TRANSACTION … READ COMMITTED` mỗi lần), **không** `DB::transaction`, **không** đặt `isolation_level` cho cả connection. Mapping lỗi giữ riêng từng service; `TransactionCleanupFailed` ⇒ `ROLLBACK_FAILED` | `isolation_level` toàn connection: đổi luôn session, cache, queue |
| Q-P7-4 | Test "commit/rollback trả `false`" | **Xóa** `testRollbackReturningFalseIsReported` và nhánh `rollback_then_false` của `testClaimCommitFailureIsOutcomeUnknown` (như Q-P6-4; ca ném lỗi giữ nguyên). Đây là chỗ duy nhất bỏ assertion | Override `commit()`/`rollBack()` trong `UtcMySqlConnection` |
| Q-P7-5 | Truy vấn | Query builder trên connection được tiêm (`$connection->table()`), `lockForUpdate()`/`sharedLock()` đúng thứ tự cũ, đọc chuỗi thô (không `Model::query()`, không cast), ghi bằng builder cơ sở có điều kiện trạng thái cũ và so số dòng. Câu IODKU, UPDATE dùng `UTC_TIMESTAMP(6)` và ảnh chụp replay giữ SQL thô qua connection. Matcher test sửa theo SQL mới, mỗi ca phải assert lỗi/hook đã chạy | Giữ toàn bộ SQL thô (ít rủi ro hơn, lệch roadmap) |
| Q-P7-6 | Idempotency | **Không** làm middleware `idempotent` như roadmap ghi: claim commit trước, `complete()` nằm trong transaction nghiệp vụ, `fail()` chỉ khi 4xx xác định, nên giữ ở controller + service | Middleware: phải truyền claim xuống service và phân loại exception ở tầng giữa |
| Q-P7-7 | Cầu nối tạm | Lớp nhỏ `App\Database\PdoConnection` bọc một PDO có sẵn thành connection (có reconnector), dùng cho: `PaymentService::complete` (tới P8), `bin/expire-*` (tới P10), và `BookingService` cũ trong lúc chuyển. `PaymentController` claim/fail trên connection Laravel mặc định. `shortcut:` ghi hạn xóa | Giữ bản sao `markCompleted` cho P8 và cho CLI boot Laravel (chậm, sát hạn 25 s) |
| Q-P7-8 | Guard API visitor | Middleware `VisitorApiGate` làm đúng chuỗi V2; nhóm route bỏ `PreventRequestForgery` (không tin `Sec-Fetch-Site`). Path thô lệch URI (`/` cuối, percent-encoded) giao bridge (`AdminExactPath`). Router cũ giữ hook cho path chưa khai báo và 404/405; route đã chuyển thêm vào `$movedRoutes` | CSRF của Laravel: nới kiểm tra và đổi thứ tự lỗi |
| Q-P7-9 | Khác biệt do Laravel | `HEAD` trên 2 API `current` giữ 405 (giao bridge, tránh `?start=1` tạo visitor); `HEAD /checkout` đi như GET (200). Lỗi lưu trữ ở phiên/visitor: giữ body HTML 503 chung như hiện nay, chấp nhận thêm `Cache-Control: no-store`, `Referrer-Policy` | Hoãn lỗi để giữ y header cũ (sửa `ValidateVisitorSession`) |
| Q-P7-10 | Validate | FormRequest chứa nguyên văn parser cũ, đọc body theo `FormBody` (JSON bị bỏ qua), giữ thứ tự lỗi và mã (`invalid_request`, `invalid_seats`, `forbidden_field`, `invalid_idempotency_key`) | Rule `integer`/`array` của Laravel (đổi hành vi) |
| Q-P7-11 | Pricing | Port ở P7: `PriceRuleService` nhận `Connection`, xóa model cũ `PriceRule`, `ShowtimePublisher` truyền connection của transaction publish; unit test dùng `SQLiteConnection` bọc PDO cũ; `format` vẫn so trong PHP | Để P8 |
| Q-P7-12 | Test, worker | File test giữ ở `tests/Integration/{Hold,Booking,Pricing}`, chỉ đổi cách dựng; test mới ở `tests/Feature/Booking/`. Worker dùng `LaravelConnection::on($pdo)` như P6, không boot Laravel (lệch chữ E10). Test của method model bị xóa: bỏ cùng method, ghi ánh xạ ca sang test service | Chuyển thư mục ngay; worker boot Laravel |
| Q-P7-13 | Review, Codex | Chặn task kế: T2, T3 (guard, CSRF, idempotency HTTP), T5, T6, T7 (khóa ghế, tiền). T4, T8 không chặn. Claude viết, `codex exec -s read-only` (tắt fast) review theo commit và toàn nhánh; nội dung repo gửi tới OpenAI, sandbox vẫn đọc được `.env`, prompt cấm nhưng không chặn được kỹ thuật | Review bằng subagent Claude; người dùng tự chạy Codex |

## Quyền xin duyệt một lần (cả phase P7)

Chỉ hiệu lực cho phiên thực thi P7.

| Nhóm | Được tự chạy | Vẫn hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p7-booking main`; `git add <path>`; commit plan, commit mỗi task **trước** review, commit sửa finding, commit docs | push, merge, reset/restore/stash/clean/rebase, xóa nhánh |
| Docker verify `cbcancelapiverify20261030a` | `exec -T app` cho PHPUnit, `php -l`, `artisan route:list`; `start`/`--profile mail start` nếu đang dừng; `--profile scheduler ps -a` (Cổng D8) | `up`/recreate, `down`, `down -v`, đổi compose |
| Docker disposable `cbp7disposable<ngày>` | Tạo từ `compose.verify.yaml` (`db app`), chạy destructive, `down -v` **chính project đó**; kiểm UUID khác `ac980b57-…` | Project/volume khác |
| Docker dev `cinema_booking` | `ps`; `stop scheduler` trong lúc sửa code (nó chạy `bin/expire-*` của working tree lên DB dev) và `start scheduler` lại cuối phase; `start` nếu đang dừng; `exec app php artisan route:list`; smoke `curl`/trình duyệt `localhost:8080`; `exec app php bin/expire-{holds,bookings}.php` chỉ khi mọi hàng tới hạn là dữ liệu smoke | `up`, `down -v`, migrate có ghi, `.env` |
| DB | Chỉ đọc trên verify/dev (precheck `BINARY` status, đếm 37 bảng). Verify: `DELETE` theo id hàng thừa do test P7. Dev smoke: tạo admin thử + role, 1 phim, 1 phòng, 1 suất publish, hold/đơn/1 attempt fake **không xác nhận**, 1 user khách; rồi **xóa đúng các id đó** (kể cả `showtime_seats`, `idempotency_keys`, audit log, phiên, cache của smoke), ghi danh sách vào HANDOFF. Không đụng suất thử id 5 | Mọi ghi khác |
| Codex | `codex exec -s read-only -c service_tier=default --disable fast_mode --disable ultrafast_mode -C <repo> -o <file> "<prompt>" < /dev/null`; không `resume` phiên fast; kiểm `service_tier` và quota trong `~/.codex/sessions/` | Quyền ghi, `--dangerously-*` |
| Khác | `graphify update .`; ghi plan, `TASKS.md`, `HANDOFF.md`, roadmap | Dependency, skill, hook, MCP mới |

## Global Constraints

- Không đổi schema. Không ghi pivot. Không đụng file untracked có sẵn.
- Giữ tên class service, method public, reason code, exception, thông điệp tiếng Việt, tiền tố `error_log` qua `ExceptionSummary::of()`.
- JSON: `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE`, `Content-Type: application/json; charset=utf-8`; không `response()->json()`. Header `Idempotent-Replayed: true`. Body 429/503 của rate limit giữ nguyên.
- Thứ tự khóa V1 giữ nguyên; đọc trước transaction chỉ để biết suất cần khóa, đọc lại và kiểm chủ dưới khóa. Concessions `sharedLock()`.
- "Bây giờ" là `UTC_TIMESTAMP(6)` đọc sau khi khóa suất; không dùng đồng hồ PHP trong service. `/checkout` giữ `asOf` UTC như hiện nay.
- Hold 300 s, trần 900 s, đơn 600 s, tối đa 8 ghế, 10 dòng đồ ăn; VND số nguyên; giá ghế lấy từ snapshot.
- `Idempotency-Key`: scope `session:<visitor id>` (không phải id phiên Laravel); hash canonical giữ nguyên; không gọi `fail()` khi commit không xác định hoặc lease bị tiếp quản; không chạy thêm câu ghi nghiệp vụ sau `COMMIT_OUTCOME_UNKNOWN`.
- Truy vấn trong service chỉ qua connection được tiêm; mọi đường lỗi kết thúc ở transaction level 0 trước khi session lưu.
- Blade chỉ `{{ }}`; giữ markup, id, `data-*`, `aria-*`; `checkout.js` không đổi.
- Task dưới khoảng 10 file, vượt thì tách commit. Cổng D8 trước mọi lượt PHPUnit; không chạy hai suite đè nhau; không sửa file khi suite đang chạy; 37 bảng trước bằng sau.

### Bẫy đã gặp, áp dụng cho P7

1. Route `any()` cùng URI ghi đè route Laravel: ca duyệt đủ 8 route.
2. Test client Laravel cắt `/` cuối: ca trailing slash đi qua kernel (`LegacyHttpDispatch`).
3. Quên path trong `$movedRoutes` làm 405 thành 404: ma trận 405 phủ mọi path.
4. SQL đổi chuỗi làm matcher tiêm lỗi không khớp ⇒ xanh giả.
5. `fail()` trong `try` bắt `RuntimeException` ⇒ xanh giả.
6. Native prepare và query builder trả kiểu qua driver: ép kiểu như model cũ.
7. Ca `runner timeout 15s`, `curl timeout 10s` chập chờn: chạy riêng class và báo cả hai kết quả.

## Tasks

Mỗi task: RED → code → GREEN theo tầng → commit → Codex review (task chặn phải `APPROVED`).

- [x] **T0 — Precheck.** Tạo nhánh, commit plan. Verify: UUID, D8, 37 bảng; đếm `status` lệch hoa thường ở `seat_holds`, `showtime_seats`, `bookings`, `payment_transactions`, `idempotency_keys` (verify và dev). `ps` dev, dừng `scheduler` nếu đang chạy. Codex liệt kê bất biến và ca thiếu ⇒ mục r2 của plan.
- [x] **T1 — Test đặc tả trên code cũ (phải xanh ngay).** `tests/Feature/Booking/BookingHttpContractTest.php`: 8 route × `HEAD`, sai method + `Allow`, `/` cuối, percent-encoded, path con chưa khai báo (401/403/404), nguồn token CSRF, JSON body bị bỏ qua, 429/503 rate limit, lỗi lưu trữ phiên, header `Cache-Control`. Commit `test(booking): pin hold and booking http contract`.
- [x] **T2 — Guard + HTTP hold (chặn).** Code `63b8442`, sửa finding `785efbc`, `9bba80b`; Codex `APPROVED`. `VisitorApiGate`, `routes/booking.php`, `bootstrap/app.php`, `Http/Requests/Booking/Hold*`, `Http/Controllers/Booking/HoldController`, `routes/legacy.php`, xóa controller cũ; test guard trong `tests/Feature/Booking/`.
- [x] **T3 — HTTP booking (chặn).** Code `2afa033`, thêm test `329a5a6`, `86eb82e`; Codex `APPROVED`. `Http/Requests/Booking/Booking*`, `Http/Controllers/Booking/BookingController`, route, `$movedRoutes`, xóa controller cũ.
- [x] **T4 — `/checkout`.** Code `b366720`, `1c32fba`, test `75efa9e`, `4451a38`; T-đủ xanh; Codex `APPROVED`. Controller + Blade `booking/checkout`, dùng `bookableShowtime` và `ShowtimeIdRequest`; lỗi cấu hình cổng thanh toán vẫn 503; sửa `CheckoutPageTest.php`, `CheckoutPageTest.mjs`; xóa controller, view cũ, `findBookableById` (và ca so sánh legacy ở `PublicCatalogServiceTest`, `ShowtimeCreatorTest`). Sau đó **T-đủ** (đã đụng route/bootstrap).
- [x] **T5 — `IdempotencyService` trên Laravel (chặn).** Code `ef0128d`, sửa finding `48d0658`, `0e1f438`; Codex `APPROVED`. `reconnecting()` dời sang T6 (chưa có nơi dùng). `PdoConnection`, service, nối `HoldService`/`BookingService` cũ, `PaymentService`, `PaymentController`; `idempotency_worker`, 2 file test; xóa model `IdempotencyKey`. Chạy cả nhóm Payment.
- [x] **T6 — Hold core (chặn).** Code `e44d14b`, `b956733`, sửa finding `6a18b1b`, `e3ebed1`, `cd6d077`; Codex `APPROVED`. T6a: `SeatAllocationQueries` (suất, hold, ghế), `HoldExpiry`, `BookingExpiry` (kèm khóa/đóng attempt), `BookingService` cũ gọi qua `PdoConnection`. T6b: `HoldService`, `bin/expire-holds.php`, `hold_worker`, fixture và test hold; thêm test biên và transaction.
- [x] **T7 — Booking core (chặn).** Code `0c12c38`, test `b7a0216`; T-đủ xanh; Codex `APPROVED`. `BookingQueries`, `BookingService`, `bin/expire-bookings.php`, `booking_worker`, test booking; thêm race.
- [x] **T8 — Pricing.** Code `9ac73f9`, test `e86b152`; Codex `APPROVED`. `PriceRuleService`, `ShowtimePublisher`, 2 file test; xóa model `PriceRule`.
- [x] **T9 — Đóng phase.** Xong 27/11, xem "Kết quả thực thi". Xóa model `SeatHold`, `Concession` và method hết caller của model còn lại (grep trước) → Codex review `main..HEAD` → sửa (skill `receiving-code-review`) → T-cuối → smoke dev → xóa dữ liệu thử → `start scheduler` → `HANDOFF.md`, `TASKS.md` (14.7), roadmap → `graphify update .` → commit docs. Merge `main`, push: chỉ khi người dùng duyệt.

## Ca test bắt buộc thêm

| Ca | Task |
|---|---|
| Mọi route chuyển có `VisitorApiGate`, không qua bridge; thứ tự 401 → 403 → 429; `Sec-Fetch-Site: same-origin` không thay token; token ở query bị từ chối; rate limit chỉ tính `POST /api/holds` sau CSRF; bị chặn thì không ghi bảng nghiệp vụ | T2, T3 |
| Commit lỗi ⇒ bỏ connection trước khi session lưu; BEGIN nối sang PDO khác; deadlock DB tự rollback ⇒ không DML sau đó, level 0; caller đang có transaction (Laravel hoặc PDO) bị từ chối | T5–T7 |
| `READ COMMITTED` thật: commit từ connection khác giữa hai lần đọc trong transaction phải thấy được; log SQL đúng thứ tự khóa | T6, T7 |
| `HoldRaceTest` roadmap: `test_two_processes_same_seat_exactly_one_wins`; hold tới hạn đúng micro giây (`expires_at == now`) | T6 |
| `test_idempotent_replay_same_snapshot`; hai `POST /api/bookings` song song cùng key; tạo đơn đua với hold của phiên khác trên ghế vừa hết hạn (process thật) | T7 |
| `PaymentService` hoàn tất key qua `PdoConnection` trong transaction cũ: lease lệch ⇒ rollback cả attempt | T5 |
| `status` lệch hoa thường ở hold/đơn/ghế không thành 500 ngoài hành vi hiện có | T6, T7 |
| Lỗi truy vấn không đưa binding (token, email) vào log | T6, T7 |
| Giữ nguyên: 20 phiên tranh 1 ghế, hai tập chồng nhau, replace đồng thời, race idempotency, race booking, publish/pricing | T5–T8 |

Không dùng `RefreshDatabase`/`DatabaseTransactions` cho test race.

## Test theo tầng

| Tầng | Khi nào | Phạm vi |
|---|---|---|
| T-nhóm | Mỗi RED/GREEN | Test mới + `Integration/{Hold,Booking}` hoặc module của task; jsdom `CheckoutPageTest.mjs`, `SeatMapCheckoutLinkTest.mjs` khi đổi view |
| T-chung | Task chạm `routes/*`, `bootstrap/app.php`, service dùng chung | T-nhóm + unit, feature + `Integration/{Payment,Security,Routing,Auth}` |
| T-đủ | Sau T4; sau T7 | unit, feature, integration đầy đủ |
| T-cuối | Một lần, sau review toàn nhánh và sửa xong | unit, feature, integration, destructive (disposable), jsdom |

Baseline (code `918f772`, không chạy lại đầu phase): unit 495/1204, feature 543/7353, integration 1497/31886 (full có 1 ca `LogLeakTest` curl timeout 10 s, chạy lại class đạt; sau thay đổi test cuối chưa chạy lại full), destructive 17/2388, jsdom 9/9. Cuối phase báo chênh lệch kèm ánh xạ ca thêm/xóa.

## File Structure

| File | Trách nhiệm |
|---|---|
| `app/Http/Middleware/VisitorApiGate.php` | Visitor → 401 → CSRF → rate limit |
| `routes/booking.php`, `bootstrap/app.php` | 8 route (checkout thuộc nhóm `web` thường), nạp trước bridge |
| `app/Http/Controllers/Booking/{Hold,Booking,Checkout}Controller.php` | Điều phối, map reason → mã HTTP, replay |
| `app/Http/Requests/Booking/*` | Parser input cũ |
| `app/Database/PdoConnection.php` | Cầu nối tạm cho PDO cũ |
| `app/Services/{SeatAllocationQueries,BookingQueries}.php` | Câu truy vấn khóa/ghi trên `Connection` |
| `app/Services/{HoldService,HoldExpiry,BookingService,BookingExpiry,IdempotencyService,PriceRuleService}.php` | Viết lại tại chỗ |
| `resources/views/booking/checkout.blade.php` | Markup chép từ view cũ |
| `tests/Feature/Booking/*` | Ca mới |

## r2 — Bổ sung sau Codex đầu phase (27/11/2026)

Nguồn: `storage/logs/codex-p7-invariants.md` (gitignore; `service_tier` default, chỉ đọc, tại `8071509`). Mục r2 **thắng** phần trên khi khác nhau. A4: đúng là parser cũ ép kiểu trước nên số 19 chữ số vượt int64 bão hòa thành `PHP_INT_MAX`; kết quả quan sát vẫn 404, dùng parser P5 là thay đổi có chủ đích.

| Mã | Task | Xử lý |
|---|---|---|
| A1 | T2, T3 | JSON `no_session`/`invalid_csrf` của hook trên Router cũ dựng trong `routes/legacy.php`, không qua factory controller bị xóa |
| A2 | T2, T3 | Giữ thứ tự riêng của từng `GET current` (hold: validate rồi mới xét visitor; booking: kiểm `code` trước visitor) |
| A5 | T5 | Giữ đúng thứ tự bảng quyết định claim; `complete()`/`fail()` fence bằng `processing` + token, lease hết hạn mà token chưa bị thay vẫn hoàn tất được |
| A6, B3 | T5 | `PdoConnection::borrow()` (mượn PDO đang trong transaction cũ) **không có reconnector**, nên mất kết nối không chạy lại câu ghi trên PDO khác; chỉ bản dùng cho CLI mới có reconnector. Ca tiêm mất kết nối đúng tại DML |
| A7, A8, A9 | T6, T7 | Giữ luồng riêng từng entry point (chỉ đọc, chỉ expiry một loại, thao tác sau đóng bán); khóa mọi đơn tới hạn → mọi attempt theo id (kể cả terminal) → ghế; công thức hạn và cột liên kết, `version` giữ nguyên |
| A10 | T3, T7 | Replay theo key (luôn 200, trạng thái hiện tại) khác tạo lại từ hold `consumed` (`existing` sau kiểm quyền) |
| A11 | T6, T7 | Chuyển caller của `SeatHold` ở `bin/expire-holds.php`, `idempotency_worker`, và `payment_apply_worker` trước khi xóa |
| A12 | T8 | SQL pricing chỉ lọc rạp, loại ghế, `is_active`; batch một SELECT, rỗng không query, thứ tự id |
| B1, B2 | T1, T4 | Ghim `HEAD /checkout` = 405 trên code cũ, T4 đổi thành 200 (Q-P7-9); assert trên response gốc của kernel; checkout kiểm cả cookie hợp lệ |
| B4 | T5 | Ca "complete trước khi gọi gateway" đọc bằng PDO độc lập |
| B5 | T5–T7 | Thêm ca commit ném khi transaction còn mở (`throw_keep_open`): không còn hàng chưa commit, connection bị bỏ |
| B6 | T6 | Log SQL: ít nhất hai đơn tới hạn có attempt, khóa attempt trước ghế |
| B7, B8 | T3, T7 | Replay HTTP sau hủy/hết hạn và sau khi đổi giá combo; mất ACK commit ở `POST /api/bookings` có key |
| B9 | T8 | Matcher đếm query pricing theo SQL mới, có đối chứng đúng 1 SELECT |

### Lệch so với Q-P7-5 (ghi khi thực thi)

- `BookingQueries::closeAttempts()` giữ SQL thô: `COALESCE(local_closed_at, ?)` cần tham số, query builder không gắn binding vào biểu thức trong `update` (Codex T6-06).
- `BookingQueries::insertItems()` và `insertConcessions()` giữ SQL thô: INSERT nhiều dòng phải đối chiếu số dòng đã ghi, `insert()` của builder chỉ trả `bool`.

## Kết quả thực thi (27/11/2026)

Nhánh `feature/laravel-p7-booking` từ `main` = `fa68c32`, code đến `4d91650`; đã fast-forward vào `main` theo yêu cầu người dùng ngày 27/11, chưa push.

### Commit và review

| Task | Commit | Codex (chỉ đọc, `storage/logs/`) |
|---|---|---|
| T0, T1 | `8071509`, `7f7ea34`, `e084dad` | không chặn |
| T2 | `63b8442`, `785efbc`, `9bba80b` | `APPROVED` (`codex-p7-t2c.md`) |
| T3 | `2afa033`, `329a5a6`, `86eb82e` | `APPROVED` (`codex-p7-t3c.md`) |
| T4 | `b366720`, `1c32fba`, `75efa9e`, `4451a38` | `APPROVED` (`codex-p7-t4c.md`) |
| T5 | `ef0128d`, `48d0658`, `0e1f438` | `APPROVED` (`codex-p7-t5c.md`) |
| T6 | `e44d14b`, `b956733`, `6a18b1b`, `e3ebed1`, `cd6d077` | `APPROVED` (`codex-p7-t6d.md`) |
| T7 | `0c12c38`, `b7a0216` | `APPROVED` (`codex-p7-t7b.md`) |
| T8 | `9ac73f9`, `e86b152` | `APPROVED` (`codex-p7-t8c.md`) |
| T9 | `9abd70a`, `4d91650` | toàn nhánh: `CHANGES_REQUESTED` tại `e86b152` (`codex-p7-branch.md`), `APPROVED` tại `4d91650` (`codex-p7-branch2.md`) |

Review toàn nhánh: P7-01 (`_method` đổi được handler) bị bác, vì `bootstrap/app.php` đã tắt override; thêm test ghim. P7-02 (câu đọc ngoài transaction ném `QueryException` mang mã hold) và P7-03 (thiếu 4 ca `HEAD`) sửa ở `4d91650`. Reviewer rút P7-01.

Các lượt T8 và review toàn nhánh chạy bằng account Codex thứ hai, không chạy được lệnh trong sandbox, nên plan, diff và source được nhúng vào đề bài.

### Test cuối (T-cuối tại `4d91650`)

| Bộ | Kết quả | Baseline (`918f772`) |
|---|---|---|
| unit | `OK (495, 1204)` | 495/1204 |
| feature | `OK (629, 8616)` | 543/7353 |
| integration | `OK (1541, 32907)` | 1497/31886 |
| destructive | `OK (17, 2388)` trên `cbp7disposable20261127` (UUID `04d4a462-…`), đã `down -v` riêng project đó | 17/2388 |
| jsdom | 9/9 | 9/9 |

Số hàng 37 bảng DB test trước bằng sau.

Ánh xạ ca đổi/xóa:
- Xóa `testRollbackReturningFalseIsReported` và nhánh `rollback_then_false` của `testClaimCommitFailureIsOutcomeUnknown` (Q-P7-4).
- `testBookableShowtimeMatchesLegacyConditions` → `testBookableShowtimeConditions`; `ShowtimeCreatorTest` dùng `PublicCatalogService`.
- Ca `/checkout` sai path chuyển từ contract test sang `CheckoutPageTest`.
- `HoldServiceRaceTest` → `HoldRaceTest` (thêm `test_two_processes_same_seat_exactly_one_wins`).
- Test model legacy dùng `BookingQueries`.
- File mới: `Feature/Booking/{BookingHttpContractTest,VisitorApiGateTest}`, `Integration/Booking/{BookingKeyRaceTest,BookingTransactionTest,HoldLockOrderTest}`, `Integration/Hold/HoldTransactionTest`, `Support/booking_http_worker.php`.

### Lệch đã ghi

- Q-P7-5: xem mục "Lệch so với Q-P7-5".
- Roadmap ghi middleware `idempotent`; theo Q-P7-6 giữ ở controller + service.
- `PdoConnection::reconnecting()` làm ở T6 thay vì T5.

## Rủi ro

- **Khóa ghế:** đổi tầng truy vấn dễ lệch thứ tự khóa hoặc mất điều kiện trạng thái cũ; chặn bằng log SQL, so số dòng, race process thật và review chặn.
- **Hai connection trong lúc chuyển** (T5–T8, và payment tới P8): đúng đắn nhờ khóa ở DB, nhưng mọi câu trong **một** transaction phải trên cùng PDO.
- **Connection chung với session:** commit lỗi không `disconnect()` làm session ghi trong transaction treo.
- **`QueryException`** mang SQL và binding trong message; log chỉ được qua `ExceptionSummary`.
- **Scheduler dev** chạy code đang sửa; đã đưa việc dừng/bật vào bảng quyền.
- **Thời lượng:** roadmap ước 7 ngày công. Nếu một phiên không đủ, dừng sau T4 (app chạy được, service cũ) hoặc sau một task service đã `APPROVED`, ghi HANDOFF, phiên mới xin lại quyền.
- Thời gian chạy test dài (integration khoảng 25 phút).
