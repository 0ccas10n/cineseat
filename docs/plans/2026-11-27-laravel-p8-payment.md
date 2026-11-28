# P8 — Payment, vé, access token, queue email trên Laravel: Implementation Plan

> **Trạng thái: ĐÃ DUYỆT (27/11/2026)** — người dùng duyệt toàn bộ Q-P8-1…13 theo cột "Đề xuất" và bảng quyền một lần. Soạn tại `83ea15e`.
> **Cho agent thực thi:** theo `AGENTS.md` mục 6.2, `HANDOFF.md` "Cách làm từ P5", skill `tdd` và `verification-before-completion`. Steps dùng checkbox.

**Goal:** 5 route thanh toán chạy trên Laravel; payment core, fake gateway, phát vé và access token chạy trên connection Laravel; email xác nhận đi bằng queue `database` + Mailable; hành vi giữ như bộ test hiện có.

| Nhóm | Route |
|---|---|
| API (2) | `POST /api/bookings/pay`, `GET /api/bookings/payment-status` |
| Trang (2) | `GET /payments/return`, `GET /payments/fake/pay` |
| IPN (1) | `POST /api/payments/fake/ipn` |

Không thuộc P8: account, guest view, staff check-in, `BookingTicketReadService`, QR (P9); lệnh `artisan` cho expiry/reconcile và đổi service `scheduler` (P10); xóa Router cũ (P11).

**Architecture:** Như P6–P7: ghim hành vi bằng test trên code cũ, chuyển HTTP, rồi viết lại service trên connection được tiêm với `OwnedTransaction`. Queue thay outbox làm sau cùng, khi luồng confirm đã chạy ổn trên Laravel.

**Spec:** roadmap `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` (E7, E9, P8, Review Focus 3 và 5). Nháp `docs/plans/2026-11-27-draft-p7-p8-invariants.md` chỉ dùng làm gợi ý; dòng nào dùng phải kiểm lại ở T0.

## Đã xác minh trong source (`SOURCE_INSPECTION`, tại `83ea15e`)

| # | Nội dung |
|---|---|
| V1 | `PaymentService` (928 dòng): `createAttempt`, gateway ngoài transaction, `applyCreateResult`; `applyVerified` khóa showtime → booking → mọi attempt rồi mới INSERT notification; retry đúng 1 lần khi 1213/1205; "trả exception thì commit" |
| V2 | `IdempotencyService::complete()` chạy trong transaction của `createAttempt` qua `PdoConnection::borrow()` |
| V3 | Nhánh lỗi commit/rollback báo bỏ connection nhưng `App\Core\Database` không bỏ được PDO (lỗi có sẵn) |
| V4 | `PaymentReconciler` tự mở transaction, hạ `innodb_lock_wait_timeout`, chạy từ `bin/reconcile-payments.php` do scheduler gọi (hạn 25 s) |
| V5 | Confirm ghi: booking, ghế `sold`, tickets, access token (chỉ guest), outbox `booking-confirmed:{id}:v1` (UQ), trong một transaction |
| V6 | Payload outbox `{bookingCode, tickets, accessToken}` mã hóa bằng TokenVault. Worker: lease 120 s, backoff `60,300,900,3600,14400`, tối đa 6 lần |
| V7 | Chưa có `config/queue.php`, `config/mail.php`, `app/Jobs`, `app/Mail`. Bảng `jobs`, `failed_jobs`, `cache` đã có từ P2. Mặc định framework: queue `database`, `after_commit = false` |
| V8 | `Queue::createPayload` dùng `json_encode`: ciphertext nhị phân phải base64 |
| V9 | `OutboxFixtureTrait` (đọc token từ outbox) được test Account, Checkin, GuestView (phần P9) dùng chung |
| V10 | `jsdom` `FakePaymentPageTest.mjs`, `PaymentStatusPageTest.mjs` đọc thẳng `app/Views/payment/*.php` |
| V11 | `PaymentRoutesTest` đã gửi request qua kernel Laravel (`LegacyHttpDispatch`); một ca dùng `Router` cũ và một helper dựng controller cũ |
| V12 | Service `worker` (profile `dev`) chạy `bin/worker.php outbox` bằng code trong working tree; `scheduler` cũng vậy |
| V13 | Sau P8 model legacy `PaymentTransaction`, `PaymentNotification`, `PaymentReview`, `Refund`, `OutboxMessage`, `ShowtimeSeat` hết caller ở `app/` (grep lại trước khi xóa); `Booking`, `BookingItem`, `BookingConcession`, `Showtime`, `Ticket`, `BookingAccessToken` còn caller ở P9 |
| V14 | `text` email phải giữ ký tự thô (`testHtmlEscapesCustomerAndMovieText` assert `<b>An & Bình</b>` trong text) |

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Phương án khác / hệ quả |
|---|---|---|---|
| Q-P8-1 | Phạm vi, nhánh | Một phiên, nhánh `feature/laravel-p8-payment` từ `main` = `83ea15e`; 5 route ở Goal. **Không** sửa lỗi đếm giờ của `checkout.js` | Kèm sửa `checkout.js` (thêm 1 task nhỏ và ca jsdom) |
| Q-P8-2 | Thứ tự | Test đặc tả → HTTP (controller gọi service cũ) → service payment → queue + Mailable → worker/compose | Đổi queue cùng lúc port service: ít commit, dồn hai rủi ro |
| Q-P8-3 | Transaction | `OwnedTransaction` (như Q-P7-3), giữ mapping reason của `PaymentException`. Retry `applyVerified`/claim viết tay, 1 lần. Sau deadlock, DB đã tự rollback nên connection bị bỏ và **lần retry chạy trên kết nối mới** (đổi so với hiện nay: cùng PDO). Sửa luôn V3 | Giữ PDO sau deadlock: phải sửa `OwnedTransaction` đã qua review P6/P7 |
| Q-P8-4 | Ca "commit/rollback trả `false`" | Xóa data set `rollback_then_false` của `testClaimUncertainCommitDoesNotQueryOrRetry` (như Q-P7-4); ca ném lỗi giữ nguyên | Override `commit()`/`rollBack()` trong `UtcMySqlConnection` |
| Q-P8-5 | Truy vấn | Lớp `PaymentQueries` trên connection được tiêm, `lockForUpdate()` đúng thứ tự cũ, đọc chuỗi thô; SQL thô giữ cho snapshot, INSERT nhiều dòng, UPDATE cần biểu thức | Toàn SQL thô |
| Q-P8-6 | HTTP | 4 route trình duyệt trong nhóm `web` (bỏ CSRF framework, controller giữ thứ tự 401 → 403 → 400 → 422 cũ); IPN ngoài `web`; route fake chỉ đăng ký khi không production và `fake` được bật; `HEAD` hai API giữ 405, hai trang giống GET (đổi từ hành vi cũ nếu T1 ghim 405); lỗi lưu trữ phiên trả trang 503 chung thay `{"ok":false}`/trang cũ; view sang Blade | Giữ body 503 riêng từng route (phải hoãn lỗi middleware) |
| Q-P8-7 | Payload job (E7) | Job mang `bookingId` + base64 của ciphertext TokenVault + `keyId`; `after_commit = false`; đẩy bằng `BookingMailQueue` dựng trên **đúng connection của service**; `tries 6`, backoff cũ, `retry_after 120`; lỗi ném ra chỉ mang mã lý do (không previous) để `failed_jobs` và log không lộ email/token/DSN. Chống trùng dựa vào `confirmPending` có điều kiện (mất UQ `dedupe_key`). Email là at-least-once | Giữ `outbox_messages` làm nguồn, job chỉ mang id (trái E7, hai hàng chờ) |
| Q-P8-8 | Mail | Mailable `BookingConfirmed` + Laravel Mail; `config/mail.php` đọc `CINEMA_MAIL_DSN`/`FROM`, giữ guard cũ (chỉ smtp/smtps, dev mặc định Mailpit, môi trường khác bắt buộc DSN, timeout 5 s); xóa `Contracts/Mailer`, `Contracts/Mail/*`, `SymfonyMailer`. View text dùng `{!! !!}` (ngoại lệ có comment cho `AGENTS.md` 3.2 vì text thuần không được escape HTML) | Giữ `SymfonyMailer`, job gọi interface cũ (không đúng "Mailable") |
| Q-P8-9 | Worker (kéo phần này từ P10) | Ở P8 đổi service `worker` trong `compose.yaml` sang `php artisan queue:work database --sleep=5 --timeout=60`; heartbeat ghi ở sự kiện `Looping`, healthcheck bằng `stat`; thêm `APP_KEY` cho worker. Xóa `bin/worker.php`, `OutboxWorker`, `OutboxWriter`, model `OutboxMessage`. Nếu không làm, dev ngừng gửi mail từ T5 tới P10 | Để `bin/worker.php` bọc `queue:work` tới P10 (không đổi compose) |
| Q-P8-10 | Hàng outbox cũ | Không viết lệnh chuyển đổi. Ở T0 (code chưa sửa), chạy worker cũ `--once` trên dev cho hết hàng `pending`/`processing` tới hạn, còn hàng chờ backoff thì báo người dùng; bảng giữ nguyên. Ghi vào HANDOFF: môi trường khác phải rút cạn outbox trước khi triển khai | Lệnh `artisan` chuyển hàng outbox thành job |
| Q-P8-11 | CLI reconcile | `bin/reconcile-payments.php` dùng `PdoConnection::reconnecting()`, không boot Laravel (tới P10); xóa `borrow()` và `adoptOpenTransaction()` | Chuyển thành artisan ngay (boot ~10 s, sát hạn 25 s) |
| Q-P8-12 | Test, worker race | Test payment giữ ở `tests/Integration/{Payment,Outbox,Mail}`; ca mới ở `tests/Feature/Payment/`; worker race dùng `LaravelConnection::on($pdo)`, không boot Laravel. Ca chỉ kiểm cơ chế outbox tự viết (lease, fence, SKIP LOCKED, CLI cũ) được xóa, ghi ánh xạ | Chuyển thư mục; giữ test outbox cho code đã xóa (không được) |
| Q-P8-13 | Review | Chặn task kế: T2, T3, T4, T5, T6 (đều là thanh toán). Claude viết; `codex exec -s read-only` tắt fast, theo commit và toàn nhánh; nội dung repo gửi tới OpenAI, sandbox vẫn đọc được `.env` (prompt cấm, không chặn được kỹ thuật) | Review bằng subagent Claude; người dùng tự chạy Codex |

## Quyền xin duyệt một lần (cả phase P8)

Chỉ hiệu lực cho phiên này.

| Nhóm | Được tự chạy | Vẫn hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p8-payment main`; `git add <path>`; commit plan, mỗi task **trước** review, sửa finding, docs | push, merge, reset/restore/stash/clean/rebase, xóa nhánh |
| Docker verify `cbcancelapiverify20261030a` | `exec -T app` cho PHPUnit, `php -l`, `artisan route:list`; `start`/`--profile mail start`; `--profile scheduler ps -a` (Cổng D8) | `up`/recreate, `down`, `down -v`, đổi compose verify |
| Docker disposable `cbp8disposable<ngày>` | Tạo từ `compose.verify.yaml` (`db app`), chạy destructive, `down -v` **chính project đó**; kiểm UUID khác `ac980b57-…` | Project/volume khác |
| Docker dev `cinema_booking` | `ps`; `stop`/`start` `scheduler`, `worker`; `exec app php bin/worker.php outbox --once` (rút outbox, gửi vào Mailpit dev) trước khi xóa worker cũ; **sau T6** `--profile dev up -d --no-deps worker` (chỉ tạo lại worker; so config-hash `db` trước/sau); `exec app php artisan route:list`; smoke `curl`/trình duyệt `localhost:8080` và Mailpit `8025`; `exec app php bin/reconcile-payments.php` và `bin/expire-bookings.php` chỉ khi mọi hàng tới hạn là dữ liệu smoke | `up` service khác, `down`, `down -v`, migrate có ghi, `.env` |
| DB | Chỉ đọc trên verify/dev (đếm 37 bảng, đếm outbox/jobs, `BINARY` status). Verify: `DELETE` theo id hàng thừa do test P8. Dev: ghi do rút outbox (Q-P8-10); smoke tạo admin thử + role, 1 phim, 1 phòng, 1 suất publish, user khách, hold/đơn/attempt fake **có xác nhận**; rồi **xóa đúng các id đó** (kể cả notification, review, refund, ticket, access token, job/failed job, `showtime_seats`, `idempotency_keys`, audit log, phiên, cache, thư Mailpit của smoke), ghi danh sách vào HANDOFF. Không đụng suất thử id 5 | Mọi ghi khác |
| File | Sửa `compose.yaml` theo Q-P8-9 | `.env`, xóa file untracked |
| Codex | `codex exec -s read-only -c service_tier=default --disable fast_mode --disable ultrafast_mode -C <repo> -o <file> "<prompt>" < /dev/null` (account hai: `CODEX_HOME=$HOME/.codex-acc2`, nhúng plan/diff); không `resume` phiên fast; đọc `service_tier` và quota từ file phiên mới nhất trong `sessions` | Quyền ghi, `--dangerously-*`, mở file đăng nhập |
| Khác | `graphify update .`; ghi plan, `TASKS.md`, `HANDOFF.md`, roadmap | Dependency, skill, hook, MCP mới |

## Global Constraints

- Không đổi schema, không thêm dependency Composer. Không đụng file untracked có sẵn (kể cả file `fail()`).
- Giữ tên class service, method public, hằng `PaymentException`/`ApplyOutcome`, thông điệp tiếng Việt, tiền tố `error_log` qua `ExceptionSummary::of()`; E9: `TokenVault`, contract `PaymentGateway`, `FakeGateway` không đổi hành vi.
- Thứ tự khóa V1 giữ nguyên; `payment_notifications` chỉ INSERT sau khi đã khóa attempt; job được đẩy là một câu ghi trong transaction confirm, cùng vị trí outbox cũ.
- Gọi gateway và gửi mail ngoài transaction. Không `after_commit`, không queue `sync`.
- "Bây giờ" của nghiệp vụ là `UTC_TIMESTAMP(6)` đọc sau khi khóa suất. VND số nguyên.
- Commit không xác nhận được ⇒ `COMMIT_OUTCOME_UNKNOWN`/`TRANSACTION_CLOSE_FAILED`, bỏ connection, không retry, không `fail()` key.
- IPN: giới hạn 8192 byte, chỉ `application/x-www-form-urlencoded`, ACK chỉ sau commit, 1213/1205 ⇒ 503 + `Retry-After: 1`.
- Ngưỡng 120 s khi tạo attempt; lease đối soát 60 s, lần kế +30 s, grace 60 s, chân trời 24 h.
- JSON: `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE`, `Cache-Control: no-store`; `/payments/fake/pay` giữ `Referrer-Policy: no-referrer`.
- Blade giữ markup, id, `data-*`, `aria-*`; `payment-status.js`, `fake-payment.js` không đổi.
- Guard cấu hình cổng thanh toán ở `public/index.php` giữ nguyên tới P11 (có ca ghim).
- Task dưới khoảng 10 file, vượt thì tách commit. Cổng D8 trước mọi lượt PHPUnit; không chạy hai suite đè nhau; không sửa file khi suite đang chạy; 37 bảng trước bằng sau (kể cả `jobs`, `failed_jobs` rỗng).
- Dev: `scheduler` và `worker` dừng trong lúc sửa code.
- Bẫy đã gặp (P7): route `any()` ghi đè route Laravel; test client cắt `/` cuối; quên `$movedRoutes` làm 405 thành 404; matcher tiêm lỗi không khớp SQL mới ⇒ xanh giả (mỗi ca assert lỗi/hook đã chạy); `fail()` trong `try` bắt `RuntimeException`; query builder trả kiểu qua driver; ca timeout 15 s/10 s chập chờn thì chạy riêng class và báo cả hai.

## Review Focus

1. **Job mất hoặc thừa:** rollback ⇒ không có job; commit ⇒ đúng một; 10 capture đồng thời ⇒ một bộ vé, một job (T5).
2. **Job đẩy trên connection khác transaction confirm** (queue manager lấy connection mặc định): phải cùng connection, lỗi sau khi push cuốn theo hàng `jobs` (T5).
3. **Retry sau deadlock trên connection dùng chung:** nối lại, đặt lại READ COMMITTED, phục hồi `innodb_lock_wait_timeout`, không câu ghi nào chạy autocommit (T4).
4. **Lộ bí mật qua `failed_jobs`/log worker:** email, raw token, DSN không xuất hiện trong `exception`, stdout, stderr (T5, T6).
5. **CSRF/IPN:** IPN nhận không cần cookie/CSRF và không ghi `sessions`; mọi POST khác thiếu token bị từ chối, không ghi bảng nghiệp vụ (T2).

## Tasks

Mỗi task: RED → code → GREEN theo tầng → commit → Codex review (task chặn phải `APPROVED`).

### - [x] T0 — Precheck

Tạo nhánh, commit plan. Verify: UUID `ac980b57-…`, D8, 37 bảng, `jobs`/`failed_jobs` rỗng. Dev: `ps`, dừng `scheduler` và `worker`, đếm `outbox_messages` theo `status`, đếm `jobs`; rút outbox dev (Q-P8-10). Codex liệt kê bất biến và ca thiếu (đối chiếu nháp invariants) ⇒ mục r2 của plan.

### - [x] T1 — Test đặc tả trên code cũ (xanh ngay)

**Files:** Create `tests/Feature/Payment/PaymentHttpContractTest.php`, `tests/Feature/Payment/CsrfCoverageTest.php`.

- `test_payment_route_matrix`: 5 route × `HEAD`, sai method + `Allow`, `/` cuối, percent-encoded, path con, query lạ; assert status, header, body hiện tại.
- `test_fake_routes_absent_in_production` (qua kernel, 404).
- `test_ipn_accepts_without_csrf_and_without_session_cookie`: 200, không `Set-Cookie`, số hàng `sessions` không đổi.
- `test_every_post_route_except_ipn_requires_csrf`: duyệt `Route::getRoutes()` và POST của Router cũ; phiên hợp lệ không token ⇒ 403 (route có guard đăng nhập/quyền: đúng mã 401/403 hiện tại), bảng nghiệp vụ không đổi.
- `test_front_controller_payment_guard_still_503_in_production` nếu `FrontControllerBootTest` chưa phủ.

Commit `test(payment): pin payment http contract`.

### - [x] T2 — HTTP payment trên Laravel, service cũ (chặn)

**Files:** Create `app/Http/Controllers/Payment/{PaymentController,FakePaymentController}.php`, `routes/payment.php`, `routes/payment-ipn.php`, `resources/views/payments/{return,fake}.blade.php`; Modify `bootstrap/app.php`, `routes/{legacy,bridge}.php`; Delete `app/Controllers/PaymentController.php`, `app/Views/payment/*`; Test `PaymentRoutesTest.php`, hai file `.mjs`.

**Interfaces:** `PaymentController::{pay,status,returned}(Request): Response`; `FakePaymentController::{page,ipn}(Request): Response`. Service dựng như `routes/legacy.php` hiện nay (cần `App\Core\Database` từ container). Parser input chép nguyên thứ tự cũ, body theo `FormBody`; mã lỗi như bảng `match` hiện tại.

Thêm ca: route không qua bridge; `_method` không đổi handler; token ở query bị từ chối. Sau đó **T-đủ** (đụng route/bootstrap). Commit `feat(payment): serve payment routes from laravel`.

### - [x] T3 — Truy vấn payment và đường đọc (chặn)

**Files:** Create `app/Services/Payment/PaymentQueries.php`; Modify `PaymentReadService.php`, hai controller, `PaymentReadServiceTest.php`.

**Interfaces:** `PaymentQueries::__construct(Illuminate\Database\Connection)`; method mang tên và kiểu trả về của model legacy đang thay (`statusSnapshot`, `findById`, `findByMerchantRef`, …), trả `?array` chuỗi thô. `PaymentReadService::__construct(Connection, PaymentGatewayRegistry)`.

Ca: đọc không ghi, `server_now` micro giây, `status` lệch hoa thường như hiện nay. Commit `refactor(payment): read side on the laravel connection`.

### - [x] T4 — Core payment và reconciler trên Laravel (chặn)

**Files (2–3 commit):** `PaymentService.php`, `PaymentReconciler.php`, `TicketIssuer.php`, `BookingAccessTokenIssuer.php`, `RefundService.php`, `OutboxWriter.php`, `PaymentQueries.php`, `bin/reconcile-payments.php`, `app/Database/{PdoConnection,UtcMySqlConnection}.php`, controller; test `PaymentService{StartAttempt,ApplyVerified}Test`, `PaymentReconcilerTest`, `HoldLockOrderTest`, `SchedulerCliTest`, `IdempotencyServiceTest`, `OutboxFixtureTrait`, hai worker.

**Interfaces:** `PaymentService::__construct(Connection, PaymentGatewayRegistry, TokenVault)`; chữ ký `startAttempt`, `replayAttempt`, `applyVerified`, `deferReconcile` giữ nguyên. `PaymentReconciler::__construct(Connection, PaymentGatewayRegistry, PaymentService)`. `TicketIssuer`, `BookingAccessTokenIssuer`, `RefundService`, `OutboxWriter` nhận `Connection`. Ghế và đơn dùng lại `SeatAllocationQueries`, `BookingQueries`; thêm `markSold`, `confirmPending` tại đó.

Ca mới:
- `test_retry_after_real_deadlock_runs_on_fresh_read_committed_transaction` (log: SET → BEGIN lần hai trên PDO mới, level 0 sau cùng);
- `test_commit_failure_drops_connection_before_session_write` (V3, `throw_keep_open`: không còn hàng chưa commit);
- `test_caller_transaction_rejected` cho cả `Connection::beginTransaction()` và PDO;
- `test_lock_wait_timeout_restored_after_query_apply`;
- ghép vé với raw token theo `seat_id`: hash của token thứ i khớp vé thứ i;
- lỗi truy vấn ra khỏi service không mang binding.

Sau đó **T-đủ**. Commit `feat(payment): payment core on the laravel connection`, `feat(payment): reconciler on the laravel connection`.

### - [x] T5 — Queue và Mailable (chặn)

**Files (2 commit):** Create `config/queue.php`, `config/mail.php`, `app/Services/Payment/BookingMailQueue.php`, `app/Jobs/SendBookingConfirmedMail.php`, `app/Exceptions/BookingMailFailed.php`, `app/Mail/BookingConfirmed.php`, `app/Services/Mail/MailSettings.php`, `resources/views/mail/booking-confirmed-{html,text}.blade.php`; Modify `PaymentService.php`, `app/Services/Outbox/BookingConfirmedEmail.php`, `AppServiceProvider.php`, `phpunit.xml` nếu cần; test `tests/Feature/Payment/{PaymentConfirmQueueTest,SendBookingConfirmedMailTest}.php`, `OutboxFixtureTrait` (đọc token từ `jobs`), `BookingConfirmedEmailTest`, `ApplyVerified`/`Routes`/`Reconciler`, `Mail/*`.

**Xóa trong cùng task** (code cũ không còn chạy được sau khi đổi `BookingConfirmedEmail`): `bin/worker.php`, `OutboxWorker.php`, `OutboxWriter.php`, `Legacy/Models/OutboxMessage.php`, `Contracts/Mailer.php`, `Contracts/Mail/*`, `SymfonyMailer.php`, `FakeMailer.php` và test chỉ của chúng. Service `worker` trong compose hỏng cho tới T6; worker dev đang dừng.

**Interfaces:**
- `BookingMailQueue::__construct(Connection $connection)`; `push(int $bookingId, string $ciphertext, string $keyId): void` (tự base64; `DatabaseQueue` trên `$connection`, bảng `jobs`, `retry_after` 120).
- `SendBookingConfirmedMail::__construct(int $bookingId, string $payload, string $keyId)`; `$tries = 6`; `backoff(): array` trả `[60, 300, 900, 3600, 14400]`; `handle(TokenVault, BookingConfirmedEmail, Illuminate\Contracts\Mail\Mailer)`.
- `BookingMailFailed(string $reason)`: `decrypt_failed`, `payload_invalid`, `booking_mismatch`, `render_failed`, `mail_rejected`, `mail_transport`, `mail_config`.
- `BookingConfirmedEmail::__construct(Connection, string $appUrl, string $appName, string $displayTimezone)`; `build(int, array): BookingConfirmed`.

Ca bắt buộc:
- `test_job_absent_when_confirm_transaction_rolls_back`, `test_job_present_after_commit` (roadmap);
- `test_job_uses_the_service_connection` (connection khác không thấy job trước commit);
- 10 capture đồng thời ⇒ đúng một job;
- push từ worker không boot Laravel chạy được;
- `jobs.payload`, `failed_jobs` không chứa raw token/email dạng rõ; sau 6 lần lỗi có đúng một hàng `failed_jobs`;
- giải mã hỏng không chặn job sau; email giữ các ca nội dung, escape HTML, link guest dùng fragment.

Commit `feat(mail): queue booking confirmation inside the confirm transaction`.

### - [x] T6 — Queue worker và compose (chặn)

**Files:** Modify `compose.yaml`, `AppServiceProvider.php` (`Looping` ghi heartbeat vào `CINEMA_WORKER_HEARTBEAT`; `WorkerStarting` kiểm `MailSettings`, sai thì thoát 2); Create `tests/Integration/Outbox/QueueWorkerCliTest.php`.

Ca (process thật `artisan queue:work --once`, Mailpit verify): gửi một job; SMTP từ chối ⇒ `attempts` tăng, `available_at` đúng backoff; thiếu DSN ngoài dev ⇒ exit 2; output không có bí mật; heartbeat được ghi; `docker compose config` hợp lệ. Áp lên dev: `--profile dev up -d --no-deps worker`, `ps` báo healthy. Commit `feat(queue): run mail through artisan queue worker`.

### - [x] T7 — Dọn dẹp (không chặn)

Xóa model legacy hết caller (V13) và method hết caller của model còn lại (grep trước); cập nhật comment `shortcut:` còn nhắc P8; `README.md`/`.env.example` nếu nhắc `bin/worker.php`. Commit `refactor(payment): remove legacy models without callers`.

### - [x] T8 — Đóng phase

Codex review `main..HEAD` → sửa (skill `receiving-code-review`) → T-cuối → smoke dev → xóa dữ liệu thử → `start scheduler`, worker chạy → mục "Kết quả thực thi" trong plan, `HANDOFF.md`, `TASKS.md` (14.8), roadmap → `graphify update .` → commit docs. Merge `main`, push: chỉ khi người dùng duyệt.

Smoke dev: guest đặt vé → pay fake thành công → trạng thái `confirmed` → thư trong Mailpit, link guest mở được đơn; một lượt fake thất bại; một đơn của user đăng nhập; `bin/reconcile-payments.php` chạy sạch; worker healthy; console trình duyệt không lỗi.

## Test theo tầng

| Tầng | Khi nào | Phạm vi |
|---|---|---|
| T-nhóm | Mỗi RED/GREEN | Test mới + `Integration/{Payment,Outbox,Mail}`; jsdom hai trang payment khi đổi view |
| T-chung | Task chạm route, bootstrap, service dùng chung | T-nhóm + unit, feature + `Integration/{Security,Routing,Booking,Hold,Account,GuestView,Checkin}` |
| T-đủ | Sau T2; sau T4 | unit, feature, integration đầy đủ |
| T-cuối | Một lần, sau review toàn nhánh và sửa xong | unit, feature, integration, destructive (disposable), jsdom |

Baseline (code `4d91650`, không chạy lại đầu phase): unit 495/1204, feature 629/8616, integration 1541/32907, destructive 17/2388, jsdom 9/9, 37 bảng sạch. Cuối phase báo chênh lệch kèm ánh xạ ca thêm/xóa (dự kiến xóa: `OutboxWorkerTest` 11, `OutboxMessageModelTest` 5, `WorkerCliTest` 7, `SymfonyMailer*` 10, thay bằng ca tương đương cho hành vi còn tồn tại).

## Rủi ro

- **Tiền:** sai thứ tự khóa hoặc mất điều kiện trạng thái cũ khi đổi tầng truy vấn; chặn bằng log SQL, so số dòng, race process thật, review chặn.
- **Queue:** hành vi lease/backoff do framework quản, `available_at` theo đồng hồ PHP; mất chốt UQ `dedupe_key`.
- **`DatabaseQueue` dựng tay** phụ thuộc API nội bộ của Laravel 13.43; ghim bằng test, rà khi nâng version.
- **Cutover:** hàng outbox còn lại không được gửi (Q-P8-10); worker cũ và mới không được chạy cùng lúc.
- **Worker dài hạn** giữ code cũ trong bộ nhớ: sau khi sửa code phải khởi động lại worker.
- **Thời lượng:** roadmap ước 7 ngày công; full suite khoảng 40 phút, T-đủ chạy ba lần. Điểm dừng an toàn: sau T2 hoặc sau T4 đã `APPROVED` (email vẫn đi qua outbox cũ). Dừng thì ghi HANDOFF, phiên mới xin lại quyền.

## r2 — Bổ sung sau Codex đầu phase (27/11/2026)

Nguồn: `storage/logs/codex-p8-invariants.md` (gitignore; account một, `service_tier` default, chỉ đọc, 5h 7%, tuần 27%). Mục r2 **thắng** phần trên khi khác nhau. T0: verify UUID `ac980b57-…`, D8, 37 bảng khớp cuối P7; dev `outbox_messages` 7 hàng đều `sent`, `jobs` 0 ⇒ không cần rút outbox, không chạy worker cũ.

| Mã | Task | Xử lý |
|---|---|---|
| A1, B2 | T2 | **Bác:** route bridge hiện nay đã ở nhóm `web` nên `ValidateVisitorSession` gia hạn visitor trước controller y như sau khi chuyển; `pay` giữ thêm bước kiểm và gia hạn sau validate |
| A2–A9 | T2–T4 | Giữ như mã hiện tại: scope/hash idempotency, snapshot một câu SQL và thứ tự chọn attempt, audit `transaction_not_found` (ngoại lệ của V1), phân biệt theo tên unique index và `deferred_review`, ghi tiền trước khi phân loại, quarantine trước và trừ vào limit, fence owner + lease còn hạn, hạn token `ends_at + 24h` |
| A10 | T6 | `WorkerStarting` kiểm cả `TokenVault` (khóa) lẫn cấu hình mail trước khi lấy job |
| A11 | T5 | `BookingMailQueue` gọi `setContainer()` để chạy được ở CLI không boot Laravel |
| A12, B9 | T5, T6 | Queue `database` không có fence: worker giữ job quá `retry_after` rồi xóa/release muộn có thể xóa hàng của worker mới hoặc chèn thêm job (image chưa kiểm `pcntl` cho `--timeout`). **Lệch đã ghi** trong phạm vi at-least-once (Q-P8-7), ghim bằng ca hai worker |
| A13 | T6 | `--once` không bắn `WorkerStarting`/`Looping`: ca startup và heartbeat chạy daemon `--max-jobs=1`/`--stop-when-empty`; job cũng tự kiểm cấu hình mail |
| B1 | T1, T2 | Assert response gốc của kernel; IPN khi cổng giả tắt không phát cookie |
| B3 | T3 | Attempt active ID thấp hơn attempt terminal; review mở ở attempt không được chọn; replay khi riêng `sales_close_at` đã qua |
| B4 | T2 | Ca commit lỗi, mất ACK, hết retry đi qua route thật (override `PaymentGatewayRegistry` trong container) |
| B5, B6 | T4 | Fault và bộ đếm theo từng PDO (reconnector trả PDO thường); ít nhất một ca qua connector thật; hook theo SQL mới phải assert đã chạy |
| B7 | T4 | Ca dùng `borrow()` chuyển sang transaction Laravel, giữ assert không ghi lại trên PDO mới |
| B8 | T4 | Hai request pay đồng thời cùng key: một attempt, một lần `createPayment()` |
| B10 | T5 | Port assertion ngoài `OutboxFixtureTrait` (job thực sự failed; snapshot theo dõi `jobs`/`failed_jobs`; dọn theo UUID) |

## Kết quả thực thi (28/11/2026)

Nhánh `feature/laravel-p8-payment` từ `main` = `83ea15e`; code đến `ae44c17`. Đã fast-forward vào `main` theo yêu cầu người dùng ngày 28/11, chưa push.

### Commit

| Task | Commit |
|---|---|
| Plan, T1, r2 | `9acaff9`, `e960ec7`, `a19fd53` |
| T2 HTTP payment | `417461b`, `d5cb789`, `48ec524` |
| T3 đường đọc | `6633378`, `af41744`, `a657e2c`, `6bed3c5` |
| T4 core + reconciler | `ff44983`, `946d037`, `5ae6e69`, `a6779d2` |
| T5 queue + Mailable | `0235faf`, `9ecba61`, `ab28a9b` |
| T6 worker + compose | `531f08f`, `c8acc2c`, `f81e667`, `d9cb274`, `d5e1319`, `705754c` |
| T7 dọn dẹp | `9d241a1` |
| T8 review toàn nhánh | `ae44c17`, `70cc8cd` |

### Review (Codex CLI, chỉ đọc, không fast)

`APPROVED` cuối cùng: T2 (3 lượt), T3 (4), T4 (3), T5 (3), T6 (6), toàn nhánh (3 lượt, trên `70cc8cd`). Mọi lượt trước đó là `CHANGES_REQUESTED`; finding đã sửa, trừ các mục trong "Lệch và giới hạn đã ghi".

Lỗi đáng chú ý do review tìm ra: sau deadlock thật PDO vẫn báo còn transaction nên retry dùng kết nối cũ (T4); framework xóa job khỏi `jobs` trước khi ghi `failed_jobs`, có thể mất thư, và đánh job thất bại khi mất ACK lúc giữ job (T5); worker mới bỏ qua lỗi ghi heartbeat (T6); `route:cache` đóng băng route cổng giả (toàn nhánh).

### Test cuối phase (stack verify, số dòng 37 bảng trước = sau)

| Suite | Kết quả | Baseline P8 | Chạy tại |
|---|---|---|---|
| unit | 495 / 1203 | 495 / 1204 | code `ae44c17` |
| feature | 702 / 10006 | 629 / 8616 | code `ae44c17` |
| integration | 1539 / 32424 | 1541 / 32907 | `70cc8cd` |
| destructive (disposable `cbp8disposable20261128`, đã `down -v`) | 17 / 2388 | 17 / 2388 | `70cc8cd` |
| jsdom | 9/9 file | 9/9 | `70cc8cd` |

Không ca đỏ, không skipped ở các lượt trên. `unit` và `feature` chạy ngay trước khi commit `ae44c17` trên đúng nội dung đã commit; sau đó chỉ đổi hai file tài liệu.

Lượt full suite sau T4 (`ff44983`) đỏ 223 lỗi `Too many connections` và 9 ca: `Connection` và Grammar tham chiếu vòng nên PDO của test không đóng kịp. Sửa trong helper test (`946d037`), chạy lại integration 1556 ca đạt, đỉnh 12 kết nối.

### Ánh xạ ca test

- Xóa cùng code cũ (method): `SymfonyMailerTest` 4, `OutboxMessageModelTest` 5, `OutboxWorkerTest` 11, `WorkerCliTest` 7; `SymfonyMailerConfigTest` đổi tên thành `MailSettingsTest` (cùng ca). Data set `rollback_then_false` bỏ theo Q-P8-4.
- Thay bằng: gửi/timeout/từ chối/MIME ở `SendBookingConfirmedMailTest`; giãn cách, hết lượt, bền vững ở `SendBookingConfirmedMailTest` và `MailQueueDurabilityTest`; CLI, heartbeat, healthcheck, hai worker ở `QueueWorkerCliTest`; job trong transaction confirm ở `PaymentConfirmQueueTest`.
- Thêm: `PaymentHttpContractTest`, `CsrfCoverageTest`, `PaymentTransactionTest`, `PaymentKeyRaceTest`, ca mới ở `PaymentReadServiceTest`, `PaymentReconcilerTest`, `BookingConfirmedEmailTest`.
- Cơ chế chỉ có ở outbox tự viết (lease, fence, `SKIP LOCKED` riêng, UQ `dedupe_key`) không còn ca tương đương vì không còn code.

### Lệch và giới hạn đã ghi

1. Hàng đợi `database` không có fence (A12/B9): worker giữ job quá `retry_after` rồi trả muộn có thể xếp lại job, thư có thể gửi lại (at-least-once). Ghim bằng ca hai worker.
2. Image không có `pcntl` nên `--timeout=60` không hiệu lực.
3. Lượt thử tính lúc giữ job: mất ACK đúng lượt giữ thứ sáu đưa job vào `failed_jobs` mà chưa gửi lượt đó (năm lượt giữ trước cũng có thể gồm lượt chưa gọi SMTP). Gửi lại: `php artisan queue:retry <uuid>`.
4. Ngoài plan: `app/Queue/Durable{DatabaseConnector,DatabaseQueue,DatabaseJob}` (job chỉ rời `jobs` khi đã gửi hoặc đã ghi `failed_jobs`; lỗi lúc giữ job không đánh thất bại); `app/Http/Middleware/RequireFakeGateway`; `PaymentRecordQueries`.
5. Job `handle()` tự lấy dependency trong guard (không nhận tham số) và có thêm mã `storage_failure`.
6. T4 một commit thay vì hai; T5 một commit thay vì hai.
7. Cổng giả tắt mà DB phiên lỗi: `/payments/fake/pay` ra trang 503 chung thay vì trang 503 của payment (P8-04, Codex rút finding theo Q-P8-6).
8. `config:cache` dùng chung giữa `app` và `worker` trong khi chỉ `worker` nhận DSN, địa chỉ gửi và URL email; vẫn cấm `config:cache`/`optimize` tới P10, khi bật phải tách cache theo service (P8-02).
9. Góp ý Thấp còn lại ở test (T6 F7): máy treo quá hạn giữ job thì ca hai worker có thể báo sai thông báo.
10. Môi trường khác phải gửi hết `outbox_messages` đang chờ bằng code cũ trước khi triển khai P8 (Q-P8-10); dev không còn hàng chờ.
11. Quy trình: vài lần kiểm "test có đỏ được không" bằng cách sửa tạm file sản phẩm (`config/queue.php`, `DurableDatabaseQueue.php`, `DurableDatabaseJob.php`) rồi khôi phục và đối chiếu; trái hướng dẫn skill `run-tests`, không có gì được commit.

### Smoke dev `localhost:8080`

Đạt: admin tạm tạo phim, phòng 2×3, suất và publish; guest (trình duyệt) giữ ghế → checkout → trả thành công → "Đặt vé thành công" → thư trong Mailpit, link `#token=` mở đơn có QR, console không lỗi; lượt trả thất bại giữ đơn `pending_payment`, attempt `failed`; khách đăng nhập đặt vé `confirmed`, trang tài khoản có QR, có thư; `bin/reconcile-payments.php` `claimed=4 resolved=2 deferred=2 failed=0` (cả bốn attempt là dữ liệu smoke); `jobs`/`failed_jobs` rỗng; worker healthy, log không lỗi. Các lượt đỏ lúc làm do script smoke (gọi nhầm bash của WSL, chưa đăng nhập sau đăng ký, sai tên tham số `code`).

Đã xóa đúng dữ liệu thử: user 10–13 (6 `user_roles`), phim 6, phòng 4 (ghế 97–102), suất 9 (6 `showtime_seats`), hold 18–21, đơn 11–14 (4 `booking_items`, 2 `tickets`, 1 `booking_access_tokens`), `payment_transactions` 9–12 (8 `payment_notifications`), `idempotency_keys` 28–34, `user_sessions` 32–36, 12 `sessions`, 36 key `cache`, 2 thư Mailpit. Số dòng mọi bảng khớp trước smoke, trừ `sessions` 16 → 0: 16 phiên cũ đã hết hạn bị bộ dọn phiên của Laravel xóa trong lúc smoke. Suất thử id 5 còn nguyên. Hai tài khoản admin thừa của lượt script lỗi nằm trong user 10–13.

